<?php
declare(strict_types=1);

final class JoomlaDb implements UserStore
{
    private mysqli $db;
    private string $users;
    private string $map;
    private string $cb;

    public function __construct(array $cfg)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $cfg['prefix'])) {
            throw new InvalidArgumentException('Ongeldige tabelprefix');
        }
        $this->db = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['name'], (int) ($cfg['port'] ?? 3306));
        // LDAP levert UTF-8; Joomla tabellen zijn utf8mb4 (vervangt utf8_decode)
        $this->db->set_charset('utf8mb4');
        $this->users = "`{$cfg['prefix']}users`";
        $this->map   = "`{$cfg['prefix']}user_usergroup_map`";
        $this->cb    = "`{$cfg['prefix']}comprofiler`";
    }

    public function close(): void
    {
        $this->db->close();
    }

    private function exec(string $sql, string $types = '', mixed ...$params): mysqli_stmt
    {
        $stmt = $this->db->prepare($sql);
        if ($types !== '') {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        return $stmt;
    }

    /** Kolomnamen van de CB profieltabel. */
    public function cbColumns(): array
    {
        $result = $this->db->query("SHOW COLUMNS FROM {$this->cb}");
        return array_column($result->fetch_all(MYSQLI_ASSOC), 'Field');
    }

    public function userId(string $username): ?int
    {
        $row = $this->exec("SELECT id FROM {$this->users} WHERE username = ?", 's', $username)
            ->get_result()->fetch_row();
        return $row ? (int) $row[0] : null;
    }

    /** True als de gebruiker bestaat en niet geblokkeerd is. */
    public function isActive(string $username): bool
    {
        $row = $this->exec("SELECT block FROM {$this->users} WHERE username = ?", 's', $username)
            ->get_result()->fetch_row();
        return $row !== null && (int) $row[0] === 0;
    }

    /** Maakt een Joomla gebruiker aan (Joomla 4/5/6 schema) en geeft het id terug. */
    public function createUser(string $username, string $name, string $email, int $groupId, string $params): int
    {
        $this->db->begin_transaction();
        try {
            // Willekeurig wachtwoord (issue #1): het veld is verplicht, maar inloggen gaat via
            // de Joomla LDAP authenticatieplugin. Gehasht met bcrypt, zoals Joomla 4+ dat verwacht.
            $password = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT);
            $this->exec(
                "INSERT INTO {$this->users}
                    (name, username, email, password, block, sendEmail, registerDate, lastvisitDate,
                     activation, params, requireReset, authProvider)
                 VALUES (?, ?, ?, ?, 0, 0, UTC_TIMESTAMP(), NULL, '', ?, 0, '')",
                'sssss', $name, $username, $email, $password, $params
            );
            $id = (int) $this->db->insert_id;
            $this->exec("INSERT IGNORE INTO {$this->map} (user_id, group_id) VALUES (?, ?)", 'ii', $id, $groupId);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /** Deblokkeren (na uitdienst) en naam/e-mail bijwerken. */
    public function updateUser(int $id, string $name, string $email): void
    {
        $this->exec("UPDATE {$this->users} SET block = 0, name = ?, email = ? WHERE id = ?", 'ssi', $name, $email, $id);
    }

    /** Blokkeert een gebruiker; geeft true terug als er iets gewijzigd is. */
    public function blockUser(string $username): bool
    {
        $stmt = $this->exec("UPDATE {$this->users} SET block = 1 WHERE username = ? AND block = 0", 's', $username);
        $changed = $stmt->affected_rows > 0;
        if ($changed) {
            $this->exec(
                "UPDATE {$this->cb} cb JOIN {$this->users} u ON cb.user_id = u.id
                 SET cb.lastupdatedate = UTC_TIMESTAMP() WHERE u.username = ?",
                's', $username
            );
        }
        return $changed;
    }

    /** Zorgt dat er een CB profielregel bestaat voor de Joomla gebruiker. */
    public function ensureCbProfile(int $id): void
    {
        $this->exec(
            "INSERT IGNORE INTO {$this->cb} (id, user_id, approved, confirmed, lastupdatedate)
             VALUES (?, ?, 1, 1, UTC_TIMESTAMP())",
            'ii', $id, $id
        );
    }

    /**
     * Werkt CB velden bij. Kolomnamen komen uit deze code, nooit uit LDAP.
     * @param array<string, string|int|null> $fields
     */
    public function updateCbProfile(int $id, array $fields): void
    {
        $set = [];
        $types = '';
        $values = [];
        foreach ($fields as $column => $value) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                throw new InvalidArgumentException("Ongeldige kolomnaam $column");
            }
            $set[] = "`$column` = ?";
            $types .= is_int($value) ? 'i' : 's';
            $values[] = $value;
        }
        $set[] = 'lastupdatedate = UTC_TIMESTAMP()';
        $values[] = $id;
        $this->exec(
            "UPDATE {$this->cb} SET " . implode(', ', $set) . ' WHERE user_id = ?',
            $types . 'i', ...$values
        );
    }
}
