import {
  BnumMessage,
  eMessageType,
} from '../../../../mel_metapage/js/lib/classes/bnum_message.js';
import { BnumConnector } from '../../../../mel_metapage/js/lib/helpers/bnum_connections/bnum_connections.js';
import { MelObject } from '../../../../mel_metapage/js/lib/mel_object.js';
import BNUM_PJ_CONNECTORS from '../connectors.js';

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
   * Remplace le comportement natif du bouton « Envoyer ».
   *
   * @returns {void}
   */
  #_interceptSendButton() {
    const button = document.querySelector('#toolbar-menu a.send');

    if (!button) return;

    this.#_sendButton = button;

    // Retire le onclick natif, maintenant et à l'initialisation de rcmail
    // (qui peut se terminer après le chargement de ce module).
    const release_native_send = () => {
      button.removeAttribute('onclick');
      button.onclick = null;
    };

    release_native_send();
    this.#_helper.listen('init', release_native_send);

    button.addEventListener('click', (event) => {
      event.preventDefault();
      this.#_onSendClick(event);
    });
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
      console.error('###[bnum_pj] envoi', error);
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
    const response = await BnumConnector.connect(BNUM_PJ_CONNECTORS.share, {
      params: { _id: this.#_helper.get_env('compose_id') },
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

    BnumMessage.DisplayMessage(
      this.#_helper.getLocalization('nc_used', {
        plugin: 'bnum_pj',
        variables: { date: result.expiration },
      }),
      eMessageType.Confirmation,
    );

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
    window.francetransfert_test_and_send();
  }

  /**
   * Envoie le message par le circuit natif de Roundcube.
   *
   * @param {Event} event - Clic sur le bouton d'envoi
   * @returns {void}
   */
  #_sendNormally(event) {
    // `event.currentTarget` est nul une fois le gestionnaire terminé (code asynchrone) :
    // on utilise le bouton mémorisé.
    this.#_helper.rcmail().command('send', '', this.#_sendButton, event);
  }

  /**
   * Ajoute au corps du message le bloc de liens Nextcloud.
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
            `<li><a href="${escape_html(link.url)}">${escape_html(link.name)}</a> (${format_size(link.size)})</li>`,
        )
        .join('');

      editor.set_content(
        `${editor.get_content({ refresh: false, format: 'html' })}<hr><p>${escape_html(intro)}</p><ul>${items}</ul>`,
      );
    } else {
      const lines = links
        .map((link) => `${link.name} (${format_size(link.size)}) : ${link.url}`)
        .join('\n');

      editor.set_content(
        `${editor.get_content({ refresh: false, format: 'text' })}\n\n-- \n${intro}\n${lines}\n`,
      );
    }
  }
}

/**
 * Échappe une chaîne pour l'insérer dans du HTML.
 *
 * @param {string} text - Texte brut
 * @returns {string} Texte échappé
 */
function escape_html(text) {
  const element = document.createElement('div');
  element.textContent = text;
  return element.innerHTML.replaceAll('"', '&quot;');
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
