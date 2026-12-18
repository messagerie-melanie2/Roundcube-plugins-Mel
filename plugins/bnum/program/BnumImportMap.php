<?php
declare(strict_types = 1);

/**
 * Génère l'import map (`<script type="importmap">`) des modules JavaScript.
 *
 * Un module ESM chargé via une balise PHP, un `import` statique ou un
 * `import()` dynamique doit résoudre vers UNE seule URL versionnée, sinon le
 * navigateur le charge et l'exécute autant de fois qu'il y a d'URLs distinctes
 * (`a.js`, `a.js?v=X.X.X`, `a.js?v=26.11.2026…`).
 *
 * L'import map associe chaque fichier ESM à son URL canonique : la version
 * n'est ajoutée qu'ici, c'est la seule source de vérité.
 *
 * `build.php` la génère une fois par build (le scan lit chaque fichier) ; le runtime ne
 * fait alors que poser le préfixe d'URL des assets. Le scan à l'exécution reste le repli.
 */
final readonly class BnumImportMap
{
    /** Dossiers jamais scannés (librairies tierces non ESM du projet). Lu aussi par `build.php`. */
    public const array IGNORED_DIRECTORIES = ['external', 'node_modules', 'vendor'];

    /**
     * Dossiers scannés, relatifs à la racine : tous les plugins (leurs `js/`, `skins/`, `modules/`…)
     * et la skin. Un module hors de ces dossiers serait chargé sans version, ou sous une seconde URL.
     *
     * @var string[]
     */
    public const array DIRECTORIES = ['plugins', 'skins/mel_elastic'];

    /** Profondeur maximale du scan : borne les boucles de liens symboliques. */
    private const int MAX_SCAN_DEPTH = 16;

    /** Balises d'ouverture et de fermeture de l'import map. */
    public const string TAG_OPENING = '<script type="importmap">';
    public const string TAG_CLOSING = '</script>';

    /**
     * Remplace, dans l'import map générée au build, le préfixe d'URL des assets (`/`, `/recette/`…).
     * Ce préfixe dépend de l'environnement, pas du build : il est posé à l'exécution.
     */
    public const string ASSET_PREFIX_PLACEHOLDER = '__BNUM_ASSET_PREFIX__';

    /** Dossier, relatif au plugin `bnum`, où `build.php` écrit l'import map. */
    private const string GENERATED_DIRECTORY = 'generated';

    /**
     * Détecte une syntaxe ESM : `import` / `export` en début de ligne, ou après `;` / `}` (code minifié,
     * où tout tient sur une ligne). `import(` dynamique et `importScripts(` ne comptent pas : un script
     * classique peut les utiliser.
     */
    private const string ESM_PATTERN = '/(?:^|[;}\n])\s*(?:import\b\s*(?:[{*"\'\w$]|\.meta)|export\b\s*(?:[{*]|default\b|const\b|let\b|var\b|function\b|class\b|async\b))/';

    /** @var string Racine de l'installation, avec slash final. */
    private string $root_directory;

    /** @var Closure(string): string Transforme `plugins/x/js/a.js` (relatif à la racine) en URL telle que le navigateur la résout. */
    private Closure $url_resolver;

    /**
     * @param string[]                 $directories    Dossiers à scanner, relatifs à la racine (ex. `plugins/bnum/js`, `skins/mel_elastic`)
     * @param string                   $root_directory Racine de l'installation
     * @param string                   $version        Jeton de version (ex. `26.11.20260217090401`)
     * @param Closure(string): string  $url_resolver   Résout un chemin relatif à la racine en URL
     */
    public function __construct(
        private array $directories,
        string $root_directory,
        private string $version,
        Closure $url_resolver
    ) {
        $this->root_directory = rtrim($root_directory, '/') . '/';
        $this->url_resolver = $url_resolver;
    }

    /**
     * Construit la table URL source → URL versionnée.
     *
     * @return array<string, string> Table triée par clé (sortie déterministe)
     */
    #[\NoDiscard("la table construite est le seul résultat de cet appel")]
    public function build_map(): array
    {
        $imports = [];

        foreach ($this->directories as $directory) {
            foreach ($this->list_module_files($directory) as $relative_path) {
                $url = ($this->url_resolver)($relative_path);
                $imports[$url] = $url . self::version_query($this->version);
            }
        }

        ksort($imports);

        return $imports;
    }

    /**
     * Query de version d'une URL de module : seul endroit où la forme `?v=` est définie.
     *
     * @param string $version Jeton de version (ex. `26.11.20260217090401`)
     *
     * @return string Query, avec son `?` initial (ex. `?v=26.11.20260217090401`)
     */
    #[\NoDiscard("la query est le seul résultat de cet appel : l'ignorer produit une URL de module sans version")]
    public static function version_query(string $version): string
    {
        return '?v=' . rawurlencode($version);
    }

    /**
     * Rend la balise `<script type="importmap">` prête à être injectée.
     *
     * @return string Balise HTML, chaîne vide si aucun module n'a été trouvé
     */
    #[\NoDiscard("la balise rendue n'est pas affichée par cette méthode : elle doit être injectée dans la page")]
    public function render(): string
    {
        $imports = $this->build_map();

        if (count($imports) === 0) {
            return '';
        }

        $json = json_encode(['imports' => $imports], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return self::TAG_OPENING . $json . self::TAG_CLOSING;
    }

    /**
     * Chemin du fichier d'import map généré au build pour une version donnée.
     *
     * La version est dans le nom du fichier : PHP ne lit que celui qui correspond à sa propre
     * version, sans avoir à en comparer le contenu. Un fichier d'un autre build n'est jamais lu.
     *
     * @param string $plugin_directory Dossier du plugin `bnum`
     * @param string $version          Jeton de version (ex. `26.11.20261217132800`)
     *
     * @return string|null Chemin, ou null si la version contient des caractères inattendus
     */
    #[\NoDiscard("le chemin est le seul résultat de cet appel")]
    public static function generated_path(string $plugin_directory, string $version): ?string
    {
        if (preg_match('/\A[0-9A-Za-z._-]+\z/', $version) !== 1) {
            return null;
        }

        return rtrim($plugin_directory, '/') . '/' . self::GENERATED_DIRECTORY . '/importmap.' . $version . '.html';
    }

    /**
     * Pose le préfixe d'URL des assets dans une import map générée au build.
     *
     * @param string $template Balise lue depuis le fichier généré
     * @param string $prefix   Préfixe d'URL, tel que résolu pour la requête (ex. `/recette/`, `./`)
     *
     * @return string|null Balise prête à injecter, ou null si le gabarit est invalide (tronqué, autre format)
     */
    #[\NoDiscard("la balise est le seul résultat de cet appel : null signifie que le gabarit est inutilisable")]
    public static function apply_asset_prefix(string $template, string $prefix): ?string
    {
        if (!str_starts_with($template, self::TAG_OPENING)
            || !str_ends_with($template, self::TAG_CLOSING)
            || !str_contains($template, self::ASSET_PREFIX_PLACEHOLDER)) {
            return null;
        }

        $escaped = json_encode($prefix, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);

        if ($escaped === false) {
            return null;
        }

        return str_replace(self::ASSET_PREFIX_PLACEHOLDER, substr($escaped, 1, -1), $template);
    }

    /**
     * Date de dernière modification (timestamp) du JavaScript le plus récent des dossiers scannés.
     *
     * Sert de jeton de version en développement : il change dès qu'un fichier change, donc le
     * navigateur recharge les modules modifiés. Parcours sans lecture de contenu (stat seulement).
     *
     * @return int Timestamp, 0 si aucun fichier n'est trouvé
     */
    #[\NoDiscard("la date est le seul résultat de cet appel")]
    public function get_latest_modification_time(): int
    {
        $latest = 0;

        foreach ($this->directories as $directory) {
            foreach ($this->list_module_files($directory, false) as $relative_path) {
                $modified_at = filemtime($this->root_directory . $relative_path);

                if ($modified_at !== false && $modified_at > $latest) {
                    $latest = $modified_at;
                }
            }
        }

        return $latest;
    }

    /**
     * Liste les fichiers ESM d'un dossier, relatifs à la racine de l'installation.
     *
     * @param string $directory    Dossier relatif à la racine
     * @param bool   $modules_only true : seuls les modules ESM (lit chaque fichier) ; false : tout `.js` source (aucune lecture)
     *
     * @return string[] Chemins du type `plugins/mel_metapage/js/lib/a.js`
     */
    private function list_module_files(string $directory, bool $modules_only = true): array
    {
        $js_directory = $this->root_directory . trim($directory, '/');

        if (!is_dir($js_directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                // Les plugins sont souvent des liens symboliques : sans FOLLOW_SYMLINKS leur contenu serait ignoré
                new RecursiveDirectoryIterator($js_directory, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS),
                fn(SplFileInfo $item): bool => $item->isDir()
                    ? !in_array($item->getFilename(), self::IGNORED_DIRECTORIES, true)
                    : ($modules_only ? $this->is_module_file($item) : $this->is_script_file($item))
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD // Un sous-dossier illisible est ignoré, il ne casse pas la page
        );
        $iterator->setMaxDepth(self::MAX_SCAN_DEPTH);

        $files = [];
        foreach ($iterator as $item) {
            $files[] = substr($item->getPathname(), strlen($this->root_directory));
        }

        return $files;
    }

    /**
     * Indique si le fichier est un JavaScript source (`.js`, hors `.min.js`).
     */
    private function is_script_file(SplFileInfo $file): bool
    {
        $name = $file->getFilename();

        return str_ends_with($name, '.js') && !str_ends_with($name, '.min.js');
    }

    /**
     * Indique si le fichier est un module ESM source (hors `.min.js`).
     */
    private function is_module_file(SplFileInfo $file): bool
    {
        if (!$this->is_script_file($file)) {
            return false;
        }

        $content = file_get_contents($file->getPathname());

        if (!is_string($content)) {
            return false;
        }

        // preg_match() rend false en cas d'erreur PCRE (fichier minifié de plusieurs centaines de Ko sur une
        // seule ligne) : on déclare alors le module. Une entrée en trop est sans effet ; une entrée manquante
        // laisse l'import sans version et recrée un doublon.
        return preg_match(self::ESM_PATTERN, $content) !== 0;
    }
}
