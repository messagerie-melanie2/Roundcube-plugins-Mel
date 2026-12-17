<?php

/**
 * Réécrit la liste des pièces jointes d'un message (vue message) pour la skin mel_elastic.
 *
 * Le HTML généré par le core (`ul#attachment-list > li#attachN > a.filename`) est conservé
 * tel quel afin de ne pas casser les scripts du core et des plugins (menu par pièce jointe,
 * glisser-déposer, roundrive...). Il est simplement enveloppé dans un bloc "Pièces jointes"
 * (titre, badge, menu d'actions) et chaque pièce jointe précédée d'une icône `bnum-file-icon`.
 *
 * @package Roundcube-plugins-Mel
 */
class mel_attachments_renderer
{
    /** Nombre de pièces jointes visibles avant le bouton « Afficher les autres » */
    public const VISIBLE_COUNT = 3;

    /** @var rcmail Instance Roundcube */
    private rcmail $rc;

    /** @var array<string, int> Taille en octets des pièces jointes, indexée par mime_id */
    private array $sizes = [];

    /**
     * @param rcmail $rc Instance Roundcube
     */
    public function __construct(rcmail $rc)
    {
        $this->rc = $rc;
    }

    /**
     * Mémorise la taille des pièces jointes du message chargé.
     *
     * @param rcube_message $message Message chargé
     */
    public function register_message(rcube_message $message): void
    {
        $this->sizes = [];

        foreach ($message->attachments as $part) {
            $this->sizes[(string) $part->mime_id] = (int) ($part->size ?? 0);
        }
    }

    /**
     * Génère le bloc complet à partir du HTML des pièces jointes du core.
     *
     * @param string $content HTML du `ul` généré par le core
     *
     * @return string HTML du bloc, ou le contenu d'origine s'il n'y a aucune pièce jointe
     */
    public function render(string $content): string
    {
        // Les liens « supprimer tout » (removeattachments) et « télécharger tout » (zipdownload)
        // sont remplacés par des items du menu « Actions »
        $content = preg_replace('/<a\b(?=[^>]*\b(?:href|onclick|class)="[^"]*(?:removeattachments|zipdownload))[^>]*>.*?<\/a>/s', '', $content);

        // Ce qui suit le `ul` (ex. lien zipdownload) reste juste après lui, à l'intérieur du bloc
        if (!preg_match('/^\s*(<ul\b[^>]*>)(.*?)<\/ul>(.*)$/s', $content, $list)) {
            return $content;
        }

        $items = $this->wrap_items($list[2]);

        if (count($items['ids']) === 0) {
            return $content;
        }

        $count = count($items['ids']);

        $collapsible = $count > self::VISIBLE_COUNT;

        return html::tag('section', [
                'class' => 'bnum-attachments' . ($collapsible ? ' bnum-attachments--collapsible' : ''),
                'aria-labelledby' => 'bnum-attachments-title',
            ],
            $this->render_header($count, $this->total_size_label($items))
            . html::div('bnum-attachments__body', $list[1] . $items['html'] . '</ul>' . $list[3])
            . $this->render_more_button($count)
        );
    }

    /**
     * Ajoute l'icône de type et la taille à chaque pièce jointe, sans envelopper le lien du core
     * (le core retrouve l'id de la pièce jointe via le parent direct de ses boutons).
     *
     * @param string $html Contenu du `ul` (suite de `li`)
     *
     * @return array{html: string, ids: array<int, string>, sizes: array<string, string>}
     *         HTML des `li`, mime_id des pièces jointes et taille affichée de chacune
     */
    private function wrap_items(string $html): array
    {
        $out = ['html' => '', 'ids' => [], 'sizes' => []];

        preg_match_all('/<li\b([^>]*)>(.*?)<\/li>/s', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $attrs, $inner]) {
            $mime_id = preg_match('/\bid="attach([^"]+)"/', $attrs, $id_match) ? $id_match[1] : '';
            $size = '';

            // La taille quitte le lien : elle est affichée à droite par le composant
            $inner = preg_replace_callback(
                '/<span class="attachment-size">\((.*?)\)<\/span>/s',
                function ($m) use (&$size) {
                    $size = html_entity_decode($m[1], ENT_QUOTES, RCUBE_CHARSET);
                    return '';
                },
                $inner
            );

            $out['ids'][] = $mime_id;
            $out['sizes'][$mime_id] = $size;
            $out['html'] .= '<li' . $attrs . '>'
                // Écrit à la main : html::tag() auto-fermerait un élément vide, invalide en HTML
                . '<bnum-file-icon' . html::attrib_string(['data-type' => $this->extension($attrs)]) . '></bnum-file-icon>'
                . $inner
                . ($size !== '' ? html::span('bnum-attachments__size', rcube::Q($size)) : '')
                . '</li>';
        }

        return $out;
    }

    /**
     * Extension (classe `file2class`) d'une pièce jointe, utilisée pour l'icône.
     *
     * @param string $attrs Attributs du `li`
     *
     * @return string Extension, vide si inconnue
     */
    private function extension(string $attrs): string
    {
        if (!preg_match('/\bclass="([^"]*)"/', $attrs, $class)) {
            return '';
        }

        $classes = array_diff(explode(' ', $class[1]), ['no-menu', '']);

        return (string) reset($classes);
    }

    /**
     * Libellé de la taille totale ; reprend la taille affichée s'il n'y a qu'une pièce jointe.
     *
     * @param array{html: string, ids: array<int, string>, sizes: array<string, string>} $items Résultat de {@see wrap_items()}
     *
     * @return string Taille formatée (ex. « 3,2 Mo »), texte brut
     */
    private function total_size_label(array $items): string
    {
        if (count($items['ids']) === 1) {
            return $items['sizes'][$items['ids'][0]];
        }

        $total = array_sum(array_map(fn(string $id): int => $this->sizes[$id] ?? 0, $items['ids']));

        return $this->rc->show_bytes($total);
    }

    /**
     * Bouton déplier/replier, affiché seulement au-delà de {@see VISIBLE_COUNT} pièces jointes.
     * Les libellés sont portés par le bouton pour que le script ne contienne aucun texte en dur.
     * Il est masqué tant que le script ne l'a pas activé : sans JavaScript, tout reste visible.
     *
     * @param int $count Nombre de pièces jointes
     */
    private function render_more_button(int $count): string
    {
        if ($count <= self::VISIBLE_COUNT) {
            return '';
        }

        $vars = ['n' => $count - self::VISIBLE_COUNT];
        $label_more = $this->rc->gettext(['name' => 'mel_elastic.attachments_show_more', 'vars' => $vars]);

        // Pastille centrée sur le trait du bas. Le nom accessible contient le texte visible (RGAA)
        // et reste fourni quand le bouton n'affiche plus que son icône (état déplié).
        return html::tag('bnum-secondary-button', [
            'class' => 'bnum-attachments__more',
            'hidden' => true,
            'rounded' => 'rounded',
            'data-icon' => 'keyboard_arrow_down',
            'data-icon-pos' => 'right',
            'aria-expanded' => 'false',
            'aria-controls' => 'attachment-list',
            'aria-label' => $this->rc->gettext(['name' => 'mel_elastic.attachments_show_more_title', 'vars' => $vars]),
            'data-visible' => self::VISIBLE_COUNT,
            'data-label-more' => $label_more,
            'data-label-less' => '',
            'data-aria-more' => $this->rc->gettext(['name' => 'mel_elastic.attachments_show_more_title', 'vars' => $vars]),
            'data-aria-less' => $this->rc->gettext('mel_elastic.attachments_show_less_title'),
        ], rcube::Q($label_more));
    }

    /**
     * En-tête du bloc : titre, badge (nombre · taille) et menu d'actions.
     *
     * @param int    $count Nombre de pièces jointes
     * @param string $size  Taille totale formatée (texte brut)
     */
    private function render_header(int $count, string $size): string
    {
        $count_label = $this->rc->gettext($count === 1
            ? 'mel_elastic.attachments_count_one'
            : ['name' => 'mel_elastic.attachments_count', 'vars' => ['n' => $count]]);

        return html::div('bnum-attachments__header',
            '<bnum-icon aria-hidden="true">attach_file</bnum-icon>'
            . html::tag('h2', ['id' => 'bnum-attachments-title', 'class' => 'bnum-attachments__title'], rcube::Q($count_label))
            . ($size !== '' ? html::span('bnum-attachments__total', '· ' . rcube::Q($size)) : '')
            . $this->render_actions_menu($count)
        );
    }

    /**
     * Item « Télécharger toutes les pièces jointes » (plugin zipdownload).
     *
     * Reprend la règle du plugin : proposé seulement au-delà de `zipdownload_attachments`
     * pièces jointes (1 par défaut). L'URL est reconstruite ici pour ne pas dépendre de l'ordre
     * d'exécution des hooks ; elle est ouverte par `attachments_menu.js` (attribut `data-href`).
     *
     * @param int $count Nombre de pièces jointes affichées (hors images incluses dans le corps)
     *
     * @return string HTML de l'item, vide si zipdownload est inactif ou s'il y a trop peu de pièces jointes
     */
    private function render_zip_download_item(int $count): string
    {
        $min_count = (int) $this->rc->config->get('zipdownload_attachments', 1);

        if (!$this->rc->plugins->get_plugin('zipdownload') || $min_count < 0 || $count <= $min_count) {
            return '';
        }

        $href = $this->rc->url([
            '_action' => 'plugin.zipdownload.attachments',
            '_mbox' => $this->rc->output->get_env('mailbox'),
            '_uid' => $this->rc->output->get_env('uid'),
        ], false, false, true);

        return html::tag('bnum-menu-item', [
            'data-icon' => 'download',
            'data-href' => $href,
        ], rcube::Q($this->rc->gettext('zipdownload.downloadall')));
    }

    /**
     * Item « Enregistrer dans Nextcloud » (plugin bnum_pj).
     *
     * L'état (autorisé ou non, et pourquoi) est calculé par bnum_pj au chargement du message
     * (`message_load`, avant le rendu). Non autorisé, l'item reste visible mais grisé, la
     * raison étant réservée à l'infobulle ; l'action est branchée côté JS par `MessageDetacher`.
     *
     * @return string HTML de l'item, vide si bnum_pj est inactif ou sans pièce jointe à enregistrer
     */
    private function render_nextcloud_item(): string
    {
        $state = $this->rc->output->get_env('bnum_pj_detach_state');

        if (!$this->rc->plugins->get_plugin('bnum_pj') || !is_array($state) || ($state['reason'] ?? '') === 'no_attachments') {
            return '';
        }

        $allowed = (bool) ($state['allowed'] ?? false);

        return html::tag('bnum-menu-item', [
            'data-icon' => 'cloud',
            'data-command' => 'plugin.bnum_pj.detach',
            'aria-disabled' => $allowed ? null : 'true',
            'data-tooltip' => $allowed ? null : (string) ($state['message'] ?? ''),
        ], rcube::Q($this->rc->gettext('bnum_pj.detach_menu')));
    }

    /**
     * Menu « Actions ». Seules les actions dont le plugin est actif sont proposées.
     *
     * @param int $count Nombre de pièces jointes affichées
     */
    private function render_actions_menu(int $count): string
    {
        $items = $this->render_zip_download_item($count);

        if ($this->rc->plugins->get_plugin('roundrive')) {
            $items .= html::tag('bnum-menu-item', [
                'data-icon' => 'folder',
                'data-command' => 'plugin.roundrive.saveall',
            ], rcube::Q($this->rc->gettext('mel_elastic.attachments_save_all')));
        }

        $items .= $this->render_nextcloud_item();

        if ($this->rc->plugins->get_plugin('removeattachments') && !$this->rc->config->get('ismobile', false)) {
            $items .= html::tag('bnum-menu-item', [
                'data-icon' => 'delete',
                'data-variation' => 'danger',
                'data-command' => 'plugin.removeattachments.removeall',
            ], rcube::Q($this->rc->gettext('removeattachments.removeall')));
        }

        if ($items === '') {
            return '';
        }

        return html::tag('bnum-menu-button', ['data-label' => $this->rc->gettext('mel_elastic.attachments_actions')], $items);
    }
}
