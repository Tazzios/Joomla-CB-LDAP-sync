<?php

defined('_JEXEC') or die;

use Joomla\CMS\Installer\InstallerScript;

/** Laat Joomla de minimale versies controleren bij installatie. */
class PlgTaskCbldapsyncInstallerScript extends InstallerScript
{
    protected $minimumJoomla = '5.2.0';
    protected $minimumPhp = '8.2.0';
}
