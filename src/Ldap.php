<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use InvalidArgumentException;
use RuntimeException;

final class Ldap implements UserDirectory
{
    /** @var \LDAP\Connection */
    private $conn;
    /** @var callable(string, string):void */
    private $log;

    /** @param (callable(string, string):void)|null $log voor waarschuwingen (tekst, niveau); standaard out() */
    public function __construct(string $uri, string $user, string $password, string $caCert = '', ?callable $log = null)
    {
        $this->log = $log ?? out(...);
        if ($caCert !== '') {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $caCert);
        }
        // Alleen een URI (bv. ldaps://server:636); de losse poortparameter is deprecated
        $conn = ldap_connect($uri);
        if ($conn === false) {
            throw new RuntimeException(msg('LDAP_URI_INVALID', $uri));
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 10);
        if (!@ldap_bind($conn, $user, $password)) {
            throw new RuntimeException(msg('LDAP_BIND', ldap_error($conn)));
        }
        $this->conn = $conn;
    }

    public function close(): void
    {
        ldap_unbind($this->conn);
    }

    /**
     * Geeft alle gebruikers van een bron terug als lijst van attribuut-arrays
     * (sleutels in kleine letters, zoals ldap_get_entries ze teruggeeft).
     *
     * @param string $type 'o' = OU, 'c' = container, 'g' = groep
     * @return array<int, array>
     */
    public function users(string $dn, string $type, array $attributes): array
    {
        return match ($type) {
            'o', 'c' => $this->pagedSearch($dn, '(&(objectCategory=person)(objectClass=user))', $attributes),
            'g'      => array_values(array_filter(array_map(
                fn(string $member) => $this->read($member, $attributes),
                $this->groupMembers($dn)
            ))),
            default  => throw new InvalidArgumentException(msg('LDAP_TYPE', $type)),
        };
    }

    /** Leest de attributen van één object. */
    public function read(string $dn, array $attributes): ?array
    {
        $result = @ldap_read($this->conn, $dn, '(objectClass=*)', $attributes);
        if ($result === false) {
            ($this->log)(msg('LDAP_READ', $dn, ldap_error($this->conn)), 'warning');
            return null;
        }
        $entries = ldap_get_entries($this->conn, $result);
        return $entries[0] ?? null;
    }

    /** Zoekt met de paged results control (PHP 7.3+) om de SizeLimit te omzeilen. */
    private function pagedSearch(string $base, string $filter, array $attributes, int $pageSize = 1000): array
    {
        $output = [];
        $cookie = '';
        do {
            $controls = [[
                'oid'        => LDAP_CONTROL_PAGEDRESULTS,
                'isCritical' => true,
                'value'      => ['size' => $pageSize, 'cookie' => $cookie],
            ]];
            $result = @ldap_search($this->conn, $base, $filter, $attributes, 0, -1, -1, LDAP_DEREF_NEVER, $controls);
            if ($result === false) {
                throw new RuntimeException(msg('LDAP_SEARCH', $base, ldap_error($this->conn)));
            }
            $errcode = $matcheddn = $errmsg = $referrals = null;
            $respControls = [];
            ldap_parse_result($this->conn, $result, $errcode, $matcheddn, $errmsg, $referrals, $respControls);
            if ($errcode !== 0) {
                throw new RuntimeException(msg('LDAP_SEARCH', $base, (string) $errmsg));
            }

            $entries = ldap_get_entries($this->conn, $result);
            unset($entries['count']);
            array_push($output, ...array_values($entries));

            $cookie = $respControls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
        } while ($cookie !== '');

        return $output;
    }

    /** Leden van een groep, met range retrieval om de attribuutlimiet (1500) te omzeilen. */
    private function groupMembers(string $groupDn): array
    {
        $output = [];
        $rangeSize = 1500;
        $start = 0;
        while (true) {
            $end = $start + $rangeSize - 1;
            $result = @ldap_read($this->conn, $groupDn, '(objectClass=*)', ["member;range=$start-$end"]);
            if ($result === false) {
                throw new RuntimeException(msg('LDAP_GROUP', $groupDn, ldap_error($this->conn)));
            }
            $entry = ldap_get_entries($this->conn, $result)[0] ?? [];

            // "member;range=X-*" betekent: laatste blok
            $last = isset($entry["member;range=$start-*"]);
            $values = $entry["member;range=$start-*"] ?? $entry["member;range=$start-$end"] ?? $entry['member'] ?? null;
            if (!$values || ($values['count'] ?? 0) === 0) {
                break;
            }
            unset($values['count']);
            array_push($output, ...array_values($values));

            if ($last || !isset($entry["member;range=$start-$end"])) {
                break;
            }
            $start = $end + 1;
        }
        sort($output);
        return $output;
    }
}
