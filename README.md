# Joomla-CB-LDAP-sync
 Cronjob Script to sync LDAP (Active Directory) with Joomla and Community Builder (CB).

 The script was originally based on https://samjlevy.com/mydap-v4/ which is no longer online.
 The previous version (PHP 7/8.1, Joomla 3) is available as release v1.2.0.

# What does it do?

 - Create the Joomla account (group Registered) and CB profile if it does not exist
 - Unblock existing accounts and update name and e-mail
 - Update the CB fields you configure in `field_map`
 - Block accounts that are disabled in AD (`userAccountControl` bit 2) or that are in the "disabled" OU
 - Optionally delete the accounts and CB profiles of users in a "deleted" OU or group (off by default)
 - Optionally set the CB avatar, from a photo in `images/comprofiler/` or from LDAP (`thumbnailPhoto`)

# Joomla plugin (Scheduled Tasks)

 The sync is also available as a Joomla plugin (Joomla 5.2+ or 6, PHP 8.2+ with the `ldap` extension). Settings are in the Joomla admin, so `config.php` is not needed; Joomla provides the schedule, log and database connection.

1. Build the package: `php build.php` creates `build/plg_task_cbldapsync.zip` (needs the PHP `zip` extension).
2. Install the zip via System > Install > Extensions.
3. System > Manage > Plugins: open "Task - LDAP sync with Community Builder", fill in the LDAP connection, sources and field mapping, and enable the plugin.
4. System > Manage > Scheduled Tasks > New: choose "LDAP sync with Community Builder". "Test run" is on by default: the task then only logs what would happen.
5. Run the task, check the log, then set "Test run" to No. "Log the changes" also writes the old and new values to the log, which then contains personal data.

 - The LDAP password is stored in the Joomla database. Leave it empty to use the environment variable `LDAP_PASSWORD`.
 - Run the Joomla scheduler with a real cronjob (`php cli/joomla.php scheduler:run --all`), not on page visits: a sync with many users can take longer than a web request may.
 - The task is marked as failed if the configuration is wrong, LDAP is unreachable or one or more users failed.
 - Stop the old cronjob of `sync.php` before you schedule the task, so the two do not run at the same time.
 - The field mapping lists the Community Builder fields of your site. Columns that the sync manages itself are left out.
 - "Export / import" on the Field mapping tab copies the field mapping to another site or keeps a backup (JSON). It holds no LDAP connection or password. An import only fills the form; save to keep it.
 - "Transformation" changes a value step by step: replace text, keep the first or last characters, uppercase, lowercase, or a regular expression (PCRE, without delimiters; `$1` for a group). In `config.php` these are called `transform` and `replace`, see Fields.
 - "Users to delete" permanently deletes accounts through Joomla, so Community Builder and other extensions can clean up. Super Users and users that are also in an active source are never deleted. Do a test run first. (The standalone script deletes directly from the user, group and CB tables, and treats group 8 as Super Users.)
 - "Inactive users (orphans)" on the Users tab disables or deletes users that are gone from LDAP, see Orphans.
 - The avatar is left alone by default. Add the CB field `avatar` to the field mapping to set it, with LDAP or a file as the source, see Avatars.

 The rest of this page is about the standalone cron script, which keeps working.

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
   - `deleted_sources`: OU(s) whose users must be permanently deleted from Joomla and CB (optional)
   - `orphans`: disable or delete users that are no longer in LDAP (optional), see Orphans
   - `db`: database connection and the full table prefix **including** underscore (`jos_`, see `$dbprefix` in Joomla's `configuration.php`). Note: the old script added the underscore itself.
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

# Structure

 - `sync.php` command line entry point (options, config check, lock file)
 - `src/Messages.php` the log texts (the plugin takes them from its language files), `src/RunLog.php` passes on and counts log lines
 - `src/Sync.php` the sync logic (works with the `UserDirectory` and `UserStore` interfaces)
 - `src/Ldap.php` LDAP access, `src/JoomlaDb.php` Joomla / CB database access
 - `src/functions.php` helpers (field mapping, config validation)
 - `plugin/` the Joomla plugin; `build.php` adds the shared code from `src/` to the package

A lock file in the system temp folder prevents two runs at the same time.

# Tests

 - Unit tests (no LDAP or database needed): `composer install && composer test`
 - Integration tests against MariaDB and OpenLDAP, including `sync.php` as a whole:
   `docker compose -f docker-compose.test.yml up -d && bash tests/ldap/start.sh && composer test:integration`
   Without a database or LDAP server these tests are skipped. Connection settings can be overridden with `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_USER`, `TEST_DB_PASSWORD`, `TEST_DB_NAME` and `TEST_LDAP_URI`.
   `tests/ldap/start.sh` needs the packages `slapd` and `ldap-utils` (Linux or WSL); stop the server with `bash tests/ldap/start.sh stop`.
 - The plugin in a real Joomla, with the same database and LDAP server: `bash tests/joomla/run.sh 6.2.2`
   This downloads Joomla, installs it in a temporary folder and runs the scheduled task with invented users.
 - Not covered: a real Active Directory and Community Builder itself (only its tables). Start with a test run on a test site. `tests/fixtures/schema.sql` is a minimal CB table; compare it with your own `comprofiler` table.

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
 - Always set by the script (not in `field_map`): Joomla name (LDAP `name`), e-mail (`mail`) and `lastupdatedate`. That date only changes if the sync changes something for the user.
 - `config.sample.php` contains the fields the old script used. Remove what you do not have and add your own.

# Orphans

 Users that the sync knows, but that were not active in LDAP and did not log in for a number of days, can be disabled or permanently deleted. Off by default.

 - The sync stores per user when it last saw the account active in LDAP (`#__user_profiles`, key `cbldapsync.synced`). This starts with the first real run of this version. Users that were already gone from LDAP by then are not known, so remove those yourself.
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

# Direct database access vs Joomla API

 The plugin creates, updates, disables and deletes users through the Joomla API, so other extensions are told about it and Community Builder cleans up the profile of a deleted user. Only the CB fields are written directly to the `comprofiler` table. Good to know:

 - Joomla refuses users without a valid e-mail address, with an address that another user already has, or with characters like `'` and `&` in the username. They are reported as an error with the reason, also in a test run. The CB fields of an existing user are still updated. Disabling always works.
 - New users do not get a welcome e-mail from Joomla.
 - Super Users can only be changed if the task runs with the cronjob or is started by a Super User.

 The standalone script `sync.php` writes directly to the `users`, `user_usergroup_map` and `comprofiler` tables, using prepared statements. This is simple and fast for a cronjob, but bypasses Joomla events (user plugins, actionlog). An alternative is a Joomla console command (CLI plugin, `php cli/joomla.php`) using `Joomla\CMS\User\User` and CB's API, which keeps Joomla in charge of the schema. Consider that if the schema changes in a future Joomla version.

# Changes compared to the old script

 - PHP 8: removed `ldap_control_paged_result*` (now LDAP controls), `utf8_decode` (now utf8mb4) and `${}` interpolation
 - All SQL uses prepared statements; credentials and paths in `config.php`
 - Joomla 4+ users table (`lastvisitDate` NULL, `requireReset`, `authProvider`, ...)
 - `Custom-data` attribute is now read (`ldap_get_entries` returns lower case keys; the old script never found it)
 - New users get a random bcrypt password instead of an empty one (issue #1)
 - Fixed title shortening (`str_replace` worked on an array)

# Why on GitHub
Purpose is to help others and improving the script with others.

# Releasing

The workflows are started by hand on GitHub, in the Actions tab. `Tests` also runs for every push to `main` and every pull request.

1. `Release` with a version: sets the version in the manifest, turns "Unreleased" in `CHANGELOG.md` into the release notes, commits this to `main` with a tag, and publishes a GitHub release with the plugin zip.
2. Test that zip.
3. `Offer update to existing installs`: opens a pull request that adds the version to `updates.xml` and `changelog.xml`. After merging it, sites with the plugin see the update in Joomla.
