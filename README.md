# Joomla-CB-LDAP-sync
 Cronjob Script to sync LDAP (Active Directory) with Joomla and Community Builder (CB).

 The script was originally based on https://samjlevy.com/mydap-v4/ which is no longer online.
 The previous version (PHP 7/8.1, Joomla 3) is available as release v1.2.0.

# What does it do?

 - Create the Joomla account (group Registered) and CB profile if it does not exist
 - Unblock existing accounts and update name and e-mail
 - Update the CB fields you configure in `field_map`
 - Block accounts that are disabled in AD (`userAccountControl` bit 2) or that are in the "disabled" OU
 - Set the CB avatar if a photo `<samaccountname>.png` exists in `images/comprofiler/`

# Requirements

 - PHP 8.2 or newer (CLI) with `ldap`, `mysqli` and `mbstring` extensions
 - Joomla 4, 5 or 6 with Community Builder 2.x
 - MySQL / MariaDB
 - Joomla LDAP authentication plugin for logging in (new accounts get a random password, see issue #1)

# Setup

1. Copy `config.sample.php` to `config.php` and fill in:
   - `ldap`: URI (`ldaps://server:636`), service account and password, optional CA certificate
   - `sources`: DN(s) of the OU (`o`), container (`c`) or group (`g`) with the users
   - `disabled_sources`: OU(s) whose users must be blocked in Joomla
   - `db`: database connection and the full table prefix **including** underscore (`jos_`, see `$dbprefix` in Joomla's `configuration.php`). Note: the old script added the underscore itself.
   - `joomla.default_group`: group for new users (2 = Registered)
   - `field_map`: LDAP attribute to CB column mapping, see Fields
   - `avatar_dir`: full path to the `images/comprofiler/` folder of the site
2. Passwords can also be given with the environment variables `LDAP_PASSWORD` and `DB_PASSWORD`.
3. Keep `config.php` outside the web root, or block web access to it.
4. Check the configuration: `php sync.php --check-config` (also checks that the CB columns exist)
   Show what would happen without writing anything: `php sync.php --dry-run`
   Run: `php sync.php` (or `php sync.php /path/to/config.php`).
5. Cron, for example every night: `0 3 * * * php /opt/ldap-sync/sync.php >> /var/log/ldap-sync.log 2>&1`

 Exit code: 0 = ok, 1 = fatal error (no connection, configuration), 2 = one or more users failed.

# Structure

 - `sync.php` command line entry point (options, config check, lock file)
 - `src/Sync.php` the sync logic (works with the `UserDirectory` and `UserStore` interfaces)
 - `src/Ldap.php` LDAP access, `src/JoomlaDb.php` Joomla / CB database access
 - `src/functions.php` helpers (field mapping, config validation)

A lock file in the system temp folder prevents two runs at the same time.

# Tests

 - Unit tests (no LDAP or database needed): `composer install && composer test`
 - Integration tests against MariaDB with the Joomla 6 users schema and a minimal CB `comprofiler` table:
   `docker compose -f docker-compose.test.yml up -d && composer test:integration`
   Without a database these tests are skipped. Connection settings can be overridden with `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER`, `TEST_DB_PASSWORD` and `TEST_DB_NAME`.
 - Not covered: the real LDAP calls and a real Joomla 6 + Community Builder installation. Test those with `--dry-run` on a test site first. `tests/fixtures/schema.sql` is a minimal CB table; compare it with your own `comprofiler` table.

# Fields (field_map)

 Which LDAP attribute goes into which Community Builder column is set in `config.php` under `field_map`:

 ```php
 'field_map' => [
     'cb_afdeling'        => 'department',
     'cb_telnrkort'       => ['attribute' => 'telephonenumber', 'transform' => 'last:3'],
     'cb_functiebenaming' => ['attribute' => 'title', 'replace' => ['medewerker ' => 'Mdw. ', ' medewerker' => '']],
 ],
 ```

 - Key: column in the CB table (`#__comprofiler`). Custom CB fields (`cb_*`) must exist on your site; `--check-config` and every run check this before anything is written.
 - Value: an LDAP attribute, or a list with options:
   - `attribute`: the LDAP attribute (required)
   - `transform`: `last:N`, `first:N`, `lower` or `upper`; a single value or a list, applied in order
   - `replace`: `['search' => 'replacement']`, applied first, then trimmed
   - `default`: value if the attribute is empty or missing
 - The list of LDAP attributes to retrieve follows from `field_map`.
 - Always set by the script (not in `field_map`): Joomla name (LDAP `name`), e-mail (`mail`), CB avatar and `lastupdatedate`.
 - `config.sample.php` contains the fields the old script used. Remove what you do not have and add your own.

# Direct database access vs Joomla API

 The script writes directly to the `users`, `user_usergroup_map` and `comprofiler` tables, using prepared statements. This is simple and fast for a cronjob, but bypasses Joomla events (user plugins, actionlog). An alternative is a Joomla console command (CLI plugin, `php cli/joomla.php`) using `Joomla\CMS\User\User` and CB's API, which keeps Joomla in charge of the schema. Consider that if the schema changes in a future Joomla version.

# Changes compared to the old script

 - PHP 8: removed `ldap_control_paged_result*` (now LDAP controls), `utf8_decode` (now utf8mb4) and `${}` interpolation
 - All SQL uses prepared statements; credentials and paths in `config.php`
 - Joomla 4+ users table (`lastvisitDate` NULL, `requireReset`, `authProvider`, ...)
 - `Custom-data` attribute is now read (`ldap_get_entries` returns lower case keys; the old script never found it)
 - New users get a random bcrypt password instead of an empty one (issue #1)
 - Fixed title shortening (`str_replace` worked on an array)

# Why on GitHub
Purpose is to help others and improving the script with others.
