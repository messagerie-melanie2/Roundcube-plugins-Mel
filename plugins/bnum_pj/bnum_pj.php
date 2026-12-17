<?php
declare(strict_types = 1);

use MelLogs\ExtraLog;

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
 * - france_transfert_save_message : exempte du contrôle de taille France Transfert la réécriture du message détaché
 * - message_load          : calcule si le détachement est possible pour le message ouvert
 */
final class bnum_pj extends bnum_plugin
{
    /** @var string Tâches Roundcube sur lesquelles le plugin est actif */
    public $task = 'mail';

    private const string FRANCE_TRANSFERT_PLUGIN = 'mel_france_transfert';
    private const int DEFAULT_THRESHOLD = 5000000;
    private const int DEFAULT_MAX_NEXTCLOUD_FILE_SIZE = 1000000000;
    private const int DEFAULT_SHARE_DAYS = 30;
    private const string DEFAULT_FOLDER_SEND = 'Pièces jointes envoyées';
    private const string DEFAULT_FOLDER_RECEIVED = 'Pièces jointes reçues';
    private const string SESSION_FAILURES = 'bnum_pj_failures';
    private const int FAILURE_ALERT_THRESHOLD = 3;
    private const int MAX_FOLDER_LENGTH = 255;
    private const int MAX_FOLDER_DEPTH = 10;
    private const string PREF_LAST_FOLDER_SEND = 'bnum_pj_last_folder_send';
    private const string PREF_LAST_FOLDER_RECEIVED = 'bnum_pj_last_folder_received';

    private ?BnumPjPolicy $policy = null;
    private ?BnumPjNextcloud $nextcloud = null;
    private ?bool $active = null;

    /**
     * Enregistre les actions et les hooks.
     *
     * @return void
     */
    #[\Override]
    public function init(): void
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
            'france_transfert_init' => $this->hook_france_transfert_init(...),
            'france_transfert_save_message' => $this->hook_france_transfert_save_message(...)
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
        $is_list = $this->get_current_task() === 'mail' && $this->is_index_action();

        if (!$is_list && !in_array($action, ['compose', 'show', 'preview'], true)) {
            return $args;
        }

        if (!$this->is_active()) {
            // La liste est chargée en permanence : pas de journal à chaque affichage
            if (!$is_list) {
                $this->log_if_nothing_usable();
            }

            return $args;
        }

        if ($action === 'compose') {
            $this->set_env('bnum_pj_ft_available', $this->is_france_transfert_loaded());
            $this->set_env('bnum_pj_default_folder', $this->get_default_folder(self::PREF_LAST_FOLDER_SEND, 'bnum_pj_nc_folder_send', self::DEFAULT_FOLDER_SEND));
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
        if (!$this->is_active()) {
            return $args;
        }

        $args['intercept_send'] = false;

        // Texte de composition : le détachement passe par le stockage seulement s'il reste du quota
        $quota = $this->get_current_task() === 'mail' && $this->get_current_action() === 'compose'
            ? $this->nextcloud()->get_available_quota()
            : null;
        $args['storage_detach'] = $quota !== null && $quota > 0;

        return $args;
    }

    /**
     * Exempte du contrôle de taille de France Transfert l'enregistrement du message détaché.
     *
     * Ce contrôle vise les brouillons : appliqué à la réécriture d'un message dont les pièces
     * jointes viennent d'être remplacées par des liens, il la refusait dès que le message
     * dépassait 4/3 du seuil utilisateur.
     *
     * @param array<string, mixed> $args Arguments du hook france_transfert_save_message
     *
     * @return array<string, mixed> Arguments (check_size éventuellement désactivé)
     */
    private function hook_france_transfert_save_message(array $args): array
    {
        if (BnumPjDetacher::is_saving()) {
            $args['check_size'] = false;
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

        // Pas de lecture du quota ici : cet appel a lieu à chaque ouverture de message, un Nextcloud lent bloquerait l'aperçu.
        // Le quota est contrôlé à l'action (voir action_save_attachments).
        $state = $this->compute_detach_state($args['object'], false);
        $state['message'] = $state['allowed'] ? '' : $this->gettext('detach_reason_' . $state['reason']);

        $this->set_env('bnum_pj_detach_state', $state);
        $this->set_env('bnum_pj_default_folder', $this->get_default_folder(self::PREF_LAST_FOLDER_RECEIVED, 'bnum_pj_nc_folder_received', self::DEFAULT_FOLDER_RECEIVED));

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
        $attachments = $compose['attachments'] ?? [];
        $kept_inline = $this->get_inline_attachment_ids($attachments);
        ['total' => $total, 'largest' => $largest] = $this->measure_attachments(array_diff_key($attachments, array_flip($kept_inline)));
        $threshold = $this->get_threshold();

        $nc_available = $total > $threshold ? $this->nextcloud()->get_available_quota() : null;

        $service = $this->policy()->choose_send_service(
            $total,
            $largest,
            $threshold,
            $nc_available,
            $this->get_nc_max_file_size(),
            $this->is_france_transfert_loaded()
        );

        $this->sendEncodedExit(['service' => $service]);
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
        $folder = $this->resolve_destination_folder(self::PREF_LAST_FOLDER_SEND, 'bnum_pj_nc_folder_send', self::DEFAULT_FOLDER_SEND);
        $stored_paths = [];
        $links = [];
        $attachments = $compose['attachments'] ?? [];
        $kept_inline = $this->get_inline_attachment_ids($attachments);

        try {
            foreach (array_diff_key($attachments, array_flip($kept_inline)) as $id => $properties) {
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
            $this->capture_exception($e, "Échec Nextcloud à l'envoi des pièces jointes (compose=$compose_id)");
            $this->nextcloud()->delete_files($stored_paths);

            $this->sendEncodedExit(['success' => false, 'ft_available' => $this->is_france_transfert_loaded()]);
        }

        mel_logs::gi()->log(\MelLogs\LogLevel::Info, count($links) . " pièce(s) jointe(s) partagée(s) par lien Nextcloud (dossier : $folder)");
        $this->reset_failures();
        $this->nextcloud()->forget_quota();
        $this->nextcloud()->remember_destination($folder);
        $this->remember_folder(self::PREF_LAST_FOLDER_SEND, $folder);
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
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, "Détachement impossible : message introuvable (uid=$uid)");
            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_error')]);
        }

        $state = $this->compute_detach_state($message, true);

        if (!$state['allowed']) {
            // L'interface ne propose pas l'action dans ces cas : un appel direct est à surveiller
            mel_logs::suspect(\MelLogs\LogLevel::Warn, "Détachement refusé côté serveur : {$state['reason']} (message uid=$uid, mbox=$mbox)");
            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_reason_' . $state['reason'])]);
        }

        $folder = $this->resolve_destination_folder(self::PREF_LAST_FOLDER_RECEIVED, 'bnum_pj_nc_folder_received', self::DEFAULT_FOLDER_RECEIVED);
        $stored_paths = [];
        $new_uid = null;
        $detacher = new BnumPjDetacher($this->rc());
        $step = 'enregistrement des pièces jointes';

        try {
            $mime_ids = array_map(fn($attachment) => (string) $attachment->mime_id, $this->get_detachable_attachments($message));
            $result = $this->nextcloud()->store_message_attachments($uid, $mbox, $folder, $mime_ids);
            $stored_paths = array_values($result['saved']);

            if ($result['errors'] || count($result['saved']) !== count($mime_ids)) {
                throw new RuntimeException('Enregistrement Nextcloud incomplet : ' . implode(' | ', $result['errors']));
            }

            $step = 'construction des liens internes';
            $sizes = [];
            foreach ($this->get_detachable_attachments($message) as $attachment) {
                $sizes[(string) $attachment->mime_id] = (int) $attachment->size;
            }

            $links = $this->build_internal_links($result['saved'], $sizes);

            $step = 'réécriture du message';
            $new_uid = $detacher->detach($message, $mbox, $links);

            if ($new_uid === false) {
                throw new RuntimeException('Réenregistrement du message impossible');
            }

            // L'original n'est écarté qu'après relecture du message réécrit : sans les liens
            // ou avec un corps incomplet, l'utilisateur perdrait des informations.
            $step = 'vérification du message réécrit';
            $check = $detacher->verify($new_uid, $mbox, $links, $message);

            if (!$check['ok']) {
                throw new RuntimeException('Le message réécrit est incomplet (' . $check['details'] . ')');
            }

            $step = "déplacement de l'original dans la corbeille";
            $detacher->remove_original($uid, $mbox);
        } catch (Throwable $e) {
            $this->capture_exception($e, "Détachement impossible (uid=$uid, étape : $step)");
            $this->discard_rewritten_message($detacher, $new_uid, $mbox);
            $this->nextcloud()->delete_files($stored_paths);

            $this->sendEncodedExit(['success' => false, 'error' => $this->gettext('detach_error')]);
        }

        mel_logs::gi()->log(\MelLogs\LogLevel::Info, count($links) . " pièce(s) jointe(s) détachée(s) vers Nextcloud (uid=$uid, dossier : $folder)");
        $this->reset_failures();
        $this->nextcloud()->forget_quota();
        $this->nextcloud()->remember_destination($folder);
        $this->remember_folder(self::PREF_LAST_FOLDER_RECEIVED, $folder);

        $this->sendEncodedExit([
            'success' => true,
            'new_uid' => $new_uid,
            'mbox' => $mbox,
            'count' => count($links),
            'folder' => $folder
        ]);
    }

    /**
     * Supprime le message réécrit quand le détachement échoue : l'original reste alors seul, sans doublon,
     * et les fichiers Nextcloud (que les liens du message réécrit désignaient) sont nettoyés par l'appelant.
     *
     * @param BnumPjDetacher $detacher Détacheur
     * @param int|false|null $new_uid  UID du message réécrit, vide s'il n'a pas été créé
     * @param string         $mbox     Dossier IMAP
     *
     * @return void
     */
    private function discard_rewritten_message(BnumPjDetacher $detacher, int|false|null $new_uid, string $mbox): void
    {
        if (!$new_uid) {
            return;
        }

        try {
            $detacher->discard($new_uid, $mbox);
        } catch (Throwable $e) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, "Message réécrit (uid=$new_uid) non supprimé après échec : " . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------
    // Journalisation
    // ------------------------------------------------------------------

    /**
     * Compte les échecs de la session et alerte (GlitchTip) quand ils se répètent.
     *
     * Plusieurs échecs d'affilée peuvent signaler un abus ou une panne Nextcloud. L'alerte n'est
     * émise qu'une fois, au seuil. Le compteur est remis à zéro par {@see reset_failures()}.
     *
     * @param string $context Contexte du dernier échec
     *
     * @return void
     */
    private function register_failure(string $context): void
    {
        $count = ((int) ($_SESSION[self::SESSION_FAILURES] ?? 0)) + 1;
        $_SESSION[self::SESSION_FAILURES] = $count;

        if ($count === self::FAILURE_ALERT_THRESHOLD) {
            mel_logs::suspect(\MelLogs\LogLevel::Warn, "Échecs répétés du plugin ($count à la suite), dernier échec : $context");
        }
    }

    /**
     * Remet à zéro le compteur d'échecs (après une opération réussie).
     *
     * @return void
     */
    private function reset_failures(): void
    {
        unset($_SESSION[self::SESSION_FAILURES]);
    }

    /**
     * Journalise une exception avec son contexte et la transmet à la capture d'erreurs (GlitchTip).
     *
     * Le log local porte le contexte (uid, étape…) ; la capture transmet l'exception complète
     * (classe, fichier, ligne, trace), que le seul message ne donne pas.
     *
     * @param Throwable $e       Exception à journaliser
     * @param string    $context Contexte de l'échec
     *
     * @return void
     */
    private function capture_exception(Throwable $e, string $context): void
    {
        mel_logs::gi()->log(\MelLogs\LogLevel::Error, $context . ' : ' . $e->getMessage());
        mel_logs::capture($e);
        $this->register_failure($context);
    }

    // ------------------------------------------------------------------
    // Dossier de destination
    // ------------------------------------------------------------------

    /**
     * Dossier proposé par défaut : le dernier utilisé (préférence), sinon celui de la configuration.
     *
     * @param string $pref_key       Clé de préférence du dernier dossier utilisé
     * @param string $config_key     Clé de configuration du dossier par défaut
     * @param string $fallback_value Valeur si rien n'est configuré
     *
     * @return string Dossier relatif à la racine du drive
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_default_folder(string $pref_key, string $config_key, string $fallback_value): string
    {
        $last = $this->normalize_folder((string) $this->rc()->config->get($pref_key, ''), false);

        return $last !== '' ? $last : (string) $this->get_config($config_key, $fallback_value);
    }

    /**
     * Dossier de destination demandé par l'interface (`_dest`), à défaut le dossier par défaut.
     *
     * @param string $pref_key       Clé de préférence du dernier dossier utilisé
     * @param string $config_key     Clé de configuration du dossier par défaut
     * @param string $fallback_value Valeur si rien n'est configuré
     *
     * @return string Dossier relatif à la racine du drive
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function resolve_destination_folder(string $pref_key, string $config_key, string $fallback_value): string
    {
        $requested = $this->normalize_folder((string) $this->get_input_post('_dest'));

        return $requested !== '' ? $requested : $this->get_default_folder($pref_key, $config_key, $fallback_value);
    }

    /**
     * Nettoie un dossier venant du client : retire le libellé racine de roundrive, les « / » de tête
     * et refuse toute remontée de répertoire (« .. »).
     *
     * @param string $folder Dossier brut
     * @param bool   $report Journalise (GlitchTip) un dossier refusé : à désactiver pour une valeur déjà mémorisée
     *
     * @return string Dossier propre, vide si invalide
     */
    #[\NoDiscard("Un dossier invalide retourne une chaîne vide : le résultat doit être lu")]
    private function normalize_folder(string $folder, bool $report = true): string
    {
        $raw = $folder;
        $root_label = $this->rc()->gettext('roundrive.files');

        if ($root_label !== '' && !str_starts_with($root_label, '[')) {
            $folder = str_replace($root_label, '/', $folder);
        }

        $segments = array_values(array_filter(explode('/', $folder), static fn(string $segment): bool => $segment !== '' && $segment !== '.'));
        $normalized = implode('/', $segments);

        // Borne la taille : la valeur est mémorisée dans les préférences utilisateur
        $reason = match (true) {
            in_array('..', $segments, true) => 'parent_directory',
            strlen($normalized) > self::MAX_FOLDER_LENGTH => 'too_long',
            count($segments) > self::MAX_FOLDER_DEPTH => 'too_deep',
            default => null
        };

        if ($reason === null) {
            return $normalized;
        }

        // Un client normal ne peut pas produire ces valeurs : la requête a été forgée
        if ($report) {
            mel_logs::suspect(
                \MelLogs\LogLevel::Warn,
                "Dossier de destination refusé : $reason (longueur " . strlen($raw) . ', valeur ' . json_encode(mb_substr($raw, 0, 100)) . ')'
            );
        }

        return '';
    }

    /**
     * Mémorise le dossier utilisé pour le proposer la prochaine fois (préférence utilisateur Roundcube).
     *
     * @param string $pref_key Clé de préférence
     * @param string $folder   Dossier utilisé avec succès
     *
     * @return void
     */
    #[ExtraLog()]
    private function remember_folder(string $pref_key, string $folder): void
    {
        if (!$this->rc()->user->save_prefs([$pref_key => $folder])) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Warn, "Dernier dossier non mémorisé ($pref_key)");
        }
    }

    // ------------------------------------------------------------------
    // Logique interne
    // ------------------------------------------------------------------

    /**
     * Construit les liens internes vers les fichiers enregistrés dans Nextcloud.
     *
     * @param array<string, string> $saved Chemins Nextcloud indexés par identifiant MIME
     * @param array<string, int>    $sizes Tailles (octets) indexées par identifiant MIME
     *
     * @return array<string, array{name: string, url: string, size?: int}> Liens indexés par identifiant MIME
     *
     * @throws RuntimeException Si le lien interne d'un fichier est introuvable
     */
    #[\NoDiscard("Les liens construits sont le seul résultat de cet appel")]
    private function build_internal_links(array $saved, array $sizes = []): array
    {
        $links = [];

        foreach ($saved as $mime_id => $path) {
            $url = $this->nextcloud()->internal_link($path);

            if ($url === null) {
                throw new RuntimeException("Lien interne introuvable pour $path");
            }

            $links[(string) $mime_id] = ['name' => basename($path), 'url' => $url];

            if (isset($sizes[(string) $mime_id])) {
                $links[(string) $mime_id]['size'] = $sizes[(string) $mime_id];
            }
        }

        return $links;
    }

    /**
     * Détermine si les pièces jointes d'un message peuvent être détachées vers Nextcloud.
     *
     * @param rcube_message $message     Message ouvert
     * @param bool          $check_quota Vérifie aussi le quota Nextcloud (appel réseau : à réserver à l'action, pas à l'aperçu)
     *
     * @return array{allowed: bool, reason: string, count: int} Raison vide si autorisé
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function compute_detach_state(rcube_message $message, bool $check_quota): array
    {
        $attachments = $this->get_detachable_attachments($message);
        $deny = fn(string $reason): array => ['allowed' => false, 'reason' => $reason, 'count' => count($attachments)];

        if (!$attachments) {
            return $deny('no_attachments');
        }

        if ($this->is_secured_message($message)) {
            return $deny('secured');
        }

        $refusal = $this->policy()->rebuild_refusal_reason(
            $this->count_displayed_text_parts($message),
            array_map(static fn($part): string => (string) ($part->mimetype ?? ''), array_values($message->mime_parts))
        );

        if ($refusal !== null) {
            return $deny($refusal);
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

        if (!$check_quota) {
            return ['allowed' => true, 'reason' => '', 'count' => count($attachments)];
        }

        ['total' => $total, 'largest' => $largest] = $this->measure_attachments(array_map(fn($attachment) => ['size' => $attachment->size], $attachments));

        if (!$this->policy()->can_store_attachments($total, $largest, $this->nextcloud()->get_available_quota(), $this->get_nc_max_file_size())) {
            return $deny('quota');
        }

        return ['allowed' => true, 'reason' => '', 'count' => count($attachments)];
    }

    /**
     * Retourne les pièces jointes réellement détachables.
     *
     * Exclut les signatures, les invitations et les images intégrées au corps (voir {@see BnumPjPolicy::select_detachable()}).
     *
     * @param rcube_message $message Message ouvert
     *
     * @return rcube_message_part[] Pièces jointes
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_detachable_attachments(rcube_message $message): array
    {
        $candidates = [];
        $needs_html = false;

        foreach ($message->attachments as $attachment) {
            $content_id = (string) ($attachment->content_id ?? '');
            $needs_html = $needs_html || $content_id !== '';
            $candidates[] = ['mime_id' => (string) $attachment->mime_id, 'mimetype' => (string) $attachment->mimetype, 'content_id' => $content_id];
        }

        // Le HTML n'est lu que s'il y a des références possibles à chercher
        $html = $needs_html && $message->has_html_part() ? (string) $message->first_html_part() : '';
        $detachable_ids = $this->policy()->select_detachable($candidates, $html);

        return array_values(array_filter(
            $message->attachments,
            static fn($attachment): bool => in_array((string) $attachment->mime_id, $detachable_ids, true)
        ));
    }

    /**
     * Compte les parties de texte affichées dans le corps du message.
     *
     * @param rcube_message $message Message ouvert
     *
     * @return int Nombre de parties `text/*` affichées
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function count_displayed_text_parts(rcube_message $message): int
    {
        return count(array_filter(
            $message->parts,
            static fn($part): bool => str_starts_with(strtolower((string) ($part->mimetype ?? '')), 'text/')
        ));
    }

    /**
     * Identifiants des pièces jointes de la rédaction affichées dans le corps (images collées), signalés par le client.
     *
     * Seuls les identifiants qui désignent réellement une pièce jointe du brouillon sont retenus.
     * Cette information ne sert qu'à ne pas détacher ces images : elle n'ouvre aucun droit.
     *
     * @param array<array-key, mixed> $attachments Pièces jointes du brouillon, indexées par identifiant
     *
     * @return array<int, string> Identifiants à conserver dans le message
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_inline_attachment_ids(array $attachments): array
    {
        $reported = preg_split('/[\s,]+/', (string) $this->get_input('_inline'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_intersect(array_map('strval', array_keys($attachments)), $reported));
    }

    /**
     * Indique si le message est signé ou chiffré (le détachement casserait la signature).
     *
     * @param rcube_message $message Message ouvert
     *
     * @return bool
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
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
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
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
    #[ExtraLog()]
    private function log_if_nothing_usable(): void
    {
        if (!$this->nextcloud()->is_configured() && !$this->is_france_transfert_loaded()) {
            mel_logs::gi()->log(\MelLogs\LogLevel::Error, 'Ni Nextcloud ni France Transfert ne sont disponibles : le plugin bnum_pj est inactif');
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
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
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
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function is_france_transfert_loaded(): bool
    {
        return $this->api->get_plugin(self::FRANCE_TRANSFERT_PLUGIN) !== null;
    }

    /**
     * @return string|null Préfixe des BALP, null si le driver ne le fournit pas
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_balp_label(): ?string
    {
        return class_exists('driver_mel') ? driver_mel::gi()->getBalpLabel() : null;
    }

    /**
     * @return int Seuil utilisateur de bascule (octets), clé partagée avec mel_france_transfert
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_threshold(): int
    {
        return (int) $this->get_config('max_attachments_size', self::DEFAULT_THRESHOLD);
    }

    /**
     * @return int Plafond Nextcloud par fichier (octets)
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_nc_max_file_size(): int
    {
        return (int) $this->get_config('bnum_pj_nc_max_file_size', self::DEFAULT_MAX_NEXTCLOUD_FILE_SIZE);
    }

    /**
     * @return int Durée de validité des liens de partage (jours)
     */
    #[\NoDiscard("Lecture sans effet de bord : sans utiliser le résultat, l'appel est inutile")]
    private function get_share_days(): int
    {
        return max(1, (int) $this->get_config('bnum_pj_nc_share_days', self::DEFAULT_SHARE_DAYS));
    }

    /**
     * @return BnumPjPolicy Règles de décision (instance mémorisée)
     */
    #[\NoDiscard("L'accesseur n'a aucun effet de bord : ignorer l'instance rend l'appel inutile")]
    private function policy(): BnumPjPolicy
    {
        return $this->policy ??= new BnumPjPolicy();
    }

    /**
     * @return BnumPjNextcloud Façade Nextcloud (instance mémorisée)
     */
    #[\NoDiscard("L'accesseur n'a aucun effet de bord : ignorer l'instance rend l'appel inutile")]
    private function nextcloud(): BnumPjNextcloud
    {
        return $this->nextcloud ??= new BnumPjNextcloud($this->rc());
    }
}
