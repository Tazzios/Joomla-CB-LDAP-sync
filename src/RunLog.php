<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use Closure;

/** Log van één run: geeft regels door en telt de waarschuwingen en fouten. */
final class RunLog
{
    /** @var array<string, int> aantal regels per niveau */
    public array $levels = ['info' => 0, 'warning' => 0, 'error' => 0];
    private Closure $write;

    /** @param callable(string, string):void $write krijgt de tekst en het niveau (info, warning of error) */
    public function __construct(callable $write)
    {
        $this->write = $write(...);
    }

    public function __invoke(string $message, string $level = 'info'): void
    {
        $this->levels[$level]++;
        // Waarden uit LDAP mogen geen eigen logregels kunnen maken
        ($this->write)(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message), $level);
    }
}
