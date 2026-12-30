<?php
declare(strict_types=1);

/*
 * Hoort bij run.sh. Stelt de plugin in, draait de geplande taak met de opdrachtregel van Joomla en controleert het
 * resultaat. Bewust zonder Joomla te laden: alleen de database, de bestanden en het log tellen.
 */

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $command, $site] = $argv;
$db = new mysqli(
    getenv('TEST_DB_HOST') ?: '127.0.0.1',
    getenv('TEST_DB_USER') ?: 'root',
    getenv('TEST_DB_PASSWORD') ?: 'test',
    getenv('TEST_DB_NAME') ?: 'joomla_test',
    (int) (getenv('TEST_DB_PORT') ?: 33306)
);
$db->set_charset('utf8mb4');

if ($command === 'clean') {
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($db->query("SHOW TABLES LIKE 'e2e\\_%'")->fetch_all() as [$table]) {
        $db->query("DROP TABLE `$table`");
    }
    exit(0);
}

function check(string $what, mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FOUT  $what\n  verwacht: " . json_encode($expected, JSON_UNESCAPED_UNICODE)
            . "\n  gekregen: " . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n");
        exit(1);
    }
    echo "ok    $what\n";
}

/** @return array{int, string} exitcode van de taak en wat er in het log bij is gekomen */
function run(array $settings, bool $dryRun = false): array
{
    global $db, $site;
    $settings += [
        'ldap_uri'      => getenv('TEST_LDAP_URI') ?: 'ldap://127.0.0.1:33389',
        'ldap_user'     => 'CN=sync,DC=test',
        'ldap_password' => 'sync-test',
        'default_group' => 2,
        'user_params'   => '{}',
        'field_map'     => [
            'field_map0' => ['column' => 'cb_afdeling', 'attribute' => 'department', 'steps' => ['steps0' => ['action' => 'upper']]],
            'field_map1' => ['column' => 'avatar', 'avatar_source' => 'ldap', 'avatar_attribute' => 'thumbnailPhoto'],
        ],
    ];
    foreach (['sources', 'disabled_sources', 'deleted_sources'] as $key) {
        // Zoals een Joomla subform het opslaat
        $rows = [];
        foreach ($settings[$key] ?? [] as $i => $dn) {
            $rows["$key$i"] = ['dn' => "OU=$dn,DC=test", 'type' => 'o'];
        }
        $settings[$key] = $rows;
    }
    $db->execute_query("UPDATE e2e_extensions SET enabled = 1, params = ? WHERE element = 'cbldapsync' AND folder = 'task'", [json_encode($settings)]);
    $params = ['dry_run' => (int) $dryRun, 'log_changes' => 1, 'individual_log' => false, 'log_file' => '', 'notifications' => [
        'success_mail' => '0', 'failure_mail' => '0', 'fatal_failure_mail' => '0', 'orphan_mail' => '0',
    ]];
    $db->query("DELETE FROM e2e_scheduler_tasks WHERE type = 'cbldapsync.sync'");
    $db->execute_query("INSERT INTO e2e_scheduler_tasks (title, type, execution_rules, cron_rules, state, params, created)
        VALUES ('sync', 'cbldapsync.sync', '{\"rule-type\":\"manual\"}', '{\"type\":\"manual\",\"exp\":\"\"}', 1, ?, NOW())", [json_encode($params)]);
    $id = $db->insert_id;

    $file = "$site/administrator/logs/joomla_scheduler.php";
    clearstatcache();
    $offset = is_file($file) ? filesize($file) : 0;
    exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, "$site/cli/joomla.php", 'scheduler:run', "--id=$id"])) . ' 2>&1', $output);
    clearstatcache();
    $log = is_file($file) ? (string) file_get_contents($file, false, null, $offset) : '';
    $task = $db->query("SELECT last_exit_code, times_executed FROM e2e_scheduler_tasks WHERE id = $id")->fetch_assoc();
    if ((int) $task['times_executed'] !== 1 || !str_contains($log, 'Active users:')) {
        fwrite(STDERR, "De taak is niet uitgevoerd:\n" . implode("\n", $output) . "\n$log\n");
        exit(1);
    }
    return [(int) $task['last_exit_code'], $log];
}

/** @return array<string, array> gebruikers met hun groepen en CB profiel */
function users(): array
{
    global $db;
    $rows = $db->query("SELECT u.username, u.name, u.email, u.block, cb.cb_afdeling, cb.avatar, cb.approved,
            (SELECT GROUP_CONCAT(group_id ORDER BY group_id) FROM e2e_user_usergroup_map m WHERE m.user_id = u.id) usergroups
        FROM e2e_users u LEFT JOIN e2e_comprofiler cb ON cb.user_id = u.id ORDER BY u.username")->fetch_all(MYSQLI_ASSOC);
    return array_column($rows, null, 'username');
}

/** De samenvatting onderaan het log, vanaf de aantallen. */
function summary(string $log): string
{
    return preg_match('/(?:Done|would do this)\. (.*?errors: \d+)/', $log, $m) ? $m[1] : $log;
}

// Community Builder zelf is niet nodig, alleen zijn tabellen
$schema = file_get_contents(__DIR__ . '/../fixtures/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS `jos_comprofiler\w*`.*?;/s', $schema, $tables);
foreach ($tables[0] as $sql) {
    $db->query(str_replace('jos_', 'e2e_', $sql));
}
$photos = "$site/images/comprofiler";
mkdir($photos);

[$code, $log] = run(['sources' => ['Medewerkers', 'Uitdienst']], true);
check('testrun lukt', 0, $code);
check('testrun telt', 'Add: 3, update: 0, unchanged: 1, disable: 0, delete: 0, skip: 0, warnings: 0, errors: 0', summary($log));
check('testrun schrijft niets', ['beheer'], array_keys(users()));
check('wachtwoord staat niet in het log', false, str_contains($log, 'sync-test'));

[$code, $log] = run(['sources' => ['Medewerkers', 'Uitdienst']]);
check('eerste run lukt', 0, $code);
check('eerste run telt', 'Added: 3, updated: 0, unchanged: 1, disabled: 0, deleted: 0, skipped: 0, warnings: 0, errors: 0', summary($log));
$users = users();
check('gebruikers zijn aangemaakt', ['beheer', 'jjansen', 'kweg', 'zmuller'], array_keys($users));
check('gegevens kloppen', [
    'username' => 'zmuller', 'name' => 'Zoë Müller', 'email' => 'zmuller@example.invalid', 'block' => '0',
    'cb_afdeling' => 'BEHEER & CO (ZUID)', 'avatar' => null, 'approved' => '1', 'usergroups' => '2',
], array_map(fn($v) => $v === null ? null : (string) $v, $users['zmuller']));
check('foto en verkleinde foto staan op de site', [true, true], [
    is_file("$photos/{$users['jjansen']['avatar']}"), is_file("$photos/tn{$users['jjansen']['avatar']}"),
]);

[$code, $log] = run(['sources' => ['Medewerkers', 'Uitdienst']]);
check('tweede run wijzigt niets', [0, 'Added: 0, updated: 0, unchanged: 4, disabled: 0, deleted: 0, skipped: 0, warnings: 0, errors: 0'], [$code, summary($log)]);

$db->query("UPDATE e2e_users SET name = 'Oude Naam' WHERE username = 'zmuller'");
[$code, $log] = run(['sources' => ['Medewerkers'], 'disabled_sources' => ['Uitdienst']]);
check('bijwerken en uitschakelen', [0, 'Added: 0, updated: 1, unchanged: 2, disabled: 1, deleted: 0, skipped: 0, warnings: 0, errors: 0'], [$code, summary($log)]);
check('oude en nieuwe waarde staan in het log', true, str_contains($log, 'zmuller, name: "Oude Naam" → "Zoë Müller"'));
check('naam is bijgewerkt', 'Zoë Müller', users()['zmuller']['name']);
check('gebruiker is uitgeschakeld', '1', (string) users()['kweg']['block']);

// Super Users mogen nooit worden verwijderd
$db->query("INSERT INTO e2e_user_usergroup_map (user_id, group_id) SELECT id, 8 FROM e2e_users WHERE username = 'jjansen'");
[$code, $log] = run(['sources' => ['Uitdienst'], 'deleted_sources' => ['Medewerkers']]);
check('verwijderen en weer inschakelen', [5, 'Added: 0, updated: 1, unchanged: 0, disabled: 0, deleted: 1, skipped: 0, warnings: 0, errors: 1'], [$code, summary($log)]);
check('Super User wordt geweigerd', true, str_contains($log, 'ERROR for jjansen: Super User is not deleted'));
check('alleen de gewone gebruiker is weg', ['beheer', 'jjansen', 'kweg'], array_keys(users()));
check('gebruiker is weer actief', '0', (string) users()['kweg']['block']);
check('er blijft geen CB profiel achter', '0', (string) $db->query('SELECT COUNT(*) FROM e2e_comprofiler WHERE user_id NOT IN (SELECT id FROM e2e_users)')->fetch_row()[0]);

$db->query("UPDATE e2e_users SET email = 'zmuller@example.invalid' WHERE username = 'beheer'");
[$code, $log] = run(['sources' => ['Medewerkers']], true);
check('testrun voorspelt een weigering', [5, true], [$code, str_contains($log, 'ERROR for zmuller: refused by Joomla: ')]);
[$code, $log] = run(['sources' => ['Medewerkers']]);
check('dubbel e-mailadres wordt geweigerd', [5, true], [$code, (bool) preg_match('/ERROR for zmuller: refused by Joomla: (?!JLIB_)\w/', $log)]);
check('de geweigerde gebruiker is niet aangemaakt', false, isset(users()['zmuller']));

echo "Alles in orde\n";
