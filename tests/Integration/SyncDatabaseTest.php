<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use RuntimeException;

require_once __DIR__ . '/DatabaseTestCase.php';
require_once __DIR__ . '/../Unit/FakeDirectory.php';

/** Draait Sync met de echte JoomlaDb tegen MariaDB/MySQL. */
class SyncDatabaseTest extends DatabaseTestCase
{
    private array $log = [];
    private bool $details = false;

    /** De opslag die getest wordt; JoomlaStoreTest vervangt deze door die van de plugin. */
    protected function store(): UserStore
    {
        return new JoomlaDb($this->cfg['db']);
    }

    protected function run_sync(array $dir, bool $dry = false): int
    {
        $this->log = [];
        $code = (new Sync(new FakeDirectory($dir), $this->store(), $this->cfg, function (string $m): void { $this->log[] = $m; }, $dry, $this->details))->run();
        return $code;
    }

    private function entries(): array
    {
        return [
            'OU=act' => [
                FakeDirectory::entry('zmuller', '512', [
                    'name' => [0 => 'Zoë Müller'],
                    'givenname' => [0 => 'Zoë'],
                    'sn' => [0 => "O'Brien"],
                    'telephonenumber' => [0 => '070-3611234'],
                    'title' => [0 => 'medewerker ICT'],
                ]),
                FakeDirectory::entry('uit', '514'),
            ],
            'OU=off' => [],
        ];
    }

    public function testCreatesJoomla6UserWithCommunityBuilderProfile(): void
    {
        $this->assertSame(0, $this->run_sync($this->entries()));

        $u = $this->row("SELECT * FROM jos_users WHERE username='zmuller'");
        $this->assertNotNull($u);
        $this->assertSame('Zoë Müller', $u['name']);
        $this->assertSame('zmuller@example.nl', $u['email']);
        $this->assertSame('0', (string) $u['block']);
        $this->assertNull($u['lastvisitDate']);
        $this->assertSame('0', (string) $u['requireReset']);
        $this->assertSame('{"auth_type":"LDAP"}', $u['params']);
        $this->assertTrue(password_verify('', $u['password']) === false);
        $this->assertStringStartsWith('$2y$', $u['password']);
        $this->assertGreaterThan(40, strlen($u['password']));

        $this->assertSame('2', $this->row("SELECT group_id FROM jos_user_usergroup_map WHERE user_id={$u['id']}")['group_id']);

        $cb = $this->row("SELECT * FROM jos_comprofiler WHERE user_id={$u['id']}");
        $this->assertSame((string) $u['id'], $cb['id']);
        $this->assertSame('Zoë', $cb['firstname']);
        $this->assertSame("O'Brien", $cb['cb_achternaam']);
        $this->assertSame('234', $cb['cb_telnrkort']);
        $this->assertSame('Mdw. ICT', $cb['cb_functiebenaming']);
        $this->assertNull($cb['avatar']);
        $this->assertNotSame('0000-00-00 00:00:00', $cb['lastupdatedate']);
    }

    public function testReadsAvatarSettings(): void
    {
        $this->assertSame(['', ''], $this->store()->cbAvatarParams());
        self::$db->query("INSERT INTO jos_comprofiler_fields (name, params) VALUES ('ander', 'x'), ('avatar', '{\"avatarWidth\":\"300\"}')");
        self::$db->query("INSERT INTO jos_comprofiler_plugin (element, params) VALUES ('ander', 'x'), ('cb.core', '{\"thumbWidth\":\"60\"}')");
        $this->assertSame(['{"avatarWidth":"300"}', '{"thumbWidth":"60"}'], $this->store()->cbAvatarParams());
    }

    public function testReadsCbColumnsFromRealTable(): void
    {
        $cols = $this->store()->cbColumns();
        $this->assertContains('cb_Data', $cols);
        $this->assertSame([], missingCbColumns($this->cfg, $cols));
    }

    public function testUnknownColumnInFieldMapIsDetectedBeforeWriting(): void
    {
        $this->cfg['field_map']['cb_bestaat_niet'] = 'department';
        try {
            $this->run_sync($this->entries());
            $this->fail('verwachtte een exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cb_bestaat_niet', $e->getMessage());
        }
        $this->assertSame('0', $this->row('SELECT COUNT(*) c FROM jos_users')['c']);
    }

    public function testCustomFieldMapWritesToSiteSpecificColumn(): void
    {
        $this->cfg['field_map'] = ['cb_kantoor' => ['attribute' => 'department', 'transform' => 'upper']];
        $dir = $this->entries();
        $dir['OU=act'] = [FakeDirectory::entry('jan', '512', ['department' => [0 => 'ict']])];
        $this->run_sync($dir);

        $cb = $this->row("SELECT cb_kantoor, cb_afdeling FROM jos_comprofiler");
        $this->assertSame('ICT', $cb['cb_kantoor']);
        $this->assertNull($cb['cb_afdeling']);
    }

    public function testDisabledAccountIsNeverCreated(): void
    {
        $this->run_sync($this->entries());
        $this->assertNull($this->row("SELECT id FROM jos_users WHERE username='uit'"));
    }

    public function testSecondRunChangesNothing(): void
    {
        $this->run_sync($this->entries());
        $before = [
            $this->row('SELECT COUNT(*) c FROM jos_users')['c'],
            $this->row('SELECT COUNT(*) c FROM jos_comprofiler')['c'],
            $this->row('SELECT COUNT(*) c FROM jos_user_usergroup_map')['c'],
            $this->row("SELECT id, name, email, password FROM jos_users WHERE username='zmuller'"),
        ];
        $this->assertSame(0, $this->run_sync($this->entries()));
        $after = [
            $this->row('SELECT COUNT(*) c FROM jos_users')['c'],
            $this->row('SELECT COUNT(*) c FROM jos_comprofiler')['c'],
            $this->row('SELECT COUNT(*) c FROM jos_user_usergroup_map')['c'],
            $this->row("SELECT id, name, email, password FROM jos_users WHERE username='zmuller'"),
        ];
        $this->assertSame($before, $after);
        $this->assertSame('1', $before[0]);
    }

    public function testLastUpdateDateOnlyChangesWithData(): void
    {
        $date = fn(): string => $this->row('SELECT lastupdatedate d FROM jos_comprofiler')['d'];
        $reset = fn() => self::$db->query("UPDATE jos_comprofiler SET lastupdatedate = '2020-01-01 00:00:00'");
        $dir = $this->entries();
        $this->run_sync($dir);

        $reset();
        $this->run_sync($dir);
        $this->assertSame('2020-01-01 00:00:00', $date());
        $this->assertSame([], preg_grep('/^zmuller/', $this->log));

        // Een testrun meldt hetzelfde als een echte run
        $this->run_sync($dir, true);
        $this->assertSame([], preg_grep('/^zmuller/', $this->log));

        // Alleen een hoofdletter in een CB veld
        $this->details = true;
        $dir['OU=act'][0]['givenname'][0] = 'zoë';
        $this->run_sync($dir);
        $this->assertNotSame('2020-01-01 00:00:00', $date());
        $this->assertSame(['zmuller bijgewerkt', 'zmuller, firstname: "Zoë" → "zoë"'], array_values(preg_grep('/^zmuller/', $this->log)));

        // Alleen de Joomla gebruiker, ook zonder veldkoppeling
        $reset();
        $this->cfg['field_map'] = [];
        $this->run_sync($dir);
        $this->assertSame('2020-01-01 00:00:00', $date());
        $dir['OU=act'][0]['mail'][0] = 'nieuw@example.nl';
        $this->run_sync($dir);
        $this->assertNotSame('2020-01-01 00:00:00', $date());
    }

    public function testExistingUserIsUpdatedAndUnblocked(): void
    {
        $this->run_sync($this->entries());
        self::$db->query("UPDATE jos_users SET block=1, email='oud@example.nl'");

        $this->run_sync($this->entries());
        $u = $this->row("SELECT block, email FROM jos_users WHERE username='zmuller'");
        $this->assertSame('0', (string) $u['block']);
        $this->assertSame('zmuller@example.nl', $u['email']);
    }

    public function testDisabledOuBlocksExistingUser(): void
    {
        $this->run_sync($this->entries());
        $dir = $this->entries();
        $dir['OU=off'] = [['samaccountname' => [0 => 'zmuller']]];
        $this->run_sync($dir);

        $this->assertSame('1', (string) $this->row("SELECT block FROM jos_users WHERE username='zmuller'")['block']);
    }

    public function testDeletedSourceRemovesUserButNeverSuperUser(): void
    {
        $dir = $this->entries();
        $dir['OU=act'][] = FakeDirectory::entry('baas');
        $this->run_sync($dir);
        self::$db->query("UPDATE jos_user_usergroup_map SET group_id = 8 WHERE user_id = (SELECT id FROM jos_users WHERE username='baas')");

        $this->cfg['deleted_sources'] = [['dn' => 'OU=del', 'type' => 'o']];
        $code = $this->run_sync([
            'OU=act' => [FakeDirectory::entry('jan')],
            'OU=del' => [['samaccountname' => [0 => 'zmuller']], ['samaccountname' => [0 => 'baas']]],
        ]);

        $this->assertSame(2, $code);
        $this->assertNull($this->row("SELECT id FROM jos_users WHERE username='zmuller'"));
        foreach (['users', 'comprofiler', 'user_usergroup_map'] as $t) {
            $this->assertSame('2', $this->row("SELECT COUNT(*) c FROM jos_$t")['c'], $t);
        }
    }

    public function testOrphans(): void
    {
        // Alle accounts zijn ooit gesynchroniseerd, behalve 'handmatig'
        $names = ['weg', 'recentgezien', 'recentingelogd', 'groep', 'uitgesloten', 'beheerder', 'zmuller', 'handmatig'];
        foreach ($names as $i => $name) {
            $id = $i + 1;
            self::$db->query("INSERT INTO jos_users (id, name, username, email, registerDate, params, lastvisitDate)
                VALUES ($id, '$name', '$name', '$name@x', '2020-01-01', '{}', " . ($name === 'recentingelogd' ? 'UTC_TIMESTAMP() - INTERVAL 5 DAY' : 'NULL') . ')');
            self::$db->query("INSERT INTO jos_user_usergroup_map VALUES ($id, " . match ($name) { 'beheerder' => 8, 'groep' => 3, default => 2 } . ')');
            if ($name !== 'handmatig') {
                $days = $name === 'recentgezien' ? 29 : 31;
                self::$db->query("INSERT INTO jos_user_profiles VALUES ($id, 'cbldapsync.synced', UTC_TIMESTAMP() - INTERVAL $days DAY, 0), ($id, 'profile.city', '\"x\"', 1)");
            }
        }
        $state = fn(): array => array_column(self::$db->query('SELECT username, block FROM jos_users ORDER BY id')->fetch_all(MYSQLI_ASSOC), 'block', 'username');
        $before = $state();

        $this->assertSame(0, $this->run_sync($this->entries(), true));
        $this->cfg['orphans'] = ['action' => 'delete', 'days' => 30, 'exclude_groups' => [3], 'exclude_users' => ['UitGesloten']];
        $this->assertSame(0, $this->run_sync($this->entries(), true));
        $this->assertSame($before, $state());
        $this->assertCount(1, preg_grep('/zou worden verwijderd/', $this->log));

        $this->cfg['orphans']['action'] = 'disable';
        $this->assertSame(0, $this->run_sync($this->entries()));
        $this->assertSame(['weg'], array_keys(array_filter($state())));
        $this->assertCount(1, preg_grep('/beheerder overgeslagen: Super User/', $this->log));

        $this->cfg['orphans']['action'] = 'delete';
        $this->assertSame(0, $this->run_sync($this->entries()));
        $this->assertSame(array_values(array_diff($names, ['weg'])), array_keys($state()));
        $this->assertNull($this->row('SELECT 1 FROM jos_user_profiles WHERE user_id = 1'));
        $this->assertNotNull($this->row("SELECT 1 FROM jos_user_profiles WHERE user_id = 7 AND profile_key = 'cbldapsync.synced' AND profile_value > UTC_TIMESTAMP() - INTERVAL 1 DAY"));
        $this->assertNotNull($this->row("SELECT 1 FROM jos_user_profiles WHERE user_id = 7 AND profile_key = 'profile.city'"));
    }

    public function testBlockedUserKeepsFirstSeenDate(): void
    {
        self::$db->query("INSERT INTO jos_users (id, name, username, email, registerDate, params) VALUES (1, 'p', 'piet', 'p@x', '2020-01-01', '{}')");
        $dir = $this->entries();
        $dir['OU=off'] = [FakeDirectory::entry('piet')];
        $this->run_sync($dir);
        $this->assertNotNull($this->row('SELECT 1 FROM jos_user_profiles WHERE user_id = 1'));
        self::$db->query("UPDATE jos_user_profiles SET profile_value = '2020-01-01 00:00:00' WHERE user_id = 1");
        $this->run_sync($dir);
        $this->assertSame('2020-01-01 00:00:00', $this->row('SELECT profile_value FROM jos_user_profiles WHERE user_id = 1')['profile_value']);
    }

    public function testDryRunLeavesDatabaseUntouched(): void
    {
        $this->run_sync($this->entries(), true);
        $this->assertSame('0', $this->row('SELECT COUNT(*) c FROM jos_users')['c']);
        $this->assertSame('0', $this->row('SELECT COUNT(*) c FROM jos_comprofiler')['c']);
    }

    public function testSqlSpecialCharactersAreHarmless(): void
    {
        $dir = $this->entries();
        $dir['OU=act'] = [FakeDirectory::entry("x'); DROP TABLE jos_users;--", '512')];
        $this->assertSame(0, $this->run_sync($dir));
        $this->assertSame('1', $this->row('SELECT COUNT(*) c FROM jos_users')['c']);
    }

    public function testDuplicateEmailDoesNotBreakRun(): void
    {
        $dir = $this->entries();
        $dir['OU=act'] = [
            FakeDirectory::entry('a', '512', ['mail' => [0 => 'zelfde@example.nl']]),
            FakeDirectory::entry('b', '512', ['mail' => [0 => 'zelfde@example.nl']]),
        ];
        // Joomla heeft geen unieke index op e-mail: beide worden aangemaakt (zie README, verbeterpunt)
        $this->assertSame(0, $this->run_sync($dir));
        $this->assertSame('2', $this->row('SELECT COUNT(*) c FROM jos_users')['c']);
    }
}
