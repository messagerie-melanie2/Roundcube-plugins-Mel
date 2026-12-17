<?php
declare(strict_types = 1);

/**
 * Accès Nextcloud du plugin bnum_pj.
 *
 * Simple façade du moteur du plugin roundrive (client WebDAV/OCS authentifié,
 * URL et préfixes déjà configurés) : bnum_pj n'ouvre aucune connexion propre.
 */
final class BnumPjNextcloud
{
    private const string SESSION_QUOTA = 'bnum_pj_quota';
    private const int QUOTA_CACHE_SECONDS = 60;
    private const int QUOTA_TIMEOUT_SECONDS = 3;

    private ?roundrive_files_engine $engine = null;

    /**
     * @param rcmail $rc Instance Roundcube
     */
    public function __construct(private readonly rcmail $rc)
    {
    }

    /**
     * Indique si Nextcloud est configuré : activé en configuration et plugin roundrive chargé.
     *
     * @return bool
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    public function is_configured(): bool
    {
        return (bool) $this->rc->config->get('bnum_pj_nc_enabled', true)
            && $this->rc->plugins->get_plugin('roundrive') instanceof roundrive;
    }

    /**
     * Indique si Nextcloud est utilisable pour l'utilisateur courant.
     *
     * @return bool Faux si Nextcloud n'est pas configuré ou si le stockage n'est pas actif pour l'utilisateur
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    public function is_available(): bool
    {
        return $this->is_configured()
            && class_exists('mel_helper')
            && mel_helper::stockage_active();
    }

    /**
     * Retourne le quota Nextcloud disponible.
     *
     * La valeur est gardée en session (même une valeur inconnue) et la requête a un délai maximal court :
     * Nextcloud lent ou en panne coûte au plus un délai par minute et par utilisateur, pas un par page.
     *
     * @return int|null Octets disponibles (PHP_INT_MAX si illimité), null si inconnu ou indisponible
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    public function get_available_quota(): ?int
    {
        $cached = $_SESSION[self::SESSION_QUOTA] ?? null;

        if (is_array($cached) && (time() - (int) ($cached['at'] ?? 0)) < self::QUOTA_CACHE_SECONDS) {
            return $cached['available'];
        }

        $available = $this->get_engine()?->get_quota(self::QUOTA_TIMEOUT_SECONDS)['available'];
        $_SESSION[self::SESSION_QUOTA] = ['available' => $available, 'at' => time()];

        return $available;
    }

    /**
     * Ajoute un dossier à l'accès rapide de la modale de stockage (« dernier utilisé », « fréquents »).
     *
     * @param string $folder Dossier du drive utilisé avec succès
     *
     * @return void
     */
    public function remember_destination(string $folder): void
    {
        $this->get_engine()?->remember_quick_access($folder);
    }

    /**
     * Oublie le quota mémorisé (à appeler après un envoi de fichiers, qui le modifie).
     *
     * @return void
     */
    public function forget_quota(): void
    {
        unset($_SESSION[self::SESSION_QUOTA]);
    }

    /**
     * Envoie un fichier local dans le dossier Nextcloud donné (nom unique garanti).
     *
     * @param string $folder     Dossier de destination
     * @param string $filename   Nom du fichier
     * @param string $local_path Chemin du fichier local
     *
     * @return string Chemin final du fichier dans le drive
     *
     * @throws RuntimeException Si Nextcloud est indisponible ou si l'envoi échoue
     */
    #[\NoDiscard("Le chemin retourné est nécessaire pour le partage et pour le nettoyage en cas d'échec ultérieur")]
    public function store_file(string $folder, string $filename, string $local_path): string
    {
        return $this->require_engine()->upload_file($folder, $filename, $local_path, false);
    }

    /**
     * Enregistre les pièces jointes d'un message dans Nextcloud (nom unique garanti).
     *
     * @param int|string    $uid      UID du message
     * @param string        $mbox     Dossier IMAP du message
     * @param string        $folder   Dossier de destination
     * @param array<string> $mime_ids Identifiants MIME des pièces jointes à enregistrer
     *
     * @return array{saved: array<string, string>, errors: array<int, string>} Chemins par identifiant MIME, et erreurs
     *
     * @throws RuntimeException Si Nextcloud est indisponible
     */
    #[\NoDiscard("Le résultat contient les erreurs : un échec partiel ne lève pas d'exception, il doit être lu")]
    public function store_message_attachments(int|string $uid, string $mbox, string $folder, array $mime_ids): array
    {
        return $this->require_engine()->save_message_attachments($uid, $mbox, $folder, $mime_ids, '', false);
    }

    /**
     * Crée un lien de partage public (lecture seule, avec expiration).
     *
     * @param string $path Chemin du fichier dans le drive
     * @param int    $days Durée de validité en jours
     *
     * @return string URL de partage
     *
     * @throws RuntimeException Si Nextcloud refuse le partage
     */
    #[\NoDiscard("Le lien de partage est le seul résultat de cet appel")]
    public function share_link(string $path, int $days): string
    {
        return $this->require_engine()->create_share_link($path, $days);
    }

    /**
     * Construit le lien interne (tâche « stockage » de Roundcube) vers un fichier du drive.
     *
     * @param string $path Chemin du fichier dans le drive
     *
     * @return string|null URL absolue, null si l'identifiant du fichier est introuvable
     */
    #[\NoDiscard("null signale un échec sans exception : le résultat doit être lu")]
    public function internal_link(string $path): ?string
    {
        $file_id = $this->get_engine()?->get_file_id($path);

        if ($file_id === null) {
            return null;
        }

        // « /f/<id> » : même forme que les liens de fichiers déjà générés par roundrive (attach-link) ;
        // mel_nextcloud l'ajoute à l'URL Nextcloud configurée, qui porte déjà le préfixe d'application.
        $url = $this->rc->url([
            '_task' => 'stockage',
            '_params' => '/f/' . $file_id
        ], true, true);

        // L'URL absolue de rcmail peut contenir « // » dans le chemin (…/recette//?_task=…) : on le normalise
        return preg_replace('#(?<!:)/{2,}#', '/', $url) ?? $url;
    }

    /**
     * Supprime des fichiers du drive (meilleur effort, utilisé pour le nettoyage).
     *
     * @param array<string> $paths Chemins des fichiers dans le drive
     *
     * @return void
     */
    public function delete_files(array $paths): void
    {
        foreach ($paths as $path) {
            $this->get_engine()?->delete_file($path);
        }
    }

    /**
     * @return roundrive_files_engine|null Moteur roundrive, null s'il est indisponible
     */
    #[\NoDiscard("Le moteur retourné est le seul résultat de cet appel")]
    private function get_engine(): ?roundrive_files_engine
    {
        if ($this->engine !== null) {
            return $this->engine;
        }

        try {
            $plugin = $this->rc->plugins->get_plugin('roundrive');

            if ($plugin instanceof roundrive) {
                $this->engine = $plugin->get_engine();
            }
        } catch (Throwable $e) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, 'Moteur roundrive indisponible : ' . $e->getMessage());
            mel_logs::capture($e);
        }

        return $this->engine;
    }

    /**
     * @return roundrive_files_engine Moteur roundrive
     *
     * @throws RuntimeException Si le moteur est indisponible
     */
    #[\NoDiscard("Le moteur retourné est le seul résultat de cet appel")]
    private function require_engine(): roundrive_files_engine
    {
        return $this->get_engine() ?? throw new RuntimeException('Nextcloud (roundrive) indisponible');
    }
}
