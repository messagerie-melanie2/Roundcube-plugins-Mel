import { MelObject } from '../../../mel_metapage/js/lib/mel_object.js';
import { AttachDialog } from './program/attach_dialog.js';
import { SaveDialog } from './program/save_dialog.js';

/** Plugin propriétaire des libellés. */
const PLUGIN = 'roundrive';

/** Clé du libellé de la racine du stockage (« Mes fichiers »). */
const ROOT_LABEL_KEY = 'files';

/**
 * Point d'entrée des modales de stockage (design system bnum, skin mel_elastic).
 *
 * Chargé à la demande par `runModule('roundrive')` depuis les points d'ouverture historiques
 * de `roundrive.js`, qui gardent leur signature (utilisée aussi par `bnum_pj`).
 */
export class RoundriveStorage extends MelObject {
  /**
   * Ouvre « Enregistrer dans le stockage ».
   *
   * @param {Object} [options] - Options
   * @param {string} [options.attachment_id] - Pièce jointe unique (toutes si absent)
   * @param {string} [options.default_folder] - Dossier à présélectionner
   * @param {function(string): void} [options.on_select] - Remplace l'enregistrement natif
   * @param {function(): void} [options.on_cancel] - Appelé si l'utilisateur annule
   * @returns {Promise<void>}
   */
  openSaveDialog(options = {}) {
    return new SaveDialog({ ...options, ...this.#_getDialogContext() }).open();
  }

  /**
   * Ouvre « Joindre des fichiers depuis le stockage ».
   *
   * @returns {Promise<void>}
   */
  openAttachDialog() {
    return new AttachDialog(this.#_getDialogContext()).open();
  }

  /**
   * @returns {{root_path: string, t: function(string, Object=): string}} Contexte commun aux modales
   */
  #_getDialogContext() {
    return {
      root_path: this.gettext(ROOT_LABEL_KEY, PLUGIN),
      t: (key, vars = {}) =>
        Object.entries(vars).reduce(
          (text, [name, value]) => text.replaceAll(`$${name}`, String(value)),
          this.gettext(key, PLUGIN),
        ),
    };
  }
}
