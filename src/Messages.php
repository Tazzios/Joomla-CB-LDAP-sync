<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use Closure;

/**
 * Teksten voor het log. Het losse script gebruikt de Nederlandse teksten hieronder; de plugin zet $translator,
 * zodat dezelfde sleutels uit de taalbestanden van Joomla komen (PLG_TASK_CBLDAPSYNC_LOG_<sleutel>).
 */
final class Messages
{
    /** @var (Closure(string):?string)|null geeft de vertaling van een sleutel, of null als die er niet is */
    public static ?Closure $translator = null;

    public const TEXTS = [
        'MODE_REAL' => 'Echte run: wijzigingen worden opgeslagen',
        'MODE_DRY' => 'Testrun: er wordt niets gewijzigd',
        'SOURCES_ACTIVE' => 'Actieve gebruikers: %s',
        'SOURCES_DISABLED' => 'Te blokkeren gebruikers: %s',
        'SOURCES_DELETED' => 'Te verwijderen gebruikers: %s',
        'ORPHANS_NONE' => 'Inactieve gebruikers: niets doen',
        'ORPHANS_DISABLE' => 'Inactieve gebruikers: uitschakelen na %d dagen (uitgesloten: %d groepen, %d gebruikers)',
        'ORPHANS_DELETE' => 'Inactieve gebruikers: definitief verwijderen na %d dagen (uitgesloten: %d groepen, %d gebruikers)',
        'FIELDS' => 'Velden: %s',
        'AVATAR_FILE' => 'Avatar: uit een bestand op de site',
        'AVATAR_LDAP' => 'Avatar: uit LDAP (%s)',
        'AVATAR_DRY' => 'Avatars worden in een testrun niet gecontroleerd',
        'ADDED' => '%s toegevoegd (id %d)',
        'ADDED_DRY' => '%s zou worden toegevoegd',
        'UPDATED' => '%s bijgewerkt',
        'UPDATED_DRY' => '%s zou worden bijgewerkt',
        'DISABLED' => '%s uitgeschakeld',
        'DISABLED_DRY' => '%s zou worden uitgeschakeld',
        'DELETED' => '%s verwijderd (id %d)',
        'DELETED_DRY' => '%s zou worden verwijderd',
        'ORPHAN_DISABLED' => '%s uitgeschakeld (inactief)',
        'ORPHAN_DISABLED_DRY' => '%s zou worden uitgeschakeld (inactief)',
        'ORPHAN_DELETED' => '%s verwijderd (inactief, id %d)',
        'ORPHAN_DELETED_DRY' => '%s zou worden verwijderd (inactief)',
        'CHANGE' => '%s, %s: %s → %s',
        'FIELD_NAME' => 'naam',
        'FIELD_EMAIL' => 'e-mail',
        'FIELD_BLOCK' => 'account',
        'STATE_ACTIVE' => 'actief',
        'STATE_BLOCKED' => 'geblokkeerd',
        'EMPTY' => '(leeg)',
        'SKIPPED_NO_NAME' => 'Overgeslagen: geen sAMAccountName (%s)',
        'SKIPPED_ACTIVE' => '%s niet verwijderd: staat ook bij de actieve gebruikers',
        'SKIPPED_SUPER_USER' => '%s overgeslagen: Super User',
        'USER_ERROR' => 'FOUT bij %s: %s',
        'ERROR' => 'FOUT: %s',
        'AVATAR_WARNING' => 'Waarschuwing: avatar van %s overgeslagen: %s',
        'SUMMARY' => 'Klaar. Toegevoegd: %d, bijgewerkt: %d, ongewijzigd: %d, uitgeschakeld: %d, verwijderd: %d, overgeslagen: %d, waarschuwingen: %d, fouten: %d',
        'SUMMARY_DRY' => 'Testrun klaar, er is niets gewijzigd. Een echte run zou dit doen. Toevoegen: %d, bijwerken: %d, ongewijzigd: %d, uitschakelen: %d, verwijderen: %d, overslaan: %d, waarschuwingen: %d, fouten: %d',
        'SUMMARY_ABORTED' => 'Afgebroken. Tot dan toe toegevoegd: %d, bijgewerkt: %d, ongewijzigd: %d, uitgeschakeld: %d, verwijderd: %d, overgeslagen: %d, waarschuwingen: %d, fouten: %d',
        'NO_USERS' => 'Geen gebruikers gevonden, controleer de bronnen en het type (o, c of g)',
        'MISSING_COLUMNS' => 'Kolommen uit field_map bestaan niet in de CB tabel: %s',
        'LDAP_MISSING' => 'De PHP extensie ldap ontbreekt',
        'SETTINGS_ERROR' => 'FOUT: instellingen van de plugin: %s',
        'LDAP_URI_INVALID' => 'Ongeldige LDAP URI: %s',
        'LDAP_BIND' => 'LDAP bind mislukt: %s',
        'LDAP_SEARCH' => 'LDAP zoeken in %s mislukt: %s',
        'LDAP_GROUP' => 'LDAP groep %s lezen mislukt: %s',
        'LDAP_READ' => 'Waarschuwing: kan %s niet lezen: %s',
        'LDAP_TYPE' => "Ongeldig type '%s', gebruik o, c of g",
        'SUPER_USER' => 'Super User wordt niet verwijderd',
        'USER_NOT_FOUND' => 'gebruiker %d niet gevonden',
        'SAVE_REFUSED' => 'geweigerd door Joomla: %s',
        'DELETE_REFUSED' => 'Joomla of een andere extensie weigerde het verwijderen',
        'COLUMN_NAME' => 'Ongeldige kolomnaam %s',
        'TABLE_PREFIX' => 'Ongeldige tabelprefix',
        'PHOTO_UNREADABLE' => 'foto kan niet worden gelezen',
        'PHOTO_INVALID' => 'foto is geen geldige afbeelding',
        'PHOTO_TOO_LARGE' => 'foto is te groot (%d x %d)',
        'FILE_WRITE' => 'kan %s niet schrijven',
        'TRANSFORM_UNKNOWN' => "Onbekende transformatie '%s'",
        'STEP_COUNT' => 'het aantal tekens moet minimaal 1 zijn',
        'STEP_SEARCH' => 'de zoektekst is leeg',
        'STEP_REGEX' => "ongeldige regex '%s'",
        'STEP_UNKNOWN' => "onbekende bewerking '%s'",
        'STEP_INVALID' => 'ongeldige bewerking',
        'REGEX_FAILED' => 'regex mislukt: %s',
        'CFG_MISSING' => '%s ontbreekt',
        'CFG_URI' => 'ldap.uri moet beginnen met ldap:// of ldaps://',
        'CFG_PREFIX' => 'db.prefix moet eindigen op een underscore, bv. jos_',
        'CFG_NO_SOURCES' => 'sources is leeg',
        'CFG_SOURCE_DN' => 'bron %s heeft geen dn',
        'CFG_SOURCE_TYPE' => 'bron %s heeft een ongeldig type (o, c of g)',
        'CFG_COLUMN_NAME' => "field_map: ongeldige kolomnaam '%s'",
        'CFG_RESERVED' => "field_map: kolom '%s' wordt door het script zelf beheerd",
        'CFG_SPEC' => "field_map: '%s' moet een attribuut of een lijst met opties zijn",
        'CFG_NO_ATTRIBUTE' => "field_map: '%s' heeft geen attribute",
        'CFG_TRANSFORM' => "field_map: '%s' heeft een ongeldige transform '%s' (last:N, first:N, lower, upper)",
        'CFG_STEP' => "field_map: '%s' bewerking %d: %s",
        'CFG_REPLACE' => "field_map: '%s' heeft een ongeldige replace",
        'CFG_DUPLICATE' => "CB veld '%s' staat dubbel in de veldkoppeling",
        'CFG_USER_PARAMS' => 'de parameters voor nieuwe gebruikers zijn geen geldige JSON',
        'CFG_ORPHANS' => "ongeldige orphans.action '%s' (none, disable of delete)",
        'CFG_ORPHAN_DAYS' => 'orphans.days (aantal dagen voor inactieve gebruikers) moet minimaal 1 zijn',
        'CFG_AVATAR_MODE' => "ongeldige avatar_mode '%s' (none, file of ldap)",
        'CFG_AVATAR_DIR' => 'avatar_dir bestaat niet',
        'CFG_AVATAR_DIR_WRITE' => 'avatar_dir is niet schrijfbaar',
        'CFG_AVATAR_GD' => "avatar_mode 'ldap' vereist de PHP extensie gd",
    ];
}

/** Tekst bij een sleutel uit Messages::TEXTS, ingevuld met sprintf. */
function msg(string $key, string|int ...$args): string
{
    $text = Messages::$translator ? (Messages::$translator)($key) : null;
    return vsprintf($text ?? Messages::TEXTS[$key], $args);
}
