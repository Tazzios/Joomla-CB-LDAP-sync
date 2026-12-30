<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync;

use InvalidArgumentException;

use function Tazzios\LdapSync\msg;

defined('_JEXEC') or die;

/** Zet de plugininstellingen om naar de configuratie die Sync verwacht (zie config.sample.php). */
final class ConfigFactory
{
    public static function fromParams(array $params, string $siteRoot): array
    {
        $userParams = trim((string) ($params['user_params'] ?? '')) ?: '{}';
        if (!is_array(json_decode($userParams, true))) {
            throw new InvalidArgumentException(msg('CFG_USER_PARAMS'));
        }

        return [
            'ldap' => [
                'uri'      => trim((string) ($params['ldap_uri'] ?? '')),
                'user'     => trim((string) ($params['ldap_user'] ?? '')),
                'password' => (string) ($params['ldap_password'] ?? '') ?: (string) getenv('LDAP_PASSWORD'),
                'ca_cert'  => trim((string) ($params['ldap_ca_cert'] ?? '')),
            ],
            'sources'          => self::sources($params['sources'] ?? []),
            'disabled_sources' => self::sources($params['disabled_sources'] ?? []),
            'deleted_sources'  => self::sources($params['deleted_sources'] ?? []),
            'orphans' => [
                'action'         => (string) ($params['orphan_action'] ?? '') ?: 'none',
                'days'           => (int) ($params['orphan_days'] ?? 0),
                'exclude_groups' => array_values((array) ($params['orphan_exclude_groups'] ?? [])),
                'exclude_users'  => array_values(array_filter(array_map(
                    'trim',
                    preg_split('/[\r\n,;]+/', (string) ($params['orphan_exclude_users'] ?? ''))
                ), 'strlen')),
            ],
            'joomla' => [
                'default_group' => (int) ($params['default_group'] ?? 2) ?: 2,
                'user_params'   => $userParams,
            ],
            ...self::fieldMap($params['field_map'] ?? []),
            'avatar_dir' => $siteRoot . '/images/comprofiler/',
        ];
    }

    private static function sources(mixed $rows): array
    {
        return array_map(
            fn(array $row) => ['dn' => trim((string) ($row['dn'] ?? '')), 'type' => (string) ($row['type'] ?? 'o')],
            self::rows($rows)
        );
    }

    /** @return array veldkoppeling (field_map) en de instellingen van de avatar, die in het formulier ook een veld is */
    private static function fieldMap(mixed $rows): array
    {
        $map = [];
        $avatar = null;
        foreach (self::rows($rows) as $row) {
            $column = trim((string) ($row['column'] ?? ''));
            if (isset($map[$column]) || ($column === 'avatar' && $avatar)) {
                throw new InvalidArgumentException(msg('CFG_DUPLICATE', $column));
            }
            if ($column === 'avatar') {
                $avatar = [
                    'avatar_mode'      => (string) ($row['avatar_source'] ?? '') ?: 'ldap',
                    'avatar_attribute' => trim((string) ($row['avatar_attribute'] ?? '')),
                    'avatar_ext'       => trim((string) ($row['avatar_ext'] ?? '')) ?: '.png',
                ];
                continue;
            }
            $map[$column] = [
                'attribute' => trim((string) ($row['attribute'] ?? '')),
                'steps'     => array_map(self::step(...), self::rows($row['steps'] ?? [])),
                'default'   => (string) ($row['default'] ?? ''),
            ];
        }
        return ['field_map' => $map] + ($avatar ?? ['avatar_mode' => 'none']);
    }

    private static function step(array $row): array
    {
        // Regex heeft in het formulier eigen velden, met eigen uitleg
        $fields = ($row['action'] ?? '') === 'regex' ? ['pattern', 'pattern_replacement'] : ['search', 'replacement'];

        return [
            'action'      => (string) ($row['action'] ?? ''),
            // Niet trimmen: spaties zijn hier betekenisvol
            'search'      => (string) ($row[$fields[0]] ?? ''),
            'replacement' => (string) ($row[$fields[1]] ?? ''),
            'count'       => (int) ($row['count'] ?? 0),
        ];
    }

    /** Rijen van een Joomla subform (sleutels als sources0, of leeg als er niets is ingevuld). */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
