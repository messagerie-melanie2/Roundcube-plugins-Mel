import {
  BnumMessage,
  eMessageType,
} from '../../../../mel_metapage/js/lib/classes/bnum_message.js';
import { BnumConnector } from '../../../../mel_metapage/js/lib/helpers/bnum_connections/bnum_connections.js';
import { MelObject } from '../../../../mel_metapage/js/lib/mel_object.js';
import BNUM_PJ_CONNECTORS from '../connectors.js';
import { escape_html } from '../escape_html.js';
import { choose_folder } from '../folder_chooser.js';
import { collect_inline_attachment_ids } from '../inline_attachments.js';

/**
 * Services d'envoi possibles (miroir de BnumPjPolicy côté PHP).
 * @readonly
 * @enum {string}
 */
const SERVICE = Object.freeze({
  NONE: 'none',
  NEXTCLOUD: 'nextcloud',
  FRANCE_TRANSFERT: 'francetransfert',
  UNMANAGED: 'unmanaged',
});

/** Délai (ms) laissé à l'utilisateur pour lire le message avant l'envoi natif. */
const SEND_DELAY = 1500;

/**
 * Durée (ms) pendant laquelle France Transfert peut rappeler `command('send')` après la délégation.
 * Roundcube n'émet aucun événement sur une erreur HTTP : sans échéance, une requête échouée
 * laisserait l'autorisation ouverte pour un clic ultérieur.
 */
const FRANCE_TRANSFERT_PASS_WINDOW = 20000;

/**
 * Les pièces jointes sont déjà dans Nextcloud (et retirées du brouillon côté serveur) mais leurs
 * liens n'ont pas pu être ajoutés au message : l'envoi doit s'arrêter, il partirait sans rien.
 */
class LinksNotInsertedError extends Error {
  constructor() {
    super('Liens de partage non insérés dans le message');
    this.name = 'LinksNotInsertedError';
  }
}

/**
 * Intercepte l'envoi de la rédaction pour convertir les pièces jointes en liens Nextcloud.
 *
 * L'interception se fait sur la commande `send` de Roundcube (événement `beforesend`) et non sur
 * le clic d'un bouton : un autre plugin, un raccourci ou un envoi différé qui appelle
 * `rcmail.command('send')` passe aussi par ici.
 *
 * Quand Nextcloud ne convient pas, l'envoi est délégué à France Transfert via
 * sa fonction globale `francetransfert_test_and_send()` : tout le parcours
 * France Transfert (décision, dialogues, envoi, progression) reste dans le
 * plugin mel_france_transfert. Sans France Transfert, l'envoi est classique.
 */
export class ComposeSender extends MelObject {
  #_busy = false;

  /**
   * Laisse passer le prochain `send` sans le réexaminer : l'envoi vient de nous (envoi classique)
   * ou de France Transfert à qui nous avons délégué (son parcours se termine par `command('send')`).
   * @type {boolean}
   */
  #_letNextSendPass = false;

  /**
   * Même autorisation pour la délégation à France Transfert, mais bornée dans le temps (voir {@link FRANCE_TRANSFERT_PASS_WINDOW}).
   * @type {number} Horodatage (ms) de fin d'autorisation, 0 si aucune
   */
  #_franceTransfertPassUntil = 0;

  constructor() {
    super();
    this.#_interceptSend();
  }

  /**
   * Prend la main sur la commande `send`.
   *
   * @returns {void}
   */
  #_interceptSend() {
    const rcmail = this.rcmail();

    rcmail.addEventListener('beforesend', () => {
      if (
        this.#_letNextSendPass ||
        Date.now() < this.#_franceTransfertPassUntil
      ) {
        this.#_letNextSendPass = false;
        this.#_franceTransfertPassUntil = 0;
        return undefined;
      }

      if (!this.#_busy) this.#_onSend();

      // Annule l'envoi natif : il est relancé par #_sendNormally() une fois les pièces jointes traitées
      return false;
    });

    // France Transfert appelle `command('send')` de façon synchrone dans son propre écouteur de cette
    // réponse : passé ce tour, une autorisation non consommée ne doit pas survivre à un clic ultérieur.
    rcmail.addEventListener('responseafterplugin.test_francetransfert', () => {
      setTimeout(() => {
        this.#_franceTransfertPassUntil = 0;
      }, 0);
    });
  }

  /**
   * Interroge le serveur puis envoie le message par le service retenu.
   *
   * @returns {Promise<void>}
   */
  async #_onSend() {
    // Contrôle du core (destinataire, objet, PJ en cours d'envoi) avant toute écriture dans Nextcloud :
    // il affiche lui-même son message, et relance la commande `send` si l'utilisateur le confirme.
    if (!this.rcmail().check_compose_input('send')) return;

    this.#_busy = true;
    BnumMessage.SetBusyLoading();

    try {
      const response = await BnumConnector.connect(
        BNUM_PJ_CONNECTORS.test_send,
        {
          params: {
            _id: this.get_env('compose_id'),
            _inline: this.#_collectInlineAttachmentIds().join(','),
          },
        },
      );

      if (response.has_error) throw new Error(JSON.stringify(response.error));

      await this.#_dispatch(response.datas.service);
    } catch (error) {
      console.error('###[bnum_pj] envoi', error);
      BnumMessage.StopBusyLoading();

      // Pièces jointes déjà converties : un envoi partirait sans pièces jointes ni liens.
      // Le dialogue des liens a déjà prévenu l'utilisateur.
      if (!(error instanceof LinksNotInsertedError)) {
        BnumMessage.DisplayMessage(
          this.getLocalization('test_failed', { plugin: 'bnum_pj' }),
          eMessageType.Error,
        );
        this.#_sendNormally();
      }
    } finally {
      BnumMessage.StopBusyLoading();
      this.#_busy = false;
    }
  }

  /**
   * Exécute l'envoi selon la décision du serveur.
   *
   * @param {string} service - Service retenu par le serveur
   * @returns {Promise<void>}
   */
  async #_dispatch(service) {
    switch (service) {
      case SERVICE.NEXTCLOUD:
        await this.#_sendWithNextcloud();
        break;

      case SERVICE.FRANCE_TRANSFERT:
        this.#_delegateToFranceTransfert();
        break;

      case SERVICE.UNMANAGED:
        BnumMessage.DisplayMessage(
          this.getLocalization('unmanaged', { plugin: 'bnum_pj' }),
          eMessageType.Warning,
        );
        this.#_sendNormally();
        break;

      default:
        this.#_sendNormally();
        break;
    }
  }

  /**
   * Convertit les pièces jointes en liens Nextcloud puis envoie le message.
   * En cas d'échec côté serveur (pièces jointes intactes), bascule sur France Transfert
   * (s'il est chargé) sans interrompre l'envoi.
   *
   * Une fois le partage réussi, les pièces jointes ne sont plus dans le brouillon : le message ne
   * part que si les liens ont été ajoutés au corps.
   *
   * @returns {Promise<void>}
   * @throws {LinksNotInsertedError} Si les liens n'ont pas pu être ajoutés au message
   */
  async #_sendWithNextcloud() {
    BnumMessage.StopBusyLoading();

    const dest = await choose_folder(this.get_env('bnum_pj_default_folder'), {
      title: this.getLocalization('oversize_title', {
        plugin: 'bnum_pj',
      }),
      help: this.getLocalization('oversize_help', {
        plugin: 'bnum_pj',
      }),
    });

    BnumMessage.SetBusyLoading();

    if (dest === null) return;

    const response = await BnumConnector.connect(BNUM_PJ_CONNECTORS.share, {
      params: {
        _id: this.get_env('compose_id'),
        _dest: dest,
        _inline: this.#_collectInlineAttachmentIds().join(','),
      },
    });

    const result = response.has_error
      ? {
          success: false,
          ft_available: this.get_env('bnum_pj_ft_available'),
        }
      : response.datas;

    if (!result.success) {
      this.#_fallback(result.ft_available);
      return;
    }

    // Rien à partager (tout est affiché dans le corps) : le message part tel quel
    if (!result.links?.length) {
      this.#_sendNormally();
      return;
    }

    // Le serveur a retiré ces pièces jointes du brouillon : la liste de l'interface doit suivre,
    // quoi qu'il arrive ensuite.
    for (const link of result.links) {
      this.rcmail().remove_from_attachment_list('rcmfile' + link.id);
    }

    this.#_insertLinks(result.links, result.expiration);

    BnumMessage.StopBusyLoading();
    BnumMessage.DisplayMessage(
      this.getLocalization('nc_used', {
        plugin: 'bnum_pj',
        variables: { date: result.expiration },
      }),
      eMessageType.Confirmation,
    );

    await new Promise((resolve) => setTimeout(resolve, SEND_DELAY));

    this.#_sendNormally();
  }

  /**
   * Poursuit l'envoi après l'échec de Nextcloud : France Transfert si chargé, sinon envoi classique.
   *
   * @param {boolean} ftAvailable - France Transfert est chargé
   * @returns {void}
   */
  #_fallback(ftAvailable) {
    if (ftAvailable) {
      BnumMessage.DisplayMessage(
        this.getLocalization('nc_fallback', { plugin: 'bnum_pj' }),
        eMessageType.Warning,
      );
      this.#_delegateToFranceTransfert();
    } else {
      BnumMessage.DisplayMessage(
        this.getLocalization('nc_failed_no_fallback', {
          plugin: 'bnum_pj',
        }),
        eMessageType.Warning,
      );
      this.#_sendNormally();
    }
  }

  /**
   * Délègue l'envoi à France Transfert (fonction globale de mel_france_transfert).
   *
   * France Transfert termine un envoi sans fichier volumineux par `command('send')` : on l'autorise
   * à passer, sinon `beforesend` le renverrait vers nous en boucle.
   *
   * @returns {void}
   */
  #_delegateToFranceTransfert() {
    if (typeof window.francetransfert_test_and_send !== 'function') {
      throw new Error(
        "francetransfert_test_and_send() indisponible : le script de mel_france_transfert n'est pas chargé (cache navigateur ?)",
      );
    }

    this.#_franceTransfertPassUntil = Date.now() + FRANCE_TRANSFERT_PASS_WINDOW;
    window.francetransfert_test_and_send();
  }

  /**
   * Envoie le message par le circuit natif de Roundcube.
   *
   * @returns {void}
   */
  #_sendNormally() {
    BnumMessage.StopBusyLoading();

    this.#_letNextSendPass = true;
    // Si Roundcube refuse l'envoi (ex. destinataire manquant), la commande ne passe pas par `beforesend` : on ne laisse pas l'autorisation en suspens
    if (!this.execCommand('send', { props: '' })) {
      this.#_letNextSendPass = false;
    }
  }

  /**
   * Identifiants des pièces jointes affichées dans le corps HTML (images collées) : elles restent dans le message.
   *
   * @returns {Array<string>} Identifiants, vide en édition texte brut
   */
  #_collectInlineAttachmentIds() {
    const editor = this.rcmail().editor;

    if (!editor?.is_html()) return [];

    return collect_inline_attachment_ids(
      editor.get_content({ refresh: false, format: 'html' }),
    );
  }

  /**
   * Ajoute les liens au message, ou à défaut les affiche pour que l'utilisateur les copie.
   *
   * @param {Array<{name: string, size: number, url: string}>} links - Liens de partage
   * @param {string} expiration - Date d'expiration affichée
   * @returns {void}
   * @throws {LinksNotInsertedError} Si l'éditeur n'a pas pu recevoir les liens
   */
  #_insertLinks(links, expiration) {
    try {
      this.#_appendLinksToBody(links, expiration);
      // Les pièces jointes sont désormais des liens dans le corps : un contrôle « pièce jointe
      // manquante » (ex. mel_pj_detector) n'a plus lieu d'être. Clé générique, sans lien avec ce plugin.
      this.rcmail().env.attachments_replaced_by_links = true;
    } catch (error) {
      console.error('###[bnum_pj] insertion des liens', error);
      this.#_showLinksForManualCopy(links);
      throw new LinksNotInsertedError();
    }
  }

  /**
   * Affiche les liens dans une fenêtre pour une copie manuelle (secours quand l'éditeur échoue).
   *
   * @param {Array<{name: string, size: number, url: string}>} links - Liens de partage
   * @returns {void}
   */
  #_showLinksForManualCopy(links) {
    const content = document.createElement('div');
    const message = document.createElement('p');
    const list = document.createElement('ul');

    message.textContent = this.getLocalization('links_not_inserted', {
      plugin: 'bnum_pj',
    });

    for (const link of links) {
      const item = document.createElement('li');
      const anchor = document.createElement('a');

      anchor.href = link.url;
      anchor.textContent = link.name;
      item.append(anchor);
      list.append(item);
    }

    content.append(message, list);

    this.rcmail().show_popup_dialog(
      content,
      this.getLocalization('links_not_inserted_title', { plugin: 'bnum_pj' }),
      [
        {
          text: this.getLocalization('links_close', { plugin: 'bnum_pj' }),
          class: 'mainaction',
          click() {
            $(this).dialog('close');
          },
        },
      ],
    );
  }

  /**
   * Ajoute le bloc de liens Nextcloud au début du corps du message (avant le texte, la citation et la signature).
   *
   * @param {Array<{name: string, size: number, url: string}>} links - Liens de partage
   * @param {string} expiration - Date d'expiration affichée
   * @returns {void}
   */
  #_appendLinksToBody(links, expiration) {
    const editor = this.rcmail().editor;
    const intro = this.getLocalization('nc_links_intro', {
      plugin: 'bnum_pj',
      variables: { date: expiration },
    });

    if (editor.is_html()) {
      const items = links
        .map(
          (link) =>
            `<li style="margin:4px 0">
              <a href="${escape_html(link.url)}">${escape_html(link.name)}</a> 
              <span style="color:#505050">(${format_size(link.size)})</span>
            </li>`,
        )
        .join('');

      editor.set_content(
        `<div style="border:1px solid #c5ccd3;border-radius:6px;background:#f5f7f9;padding:12px 16px;margin:0 0 16px 0">
          <p style="margin:0 0 8px 0">
            <strong>${escape_html(intro)}</strong>
          </p>
          <ul style="margin:0;padding-left:20px">${items}</ul>
         </div>
         <p></p>
         ${editor.get_content({ refresh: false, format: 'html' })}`,
      );
    } else {
      const lines = links
        .map(
          (link) => `- ${link.name} (${format_size(link.size)}) : ${link.url}`,
        )
        .join('\n');

      editor.set_content(
        `${intro}\n${lines}\n\n----------\n\n${editor.get_content({ refresh: false, format: 'text' })}`,
      );
    }
  }
}

/**
 * Formate une taille en octets de façon lisible.
 *
 * @param {number} bytes - Taille en octets
 * @returns {string} Taille formatée (ex. « 12,4 Mo »)
 */
function format_size(bytes) {
  const units = ['o', 'Ko', 'Mo', 'Go'];
  let value = bytes;
  let index = 0;

  while (value >= 1024 && index < units.length - 1) {
    value /= 1024;
    ++index;
  }

  return `${value.toLocaleString('fr-FR', { maximumFractionDigits: 1 })} ${units[index]}`;
}
