import { EMPTY_STRING } from '../../../mel_metapage/js/lib/constants/constants.js';
import { Connector } from '../../../mel_metapage/js/lib/helpers/bnum_connections/connector.js';

/**
 * Connecteurs du plugin bnum_pj.
 *
 * À utiliser avec `BnumConnector.connect(connecteur, { params })`. Les appels
 * passent par jQuery, donc l'en-tête CSRF de Roundcube est ajouté automatiquement.
 *
 * @module BnumPj/Connectors
 */
const BNUM_PJ_CONNECTORS = {
  /**
   * Demande au serveur quel service doit envoyer les pièces jointes
   * (`none`, `nextcloud`, `francetransfert` ou `unmanaged`).
   * `_inline` : identifiants (séparés par des virgules) des pièces jointes affichées dans le corps, à ne pas compter.
   * @type {Connector<{_id: string, _inline: string}, {service: string}>}
   */
  test_send: Connector.Create('mail', 'plugin.bnum_pj_test', {
    type: Connector.enums.type.post,
    needed: {
      _id: EMPTY_STRING,
      _inline: EMPTY_STRING,
    },
  }),
  /**
   * Envoie les pièces jointes dans Nextcloud et récupère les liens de partage.
   * @type {Connector<{_id: string, _dest: string, _inline: string}, {success: boolean, ft_available?: boolean, links?: Array<{id: string, name: string, size: number, url: string}>, expiration?: string}>}
   */
  share: Connector.Create('mail', 'plugin.bnum_pj_share', {
    type: Connector.enums.type.post,
    needed: {
      _id: EMPTY_STRING,
      _dest: EMPTY_STRING,
      _inline: EMPTY_STRING,
    },
  }),
  /**
   * Enregistre les pièces jointes d'un message dans Nextcloud puis les détache.
   * @type {Connector<{_uid: number|string, _mbox: string, _dest: string}, {success: boolean, error?: string, new_uid?: number, mbox?: string, count?: number, folder?: string}>}
   */
  save_attachments: Connector.Create('mail', 'plugin.bnum_pj_save_attachments', {
    type: Connector.enums.type.post,
    needed: {
      _uid: EMPTY_STRING,
      _mbox: EMPTY_STRING,
      _dest: EMPTY_STRING,
    },
  }),
};

export default BNUM_PJ_CONNECTORS;
