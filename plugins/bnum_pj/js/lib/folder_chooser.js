/**
 * Demande à l'utilisateur le dossier Nextcloud de destination.
 *
 * Réutilise le sélecteur du plugin roundrive (`roundrive_choose_folder`) : un seul
 * dialogue de choix de dossier à maintenir, en rédaction comme en lecture.
 *
 * @param {string} default_folder - Dossier proposé (dernier dossier utilisé ou défaut de configuration)
 * @returns {Promise<?string>} Dossier choisi (chaîne vide si le serveur doit appliquer son défaut),
 * ou `null` si l'utilisateur annule
 *
 * @example
 * const dest = await choose_folder('Pièces jointes reçues');
 * if (dest === null) return;
 */
export function choose_folder(default_folder) {
  if (typeof window.roundrive_choose_folder !== 'function') {
    return Promise.resolve('');
  }

  return new Promise((resolve) => {
    window.roundrive_choose_folder(
      (folder) => resolve(folder),
      default_folder,
      () => resolve(null),
    );
  });
}
