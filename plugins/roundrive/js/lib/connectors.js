/**
 * Appels AJAX du plugin roundrive pour les modales de stockage.
 *
 * Tous les échanges passent par l'API `roundrive/file_api` (lecture/création de dossiers)
 * ou par l'action `plugin.roundrive` (enregistrement et pièces jointes), déjà existantes.
 */

/** Action Roundcube de l'API de fichiers. */
const FILE_API_ACTION = 'roundrive/file_api';

/** Action Roundcube des écritures (enregistrer, joindre). */
const PLUGIN_ACTION = 'plugin.roundrive';

/**
 * Appelle l'API de fichiers en lecture.
 *
 * @param {string} method - Méthode de l'API (`folder_list`, `file_list`, `quick_access`)
 * @param {Object<string, string>} [data={}] - Paramètres de la requête
 * @returns {Promise<Object>} Réponse JSON du serveur
 * @throws {Error} Si le serveur répond une erreur
 */
async function get_api(method, data = {}) {
  const response = await $.ajax({
    type: 'GET',
    url: rcmail.url(FILE_API_ACTION),
    data: { ...data, method },
    dataType: 'json',
    cache: false,
  });

  if (response?.status !== 'OK') {
    throw new Error(`[roundrive] ${method} : réponse en erreur`);
  }

  return response;
}

/**
 * Liste les sous-dossiers d'un dossier.
 *
 * @param {string} folder - Chemin complet (racine « Mes fichiers » incluse)
 * @returns {Promise<Array<string>>} Chemins complets des sous-dossiers
 */
export async function list_folders(folder) {
  const response = await get_api('folder_list', { folder });

  return response.result;
}

/**
 * Liste les fichiers (hors dossiers) d'un dossier.
 *
 * @param {string} folder - Chemin complet du dossier
 * @returns {Promise<Array<{key: string, name: string, path: string}>>} Fichiers triés par nom ;
 * `key` est l'identifiant à renvoyer au serveur pour joindre le fichier
 */
export async function list_files(folder) {
  const response = await get_api('file_list', { folder });

  return Object.entries(response.result)
    .filter(([, data]) => !data.isdir)
    .map(([key, data]) => ({ key, name: data.name, path: data.path }))
    .sort((a, b) => a.name.localeCompare(b.name));
}

/**
 * Récupère les dossiers de l'accès rapide.
 *
 * @returns {Promise<Array<{id: string, path: string, label: string, badge: 'recent'|'frequent'}>>}
 * Liste vide si le service est indisponible (l'accès rapide est un confort, pas un prérequis).
 */
export async function get_quick_access() {
  try {
    const response = await get_api('quick_access');

    return response.result;
  } catch (error) {
    console.warn('[roundrive] Accès rapide indisponible', error);
    return [];
  }
}

/**
 * Crée un dossier.
 *
 * @param {string} path - Chemin complet du dossier à créer
 * @returns {Promise<{status: string, path?: string, parent?: string, message?: string}>}
 * Réponse du serveur ; en cas d'échec réseau, `status` vaut `NOK` sans message.
 */
export async function create_folder(path) {
  try {
    // Le serveur applique urldecode() au chemin : on l'encode pour ne pas altérer « % » ou « + ».
    return await $.ajax({
      type: 'POST',
      url: rcmail.url(FILE_API_ACTION),
      data: { method: 'folder_create', folder: encodeURIComponent(path) },
      dataType: 'json',
      cache: false,
    });
  } catch (error) {
    console.error('[roundrive] Création de dossier impossible', error);
    return { status: 'NOK' };
  }
}

/**
 * Enregistre les pièces jointes du message courant dans un dossier.
 *
 * Le serveur répond par des commandes Roundcube (message de confirmation ou d'erreur).
 *
 * @param {Object} request - Paramètres de l'enregistrement
 * @param {string} request.dest - Dossier de destination
 * @param {string} [request.id] - Pièce jointe unique (toutes si absent)
 * @returns {void}
 */
export function save_attachments({ dest, id }) {
  const lock = rcmail.set_busy(true, 'roundrive.saving');
  const request = {
    act: 'save-file',
    source: rcmail.env.mailbox,
    uid: rcmail.env.uid,
    dest,
  };

  if (id) request.id = id;

  rcmail.http_post(PLUGIN_ACTION, request, lock);
}

/**
 * Joint des fichiers du stockage au message en cours de rédaction.
 *
 * @param {Array<string>} files - Identifiants des fichiers (champ `key` de {@link list_files})
 * @returns {void}
 */
export function attach_files(files) {
  const upload_id = new Date().getTime();

  rcmail.add2attachment_list(upload_id, {
    name: '',
    html: `<span>${rcmail.get_label('roundrive.attaching')}</span>`,
    classname: 'uploading',
    complete: false,
  });

  rcmail.http_post(PLUGIN_ACTION, {
    act: 'attach-file',
    files,
    id: rcmail.env.compose_id,
    uploadid: upload_id,
  });
}

/**
 * Récupère les identifiants de partage de fichiers pour les insérer en lien.
 *
 * @param {Array<string>} files - Identifiants des fichiers (champ `key` de {@link list_files})
 * @returns {Promise<Array<{name: string, id: string}>>} Nom et identifiant Nextcloud de chaque fichier
 */
export async function get_file_links(files) {
  const data = await $.ajax({
    type: 'POST',
    url: rcmail.url(PLUGIN_ACTION),
    data: { act: 'attach-link', files },
    dataType: 'json',
  });

  return typeof data === 'string' ? JSON.parse(data) : data;
}
