<?php
declare(strict_types=1);

/* Bouwt de installeerbare Joomla plugin: php build.php -> build/plg_task_cbldapsync.zip */

$target = __DIR__ . '/build/plg_task_cbldapsync.zip';
if (!is_dir(dirname($target))) {
    mkdir(dirname($target));
}

$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Kan $target niet schrijven\n");
    exit(1);
}

$plugin = __DIR__ . '/plugin';
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $zip->addFile($file->getPathname(), str_replace('\\', '/', substr($file->getPathname(), strlen($plugin) + 1)));
}
// Synclogica, gedeeld met sync.php (JoomlaDb niet: de plugin gebruikt de verbinding van Joomla)
foreach (['Messages', 'functions', 'Contracts', 'Ldap', 'Avatars', 'RunLog', 'Sync'] as $name) {
    $zip->addFile(__DIR__ . "/src/$name.php", "lib/$name.php");
}
$zip->addFile(__DIR__ . '/LICENSE', 'LICENSE');

if (!$zip->close()) {
    fwrite(STDERR, "Schrijven van $target mislukt\n");
    exit(1);
}
echo "$target\n";
