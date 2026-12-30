<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use mysqli;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tazzios\Plugin\Task\CbLdapSync\Store\JoomlaStore;
use Tazzios\Plugin\Task\CbLdapSync\Store\UserApi;

require_once __DIR__ . '/../Unit/FakeDirectory.php';

/**
 * Draait Sync met de opslag van de plugin op een lege MariaDB/MySQL database met het Joomla 6 schema.
 * Omgevingsvariabelen: TEST_DB_HOST (standaard 127.0.0.1), TEST_DB_PORT (33306),
 * TEST_DB_USER (root), TEST_DB_PASSWORD (test), TEST_DB_NAME (joomla_test).
 * Zonder database worden de tests overgeslagen.
 */
final class SyncDatabaseTest extends TestCase
{
    private array $log = [];
    private bool $details = false;
    private SqlUserApi $api;
    private static ?mysqli $db = null;
    private array $cfg;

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
        foreach (['users', 'user_usergroup_map', 'user_profiles', 'comprofiler', 'comprofiler_fields', 'comprofiler_plugin'] as $t) {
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
        foreach (['users', 'user_usergroup_map', 'user_profiles', 'comprofiler', 'comprofiler_fields', 'comprofiler_plugin'] as $t) {
            self::$db->query("TRUNCATE TABLE jos_$t");
        }
        $this->cfg = [
            'sources' => [['dn' => 'OU=act', 'type' => 'o']],
            'disabled_sources' => [['dn' => 'OU=off', 'type' => 'o']],
            'joomla' => ['default_group' => 2, 'user_params' => '{"auth_type":"LDAP"}'],
            'avatar_dir' => sys_get_temp_dir(),
            'field_map' => [
                'firstname'          => 'givenname',
                'cb_achternaam'      => 'sn',
                'cb_afdeling'        => 'department',
                'cb_telnrkort'       => ['attribute' => 'telephonenumber', 'steps' => [['action' => 'last', 'count' => 3]]],
                'cb_functiebenaming' => ['attribute' => 'title', 'steps' => [
                    ['action' => 'replace', 'search' => 'medewerker ', 'replacement' => 'Mdw. '],
                ]],
            ],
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

    private function row(string $sql): ?array
    {
        return self::$db->query($sql)->fetch_assoc();
    }

    private function store(): UserStore
    {
        $cfg = $this->cfg['db'];
        $db = (new DatabaseFactory())->getDriver(getenv('TEST_JOOMLA_DRIVER') ?: 'mysqli', [
            'host'     => $cfg['host'],
            'port'     => $cfg['port'],
            'user'     => $cfg['user'],
            'password' => $cfg['password'],
            'database' => $cfg['name'],
            'prefix'   => $cfg['prefix'],
        ]);
        return new JoomlaStore($db, $this->api = new SqlUserApi($db));
    }

    private function run_sync(array $dir, bool $dry = false): int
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
        $this->cfg['field_map'] = ['cb_kantoor' => ['attribute' => 'department', 'steps' => [['action' => 'upper']]]];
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

    public function testUnchangedUserIsNotSavedAgain(): void
    {
        $dir = ['OU=act' => [FakeDirectory::entry('jan')], 'OU=off' => [], 'OU=uit' => []];
        $this->run_sync($dir);
        $this->assertSame(['create'], $this->api->calls);
        $this->run_sync($dir);
        $this->assertSame([], $this->api->calls);

        $dir['OU=off'] = [FakeDirectory::entry('jan')];
        $dir['OU=act'] = [FakeDirectory::entry('piet')];
        $this->run_sync($dir);
        $this->assertSame(['create', 'update'], $this->api->calls);
        $this->run_sync($dir);
        $this->assertSame([], $this->api->calls);
    }

    public function testNewProfileIsApprovedEvenIfCommunityBuilderCreatedIt(): void
    {
        $store = $this->store();
        $this->api->profileOnCreate = true;
        $id = $store->createUser('jan', 'Jan', 'jan@example.nl', 2, '{}');
        $this->assertSame([$id, 1, 1], array_map('intval', array_values($this->row("SELECT id, approved, confirmed FROM jos_comprofiler WHERE user_id = $id"))));
    }

    public function testBlockingWorksEvenIfJoomlaRefuses(): void
    {
        $store = $this->store();
        $id = $store->createUser('jan', 'Jan', '', 2, '{}');
        $this->api->refuse = true;
        $this->assertTrue($store->blockUser('jan'));
        $this->assertFalse($store->isActive('jan'));
        $this->assertFalse($store->blockUser('jan'));
    }
}

/** Vervangt de API van Joomla, die er in de tests niet is. Laat het CB profiel bij verwijderen staan, dat ruimt de opslag zelf op. */
final class SqlUserApi implements UserApi
{
    public array $calls = [];
    public bool $refuse = false;
    public bool $profileOnCreate = false;

    public function __construct(private DatabaseInterface $db)
    {
    }

    public function create(array $data): int
    {
        $this->calls[] = 'create';
        $row = (object) [
            'username' => $data['username'], 'name' => $data['name'], 'email' => $data['email'], 'params' => $data['params'],
            'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 4]), 'registerDate' => gmdate('Y-m-d H:i:s'),
        ];
        $this->db->insertObject('#__users', $row);
        $id = (int) $this->db->insertid();
        $this->db->setQuery("INSERT INTO #__user_usergroup_map (user_id, group_id) VALUES ($id, {$data['group']})")->execute();
        if ($this->profileOnCreate) {
            $this->db->setQuery("INSERT INTO #__comprofiler (id, user_id, approved, confirmed) VALUES ($id, $id, 0, 0)")->execute();
        }
        return $id;
    }

    public function update(int $id, array $data): bool
    {
        $this->calls[] = 'update';
        if ($this->refuse) {
            throw new RuntimeException('geweigerd');
        }
        $row = (object) ($data + ['id' => $id]);
        return $this->db->updateObject('#__users', $row, 'id');
    }

    public function check(?int $id, array $data): string
    {
        return '';
    }

    public function delete(int $id): void
    {
        if ($this->isSuperUser($id)) {
            throw new RuntimeException('Super User wordt niet verwijderd');
        }
        $this->db->setQuery("DELETE FROM #__user_usergroup_map WHERE user_id = $id")->execute();
        $this->db->setQuery("DELETE FROM #__users WHERE id = $id")->execute();
    }

    public function isSuperUser(int $id): bool
    {
        return (bool) $this->db->setQuery("SELECT 1 FROM #__user_usergroup_map WHERE group_id = 8 AND user_id = $id")->loadResult();
    }
}
