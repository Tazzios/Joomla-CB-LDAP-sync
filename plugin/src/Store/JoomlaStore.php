<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Store;

use InvalidArgumentException;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Tazzios\LdapSync\UserStore;
use Throwable;

use function Tazzios\LdapSync\msg;

defined('_JEXEC') or die;

/** Opslag via de databaseverbinding van Joomla (Community Builder ondersteunt alleen MySQL/MariaDB). */
final class JoomlaStore implements UserStore
{
    public function __construct(private DatabaseInterface $db, private UserApi $api)
    {
    }

    /** @param array<string, string|int|null> $params */
    private function query(string $sql, array $params = []): DatabaseInterface
    {
        $query = $this->db->getQuery(true)->setQuery($sql);
        foreach ($params as $name => &$value) {
            $query->bind($name, $value, is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        unset($value);
        return $this->db->setQuery($query);
    }

    public function cbColumns(): array
    {
        return array_keys($this->db->getTableColumns('#__comprofiler'));
    }

    public function cbAvatarParams(): array
    {
        return [
            (string) $this->query("SELECT params FROM #__comprofiler_fields WHERE name = 'avatar'")->loadResult(),
            (string) $this->query("SELECT params FROM #__comprofiler_plugin WHERE element = 'cb.core'")->loadResult(),
        ];
    }

    public function userId(string $username): ?int
    {
        $id = $this->query('SELECT id FROM #__users WHERE username = :username', [':username' => $username])->loadResult();
        return $id === null ? null : (int) $id;
    }

    public function isActive(string $username): bool
    {
        $block = $this->query('SELECT block FROM #__users WHERE username = :username', [':username' => $username])->loadResult();
        return $block !== null && (int) $block === 0;
    }

    public function refusal(?int $id, string $username, string $name, string $email): string
    {
        return $this->api->check($id, ['username' => $username, 'name' => $name, 'email' => $email]);
    }

    public function createUser(string $username, string $name, string $email, int $groupId, string $params): int
    {
        $id = $this->api->create(
            ['username' => $username, 'name' => $name, 'email' => $email, 'group' => $groupId, 'params' => $params]
        );
        // Community Builder kan het profiel al hebben gemaakt, volgens zijn eigen regels voor goedkeuring
        $this->query(
            'INSERT INTO #__comprofiler (id, user_id, approved, confirmed, lastupdatedate)
             VALUES (:id, :userid, 1, 1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE approved = 1, confirmed = 1',
            [':id' => $id, ':userid' => $id]
        )->execute();
        return $id;
    }

    public function current(int $id, array $columns): array
    {
        $select = 'u.name AS joomla_name, u.email AS joomla_email, u.block AS joomla_block';
        foreach ($columns as $column) {
            $select .= ', cb.' . $this->db->quoteName($column) . ' AS ' . $this->db->quoteName($column);
        }
        return $this->query("SELECT $select FROM #__users u LEFT JOIN #__comprofiler cb ON cb.user_id = u.id WHERE u.id = :id", [':id' => $id])
            ->loadAssoc() ?? [];
    }

    public function updateUser(int $id, string $name, string $email): bool
    {
        // Eerst goedkoop vergelijken: de meeste gebruikers veranderen niet
        $old = $this->current($id, []);
        if ($old && $old['joomla_name'] === $name && $old['joomla_email'] === $email && (int) $old['joomla_block'] === 0) {
            return false;
        }
        return $this->api->update($id, ['name' => $name, 'email' => $email, 'block' => 0]);
    }

    public function blockUser(string $username): bool
    {
        if (!$this->isActive($username)) {
            return false;
        }
        $id = (int) $this->userId($username);
        try {
            $this->api->update($id, ['block' => 1]);
        } catch (Throwable) {
            // Joomla weigert bijvoorbeeld een account met een ongeldig e-mailadres; blokkeren moet altijd lukken
            $this->query('UPDATE #__users SET block = 1 WHERE id = :id', [':id' => $id])->execute();
        }
        $this->query('UPDATE #__comprofiler SET lastupdatedate = UTC_TIMESTAMP() WHERE user_id = :id', [':id' => $id])->execute();
        return true;
    }

    public function deleteUser(int $id): void
    {
        $this->api->delete($id);
        // Voor het geval Community Builder het profiel niet zelf heeft opgeruimd
        $this->query('DELETE FROM #__comprofiler WHERE user_id = :id', [':id' => $id])->execute();
        $this->query('DELETE FROM #__user_profiles WHERE user_id = :id', [':id' => $id])->execute();
    }

    public function isSuperUser(int $id): bool
    {
        return $this->api->isSuperUser($id);
    }

    public function markSynced(int $id, bool $refresh): void
    {
        $this->query(
            ($refresh ? 'REPLACE' : 'INSERT IGNORE') . " INTO #__user_profiles (user_id, profile_key, profile_value, ordering)
             VALUES (:id, 'cbldapsync.synced', UTC_TIMESTAMP(), 0)",
            [':id' => $id]
        )->execute();
    }

    public function orphans(int $days, array $excludeGroups): array
    {
        $limit = 'UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY';
        $groups = implode(',', array_map('intval', $excludeGroups));
        $sql = "SELECT u.id, u.username FROM #__users u
            JOIN #__user_profiles p ON p.user_id = u.id AND p.profile_key = 'cbldapsync.synced'
            WHERE CAST(p.profile_value AS DATETIME) < $limit
              AND (u.lastvisitDate IS NULL OR u.lastvisitDate < $limit)"
            . ($groups === '' ? '' : " AND NOT EXISTS (SELECT 1 FROM #__user_usergroup_map m WHERE m.user_id = u.id AND m.group_id IN ($groups))")
            . ' ORDER BY u.username';
        return $this->query($sql)->loadAssocList('id', 'username') ?: [];
    }

    public function ensureCbProfile(int $id): void
    {
        $this->query(
            'INSERT IGNORE INTO #__comprofiler (id, user_id, approved, confirmed, lastupdatedate)
             VALUES (:id, :userid, 1, 1, UTC_TIMESTAMP())',
            [':id' => $id, ':userid' => $id]
        )->execute();
    }

    public function updateCbProfile(int $id, array $fields, bool $touch): bool
    {
        $set = [];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $column)) {
                throw new InvalidArgumentException(msg('COLUMN_NAME', $column));
            }
            $key = ':v' . count($params) . 'x';
            $set[] = $this->db->quoteName((string) $column) . " = $key";
            $params[$key] = $value;
        }
        if ($set) {
            // MySQL telt alleen rijen waarvan echt een waarde verandert
            $params[':id'] = $id;
            $this->query('UPDATE #__comprofiler SET ' . implode(', ', $set) . ' WHERE user_id = :id', $params)->execute();
            $touch = $this->db->getAffectedRows() > 0 || $touch;
        }
        if ($touch) {
            $this->query('UPDATE #__comprofiler SET lastupdatedate = UTC_TIMESTAMP() WHERE user_id = :id', [':id' => $id])->execute();
        }
        return $touch;
    }
}
