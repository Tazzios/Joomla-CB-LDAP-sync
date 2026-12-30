<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tazzios\Plugin\Task\CbLdapSync\ConfigFactory;

final class ConfigFactoryTest extends TestCase
{
    private function params(): array
    {
        // Zoals Joomla subforms opslaat
        return [
            'ldap_uri' => ' ldaps://server:636 ',
            'ldap_user' => 'svc@example.local',
            'ldap_password' => ' ge heim ',
            'sources' => ['sources0' => ['dn' => 'OU=a,DC=x', 'type' => 'o'], 'sources1' => ['dn' => 'CN=g,DC=x', 'type' => 'g']],
            'disabled_sources' => '',
            'default_group' => '9',
            'field_map' => [
                'field_map0' => ['column' => 'cb_afdeling', 'attribute' => 'department', 'steps' => '', 'default' => ''],
                'field_map1' => [
                    'column' => 'cb_functie', 'attribute' => 'title', 'default' => '-',
                    'steps' => [
                        'steps0' => ['action' => 'replace', 'search' => 'medewerker ', 'replacement' => 'Mdw. ', 'count' => ''],
                        'steps1' => ['action' => 'first', 'search' => '', 'replacement' => '', 'count' => '20'],
                        'steps2' => ['action' => 'regex', 'search' => 'oud', 'pattern' => '(.)$', 'pattern_replacement' => '$1!', 'count' => '3'],
                    ],
                ],
            ],
        ];
    }

    public function testMapsPluginSettingsToSyncConfig(): void
    {
        $dir = sys_get_temp_dir() . '/cbldapsync-' . getmypid();
        mkdir("$dir/images/comprofiler", 0777, true);
        $config = ConfigFactory::fromParams($this->params(), $dir);
        $errors = validateConfig($config, false);
        rmdir("$dir/images/comprofiler");
        rmdir("$dir/images");
        rmdir($dir);

        $this->assertSame([], $errors);
        $this->assertSame('ldaps://server:636', $config['ldap']['uri']);
        $this->assertSame(' ge heim ', $config['ldap']['password']);
        $this->assertSame([['dn' => 'OU=a,DC=x', 'type' => 'o'], ['dn' => 'CN=g,DC=x', 'type' => 'g']], $config['sources']);
        $this->assertSame([], $config['disabled_sources']);
        $this->assertSame(9, $config['joomla']['default_group']);
        $this->assertSame('none', $config['avatar_mode']);
        $this->assertSame([], $config['field_map']['cb_afdeling']['steps']);
        $this->assertSame(['replace', 'first', 'regex'], array_column($config['field_map']['cb_functie']['steps'], 'action'));
        $entry = ['title' => [0 => 'medewerker Informatiebeveiliging']];
        $this->assertSame('Mdw. Informatiebevei!', cbFields($entry, $config)['cb_functie']);
    }

    public function testAvatarRowBecomesAvatarSettings(): void
    {
        $params = $this->params();
        $params['field_map']['field_map2'] = [
            'column' => 'avatar', 'attribute' => '', 'avatar_source' => 'ldap', 'avatar_attribute' => 'jpegPhoto', 'avatar_ext' => '.png',
        ];
        $config = ConfigFactory::fromParams($params, '/x');
        $this->assertSame(['ldap', 'jpegPhoto'], [$config['avatar_mode'], $config['avatar_attribute']]);
        $this->assertSame(['cb_afdeling', 'cb_functie'], array_keys($config['field_map']));

        $params['field_map']['field_map2'] = ['column' => 'avatar', 'avatar_source' => 'file', 'avatar_ext' => ' .jpg '];
        $config = ConfigFactory::fromParams($params, '/x');
        $this->assertSame(['file', '.jpg'], [$config['avatar_mode'], $config['avatar_ext']]);

        $params['field_map']['field_map3'] = $params['field_map']['field_map2'];
        $this->expectException(InvalidArgumentException::class);
        ConfigFactory::fromParams($params, '/x');
    }

    public function testOrphanSettings(): void
    {
        $this->assertSame('none', ConfigFactory::fromParams($this->params(), '/x')['orphans']['action']);
        $params = ['orphan_action' => 'disable', 'orphan_days' => '45', 'orphan_exclude_groups' => ['3', '9'], 'orphan_exclude_users' => " jan \r\n\r\npiet,klaas"];
        $this->assertSame(
            ['action' => 'disable', 'days' => 45, 'exclude_groups' => [3, 9], 'exclude_users' => ['jan', 'piet', 'klaas']],
            orphanConfig(ConfigFactory::fromParams($params + $this->params(), '/x'))
        );
    }

    public function testEmptySettingsAreReportedByValidation(): void
    {
        $errors = validateConfig(ConfigFactory::fromParams([], '/bestaat-niet'), false);
        $this->assertContains('ldap.uri ontbreekt', $errors);
        $this->assertContains('sources is leeg', $errors);
        $this->assertNotContains('db.host ontbreekt', $errors);
    }

    public function testDuplicateColumnIsRefused(): void
    {
        $params = $this->params();
        $params['field_map']['field_map1']['column'] = 'cb_afdeling';
        $this->expectException(InvalidArgumentException::class);
        ConfigFactory::fromParams($params, '/x');
    }

    public function testInvalidUserParamsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConfigFactory::fromParams(['user_params' => '{fout'] + $this->params(), '/x');
    }
}
