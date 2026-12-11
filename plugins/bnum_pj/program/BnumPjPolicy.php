<?php
declare(strict_types = 1);

/**
 * Règles de décision du plugin bnum_pj.
 *
 * Classe sans dépendance à Roundcube : elle ne fait que décider à partir de
 * valeurs déjà collectées, ce qui la rend lisible et testable isolément.
 */
final readonly class BnumPjPolicy
{
    /** Envoi classique : les pièces jointes restent dans le message. */
    public const string SERVICE_NONE = 'none';

    /** Les pièces jointes sont remplacées par des liens de partage Nextcloud. */
    public const string SERVICE_NEXTCLOUD = 'nextcloud';

    /** L'envoi est délégué à France Transfert (plugin mel_france_transfert). */
    public const string SERVICE_FRANCE_TRANSFERT = 'francetransfert';

    /** Aucun service ne peut prendre le relais : envoi classique. */
    public const string SERVICE_UNMANAGED = 'unmanaged';

    /**
     * Choisit le service d'envoi des pièces jointes.
     *
     * Règles : en dessous du seuil utilisateur, envoi normal. Au-dessus,
     * Nextcloud si le quota et le plafond par fichier le permettent, sinon
     * France Transfert s'il est disponible (il applique ensuite ses propres
     * plafonds), sinon envoi classique.
     *
     * @param int      $total_size        Taille totale des pièces jointes (octets)
     * @param int      $largest_file_size Taille de la plus grosse pièce jointe (octets)
     * @param int      $threshold         Seuil utilisateur de bascule (octets)
     * @param int|null $nc_available      Quota Nextcloud disponible (octets), null si absent ou inconnu
     * @param int      $nc_max_file_size  Plafond administrateur par fichier pour Nextcloud (octets)
     * @param bool     $ft_available      France Transfert chargé et disponible
     *
     * @return string Une des constantes SERVICE_*
     */
    #[\NoDiscard("Le service choisi est le seul résultat de cet appel : l'ignorer revient à ne rien décider")]
    public function choose_send_service(
        int $total_size,
        int $largest_file_size,
        int $threshold,
        ?int $nc_available,
        int $nc_max_file_size,
        bool $ft_available
    ): string {
        if ($total_size <= $threshold) {
            return self::SERVICE_NONE;
        }

        if ($this->can_store_attachments($total_size, $largest_file_size, $nc_available, $nc_max_file_size)) {
            return self::SERVICE_NEXTCLOUD;
        }

        return $ft_available ? self::SERVICE_FRANCE_TRANSFERT : self::SERVICE_UNMANAGED;
    }

    /**
     * Indique si des pièces jointes tiennent dans Nextcloud (quota et plafond par fichier).
     *
     * @param int      $total_size        Taille totale des pièces jointes (octets)
     * @param int      $largest_file_size Taille de la plus grosse pièce jointe (octets)
     * @param int|null $nc_available      Quota Nextcloud disponible (octets), null si absent ou inconnu
     * @param int      $nc_max_file_size  Plafond administrateur par fichier (octets)
     *
     * @return bool
     */
    #[\NoDiscard("Fonction pure : sans utiliser le résultat, l'appel est inutile")]
    public function can_store_attachments(int $total_size, int $largest_file_size, ?int $nc_available, int $nc_max_file_size): bool
    {
        return $nc_available !== null
            && $largest_file_size <= $nc_max_file_size
            && $total_size <= $nc_available;
    }

    /**
     * Indique si un dossier IMAP est exclu du détachement (BALP, corbeille, spam).
     *
     * Les sous-dossiers de la corbeille et du spam sont exclus, ainsi que la
     * corbeille individuelle d'une BALP (suffixe « -individuelle »).
     *
     * @param string      $mbox       Dossier IMAP du message
     * @param string|null $balp_label Préfixe des BALP, null si non géré
     * @param string      $trash_mbox Dossier corbeille courant
     * @param string      $junk_mbox  Dossier spam courant
     * @param string      $delimiter  Délimiteur hiérarchique IMAP
     *
     * @return bool
     */
    #[\NoDiscard("Fonction pure : sans utiliser le résultat, l'appel est inutile")]
    public function is_excluded_folder(
        string $mbox,
        ?string $balp_label,
        string $trash_mbox,
        string $junk_mbox,
        string $delimiter
    ): bool {
        if ($balp_label !== null && $balp_label !== '' && str_starts_with($mbox, $balp_label)) {
            return true;
        }

        foreach ([$trash_mbox, $junk_mbox] as $excluded) {
            if ($excluded !== '' && ($mbox === $excluded || str_starts_with($mbox, $excluded . $delimiter))) {
                return true;
            }
        }

        return str_ends_with($mbox, '-individuelle');
    }

    /**
     * Indique si un type MIME correspond à un message signé ou chiffré (ou à une signature).
     *
     * @param string $mimetype Type MIME de la partie racine ou d'une partie du message
     *
     * @return bool
     */
    #[\NoDiscard("Fonction pure : sans utiliser le résultat, l'appel est inutile")]
    public function is_secured_mimetype(string $mimetype): bool
    {
        return in_array(strtolower($mimetype), [
            'multipart/signed',
            'multipart/encrypted',
            'application/pkcs7-mime',
            'application/x-pkcs7-mime',
            'application/pkcs7-signature',
            'application/x-pkcs7-signature',
            'application/pgp-signature',
            'application/pgp-encrypted'
        ], true);
    }
}
