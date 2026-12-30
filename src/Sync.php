<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use RuntimeException;
use Throwable;

/** De eigenlijke synchronisatie, los van LDAP en database zodat hij testbaar is. */
final class Sync
{
    private RunLog $log;
    private Avatars $avatars;
    /** @var array<string, int> aantal gebruikers per resultaat */
    private array $counts = [];
    /** @var array<string, true> gebruikersnamen (kleine letters) uit de actieve bronnen */
    private array $activeNames = [];
    /** @var array<string, true> idem, zonder de uitgeschakelde accounts */
    private array $enabledNames = [];
    /** @var array<string, true> testrun: accounts (naam of #id) die al als uitgeschakeld of verwijderd zijn geteld */
    private array $gone = [];

    /**
     * @param callable(string, string):void $log krijgt de tekst en het niveau (info, warning of error)
     * @param bool $details oude en nieuwe waarden loggen
     */
    public function __construct(
        private UserDirectory $directory,
        private UserStore $store,
        private array $config,
        callable $log,
        private bool $dryRun = false,
        private bool $details = false,
    ) {
        $this->log = $log instanceof RunLog ? $log : new RunLog($log);
        $this->avatars = new Avatars($directory, $store, $config);
    }

    /** @return int 0 = ok, 2 = een of meer gebruikers mislukt */
    public function run(): int
    {
        $this->counts = array_fill_keys(['added', 'updated', 'unchanged', 'disabled', 'deleted', 'skipped'], 0);
        $this->activeNames = $this->enabledNames = $this->gone = [];
        $errors = $this->log->levels['error'];
        $this->logSettings();
        try {
            $missing = missingCbColumns($this->config, $this->store->cbColumns());
            if ($missing) {
                throw new RuntimeException(msg('MISSING_COLUMNS', implode(', ', $missing)));
            }
            $this->syncActive();
            $this->blockDisabledSources();
            $this->deleteSources();
            $this->handleOrphans();
        } catch (Throwable $e) {
            if (array_sum($this->counts) > 0) {
                $this->logSummary('SUMMARY_ABORTED');
            }
            throw $e;
        }
        $this->logSummary($this->dryRun ? 'SUMMARY_DRY' : 'SUMMARY');
        return $this->log->levels['error'] > $errors ? 2 : 0;
    }

    /** Geen server, account of wachtwoord: het log is leesbaar voor meer mensen dan de instellingen. */
    private function logSettings(): void
    {
        ($this->log)(msg($this->dryRun ? 'MODE_DRY' : 'MODE_REAL'));
        foreach (['sources' => 'SOURCES_ACTIVE', 'disabled_sources' => 'SOURCES_DISABLED', 'deleted_sources' => 'SOURCES_DELETED'] as $key => $text) {
            if (!empty($this->config[$key])) {
                ($this->log)(msg($text, implode('; ', array_column($this->config[$key], 'dn'))));
            }
        }
        $orphans = orphanConfig($this->config);
        ($this->log)($orphans['action'] === 'none' ? msg('ORPHANS_NONE') : msg(
            $orphans['action'] === 'delete' ? 'ORPHANS_DELETE' : 'ORPHANS_DISABLE',
            $orphans['days'],
            count($orphans['exclude_groups']),
            count($orphans['exclude_users'])
        ));
        if (!empty($this->config['field_map'])) {
            ($this->log)(msg('FIELDS', implode(', ', array_keys($this->config['field_map']))));
        }
        $avatarMode = avatarMode($this->config);
        if ($avatarMode !== 'none') {
            ($this->log)($avatarMode === 'ldap' ? msg('AVATAR_LDAP', avatarAttribute($this->config)) : msg('AVATAR_FILE'));
            if ($this->dryRun) {
                ($this->log)(msg('AVATAR_DRY'));
            }
        }
    }

    private function logSummary(string $text): void
    {
        ($this->log)(msg($text, ...array_values($this->counts), ...[$this->log->levels['warning'], $this->log->levels['error']]));
    }

    /** Telt een resultaat en logt het. */
    private function report(string $result, string $text, string $username, ?int $id = null): void
    {
        $this->counts[$result]++;
        ($this->log)($this->dryRun ? msg($text . '_DRY', $username) : msg($text, $username, ...($id === null ? [] : [$id])));
    }

    private function skip(string $text, string $name): void
    {
        $this->counts['skipped']++;
        ($this->log)(msg($text, $name));
    }

    private function error(string $username, Throwable $e): void
    {
        ($this->log)(msg('USER_ERROR', $username, $e->getMessage()), 'error');
    }

    private function syncActive(): void
    {
        $entries = [];
        foreach ($this->config['sources'] as $source) {
            array_push($entries, ...$this->directory->users($source['dn'], $source['type'] ?? 'o', ldapAttributes($this->config)));
        }
        if (!$entries) {
            throw new RuntimeException(msg('NO_USERS'));
        }

        foreach ($entries as $entry) {
            $username = attr($entry, 'samaccountname');
            if ($username === '') {
                $this->skip('SKIPPED_NO_NAME', (string) ($entry['dn'] ?? '?'));
                continue;
            }
            $this->activeNames[mb_strtolower($username)] = true;
            try {
                $this->syncUser($username, $entry);
            } catch (Throwable $e) {
                $this->error($username, $e);
            }
        }
    }

    private function syncUser(string $username, array $entry): void
    {
        if (isDisabled($entry)) {
            if ($this->block($username)) {
                $this->report('disabled', 'DISABLED', $username);
            } else {
                $this->counts['unchanged']++;
            }
            return;
        }

        $this->enabledNames[mb_strtolower($username)] = true;
        $name  = attr($entry, 'name', $username);
        $email = attr($entry, 'mail');
        $fields = cbFields($entry, $this->config);
        $id = $this->store->userId($username);
        $old = $id !== null && ($this->dryRun || $this->details) ? $this->current($id) : [];

        if ($this->dryRun) {
            $user = ['joomla_name' => $name, 'joomla_email' => $email, 'joomla_block' => 0];
            // Alleen wat gewijzigd is wordt opgeslagen, en kan dus geweigerd worden
            $refusal = $id === null || $this->changes($old, $user) ? $this->store->refusal($id, $username, $name, $email) : '';
            if ($refusal !== '') {
                $this->error($username, new RuntimeException(msg('SAVE_REFUSED', $refusal)));
            }
            if ($id !== null) {
                $this->reportUpdate($username, $this->changes($old, $refusal === '' ? $user + $fields : $fields), null);
            } elseif ($refusal === '') {
                $this->report('added', 'ADDED', $username);
            }
            return;
        }

        $isNew = $id === null;
        if ($id === null) {
            $id = $this->store->createUser(
                $username,
                $name,
                $email,
                (int) ($this->config['joomla']['default_group'] ?? 2),
                $this->config['joomla']['user_params'] ?? '{}'
            );
            $changed = true;
            $this->report('added', 'ADDED', $username, $id);
        } else {
            try {
                $changed = $this->store->updateUser($id, $name, $email);
            } catch (Throwable $e) {
                // Het CB profiel kan wel worden bijgewerkt
                $this->error($username, $e);
                $changed = false;
            }
        }

        $this->store->markSynced($id, true);
        $this->store->ensureCbProfile($id);
        $changed = $this->store->updateCbProfile($id, [...$fields, ...$this->avatarFields($id, $username, $entry)], $changed);
        if (!$isNew) {
            // Opnieuw gelezen, zodat het log toont wat er echt is opgeslagen
            $this->reportUpdate($username, $changed && $this->details ? $this->changes($old, $this->current($id)) : [], $changed);
        }
    }

    private function current(int $id): array
    {
        $columns = array_map('strval', array_keys($this->config['field_map'] ?? []));
        if (avatarMode($this->config) !== 'none') {
            $columns[] = 'avatar';
        }
        return $this->store->current($id, $columns);
    }

    /** @return array<string, array{string, string}> oude en nieuwe waarde per veld; leeg en null zijn gelijk */
    private function changes(array $old, array $new): array
    {
        $changes = [];
        foreach ($new as $field => $value) {
            if ((string) ($old[$field] ?? '') !== (string) $value) {
                $changes[$field] = [(string) ($old[$field] ?? ''), (string) $value];
            }
        }
        return $changes;
    }

    /** @param ?bool $changed null = afleiden uit $changes */
    private function reportUpdate(string $username, array $changes, ?bool $changed): void
    {
        if (!($changed ?? (bool) $changes)) {
            $this->counts['unchanged']++;
            return;
        }
        $this->report('updated', 'UPDATED', $username);
        if (!$this->details) {
            return;
        }
        foreach ($changes as $field => $values) {
            [$old, $new] = array_map(fn(string $value): string => match (true) {
                $field === 'joomla_block' => msg($value === '1' ? 'STATE_BLOCKED' : 'STATE_ACTIVE'),
                $value === ''             => msg('EMPTY'),
                default                   => '"' . $value . '"',
            }, $values);
            $label = match ($field) {
                'joomla_name'  => msg('FIELD_NAME'),
                'joomla_email' => msg('FIELD_EMAIL'),
                'joomla_block' => msg('FIELD_BLOCK'),
                default        => (string) $field,
            };
            ($this->log)(msg('CHANGE', $username, $label, $old, $new));
        }
    }

    /** Een kapotte of ontbrekende foto mag de rest van het profiel niet tegenhouden. */
    private function avatarFields(int $id, string $username, array $entry): array
    {
        try {
            return $this->avatars->fields($id, $username, $entry);
        } catch (Throwable $e) {
            ($this->log)(msg('AVATAR_WARNING', $username, $e->getMessage()), 'warning');
            return [];
        }
    }

    /** @return bool of er iets wijzigt */
    private function block(string $username): bool
    {
        if ($this->dryRun) {
            return $this->firstTime($username) && $this->store->isActive($username);
        }
        $id = $this->store->userId($username);
        if ($id !== null) {
            $this->store->markSynced($id, false);
        }
        return $this->store->blockUser($username);
    }

    /** In een testrun blijft het account bestaan, dus zonder dit zou een volgende bron het nog eens tellen. */
    private function firstTime(string $username): bool
    {
        $key = mb_strtolower($username);
        $first = !isset($this->gone[$key]);
        $this->gone[$key] = true;
        return $first;
    }

    private function delete(int $id, string $username, string $text): void
    {
        if (!$this->dryRun) {
            $this->store->deleteUser($id);
        } elseif (isset($this->gone["#$id"])) {
            return;
        } elseif ($this->store->isSuperUser($id)) {
            throw new RuntimeException(msg('SUPER_USER'));
        }
        $this->gone["#$id"] = $this->gone[mb_strtolower($username)] = true;
        $this->report('deleted', $text, $username, $id);
        if (!$this->dryRun && avatarMode($this->config) === 'ldap') {
            $this->avatars->remove($id);
        }
    }

    private function blockDisabledSources(): void
    {
        foreach ($this->config['disabled_sources'] ?? [] as $source) {
            foreach ($this->directory->users($source['dn'], $source['type'] ?? 'o', ['samaccountname']) as $entry) {
                $username = attr($entry, 'samaccountname');
                if ($username === '') {
                    continue;
                }
                try {
                    if ($this->block($username)) {
                        $this->report('disabled', 'DISABLED', $username);
                    }
                } catch (Throwable $e) {
                    $this->error($username, $e);
                }
            }
        }
    }

    private function deleteSources(): void
    {
        foreach ($this->config['deleted_sources'] ?? [] as $source) {
            foreach ($this->directory->users($source['dn'], $source['type'] ?? 'o', ['samaccountname']) as $entry) {
                $username = attr($entry, 'samaccountname');
                if ($username === '') {
                    continue;
                }
                // Anders zou elke run het account opnieuw aanmaken en weer verwijderen
                if (isset($this->activeNames[mb_strtolower($username)])) {
                    $this->skip('SKIPPED_ACTIVE', $username);
                    continue;
                }
                try {
                    $id = $this->store->userId($username);
                    if ($id === null) {
                        continue;
                    }
                    $this->delete($id, $username, 'DELETED');
                } catch (Throwable $e) {
                    $this->error($username, $e);
                }
            }
        }
    }

    /** Gebruikers die de sync kent, maar die al een tijd niet actief in LDAP staan en ook niet inloggen. */
    private function handleOrphans(): void
    {
        $config = orphanConfig($this->config);
        if ($config['action'] === 'none') {
            return;
        }
        $exclude = array_flip(array_map(mb_strtolower(...), $config['exclude_users']));
        foreach ($this->store->orphans($config['days'], $config['exclude_groups']) as $id => $username) {
            $username = (string) $username;
            $key = mb_strtolower($username);
            // Staat nu wel actief in LDAP, bijvoorbeeld bij een testrun of als bijwerken mislukte
            if (isset($exclude[$key]) || isset($this->enabledNames[$key])) {
                continue;
            }
            try {
                if ($this->store->isSuperUser($id)) {
                    $this->skip('SKIPPED_SUPER_USER', $username);
                } elseif ($config['action'] === 'delete') {
                    $this->delete($id, $username, 'ORPHAN_DELETED');
                } elseif ($this->block($username)) {
                    $this->report('disabled', 'ORPHAN_DISABLED', $username);
                }
            } catch (Throwable $e) {
                $this->error($username, $e);
            }
        }
    }
}
