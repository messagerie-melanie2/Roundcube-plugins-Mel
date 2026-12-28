<?php

use MelLogs\LogLevel;

require_once __DIR__.'/../bnum/bnum_plugin.php';
require_once __DIR__.'/program/mel_custom_picture.php';
require_once __DIR__.'/program/attachments_renderer.php';

/**
 * Plugin Mel Elastic
 *
 * Ce plugin applique les fichiers CSS spécifiques au skin "mel_elastic" et gère les thèmes, animations, et autres fonctionnalités liées à l'interface utilisateur.
 *
 * Hooks utilisés :
 * - ready               : définit le thème courant
 * - send_page           : injection des web components dans la page
 * - message_load        : (vue message) mémorise la taille des pièces jointes
 * - template_object_messageattachments : (vue message) réécrit la liste des pièces jointes
 *                         en bloc "Pièces jointes" avec menu d'actions
 * - render_mailboxlist  : ⚠️ permet à un plugin tiers de modifier la liste des dossiers
 *                         (name, class, icon...) avant rendu HTML dans my_folder_list_handler().
 *                         Tout plugin qui s'y branche est responsable de l'échappement
 *                         de ses propres valeurs (rcube::Q()) — le renderer par défaut
 *                         échappe déjà ses sorties, mais ne filtre pas les données entrantes.
 * - folder_list_render  : ⚠️ permet à un plugin tiers de remplacer intégralement le
 *                         renderer HTML de l'arbre de dossiers. Un renderer personnalisé
 *                         contourne l'échappement fourni par défaut et doit garantir
 *                         lui-même l'échappement HTML de ses sorties.
 *
 * @package Roundcube-plugins-Mel
 */
class mel_elastic extends bnum_plugin
{
    /**
     * Thème par défaut.
     *
     * @var string
     */
    public const DEFAULT_THEME = 'default';

    /**
     * Tâches associées au plugin.
     *
     * @var string
     */
    public $tasks = '.*';

    /**
     * Instance de rcmail.
     *
     * @var rcmail
     */
    private $rc;

    /**
     * Chemin du skin.
     *
     * @var string
     */
    private $skinPath;

    /**
     * Rendu du bloc des pièces jointes (vue message uniquement).
     *
     * @var mel_attachments_renderer|null
     */
    private $attachments_renderer = null;

    /**
     * Le hook de rendu des pièces jointes est déjà enregistré (message_load peut se répéter).
     *
     * @var bool
     */
    private $attachments_render_registered = false;

    /**
     * Liste des dossiers contenant les fichiers CSS à charger.
     *
     * @var array
     */
    private $cssFolders = ["styles"];

    /** Dossier du design system, relatif au dossier du plugin. */
    private const DESIGN_SYSTEM_PATH = '../../skins/mel_elastic/design-system';

    /** Module JS (bundle) du design system. */
    private const DESIGN_SYSTEM_FILE = 'ds-module-bnum.js';

    /**
     * Liste des fichiers CSS à charger.
     *
     * @var array
     */
    private $css = ["icofont.css", "jquery.datetimepicker.min.css", "mel-icons.css", "material-symbols.css", "design-system/css/global.css", "styles/parts/bridge.css"];

    /**
     * Thème actuellement chargé.
     *
     * @var string
     */
    private $loaded_theme;

    /**
     * Liste des thèmes disponibles.
     *
     * @var array
     */
    private $themes;

    /**
     * Thème par défaut (instance de DefaultTheme).
     *
     * @var DefaultTheme
     */
    private static $default_theme;

    private static $cssTask = [
        "design-system/css/parts/page-columns.css" => ['calendar', 'mail', 'addressbook', 'tasks', 'settings'],
        "styles/parts/bnum.css" => "bnum",
        "styles/parts/mails.css" => "mail",
        "styles/parts/calendar.css" => "calendar",
        "styles/parts/addressbook.css" => "addressbook",
        "styles/parts/settings.css" => "settings",
        "styles/parts/tasks.css" => "tasks",
    ] ;

    /**
     * Initialise le plugin.
     *
     * Charge les configurations, enregistre les hooks et actions, et inclut les fichiers nécessaires.
     *
     * @return void
     */
    function init()
    {
        include_once __DIR__.'/classes/html_table_bnum.php';
        include_once __DIR__.'/program/backgrounds.php';
        $this->skinPath = self::SkinPath();
        $this->rc = rcmail::get_instance();
        if ($this->rc->config->get('skin') == 'mel_elastic')
        {
            $this->load_config();
            $this->add_hook('ready', array($this, 'set_theme'));
            $this->add_hook('send_page', array($this, 'hook_render_page'));
            $this->register_action('update_theme', array($this, 'update_theme'));
            $this->register_action('update_theme_picture', array($this, 'update_theme_picture'));
            $this->register_action('update_custom_picture', array($this, 'update_custom_picture'));
            $this->register_action('toggle_animations', array($this, 'toggleAnimations'));
            $this->load_css();
            $this->include_script('../../skins/mel_elastic/dependencies/linq.js');
            $this->include_script('../../skins/mel_elastic/dependencies/poppers.js');
            $this->include_script('../../skins/mel_elastic/ui.js');
            $this->include_module('elastic_ui.js', '../../skins/mel_elastic', 'foot');
            $this->include_module('mel_elastic_ui.js', '../../skins/mel_elastic', 'foot');
            $this->preload_design_system();
            $this->set_env('ds_console_logging_level', $this->get_design_system_log_level());
            $this->include_component('bnum-design-system.js', '../../skins/mel_elastic', 'mel_elastic');
            $this->include_script('../../skins/mel_elastic/jquery.datetimepicker.full.min.js');
            $this->rc->output->set_env('mel_themes', $this->mep_themes());
            $this->rc->output->set_env('mel_themes_pictures', Background::from_path($this->skinPath.'/images/backgrounds/backgrounds.json'));
            $this->load_folders();
            $this->add_texts('localization/', true);
            $this->rc->output->set_env("button_add", 
                '<div class="mel-add" onclick="¤¤¤">
                    <span style="position:relative">'.$this->gettext('add').'<span class="icofont-plus-circle plus"></span></span>
                </div>'
            );
            $this->rc->output->set_env('animation_enabled', $this->rc->config->get('mel_metapage_animation_state', null));     

            // if ($this->get_current_task() === 'bnum')
            $this->add_handler('defaultpagetitle', [$this, 'handler_default_page_title']);

            if ($this->rc->task == 'mail' && $this->is_index_action() ) {
                $this->add_handler('mailboxlist', [$this, 'my_folder_list_handler']);
            }

            if ($this->rc->task == 'mail' && in_array($this->get_current_action(), ['show', 'preview'])) {
                $this->attachments_renderer = new mel_attachments_renderer($this->rc);
                // Le hook de rendu est enregistré dans message_load (voir hook_attachments_message_load)
                $this->add_hook('message_load', [$this, 'hook_attachments_message_load']);
                $this->include_module_program('attachments_menu.js');
                $this->include_module_program('attachments_list.js');
            }

            if ($this->rc->task === 'bnum') {
                $this->include_stylesheet('/design-system/css/parts/main-page.css');
            }
        }


    }

    /**
     * Précharge le module du design system pour qu'il soit téléchargé dès la lecture du `<head>`,
     * en parallèle du reste, au lieu d'attendre l'exécution des scripts qui le consomment.
     *
     * L'URL doit être strictement identique à celle du `<script type="module">` (voir
     * {@link design_system_url}), sinon le navigateur télécharge le module deux fois.
     *
     * @return void
     */
    private function preload_design_system(): void
    {
        if (!is_object($this->rc->output) || $this->rc->output->type !== 'html') {
            return;
        }

        $this->rc->output->add_header(html::tag('link', [
            'rel' => 'modulepreload',
            'href' => $this->design_system_url(),
            'fetchpriority' => 'high',
        ]));
    }

    /**
     * Niveau de log console du design system, aligné sur le niveau mel_logs de l'utilisateur.
     *
     * Valeurs du `LogEnum` du design system : 0 = TRACE, 1 = DEBUG, 4 = ERROR.
     *
     * @return int Niveau de log console à appliquer côté JS
     */
    private function get_design_system_log_level(): int
    {
        if (mel_logs::is(LogLevel::Trace)) {
            return 0;
        }

        return mel_logs::is(LogLevel::Debug) ? 1 : 4;
    }

    /**
     * URL versionnée du module du design system (même jeton que l'import map de bnum).
     *
     * @return string URL relative, identique pour le préchargement et la balise `<script>`
     */
    private function design_system_url(): string
    {
        return bnum::module_url('plugins/mel_elastic/' . self::DESIGN_SYSTEM_PATH . '/' . self::DESIGN_SYSTEM_FILE);
    }

    /**
     * Hook message_load : mémorise la taille des pièces jointes pour le badge du bloc.
     *
     * @param array $args Arguments du hook (clé `object` : rcube_message)
     *
     * @return array Arguments inchangés
     */
    public function hook_attachments_message_load(array $args): array
    {
        if (isset($args['object']) && $args['object'] instanceof rcube_message) {
            $this->attachments_renderer->register_message($args['object']);
        }

        // Enregistré ici et non dans init() : tous les plugins sont alors initialisés, notre rendu
        // s'exécute donc après ceux de zipdownload, removeattachments... dont il retire les liens.
        // Une seule fois : message_load peut se répéter (messages joints) et le rendu écraserait les tailles.
        if (!$this->attachments_render_registered) {
            $this->add_hook('template_object_messageattachments', [$this, 'hook_attachments_render']);
            $this->attachments_render_registered = true;
        }

        return $args;
    }

    /**
     * Hook template_object_messageattachments : met en forme le bloc des pièces jointes.
     *
     * @param array $args Arguments du hook (clé `content` : HTML du core)
     *
     * @return array Arguments avec le contenu réécrit
     */
    public function hook_attachments_render(array $args): array
    {
        $args['content'] = $this->attachments_renderer->render((string) ($args['content'] ?? ''));

        return $args;
    }

    public function my_folder_list_handler($attrib) 
    {
        $rcmail = rcmail::get_instance();
        $storage = $rcmail->get_storage();
        
        // 1. INITIALISATION DES DONNÉES (Indispensable car absent de ton code)
        $mbox_name = $storage->get_folder();
        $delimiter = $storage->get_hierarchy_delimiter();
        $a_mailboxes = [];
        
        // Récupération de la liste des dossiers abonnés
        $folder_filter = $attrib['folder_filter'] ?? null;
        $a_folders = $storage->list_folders_subscribed('', '*', $folder_filter);

        foreach ($a_folders as $folder) {
            // On utilise la méthode de Roundcube pour structurer l'arbre en tableau
            mel_helper::build_folder_tree($a_mailboxes, $folder, $delimiter);//self::build_folder_tree($a_mailboxes, $folder, $delimiter);
        }

        $hook = $rcmail->plugins->exec_hook('render_mailboxlist', [
                'list'      => $a_mailboxes,
                'delimiter' => $delimiter,
                'type'      => null,
                'attribs'   => $attrib,
        ]);

        $a_mailboxes = $hook['list'];
        $attrib      = $hook['attribs'];

        // 2. GESTION DU RENDERER VIA HOOK
        // On permet à d'autres plugins de fournir leur propre logique de rendu
        $hook_data = $rcmail->plugins->exec_hook('folder_list_render', [
            'plugin'   => $this, 
            'renderer' => null
        ]);

        $renderer = $hook_data['renderer'] ?? function($d, $mode) {
        if ($mode === 'close') return '</bnum-folder>';

            return sprintf(
                '<bnum-folder id="%s" folder-id="%s" label="%s" unread="%d" icon="%s" level="%d" %s %s %s %s %s rel="%s">',
                rcube::Q($d['id']),
                rcube::Q($d['id']),
                rcube::Q($d['label']),
                $d['unread'],
                rcube::Q($d['icon']),
                $d['level'],
                $d['is_selected'] ? 'is-selected="true"' : 'is-selected="false"',
                $d['is_virtual'] ? 'is-virtual="true"' : 'is-virtual="false"',
                $d['is_collapsed'] ? 'is-collapsed="true"' : 'is-collapsed="false"',
                $d['slot'] ? 'slot="'.rcube::Q($d['slot']).'"' : '',
                'class="'.rcube::Q(implode(' ', $d['class'])).'"',
                rcube::Q($d['id']),
            );
        };

        // 3. GÉNÉRATION DE L'ARBRE
        $js_mailboxlist = [];
        $html_tree = self::generic_tree_processor(
            $a_mailboxes, 
            $mbox_name, 
            $js_mailboxlist, 
            0, 
            $renderer
        );

        // 4. FINALISATION ROUNDCUBE
        // On informe le JS de Roundcube de l'existence de ces dossiers
        $rcmail->output->set_env('mailboxes', $js_mailboxlist);
        $keys = array_keys($js_mailboxlist);
        $rcmail->output->set_env('mailboxes_list', $keys);
        
        // On enregistre l'objet GUI pour que treelist.js puisse le trouver
        $rcmail->output->add_gui_object('mailboxlist', $attrib['id']);

        // 5. SORTIE : LE COMPOSANT RACINE <bnum-tree>
        // On fusionne les attributs passés (id, class, etc.)
        $tree_attribs = $attrib + ['id' => $attrib['id']];
        unset($tree_attribs['folder_filter']); // Nettoyage

        $rcmail->output->include_script('treelist.js');
        $rcmail->output->set_env('unreadwrap', $attrib['unreadwrap'] ?? false);
        $rcmail->output->set_env('collapsed_folders', (string) $rcmail->config->get('collapsed_folders'));

        return html::tag('bnum-tree', $tree_attribs, $html_tree);
    }

    private static function map_type_to_icon($type) {
        $map = [
            'inbox' => 'inbox',
            'sent'  => 'send',
            'drafts'=> 'drafts',
            'trash' => 'delete',
            'junk'  => 'report',
            'normal'=> 'folder'
        ];
        return $map[$type] ?? 'folder';
    }

    /**
     * Moteur de rendu générique pour l'arborescence Roundcube
     */
    protected static function generic_tree_processor(&$arrFolders, $mbox_name, &$jslist, $nestLevel, $renderer)
    {
        $rcmail  = rcmail::get_instance();
        $storage = $rcmail->get_storage();
        $msgcounts = $storage->get_cache('messagecount');
        $collapsed = (string) $rcmail->config->get('collapsed_folders');
        $realnames = (bool) $rcmail->config->get('show_real_foldernames');
        $output = '';

        foreach ($arrFolders as $folder) {
            // --- 1. PRÉPARATION DES DONNÉES (Logique métier identique partout) ---
            $id = $folder['id'];
            $folder_class = rcmail_action::folder_classname($id, $folder['class'] ?? null);

            $classes = ['mailbox', $folder_class];

            if ($id == $mbox_name) {
                $classes[] = 'selected';
            }
            if ($folder['virtual']) {
                $classes[] = 'virtual';
            }

            $data = [
                'id'           => $id,
                'html_id'      => 'rcmli' . rcube_utils::html_identifier($id, true),
                'name'         => $folder['name'],
                'unread'       => ($msgcounts && !empty($msgcounts[$id]['UNSEEN'])) ? (int)$msgcounts[$id]['UNSEEN'] : 0,
                'type'         => $folder_class ?: 'normal',
                'level'        => $nestLevel,
                'url'          => $rcmail->url(['_mbox' => $id]),
                'is_selected'  => ($id == $mbox_name),
                'is_collapsed' => (strpos($collapsed, '&'.rawurlencode($id).'&') !== false),
                'is_virtual'   => (bool)$folder['virtual'],
                'has_children' => !empty($folder['folders']),
                'icon' => self::map_type_to_icon($folder_class ?: 'normal'),
                'slot' => $nestLevel > 0 ? 'folders' : '',
                'class' => $classes,
            ];

            $data['label'] = $data['name'];

            // Remplissage obligatoire pour le JS de Roundcube
            $jslist[$id] = ['id' => $id, 'name' => $data['name'], 'virtual' => $data['is_virtual'], 'class' => $folder_class];

            // --- 2. DÉLÉGATION AU RENDERER (L'aspect visuel) ---
            // On appelle la fonction passée en paramètre
            $item_html = $renderer($data, 'open');

            // --- 3. RÉCURSION ---
            if ($data['has_children']) {
                $children_html = self::generic_tree_processor($folder['folders'], $mbox_name, $jslist, $nestLevel + 1, $renderer);
                // On injecte les enfants dans l'item produit par le renderer
                // (votre renderer doit prévoir un marqueur ou on peut les concaténer)
                $item_html .= $children_html; 
            }

            // Fermeture du tag
            $item_html .= $renderer($data, 'close');

            $output .= $item_html;
        }

        return $output;
    }

    /**
     * Charge les fichiers CSS définis dans la propriété $css.
     *
     * @return void
     */
    function load_css()
    {
        $size = count($this->css);
        for ($i=0; $i < $size; ++$i) { 
            $this->include_stylesheet('/'.$this->css[$i]);
        }

        $this->load_task_css();
    }

    function load_task_css() {
        foreach (self::$cssTask as $file => $tasks) {
            if (is_array($tasks) && in_array($this->get_current_task(), $tasks) 
                || $this->get_current_task() === $tasks) 
            $this->include_stylesheet('/'.$file);
        }
    }

    /**
     * Charge les fichiers CSS présents dans les dossiers définis dans $cssFolders.
     *
     * @return void
     */
    function load_folders()
    {
        foreach ($this->cssFolders as $id => $folder) {
            $tmp = scandir($this->skinPath."/".$folder);
            if ($tmp !== false)
            {
                $size = count($tmp);
                for ($i=0; $i < $size; $i++) { 
                    if (strpos($tmp[$i],".css") !== false)
                        $this->include_stylesheet('/'.$folder."/".$tmp[$i]);
                }
            }
        }
    }

    /**
     * Modifie la liste des messages pour inverser les champs "from" et "subject".
     *
     * @param array $p Liste des messages.
     * @return array Liste des messages modifiée.
     */
    public function mail_messages_list($p)
    {

        $count = count($p["messages"]);
        for ($i=0; $i < $count; ++$i) { 
            $tmp = $p["messages"][$i]->from;
            $p["messages"][$i]->from = $p["messages"][$i]->subject;
            $p["messages"][$i]->subject = $tmp;
        }

        return $p;
    }

    /**
     * Charge les thèmes disponibles depuis le dossier des thèmes.
     *
     * @return array Liste des thèmes disponibles.
     */
    private function load_themes()
    {
        if (!isset($this->themes))
        {
            include_once __DIR__.'/program/theme.php';
            $theme_folder = $this->skinPath.'/themes/';
            $themes = [self::DEFAULT_THEME => new DefaultTheme($theme_folder.self::DEFAULT_THEME, self::DEFAULT_THEME)];
            $folders = scandir($theme_folder);
            
            $currentTheme = null;
            foreach ($folders as $id => $folder) {
                if ($folder !== '.' && $folder !== '..' && is_dir($theme_folder.$folder) && $folder !== self::DEFAULT_THEME)
                {
                    $currentTheme = new Theme($theme_folder.$folder);

                    if (!$currentTheme->enabled) continue;

                    $themes[$currentTheme->id] = $currentTheme;
                }
            }
            $this->themes = $themes;
        }


        return $this->themes;
    }

    /**
     * Prépare les thèmes pour l'environnement utilisateur.
     *
     * @return array Liste des thèmes prêts à être utilisés.
     */
    private function mep_themes() {
        $themes = $this->load_themes();
        $mep = [];

        foreach ($themes as $key => $value) {
            if ($value->saison->can_be_shown()) {
                $mep[$key] = $value->prepareToSave();
            }
        }

        return $mep;
    }

    /**
     * Décharge le thème actuellement chargé.
     *
     * @return $this
     */
    private function unload_current_theme()
    {
        unset($this->loaded_theme);
        return $this;
    }

    /**
     * Récupère le thème actuellement sélectionné.
     *
     * @return string Identifiant du thème actuel.
     */
    public function get_current_theme()
    {
        if (!isset($this->loaded_theme))
        {
            $this->load_config();
            $this->loaded_theme = $this->rc->config->get('mel_elastic.current', self::DEFAULT_THEME);
        }

        return $this->loaded_theme;
    }

    /**
     * Vérifie si le thème actuel est le thème par défaut.
     *
     * @return bool True si le thème actuel est le thème par défaut, sinon false.
     */
    public function is_default_theme()
    {
        return $this->get_current_theme() === self::DEFAULT_THEME;
    }

    /**
     * Définit le thème à utiliser et charge les styles associés.
     *
     * @param mixed $useless Paramètre inutilisé.
     * @return mixed Paramètre inutilisé.
     */
    public function set_theme($useless)
    {
        // Charge tous les thèmes disponibles
        $themes = $this->load_themes();

        // Si le thème actuel n'est pas le thème par défaut
        if (!$this->is_default_theme())
        {
            $theme = $this->get_current_theme();
            // Vérifie si le thème existe dans la liste des thèmes chargés
            if ($themes[$theme] !== null) {
                // Définit le thème actuel dans l'environnement utilisateur
                $this->rc->output->set_env('current_theme', $this->get_current_theme());
            }
        }

        // Récupère l'image de fond associée au thème actuel
        $picture = $this->rc->config->get('mel_elastic.picture.current', null);
        if (isset($picture)) {
            // Définit l'image de fond sélectionnée dans l'environnement utilisateur
            $this->rc->output->set_env('theme_selected_picture', $picture);
        }

        // Parcourt tous les thèmes pour inclure leurs fichiers CSS
        foreach ($themes as $key => $value) {
            foreach ($value->styles as $file) {
                // Inclut chaque fichier CSS associé au thème
                $this->include_stylesheet($file);
            }
        }

        return $useless;
    }

    /**
     * Hook pour modifier le contenu de la page avant son envoi.
     * 
     * C'est ici que l'on va ajouter les composants web.
     *
     * @param array $args Arguments contenant le contenu de la page.
     * @return array Arguments modifiés.
     */
    public function hook_render_page($args) {
        // Exécute un hook personnalisé avant l'envoi de la page
        $hook = $this->exec_hook('before_send_page', ['content' => $args['content'], 'plugin' => $this]);

        // Si le hook a modifié le contenu, on met à jour la page
        if ($hook !== null) {
            $args['content'] = $hook['content'] ?? $args['content'];
        }

        // Inclut le fichier contenant la gestion des composants web
        include_once __DIR__.'/program/webcomponents.php';

        // Le design system doit s'exécuter avant tout autre module (les modules s'exécutent dans
        // l'ordre du document) : sa balise précède donc celles des composants ajoutés ci-dessous.
        $args['content'] = str_replace(
            '<<elastic:modules/>>',
            '<script src="' . $this->design_system_url() . '" type="module"></script><<elastic:modules/>>',
            $args['content']
        );

        // Récupère les composants personnalisés à partir du contenu de la page
        $webcomponents = WebComponnents::Instance()->getCustomComponents($args['content']);

        // Ajoute les composants au contenu de la page
        if ($webcomponents) {
            $args['content'] = WebComponnents::Instance()->tryIncludes($webcomponents, $args['content']);
        } else {
            // Si aucun composant n'est trouvé, remplace le placeholder par une chaîne vide
            $args['content'] = str_replace('<<elastic:modules/>>', '', $args['content']);
        }

        return $args;
    }

    public function handler_default_page_title() {
        return $this->rc()->gettext($this->get_input('_initial_task', rcube_utils::INPUT_GET), 'mel_metapage');
    }

    /**
     * Met à jour le thème sélectionné par l'utilisateur.
     *
     * @return void
     */
    public function update_theme()
    {
        // Récupère l'identifiant du thème depuis les données POST
        $theme = rcube_utils::get_input_value('_t', rcube_utils::INPUT_POST);

        // Sauvegarde le thème sélectionné dans les préférences utilisateur
        $this->rc->user->save_prefs(array('mel_elastic.current' => $theme));

        // Décharge le thème actuel pour forcer son rechargement
        $this->unload_current_theme();

        // Retourne une réponse simple pour indiquer le succès
        echo 'ok';
        exit;
    }

    /**
     * Met à jour l'image de fond du thème sélectionné.
     *
     * @return void
     */
    public function update_theme_picture(){
        $picid = rcube_utils::get_input_value('_id', rcube_utils::INPUT_POST);
        $this->rc->user->save_prefs(array('mel_elastic.picture.current' => $picid));
        echo 'ok';
        exit;
    }

    /**
     * Met à jour une image personnalisée pour le thème.
     *
     * @return void
     */
    public function update_custom_picture(){
        if (empty($this->rc->user->ID) || !$this->rc->check_request()) {
            $this->_send_custom_picture_error('Requête invalide.', 403);
            return;
        }

        $picture_id = (string) (rcube_utils::get_input_value('_id', rcube_utils::INPUT_POST) ?? '');
        $pref = $this->_resolve_custom_picture_pref($picture_id);

        if ($pref === null) {
            $this->_send_custom_picture_error('Image inconnue.', 400);
            return;
        }

        $raw = (string) (rcube_utils::get_input_value('_datas', rcube_utils::INPUT_POST) ?? '');

        try {
            $picture = mel_custom_picture::from_data_uri($raw);
        } catch (mel_custom_picture_exception $ex) {
            $this->_send_custom_picture_error($ex->getMessage(), 400);
            return;
        }

        $normalized = $picture->to_data_uri();
        $this->rc->user->save_prefs([$pref => $normalized]);

        echo json_encode(['status' => 'ok', 'picture' => $normalized]);
        exit;
    }

    /**
     * Résout l'id de préférence associé à une image personnalisable.
     *
     * La liste blanche n'est pas dupliquée ici : elle est dérivée de la même
     * source que l'env `mel_themes_pictures` envoyée au client. Un id d'image
     * inconnu, ou une image sans `userprefid`, retourne null.
     */
    private function _resolve_custom_picture_pref(string $picture_id): ?string
    {
        if ($picture_id === '') {
            return null;
        }

        $pictures = Background::from_path($this->skinPath.'/images/backgrounds/backgrounds.json');

        if (!isset($pictures[$picture_id]['userprefid'])) {
            return null;
        }

        $pref = (string) $pictures[$picture_id]['userprefid'];

        return $pref === '' ? null : $pref;
    }

    private function _send_custom_picture_error(string $message, int $code)
    {
        header('HTTP/1.1 ' . $code);
        echo json_encode(['status' => 'error', 'message' => $message]);
        exit;
    }

    /**
     * Active ou désactive les animations dans l'interface utilisateur.
     *
     * @return void
     */
    public function toggleAnimations() {
        $config = !$this->rc->config->get('mel_metapage_animation_state', $this->mep_themes()[$this->get_current_theme()]["animation_enabled_by_default"]);
        $this->rc->user->save_prefs(array('mel_metapage_animation_state' => $config));
    
        echo json_encode($config);
        exit;
    }

    /**
     * Récupère le chemin du skin "mel_elastic".
     *
     * @return string Chemin du skin.
     */
    public static function SkinPath() {
        return getcwd()."/skins/mel_elastic";
    }

    /**
     * Récupère le thème par défaut.
     *
     * @return DefaultTheme Instance du thème par défaut.
     */
    public static function get_default_theme(){
        if (!isset(self::$default_theme)) {
            $theme = new DefaultTheme($theme_folder.self::DEFAULT_THEME, self::DEFAULT_THEME);
            self::$default_theme = $theme->getDefaultTheme();
        }

        return self::$default_theme;
    }

    /**
     * Indique que le footer doit être caché.
     *
     * Envoie une variable d'environnement `ui_ignore_footer=true` au JavaScript.
     *
     * @return void
     */
    public static function IgnoreFooter() {
        rcmail::get_instance()->output->set_env('ui_ignore_footer', true);
    }
}