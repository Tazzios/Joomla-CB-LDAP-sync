<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

/** UserDirectory met vaste entries per DN. */
final class FakeDirectory implements UserDirectory
{
    /** @param array<string, array<int, array>> $byDn */
    public function __construct(private array $byDn)
    {
    }

    public function users(string $dn, string $type, array $attributes): array
    {
        return $this->byDn[$dn] ?? [];
    }

    public function read(string $dn, array $attributes): ?array
    {
        foreach (array_merge(...array_values($this->byDn)) as $entry) {
            if ($entry['dn'] === $dn) {
                return $entry;
            }
        }
        return null;
    }

    public static function entry(string $sam, string $uac = '512', array $extra = []): array
    {
        return array_merge([
            'dn' => "CN=$sam,OU=a",
            'samaccountname' => [0 => $sam],
            'useraccountcontrol' => [0 => $uac],
            'name' => [0 => "Naam $sam"],
            'mail' => [0 => "$sam@example.nl"],
        ], $extra);
    }
}
