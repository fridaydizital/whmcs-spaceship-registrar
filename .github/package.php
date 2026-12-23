<?php
// Run from an empty output directory with the tag as the only argument.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$metadata = json_decode(file_get_contents($root.'/whmcs.json'), true, 512, JSON_THROW_ON_ERROR);
$tag = 'v'.$metadata['version'];
if (!preg_match('/^v\d+\.\d+\.\d+$/D', $tag) || ($argv[1] ?? '') !== $tag) {
    throw new RuntimeException('Expected tag '.$tag);
}

$prefix = 'modules/registrars/spaceship/';
$files = [];
foreach ([
    'spaceship.php', 'whmcs.json', 'logo.png', 'LICENSE', 'FRIDAY.md',
    'lib/Spaceship/ApiClient.php', 'lib/Spaceship/Cache.php', 'lib/Spaceship/Operations.php',
    'lib/Spaceship/FridayPricing.php', 'lib/Spaceship/FridaySync.php',
] as $path) {
    $files[$prefix.$path] = $path;
}
$hook = 'includes/hooks/friday_spaceship.php';
$files[$hook] = $hook;
$filename = 'whmcs-spaceship-registrar-'.$tag.'.zip';
$zip = new ZipArchive();
if ($zip->open($filename, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Cannot create a new release archive.');
}
foreach ($files as $entry=>$source) {
    $path = $root.'/'.$source;
    if (!is_file($path) || is_link($path) || !$zip->addFile($path, $entry)) {
        throw new RuntimeException('Missing or unsafe release input '.$source);
    }
    // Keep installs on Unix readable by the web process.
    $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, 0100644 << 16);
}
if (!$zip->close() || $zip->open($filename, ZipArchive::CHECKCONS) !== true ||
    $zip->numFiles !== count($files)) {
    throw new RuntimeException('Release archive failed integrity checks.');
}
foreach ($files as $entry=>$source) {
    if ($zip->getFromName($entry) !== file_get_contents($root.'/'.$source)) {
        throw new RuntimeException('Release content mismatch for '.$entry);
    }
}
$zip->close();
echo hash_file('sha256', $filename).'  '.$filename.PHP_EOL;
