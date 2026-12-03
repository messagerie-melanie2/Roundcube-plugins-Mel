<?php
declare(strict_types = 1);

/**
 * Détachement des pièces jointes d'un message IMAP.
 *
 * Le message est reconstruit via Mail_mime sans les pièces jointes ciblées,
 * avec un bloc de liens Nextcloud ajouté au corps à leur place, puis
 * enregistré à la place de l'original (enregistrement, recopie des flags,
 * suppression de l'ancien).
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
     * @param array<string, array{name: string, url: string}> $links  Liens indexés par identifiant MIME de la pièce jointe détachée
     *
     * @return int|false Nouvel UID du message, false si l'enregistrement a échoué
     */
    public function detach(rcube_message $message, string $mbox, array $links): int|false
    {
        $storage = $this->rc->get_storage();
        $headers = $this->parse_headers((string) $storage->get_raw_headers($message->uid));

        unset($headers['MIME-Version'], $headers['Content-Type'], $headers['Content-Transfer-Encoding']);

        $mime = new Mail_mime($this->rc->config->header_delimiter());
        $mime->headers($headers);

        $this->set_bodies($mime, $message, $links);
        $this->add_remaining_attachments($mime, $message, $links);
        $this->set_encoding_params($mime, $message);

        $new_uid = $storage->save_message($mbox, $mime->getMessage(), '', false, [], $headers['Date'] ?? null);

        if (!$new_uid) {
            return false;
        }

        $storage->delete_message($message->uid, $mbox);

        foreach (array_keys($message->headers->flags ?? []) as $flag) {
            $storage->set_flag($new_uid, strtoupper((string) $flag), $mbox);
        }

        return (int) $new_uid;
    }

    /**
     * Définit les corps texte et HTML en y ajoutant le bloc de liens.
     *
     * @param Mail_mime                                      $mime    Message en construction
     * @param rcube_message                                  $message Message d'origine
     * @param array<string, array{name: string, url: string}> $links  Liens à insérer
     *
     * @return void
     */
    private function set_bodies(Mail_mime $mime, rcube_message $message, array $links): void
    {
        if ($message->has_html_part()) {
            $mime->setHTMLBody((string) $message->first_html_part() . $this->build_html_links($links));
        }

        $mime->setTXTBody((string) $message->first_text_part() . $this->build_text_links($links), false, true);
    }

    /**
     * Ajoute au message reconstruit les pièces jointes conservées et les images inline.
     *
     * @param Mail_mime                                      $mime    Message en construction
     * @param rcube_message                                  $message Message d'origine
     * @param array<string, array{name: string, url: string}> $links  Pièces jointes détachées (ignorées)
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
        $mime->setParam('head_charset', $message->headers->charset);

        foreach ($message->mime_parts as $part) {
            $mimetype = strtolower($part->ctype_primary . '/' . $part->ctype_secondary);

            if ($mimetype === 'text/html') {
                $mime->setParam('text_encoding', $part->encoding);
                $mime->setParam('html_charset', $part->charset);
            } elseif ($mimetype === 'text/plain') {
                $mime->setParam('html_encoding', $part->encoding);
                $mime->setParam('text_charset', $part->charset);
            }
        }
    }

    /**
     * Construit le bloc HTML de liens.
     *
     * @param array<string, array{name: string, url: string}> $links Liens à insérer
     *
     * @return string HTML échappé
     */
    private function build_html_links(array $links): string
    {
        if (!$links) {
            return '';
        }

        $items = '';

        foreach ($links as $link) {
            $items .= '<li><a href="' . rcube::Q($link['url']) . '">' . rcube::Q($link['name']) . '</a></li>';
        }

        return '<hr><p>' . rcube::Q($this->rc->gettext('bnum_pj.detached_intro')) . '</p><ul>' . $items . '</ul>';
    }

    /**
     * Construit le bloc texte brut de liens.
     *
     * @param array<string, array{name: string, url: string}> $links Liens à insérer
     *
     * @return string Texte brut
     */
    private function build_text_links(array $links): string
    {
        if (!$links) {
            return '';
        }

        $text = "\r\n\r\n-- \r\n" . $this->rc->gettext('bnum_pj.detached_intro') . "\r\n";

        foreach ($links as $link) {
            $text .= $link['name'] . ' : ' . $link['url'] . "\r\n";
        }

        return $text;
    }

    /**
     * Analyse des en-têtes bruts en tableau associatif (la dernière occurrence d'un en-tête répété l'emporte).
     *
     * @param string $raw_headers En-têtes bruts du message
     *
     * @return array<string, string> En-têtes indexés par nom
     */
    private function parse_headers(string $raw_headers): array
    {
        $headers = [];
        $lines = explode("\n", preg_replace('/\r?\n(\t| )+/', ' ', $raw_headers));

        foreach ($lines as $line) {
            $position = strpos($line, ': ');

            if ($position) {
                $headers[substr($line, 0, $position)] = trim(substr($line, $position + 1));
            }
        }

        return $headers;
    }
}
