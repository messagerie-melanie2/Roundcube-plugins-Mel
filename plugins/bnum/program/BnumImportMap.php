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
 */
final readonly class BnumImportMap
{
    /** Dossiers jamais scannés (librairies tierces non ESM du projet). */
    private const array IGNORED_DIRECTORIES = ['external', 'node_modules', 'vendor'];

    /** Détecte une syntaxe ESM en début de ligne (import / export). */
    private const string ESM_PATTERN = '/^\s*(import|export)\b/m';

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

        return '<script type="importmap">' . $json . '</script>';
    }

    /**
     * Liste les fichiers ESM d'un dossier, relatifs à la racine de l'installation.
     *
     * @param string $directory Dossier relatif à la racine
     *
     * @return string[] Chemins du type `plugins/mel_metapage/js/lib/a.js`
     */
    private function list_module_files(string $directory): array
    {
        $js_directory = $this->root_directory . trim($directory, '/');

        if (!is_dir($js_directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($js_directory, FilesystemIterator::SKIP_DOTS),
                fn(SplFileInfo $item): bool => $item->isDir()
                    ? !in_array($item->getFilename(), self::IGNORED_DIRECTORIES, true)
                    : $this->is_module_file($item)
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD // Un sous-dossier illisible est ignoré, il ne casse pas la page
        );

        $files = [];
        foreach ($iterator as $item) {
            $files[] = substr($item->getPathname(), strlen($this->root_directory));
        }

        return $files;
    }

    /**
     * Indique si le fichier est un module ESM source (hors `.min.js`).
     */
    private function is_module_file(SplFileInfo $file): bool
    {
        $name = $file->getFilename();

        if (!str_ends_with($name, '.js') || str_ends_with($name, '.min.js')) {
            return false;
        }

        $content = file_get_contents($file->getPathname());

        return is_string($content) && preg_match(self::ESM_PATTERN, $content) === 1;
    }
}
