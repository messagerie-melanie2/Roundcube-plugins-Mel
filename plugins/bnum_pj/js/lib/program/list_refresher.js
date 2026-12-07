import { MelObject } from '../../../../mel_metapage/js/lib/mel_object.js';

/** Nom de la méthode exposée sur le rcmail de la liste des messages. */
export const RELOAD_METHOD = 'bnum_pj_reload_and_open';

/**
 * Rafraîchit la liste des messages puis ouvre un message en aperçu.
 *
 * Ce code doit vivre dans la fenêtre de la liste, pas dans l'iframe d'aperçu qui le
 * déclenche : le rafraîchissement vide l'aperçu (son contexte JS est détruit), et un
 * écouteur créé par l'aperçu ne s'exécuterait jamais, voire ferait échouer l'événement
 * `listupdate` pour tous les autres écouteurs. L'aperçu n'appelle donc qu'une méthode
 * de la fenêtre de la liste, sans lui transmettre de fonction.
 */
export class ListRefresher {
  constructor() {
    const rcmail = MelObject.Empty().rcmail();

    rcmail[RELOAD_METHOD] = (mbox, uid, page) =>
      this.#_reloadAndOpen(rcmail, mbox, String(uid), page);
  }

  /**
   * Recharge la liste (en conservant rechelog_if_nothing_usablerche et filtre) et ouvre le message `uid`.
   *
   * Avec une recherche ou un filtre actif, `list_mailbox()` renvoie l'ensemble d'UID mémorisé
   * par le serveur : le nouvel UID n'y figure pas. On refait donc la recherche (`qsearch()` sans
   * argument réexécute la recherche et le filtre en cours). Si le message n'est toujours pas dans
   * la liste (il ne correspond plus au filtre), il est ouvert directement.
   *
   * @param {rcube_webmail} rcmail - rcmail de la liste des messages
   * @param {string} mbox - Dossier IMAP du message
   * @param {string} uid - UID du message à ouvrir
   * @param {number|undefined} page - Page courante de la liste
   * @returns {void}
   */
  #_reloadAndOpen(rcmail, mbox, uid, page) {
    // Roundcube sélectionne (donc ouvre en aperçu) la ligne `list_uid` à la fin du chargement
    rcmail.env.list_uid = uid;

    const open_if_missing = () => {
      rcmail.removeEventListener('listupdate', open_if_missing);

      if (!rcmail.message_list?.rows[uid])
        rcmail.show_message(uid, false, true);
    };

    rcmail.addEventListener('listupdate', open_if_missing);

    if (rcmail.env.search_request) rcmail.qsearch();
    else rcmail.list_mailbox(mbox, page);
  }
}
