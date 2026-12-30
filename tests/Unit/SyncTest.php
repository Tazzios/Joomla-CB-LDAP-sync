<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use PHPUnit\Framework\TestCase;
use RuntimeException;


require_once __DIR__ . '/FakeStore.php';
require_once __DIR__ . '/FakeDirectory.php';

final class SyncTest extends TestCase
{
    private array $log = [];

    private function config(): array
    {
        return [
            'sources' => [['dn' => 'OU=act', 'type' => 'o']],
            'disabled_sources' => [['dn' => 'OU=off', 'type' => 'o']],
            'deleted_sources' => [['dn' => 'OU=del', 'type' => 'o']],
            'joomla' => ['default_group' => 2, 'user_params' => '{}'],
            'avatar_mode' => 'none',
            'field_map' => [
                'cb_kantoor' => 'physicaldeliveryofficename',
                'cb_functiebenaming' => ['attribute' => 'title', 'steps' => [['action' => 'replace', 'search' => 'medewerker ', 'replacement' => 'Mdw. ']]],
            ],
        ];
    }

    private function sync(array $dir, FakeStore $store, bool $dry = false, bool $details = false): Sync
    {
        $this->log = [];
        $store->columns ??= [];
        if (!$store->columns) {
            $store->columns = ['id', 'user_id', 'avatar', 'cb_kantoor', 'cb_functiebenaming'];
        }
        return new Sync(
            new FakeDirectory($dir), $store, $this->config(),
            function (string $m): void { $this->log[] = $m; },
            $dry,
            $details
        );
    }

    public function testCreatesNewUserAndProfile(): void
    {
        $store = new FakeStore();
        $code = $this->sync(['OU=act' => [FakeDirectory::entry('jan')]], $store)->run();

        $this->assertSame(0, $code);
        $this->assertSame(['create:jan:group2', 'ensure:1', 'cb:1'], $store->calls);
        $this->assertSame('Naam jan', $store->users['jan']['name']);
        $this->assertSame(
            ['cb_kantoor', 'cb_functiebenaming'],
            array_keys($store->profiles[1])
        );
    }

    public function testUpdatesExistingUserAndReactivates(): void
    {
        $store = new FakeStore();
        $store->users['jan'] = ['id' => 7, 'active' => false, 'name' => 'oud', 'email' => 'x'];
        $this->sync(['OU=act' => [FakeDirectory::entry('jan')]], $store)->run();

        $this->assertTrue($store->users['jan']['active']);
        $this->assertSame('jan@example.nl', $store->users['jan']['email']);
        $this->assertContains('update:7', $store->calls);
        $this->assertNotContains('create:jan:group2', $store->calls);
    }

    public function testDisabledAccountIsBlockedNotCreated(): void
    {
        $store = new FakeStore();
        $store->users['piet'] = ['id' => 3, 'active' => true, 'name' => 'p', 'email' => 'p'];
        $this->sync(['OU=act' => [FakeDirectory::entry('piet', '514'), FakeDirectory::entry('nieuw', '514')]], $store)->run();

        $this->assertFalse($store->users['piet']['active']);
        $this->assertArrayNotHasKey('nieuw', $store->users);
    }

    public function testDisabledOuBlocksUsers(): void
    {
        $store = new FakeStore();
        $store->users['oud'] = ['id' => 4, 'active' => true, 'name' => 'o', 'email' => 'o'];
        $this->sync(['OU=act' => [FakeDirectory::entry('jan')], 'OU=off' => [['samaccountname' => [0 => 'oud']]]], $store)->run();

        $this->assertFalse($store->users['oud']['active']);
    }

    public function testEntryWithoutSamAccountNameIsSkipped(): void
    {
        $store = new FakeStore();
        $this->sync(['OU=act' => [['dn' => 'CN=x'], FakeDirectory::entry('jan')]], $store)->run();

        $this->assertCount(1, $store->users);
        $this->assertStringContainsString('Overgeslagen: geen sAMAccountName (CN=x)', implode("\n", $this->log));
    }

    public function testOneFailingUserDoesNotStopTheRun(): void
    {
        $store = new FakeStore();
        $store->failFor = 'kapot';
        $code = $this->sync(['OU=act' => [FakeDirectory::entry('kapot'), FakeDirectory::entry('goed')]], $store)->run();

        $this->assertSame(2, $code);
        $this->assertArrayHasKey('goed', $store->users);
        $this->assertStringContainsString('FOUT bij kapot: db kapot', implode("\n", $this->log));
    }

    public function testMissingCbColumnThrowsBeforeAnythingIsWritten(): void
    {
        $store = new FakeStore();
        $store->columns = ['id', 'cb_kantoor'];
        try {
            $this->sync(['OU=act' => [FakeDirectory::entry('jan')]], $store)->run();
            $this->fail('verwachtte een exception');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('cb_functiebenaming', $e->getMessage());
            $this->assertSame([], $store->calls);
        }
    }

    public function testMappedValuesEndUpInProfile(): void
    {
        $store = new FakeStore();
        $e = FakeDirectory::entry('jan', '512', [
            'physicaldeliveryofficename' => [0 => 'Den Haag'],
            'title' => [0 => 'medewerker ICT'],
        ]);
        $this->sync(['OU=act' => [$e]], $store)->run();
        $this->assertSame('Den Haag', $store->profiles[1]['cb_kantoor']);
        $this->assertSame('Mdw. ICT', $store->profiles[1]['cb_functiebenaming']);
    }

    public function testDeletesUsersFromDeletedSourceOnly(): void
    {
        $store = new FakeStore();
        $store->users['weg'] = ['id' => 5, 'active' => false, 'name' => 'w', 'email' => 'w'];
        $store->users['blijft'] = ['id' => 6, 'active' => true, 'name' => 'b', 'email' => 'b'];
        $code = $this->sync([
            'OU=act' => [FakeDirectory::entry('jan')],
            'OU=del' => [['samaccountname' => [0 => 'weg']], ['samaccountname' => [0 => 'onbekend']], ['dn' => 'CN=x']],
        ], $store)->run();

        $this->assertSame(0, $code);
        $this->assertSame(['blijft', 'jan'], array_keys($store->users));
        $this->assertSame(['delete:5'], array_values(preg_grep('/^delete/', $store->calls)));
    }

    public function testActiveUserIsNeverDeleted(): void
    {
        $store = new FakeStore();
        $this->sync(['OU=act' => [FakeDirectory::entry('jan')], 'OU=del' => [['samaccountname' => [0 => 'JAN']]]], $store)->run();

        $this->assertArrayHasKey('jan', $store->users);
        $this->assertStringContainsString('niet verwijderd', implode("\n", $this->log));
    }

    public function testRefusedDeleteIsReportedAndRunContinues(): void
    {
        $store = new FakeStore();
        $store->failFor = 'admin';
        $store->users['admin'] = ['id' => 1, 'active' => true, 'name' => 'a', 'email' => 'a'];
        $store->users['weg'] = ['id' => 5, 'active' => true, 'name' => 'w', 'email' => 'w'];
        $code = $this->sync([
            'OU=act' => [FakeDirectory::entry('jan')],
            'OU=del' => [['samaccountname' => [0 => 'admin']], ['samaccountname' => [0 => 'weg']]],
        ], $store)->run();

        $this->assertSame(2, $code);
        $this->assertArrayHasKey('admin', $store->users);
        $this->assertArrayNotHasKey('weg', $store->users);
    }

    public function testDryRunDoesNotDelete(): void
    {
        $store = new FakeStore();
        $store->users['weg'] = ['id' => 5, 'active' => true, 'name' => 'w', 'email' => 'w'];
        $this->sync(['OU=act' => [FakeDirectory::entry('jan')], 'OU=del' => [['samaccountname' => [0 => 'weg']]]], $store, true)->run();

        $this->assertSame([], $store->calls);
        $this->assertStringContainsString('weg zou worden verwijderd', implode("\n", $this->log));
    }

    public function testNoUsersFoundThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->sync(['OU=act' => []], new FakeStore())->run();
    }

    public function testDryRunWritesNothing(): void
    {
        $store = new FakeStore();
        $store->users['piet'] = ['id' => 3, 'active' => true, 'name' => 'p', 'email' => 'p'];
        $store->users['oud'] = ['id' => 4, 'active' => true, 'name' => 'o', 'email' => 'o'];
        $this->sync([
            'OU=act' => [FakeDirectory::entry('jan'), FakeDirectory::entry('piet'), FakeDirectory::entry('oud', '514')],
            'OU=off' => [['samaccountname' => [0 => 'oud']]],
        ], $store, true)->run();

        $this->assertSame([], $store->calls);
        $this->assertTrue($store->users['oud']['active']);
        $all = implode("\n", $this->log);
        $this->assertStringContainsString('jan zou worden toegevoegd', $all);
        // 'oud' staat in twee bronnen, maar telt één keer
        $this->assertStringContainsString('Toevoegen: 1, bijwerken: 1, ongewijzigd: 0, uitschakelen: 1, verwijderen: 0', $all);
        $this->assertStringContainsString('piet zou worden bijgewerkt', $all);
        $this->assertStringContainsString('oud zou worden uitgeschakeld', $all);
    }

    public function testRefusedUserIsReportedAndProfileIsStillUpdated(): void
    {
        $dir = ['OU=act' => [FakeDirectory::entry('jan', '512', ['title' => [0 => 'chef']]), FakeDirectory::entry('nieuw')]];
        foreach ([true, false] as $dry) {
            $store = new FakeStore();
            $store->users['jan'] = ['id' => 7, 'active' => true, 'name' => 'oud', 'email' => 'x'];
            $store->refuse = ['jan' => 'e-mail bestaat al', 'nieuw' => 'e-mail bestaat al'];
            $store->failFor = 'nieuw';
            $this->assertSame(2, $this->sync($dir, $store, $dry, true)->run());
            $this->assertStringContainsString('e-mail bestaat al', implode(preg_grep('/^FOUT bij jan/', $this->log)));
            $this->assertCount(1, preg_grep('/^FOUT bij nieuw/', $this->log));
            $this->assertSame([], preg_grep('/^jan, (naam|e-mail)/', $this->log));
            $this->assertStringEndsWith('fouten: 2', end($this->log));
            if (!$dry) {
                $this->assertSame('chef', $store->profiles[7]['cb_functiebenaming']);
            }
        }
    }

    public function testLogStartsWithSettingsAndEndsWithSummary(): void
    {
        $this->sync(['OU=act' => [FakeDirectory::entry('jan'), ['dn' => 'CN=x']]], new FakeStore())->run();
        $this->assertSame([
            'Echte run: wijzigingen worden opgeslagen',
            'Actieve gebruikers: OU=act',
            'Te blokkeren gebruikers: OU=off',
            'Te verwijderen gebruikers: OU=del',
            'Inactieve gebruikers: niets doen',
            'Velden: cb_kantoor, cb_functiebenaming',
            'jan toegevoegd (id 1)',
            'Overgeslagen: geen sAMAccountName (CN=x)',
            'Klaar. Toegevoegd: 1, bijgewerkt: 0, ongewijzigd: 0, uitgeschakeld: 0, verwijderd: 0, overgeslagen: 1, waarschuwingen: 0, fouten: 0',
        ], $this->log);
    }

    public function testDetailsShowOldAndNewValues(): void
    {
        $store = new FakeStore();
        $store->users['jan'] = ['id' => 7, 'active' => false, 'name' => 'Naam jan', 'email' => 'oud@example.nl'];
        $store->profiles[7] = ['cb_kantoor' => 'Delft', 'cb_functiebenaming' => null];
        $dir = ['OU=act' => [FakeDirectory::entry('jan', '512', ['physicaldeliveryofficename' => [0 => "Den\nHaag"]])]];
        $expected = [
            'jan, e-mail: "oud@example.nl" → "jan@example.nl"',
            'jan, account: geblokkeerd → actief',
            'jan, cb_kantoor: "Delft" → "Den Haag"',
        ];
        foreach ([true, false] as $dry) {
            $this->sync($dir, $store, $dry)->run();
            $this->assertSame([], preg_grep('/→/', $this->log), 'standaard geen waarden in het log');
            if (!$dry) {
                $store->users['jan'] = ['id' => 7, 'active' => false, 'name' => 'Naam jan', 'email' => 'oud@example.nl'];
                $store->profiles[7] = ['cb_kantoor' => 'Delft', 'cb_functiebenaming' => null];
            }
            $this->sync($dir, $store, $dry, true)->run();
            $this->assertSame($expected, array_values(preg_grep('/→/', $this->log)));
        }
        $this->sync($dir, $store, true, true)->run();
        $this->assertSame([], preg_grep('/^jan/', $this->log));
        $this->assertStringContainsString('ongewijzigd: 1', end($this->log));
    }

    public function testEveryChangeIsListed(): void
    {
        $entries = array_map(fn(int $i) => FakeDirectory::entry("u$i"), range(1, 300));
        $this->sync(['OU=act' => $entries], new FakeStore())->run();
        $this->assertCount(300, preg_grep('/^u\d+ toegevoegd/', $this->log));
        $this->assertStringContainsString('Toegevoegd: 300', end($this->log));
    }

    public function testSecondRunIsIdempotent(): void
    {
        $store = new FakeStore();
        $dir = ['OU=act' => [FakeDirectory::entry('jan')]];
        $this->sync($dir, $store)->run();
        $profile = $store->profiles;
        $this->sync($dir, $store)->run();

        $this->assertCount(1, $store->users);
        $this->assertSame($profile, $store->profiles);
        $this->assertSame(1, count(array_filter($store->calls, fn($c) => str_starts_with($c, 'create:'))));
    }
}
