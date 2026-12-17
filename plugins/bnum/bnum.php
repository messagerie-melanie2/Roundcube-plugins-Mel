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

  /**
   * Skins dont les modules ESM sont déclarés dans l'import map (relatifs à la racine).
   *
   * @var string[]
   */
  private const array IMPORT_MAP_SKIN_DIRECTORIES = ['skins/mel_elastic'];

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
   * Retourne la balise import map, lue depuis le cache sauf en `devel_mode`.
   *
   * Le cache est indexé par version + chemin des assets + dossiers scannés : il change à chaque build.
   *
   * @return string Balise `<script type="importmap">` ou chaîne vide
   */
  #[\NoDiscard("la balise n'est pas affichée par cette méthode : elle doit être injectée dans la page")]
  private function get_import_map_tag(): string {
    $version = self::get_script_version();
    $resolver = fn(string $path): string => $this->to_import_map_url($this->rc()->output->asset_url($path));
    $directories = $this->list_import_map_directories();

    $cache_file = rtrim((string) $this->rc()->config->get('temp_dir'), '/') . '/bnum_importmap_' . md5($version . $resolver('plugins/') . implode(',', $directories)) . '.html';
    $use_cache = !$this->rc()->config->get('devel_mode');

    if ($use_cache && is_file($cache_file)) {
      $cached = file_get_contents($cache_file);
      if (is_string($cached)) return $cached;
    }

    $import_map = (new BnumImportMap($directories, RCUBE_INSTALL_PATH, $version, $resolver))->render();

    if ($use_cache && $import_map !== '' && is_writable(dirname($cache_file))) {
      file_put_contents($cache_file, $import_map, LOCK_EX);
    }

    return $import_map;
  }

  /**
   * Liste les dossiers scannés : le `js/` de chaque plugin + les skins déclarées.
   *
   * Tous les plugins sont couverts (pas seulement ceux chargés par la requête) : un module d'un
   * plugin non chargé peut être importé depuis un autre ; sans entrée dans la map il serait
   * chargé sous une seconde URL.
   *
   * @return string[] Dossiers relatifs à la racine, triés
   */
  private function list_import_map_directories(): array {
    $plugin_directories = glob(RCUBE_INSTALL_PATH . 'plugins/*/js', GLOB_ONLYDIR) ?: [];
    $directories = array_map(
      fn(string $directory): string => substr($directory, strlen(RCUBE_INSTALL_PATH)),
      $plugin_directories
    );

    $directories = array_merge($directories, self::IMPORT_MAP_SKIN_DIRECTORIES);
    sort($directories);

    return $directories;
  }

  /**
   * Jeton de version des scripts : le même que celui écrit par `build.php`.
   *
   * Public : les balises `<script type="module">` émises en PHP doivent porter exactement ce
   * jeton, sans dépendre de l'import map (préchargement du navigateur avant son application).
   */
  #[\NoDiscard("la version est le seul résultat de cet appel")]
  public static function get_script_version(): string {
    if (!class_exists('Version')) include_once RCUBE_INSTALL_PATH . 'version.php';

    return Version::VERSION . '.' . Version::BUILD;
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
