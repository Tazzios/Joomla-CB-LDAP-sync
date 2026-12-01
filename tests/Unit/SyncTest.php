<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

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
            'joomla' => ['default_group' => 2, 'user_params' => '{}'],
            'avatar_dir' => '/img',
            'field_map' => [
                'cb_kantoor' => 'physicaldeliveryofficename',
                'cb_functiebenaming' => ['attribute' => 'title', 'replace' => ['medewerker ' => 'Mdw. ']],
            ],
        ];
    }

    private function sync(array $dir, FakeStore $store, bool $dry = false): Sync
    {
        $this->log = [];
        $store->columns ??= [];
        if (!$store->columns) {
            $store->columns = ['id', 'user_id', 'avatar', 'cb_kantoor', 'cb_functiebenaming'];
        }
        return new Sync(
            new FakeDirectory($dir), $store, $this->config(),
            function (string $m): void { $this->log[] = $m; },
            $dry, fn() => false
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
            ['cb_kantoor', 'cb_functiebenaming', 'avatar', 'avatarapproved'],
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
        $this->assertStringContainsString('Overgeslagen', $this->log[0]);
    }

    public function testOneFailingUserDoesNotStopTheRun(): void
    {
        $store = new FakeStore();
        $store->failFor = 'kapot';
        $code = $this->sync(['OU=act' => [FakeDirectory::entry('kapot'), FakeDirectory::entry('goed')]], $store)->run();

        $this->assertSame(2, $code);
        $this->assertArrayHasKey('goed', $store->users);
        $this->assertStringContainsString('kapot FOUT', implode("\n", $this->log));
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
        $this->assertStringContainsString('[dry-run] 1. jan zou worden toegevoegd', $all);
        $this->assertStringContainsString('piet zou worden bijgewerkt', $all);
        $this->assertStringContainsString('oud account uitgeschakeld', $all);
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
