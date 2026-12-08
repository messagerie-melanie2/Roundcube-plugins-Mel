import {
  BnumMessage,
  eMessageType,
} from '../../../../mel_metapage/js/lib/classes/bnum_message.js';
import { BnumConnector } from '../../../../mel_metapage/js/lib/helpers/bnum_connections/bnum_connections.js';
import { MelObject } from '../../../../mel_metapage/js/lib/mel_object.js';
import BNUM_PJ_CONNECTORS from '../connectors.js';
import { escape_html } from '../escape_html.js';
import { choose_folder } from '../folder_chooser.js';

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

/** Boutons « Envoyer » de la rédaction (barre d'outils, et bas du formulaire sous mel_elastic). */
const SEND_BUTTON_SELECTOR =
  '#toolbar-menu .send, #compose-toolbar .send, .formbuttons .send';

/** Délai (ms) laissé à l'utilisateur pour lire le message avant l'envoi natif. */
const SEND_DELAY = 1500;

/**
 * Intercepte le bouton « Envoyer » de la rédaction pour convertir les pièces
 * jointes en liens Nextcloud.
 *
 * Quand Nextcloud ne convient pas, l'envoi est délégué à France Transfert via
 * sa fonction globale `francetransfert_test_and_send()` : tout le parcours
 * France Transfert (décision, dialogues, envoi, progression) reste dans le
 * plugin mel_france_transfert. Sans France Transfert, l'envoi est classique.
 */
export class ComposeSender {
  #_busy = false;

  /** @type {?HTMLElement} Bouton « Envoyer » de la barre d'outils */
  #_sendButton = null;

  get #_helper() {
    return MelObject.Empty();
  }

  constructor() {
    this.#_interceptSendButton();
  }

  /**
   * Remplace le comportement natif des boutons « Envoyer ».
   *
   * Interception par délégation, en phase de capture sur le document : les boutons sont
   * créés après le chargement de ce module (la skin elastic construit `#toolbar-menu` au
   * démarrage), et la rédaction en compte deux (barre d'outils et bas du formulaire).
   * Le clic est arrêté avant le `onclick` natif et les gestionnaires jQuery éventuels.
   *
   * @returns {void}
   */
  #_interceptSendButton() {
    document.addEventListener(
      'click',
      (event) => {
        const button = event.target.closest?.(SEND_BUTTON_SELECTOR);

        if (!button || button.classList.contains('disabled')) return;

        event.preventDefault();
        event.stopImmediatePropagation();

        this.#_sendButton = button;
        this.#_onSendClick(event);
      },
      true,
    );
  }

  /**
   * Interroge le serveur puis envoie le message par le service retenu.
   *
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {Promise<void>}
   */
  async #_onSendClick(event) {
    if (this.#_busy) return;

    this.#_busy = true;
    BnumMessage.SetBusyLoading();

    try {
      const response = await BnumConnector.connect(
        BNUM_PJ_CONNECTORS.test_send,
        {
          params: { _id: this.#_helper.get_env('compose_id') },
        },
      );

      if (response.has_error) throw new Error(JSON.stringify(response.error));

      await this.#_dispatch(response.datas.service, event);
    } catch (error) {
      // Jamais d'envoi silencieux : l'utilisateur est prévenu que la gestion des pièces jointes a échoué.
      console.error('###[bnum_pj] envoi', error);
      BnumMessage.StopBusyLoading();
      BnumMessage.DisplayMessage(
        this.#_helper.getLocalization('test_failed', { plugin: 'bnum_pj' }),
        eMessageType.Error,
      );
      this.#_sendNormally(event);
    } finally {
      BnumMessage.StopBusyLoading();
      this.#_busy = false;
    }
  }

  /**
   * Exécute l'envoi selon la décision du serveur.
   *
   * @param {string} service - Service retenu par le serveur
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {Promise<void>}
   */
  async #_dispatch(service, event) {
    switch (service) {
      case SERVICE.NEXTCLOUD:
        await this.#_sendWithNextcloud(event);
        break;

      case SERVICE.FRANCE_TRANSFERT:
        this.#_delegateToFranceTransfert();
        break;

      case SERVICE.UNMANAGED:
        BnumMessage.DisplayMessage(
          this.#_helper.getLocalization('unmanaged', { plugin: 'bnum_pj' }),
          eMessageType.Warning,
        );
        this.#_sendNormally(event);
        break;

      default:
        this.#_sendNormally(event);
        break;
    }
  }

  /**
   * Convertit les pièces jointes en liens Nextcloud puis envoie le message.
   * En cas d'échec côté serveur, bascule sur France Transfert (s'il est chargé)
   * sans interrompre l'envoi.
   *
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {Promise<void>}
   */
  async #_sendWithNextcloud(event) {
    // Le message de chargement ne doit pas rester affiché pendant le choix
    BnumMessage.StopBusyLoading();

    const dest = await choose_folder(
      this.#_helper.get_env('bnum_pj_default_folder'),
      {
        title: this.#_helper.getLocalization('oversize_title', {
          plugin: 'bnum_pj',
        }),
        help: this.#_helper.getLocalization('oversize_help', {
          plugin: 'bnum_pj',
        }),
      },
    );

    BnumMessage.SetBusyLoading();

    // Annulation : retour à la rédaction, rien n'est envoyé ni modifié
    if (dest === null) return;

    const response = await BnumConnector.connect(BNUM_PJ_CONNECTORS.share, {
      params: { _id: this.#_helper.get_env('compose_id'), _dest: dest },
    });

    // Une erreur de transport est traitée comme un échec Nextcloud (repli)
    const result = response.has_error
      ? {
          success: false,
          ft_available: this.#_helper.get_env('bnum_pj_ft_available'),
        }
      : response.datas;

    if (!result.success) {
      this.#_fallback(result.ft_available, event);
      return;
    }

    this.#_appendLinksToBody(result.links, result.expiration);

    for (const link of result.links) {
      this.#_helper.rcmail().remove_from_attachment_list('rcmfile' + link.id);
    }

    // Le message de chargement occupe la même zone : on le retire avant d'afficher le nôtre.
    BnumMessage.StopBusyLoading();
    BnumMessage.DisplayMessage(
      this.#_helper.getLocalization('nc_used', {
        plugin: 'bnum_pj',
        variables: { date: result.expiration },
      }),
      eMessageType.Confirmation,
    );

    // Le circuit d'envoi natif remplace les messages affichés : on laisse le temps de lire.
    await new Promise((resolve) => setTimeout(resolve, SEND_DELAY));

    this.#_sendNormally(event);
  }

  /**
   * Poursuit l'envoi après l'échec de Nextcloud : France Transfert si chargé, sinon envoi classique.
   *
   * @param {boolean} ftAvailable - France Transfert est chargé
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {void}
   */
  #_fallback(ftAvailable, event) {
    if (ftAvailable) {
      BnumMessage.DisplayMessage(
        this.#_helper.getLocalization('nc_fallback', { plugin: 'bnum_pj' }),
        eMessageType.Warning,
      );
      this.#_delegateToFranceTransfert();
    } else {
      BnumMessage.DisplayMessage(
        this.#_helper.getLocalization('nc_failed_no_fallback', {
          plugin: 'bnum_pj',
        }),
        eMessageType.Warning,
      );
      this.#_sendNormally(event);
    }
  }

  /**
   * Délègue l'envoi à France Transfert (fonction globale de mel_france_transfert).
   *
   * @returns {void}
   */
  #_delegateToFranceTransfert() {
    if (typeof window.francetransfert_test_and_send !== 'function') {
      throw new Error(
        'francetransfert_test_and_send() indisponible : le script de mel_france_transfert n\'est pas chargé (cache navigateur ?)',
      );
    }

    window.francetransfert_test_and_send();
  }

  /**
   * Envoie le message par le circuit natif de Roundcube.
   *
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {void}
   */
  #_sendNormally(event) {
    // `rcmail.command()` ignore toute commande tant que l'état « occupé » est actif
    // (program/js/app.js) : il doit être levé avant de déclencher l'envoi natif.
    BnumMessage.StopBusyLoading();

    // `event.currentTarget` est nul une fois le gestionnaire terminé (code asynchrone) :
    // on utilise le bouton mémorisé.
    this.#_helper.rcmail().command('send', '', this.#_sendButton, event);
  }

  /**
   * Ajoute le bloc de liens Nextcloud au début du corps du message (avant le texte, la citation et la signature).
   *
   * @param {Array<{name: string, size: number, url: string}>} links - Liens de partage
   * @param {string} expiration - Date d'expiration affichée
   * @returns {void}
   */
  #_appendLinksToBody(links, expiration) {
    const editor = this.#_helper.rcmail().editor;
    const intro = this.#_helper.getLocalization('nc_links_intro', {
      plugin: 'bnum_pj',
      variables: { date: expiration },
    });

    if (editor.is_html()) {
      const items = links
        .map(
          (link) =>
            `<li style="margin:4px 0"><a href="${escape_html(link.url)}">${escape_html(link.name)}</a> <span style="color:#505050">(${format_size(link.size)})</span></li>`,
        )
        .join('');

      editor.set_content(
        `<div style="border:1px solid #c5ccd3;border-radius:6px;background:#f5f7f9;padding:12px 16px;margin:0 0 16px 0"><p style="margin:0 0 8px 0"><strong>${escape_html(intro)}</strong></p><ul style="margin:0;padding-left:20px">${items}</ul></div><p></p>${editor.get_content({ refresh: false, format: 'html' })}`,
      );
    } else {
      const lines = links
        .map((link) => `- ${link.name} (${format_size(link.size)}) : ${link.url}`)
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
