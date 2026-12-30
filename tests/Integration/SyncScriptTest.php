<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

require_once __DIR__ . '/DatabaseTestCase.php';
require_once __DIR__ . '/LdapTest.php';

/** Start sync.php zoals cron dat doet, met een echte LDAP server en database. */
final class SyncScriptTest extends DatabaseTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (!LdapTest::available()) {
            $this->markTestSkipped('Geen LDAP testserver beschikbaar (zie tests/ldap/start.sh)');
        }
        // Ook de map voor het lockbestand, zodat een echte sync op deze computer niet in de weg zit
        $this->dir = sys_get_temp_dir() . '/cbldapsync-script-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->cfg = [
            'ldap' => ['uri' => LdapTest::uri(), 'user' => LdapTest::USER, 'password' => LdapTest::PASSWORD],
            'sources' => [['dn' => 'OU=Medewerkers,DC=test', 'type' => 'o']],
            'disabled_sources' => [['dn' => 'OU=Uitdienst,DC=test', 'type' => 'o']],
            'field_map' => ['cb_afdeling' => 'department'],
            'avatar_mode' => 'ldap',
            'avatar_dir' => $this->dir,
        ] + $this->cfg;
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob("$this->dir/*"));
            rmdir($this->dir);
        }
    }

    /** @return array{int, string} exitcode en uitvoer */
    private function script(string ...$options): array
    {
        $config = "$this->dir/config.php";
        file_put_contents($config, '<?php return ' . var_export($this->cfg, true) . ';');
        return $this->execute(...$options, ...[$config]);
    }

    /** @return array{int, string} */
    private function execute(string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', "sys_temp_dir=$this->dir", '-d', 'display_errors=1', __DIR__ . '/../../sync.php', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        $output = stream_get_contents($pipes[1]);
        return [proc_close($process), $output];
    }

    private function users(): int
    {
        return (int) $this->row('SELECT COUNT(*) c FROM jos_users')['c'];
    }

    public function testMissingOrInvalidConfiguration(): void
    {
        [$code, $output] = $this->execute("$this->dir/bestaat-niet.php");
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Configuratie niet gevonden', $output);

        $this->cfg['ldap']['uri'] = 'server';
        [$code, $output] = $this->script();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ldap.uri moet beginnen met', $output);
    }

    public function testCheckConfig(): void
    {
        [$code, $output] = $this->script('--check-config');
        $this->assertSame([0, 'Configuratie is in orde en de CB kolommen bestaan'], [$code, trim($output)]);

        $this->cfg['field_map']['cb_bestaatniet'] = 'title';
        [$code, $output] = $this->script('--check-config');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('cb_bestaatniet', $output);

        $this->cfg['db']['password'] = 'fout';
        [$code, $output] = $this->script('--check-config');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Database controle mislukt', $output);
        $this->assertSame(0, $this->users());
    }

    public function testDryRunWritesNothing(): void
    {
        [$code, $output] = $this->script('--dry-run');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('jjansen zou worden toegevoegd', $output);
        $this->assertStringContainsString('Toevoegen: 2, bijwerken: 0, ongewijzigd: 1', $output);
        $this->assertSame(0, $this->users());
        $this->assertSame([], glob("$this->dir/*.jpg"));
    }

    public function testRealRunsWithDetails(): void
    {
        [$code, $output] = $this->script();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Klaar. Toegevoegd: 2, bijgewerkt: 0, ongewijzigd: 1', $output);
        $this->assertStringNotContainsString(LdapTest::PASSWORD, $output);

        $jan = $this->row("SELECT u.name, u.email, cb.cb_afdeling, cb.avatar FROM jos_users u JOIN jos_comprofiler cb ON cb.user_id = u.id WHERE u.username = 'jjansen'");
        $this->assertSame(['Jansen, Jan', 'jjansen@example.invalid', 'ICT'], [$jan['name'], $jan['email'], $jan['cb_afdeling']]);
        $this->assertFileExists("$this->dir/$jan[avatar]");
        $this->assertFileExists("$this->dir/tn$jan[avatar]");

        self::$db->query("UPDATE jos_comprofiler SET cb_afdeling = 'Oud' WHERE cb_afdeling = 'ICT'");
        [$code, $output] = $this->script('--details');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('jjansen, cb_afdeling: "Oud" → "ICT"', $output);
        $this->assertStringContainsString('Klaar. Toegevoegd: 0, bijgewerkt: 1, ongewijzigd: 2', $output);
    }

    public function testFailedUserGivesExitCode2(): void
    {
        self::$db->query("CREATE TRIGGER weiger BEFORE INSERT ON jos_users FOR EACH ROW
            IF NEW.username = 'zmuller' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'geweigerd'; END IF");
        try {
            [$code, $output] = $this->script();
        } finally {
            self::$db->query('DROP TRIGGER weiger');
        }
        $this->assertSame(2, $code, $output);
        $this->assertStringContainsString('FOUT bij zmuller: geweigerd', $output);
        $this->assertSame(1, $this->users());
    }

    public function testFatalErrorsGiveExitCode1(): void
    {
        $this->cfg['sources'][0]['dn'] = 'OU=Weg,DC=test';
        [$code, $output] = $this->script();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FOUT: LDAP zoeken in OU=Weg,DC=test mislukt', $output);

        $this->cfg['ldap']['password'] = 'fout-wachtwoord';
        [$code, $output] = $this->script();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FOUT: LDAP bind mislukt', $output);
        $this->assertStringNotContainsString('fout-wachtwoord', $output);
    }

    public function testSecondRunAtTheSameTimeIsRefused(): void
    {
        $lock = fopen("$this->dir/joomla-cb-ldap-sync.lock", 'c');
        flock($lock, LOCK_EX);
        [$code, $output] = $this->script();
        $this->assertSame([1, 'Er draait al een sync'], [$code, trim($output)]);
        $this->assertSame(0, $this->users());
        fclose($lock);
    }
}
