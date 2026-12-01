<?php
declare(strict_types=1);

/** De eigenlijke synchronisatie, los van LDAP en database zodat hij testbaar is. */
final class Sync
{
    private int $exitCode = 0;

    /**
     * @param callable(string):void $log
     * @param (callable(string):bool)|null $fileExists voor tests; standaard is_file
     */
    public function __construct(
        private UserDirectory $directory,
        private UserStore $store,
        private array $config,
        private $log,
        private bool $dryRun = false,
        private $fileExists = null,
    ) {
    }

    /** @return int 0 = ok, 2 = een of meer gebruikers mislukt */
    public function run(): int
    {
        $this->exitCode = 0;
        $missing = missingCbColumns($this->config, $this->store->cbColumns());
        if ($missing) {
            throw new RuntimeException('Kolommen uit field_map bestaan niet in de CB tabel: ' . implode(', ', $missing));
        }
        $this->syncActive();
        $this->blockDisabledSources();
        return $this->exitCode;
    }

    private function log(string $msg): void
    {
        ($this->log)(($this->dryRun ? '[dry-run] ' : '') . $msg);
    }

    private function syncActive(): void
    {
        $entries = [];
        foreach ($this->config['sources'] as $source) {
            array_push($entries, ...$this->directory->users($source['dn'], $source['type'] ?? 'o', ldapAttributes($this->config)));
        }
        if (!$entries) {
            throw new RuntimeException('Geen gebruikers gevonden, controleer de bronnen en het type (o, c of g)');
        }

        $i = 0;
        foreach ($entries as $entry) {
            $i++;
            $username = attr($entry, 'samaccountname');
            if ($username === '') {
                $this->log("$i. Overgeslagen: geen sAMAccountName (" . ($entry['dn'] ?? '?') . ')');
                continue;
            }
            try {
                $this->syncUser($i, $username, $entry);
            } catch (Throwable $e) {
                $this->exitCode = 2;
                $this->log("$i. $username FOUT: " . $e->getMessage());
            }
        }
    }

    private function syncUser(int $i, string $username, array $entry): void
    {
        if (isDisabled($entry)) {
            $changed = $this->dryRun ? $this->store->isActive($username) : $this->store->blockUser($username);
            $this->log("$i. $username " . ($changed ? 'account uitgeschakeld' : 'al uitgeschakeld of onbekend'));
            return;
        }

        $name  = attr($entry, 'name', $username);
        $email = attr($entry, 'mail');
        $id = $this->store->userId($username);

        if ($this->dryRun) {
            $this->log("$i. $username " . ($id === null ? 'zou worden toegevoegd' : 'zou worden bijgewerkt'));
            return;
        }

        if ($id === null) {
            $id = $this->store->createUser(
                $username,
                $name,
                $email,
                (int) ($this->config['joomla']['default_group'] ?? 2),
                $this->config['joomla']['user_params'] ?? '{}'
            );
            $this->log("$i. $username account toegevoegd (id $id)");
        } else {
            $this->store->updateUser($id, $name, $email);
            $this->log("$i. $username bestaat al, bijgewerkt");
        }

        $this->store->ensureCbProfile($id);
        $this->store->updateCbProfile($id, cbFields($entry, $username, $this->config, $this->fileExists));
    }

    private function blockDisabledSources(): void
    {
        $this->log('Accounts uitschakelen');
        $i = 0;
        foreach ($this->config['disabled_sources'] ?? [] as $source) {
            foreach ($this->directory->users($source['dn'], $source['type'] ?? 'o', ['samaccountname']) as $entry) {
                $i++;
                $username = attr($entry, 'samaccountname');
                if ($username === '') {
                    continue;
                }
                try {
                    $changed = $this->dryRun ? $this->store->isActive($username) : $this->store->blockUser($username);
                    if ($changed) {
                        $this->log("$i. $username account uitgeschakeld");
                    }
                } catch (Throwable $e) {
                    $this->exitCode = 2;
                    $this->log("$i. $username FOUT: " . $e->getMessage());
                }
            }
        }
    }
}
