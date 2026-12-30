<?php

declare(strict_types=1);

namespace Tazzios\Plugin\Task\CbLdapSync\Store;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\String\PunycodeHelper;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Registry\Registry;
use RuntimeException;

use function Tazzios\LdapSync\msg;

defined('_JEXEC') or die;

final class JoomlaUserApi implements UserApi
{
    public function __construct(private CMSApplicationInterface $app, private UserFactoryInterface $users)
    {
        // Voor de meldingen waarom Joomla een gebruiker weigert
        $app->getLanguage()->load('lib_joomla', JPATH_ADMINISTRATOR);
    }

    public function create(array $data): int
    {
        // Zonder User::bind(): die hasht het wachtwoord altijd met de volle bcrypt cost. Inloggen gaat via de Joomla
        // LDAP authenticatieplugin en een lage cost is veilig bij 256 willekeurige bits.
        $user = new User();
        $user->username     = $data['username'];
        $user->name         = $data['name'];
        $user->email        = $data['email'];
        $user->password     = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 4]);
        $user->registerDate = Factory::getDate()->toSql();
        $user->block        = 0;
        $user->sendEmail    = 0;
        $user->groups       = [$data['group'] => $data['group']];
        $user->setParameters(new Registry($data['params']));

        $restore = $this->withoutWelcomeMail();
        try {
            $this->save($user);
        } finally {
            $restore();
        }
        return (int) $user->id;
    }

    public function update(int $id, array $data): bool
    {
        $user = $this->load($id);
        if (isset($data['email'])) {
            // Zo slaat Joomla het adres op
            $data['email'] = PunycodeHelper::emailToPunycode($data['email']);
        }
        $changed = false;
        foreach ($data as $property => $value) {
            if ((string) $user->$property !== (string) $value) {
                $user->$property = $value;
                $changed = true;
            }
        }
        if ($changed) {
            $this->save($user);
        }
        return $changed;
    }

    public function check(?int $id, array $data): string
    {
        $table = User::getTable();
        if ($id !== null) {
            $table->load($id);
        }
        $table->bind($data);
        return $table->check() ? '' : (string) $table->getError();
    }

    public function delete(int $id): void
    {
        $user = $this->load($id);
        if ($user->authorise('core.admin')) {
            throw new RuntimeException(msg('SUPER_USER'));
        }
        if (!$user->delete()) {
            throw new RuntimeException(msg('DELETE_REFUSED'));
        }
    }

    public function isSuperUser(int $id): bool
    {
        return (bool) $this->users->loadUserById($id)->authorise('core.admin');
    }

    private function load(int $id): User
    {
        $user = $this->users->loadUserById($id);
        if ((int) $user->id !== $id) {
            throw new RuntimeException(msg('USER_NOT_FOUND', $id));
        }
        return $user;
    }

    private function save(User $user): void
    {
        if (!$user->save()) {
            throw new RuntimeException(msg('SAVE_REFUSED', (string) $user->getError()));
        }
    }

    /**
     * De plugin "User - Joomla!" mailt nieuwe gebruikers hun wachtwoord als de taak in de administrator draait.
     * Dit geldt alleen binnen dit verzoek, de instelling zelf verandert niet.
     * @return callable():void zet de instelling terug
     */
    private function withoutWelcomeMail(): callable
    {
        $params = $this->app->bootPlugin('joomla', 'user')->params ?? null;
        if (!$params instanceof Registry) {
            return fn() => null;
        }
        $old = $params->get('mail_to_user', 1);
        $params->set('mail_to_user', 0);
        return fn() => $params->set('mail_to_user', $old);
    }
}
