# Changelog

## [Unreleased]

### Added
- Joomla plugin (`plugin/`, package via `php build.php`) that runs the sync as a Joomla Scheduled Task, with the settings in the admin. For Joomla 5.2+ and 6.
- Users to delete (`deleted_sources`): users in these sources are permanently deleted from Joomla and CB. Empty by default. Super Users and users that are also in an active source are never deleted.
- Orphans (`orphans`): disable or delete users that were not active in LDAP and did not log in for a number of days, with excluded groups and usernames. Off by default.
- The plugin creates, updates, disables and deletes users through the Joomla API, so other extensions are told about it and Community Builder cleans up the profile of a deleted user. Joomla refuses users without a valid, unique e-mail address; they are reported in the log, also in a test run. No welcome e-mail is sent. `sync.php` still works directly in the database.
- Plugin: field mapping with a list of the existing CB fields and transformations per field (replace text, keep first or last characters, upper or lower case, regex).
- Plugin: export and import of the field mapping as a JSON file.
- GitHub workflows for tests, releases and offering an update; the plugin gets updates through the Joomla updater.
- Tests against a real LDAP server (OpenLDAP) and in a clean Joomla 5 and 6, and of `sync.php` as a whole.
- `avatar_mode`: leave avatars alone (`none`), use a file (`file`) or the photo from LDAP (`ldap`). The small version that Community Builder shows in lists is now created too.

### Changed
- `lastupdatedate` only changes if something about the user changes, no longer on every run.
- The log starts with the settings of the run and ends with a summary with counts. Every change is listed; unchanged users are only counted.
- A test run only reports users that would really change.
- Optional: old and new values of every change in the log ("Log the changes" in the task, `--details` for `sync.php`). Off by default, because the log then contains personal data.
- The plugin writes the log in the default language of the site (English or Dutch).
- Users without a photo file keep their current avatar, such as one they uploaded themselves. Before, the sync cleared it on every run, so Community Builder showed its default photo.
- The code in `src/` now has the namespace `Tazzios\LdapSync`, so it cannot clash with other code inside Joomla. The use of `sync.php` and `config.php` is unchanged.

## [2.0.0] - 2026-12-01

Rewrite for PHP 8.2+ and Joomla 4/5/6 with Community Builder 2.x. The previous script (1.2.0 below) is available as release v1.0.0.

### Added
- `config.sample.php`: LDAP, sources, database, table prefix, default group and avatar path are now configured in `config.php` instead of in the script.
- Passwords can be set with the environment variables `LDAP_PASSWORD` and `DB_PASSWORD`.
- Optional CA certificate for `ldaps://`.
- Multiple sources (OU, container or group) for active users and for disabled users.
- Exit codes for cron: 0 = ok, 1 = fatal error, 2 = one or more users failed.
- `.gitignore` excludes `config.php`.
- CHANGELOG.md.
- `field_map` in the config: which LDAP attribute goes into which CB column, with options `transform` (`last:N`, `first:N`, `lower`, `upper`), `replace` and `default`. The CB fields and the title rule are no longer hard-coded; the LDAP attributes to retrieve follow from it.
- `--check-config` also connects to the database and checks that the CB columns exist; a run stops before writing anything if one is missing.
- `--dry-run` shows what would happen without writing to the database; `--check-config` only validates the configuration.
- Configuration is validated at startup (URI, prefix with underscore, sources, avatar folder).
- Lock file so two runs cannot overlap.
- Code split into `src/` (`Sync`, `Ldap`, `JoomlaDb`, helpers) behind `UserDirectory` and `UserStore` interfaces.
- PHPUnit unit tests (40 tests with the integration tests) and integration tests against MariaDB with the Joomla 6 schema (`docker-compose.test.yml`, `tests/fixtures/schema.sql`).
- New CB profiles also get `lastupdatedate` set on creation.

### Changed
- LDAP paging uses `ldap_search` with the `LDAP_CONTROL_PAGEDRESULTS` control (PHP 7.3+) instead of the removed `ldap_control_paged_result*` functions. Group member range retrieval is kept.
- Users of an OU or container are read in one paged search instead of one query per user.
- `ldap_connect` uses a URI only (`ldaps://server:636`), no separate port.
- Errors throw exceptions instead of `@` and `die`; an error for one user no longer stops the run.
- Database connection uses utf8mb4; `utf8_decode` is removed.
- All SQL uses mysqli prepared statements; LDAP values are no longer put into SQL strings.
- New Joomla users are inserted with the Joomla 4+ columns (`lastvisitDate` NULL, `requireReset`, `authProvider`, `activation`, `sendEmail`). The user and the group mapping are saved in one transaction.
- New CB profiles are created as approved and confirmed; `lastupdatedate` is updated.
- Disabled AD accounts are detected with the `userAccountControl` ACCOUNTDISABLE bit (`& 2`) instead of a list of values.
- The table prefix in the config includes the underscore (`jos_`), as in Joomla's `configuration.php`. The old script added the underscore itself.
- Output is plain text on the command line and HTML in a browser.
- README updated: requirements, setup, custom fields, Joomla API alternative.

### Fixed
- New users get a random bcrypt-hashed password instead of an empty one (#1).
- The `Custom-data` attribute was never read because `ldap_get_entries` returns lower case keys.
- Title shortening (`str_replace` on an array).
- Removed deprecated `${var}` string interpolation.

## [1.2.0] - 2024-01-31

### Changed
- Partial PHP 8.1 update: `utf8_decode` replaced by `mb_convert_encoding(..., 'ISO-8859-1', 'UTF-8')`.
- `ldap_control_paged_result` calls commented out (removed in PHP 8). Note: OU searches are no longer paged, so large OUs may hit the AD size limit.

## [1.1.0] - 2022-10-04

### Fixed
- Names (name, first name, middle name, last name) are SQL escaped, so names with an apostrophe (for example O'Brien) no longer break the queries.

## [1.0.0] - 2021-06-18

First version, based on mydap v4 (samjlevy.com), for PHP 7 and Joomla 3.

- Creates Joomla accounts and Community Builder profiles for users in an LDAP OU.
- Updates Joomla and CB fields from Active Directory.
- Blocks accounts that are disabled in AD or that are in the "disabled" OU.
- Sets the CB avatar if a photo exists in `images/comprofiler/`.
