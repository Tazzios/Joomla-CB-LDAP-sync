<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use mysqli;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests met een lege MariaDB/MySQL database met het Joomla 6 schema.
 * Omgevingsvariabelen: TEST_DB_HOST (standaard 127.0.0.1), TEST_DB_PORT (33306),
 * TEST_DB_USER (root), TEST_DB_PASSWORD (test), TEST_DB_NAME (joomla_test).
 * Zonder database worden de tests overgeslagen.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected static ?mysqli $db = null;
    protected array $cfg;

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

    protected function row(string $sql): ?array
    {
        return self::$db->query($sql)->fetch_assoc();
    }
}
