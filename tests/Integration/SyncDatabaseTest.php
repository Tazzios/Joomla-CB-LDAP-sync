<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Unit/FakeDirectory.php';

/**
 * Draait Sync met de echte JoomlaDb tegen MariaDB/MySQL met het Joomla 6 schema.
 * Omgevingsvariabelen: TEST_DB_HOST (standaard 127.0.0.1), TEST_DB_PORT (33306),
 * TEST_DB_USER (root), TEST_DB_PASSWORD (test), TEST_DB_NAME (joomla_test).
 * Zonder database worden de tests overgeslagen.
 */
final class SyncDatabaseTest extends TestCase
{
    private static ?mysqli $db = null;
    private array $cfg;
    private array $log = [];

    public static function setUpBeforeClass(): void
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $db = @new mysqli(
            getenv('TEST_DB_HOST') ?: '127.0.0.1',
            getenv('TEST_DB_USER') ?: 'root',
            getenv('TEST_DB_PASSWORD') ?: 'test',
            getenv('TEST_DB_NAME') ?: 'joomla_test',
            (int) (getenv('TEST_DB_PORT') ?: 33306)
        );
        if ($db->connect_errno) {
            return;
        }
        $db->set_charset('utf8mb4');
        $db->query('SET FOREIGN_KEY_CHECKS=0');
        foreach (['users', 'user_usergroup_map', 'comprofiler'] as $t) {
            $db->query("DROP TABLE IF EXISTS jos_$t");
        }
        // Schema bestaat uit meerdere statements
        if (!$db->multi_query(file_get_contents(__DIR__ . '/../fixtures/schema.sql'))) {
            throw new RuntimeException('Schema laden mislukt: ' . $db->error);
        }
        do {
            $db->store_result();
        } while ($db->more_results() && $db->next_result());
        if ($db->errno) {
            throw new RuntimeException('Schema laden mislukt: ' . $db->error);
        }
        self::$db = $db;
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Geen testdatabase beschikbaar (zie docker-compose.test.yml)');
        }
        foreach (['users', 'user_usergroup_map', 'comprofiler'] as $t) {
            self::$db->query("TRUNCATE TABLE jos_$t");
        }
        $this->cfg = [
            'sources' => [['dn' => 'OU=act', 'type' => 'o']],
            'disabled_sources' => [['dn' => 'OU=off', 'type' => 'o']],
            'joomla' => ['default_group' => 2, 'user_params' => '{"auth_type":"LDAP"}'],
            'avatar_dir' => sys_get_temp_dir(),
            'field_map' => (require __DIR__ . '/../../config.sample.php')['field_map'],
            'db' => [
                'host' => getenv('TEST_DB_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('TEST_DB_PORT') ?: 33306),
                'user' => getenv('TEST_DB_USER') ?: 'root',
                'password' => getenv('TEST_DB_PASSWORD') ?: 'test',
                'name' => getenv('TEST_DB_NAME') ?: 'joomla_test',
                'prefix' => 'jos_',
            ],
        ];
    }

    private function run_sync(array $dir, bool $dry = false): int
    {
        $this->log = [];
        $store = new JoomlaDb($this->cfg['db']);
        $code = (new Sync(new FakeDirectory($dir), $store, $this->cfg, function (string $m): void { $this->log[] = $m; }, $dry))->run();
        $store->close();
        return $code;
    }

    private function row(string $sql): ?array
    {
        return self::$db->query($sql)->fetch_assoc();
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

    public function testReadsCbColumnsFromRealTable(): void
    {
        $store = new JoomlaDb($this->cfg['db']);
        $cols = $store->cbColumns();
        $store->close();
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
