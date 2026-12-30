<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use Throwable;

/*
 * Joomla / Community Builder LDAP sync (cronjob)
 *
 * Dit script zorgt ervoor dat:
 * - medewerkers direct in de portrettengids zichtbaar zijn;
 * - AD gegevens worden ingevuld in de Community Builder velden;
 * - uitgeschakelde AD accounts in Joomla worden geblokkeerd.
 *
 * Vereist: PHP 8.2+, ext-ldap, ext-mysqli.
 * Geschreven voor het schema van Joomla 4/5/6 en Community Builder 2.x.
 *
 * Gebruik: php sync.php [--dry-run] [--details] [--check-config] [pad/naar/config.php]
 *   --dry-run       toont wat er zou gebeuren, schrijft niets naar de database
 *   --details       zet bij elke wijziging de oude en nieuwe waarde in het log (persoonsgegevens)
 *   --check-config  controleert de configuratie en of de CB kolommen bestaan
 */

require __DIR__ . '/src/bootstrap.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$args = array_slice($argv ?? [], 1);
$dryRun = in_array('--dry-run', $args, true);
$details = in_array('--details', $args, true);
$checkOnly = in_array('--check-config', $args, true);
$positional = array_values(array_filter($args, fn($a) => !str_starts_with($a, '--')));
$configFile = $positional[0] ?? __DIR__ . '/config.php';

if (!is_file($configFile)) {
    fwrite(STDERR, "Configuratie niet gevonden: $configFile (kopieer config.sample.php naar config.php)\n");
    exit(1);
}
$config = require $configFile;

$errors = validateConfig($config);
if ($errors) {
    fwrite(STDERR, "Configuratiefouten:\n - " . implode("\n - ", $errors) . "\n");
    exit(1);
}
if ($checkOnly) {
    try {
        $db = new JoomlaDb($config['db']);
        $missing = missingCbColumns($config, $db->cbColumns());
        $db->close();
    } catch (Throwable $e) {
        fwrite(STDERR, 'Database controle mislukt: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if ($missing) {
        fwrite(STDERR, msg('MISSING_COLUMNS', implode(', ', $missing)) . "\n");
        exit(1);
    }
    out('Configuratie is in orde en de CB kolommen bestaan');
    exit(0);
}

// Voorkom dat twee runs tegelijk draaien (bv. een trage run en de volgende cron)
$lock = fopen(sys_get_temp_dir() . '/joomla-cb-ldap-sync.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Er draait al een sync\n");
    exit(1);
}

try {
    $log = new RunLog(out(...));
    $ldap = new Ldap($config['ldap']['uri'], $config['ldap']['user'], $config['ldap']['password'], $config['ldap']['ca_cert'] ?? '', $log);
    $db = new JoomlaDb($config['db']);

    $exitCode = (new Sync($ldap, $db, $config, $log, $dryRun, $details))->run();

    $ldap->close();
    $db->close();
} catch (Throwable $e) {
    out(msg('ERROR', $e->getMessage()));
    exit(1);
}

exit($exitCode);
