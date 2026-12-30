<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\Database\DatabaseInterface;
use Throwable;

use const Tazzios\LdapSync\RESERVED_CB_COLUMNS;

defined('_JEXEC') or die;

/** Keuzelijst met de velden van Community Builder die de sync mag vullen. */
class CbcolumnField extends ListField
{
    protected $type = 'Cbcolumn';

    /** @var array<string, string>|null kolomnaam => tekst; één keer ophalen voor alle rijen */
    private static ?array $columns = null;

    protected function getOptions()
    {
        self::$columns ??= self::load(Factory::getContainer()->get(DatabaseInterface::class));

        $columns = self::$columns;
        // Een opgeslagen waarde die niet (meer) in CB bestaat zichtbaar houden in plaats van stil te wissen
        $value = is_string($this->value) ? $this->value : '';
        if ($value !== '' && !isset($columns[$value])) {
            $columns[$value] = $value;
        }

        $options = parent::getOptions();
        foreach ($columns as $column => $text) {
            $options[] = HTMLHelper::_('select.option', (string) $column, $text);
        }
        return $options;
    }

    /** @return array<string, string> */
    private static function load(DatabaseInterface $db): array
    {
        require_once \dirname(__DIR__, 2) . '/lib/functions.php';

        try {
            $existing = array_keys($db->getTableColumns('#__comprofiler'));
        } catch (Throwable) {
            return []; // Community Builder is niet geïnstalleerd
        }

        try {
            $fields = $db->setQuery('SELECT name, title, tablecolumns FROM #__comprofiler_fields')->loadAssocList();
        } catch (Throwable) {
            $fields = [];
        }

        // Alleen kolommen die bij een CB veld horen; lukt dat niet, dan alle kolommen
        $titles = [];
        foreach ($fields as $field) {
            foreach (array_filter(array_map('trim', explode(',', (string) $field['tablecolumns']))) as $column) {
                $title = trim(strip_tags((string) $field['title']));
                // Titels als _UE_YOUR_NAME en YOUR_PROFILE_URL zijn taalsleutels van CB en zeggen de gebruiker niets
                $titles[$column] = preg_match('/^[A-Z0-9_]*_[A-Z0-9_]*$/', $title) || $title === $column ? '' : $title;
            }
        }

        $columns = [];
        foreach ($existing as $column) {
            $known = !$titles || isset($titles[$column]);
            // De avatar heeft in de veldkoppeling eigen opties (zie forms/field.xml)
            if ($known && ($column === 'avatar' || !in_array(strtolower($column), RESERVED_CB_COLUMNS, true))) {
                $columns[$column] = empty($titles[$column]) ? $column : "$column ({$titles[$column]})";
            }
        }
        ksort($columns, SORT_NATURAL | SORT_FLAG_CASE);
        return $columns;
    }
}
