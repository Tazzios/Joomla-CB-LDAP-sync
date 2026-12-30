/**
 * Export en import van de veldkoppeling, naar het voorbeeld van Universal buttons.
 * Export: de gekozen velden uit het formulier (ook niet-opgeslagen wijzigingen) als JSON-bestand.
 * Import: zet de velden uit een bestand in het formulier; er wordt pas iets bewaard als de gebruiker opslaat.
 */
((document) => {
  'use strict';

  const FORMAT = 'cbldapsync-fields';
  const STEP_FIELDS = {
    replace: ['search', 'replacement'],
    regex: ['pattern', 'pattern_replacement'],
    first: ['count'],
    last: ['count'],
    upper: [],
    lower: [],
  };

  // Veld van deze rij zelf, niet van een rij die erin zit
  const field = (row, name) => [...row.querySelectorAll(`[name$="[${name}]"]`)]
    .find((el) => el.closest('.subform-repeatable-group') === row);
  const value = (row, name) => field(row, name)?.value ?? '';
  const stepsOf = (row) => row.querySelector('joomla-field-subform');

  const setValue = (row, name, text) => {
    const el = field(row, name);
    if (!el) return;
    // Een CB veld dat op deze site niet bestaat blijft zichtbaar in plaats van stil te verdwijnen
    if (el.tagName === 'SELECT' && ![...el.options].some((o) => o.value === text)) {
      el.add(new Option(text, text));
    }
    el.value = text;
    // Voor showon en de samenvatting van de rij
    el.dispatchEvent(new Event('change', { bubbles: true }));
  };

  // Alleen wat bij de gekozen opties hoort
  const readRow = (row) => {
    const column = value(row, 'column');
    if (column === 'avatar') {
      const source = value(row, 'avatar_source');
      const option = source === 'file' ? 'avatar_ext' : 'avatar_attribute';
      return { column, avatar_source: source, [option]: value(row, option) };
    }
    const steps = stepsOf(row).getRows().map((step) => {
      const action = value(step, 'action');
      return Object.fromEntries([['action', action], ...(STEP_FIELDS[action] || []).map((name) => [name, value(step, name)])]);
    });
    return { column, attribute: value(row, 'attribute'), steps, default: value(row, 'default') };
  };

  const writeRow = (row, data) => {
    ['attribute', 'default', 'avatar_source', 'avatar_attribute', 'avatar_ext'].forEach((name) => {
      if (name in data) setValue(row, name, data[name]);
    });
    const subform = stepsOf(row);
    subform.getRows().forEach((step) => subform.removeRow(step));
    (data.steps || []).forEach((step) => {
      const stepRow = subform.addRow();
      Object.keys(step).forEach((name) => setValue(stepRow, name, step[name]));
      stepRow.open = false;
    });
    setValue(row, 'column', data.column);
    row.open = false;
  };

  const pick = (source, names) => Object.fromEntries(names
    .filter((name) => ['string', 'number'].includes(typeof source[name]))
    .map((name) => [name, String(source[name])]));

  // Velden uit een bestand; null als het geen geldige export is
  const parse = (text) => {
    try {
      const data = JSON.parse(text);
      if (data.format !== FORMAT || !Array.isArray(data.fields) || !data.fields.length) return null;
      const fields = new Map();
      data.fields.forEach((item) => {
        if (!/^\w+$/.test(item.column)) throw new Error('column');
        const row = pick(item, ['column', 'attribute', 'default', 'avatar_source', 'avatar_attribute', 'avatar_ext']);
        if (row.avatar_source !== undefined && !['ldap', 'file'].includes(row.avatar_source)) throw new Error('source');
        row.steps = (item.steps || []).map((step) => {
          if (!Object.hasOwn(STEP_FIELDS, step.action)) throw new Error('action');
          return pick(step, ['action', ...STEP_FIELDS[step.action]]);
        });
        fields.set(row.column, row);
      });
      return [...fields.values()];
    } catch {
      return null;
    }
  };

  const download = (fields) => {
    const blob = new Blob([JSON.stringify({ format: FORMAT, version: 1, fields }, null, 2)], { type: 'application/json' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `cbldapsync-fields-${new Date().toISOString().slice(0, 10).replace(/-/g, '')}.json`;
    document.body.append(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  };

  const init = (box) => {
    const $ = (name) => box.querySelector(`.cbls-${name}`);
    const subform = () => box.closest('form').querySelector('joomla-field-subform[name$="[field_map]"]');
    const rows = () => subform().getRows().filter((row) => value(row, 'column') !== '');
    let pending = [];

    const show = (text, type = 'info') => {
      $('msg').textContent = text;
      $('msg').className = `w-100 cbls-msg${text ? ` alert alert-${type} mb-0` : ''}`;
    };
    const open = (name) => {
      ['export', 'import'].forEach((n) => {
        $(`${n}-panel`).hidden = n !== name;
        $(n).setAttribute('aria-expanded', String(n === name));
      });
      $('duplicates').hidden = true;
      pending = [];
    };
    const checkboxes = () => [...$('export-list').querySelectorAll('input')];

    const apply = (fields, replace) => {
      const target = subform();
      if (replace) target.getRows().forEach((row) => target.removeRow(row));
      const existing = new Map(rows().map((row) => [value(row, 'column'), row]));
      const unknown = [];
      fields.forEach((data) => {
        const row = existing.get(data.column) || target.addRow();
        if (![...field(row, 'column').options].some((o) => o.value === data.column)) unknown.push(data.column);
        writeRow(row, data);
      });
      open('');
      const done = box.dataset.textDone.replace('%d', fields.length);
      show(unknown.length ? `${done} ${box.dataset.textUnknown} ${unknown.join(', ')}` : done, unknown.length ? 'warning' : 'success');
    };

    $('export').addEventListener('click', () => {
      show('');
      if (!$('export-panel').hidden) {
        open('');
        return;
      }
      if (!rows().length) {
        open('');
        show(box.dataset.textEmpty, 'warning');
        return;
      }
      $('export-list').replaceChildren(...rows().map((row, i) => {
        const div = document.createElement('div');
        const input = document.createElement('input');
        const label = document.createElement('label');
        div.className = 'form-check';
        Object.assign(input, { type: 'checkbox', className: 'form-check-input', id: `cbls-export-${i}`, value: value(row, 'column'), checked: true });
        Object.assign(label, { className: 'form-check-label', htmlFor: input.id, textContent: input.value });
        div.append(input, label);
        return div;
      }));
      open('export');
    });
    $('export-all').addEventListener('click', () => checkboxes().forEach((c) => { c.checked = true; }));
    $('export-none').addEventListener('click', () => checkboxes().forEach((c) => { c.checked = false; }));
    $('export-download').addEventListener('click', () => {
      const chosen = new Set(checkboxes().filter((c) => c.checked).map((c) => c.value));
      if (!chosen.size) {
        show(box.dataset.textNone, 'warning');
        return;
      }
      download(rows().filter((row) => chosen.has(value(row, 'column'))).map(readRow));
      open('');
      show('');
    });

    $('import').addEventListener('click', () => {
      show('');
      open($('import-panel').hidden ? 'import' : '');
    });
    $('import-mode').addEventListener('change', () => {
      $('replace-warning').hidden = $('import-mode').value !== 'replace';
      $('duplicates').hidden = true;
    });
    $('import-choose').addEventListener('click', () => $('import-file').click());
    $('import-file').addEventListener('change', async () => {
      const file = $('import-file').files[0];
      if (!file) return;
      const fields = parse(await file.text());
      $('import-file').value = '';
      show('');
      if (!fields) {
        show(box.dataset.textInvalid, 'danger');
        return;
      }
      const replace = $('import-mode').value === 'replace';
      const existing = new Set(rows().map((row) => value(row, 'column')));
      const doubles = replace ? [] : fields.filter((data) => existing.has(data.column));
      if (!doubles.length) {
        apply(fields, replace);
        return;
      }
      pending = fields;
      $('duplicate-list').textContent = doubles.map((data) => data.column).join(', ');
      $('duplicates').hidden = false;
      $('duplicate-skip').focus();
    });
    $('duplicate-skip').addEventListener('click', () => {
      const existing = new Set(rows().map((row) => value(row, 'column')));
      const fresh = pending.filter((data) => !existing.has(data.column));
      if (fresh.length) {
        apply(fresh, false);
      } else {
        open('');
        show(box.dataset.textNothingNew, 'warning');
      }
    });
    $('duplicate-overwrite').addEventListener('click', () => apply(pending, false));
    box.querySelectorAll('.cbls-cancel').forEach((button) => button.addEventListener('click', () => open('')));
  };

  document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('.cbls-transfer').forEach(init));
})(document);
