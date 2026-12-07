import { MelObject } from '../../../mel_metapage/js/lib/mel_object.js';
import { ComposeSender } from './program/compose_sender.js';
import { ListRefresher } from './program/list_refresher.js';
import { MessageDetacher } from './program/message_detacher.js';

/**
 * Point d'entrée du plugin bnum_pj.
 *
 * Active la conversion des pièces jointes en liens à la rédaction, et le bouton
 * d'enregistrement dans Nextcloud à la lecture d'un message.
 */
export class BnumPj extends MelObject {
  /**
   * Constructeur de la classe BnumPj.
   */
  constructor() {
    super();
    // Le DOM (bouton « Envoyer », liste des pièces jointes) doit être présent.
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', () => this.#_start(), {
        once: true,
      });
    } else {
      this.#_start();
    }
  }

  /**
   * Démarre la fonctionnalité correspondant à l'action courante.
   *
   * @returns {void}
   */
  #_start() {
    switch (this.get_env('action')) {
      case 'compose':
        new ComposeSender();
        break;

      case 'show':
      case 'preview':
        new MessageDetacher();
        break;

      // Liste des messages : reçoit la demande de rafraîchissement de l'aperçu
      case '':
      case 'index':
      case undefined:
        new ListRefresher();
        break;

      default:
        break;
    }
  }
}

new BnumPj();
