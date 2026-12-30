<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Field;

use Joomla\CMS\Form\Field\SubformField;

defined('_JEXEC') or die;

/** Subform met inklapbare rijen en één plus-knop, zoals in Universal buttons. De layouts staan in de map layouts. */
class CollapsiblesubformField extends SubformField
{
    protected $type = 'Collapsiblesubform';

    public function setup(\SimpleXMLElement $element, $value, $group = null)
    {
        if (!isset($element['layout'])) {
            $element['layout'] = 'cbldapsync.collapsible';
        }

        return parent::setup($element, $value, $group);
    }

    protected function getLayoutPaths()
    {
        return array_merge([\dirname(__DIR__, 2) . '/layouts'], parent::getLayoutPaths());
    }
}
