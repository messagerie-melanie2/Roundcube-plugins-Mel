<?php 
declare(strict_types = 1);
if (!defined('EMPTY_STRING')) {
    define('EMPTY_STRING', '');
}

if (!defined('FORCE_CALENDAR_DRIVER')) {
    define('FORCE_CALENDAR_DRIVER', '_____env_force_calendar_driver_____');
}

include_once 'bnum_plugin.php';
include_once __DIR__ . '/program/BnumImportMap.php';

/**
 * Plugin Roundcube bnum
 *
 * Hooks utilisés :
 * - refresh      : gestion du cookie « once per day »
 * - logout_after : nettoyage des cookies à la déconnexion
 * - send_page    : injection de l'import map des modules JS (une seule URL par module),
 *                  de la version des scripts (`<meta name="bnum-script-version">`) et,
 *                  en `devel_mode`, journalisation des URL de module non canoniques
 */
class bnum extends bnum_plugin {
  public $task = '.*';

  /**
   * Nom de la balise `<meta>` qui porte la version des scripts (lue par le loader de mel_metapage).
   */
  public const string SCRIPT_VERSION_META = 'bnum-script-version';

  /**
   * Suffixe provisoire des modules inclus via `include_module()` / `include_component()`.
   *
   * Il empêche le core d'ajouter `?s=<mtime>` à l'URL ; mel_metapage le remplace par la query
   * de version canonique avant l'envoi de la page (voir `module_version_query()`).
   */
  public const string PENDING_MODULE_MARKER = '/scriptType:module';

  /** Chemin sonde : sert à déduire le préfixe d'URL des assets de la requête (`asset_url`). */
  private const string ASSET_PROBE_PATH = 'plugins/';

  /** Jeton dynamique, mémorisé pour la requête (voir `get_script_version()`). */
  private static ?string $dynamic_script_version = null;

  /**
   * Initialise le plugin.
   */
  public function init() {
    if (self::IsCalendarDriverForced()) self::UnforceCalendarDriver();

    $this->load_config();

    $isLogged = $this->rc()->user->ID && $this->rc()->task !== 'login';
    if($_SERVER['REQUEST_METHOD'] === 'GET' && $isLogged) {
      try {
        $this->load_script_module('main', '/js/');
      }catch(Error $_) {}
    }

    $this->add_hook('refresh', [$this, 'hook_refresh']);
    $this->add_hook('logout_after', [$this, 'hook_logout_after']);
    $this->add_hook('send_page', [$this, 'hook_send_page']);

    if ($this->is_bnum_task())
      $this->register_action('plugin.bnum_after', [$this, 'action_after']);
  }

  /**
   * Gestion du cookie once per day en php et JS
   */
  public function hook_refresh(array $args): array {
    if(!isset($_COOKIE['once_per_day'])) {
      setcookie('once_per_day', 'true', time()+60*60*24);
      $this->exec_hook('once_per_day');

      $this->rc()->output->command('plugin.local_once_per_day');
    }

    return $args;
  }

  /**
   * Injecte la version des scripts et l'import map juste après `<head>`, avant tout `<script type="module">`.
   *
   * Une seule import map par document : les navigateurs plus anciens ignorent les suivantes.
   * La version est aussi posée dans une balise `<meta>` (et non dans `rcmail.env`) : les pages
   * « framed » de Roundcube n'émettent pas leur propre `env`, alors que ce hook couvre tout document HTML.
   *
   * @param array{content: string} $args Contenu HTML final de la page
   *
   * @return array{content: string} Contenu avec la version et l'import map
   */
  public function hook_send_page(array $args): array {
    $content = $args['content'] ?? null;

    if (!is_string($content)) return $args;

    if ($this->rc()->config->get('devel_mode')) $this->log_non_canonical_modules($content);

    if (preg_match('/<head(?:\s[^>]*)?>/i', $content, $head, PREG_OFFSET_CAPTURE) !== 1) return $args;

    $head_prefix = $this->build_head_prefix($content);
    if ($head_prefix === '') return $args;

    $insert_at = $head[0][1] + strlen($head[0][0]);
    $args['content'] = substr_replace($content, "\n" . $head_prefix, $insert_at, 0);

    return $args;
  }

  /**
   * Construit les balises à insérer en tête de `<head>` : version des scripts puis import map.
   *
   * @param string $content Contenu HTML de la page
   *
   * @return string Balises, ou chaîne vide si tout est déjà présent
   */
  #[\NoDiscard("les balises construites doivent être insérées dans la page")]
  private function build_head_prefix(string $content): string {
    $tags = EMPTY_STRING;

    if (stripos($content, 'name="' . self::SCRIPT_VERSION_META . '"') === false) {
      $tags .= '<meta name="' . self::SCRIPT_VERSION_META . '" content="' . rcube::Q(self::get_script_version()) . '">';
    }

    if (stripos($content, 'type="importmap"') === false) {
      $tags .= $this->get_import_map_tag();
    }

    return $tags;
  }

  /**
   * Journalise (niveau WARN) les modules dont l'URL n'a pas la query de version canonique.
   *
   * Une URL de module différente de celle de l'import map crée une seconde instance du module.
   * Contrôle réservé au `devel_mode` : il parcourt le HTML final de chaque page.
   *
   * @param string $content Contenu HTML de la page
   *
   * @return void
   */
  private function log_non_canonical_modules(string $content): void {
    $canonical_suffix = self::module_version_query();

    $module_urls = [];
    foreach ($this->list_html_tags($content, 'script') as $tag) {
      if (preg_match('/\btype=["\']?module\b/i', $tag) === 1) $module_urls[] = $this->get_tag_attribute($tag, 'src');
    }
    foreach ($this->list_html_tags($content, 'link') as $tag) {
      if (preg_match('/\brel=["\']?modulepreload\b/i', $tag) === 1) $module_urls[] = $this->get_tag_attribute($tag, 'href');
    }

    foreach ($module_urls as $url) {
      // Module inline (pas d'URL), ressource externe, ou marqueur que mel_metapage remplacera plus tard : hors périmètre
      if ($url === EMPTY_STRING || str_contains($url, '//') || str_ends_with($url, self::PENDING_MODULE_MARKER)) continue;

      if (!str_ends_with($url, $canonical_suffix)) {
        mel_logs::gi()->log(\MelLogs\LogLevel::Warn, "[bnum] URL de module sans la version canonique « $canonical_suffix » : $url");
      }
    }
  }

  /**
   * Liste les balises ouvrantes d'un nom donné dans un contenu HTML.
   *
   * @param string $content  Contenu HTML
   * @param string $tag_name Nom de la balise (ex. `script`)
   *
   * @return string[] Balises ouvrantes complètes (ex. `<script src="a.js" type="module">`)
   */
  #[\NoDiscard("la liste des balises est le seul résultat de cet appel")]
  private function list_html_tags(string $content, string $tag_name): array {
    preg_match_all('/<' . $tag_name . '\b[^>]*>/i', $content, $matches);

    return $matches[0];
  }

  /**
   * Lit la valeur d'un attribut (entre guillemets) dans une balise ouvrante.
   *
   * @param string $tag       Balise ouvrante
   * @param string $attribute Nom de l'attribut
   *
   * @return string Valeur décodée, ou chaîne vide si l'attribut est absent
   */
  #[\NoDiscard("la valeur lue est le seul résultat de cet appel")]
  private function get_tag_attribute(string $tag, string $attribute): string {
    if (preg_match('/\b' . $attribute . '=(["\'])(.*?)\1/i', $tag, $found) !== 1) return EMPTY_STRING;

    return html_entity_decode($found[2]);
  }

  public function hook_logout_after(array $args): array {

    unset($_COOKIE['once_per_day']);
    rcube_utils::setcookie('once_per_day', '-del-', time() - 60);
    rcube_utils::setcookie('popup_msg_enrollment', '-del-', time() - 60);

    return $args;
  }

  /**
   * Gestion lors de la première connexion pour ne pas doubler les actions au premier refresh
   */
  public function action_after(): void { 
    $valid = true;

    try {
      unset($_COOKIE['once_per_day']);
      $this->hook_refresh([]);
    } catch (\Throwable $th) {
      $valid = $th;
    }

    $this->set_env('action_after.once_per_day_data', ['valid' => $valid === true, 'error' => $valid !== true ? $valid : null]);
  }

  /**
   * Retourne la balise import map.
   *
   * Ordre de résolution (hors mode dynamique, voir `is_dynamic_script_version()`, où le scan est refait
   * à chaque requête pour voir les nouveaux modules sans build) :
   * 1. le fichier généré par `build.php` pour la version courante : un seul fichier lu, aucun scan ;
   * 2. à défaut (build non lancé, `version.php` périmé en OPcache) : le scan, mis en cache dans `temp_dir`.
   *
   * Tous les plugins sont couverts (pas seulement ceux chargés par la requête) : un module d'un
   * plugin non chargé peut être importé depuis un autre ; sans entrée dans la map il serait
   * chargé sans version ou sous une seconde URL.
   *
   * @return string Balise `<script type="importmap">` ou chaîne vide
   */
  #[\NoDiscard("la balise n'est pas affichée par cette méthode : elle doit être injectée dans la page")]
  private function get_import_map_tag(): string {
    $version = self::get_script_version();
    $resolver = fn(string $path): string => $this->to_import_map_url($this->rc()->output->asset_url($path));
    $use_cache = !self::is_dynamic_script_version();

    if ($use_cache) {
      $generated = $this->read_generated_import_map($version, $resolver);
      if ($generated !== null) return $generated;

      mel_logs::gi()->log(\MelLogs\LogLevel::Warn, "[bnum] import map générée par build.php introuvable ou invalide pour la version $version : repli sur le scan à l'exécution");
    }

    $directories = BnumImportMap::DIRECTORIES;
    $cache_file = rtrim((string) $this->rc()->config->get('temp_dir'), '/') . '/bnum_importmap_' . md5($version . $resolver(self::ASSET_PROBE_PATH) . implode(',', $directories)) . '.html';

    if ($use_cache && is_file($cache_file)) {
      $cached = file_get_contents($cache_file);
      if (is_string($cached) && str_starts_with($cached, BnumImportMap::TAG_OPENING) && str_ends_with($cached, BnumImportMap::TAG_CLOSING)) return $cached;
    }

    $import_map = (new BnumImportMap($directories, RCUBE_INSTALL_PATH, $version, $resolver))->render();

    if ($use_cache && $import_map !== '') $this->write_import_map_cache($cache_file, $import_map);

    return $import_map;
  }

  /**
   * Lit l'import map générée au build et y pose le préfixe d'URL des assets de la requête.
   *
   * Le préfixe (`/`, `/recette/`…) varie selon l'environnement alors que le build est unique : le fichier
   * contient un marqueur, remplacé ici. Le préfixe est déduit de `asset_url()` sur un chemin sonde.
   *
   * @param string                  $version  Jeton de version (nom du fichier à lire)
   * @param Closure(string): string $resolver Résout un chemin relatif à la racine en URL de clé d'import map
   *
   * @return string|null Balise prête à injecter, ou null si aucun fichier exploitable n'existe
   */
  #[\NoDiscard("null signifie qu'il faut se replier sur le scan à l'exécution")]
  private function read_generated_import_map(string $version, Closure $resolver): ?string {
    $path = BnumImportMap::generated_path(__DIR__, $version);
    if ($path === null || !is_file($path)) return null;

    $template = file_get_contents($path);
    if (!is_string($template)) return null;

    $probe = $resolver(self::ASSET_PROBE_PATH);
    if (!str_ends_with($probe, self::ASSET_PROBE_PATH)) return null;

    $prefix = substr($probe, 0, -strlen(self::ASSET_PROBE_PATH));

    return BnumImportMap::apply_asset_prefix($template, $prefix);
  }

  /**
   * Écrit le cache du repli de façon atomique : un lecteur voit l'ancien fichier ou le nouveau, jamais un fichier tronqué.
   *
   * @param string $cache_file Chemin du cache
   * @param string $import_map Balise à mémoriser
   *
   * @return void
   */
  private function write_import_map_cache(string $cache_file, string $import_map): void {
    if (!is_writable(dirname($cache_file))) return;

    $temporary_file = $cache_file . '.' . getmypid() . '.tmp';

    if (file_put_contents($temporary_file, $import_map, LOCK_EX) === false) return;

    if (!rename($temporary_file, $cache_file)) unlink($temporary_file);
  }

  /**
   * Indique si le jeton de version suit les modifications des fichiers (développement).
   *
   * Actif avec l'option `bnum_dynamic_script_version` ou en `devel_mode`. En développement `BUILD` ne
   * change jamais (aucun `build.php`) : sans cela le navigateur garde les modules en cache un mois.
   * Ce mode relit aussi l'import map à chaque requête, pour voir les nouveaux modules sans build.
   *
   * @return bool true si le jeton doit être dynamique
   */
  #[\NoDiscard("le mode est le seul résultat de cet appel")]
  public static function is_dynamic_script_version(): bool {
    $config = rcmail::get_instance()->config;

    return (bool) ($config->get('bnum_dynamic_script_version', false) || $config->get('devel_mode', false));
  }

  /**
   * Jeton de version des scripts : le même que celui écrit par `build.php`.
   *
   * En mode dynamique (voir `is_dynamic_script_version()`) : `<version>.dev<date du JS le plus récent>`,
   * calculé une fois par requête pour que balises, import map et `<meta>` restent identiques.
   *
   * Public : les balises `<script type="module">` émises en PHP doivent porter exactement ce
   * jeton, sans dépendre de l'import map (préchargement du navigateur avant son application).
   */
  #[\NoDiscard("la version est le seul résultat de cet appel")]
  public static function get_script_version(): string {
    if (!class_exists('Version')) include_once RCUBE_INSTALL_PATH . 'version.php';

    if (!self::is_dynamic_script_version()) return Version::VERSION . '.' . Version::BUILD;

    return self::$dynamic_script_version ??= Version::VERSION . '.dev' . self::get_latest_script_modification_time();
  }

  /**
   * Date de modification du JavaScript le plus récent de l'installation.
   *
   * @return int Timestamp
   */
  #[\NoDiscard("la date est le seul résultat de cet appel")]
  private static function get_latest_script_modification_time(): int {
    $import_map = new BnumImportMap(BnumImportMap::DIRECTORIES, RCUBE_INSTALL_PATH, EMPTY_STRING, fn(string $path): string => $path);

    return $import_map->get_latest_modification_time();
  }

  /**
   * Query de version canonique d'une URL de module (ex. `?v=26.11.20260217090401`).
   *
   * Même forme que celle de l'import map : une URL de module doit la porter exactement,
   * sinon le navigateur charge le module sous une seconde URL et l'exécute deux fois.
   *
   * @return string Query, avec son `?` initial
   */
  #[\NoDiscard("la query est le seul résultat de cet appel : l'ignorer produit une URL de module sans version")]
  public static function module_version_query(): string {
    return BnumImportMap::version_query(self::get_script_version());
  }

  /**
   * URL canonique d'un module : le chemin suivi de la query de version.
   *
   * À utiliser pour toute balise `<script type="module">` ou `<link rel="modulepreload">` émise en PHP.
   * Les imports écrits dans le JavaScript restent nus : c'est l'import map qui les versionne.
   *
   * @param string $chemin Chemin du module, sans query (ex. `plugins/mon_plugin/js/lib/a.js`)
   *
   * @return string Chemin avec la query de version
   */
  #[\NoDiscard("l'URL canonique est le seul résultat de cet appel : l'ignorer produit une balise de module sans version")]
  public static function module_url(string $chemin): string {
    return $chemin . self::module_version_query();
  }

  /**
   * Une clé d'import map doit être une URL (`/`, `./`, `../`), pas un spécificateur « nu ».
   */
  private function to_import_map_url(string $url): string {
    return in_array($url[0], ['/', '.'], true) || str_contains($url, '://') ? $url : './' . $url;
  }

    /**
   * Force l'utilisation du driver calendrier en définissant une variable d'environnement.
   */
  public static function ForceCalendarDriver() : void {
    $_ENV[FORCE_CALENDAR_DRIVER] = true;
  }

  /**
   * Retire le forçage du driver calendrier en supprimant la variable d'environnement.
   */
  public static function UnforceCalendarDriver() : void {
    unset($_ENV[FORCE_CALENDAR_DRIVER]);
  }

  /**
   * Vérifie si le driver calendrier est actuellement forcé.
   * 
   * @return bool true si le driver est forcé, false sinon.
   */
  public static function IsCalendarDriverForced() : bool {
    return $_ENV[FORCE_CALENDAR_DRIVER] === true;
  }
}
