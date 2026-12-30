<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use InvalidArgumentException;
use mysqli;
use mysqli_stmt;
use RuntimeException;
use Throwable;

final class JoomlaDb implements UserStore
{
    private mysqli $db;
    private string $users;
    private string $map;
    private string $cb;
    private string $profiles;
    private string $cbFields;
    private string $cbPlugins;

    public function __construct(array $cfg)
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $cfg['prefix'])) {
            throw new InvalidArgumentException(msg('TABLE_PREFIX'));
        }
        $this->db = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['name'], (int) ($cfg['port'] ?? 3306));
        // LDAP levert UTF-8; Joomla tabellen zijn utf8mb4 (vervangt utf8_decode)
        $this->db->set_charset('utf8mb4');
        $this->users = "`{$cfg['prefix']}users`";
        $this->map   = "`{$cfg['prefix']}user_usergroup_map`";
        $this->cb    = "`{$cfg['prefix']}comprofiler`";
        $this->profiles = "`{$cfg['prefix']}user_profiles`";
        $this->cbFields  = "`{$cfg['prefix']}comprofiler_fields`";
        $this->cbPlugins = "`{$cfg['prefix']}comprofiler_plugin`";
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

    public function cbAvatarParams(): array
    {
        $field  = $this->db->query("SELECT params FROM {$this->cbFields} WHERE name = 'avatar'")->fetch_row();
        $config = $this->db->query("SELECT params FROM {$this->cbPlugins} WHERE element = 'cb.core'")->fetch_row();
        return [(string) ($field[0] ?? ''), (string) ($config[0] ?? '')];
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

    public function refusal(?int $id, string $username, string $name, string $email): string
    {
        return '';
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

    public function current(int $id, array $columns): array
    {
        $select = 'u.name AS joomla_name, u.email AS joomla_email, u.block AS joomla_block';
        foreach ($columns as $column) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                throw new InvalidArgumentException(msg('COLUMN_NAME', $column));
            }
            $select .= ", cb.`$column` AS `$column`";
        }
        return $this->exec("SELECT $select FROM {$this->users} u LEFT JOIN {$this->cb} cb ON cb.user_id = u.id WHERE u.id = ?", 'i', $id)
            ->get_result()->fetch_assoc() ?? [];
    }

    /** Deblokkeren (na uitdienst) en naam/e-mail bijwerken. */
    public function updateUser(int $id, string $name, string $email): bool
    {
        return $this->exec("UPDATE {$this->users} SET block = 0, name = ?, email = ? WHERE id = ?", 'ssi', $name, $email, $id)
            ->affected_rows > 0;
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

    /** Verwijdert gebruiker, groepen en CB profiel. Weigert leden van groep 8 (Super Users). */
    public function deleteUser(int $id): void
    {
        if ($this->isSuperUser($id)) {
            throw new RuntimeException(msg('SUPER_USER'));
        }
        $this->db->begin_transaction();
        try {
            $this->exec("DELETE FROM {$this->cb} WHERE user_id = ?", 'i', $id);
            $this->exec("DELETE FROM {$this->profiles} WHERE user_id = ?", 'i', $id);
            $this->exec("DELETE FROM {$this->map} WHERE user_id = ?", 'i', $id);
            $this->exec("DELETE FROM {$this->users} WHERE id = ?", 'i', $id);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /** Lid van groep 8 (Super Users). */
    public function isSuperUser(int $id): bool
    {
        return $this->exec("SELECT 1 FROM {$this->map} WHERE user_id = ? AND group_id = 8", 'i', $id)->get_result()->fetch_row() !== null;
    }

    public function markSynced(int $id, bool $refresh): void
    {
        $this->exec(
            ($refresh ? 'REPLACE' : 'INSERT IGNORE') . " INTO {$this->profiles} (user_id, profile_key, profile_value, ordering)
             VALUES (?, 'cbldapsync.synced', UTC_TIMESTAMP(), 0)",
            'i', $id
        );
    }

    public function orphans(int $days, array $excludeGroups): array
    {
        $limit = 'UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY';
        $groups = implode(',', array_map('intval', $excludeGroups));
        $sql = "SELECT u.id, u.username FROM {$this->users} u
            JOIN {$this->profiles} p ON p.user_id = u.id AND p.profile_key = 'cbldapsync.synced'
            WHERE CAST(p.profile_value AS DATETIME) < $limit
              AND (u.lastvisitDate IS NULL OR u.lastvisitDate < $limit)"
            . ($groups === '' ? '' : " AND NOT EXISTS (SELECT 1 FROM {$this->map} m WHERE m.user_id = u.id AND m.group_id IN ($groups))")
            . ' ORDER BY u.username';
        return array_column($this->db->query($sql)->fetch_all(MYSQLI_ASSOC), 'username', 'id');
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
    public function updateCbProfile(int $id, array $fields, bool $touch): bool
    {
        $set = [];
        $types = '';
        $values = [];
        foreach ($fields as $column => $value) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                throw new InvalidArgumentException(msg('COLUMN_NAME', $column));
            }
            $set[] = "`$column` = ?";
            $types .= is_int($value) ? 'i' : 's';
            $values[] = $value;
        }
        if ($set) {
            // MySQL telt alleen rijen waarvan echt een waarde verandert
            $stmt = $this->exec(
                "UPDATE {$this->cb} SET " . implode(', ', $set) . ' WHERE user_id = ?',
                $types . 'i', ...[...$values, $id]
            );
            $touch = $stmt->affected_rows > 0 || $touch;
        }
        if ($touch) {
            $this->exec("UPDATE {$this->cb} SET lastupdatedate = UTC_TIMESTAMP() WHERE user_id = ?", 'i', $id);
        }
        return $touch;
    }
}
