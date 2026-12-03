<?php
declare(strict_types = 1);

include_once __DIR__ . '/program/BnumPjPolicy.php';
include_once __DIR__ . '/program/BnumPjNextcloud.php';
include_once __DIR__ . '/program/BnumPjDetacher.php';

/**
 * Plugin bnum_pj : gestion des pièces jointes via Nextcloud, avec France Transfert en repli.
 *
 * À la rédaction : au-delà du seuil utilisateur (max_attachments_size, préférence
 * gérée par mel_france_transfert), les pièces jointes sont converties en liens de
 * partage Nextcloud (lecture seule, avec expiration). Si Nextcloud ne convient pas
 * (quota, absence, échec), l'envoi est délégué à France Transfert, qui garde
 * l'ensemble de son parcours (aucun code France Transfert n'est dupliqué ici).
 *
 * À la lecture : un bouton enregistre les pièces jointes dans Nextcloud puis les
 * détache du message, remplacées par des liens internes.
 *
 * Fonctionne avec ou sans mel_france_transfert. Sans Nextcloud utilisable, le
 * plugin ne fait rien (France Transfert fonctionne alors seul, comme avant).
 *
 * Hooks utilisés :
 * - startup               : charge le JavaScript quand le plugin est actif (log d'erreur si rien n'est utilisable)
 * - france_transfert_init : retire à France Transfert l'interception du bouton « Envoyer » quand bnum_pj la reprend
 * - message_load          : calcule si le détachement est possible pour le message ouvert
 */
final class bnum_pj extends bnum_plugin
{
    /** @var string Tâches Roundcube sur lesquelles le plugin est actif */
    public $task = 'mail';

    private const FRANCE_TRANSFERT_PLUGIN = 'mel_france_transfert';
    private const DEFAULT_THRESHOLD = 5000000;
    private const DEFAULT_MAX_NEXTCLOUD_FILE_SIZE = 1000000000;
    private const DEFAULT_SHARE_DAYS = 30;

    private ?BnumPjPolicy $policy = null;
    private ?BnumPjNextcloud $nextcloud = null;
    private ?bool $active = null;

    /**
     * Enregistre les actions et les hooks.
     *
     * @return void
     */
    #[Override]
    public function init()
    {
        $this->load_config();
        $this->add_texts('localization/', true);

        $this->register_actions([
            'plugin.bnum_pj_test' => [$this, 'action_test'],
            'plugin.bnum_pj_share' => [$this, 'action_share'],
            'plugin.bnum_pj_save_attachments' => [$this, 'action_save_attachments']
        ]);

        $this->add_hooks([
            'startup' => $this->hook_startup(...),
            'france_transfert_init' => $this->hook_france_transfert_init(...)
        ]);

        if (in_array($this->get_current_action(), ['show', 'preview'], true)) {
            $this->add_hook('message_load', $this->hook_message_load(...));
        }
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /**
     * Charge le JavaScript du plugin, ou journalise l'impossibilité de fonctionner.
     *
     * @param array<string, mixed> $args Arguments du hook startup
     *
     * @return array<string, mixed> Arguments (inchangés)
     */
    private function hook_startup(array $args): array
    {
        $action = $this->get_current_action();

        if (!in_array($action, ['compose', 'show', 'preview'], true)) {
            return $args;
        }

        if (!$this->is_active()) {
            $this->log_if_nothing_usable();
            return $args;
        }

        if ($action === 'compose') {
            $this->set_env('bnum_pj_ft_available', $this->is_france_transfert_loaded());
        }

        $this->include_module('main.js');

        return $args;
    }

    /**
     * Reprend à France Transfert l'interception du bouton « Envoyer » quand bnum_pj est actif.
     *
     * France Transfert reste chargé (hooks, dialogues, envoi) et bnum_pj lui
     * délègue l'envoi quand Nextcloud ne convient pas.
     *
     * @param array<string, mixed> $args Arguments du hook france_transfert_init
     *
     * @return array<string, mixed> Arguments (intercept_send éventuellement modifié)
     */
    private function hook_france_transfert_init(array $args): array
    {
        if ($this->is_active()) {
            $args['intercept_send'] = false;
        }

        return $args;
    }

    /**
     * Calcule l'état du détachement du message ouvert et l'expose à l'interface.
     *
     * @param array<string, mixed> $args Arguments du hook message_load (clé « object » : rcube_message)
     *
     * @return array<string, mixed> Arguments (inchangés)
     */
    private function hook_message_load(array $args): array
    {
        if (!$this->is_active()) {
            return $args;
        }

        $state = $this->compute_detach_state($args['object']);
        $state['message'] = $state['allowed'] ? '' : $this->gettext('detach_reason_' . $state['reason']);

        $this->set_env('bnum_pj_detach_state', $state);

        return $args;
    }

    // ------------------------------------------------------------------
    // Actions : rédaction
    // ------------------------------------------------------------------

    /**
     * Décide du service d'envoi des pièces jointes (appelée au clic sur « Envoyer »).
     *
     * @return void
     */
    public function action_test(): void
    {
        $this->assert_post_csrf();
        $this->assert_active();

        $compose = rcmail_action_mail_compose::get_compose_data($this->get_input('_id'));
        ['total' => $total, 'largest' => $largest] = $this->measure_attachments($compose['attachments'] ?? []);
        $threshold = $this->get_threshold();

        $nc_available = $total > $threshold ? $this->nextcloud()->get_available_quota() : null;

        $this->sendEncodedExit([
            'service' => $this->policy()->choose_send_service(
                $total,
                $largest,
                $threshold,
                $nc_available,
                $this->get_nc_max_file_size(),
                $this->is_france_transfert_loaded()
            )
        ]);
    }

    /**
     * Envoie les pièces jointes dans Nextcloud et retourne les liens de partage.
     *
     * Au moindre échec, les fichiers déjà envoyés sont supprimés et les pièces
     * jointes restent dans le message : l'interface bascule alors sur France
     * Transfert si disponible, sinon sur l'envoi classique.
     *
     * @return void
     */
    public function action_share(): void
    {
        $this->assert_post_csrf();
        $this->assert_active();

        $compose_id = $this->get_input('_id');
        $compose = rcmail_action_mail_compose::get_compose_data($compose_id);
        $days = $this->get_share_days();
        $folder = (string) $this->get_config('bnum_pj_nc_folder_send', 'Pièces jointes envoyées');
        $stored_paths = [];
        $links = [];

        try {
            foreach ($compose['attachments'] ?? [] as $id => $properties) {
                $path = $this->nextcloud()->store_file($folder, $properties['name'], $properties['path']);
                $stored_paths[] = $path;
                $links[] = [
                    'id' => (string) $id,
                    'name' => $properties['name'],
                    'size' => (int) $properties['size'],
                    'url' => $this->nextcloud()->share_link($path, $days)
                ];
            }
        } catch (Throwable $e) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Warn, "[bnum_pj] Échec Nextcloud à l'envoi : " . $e->getMessage());
            $this->nextcloud()->delete_files($stored_paths);

            $this->sendEncodedExit(['success' => false, 'ft_available' => $this->is_france_transfert_loaded()]);
        }

        $this->remove_compose_attachments($compose_id, array_column($links, 'id'));

        $this->sendEncodedExit([
            'success' => true,
            'links' => $links,
            'expiration' => (new DateTimeImmutable("+$days days"))->format('d/m/Y')
        ]);
    }

    // ------------------------------------------------------------------
    // Actions : lecture
    // ------------------------------------------------------------------

    /**
     * Enregistre les pièces jointes du message dans Nextcloud puis les détache.
     *
     * Les conditions sont réévaluées côté serveur (l'état exposé à l'interface
     * n'est qu'indicatif). En cas d'échec, le message n'est pas modifié et les
     * fichiers déjà envoyés sont supprimés.
     *
     * @return void
     */
    public function action_save_attachments(): void
    {
        $this->assert_post_csrf();
        $this->assert_active();

        $uid = (int) $this->get_input_post('_uid');
        $mbox = (string) $this->get_input_post('_mbox');
        $message = new rcube_message($uid, $mbox);

        if (empty($message->headers)) {
            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_error')]);
        }

        $state = $this->compute_detach_state($message);

        if (!$state['allowed']) {
            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_reason_' . $state['reason'])]);
        }

        $folder = (string) $this->get_config('bnum_pj_nc_folder_received', 'Pièces jointes reçues');
        $stored_paths = [];

        try {
            $mime_ids = array_map(fn($attachment) => (string) $attachment->mime_id, $this->get_detachable_attachments($message));
            $result = $this->nextcloud()->store_message_attachments($uid, $mbox, $folder, $mime_ids);
            $stored_paths = array_values($result['saved']);

            if ($result['errors'] || count($result['saved']) !== count($mime_ids)) {
                throw new RuntimeException('Enregistrement Nextcloud incomplet : ' . implode(' | ', $result['errors']));
            }

            $links = $this->build_internal_links($result['saved']);
            $new_uid = (new BnumPjDetacher($this->rc()))->detach($message, $mbox, $links);

            if ($new_uid === false) {
                throw new RuntimeException('Réenregistrement du message impossible');
            }
        } catch (Throwable $e) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, "[bnum_pj] Détachement impossible (uid=$uid) : " . $e->getMessage());
            $this->nextcloud()->delete_files($stored_paths);

            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_error')]);
        }

        $this->sendEncodedExit([
            'success' => true,
            'new_uid' => $new_uid,
            'mbox' => $mbox,
            'count' => count($links),
            'folder' => $folder
        ]);
    }

    // ------------------------------------------------------------------
    // Logique interne
    // ------------------------------------------------------------------

    /**
     * Construit les liens internes vers les fichiers enregistrés dans Nextcloud.
     *
     * @param array<string, string> $saved Chemins Nextcloud indexés par identifiant MIME
     *
     * @return array<string, array{name: string, url: string}> Liens indexés par identifiant MIME
     *
     * @throws RuntimeException Si le lien interne d'un fichier est introuvable
     */
    private function build_internal_links(array $saved): array
    {
        $links = [];

        foreach ($saved as $mime_id => $path) {
            $url = $this->nextcloud()->internal_link($path);

            if ($url === null) {
                throw new RuntimeException("Lien interne introuvable pour $path");
            }

            $links[(string) $mime_id] = ['name' => basename($path), 'url' => $url];
        }

        return $links;
    }

    /**
     * Détermine si les pièces jointes d'un message peuvent être détachées vers Nextcloud.
     *
     * @param rcube_message $message Message ouvert
     *
     * @return array{allowed: bool, reason: string, count: int} Raison vide si autorisé
     */
    private function compute_detach_state(rcube_message $message): array
    {
        $attachments = $this->get_detachable_attachments($message);
        $deny = fn(string $reason): array => ['allowed' => false, 'reason' => $reason, 'count' => count($attachments)];

        if (!$attachments) {
            return $deny('no_attachments');
        }

        if ($this->is_secured_message($message)) {
            return $deny('secured');
        }

        $excluded = $this->policy()->is_excluded_folder(
            (string) $message->folder,
            $this->get_balp_label(),
            (string) $this->get_config('trash_mbox', ''),
            (string) $this->get_config('junk_mbox', ''),
            self::get_imap_delimiter()
        );

        if ($excluded) {
            return $deny('excluded_folder');
        }

        ['total' => $total, 'largest' => $largest] = $this->measure_attachments(array_map(fn($attachment) => ['size' => $attachment->size], $attachments));

        if (!$this->policy()->can_store_attachments($total, $largest, $this->nextcloud()->get_available_quota(), $this->get_nc_max_file_size())) {
            return $deny('quota');
        }

        return ['allowed' => true, 'reason' => '', 'count' => count($attachments)];
    }

    /**
     * Retourne les pièces jointes réellement détachables (hors signatures).
     *
     * @param rcube_message $message Message ouvert
     *
     * @return rcube_message_part[] Pièces jointes
     */
    private function get_detachable_attachments(rcube_message $message): array
    {
        return array_values(array_filter(
            $message->attachments,
            fn($attachment) => !$this->policy()->is_secured_mimetype((string) $attachment->mimetype)
        ));
    }

    /**
     * Indique si le message est signé ou chiffré (le détachement casserait la signature).
     *
     * @param rcube_message $message Message ouvert
     *
     * @return bool
     */
    private function is_secured_message(rcube_message $message): bool
    {
        if (!empty($message->pgp_mime) || !empty($message->encrypted_part)) {
            return true;
        }

        if ($this->policy()->is_secured_mimetype((string) ($message->headers->ctype ?? ''))) {
            return true;
        }

        foreach ($message->mime_parts as $part) {
            if ($this->policy()->is_secured_mimetype((string) ($part->mimetype ?? '')) || $this->policy()->is_secured_mimetype((string) ($part->realtype ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retire des pièces jointes de la session de rédaction (et supprime leurs fichiers temporaires).
     *
     * @param string   $compose_id Identifiant de la session de rédaction
     * @param string[] $ids        Identifiants des pièces jointes à retirer
     *
     * @return void
     */
    private function remove_compose_attachments(string $compose_id, array $ids): void
    {
        foreach ($ids as $id) {
            $this->rc()->plugins->exec_hook('attachment_delete', ['id' => $id, 'group' => $compose_id]);
        }

        $compose = rcmail_action_mail_compose::get_compose_data($compose_id);

        foreach ($ids as $id) {
            unset($compose['attachments'][$id]);
        }

        rcmail_action_mail_compose::set_compose_data($compose_id, $compose);
    }

    /**
     * Calcule la taille totale et la plus grosse taille d'une liste de pièces jointes.
     *
     * @param array<array-key, array{size?: int|string}> $attachments Pièces jointes (clé « size »)
     *
     * @return array{total: int, largest: int} Tailles en octets
     */
    private function measure_attachments(array $attachments): array
    {
        $sizes = array_map(fn($attachment) => (int) ($attachment['size'] ?? 0), $attachments);

        return ['total' => array_sum($sizes), 'largest' => $sizes ? max($sizes) : 0];
    }

    /**
     * Journalise l'impossibilité de fonctionner quand ni Nextcloud ni France Transfert ne sont configurés.
     *
     * L'absence de stockage pour un utilisateur donné n'est pas une erreur de configuration : seul
     * le cas « rien n'est configuré » est journalisé.
     *
     * @return void
     */
    private function log_if_nothing_usable(): void
    {
        if (!$this->nextcloud()->is_configured() && !$this->is_france_transfert_loaded()) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, '[bnum_pj] Ni Nextcloud ni France Transfert ne sont disponibles : le plugin est inactif');
        }
    }

    /**
     * Indique si le plugin doit agir pour l'utilisateur courant (Nextcloud utilisable).
     *
     * Évalué à la demande et mémorisé : les hooks l'interrogent au démarrage, une
     * fois tous les plugins chargés.
     *
     * @return bool
     */
    private function is_active(): bool
    {
        return $this->active ??= $this->nextcloud()->is_available();
    }

    /**
     * Interrompt la requête (403) si le plugin n'est pas actif pour l'utilisateur.
     *
     * @return void
     */
    private function assert_active(): void
    {
        if (!$this->is_active()) {
            $this->sendExit('', ['HTTP/1.1 403 Forbidden']);
        }
    }

    /**
     * @return bool Le plugin mel_france_transfert est chargé
     */
    private function is_france_transfert_loaded(): bool
    {
        return $this->api->get_plugin(self::FRANCE_TRANSFERT_PLUGIN) !== null;
    }

    /**
     * @return string|null Préfixe des BALP, null si le driver ne le fournit pas
     */
    private function get_balp_label(): ?string
    {
        return class_exists('driver_mel') ? driver_mel::gi()->getBalpLabel() : null;
    }

    /**
     * @return int Seuil utilisateur de bascule (octets), clé partagée avec mel_france_transfert
     */
    private function get_threshold(): int
    {
        return (int) $this->get_config('max_attachments_size', self::DEFAULT_THRESHOLD);
    }

    /**
     * @return int Plafond Nextcloud par fichier (octets)
     */
    private function get_nc_max_file_size(): int
    {
        return (int) $this->get_config('bnum_pj_nc_max_file_size', self::DEFAULT_MAX_NEXTCLOUD_FILE_SIZE);
    }

    /**
     * @return int Durée de validité des liens de partage (jours)
     */
    private function get_share_days(): int
    {
        return max(1, (int) $this->get_config('bnum_pj_nc_share_days', self::DEFAULT_SHARE_DAYS));
    }

    private function policy(): BnumPjPolicy
    {
        return $this->policy ??= new BnumPjPolicy();
    }

    private function nextcloud(): BnumPjNextcloud
    {
        return $this->nextcloud ??= new BnumPjNextcloud($this->rc());
    }
}
