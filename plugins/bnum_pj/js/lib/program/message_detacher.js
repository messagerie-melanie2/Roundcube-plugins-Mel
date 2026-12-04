import {
  BnumMessage,
  eMessageType,
} from '../../../../mel_metapage/js/lib/classes/bnum_message.js';
import { BnumConnector } from '../../../../mel_metapage/js/lib/helpers/bnum_connections/bnum_connections.js';
import { MelObject } from '../../../../mel_metapage/js/lib/mel_object.js';
import BNUM_PJ_CONNECTORS from '../connectors.js';

/** Identifiant du texte qui explique pourquoi le bouton est inactif. */
const REASON_ID = 'bnum_pj_detach_reason';

/** Commande rcmail déclenchée par l'item du menu « Actions » (skin mel_elastic). */
const DETACH_COMMAND = 'plugin.bnum_pj.detach';

/** Délai (ms) laissé à l'utilisateur pour lire le message de succès avant le rechargement. */
const RELOAD_DELAY = 1500;

/**
 * Bouton « Enregistrer les pièces jointes dans Nextcloud » de la lecture d'un message.
 *
 * Le serveur calcule l'état (variable d'environnement `bnum_pj_detach_state`) : le
 * bouton est actif uniquement si toutes les conditions sont remplies (message ni
 * signé ni chiffré, hors boîte partagée / corbeille / indésirables, Nextcloud
 * disponible avec assez de place). Sinon il reste visible mais inactif, avec la
 * raison affichée à côté (accessibilité : `aria-disabled` plutôt que `disabled`,
 * pour que le bouton et son explication restent atteignables au clavier).
 */
export class MessageDetacher {
  #_busy = false;

  /**
   * @returns {MelObject} Helper d'accès à rcmail, à l'environnement et aux textes
   */
  get #_helper() {
    return MelObject.Empty();
  }

  constructor() {
    this.#_addButton();
  }

  /**
   * Insère le bouton sous la liste des pièces jointes.
   *
   * @returns {void}
   */
  #_addButton() {
    const state = this.#_helper.get_env('bnum_pj_detach_state');
    const list = document.getElementById('attachment-list');

    if (!state || !list || state.reason === 'no_attachments') return;

    // Skin mel_elastic : l'action est un item du menu « Actions » du bloc des pièces jointes
    // (rendu par mel_elastic, état déjà appliqué côté serveur) : pas de bouton dédié.
    if (list.closest('.bnum-attachments')) {
      this.#_bindMenuItem();
      return;
    }

    const disabled = !state.allowed;

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-secondary';
    button.textContent = this.#_helper.getLocalization('detach_button', {
      plugin: 'bnum_pj',
    });
    button.setAttribute('aria-disabled', String(disabled));
    button.addEventListener('click', () => this.#_onClick(button));

    const container = document.createElement('div');
    container.className = 'mt-2';
    container.append(button);

    if (disabled) {
      const reason = document.createElement('p');
      reason.id = REASON_ID;
      reason.className = 'mt-1 mb-0';
      reason.textContent = state.message;

      button.setAttribute('aria-describedby', REASON_ID);
      container.append(reason);
    }

    list.after(container);
  }

  /**
   * Branche l'item « Enregistrer dans Nextcloud » du menu « Actions » sur la commande
   * `plugin.bnum_pj.detach`, déclenchée par le menu.
   *
   * @returns {void}
   */
  #_bindMenuItem() {
    const item = document.querySelector(`bnum-menu-item[data-command="${DETACH_COMMAND}"]`);

    if (!item) return;

    this.#_helper
      .rcmail()
      .register_command(DETACH_COMMAND, () => this.#_onClick(item), true);
  }

  /**
   * Lance l'enregistrement dans Nextcloud puis le détachement.
   *
   * @param {HTMLElement} button - Bouton (ou item de menu) activé
   * @returns {Promise<void>}
   */
  async #_onClick(button) {
    if (button.getAttribute('aria-disabled') === 'true' || this.#_busy) return;

    const confirm_text = this.#_helper.getLocalization('detach_confirm', {
      plugin: 'bnum_pj',
    });

    if (!window.confirm(confirm_text)) return;

    this.#_busy = true;
    button.setAttribute('aria-disabled', 'true');
    BnumMessage.SetBusyLoading();

    try {
      const response = await BnumConnector.connect(
        BNUM_PJ_CONNECTORS.save_attachments,
        {
          params: {
            _uid: this.#_helper.get_env('uid'),
            _mbox: this.#_helper.get_env('mailbox'),
          },
        },
      );

      if (response.has_error) throw new Error(JSON.stringify(response.error));

      if (response.datas.success) this.#_onSuccess(response.datas);
      else this.#_onFailure(button, response.datas.error);
    } catch (error) {
      console.error('###[bnum_pj] détachement', error);
      this.#_onFailure(
        button,
        this.#_helper.getLocalization('detach_error', { plugin: 'bnum_pj' }),
      );
    } finally {
      BnumMessage.StopBusyLoading();
    }
  }

  /**
   * Informe l'utilisateur puis recharge le message (son UID a changé).
   *
   * @param {{new_uid: number, mbox: string, folder: string}} result - Réponse du serveur
   * @returns {void}
   */
  #_onSuccess(result) {
    BnumMessage.DisplayMessage(
      this.#_helper.getLocalization('detach_success', {
        plugin: 'bnum_pj',
        variables: { folder: result.folder },
      }),
      eMessageType.Confirmation,
    );

    setTimeout(() => {
      const rcmail = this.#_helper.rcmail();

      if (this.#_helper.get_env('action') === 'preview' && rcmail.is_framed()) {
        this.#_helper.rcmail(true).command('list', result.mbox);
        return;
      }

      rcmail.location_href(
        {
          _task: 'mail',
          _action: 'show',
          _uid: result.new_uid,
          _mbox: result.mbox,
        },
        window,
      );
    }, RELOAD_DELAY);
  }

  /**
   * Affiche l'erreur et réactive le bouton (le message n'a pas été modifié).
   *
   * @param {HTMLButtonElement} button - Bouton cliqué
   * @param {string} message - Message d'erreur à afficher
   * @returns {void}
   */
  #_onFailure(button, message) {
    BnumMessage.DisplayMessage(message, eMessageType.Error);
    button.setAttribute('aria-disabled', 'false');
    this.#_busy = false;
  }
}
