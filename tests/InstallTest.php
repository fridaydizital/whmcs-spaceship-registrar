<?php
// Smoke-test the extracted layout without a WHMCS installation or network access.
if (PHP_SAPI !== 'cli') exit(1);
if (!isset($argv[1]) || !is_dir($argv[1])) throw new RuntimeException('Supply the extraction directory.');
define('ROOTDIR', realpath($argv[1]));
define('WHMCS', true);
$registered = [];
function add_hook($event, $priority, $callback)
{
    global $registered;
    if (!is_callable($callback)) throw new RuntimeException('Invalid callback for '.$event);
    $registered[$event][] = $callback;
}

require ROOTDIR.'/includes/hooks/friday_spaceship.php';
$base = ROOTDIR.'/modules/registrars/spaceship/';
require $base.'spaceship.php';
$manifest = json_decode(file_get_contents($base.'whmcs.json'), true, 512, JSON_THROW_ON_ERROR);
$config = spaceship_getConfigArray();
if ($manifest['name'] !== 'spaceship' || $manifest['version'] !== Spaceship\ApiClient::VERSION ||
    strpos($config['Description']['Value'], 'v'.$manifest['version']) === false ||
    !is_file($base.$manifest['logo']['filename']) || !is_file($base.'LICENSE')) {
    throw new RuntimeException('Manifest, module or release version mismatch.');
}
foreach (['LogActivity','DailyCronJob','PremiumPriceOverride','PremiumPriceRecalculationOverride',
    'ShoppingCartValidateCheckout'] as $event) {
    if (count($registered[$event] ?? []) !== 1) throw new RuntimeException('Missing hook '.$event);
}
foreach (['APIKey','APISecret','UsdBdt','RegisterPct','RenewPct','TransferPct','PremiumPct','DailyBdt',
    'AddTlds','PremiumBdt','PromoBdt','SkipTlds'] as $key) {
    if (!isset($config[$key]) || !empty($config[$key]['Default'])) {
        throw new RuntimeException('Missing or preconfigured field '.$key);
    }
}
echo 'Install layout OK. Registrar '.$manifest['version'].', five hooks and blank settings verified.'.PHP_EOL;
