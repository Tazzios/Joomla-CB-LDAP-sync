<?php

/** Subform met inklapbare rijen (naar joomla.form.field.subform.repeatable). */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

extract($displayData);

$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('webcomponent.field-subform');

// Houdt de samenvatting van een rij bij tijdens het invullen
$wa->addInlineScript(<<<'JS'
(() => {
  const field = (row, name) => [...row.querySelectorAll(`[name$="[${name}]"]`)].find((el) => el.closest('details.cbls-row') === row);
  const info = (row) => {
    const action = field(row, 'action');
    if (!action) {
      if (field(row, 'column').value !== 'avatar') return field(row, 'attribute').value;
      return field(row, 'avatar_source').value === 'file' ? '*' + field(row, 'avatar_ext').value : field(row, 'avatar_attribute').value;
    }
    const name = { replace: 'search', regex: 'pattern', first: 'count', last: 'count' }[action.value];
    return name ? field(row, name).value : '';
  };
  const update = (e) => {
    const row = e.target.closest('details.cbls-row');
    if (!row) return;
    const main = field(row, 'action') || field(row, 'column');
    const title = row.querySelector(':scope > summary > .cbls-title');
    title.textContent = main.value ? main.selectedOptions[0].textContent.trim() : title.dataset.empty;
    row.querySelector(':scope > summary > .cbls-info').textContent = info(row);
  };
  document.addEventListener('input', update);
  document.addEventListener('change', update);
  document.addEventListener('click', (e) => { if (e.target.closest('.cbls-tools')) e.preventDefault(); });
})();
JS);
$wa->addInlineStyle(
    '.cbls-row{margin-block:.5rem;border:1px solid var(--border-color,#dee2e6);border-radius:.3rem}'
    . '.cbls-row>summary{display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;cursor:pointer}'
    . '.cbls-row>summary::before{content:"\25B8"}.cbls-row[open]>summary::before{content:"\25BE"}'
    . '.cbls-title{font-weight:600}'
    . '.cbls-info{opacity:.7;overflow:hidden;text-overflow:ellipsis;white-space:pre}'
    . '.cbls-tools{margin-inline-start:auto;flex-shrink:0}'
    . '.cbls-body{padding:.75rem;border-top:1px solid var(--border-color,#dee2e6)}'
);
?>
<div class="subform-repeatable-wrapper subform-layout">
    <joomla-field-subform class="subform-repeatable" name="<?php echo $name; ?>"
        button-add=".group-add" button-remove=".group-remove" button-move=".group-move"
        repeatable-element=".subform-repeatable-group" minimum="<?php echo $min; ?>" maximum="<?php echo $max; ?>">
        <button type="button" class="group-add btn btn-sm btn-success" aria-label="<?php echo Text::_('JGLOBAL_FIELD_ADD'); ?>">
            <span class="icon-plus icon-white" aria-hidden="true"></span>
        </button>
        <?php foreach ($forms as $k => $form) :
            echo $this->sublayout('section', ['form' => $form, 'basegroup' => $fieldname, 'group' => $fieldname . $k, 'open' => false]);
        endforeach; ?>
        <template class="subform-repeatable-template-section hidden"><?php
            echo trim($this->sublayout('section', ['form' => $tmpl, 'basegroup' => $fieldname, 'group' => $fieldname . 'X', 'open' => true]));
        ?></template>
    </joomla-field-subform>
</div>
