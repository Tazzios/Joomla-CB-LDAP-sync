<?php
declare(strict_types=1);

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
    private int $next = 1;

    public function cbColumns(): array
    {
        return $this->columns;
    }

    public function userId(string $username): ?int
    {
        return $this->users[$username]['id'] ?? null;
    }

    public function isActive(string $username): bool
    {
        return $this->users[$username]['active'] ?? false;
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

    public function updateUser(int $id, string $name, string $email): void
    {
        $this->calls[] = "update:$id";
        foreach ($this->users as $u => $row) {
            if ($row['id'] === $id) {
                $this->users[$u] = ['id' => $id, 'active' => true, 'name' => $name, 'email' => $email];
            }
        }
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

    public function ensureCbProfile(int $id): void
    {
        $this->calls[] = "ensure:$id";
    }

    public function updateCbProfile(int $id, array $fields): void
    {
        $this->calls[] = "cb:$id";
        $this->profiles[$id] = $fields;
    }
}
