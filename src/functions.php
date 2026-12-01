<?php
declare(strict_types=1);

/** Schrijft een regel naar de uitvoer (tekst op CLI, HTML in de browser). */
function out(string $msg): void
{
    echo PHP_SAPI === 'cli' ? $msg . PHP_EOL : htmlspecialchars($msg) . "<br>\n";
}

/** Eerste waarde van een LDAP attribuut of de standaardwaarde. */
function attr(array $entry, string $name, string $default = ''): string
{
    $value = $entry[strtolower($name)][0] ?? null;
    return $value === null ? $default : trim((string) $value);
}

/** AD userAccountControl bit 2 = ACCOUNTDISABLE */
function isDisabled(array $entry): bool
{
    return ((int) attr($entry, 'useraccountcontrol', '0') & 2) === 2;
}

/** Kolommen die het script zelf beheert; die mogen niet in field_map staan. */
const RESERVED_CB_COLUMNS = ['id', 'user_id', 'avatar', 'avatarapproved', 'approved', 'confirmed', 'lastupdatedate'];

/** LDAP attributen die altijd nodig zijn. */
const REQUIRED_LDAP_ATTRIBUTES = ['samaccountname', 'useraccountcontrol', 'name', 'mail'];

/**
 * Maakt van de field_map uit de config een vaste structuur.
 * Een waarde is een LDAP attribuut ('department') of een lijst met opties:
 *   attribute  LDAP attribuut (verplicht)
 *   transform  'last:N', 'first:N', 'lower' of 'upper' (een tekst of een lijst, in volgorde)
 *   replace    ['zoek' => 'vervang', ...] tekstvervanging
 *   default    waarde als het attribuut leeg of afwezig is
 *
 * @return array<string, array{attribute:string, transforms:string[], replace:array<string,string>, default:string}>
 */
function normalizeFieldMap(array $map): array
{
    $out = [];
    foreach ($map as $column => $spec) {
        if (is_string($spec)) {
            $spec = ['attribute' => $spec];
        }
        $transforms = $spec['transform'] ?? [];
        $out[(string) $column] = [
            'attribute'  => (string) ($spec['attribute'] ?? ''),
            'transforms' => is_array($transforms) ? array_values($transforms) : [(string) $transforms],
            'replace'    => (array) ($spec['replace'] ?? []),
            'default'    => (string) ($spec['default'] ?? ''),
        ];
    }
    return $out;
}

/** Is dit een geldige transformatie? */
function isValidTransform(string $transform): bool
{
    return (bool) preg_match('/^(last:[1-9][0-9]*|first:[1-9][0-9]*|lower|upper)$/', $transform);
}

/** Past een transformatie toe. */
function applyTransform(string $value, string $transform): string
{
    if (!isValidTransform($transform)) {
        throw new InvalidArgumentException("Onbekende transformatie '$transform'");
    }
    if ($transform === 'lower') {
        return mb_strtolower($value);
    }
    if ($transform === 'upper') {
        return mb_strtoupper($value);
    }
    [$kind, $n] = explode(':', $transform);
    return $kind === 'last' ? mb_substr($value, -(int) $n) : mb_substr($value, 0, (int) $n);
}

/** Waarde voor een veld uit een LDAP entry, met vervangingen en transformaties. */
function fieldValue(array $entry, array $spec): string
{
    $value = attr($entry, $spec['attribute']);
    if ($spec['replace']) {
        $value = trim(strtr($value, $spec['replace']));
    }
    foreach ($spec['transforms'] as $transform) {
        $value = applyTransform($value, $transform);
    }
    return $value === '' ? $spec['default'] : $value;
}

/**
 * Zet een LDAP entry om naar CB kolommen volgens field_map, plus de avatar.
 *
 * @param (callable(string):bool)|null $fileExists
 * @return array<string, string|int|null>
 */
function cbFields(array $entry, string $username, array $config, ?callable $fileExists = null): array
{
    $fileExists ??= 'is_file';

    $fields = [];
    foreach (normalizeFieldMap($config['field_map'] ?? []) as $column => $spec) {
        $fields[$column] = fieldValue($entry, $spec);
    }

    $avatarFile = $username . ($config['avatar_ext'] ?? '.png');
    $hasAvatar = $fileExists(rtrim($config['avatar_dir'] ?? '', '/\\') . DIRECTORY_SEPARATOR . $avatarFile);
    $fields['avatar'] = $hasAvatar ? $avatarFile : null;
    $fields['avatarapproved'] = $hasAvatar ? 1 : 0;

    return $fields;
}

/** LDAP attributen die we ophalen: de vaste plus die uit field_map (kleine letters). */
function ldapAttributes(array $config): array
{
    $attributes = REQUIRED_LDAP_ATTRIBUTES;
    foreach (normalizeFieldMap($config['field_map'] ?? []) as $spec) {
        $attributes[] = strtolower($spec['attribute']);
    }
    return array_values(array_unique($attributes));
}

/**
 * Controleert de configuratie.
 * @return string[] foutmeldingen (leeg = goed)
 */
function validateConfig(array $config): array
{
    $errors = [];
    foreach (['ldap.uri', 'ldap.user', 'ldap.password', 'db.host', 'db.user', 'db.name', 'db.prefix'] as $key) {
        [$a, $b] = explode('.', $key);
        if (!isset($config[$a][$b]) || !is_string($config[$a][$b]) || $config[$a][$b] === '') {
            $errors[] = "$key ontbreekt";
        }
    }
    if (isset($config['ldap']['uri']) && !preg_match('#^ldaps?://#i', (string) $config['ldap']['uri'])) {
        $errors[] = 'ldap.uri moet beginnen met ldap:// of ldaps://';
    }
    if (isset($config['db']['prefix']) && !preg_match('/^[A-Za-z0-9_]+_$/', (string) $config['db']['prefix'])) {
        $errors[] = 'db.prefix moet eindigen op een underscore, bv. jos_';
    }
    if (empty($config['sources']) || !is_array($config['sources'])) {
        $errors[] = 'sources is leeg';
    }
    foreach (array_merge($config['sources'] ?? [], $config['disabled_sources'] ?? []) as $n => $source) {
        if (empty($source['dn'])) {
            $errors[] = "bron $n heeft geen dn";
        }
        if (!in_array($source['type'] ?? 'o', ['o', 'c', 'g'], true)) {
            $errors[] = "bron $n heeft een ongeldig type (o, c of g)";
        }
    }
    foreach (($config['field_map'] ?? []) as $column => $spec) {
        $column = (string) $column;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            $errors[] = "field_map: ongeldige kolomnaam '$column'";
            continue;
        }
        if (in_array(strtolower($column), RESERVED_CB_COLUMNS, true)) {
            $errors[] = "field_map: kolom '$column' wordt door het script zelf beheerd";
        }
        if (!is_string($spec) && !is_array($spec)) {
            $errors[] = "field_map: '$column' moet een attribuut of een lijst met opties zijn";
            continue;
        }
        $n = normalizeFieldMap([$column => $spec])[$column];
        if ($n['attribute'] === '') {
            $errors[] = "field_map: '$column' heeft geen attribute";
        }
        foreach ($n['transforms'] as $t) {
            if (!isValidTransform($t)) {
                $errors[] = "field_map: '$column' heeft een ongeldige transform '$t' (last:N, first:N, lower, upper)";
            }
        }
        foreach ($n['replace'] as $from => $to) {
            if ($from === '' || !is_string($to)) {
                $errors[] = "field_map: '$column' heeft een ongeldige replace";
                break;
            }
        }
    }
    if (!isset($config['avatar_dir']) || !is_dir((string) $config['avatar_dir'])) {
        $errors[] = 'avatar_dir bestaat niet';
    }
    return $errors;
}

/**
 * Kolommen uit field_map die niet in de CB tabel bestaan (hoofdletterongevoelig, zoals MySQL).
 * @param string[] $existing
 * @return string[]
 */
function missingCbColumns(array $config, array $existing): array
{
    $existing = array_map('strtolower', $existing);
    return array_values(array_filter(
        array_keys(normalizeFieldMap($config['field_map'] ?? [])),
        fn(string $c) => !in_array(strtolower($c), $existing, true)
    ));
}
