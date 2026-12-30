<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Extension;

use Closure;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\User\UserFactoryAwareTrait;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;
use Tazzios\LdapSync\Ldap;
use Tazzios\LdapSync\Messages;
use Tazzios\LdapSync\RunLog;
use Tazzios\LdapSync\Sync;
use Tazzios\Plugin\Task\CbLdapSync\ConfigFactory;
use Tazzios\Plugin\Task\CbLdapSync\Store\JoomlaStore;
use Tazzios\Plugin\Task\CbLdapSync\Store\JoomlaUserApi;
use Throwable;

use function Tazzios\LdapSync\msg;
use function Tazzios\LdapSync\validateConfig;

defined('_JEXEC') or die;

/** Geplande taak die LDAP gebruikers synchroniseert met Joomla en Community Builder. */
final class CbLdapSync extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use TaskPluginTrait;
    use UserFactoryAwareTrait;

    protected const TASKS_MAP = [
        'cbldapsync.sync' => [
            'langConstPrefix' => 'PLG_TASK_CBLDAPSYNC_TASK',
            'form'            => 'sync',
            'method'          => 'syncUsers',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    protected function syncUsers(ExecuteTaskEvent $event): int
    {
        // De synclogica uit src/, door build.php in het pakket gezet
        foreach (['Messages', 'functions', 'Contracts', 'Ldap', 'Avatars', 'RunLog', 'Sync'] as $file) {
            require_once \dirname(__DIR__, 2) . "/lib/$file.php";
        }

        Messages::$translator = $this->translator();

        if (!extension_loaded('ldap')) {
            $this->logTask(msg('LDAP_MISSING'), 'error');
            return Status::KNOCKOUT;
        }

        // Standaard een testrun: alleen een bewuste keuze schrijft naar de database
        $params = $event->getArgument('params');
        $dryRun = (bool) ($params->dry_run ?? true);
        $log = new RunLog(fn(string $message, string $level) => $this->logTask($message, $level));

        try {
            $config = ConfigFactory::fromParams($this->params->toArray(), JPATH_ROOT);
            $errors = validateConfig($config);
            if ($errors) {
                $log(msg('SETTINGS_ERROR', implode('; ', $errors)), 'error');
                return Status::KNOCKOUT;
            }

            $ldapConfig = $config['ldap'];
            $ldap = new Ldap($ldapConfig['uri'], $ldapConfig['user'], $ldapConfig['password'], $ldapConfig['ca_cert'], $log);
            try {
                $store = new JoomlaStore($this->getDatabase(), new JoomlaUserApi($this->getApplication(), $this->getUserFactory()));
                $result = (new Sync($ldap, $store, $config, $log, $dryRun, (bool) ($params->log_changes ?? false)))->run();
            } finally {
                $ldap->close();
            }
        } catch (Throwable $e) {
            $log(msg('ERROR', $e->getMessage()), 'error');
            return Status::KNOCKOUT;
        }

        return $result === 0 ? Status::OK : Status::KNOCKOUT;
    }

    /** Logteksten in de standaardtaal van de site, niet die van de beheerder of de cronjob. */
    private function translator(): Closure
    {
        $tag = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag);
        // Valt zelf terug op en-GB
        $language->load('plg_task_cbldapsync', \dirname(__DIR__, 2));

        return function (string $key) use ($language): ?string {
            $key = "PLG_TASK_CBLDAPSYNC_LOG_$key";
            return $language->hasKey($key) ? $language->_($key) : null;
        };
    }
}
