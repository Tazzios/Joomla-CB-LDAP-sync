<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseInterface;
use RuntimeException;
use Tazzios\Plugin\Task\CbLdapSync\Store\JoomlaStore;
use Tazzios\Plugin\Task\CbLdapSync\Store\UserApi;

require_once __DIR__ . '/SyncDatabaseTest.php';

/** Dezelfde databasetests, maar met de opslag van de Joomla plugin. */
final class JoomlaStoreTest extends SyncDatabaseTest
{
    private SqlUserApi $api;

    protected function store(): UserStore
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
