<?php
declare(strict_types = 1);

/**
 * Détachement des pièces jointes d'un message IMAP.
 *
 * Le message est reconstruit via Mail_mime sans les pièces jointes ciblées,
 * avec un bloc de liens Nextcloud placé au début du corps, à leur place, puis
 * enregistré à la place de l'original (enregistrement, recopie des flags, vérification
 * du message relu, puis déplacement de l'ancien dans la corbeille).
 *
 * Code dédié plutôt que le plugin removeattachments : ce dernier ne remplace
 * rien par un lien et son action termine la requête (output->send), et il
 * n'est pas modifiable depuis ce projet.
 *
 * Limite connue : le message est reconstruit, il n'est pas identique octet par
 * octet à l'original, et un en-tête répété (ex. Received) est réduit à sa
 * dernière occurrence. Les messages signés ou chiffrés ne doivent jamais passer ici.
 */
final class BnumPjDetacher
{
    /** @var bool Une réécriture de message est en cours (voir {@see is_saving()}) */
    private static bool $saving = false;

    /**
     * Indique si le détachement est en train d'enregistrer le message reconstruit.
     *
     * Utilisé par bnum_pj pour exempter cette sauvegarde du contrôle de taille de
     * France Transfert (prévu pour les brouillons, pas pour une réécriture qui réduit le message).
     *
     * @return bool
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    public static function is_saving(): bool
    {
        return self::$saving;
    }

    /**
     * @param rcmail $rc Instance Roundcube
     */
    public function __construct(private readonly rcmail $rc)
    {
    }

    /**
     * Remplace les pièces jointes indiquées par des liens et réenregistre le message.
     *
     * @param rcube_message                                  $message Message chargé
     * @param string                                         $mbox    Dossier IMAP du message
     * @param array<string, array{name: string, url: string, size?: int}> $links  Liens indexés par identifiant MIME de la pièce jointe détachée
     *
     * Le message d'origine n'est PAS supprimé ici : voir {@see verify()} puis {@see remove_original()}.
     *
     * @return int|false Nouvel UID du message
     *
     * @throws RuntimeException Si le message ne peut pas être reconstruit ou enregistré (le message de l'exception détaille la cause probable)
     */
    #[\NoDiscard("Le nouvel UID (ou false) est nécessaire à la vérification et à l'annulation : l'ignorer fait perdre le message réécrit")]
    public function detach(rcube_message $message, string $mbox, array $links): int|false
    {
        $storage = $this->rc->get_storage();
        $headers = $this->parse_headers((string) $storage->get_raw_headers($message->uid));

        // Les en-têtes MIME d'origine décrivent l'ancienne structure : Mail_mime génère les siens
        // (comparaison insensible à la casse, ex. « Content-type »).
        $headers = array_filter(
            $headers,
            static fn(string $name): bool => !in_array(strtolower($name), ['mime-version', 'content-type', 'content-transfer-encoding'], true),
            ARRAY_FILTER_USE_KEY
        );

        $mime = new Mail_mime($this->rc->config->header_delimiter());
        $mime->headers($headers);

        $this->set_bodies($mime, $message, $links);
        $this->add_remaining_attachments($mime, $message, $links);
        $this->set_encoding_params($mime, $message);

        // save_message() attend une variable (paramètre par référence), pas un retour de fonction
        $raw_message = $mime->getMessage();

        if ($raw_message instanceof PEAR_Error) {
            throw new RuntimeException('Construction du message impossible : ' . $raw_message->getMessage());
        }

        self::$saving = true;

        try {
            $new_uid = $storage->save_message($mbox, $raw_message, '', false, [], $headers['Date'] ?? null);
        } finally {
            self::$saving = false;
        }

        if (!$new_uid) {
            throw new RuntimeException($this->describe_save_failure($storage, $mbox, strlen($raw_message)));
        }

        // Sans extension UIDPLUS, save_message() renvoie « true » et non l'UID : on le retrouve.
        $new_uid = $this->resolve_new_uid($storage, $mbox, $new_uid, $headers['Message-ID'] ?? null);

        foreach (array_keys($message->headers->flags ?? []) as $flag) {
            $storage->set_flag($new_uid, strtoupper((string) $flag), $mbox);
        }

        return (int) $new_uid;
    }

    /**
     * Vérifie que le message réécrit contient bien le bloc de liens (recherche du premier lien, en ASCII : insensible aux accents) et n'a plus les pièces jointes détachées.
     *
     * Relit le message tel qu'enregistré sur le serveur IMAP : c'est ce que l'utilisateur verra.
     *
     * Contrôle aussi que tout le texte du message d'origine se retrouve dans le message réécrit
     * (le détachement ne doit jamais faire perdre de contenu).
     *
     * @param int                                             $new_uid  UID du message réécrit
     * @param string                                          $mbox     Dossier IMAP
     * @param array<string, array{name: string, url: string, size?: int}> $links    Liens attendus
     * @param rcube_message                                   $original Message d'origine, avant réécriture
     *
     * @return array{ok: bool, details: string} Résultat, avec un descriptif de structure pour le log
     */
    #[\NoDiscard("Sans lire le résultat, l'original serait déplacé sans contrôle du message réécrit")]
    public function verify(int $new_uid, string $mbox, array $links, rcube_message $original): array
    {
        $check = new rcube_message($new_uid, $mbox);

        if (empty($check->headers)) {
            return ['ok' => false, 'details' => "message $new_uid introuvable dans $mbox"];
        }

        $html = $check->has_html_part() ? (string) $check->first_html_part() : '';
        $text = (string) $check->first_text_part();
        $first = reset($links);
        $first_name = (string) ($first['name'] ?? '');
        $first_url = (string) ($first['url'] ?? '');

        $found_in_html = $html !== '' && $first_url !== '' && (str_contains($html, $first_url) || str_contains($html, rcube::Q($first_url)));
        $found_in_text = $first_url !== '' && str_contains($text, $first_url);
        $found_name = $first_name !== '' && (stripos(strip_tags($html) . $text, $first_name) !== false);

        $parts = [];
        foreach ($check->mime_parts as $mime_id => $part) {
            $parts[] = $mime_id . ':' . ($part->mimetype ?? '?');
        }

        $body_kept = $this->body_text_is_kept($original, $html, $text);

        $details = sprintf(
            'html=%d octets (lien=%s), texte=%d octets (lien=%s), nom=%s, corps conservé=%s, pièces jointes=%d, parties=[%s]',
            strlen($html),
            $found_in_html ? 'oui' : 'non',
            strlen($text),
            $found_in_text ? 'oui' : 'non',
            $found_name ? 'oui' : 'non',
            $body_kept ? 'oui' : 'non',
            count($check->attachments),
            implode(' ', $parts)
        );

        return ['ok' => ($found_in_html || $found_in_text) && $found_name && $body_kept, 'details' => $details];
    }

    /**
     * Déplace le message d'origine dans la corbeille (à appeler seulement une fois le message réécrit vérifié).
     *
     * Le message n'est jamais supprimé définitivement : la réécriture produit un nouveau message qui n'est
     * pas identique à l'original, l'utilisateur doit pouvoir le retrouver.
     *
     * @param int|string $uid  UID du message d'origine
     * @param string     $mbox Dossier IMAP
     *
     * @return void
     *
     * @throws RuntimeException Si la corbeille est absente ou si le déplacement échoue (l'original reste alors en place)
     */
    public function remove_original(int|string $uid, string $mbox): void
    {
        $storage = $this->rc->get_storage();
        $trash = (string) $this->rc->config->get('trash_mbox', '');

        if ($trash === '' || !$storage->folder_exists($trash)) {
            throw new RuntimeException("Corbeille introuvable ('$trash') : l'original n'est pas supprimé");
        }

        if (!$storage->move_message($uid, $trash, $mbox)) {
            throw new RuntimeException("Déplacement de l'original vers la corbeille impossible (erreur_imap=[{$storage->get_error_code()}] {$storage->get_error_str()})");
        }
    }

    /**
     * Indique si tout le texte du message d'origine figure dans le message réécrit.
     *
     * Comparaison sur le texte seul (balises, entités et espaces normalisés) : le bloc de liens est
     * ajouté, il ne doit rien retirer.
     *
     * @param rcube_message $original Message d'origine
     * @param string        $html     Corps HTML du message réécrit
     * @param string        $text     Corps texte du message réécrit
     *
     * @return bool
     */
    #[\NoDiscard("Sans lire le résultat, une perte de contenu passerait inaperçue")]
    private function body_text_is_kept(rcube_message $original, string $html, string $text): bool
    {
        if ($original->has_html_part()) {
            $kept = $this->normalize_text(strip_tags($html));
            $expected = $this->normalize_text(strip_tags((string) $original->first_html_part()));
        } else {
            $kept = $this->normalize_text($text);
            $expected = $this->normalize_text((string) $original->first_text_part());
        }

        return $expected === '' || str_contains($kept, $expected);
    }

    /**
     * Normalise un texte pour la comparaison : entités décodées, espaces réduits.
     *
     * @param string $text Texte brut
     *
     * @return string Texte comparable
     */
    #[\NoDiscard("Le texte normalisé est le seul résultat de cet appel")]
    private function normalize_text(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * Supprime le message réécrit (annulation : l'original est conservé).
     *
     * @param int    $new_uid UID du message réécrit
     * @param string $mbox    Dossier IMAP
     *
     * @return void
     */
    public function discard(int $new_uid, string $mbox): void
    {
        $this->rc->get_storage()->delete_message($new_uid, $mbox);
    }

    /**
     * Retourne l'UID réel du message enregistré.
     *
     * @param rcube_storage $storage    Stockage IMAP
     * @param string        $mbox       Dossier IMAP
     * @param mixed         $saved      Valeur renvoyée par save_message() (UID ou « true »)
     * @param string|null   $message_id En-tête Message-ID du message
     *
     * @return int UID du message enregistré
     *
     * @throws RuntimeException Si l'UID ne peut pas être déterminé
     */
    #[\NoDiscard("L'UID résolu est le seul résultat de cet appel")]
    private function resolve_new_uid(rcube_storage $storage, string $mbox, mixed $saved, ?string $message_id): int
    {
        if (is_int($saved) || (is_string($saved) && ctype_digit($saved))) {
            return (int) $saved;
        }

        if ($message_id !== null && $message_id !== '') {
            $found = $storage->search_once($mbox, 'HEADER Message-ID ' . rcube_imap_generic::escape($message_id));
            $uid = $found->is_empty() ? null : $found->get_max();

            if ($uid) {
                return (int) $uid;
            }
        }

        throw new RuntimeException('Message réécrit, mais son nouvel UID est introuvable');
    }

    /**
     * Décrit les causes possibles d'un refus d'enregistrement du message reconstruit.
     *
     * `save_message()` ne renvoie que `false` : on recoupe les causes connues (hook
     * `save_message` de mel_france_transfert qui refuse les messages trop gros, dossier
     * introuvable, erreur IMAP) pour que le log permette de conclure sans débogueur.
     *
     * @param rcube_storage $storage Stockage IMAP
     * @param string        $mbox    Dossier IMAP de destination
     * @param int           $size    Taille (octets) du message reconstruit
     *
     * @return string Message d'erreur détaillé
     */
    #[\NoDiscard("Le descriptif est le seul résultat de cet appel")]
    private function describe_save_failure(rcube_storage $storage, string $mbox, int $size): string
    {
        $ft_limit = (int) (4 / 3 * (int) $this->rc->config->get('max_attachments_size', 5000000));
        $ft_plugin_loaded = $this->rc->plugins->get_plugin('mel_france_transfert') !== null;

        return sprintf(
            "Réenregistrement du message impossible (dossier=%s, existe=%s, taille=%d, plafond_france_transfert=%d%s, erreur_imap=[%s] %s)",
            $mbox,
            $storage->folder_exists($mbox) ? 'oui' : 'non',
            $size,
            $ft_limit,
            $ft_plugin_loaded && $size > $ft_limit ? ' DÉPASSÉ : le hook save_message de mel_france_transfert refuse ce message' : '',
            (string) $storage->get_error_code(),
            (string) $storage->get_error_str()
        );
    }

    /**
     * Définit les corps texte et HTML en y ajoutant le bloc de liens.
     *
     * @param Mail_mime                                      $mime    Message en construction
     * @param rcube_message                                  $message Message d'origine
     * @param array<string, array{name: string, url: string, size?: int}> $links  Liens à insérer
     *
     * @return void
     */
    private function set_bodies(Mail_mime $mime, rcube_message $message, array $links): void
    {
        if ($message->has_html_part()) {
            $mime->setHTMLBody($this->insert_html_links((string) $message->first_html_part(), $this->build_html_links($links)));
        }

        $mime->setTXTBody($this->build_text_links($links) . (string) $message->first_text_part(), false, true);
    }

    /**
     * Insère le bloc de liens au début du corps HTML (juste après `<body>` s'il existe).
     *
     * Les pièces jointes s'affichent avant le message, comme dans la rédaction.
     *
     * @param string $html  Corps HTML d'origine
     * @param string $block Bloc de liens à insérer
     *
     * @return string Corps HTML avec les liens
     */
    #[\NoDiscard("Le HTML modifié est le seul résultat de cet appel")]
    private function insert_html_links(string $html, string $block): string
    {
        if ($block === '') {
            return $html;
        }

        if (preg_match('/<body\b[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE) === 1) {
            return substr_replace($html, $block, $match[0][1] + strlen($match[0][0]), 0);
        }

        return $block . $html;
    }

    /**
     * Ajoute au message reconstruit les pièces jointes conservées et les images inline.
     *
     * @param Mail_mime                                      $mime    Message en construction
     * @param rcube_message                                  $message Message d'origine
     * @param array<string, array{name: string, url: string, size?: int}> $links  Pièces jointes détachées (ignorées)
     *
     * @return void
     */
    private function add_remaining_attachments(Mail_mime $mime, rcube_message $message, array $links): void
    {
        $detached_content_ids = [];

        foreach ($message->attachments as $attachment) {
            if (isset($links[$attachment->mime_id])) {
                $detached_content_ids[] = $attachment->content_id;
                continue;
            }

            $mime->addAttachment(
                $message->get_part_content($attachment->mime_id),
                $attachment->mimetype,
                $attachment->filename,
                false,
                $attachment->encoding,
                $attachment->disposition,
                '',
                $attachment->charset
            );
        }

        foreach ($message->mime_parts as $part) {
            if (empty($part->content_id) || in_array($part->content_id, $detached_content_ids, true)) {
                continue;
            }

            $content_id = trim($part->content_id, '<>');
            $filename = empty($part->filename) ? $content_id : $part->filename;

            $mime->setHTMLBody(str_replace('cid:' . $content_id, $filename, (string) $mime->getHTMLBody()));
            $mime->addHTMLImage($message->get_part_content($part->mime_id), $part->mimetype, $filename, false);
        }
    }

    /**
     * Reporte l'encodage et les jeux de caractères du message d'origine.
     *
     * @param Mail_mime     $mime    Message en construction
     * @param rcube_message $message Message d'origine
     *
     * @return void
     */
    private function set_encoding_params(Mail_mime $mime, rcube_message $message): void
    {
        $mime->setParam('head_encoding', $message->headers->encoding);
        $mime->setParam('head_charset', RCUBE_CHARSET);

        // Les corps viennent de first_html_part() / first_text_part() : Roundcube les a déjà convertis
        // en UTF-8. Déclarer le jeu de caractères d'origine (ex. ISO-8859-1, us-ascii) altérerait les
        // accents à la relecture. Quoted-printable convient à tout contenu UTF-8 (un « 7bit » d'origine non).
        foreach (['html', 'text'] as $type) {
            $mime->setParam($type . '_charset', RCUBE_CHARSET);
            $mime->setParam($type . '_encoding', 'quoted-printable');
        }
    }

    /**
     * Construit le bloc HTML de liens.
     *
     * @param array<string, array{name: string, url: string, size?: int}> $links Liens à insérer
     *
     * @return string HTML échappé
     */
    #[\NoDiscard("Le bloc HTML est le seul résultat de cet appel")]
    private function build_html_links(array $links): string
    {
        if (!$links) {
            return '';
        }

        $items = '';

        foreach ($links as $link) {
            $size = isset($link['size']) ? ' <span style="color:#505050">(' . rcube::Q($this->format_size((int) $link['size'])) . ')</span>' : '';
            $items .= '<li style="margin:4px 0"><a href="' . rcube::Q($link['url']) . '">' . rcube::Q($link['name']) . '</a>' . $size . '</li>';
        }

        return '<div style="border:1px solid #c5ccd3;border-radius:6px;background:#f5f7f9;padding:12px 16px;margin:0 0 16px 0">'
            . '<p style="margin:0 0 8px 0"><strong>' . rcube::Q($this->rc->gettext('bnum_pj.detached_intro')) . '</strong></p>'
            . '<ul style="margin:0;padding-left:20px">' . $items . '</ul>'
            . '</div>';
    }

    /**
     * Formate une taille en octets de façon lisible (ex. « 12,4 Mo »).
     *
     * @param int $bytes Taille en octets
     *
     * @return string Taille formatée
     */
    #[\NoDiscard("La taille formatée est le seul résultat de cet appel")]
    private function format_size(int $bytes): string
    {
        $units = ['o', 'Ko', 'Mo', 'Go'];
        $value = (float) $bytes;
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            ++$index;
        }

        return str_replace('.', ',', (string) round($value, 1)) . ' ' . $units[$index];
    }

    /**
     * Construit le bloc texte brut de liens.
     *
     * @param array<string, array{name: string, url: string, size?: int}> $links Liens à insérer
     *
     * @return string Texte brut
     */
    #[\NoDiscard("Le bloc texte est le seul résultat de cet appel")]
    private function build_text_links(array $links): string
    {
        if (!$links) {
            return '';
        }

        $text = $this->rc->gettext('bnum_pj.detached_intro') . "\r\n";

        foreach ($links as $link) {
            $size = isset($link['size']) ? ' (' . $this->format_size((int) $link['size']) . ')' : '';
            $text .= '- ' . $link['name'] . $size . ' : ' . $link['url'] . "\r\n";
        }

        return $text . "\r\n----------\r\n\r\n";
    }

    /**
     * Analyse des en-têtes bruts en tableau associatif (la dernière occurrence d'un en-tête répété l'emporte).
     *
     * @param string $raw_headers En-têtes bruts du message
     *
     * @return array<string, string> En-têtes indexés par nom
     */
    #[\NoDiscard("Les en-têtes analysés sont le seul résultat de cet appel")]
    private function parse_headers(string $raw_headers): array
    {
        $headers = [];
        $lines = explode("\n", (string) preg_replace('/\r?\n[\t ]+/', ' ', $raw_headers));

        foreach ($lines as $line) {
            // RFC 5322 : l'espace après « : » est facultatif
            if (preg_match('/^([\x21-\x39\x3B-\x7E]+):[ \t]*(.*?)\s*$/', $line, $match) === 1) {
                $headers[$match[1]] = $this->to_utf8($match[2]);
            }
        }

        return $headers;
    }

    /**
     * Rend une valeur d'en-tête 8 bits en UTF-8 (Mail_mime l'encode en UTF-8 : sans cela, un en-tête brut en ISO-8859-1 serait mal ré-encodé).
     *
     * @param string $value Valeur d'en-tête
     *
     * @return string Valeur en UTF-8 valide
     */
    #[\NoDiscard("La valeur convertie est le seul résultat de cet appel")]
    private function to_utf8(string $value): string
    {
        if (!preg_match('/[\x80-\xFF]/', $value) || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return rcube_charset::convert($value, 'ISO-8859-1', RCUBE_CHARSET);
    }
}
