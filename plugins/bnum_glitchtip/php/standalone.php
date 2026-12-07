<?php
declare(strict_types=1);

/**
 * Remontée autonome d'une erreur fatale PHP vers Glitchtip.
 *
 * Point d'entrée de secours appelé par le core (`rcmail_error_handler()` dans
 * `program/include/iniset.php`) lorsque le hook `fatal_error` n'a pas pu traiter l'erreur :
 * erreur survenue avant l'`init()` du plugin (chargement de `bnum`, démarrage du core), plugin
 * absent de `$config['plugins']`, ou hook en échec.
 *
 * Ne dépend ni de `bnum_plugin` ni de `rcmail` : il charge seulement le SDK et la classe
 * {@see Glitchtip}, et lit `config.inc.php` du plugin directement (`get_config()` n'est pas
 * disponible hors du cycle de vie du plugin). Ne passe volontairement pas par `php/loader.php`,
 * qui exige `bnum_plugin`.
 *
 * @param array{type: int, message: string, file: string, line: int} $error Résultat de error_get_last().
 * @return void
 */
return static function (array $error): void {
    $config = (static function (): array {
        $config = [];
        $config_file = __DIR__ . '/../config.inc.php';
        if (is_readable($config_file)) include $config_file;

        return $config;
    })();

    $dsn = (string) ($config['php_dsn'] ?? '');
    if ($dsn === '') return;

    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/helpers/LogLevel.php';
    require_once __DIR__ . '/helpers/constants.php';
    require_once __DIR__ . '/glitchtip.php';

    Glitchtip::Instance()->init($dsn, [
        'environment' => (string) ($config['env'] ?? 'dev'),
        'enable_logs' => false,
        'traces_sample_rate' => 0.0,
        'error_types' => $config['error_types'] ?? null,
    ]);

    Glitchtip::Instance()->captureFatalError($error);
};
