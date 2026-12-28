/**
 * Point d'entrée et de configuration du Design System Bnum.
 *
 * Ordre de démarrage : configuration ({@link DS_CONFIG}) puis bridges ({@link BRIDGES}).
 * Pour ajouter un bridge ou modifier la configuration, ne modifier que les
 * constantes ci-dessous.
 */
import { BnumLog } from '../../plugins/mel_metapage/js/lib/classes/bnum_log.js';
import { MelObject } from '../../plugins/mel_metapage/js/lib/mel_object.js';
import BridgeMail from './design-system/bridges/BridgeMail.js';
import { Config } from './design-system/ds-module-bnum.js';

// ─── Configuration ───────────────────────────────────────────────────────────

/**
 * Niveaux de log du design system (miroir de `LogEnum`, non exporté par le module).
 * @readonly
 * @enum {number}
 */
const DS_LOG_LEVEL = Object.freeze({
  TRACE: 0,
  DEBUG: 1,
  INFO: 2,
  WARN: 3,
  ERROR: 4,
});

/** Plugin portant les libellés du design system (voir `localization/fr_FR.inc`). */
const LOCALIZATION_PLUGIN = 'mel_elastic';

/** Préfixe des clés de libellés dans `fr_FR.inc` (`ds_<clé du design system>`). */
const LOCAL_KEY_PREFIX = 'ds_';

/**
 * Clés de libellés du design system surchargées par la localisation Roundcube.
 * @type {string[]}
 */
const LOCAL_KEYS = [
  'today',
  'tomorrow',
  'day',
  'invalid_date',
  'last_mails',
  'no_mails',
  'last_events',
  'no_events',
  'valid_input',
  'invalid_input',
  'error_field',
  'search_field',
  'active_switch',
  'inactive_switch',
];

// ─── Bridges ─────────────────────────────────────────────────────────────────

/**
 * Bridges démarrés avec le design system, dans l'ordre.
 * `BridgeCommands`, `BridgeEvents` et `BridgeRc` sont des helpers de
 * `BridgeMail` : ils n'ont pas à être listés ici.
 * @type {Array<typeof import("./design-system/bridges/ABridge.js").default>}
 */
const BRIDGES = [BridgeMail];

// ─── Démarrage ───────────────────────────────────────────────────────────────

/**
 * Classe singleton permettant de configurer puis de démarrer le design system.
 * @class
 * @extends MelObject
 */
class DsBridge extends MelObject {
  /**
   * Instance unique de DsBridge (singleton).
   * @type {DsBridge}
   * @private
   */
  static #_instance = null;

  /**
   * Retourne l'instance unique de DsBridge.
   * @returns {DsBridge}
   */
  static get Instance() {
    return (this.#_instance ??= new DsBridge());
  }

  /**
   * Indique si le design system a déjà été démarré.
   * @type {boolean}
   * @private
   */
  #_started = false;

  /**
   * Construit la configuration du design system.
   * Le niveau de log est fourni par le serveur (`ds_console_logging_level`),
   * `ERROR` par défaut ; les libellés viennent de la localisation Roundcube.
   * @returns {Partial<import("./design-system/ds-module-bnum.js").BnumConfigOptions>}
   * @private
   */
  #_buildConfig() {
    const local_keys = {};

    for (const key of LOCAL_KEYS) {
      local_keys[key] = this.getLocalization(`${LOCAL_KEY_PREFIX}${key}`, {
        plugin: LOCALIZATION_PLUGIN,
      });
    }

    return {
      console_logging: true,
      console_logging_level:
        this.get_env('ds_console_logging_level') ?? DS_LOG_LEVEL.ERROR,
      local_keys,
    };
  }

  /**
   * Applique la configuration au design system.
   * @returns {boolean} true si la configuration a été appliquée, false sinon.
   * @private
   */
  #_applyConfig() {
    try {
      Config.Initialize(this.#_buildConfig()).throwIfError();
      return true;
    } catch (error) {
      BnumLog.error('DsBridge/applyConfig', 'Configuration du design system impossible', error);
      return false;
    }
  }

  /**
   * Démarre un bridge sans que son échec n'empêche les suivants.
   * @param {typeof import("./design-system/bridges/ABridge.js").default} bridge
   * @private
   */
  #_startBridge(bridge) {
    try {
      bridge.Start();
    } catch (error) {
      BnumLog.error('DsBridge/startBridge', `Démarrage du bridge ${bridge.name} impossible`, error);
    }
  }

  /**
   * Tente de démarrer le design system : applique la configuration,
   * puis initialise tous les bridges si ce n'est pas déjà fait.
   * @returns {boolean} true si le démarrage a eu lieu, false sinon.
   */
  TryStart() {
    if (this.#_started) return false;

    this.#_started = true;
    this.#_applyConfig();

    for (const bridge of BRIDGES) {
      this.#_startBridge(bridge);
    }

    return true;
  }
}

/**
 * Démarrage automatique du design system à l'import du fichier.
 */
DsBridge.Instance.TryStart();
