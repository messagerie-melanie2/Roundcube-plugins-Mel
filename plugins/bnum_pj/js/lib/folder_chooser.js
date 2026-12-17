import { EMPTY_STRING } from '../../../mel_metapage/js/lib/constants/constants.js';

/**
 * Demande à l'utilisateur le dossier Nextcloud de destination.
 *
 * Réutilise le sélecteur du plugin roundrive (`roundrive_choose_folder`) : un seul
 * dialogue de choix de dossier à maintenir, en rédaction comme en lecture.
 *
 * @param {string} default_folder - Dossier proposé (dernier dossier utilisé ou défaut de configuration)
 * @param {Object} [texts] - Textes de la modale (ceux de roundrive par défaut)
 * @param {string} [texts.title] - Titre
 * @param {string} [texts.help] - Sous-titre explicatif
 * @returns {Promise<?string>} Dossier choisi (chaîne vide si le serveur doit appliquer son défaut),
 * ou `null` si l'utilisateur annule
 *
 * @example
 * const dest = await choose_folder('Pièces jointes reçues');
 * if (dest === null) return;
 */
export function choose_folder(default_folder, texts = {}) {
  if (typeof window.roundrive_choose_folder !== 'function') {
    return Promise.resolve(EMPTY_STRING);
  }

  return new Promise((resolve) => {
    window.roundrive_choose_folder(
      (folder) => resolve(folder),
      default_folder,
      () => resolve(null),
      texts,
    );
  });
}
