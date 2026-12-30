#!/usr/bin/env node
'use strict';

/*
 * Release helper for the plugin plg_task_cbldapsync. The zip itself is made by build.php.
 *
 *   node tools/release.js prepare 2.1.0
 *       Sets the version and creation date in the plugin manifest and turns the
 *       "Unreleased" section of CHANGELOG.md into "[2.1.0] - <date>".
 *
 *   node tools/release.js notes 2.1.0
 *       Prints the release notes for 2.1.0 (its section of CHANGELOG.md).
 *
 *   node tools/release.js update-xml 2.1.0 [--sha256 <hash>]
 *       Offers 2.1.0 to existing installs: adds it to updates.xml, and adds its
 *       changes (from CHANGELOG.md) to changelog.xml, which Joomla shows behind the
 *       Changelog button in the update list. Do this only after the GitHub release exists.
 *
 * Needs Node.js 18 or newer, no npm packages.
 */

const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..');
const REPO = 'Tazzios/Joomla-CB-LDAP-sync';
const ELEMENT = 'cbldapsync';
const MANIFEST = 'plugin/cbldapsync.xml';
const CHANGELOG = 'CHANGELOG.md';
const CHANGELOG_URL = `https://raw.githubusercontent.com/${REPO}/main/changelog.xml`;
// Joomla versions that are offered the update (regular expression on the Joomla version).
const TARGET_PLATFORM = '(5\\.[2-9]|6\\.).*';

const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');
const write = (file, text) => fs.writeFileSync(path.join(ROOT, file), text);

function checkVersion(version) {
  if (!/^\d+\.\d+\.\d+$/.test(version || '')) {
    throw new Error(`"${version}" is not a version like 2.1.0`);
  }
  return version;
}

const packageZipName = (version) => `plg_task_${ELEMENT}_${version}.zip`;
const downloadUrl = (version) =>
  `https://github.com/${REPO}/releases/download/v${version}/${packageZipName(version)}`;

/* ---------- prepare ---------- */

function setManifestVersion(xml, version, date) {
  return xml
    .replace(/<version>[^<]*<\/version>/, `<version>${version}</version>`)
    .replace(/<creationDate>[^<]*<\/creationDate>/, `<creationDate>${date}</creationDate>`);
}

// Turns "## [Unreleased]" into "## [<version>] - <date>", with a new empty Unreleased
// section above it. Fails when the section is missing or empty, so a release always has notes.
function releaseChangelog(text, version, date) {
  const lines = text.split(/\r?\n/);
  const i = lines.findIndex((l) => /^## \[unreleased\]\s*$/i.test(l));
  if (i === -1) throw new Error('CHANGELOG.md has no "Unreleased" section');
  if (!sectionLines(lines, i).some((l) => /^- /.test(l))) throw new Error('the Unreleased section of CHANGELOG.md is empty');
  lines.splice(i, 1, '## [Unreleased]', '', `## [${version}] - ${date}`);
  return lines.join('\n');
}

// Lines below heading i, up to the next version heading.
function sectionLines(lines, i) {
  const end = lines.findIndex((l, j) => j > i && /^## /.test(l));
  return lines.slice(i + 1, end === -1 ? undefined : end);
}

function prepare(version, now = new Date()) {
  checkVersion(version);
  const date = now.toISOString().slice(0, 10);
  write(MANIFEST, setManifestVersion(read(MANIFEST), version, date.slice(0, 7)));
  write(CHANGELOG, releaseChangelog(read(CHANGELOG), version, date));
  console.log(`Version ${version} (${date}) set in ${MANIFEST} and ${CHANGELOG}`);
}

/* ---------- notes ---------- */

// The lines of the CHANGELOG.md section for this version, trimmed.
function sectionBody(text, version) {
  const lines = text.split(/\r?\n/);
  const i = lines.findIndex((l) => l.startsWith(`## [${version}]`));
  if (i === -1) throw new Error(`CHANGELOG.md has no section for ${version}`);
  const body = sectionLines(lines, i).map((l) => l.replace(/\s+$/, ''));
  while (body.length && !body[body.length - 1]) body.pop();
  while (body.length && !body[0]) body.shift();
  return body;
}

function releaseNotes(text, version) {
  const body = sectionBody(text, version);
  return [
    ...body,
    '',
    '### Installation',
    `Install **${packageZipName(version)}** via System, Install, Extensions. It updates an existing installation of the plugin. For the standalone script, use the source code.`,
    '',
  ].join('\n');
}

/* ---------- update-xml ---------- */

// Who gets the update: installs of the task plugin.
const UPDATE_TARGETS = [
  { name: 'Task - LDAP sync with Community Builder', element: ELEMENT, type: 'plugin', folder: 'task' },
];

function updateEntry(target, version, sha256) {
  return [
    '\t<update>',
    `\t\t<name>${target.name}</name>`,
    '\t\t<description></description>',
    `\t\t<element>${target.element}</element>`,
    `\t\t<type>${target.type}</type>`,
    ...(target.folder ? [`\t\t<folder>${target.folder}</folder>`] : []),
    '\t\t<client>0</client>',
    `\t\t<version>${version}</version>`,
    `\t\t<infourl title="Release notes">https://github.com/${REPO}/releases/tag/v${version}</infourl>`,
    // Joomla 4+ shows a Changelog button in the update list from this, also on
    // sites whose installed version has no <changelogurl> in its manifest yet.
    `\t\t<changelogurl>${CHANGELOG_URL}</changelogurl>`,
    '\t\t<downloads>',
    `\t\t\t<downloadurl type="full" format="zip">${downloadUrl(version)}</downloadurl>`,
    '\t\t</downloads>',
    ...(sha256 ? [`\t\t<sha256>${sha256}</sha256>`] : []),
    '\t\t<tags>',
    '\t\t\t<tag>stable</tag>',
    '\t\t</tags>',
    '\t\t<maintainer>Tazzios</maintainer>',
    `\t\t<maintainerurl>https://github.com/Tazzios/</maintainerurl>`,
    `\t\t<targetplatform name="joomla" version="${TARGET_PLATFORM}"/>`,
    '\t\t<php_minimum>8.2</php_minimum>',
    '\t</update>',
  ].join('\n');
}

// Adds the entries for this version (replacing earlier entries for the same
// version), keeps all other entries.
function addUpdate(xml, version, sha256) {
  const tag = (block, name) => (block.match(new RegExp(`<${name}>([^<]*)</${name}>`)) || [])[1];
  let out = xml.replace(/[ \t]*<update>[\s\S]*?<\/update>[ \t]*\r?\n?/g, (block) => {
    const same = tag(block, 'version') === version &&
      UPDATE_TARGETS.some((t) => tag(block, 'element') === t.element && tag(block, 'type') === t.type &&
        (tag(block, 'folder') || null) === t.folder);
    return same ? '' : block;
  });
  if (!out.includes('</updates>')) throw new Error('no </updates> in the update file');
  const entries = UPDATE_TARGETS.map((t) => updateEntry(t, version, sha256)).join('\n');
  out = out.replace(/\s*<\/updates>\s*$/, `\n\n${entries}\n\n</updates>\n`);
  return out;
}

function updateXml(version, sha256) {
  checkVersion(version);
  if (sha256 && !/^[0-9a-f]{64}$/i.test(sha256)) throw new Error('--sha256 must be 64 hex characters');
  for (const file of ['updates.xml']) {
    const current = fs.existsSync(path.join(ROOT, file)) ? read(file) : '<?xml version="1.0" encoding="utf-8"?>\n<updates>\n</updates>\n';
    write(file, addUpdate(current, version, sha256 && sha256.toLowerCase()));
    console.log(`${file}: offers ${version} (${downloadUrl(version)})`);
  }
  const current = fs.existsSync(path.join(ROOT, 'changelog.xml')) ? read('changelog.xml') : '';
  write('changelog.xml', addChangelog(current, changelogEntry(read(CHANGELOG), version), version));
  console.log(`changelog.xml: changes of ${version}`);
}

/* ---------- changelog.xml ---------- */

// Heading in CHANGELOG.md -> Joomla changelog type.
const CHANGE_TYPES = {
  security: 'security', fixed: 'fix', added: 'addition', changed: 'change', deprecated: 'change', removed: 'remove',
};
const TYPE_ORDER = ['security', 'fix', 'addition', 'change', 'remove', 'note'];

const escapeXml = (t) => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

// changelog.xml is plain text in Joomla: drop markdown so no [text](url), `code`,
// **bold** or issue numbers (" (#1)" at the end of a line) end up in it.
const plainText = (t) => t
  .replace(/\s*\(?#\d+(?:\s*,?\s*#\d+)*\)?(\.?)\s*$/, '$1')
  .replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1') // [text](url) -> text
  .replace(/<(https?:\/\/[^>\s]+)>/g, '$1') // <https://...> -> https://...
  .replace(/`([^`]*)`/g, '$1')
  .replace(/(\*\*|__)(.+?)\1/g, '$2')
  .replace(/\s+$/, '');

// The Joomla <changelog> block for one version, made from its CHANGELOG.md section.
function changelogEntry(text, version) {
  const groups = {};
  let type = 'note';
  for (const line of sectionBody(text, version)) {
    if (!line.trim()) continue;
    const heading = line.match(/^### (.+?)\s*$/);
    if (heading) {
      type = CHANGE_TYPES[heading[1].toLowerCase()] || 'note';
      continue;
    }
    (groups[type] = groups[type] || []).push(plainText(line.replace(/^- /, '')).trim());
  }
  const blocks = TYPE_ORDER.filter((t) => groups[t]).map((t) => [
    `\t\t<${t}>`,
    ...groups[t].map((i) => `\t\t\t<item>${escapeXml(i)}</item>`),
    `\t\t</${t}>`,
  ].join('\n'));
  return [
    '\t<changelog>',
    `\t\t<element>${ELEMENT}</element>`,
    '\t\t<type>plugin</type>',
    '\t\t<folder>task</folder>',
    `\t\t<version>${version}</version>`,
    ...blocks,
    '\t</changelog>',
  ].join('\n');
}

// Adds (or replaces) the entry for this version, newest first.
function addChangelog(xml, entry, version) {
  const tag = (block, name) => (block.match(new RegExp(`<${name}>([^<]*)</${name}>`)) || [])[1];
  const kept = (xml.match(/[ \t]*<changelog>[\s\S]*?<\/changelog>/g) || [])
    .filter((b) => tag(b, 'version') !== version);
  return ['<?xml version="1.0" encoding="utf-8"?>', '<changelogs>', entry, ...kept, '</changelogs>', ''].join('\n');
}

/* ---------- main ---------- */

function main(args) {
  const [cmd, version, ...rest] = args;
  switch (cmd) {
    case 'prepare': return prepare(version);
    case 'notes': return process.stdout.write(releaseNotes(read(CHANGELOG), checkVersion(version)));
    case 'update-xml': {
      const i = rest.indexOf('--sha256');
      return updateXml(version, i === -1 ? undefined : rest[i + 1]);
    }
    default:
      console.error('Usage: node tools/release.js prepare <version> | notes <version> | update-xml <version> [--sha256 <hash>]');
      process.exit(1);
  }
}

module.exports = { addUpdate, addChangelog, changelogEntry, releaseChangelog, releaseNotes, setManifestVersion, packageZipName };

if (require.main === module) {
  try {
    main(process.argv.slice(2));
  } catch (e) {
    console.error(`Error: ${e.message}`);
    process.exit(1);
  }
}
