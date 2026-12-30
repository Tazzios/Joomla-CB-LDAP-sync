<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use RuntimeException;

/** In-memory UserStore voor tests. Houdt alle aanroepen bij. */
final class FakeStore implements UserStore
{
    /** @var array<string, array{id:int, active:bool, name:string, email:string}> */
    public array $users = [];
    public array $profiles = [];
    public array $calls = [];
    public ?string $failFor = null;
    /** @var string[] kolommen van de CB tabel */
    public array $columns = [];
    /** @var array<int, string> */
    public array $orphans = [];
    public array $avatarParams = ['', ''];
    private int $next = 1;

    public function cbColumns(): array
    {
        return $this->columns;
    }

    public function cbAvatarParams(): array
    {
        return $this->avatarParams;
    }

    public function userId(string $username): ?int
    {
        return $this->users[$username]['id'] ?? null;
    }

    public function isActive(string $username): bool
    {
        return $this->users[$username]['active'] ?? false;
    }

    /** @var array<string, string> gebruikersnaam => reden */
    public array $refuse = [];

    public function refusal(?int $id, string $username, string $name, string $email): string
    {
        return $this->refuse[$username] ?? '';
    }

    public function createUser(string $username, string $name, string $email, int $groupId, string $params): int
    {
        $this->calls[] = "create:$username:group$groupId";
        if ($this->failFor === $username) {
            throw new RuntimeException('db kapot');
        }
        $id = $this->next++;
        $this->users[$username] = ['id' => $id, 'active' => true, 'name' => $name, 'email' => $email];
        return $id;
    }

    public function current(int $id, array $columns): array
    {
        $user = array_column($this->users, null, 'id')[$id];
        return ['joomla_name' => $user['name'], 'joomla_email' => $user['email'], 'joomla_block' => $user['active'] ? 0 : 1]
            + ($this->profiles[$id] ?? []) + array_fill_keys($columns, null);
    }

    public function updateUser(int $id, string $name, string $email): bool
    {
        $this->calls[] = "update:$id";
        foreach ($this->users as $u => $row) {
            if ($row['id'] === $id) {
                if (isset($this->refuse[$u])) {
                    throw new RuntimeException($this->refuse[$u]);
                }
                $this->users[$u] = ['id' => $id, 'active' => true, 'name' => $name, 'email' => $email];
            }
        }
        return true;
    }

    public function blockUser(string $username): bool
    {
        $this->calls[] = "block:$username";
        if (!isset($this->users[$username]) || !$this->users[$username]['active']) {
            return false;
        }
        $this->users[$username]['active'] = false;
        return true;
    }

    public function deleteUser(int $id): void
    {
        $this->calls[] = "delete:$id";
        foreach ($this->users as $u => $row) {
            if ($row['id'] === $id) {
                if ($this->failFor === $u) {
                    throw new RuntimeException('Super User wordt niet verwijderd');
                }
                unset($this->users[$u], $this->profiles[$id]);
            }
        }
    }

    public function isSuperUser(int $id): bool
    {
        return false;
    }

    public function markSynced(int $id, bool $refresh): void
    {
    }

    public function orphans(int $days, array $excludeGroups): array
    {
        return $this->orphans;
    }

    public function ensureCbProfile(int $id): void
    {
        $this->calls[] = "ensure:$id";
    }

    public function updateCbProfile(int $id, array $fields, bool $touch): bool
    {
        $this->calls[] = "cb:$id";
        $this->profiles[$id] = $fields;
        return true;
    }
}
