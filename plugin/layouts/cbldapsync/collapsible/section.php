<?php

/** Eén inklapbare rij: een CB veld (met LDAP attribuut) of een transformatie (met zoektekst of aantal). */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

extract($displayData);

$value = fn(string $name): string => (string) ($form->getField($name)->value ?? '');

if ($form->getField('action')) {
    $action = $value('action') ?: 'replace';
    $empty = '';
    $title = Text::_('PLG_TASK_CBLDAPSYNC_STEP_' . strtoupper($action));
    $info = match ($action) {
        'replace'       => $value('search'),
        'regex'         => $value('pattern'),
        'first', 'last' => $value('count'),
        default         => '',
    };
} else {
    $empty = Text::_('PLG_TASK_CBLDAPSYNC_NEW_FIELD');
    $title = $value('column') ?: $empty;
    $info = match (true) {
        $value('column') !== 'avatar'      => $value('attribute'),
        $value('avatar_source') === 'file' => '*' . $value('avatar_ext'),
        default                            => $value('avatar_attribute'),
    };
}
$escape = fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
?>
<details class="subform-repeatable-group cbls-row" data-base-name="<?php echo $basegroup; ?>" data-group="<?php echo $group; ?>"<?php echo $open ? ' open' : ''; ?>>
    <summary>
        <span class="cbls-title" data-empty="<?php echo $escape($empty); ?>"><?php echo $escape($title); ?></span>
        <span class="cbls-info"><?php echo $escape($info); ?></span>
        <span class="cbls-tools btn-group">
            <button type="button" class="group-remove btn btn-sm btn-danger" aria-label="<?php echo Text::_('JGLOBAL_FIELD_REMOVE'); ?>"><span class="icon-minus icon-white" aria-hidden="true"></span></button>
            <button type="button" class="group-move btn btn-sm btn-primary" aria-label="<?php echo Text::_('JGLOBAL_FIELD_MOVE'); ?>"><span class="icon-arrows-alt icon-white" aria-hidden="true"></span></button>
        </span>
    </summary>
    <div class="cbls-body">
        <?php foreach ($form->getGroup('') as $field) :
            echo $field->renderField();
        endforeach; ?>
    </div>
</details>
