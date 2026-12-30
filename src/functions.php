<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use InvalidArgumentException;
use RuntimeException;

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
 *   steps      bewerkingen in volgorde, na replace en transform (zie stepError); zo levert de plugin ze aan
 *   default    waarde als het attribuut leeg of afwezig is
 *
 * @return array<string, array{attribute:string, transforms:string[], replace:array<string,string>, steps:list<array>, default:string}>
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
            'steps'      => array_values((array) ($spec['steps'] ?? [])),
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
        throw new InvalidArgumentException(msg('TRANSFORM_UNKNOWN', $transform));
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

/** Regex zoals de gebruiker hem invult, zonder scheidingstekens; \x01 komt daar nooit in voor. */
function regexPattern(string $pattern): string
{
    return "\x01$pattern\x01u";
}

/**
 * Controleert een bewerking: ['action' => ..., en dan 'search' + 'replacement' (replace, regex) of 'count' (first, last)].
 * @return string foutmelding (leeg = goed)
 */
function stepError(array $step): string
{
    $action = $step['action'] ?? '';
    $search = (string) ($step['search'] ?? '');
    return match ($action) {
        'upper', 'lower' => '',
        'first', 'last'  => (int) ($step['count'] ?? 0) >= 1 ? '' : msg('STEP_COUNT'),
        'replace'        => $search !== '' ? '' : msg('STEP_SEARCH'),
        'regex'          => $search !== '' && @preg_match(regexPattern($search), '') !== false ? '' : msg('STEP_REGEX', $search),
        default          => msg('STEP_UNKNOWN', $action),
    };
}

/** Voert een bewerking uit. */
function applyStep(string $value, array $step): string
{
    $error = stepError($step);
    if ($error !== '') {
        throw new InvalidArgumentException($error);
    }
    $replacement = (string) ($step['replacement'] ?? '');
    return match ($step['action']) {
        'upper'         => mb_strtoupper($value),
        'lower'         => mb_strtolower($value),
        'first', 'last' => applyTransform($value, $step['action'] . ':' . (int) $step['count']),
        'replace'       => trim(str_replace($step['search'], $replacement, $value)),
        'regex'         => trim(preg_replace(regexPattern($step['search']), $replacement, $value)
            ?? throw new RuntimeException(msg('REGEX_FAILED', preg_last_error_msg()))),
    };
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
    foreach ($spec['steps'] as $step) {
        $value = applyStep($value, $step);
    }
    return $value === '' ? $spec['default'] : $value;
}

/**
 * Zet een LDAP entry om naar CB kolommen volgens field_map.
 *
 * @return array<string, string>
 */
function cbFields(array $entry, array $config): array
{
    $fields = [];
    foreach (normalizeFieldMap($config['field_map'] ?? []) as $column => $spec) {
        $fields[$column] = fieldValue($entry, $spec);
    }
    return $fields;
}

/** Waar de avatar vandaan komt: 'none' (niet aanpassen), 'file' (<gebruikersnaam><avatar_ext> in avatar_dir) of 'ldap'. */
function avatarMode(array $config): string
{
    return (string) ($config['avatar_mode'] ?? 'file');
}

/**
 * Afmetingen die Community Builder bij een upload gebruikt: eerst de instelling van het veld avatar
 * (niet opgeslagen = 160 x 160 en 80 x 80), en als die leeg is de algemene CB configuratie.
 *
 * @param string $fieldParams  JSON uit comprofiler_fields
 * @param string $configParams JSON uit comprofiler_plugin (cb.core)
 * @return array{large: array{int, int}, thumb: array{int, int}} maximale breedte en hoogte
 */
function avatarSizes(string $fieldParams, string $configParams): array
{
    $field  = json_decode($fieldParams, true);
    $config = json_decode($configParams, true);
    $size = function (string $name, int $default) use ($field, $config): int {
        $value = $field[$name] ?? $default;
        if ($value === '') {
            $value = $config[$name] ?? $default;
        }
        return (int) $value > 0 ? (int) $value : $default;
    };
    return [
        'large' => [$size('avatarWidth', 160), $size('avatarHeight', 160)],
        'thumb' => [$size('thumbWidth', 80), $size('thumbHeight', 80)],
    ];
}

/** LDAP attribuut met de foto, voor avatar_mode 'ldap'. */
function avatarAttribute(array $config): string
{
    return (string) ($config['avatar_attribute'] ?? '') ?: 'thumbnailPhoto';
}

/**
 * Wat er gebeurt met gebruikers die niet meer actief in LDAP staan en niet meer inloggen.
 * @return array{action: string, days: int, exclude_groups: int[], exclude_users: string[]}
 */
function orphanConfig(array $config): array
{
    $orphans = (array) ($config['orphans'] ?? []);
    return [
        'action'         => (string) ($orphans['action'] ?? 'none'),
        'days'           => (int) ($orphans['days'] ?? 0),
        'exclude_groups' => array_map('intval', array_values((array) ($orphans['exclude_groups'] ?? []))),
        'exclude_users'  => array_map('strval', array_values((array) ($orphans['exclude_users'] ?? []))),
    ];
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
 * @param bool $withDb false als Joomla de databaseverbinding levert (plugin)
 * @return string[] foutmeldingen (leeg = goed)
 */
function validateConfig(array $config, bool $withDb = true): array
{
    $errors = [];
    $required = ['ldap.uri', 'ldap.user', 'ldap.password'];
    if ($withDb) {
        array_push($required, 'db.host', 'db.user', 'db.name', 'db.prefix');
    }
    foreach ($required as $key) {
        [$a, $b] = explode('.', $key);
        if (!isset($config[$a][$b]) || !is_string($config[$a][$b]) || $config[$a][$b] === '') {
            $errors[] = msg('CFG_MISSING', $key);
        }
    }
    if (isset($config['ldap']['uri']) && !preg_match('#^ldaps?://#i', (string) $config['ldap']['uri'])) {
        $errors[] = msg('CFG_URI');
    }
    if (isset($config['db']['prefix']) && !preg_match('/^[A-Za-z0-9_]+_$/', (string) $config['db']['prefix'])) {
        $errors[] = msg('CFG_PREFIX');
    }
    if (empty($config['sources']) || !is_array($config['sources'])) {
        $errors[] = msg('CFG_NO_SOURCES');
    }
    foreach (array_merge($config['sources'] ?? [], $config['disabled_sources'] ?? [], $config['deleted_sources'] ?? []) as $n => $source) {
        if (empty($source['dn'])) {
            $errors[] = msg('CFG_SOURCE_DN', $n);
        }
        if (!in_array($source['type'] ?? 'o', ['o', 'c', 'g'], true)) {
            $errors[] = msg('CFG_SOURCE_TYPE', $n);
        }
    }
    foreach (($config['field_map'] ?? []) as $column => $spec) {
        $column = (string) $column;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            $errors[] = msg('CFG_COLUMN_NAME', $column);
            continue;
        }
        if (in_array(strtolower($column), RESERVED_CB_COLUMNS, true)) {
            $errors[] = msg('CFG_RESERVED', $column);
        }
        if (!is_string($spec) && !is_array($spec)) {
            $errors[] = msg('CFG_SPEC', $column);
            continue;
        }
        $n = normalizeFieldMap([$column => $spec])[$column];
        if ($n['attribute'] === '') {
            $errors[] = msg('CFG_NO_ATTRIBUTE', $column);
        }
        foreach ($n['transforms'] as $t) {
            if (!isValidTransform($t)) {
                $errors[] = msg('CFG_TRANSFORM', $column, $t);
            }
        }
        foreach ($n['steps'] as $i => $step) {
            $error = is_array($step) ? stepError($step) : msg('STEP_INVALID');
            if ($error !== '') {
                $errors[] = msg('CFG_STEP', $column, $i + 1, $error);
            }
        }
        foreach ($n['replace'] as $from => $to) {
            if ($from === '' || !is_string($to)) {
                $errors[] = msg('CFG_REPLACE', $column);
                break;
            }
        }
    }
    $orphans = orphanConfig($config);
    if (!in_array($orphans['action'], ['none', 'disable', 'delete'], true)) {
        $errors[] = msg('CFG_ORPHANS', $orphans['action']);
    } elseif ($orphans['action'] !== 'none' && $orphans['days'] < 1) {
        $errors[] = msg('CFG_ORPHAN_DAYS');
    }
    $avatarMode = avatarMode($config);
    if (!in_array($avatarMode, ['none', 'file', 'ldap'], true)) {
        $errors[] = msg('CFG_AVATAR_MODE', $avatarMode);
    } elseif ($avatarMode !== 'none' && !is_dir((string) ($config['avatar_dir'] ?? ''))) {
        $errors[] = msg('CFG_AVATAR_DIR');
    } elseif ($avatarMode === 'ldap' && !is_writable((string) $config['avatar_dir'])) {
        $errors[] = msg('CFG_AVATAR_DIR_WRITE');
    }
    if ($avatarMode === 'ldap' && !extension_loaded('gd')) {
        $errors[] = msg('CFG_AVATAR_GD');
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
