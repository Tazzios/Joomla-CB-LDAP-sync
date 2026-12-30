# Joomla-CB-LDAP-sync
 Syncs LDAP (Active Directory) users with Joomla and Community Builder (CB). Use it as:

 - a **Joomla plugin** that runs as a Scheduled Task, with all settings in the Joomla admin, or
 - the **standalone script** `sync.php` for a cronjob, with its settings in `config.php`.

 Both use the same sync code. Choose one of the two for a site.

 The script was originally based on https://samjlevy.com/mydap-v4/ which is no longer online.
 The original script (PHP 7/8.1, Joomla 3) is available as release [v1.0.0](https://github.com/Tazzios/Joomla-CB-LDAP-sync/releases/tag/v1.0.0). All changes are in [CHANGELOG.md](CHANGELOG.md).

# What does it do?

 - Create the Joomla account (by default in the group Registered) and CB profile if it does not exist
 - Unblock existing accounts and update name and e-mail
 - Update the CB fields you choose, see Fields
 - Block accounts that are disabled in AD (`userAccountControl` bit 2) or that are in a "disabled" OU, container or group
 - Optionally delete the accounts and CB profiles of users in a "deleted" OU, container or group (off by default)
 - Optionally disable or delete users that are gone from LDAP and no longer log in (off by default), see Orphans
 - Optionally set the CB avatar, from a photo in `images/comprofiler/` or from LDAP (`thumbnailPhoto`), see Avatars

 A test run shows what would happen without changing anything. Start with that, preferably on a test site.

# Requirements

 | | Plugin | `sync.php` |
 |---|---|---|
 | PHP | 8.2 or newer | 8.2 or newer (CLI) |
 | PHP extensions | `ldap` | `ldap`, `mysqli` and `mbstring` |
 | Joomla | 5.2+ or 6 | 4, 5 or 6 |
 | Community Builder | 2.x | 2.x |
 | Database | MySQL / MariaDB | MySQL / MariaDB |

 - `gd` is also needed for photos from LDAP and for creating the small avatar.
 - The PHP that runs the cronjob needs the extensions too; on some hosting it differs from the PHP of the website.
 - Users log in with the LDAP authentication plugin of Joomla. New accounts get a random password (issue #1).

# Joomla plugin (Scheduled Tasks)

1. Get the package `plg_task_cbldapsync_<version>.zip` from [Releases](https://github.com/Tazzios/Joomla-CB-LDAP-sync/releases) (releases up to and including 2.0.0 do not contain the plugin), or build it yourself: `php build.php` creates `build/plg_task_cbldapsync.zip` (needs the PHP `zip` extension).
2. Install the zip via System > Install > Extensions.
3. System > Manage > Plugins: open "Task - LDAP sync with Community Builder", fill in the LDAP connection, sources and field mapping, and enable the plugin.
4. System > Manage > Scheduled Tasks > New: choose "LDAP sync with Community Builder". "Test run" is on by default: the task then only logs what would happen.
5. Run the task, check the log, then set "Test run" to No.

 New versions are offered through the Joomla updater.

## Running

 - Run the Joomla scheduler with a real cronjob (`php cli/joomla.php scheduler:run --all`), not on page visits: a sync with many users can take longer than a web request may.
 - The task is marked as failed if the configuration is wrong, LDAP is unreachable or one or more users failed.
 - Stop the old cronjob of `sync.php` before you schedule the task, so the two do not run at the same time.
 - The log is in the log folder of Joomla, by default `administrator/logs/joomla_scheduler.php`, in the default language of the site (English or Dutch). It starts with the settings of the run and ends with a summary. "Log the changes" also writes the old and new values to the log, which then contains personal data.

## Settings

 - The LDAP password is stored in the Joomla database. Leave it empty to use the environment variable `LDAP_PASSWORD`.
 - "Users to block" and "Users to delete" are, like "Active users", lists of OUs, containers or groups. "Users to delete" permanently deletes accounts. Super Users and users that are also in an active source are never deleted. Do a test run first.
 - The field mapping lists the Community Builder fields of your site. Columns that the sync manages itself are left out.
 - "Transformation" changes a value step by step: replace text, keep the first or last characters, uppercase, lowercase, or a regular expression (PCRE, without delimiters; `$1` for a group).
 - "Export / import" on the Field mapping tab copies the field mapping to another site or keeps a backup (JSON). It holds no LDAP connection or password. An import only fills the form; save to keep it.
 - The avatar is left alone by default. Add the CB field `avatar` to the field mapping to set it, see Avatars.

# Standalone script (sync.php)

1. Copy `config.sample.php` to `config.php` and fill in:
   - `ldap`: URI (`ldaps://server:636`), service account and password, optional CA certificate
   - `sources`: DN(s) of the OU (`o`), container (`c`) or group (`g`) with the active users
   - `disabled_sources`: the same for users that must be blocked in Joomla
   - `deleted_sources`: the same for users that must be permanently deleted from Joomla and CB (optional)
   - `orphans`: disable or delete users that are no longer in LDAP (optional), see Orphans
   - `db`: database connection and the full table prefix **including** underscore (`jos_`, see `$dbprefix` in Joomla's `configuration.php`). Note: the script of v1.0.0 added the underscore itself.
   - `joomla.default_group`: group for new users (2 = Registered)
   - `field_map`: LDAP attribute to CB column mapping, see Fields
   - `avatar_mode`: `none`, `file` or `ldap`, see Avatars
   - `avatar_dir`: full path to the `images/comprofiler/` folder of the site
2. Passwords can also be given with the environment variables `LDAP_PASSWORD` and `DB_PASSWORD`.
3. Keep `config.php` outside the web root, or block web access to it.
4. Check the configuration: `php sync.php --check-config` (also checks that the CB columns exist)
   Show what would happen without writing anything: `php sync.php --dry-run`
   Add `--details` to see the old and new value of every change (personal data).
   Run: `php sync.php` (or `php sync.php /path/to/config.php`).
5. Cron, for example every night: `0 3 * * * php /opt/ldap-sync/sync.php >> /var/log/ldap-sync.log 2>&1`

 Exit code: 0 = ok, 1 = fatal error (no connection, configuration), 2 = one or more users failed.

 A lock file in the system temp folder prevents two runs at the same time. The log is in Dutch.

# Fields (field_map)

 In the plugin you choose the fields on the Field mapping tab, see above. For `sync.php`, `field_map` in `config.php` sets which LDAP attribute goes into which Community Builder column:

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
 - Always set by the sync, also in the plugin (not in `field_map`): Joomla name (LDAP `name`), e-mail (`mail`) and `lastupdatedate`. That date only changes if the sync changes something for the user.
 - `config.sample.php` contains the fields the old script used. Remove what you do not have and add your own.

# Orphans

 Users that the sync knows, but that were not active in LDAP and did not log in for a number of days, can be disabled or permanently deleted. Off by default. In the plugin: "Inactive users (orphans)" on the Users tab. In `config.php`: `orphans`.

 - The sync stores per user when it last saw the account active in LDAP (`#__user_profiles`, key `cbldapsync.synced`). This starts with the first real run with a version that has this option. Users that were already gone from LDAP by then are not known, so remove those yourself.
 - For users that are disabled in LDAP or in a disabled source, the days start at the first run that sees them like that or at the last run that saw them active.
 - Never touched: Super Users, accounts that never came through the sync, users that are active in LDAP now, and the groups (direct members) and usernames you exclude.
 - Do a test run first: the log shows who would be disabled or deleted.

# Avatars

 In `config.php` you set `avatar_mode`; in the plugin you add the CB field `avatar` to the field mapping and choose where the photo comes from.

 - `none`: the sync does not touch avatars. In the plugin: no `avatar` row.
 - `file`: uses the photo `<samaccountname>` plus `avatar_ext` in `images/comprofiler/`. Default in `config.php`. Keep a copy of the photos: Community Builder can delete the file, for example when the user is deleted.
 - `ldap`: uses the photo in `avatar_attribute` (default `thumbnailPhoto`) and stores it as `ldap_<user id>_<hash>.jpg`. Needs the PHP `gd` extension and write access to the folder. If the photo is removed from LDAP, the avatar it set is removed too.
 - Community Builder uses a large photo (`<file>`) and a small one (`tn<file>`, shown in lists). You only provide the large one: the sync creates the small one if it is missing or older than the large one. This needs `gd`.
 - Photos are reduced to the sizes that are set for the `avatar` field in Community Builder (default 160 x 160 and 80 x 80). A large photo that you place yourself is not changed.
 - Users without a photo keep their current avatar. A photo that cannot be read gives a warning in the log; the rest of the profile is still updated.

# Joomla API and direct database access

 The plugin creates, updates, disables and deletes users through the Joomla API, so other extensions are told about it and Community Builder cleans up the profile of a deleted user. Only the CB fields are written directly to the `comprofiler` table. Good to know:

 - Joomla refuses users without a valid e-mail address, with an address that another user already has, or with characters like `'` and `&` in the username. They are reported as an error with the reason, also in a test run. The CB fields of an existing user are still updated. Disabling always works.
 - New users do not get a welcome e-mail from Joomla.
 - Super Users can only be changed if the task runs with the cronjob or is started by a Super User.

 The standalone script `sync.php` writes directly to the `users`, `user_usergroup_map`, `user_profiles` and `comprofiler` tables, using prepared statements. That is simple and fast, but other extensions are not told about it (user plugins, action log), and it treats group 8 as Super Users. Use the plugin if you want Joomla to stay in charge.

# Structure

 - `src/` the sync code that the plugin and `sync.php` share: `Sync.php` (the logic, using the interfaces in `Contracts.php`), `Ldap.php` (LDAP access), `Avatars.php` (photos), `functions.php` (field mapping, config validation), `Messages.php` (log texts; the plugin takes them from its language files) and `RunLog.php` (counts log lines). `JoomlaDb.php` is only for `sync.php`.
 - `sync.php` and `config.sample.php` the standalone script
 - `plugin/` the Joomla plugin; `build.php` adds the shared code from `src/` to the package
 - `tests/` the tests, see below
 - `.github/workflows/` and `tools/release.js` tests and releases on GitHub; `updates.xml` and `changelog.xml` are read by the Joomla updater

# Tests

 - Unit tests (no LDAP or database needed): `composer install && composer test`
 - JavaScript syntax and release script (Node.js 18 or newer): `node --check plugin/media/js/fieldtransfer.js` and `node --test tests/js/release.test.js`
 - Integration tests against MariaDB and OpenLDAP, including `sync.php` as a whole:
   `docker compose -f docker-compose.test.yml up -d && bash tests/ldap/start.sh && composer test:integration`
   Without a database or LDAP server these tests are skipped. Connection settings can be overridden with `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER`, `TEST_DB_PASSWORD`, `TEST_DB_NAME` and `TEST_LDAP_URI`.
   `tests/ldap/start.sh` needs the packages `slapd` and `ldap-utils` (Linux or WSL); stop the server with `bash tests/ldap/start.sh stop`.
 - The plugin in a real Joomla, with the same database and LDAP server: `bash tests/joomla/run.sh 6.2.2`
   This downloads Joomla, installs it in a temporary folder and runs the scheduled task with invented users.
 - Not covered: a real Active Directory and Community Builder itself (only its tables). Start with a test run on a test site. `tests/fixtures/schema.sql` is a minimal CB table; compare it with your own `comprofiler` table.

# Releasing

The workflow `Tests` runs all tests for every push to `main` and every pull request. The other two are started by hand on GitHub, in the Actions tab, and work on `main`.

1. `Release` with a version: sets the version in the manifest, turns "Unreleased" in `CHANGELOG.md` into the release notes, commits this to `main` with a tag, and publishes a GitHub release with the plugin zip.
2. Test that zip.
3. `Offer update to existing installs`: opens a pull request that adds the version to `updates.xml` and `changelog.xml`. After merging it, sites with the plugin see the update in Joomla.

# Why on GitHub

 Purpose is to help others and improving the script with others.
