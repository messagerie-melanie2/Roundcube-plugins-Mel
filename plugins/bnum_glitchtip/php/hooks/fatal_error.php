<?php
declare(strict_types=1);

use bnum_glitchtip\types\scope;

/**
 * Hook "fatal_error" (projet, déclenché par le core juste avant l'exit() de
 * rcmail_fatal_error() dans program/include/iniset.php).
 *
 * Remonte vers Glitchtip une erreur fatale PHP (E_ERROR/E_PARSE) qui serait sinon
 * perdue : le SDK Sentry enregistre son propre shutdown handler trop tard (pendant le
 * hook `startup`) pour s'exécuter avant l'exit() du core.
 *
 * @param scope $plugin Instance du plugin, utilisée pour lire la configuration.
 * @param array $args Arguments transmis par le hook ; contient `error` (résultat de error_get_last()).
 * @return array Les arguments inchangés, tels que reçus.
 */
return static function (scope $plugin, array $args): array {
    $error = $args['error'] ?? null;
    if (!is_array($error)) return $args;

    try {
        $plugin->_ensureGlitchtipIsInitialized();
        Glitchtip::Instance()->captureFatalError($error);
        // Indique au core que l'erreur est traitée : sinon il déclenche le fallback autonome.
        $args['handled'] = true;
    } catch (\Throwable $e) {
        $message = sprintf('[bnum_glitchtip] échec de la remontée de l\'erreur fatale : %s', $e->getMessage());
        if (class_exists('mel_logs')) {
            mel_logs::l(
                \MelLogs\LogLevel::Error,
                $message
            );
        }
        else {
            Glitchtip::Instance()->log(\LogLevel::Error->value, $message);
            Glitchtip::Instance()->flush();
        }
    }

    return $args;
};
