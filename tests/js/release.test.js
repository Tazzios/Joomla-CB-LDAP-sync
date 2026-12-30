'use strict';

// Run with: node --test tests/js/*.test.js
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { addUpdate, addChangelog, changelogEntry, releaseChangelog, releaseNotes, setManifestVersion } =
  require('../../tools/release.js');

const ROOT = path.join(__dirname, '../..');
const LOG = '# Changelog\n\n## [Unreleased]\n\n### Added\n- a\n\n## [2.0.0] - 2026-12-01\n\nRewrite.\n\n### Fixed\n- b\n';

test('prepare sets version and date in the manifest', () => {
  assert.equal(setManifestVersion('<version>2.0.0</version>\n<creationDate>2026-12</creationDate>', '2.1.0', '2027-01'),
    '<version>2.1.0</version>\n<creationDate>2027-01</creationDate>');
});

test('the Unreleased section becomes the release', () => {
  const out = releaseChangelog(LOG, '2.1.0', '2027-01-02');
  assert.match(out, /## \[Unreleased\]\n\n## \[2\.1\.0\] - 2027-01-02\n\n### Added\n- a\n/);
  const notes = releaseNotes(out, '2.1.0');
  assert.match(notes, /^### Added\n- a\n/);
  assert.match(notes, /plg_task_cbldapsync_2\.1\.0\.zip/);
  assert.doesNotMatch(notes, /- b/);
  assert.throws(() => releaseChangelog(out, '2.2.0', 'x'), /empty/);
});

test('a release without an Unreleased section is refused', () => {
  assert.throws(() => releaseChangelog('## [2.0.0] - x\n- b\n', '2.1.0', 'x'), /no "Unreleased"/);
});

test('the real changelog can be released', () => {
  const log = fs.readFileSync(path.join(ROOT, 'CHANGELOG.md'), 'utf8');
  assert.match(log, /^## \[Unreleased\]$/m);
  assert.match(changelogEntry(log, '2.0.0'), /<fix>\n\t\t\t<item>New users get a random bcrypt-hashed password instead of an empty one\.<\/item>/);
});

test('update-xml adds the plugin once and keeps old entries', () => {
  const first = addUpdate('<?xml version="1.0" encoding="utf-8"?>\n<updates>\n</updates>\n', '2.1.0');
  const out = addUpdate(first, '2.2.0', 'ab'.repeat(32));
  for (const v of ['2.1.0', '2.2.0']) assert.equal(out.split(`<version>${v}</version>`).length, 2);
  assert.match(out, /<element>cbldapsync<\/element>\s*<type>plugin<\/type>\s*<folder>task<\/folder>/);
  assert.match(out, /releases\/download\/v2\.2\.0\/plg_task_cbldapsync_2\.2\.0\.zip/);
  assert.match(out, /<sha256>(ab){32}<\/sha256>/);
  assert.equal(addUpdate(out, '2.2.0', 'ab'.repeat(32)), out);
});

test('the update is offered to Joomla 5.2 and newer', () => {
  const platform = addUpdate('<updates>\n</updates>\n', '2.1.0').match(/name="joomla" version="([^"]*)"/)[1];
  // Joomla matches from the start of the version
  const offered = ['4.4.9', '5.1.4', '5.2.0', '5.4.1', '6.0.0', '6.2.2'].filter((v) => new RegExp(`^${platform}`).test(v));
  assert.deepEqual(offered, ['5.2.0', '5.4.1', '6.0.0', '6.2.2']);
});

test('changelog.xml gets the changes of a version, grouped by type and without markdown', () => {
  const log = '## [2.1.0] - x\n\nIntro & text.\n\n### Added\n- `code` and **bold** (#1).\n\n### Security\n- c\n\n## [2.0.0] - x\n- old\n';
  const entry = changelogEntry(log, '2.1.0');
  assert.match(entry, /<element>cbldapsync<\/element>/);
  assert.match(entry, /<addition>\s*<item>code and bold\.<\/item>/);
  assert.match(entry, /<security>\s*<item>c<\/item>/);
  assert.match(entry, /<note>\s*<item>Intro &amp; text\.<\/item>/);
  assert.doesNotMatch(entry, />old/);
  const xml = addChangelog(addChangelog('', changelogEntry(log, '2.0.0'), '2.0.0'), entry, '2.1.0');
  assert.ok(xml.indexOf('2.1.0') < xml.indexOf('2.0.0'), 'newest first');
  assert.equal(addChangelog(xml, entry, '2.1.0'), xml);
});

test('the manifest has the update server and the changelog url', () => {
  const xml = fs.readFileSync(path.join(ROOT, 'plugin/cbldapsync.xml'), 'utf8');
  for (const file of ['updates.xml', 'changelog.xml']) {
    assert.ok(xml.includes(`>https://raw.githubusercontent.com/Tazzios/Joomla-CB-LDAP-sync/main/${file}<`), file);
  }
});
