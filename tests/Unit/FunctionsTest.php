<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FunctionsTest extends TestCase
{
    public function testAttrReturnsFirstValueTrimmedAndCaseInsensitive(): void
    {
        $entry = ['mail' => ['count' => 1, 0 => ' a@b.nl '], 'custom-data' => [0 => 'x']];
        $this->assertSame('a@b.nl', attr($entry, 'MAIL'));
        $this->assertSame('x', attr($entry, 'Custom-data'));
    }

    public function testAttrDefault(): void
    {
        $this->assertSame('', attr([], 'mail'));
        $this->assertSame('fallback', attr([], 'mail', 'fallback'));
    }

    #[DataProvider('uacProvider')]
    public function testIsDisabled(string $uac, bool $expected): void
    {
        $this->assertSame($expected, isDisabled(['useraccountcontrol' => [0 => $uac]]));
    }

    public static function uacProvider(): array
    {
        return [
            'normal account (512)'                   => ['512', false],
            'disabled (514)'                         => ['514', true],
            'normal, password never expires (66048)' => ['66048', false],
            'disabled, never expires (66050)'        => ['66050', true],
            'disabled workstation (4098)'            => ['4098', true],
            'locked out only, bit 16 (528)'          => ['528', false],
            'disabled + other bits (546)'            => ['546', true],
            'empty'                                  => ['', false],
        ];
    }

    public function testIsDisabledWithoutAttribute(): void
    {
        $this->assertFalse(isDisabled([]));
    }

    private function map(): array
    {
        return (require __DIR__ . '/../../config.sample.php')['field_map'];
    }

    public function testCbFieldsMapsAttributes(): void
    {
        $entry = [
            'physicaldeliveryofficename' => [0 => 'Den Haag'],
            'telephonenumber' => [0 => '070-3611234'],
            'department' => [0 => 'ICT'],
            'custom-data' => [0 => 'abc'],
            'title' => [0 => 'medewerker ICT'],
            'personaltitle' => [0 => 'mr.'],
            'givenname' => [0 => 'Zoë'],
            'middlename' => [0 => 'van'],
            'sn' => [0 => "O'Brien"],
        ];
        $fields = cbFields($entry, ['field_map' => $this->map()]);

        $this->assertSame('234', $fields['cb_telnrkort']);
        $this->assertSame('Mdw. ICT', $fields['cb_functiebenaming']);
        $this->assertSame('Zoë', $fields['firstname']);
        $this->assertSame("O'Brien", $fields['cb_achternaam']);
        $this->assertSame('abc', $fields['cb_Data']);
        $this->assertSame('ICT', $fields['cb_afdeling']);
    }

    public function testCbFieldsOnlyContainsConfiguredColumns(): void
    {
        $this->assertSame(['site_dept' => 'ICT'], cbFields(['department' => [0 => 'ICT']], ['field_map' => ['site_dept' => 'department']]));
        $this->assertSame([], cbFields([], []));
    }

    public function testAvatarSizes(): void
    {
        $config = '{"avatarWidth":"200","avatarHeight":"500","thumbWidth":"60","thumbHeight":"86"}';
        // Niet opgeslagen in het veld: de standaard van het veld, niet de algemene configuratie
        $this->assertSame(['large' => [160, 160], 'thumb' => [80, 80]], avatarSizes('{}', $config));
        $this->assertSame(
            ['large' => [300, 500], 'thumb' => [60, 80]],
            avatarSizes('{"avatarWidth":300,"avatarHeight":"","thumbWidth":"","thumbHeight":"0"}', $config)
        );
        $this->assertSame(['large' => [160, 160], 'thumb' => [80, 80]], avatarSizes('', 'kapot'));
    }

    public function testOrphansAreValidated(): void
    {
        $c = $this->validConfig();
        $this->assertSame([], validateConfig($c + ['orphans' => ['action' => 'delete', 'days' => 30]]));
        $this->assertCount(1, validateConfig($c + ['orphans' => ['action' => 'delete', 'days' => 0]]));
        $this->assertCount(1, validateConfig($c + ['orphans' => ['action' => 'weg', 'days' => 30]]));
    }

    public function testAvatarModeIsValidated(): void
    {
        $c = $this->validConfig();
        $c['avatar_dir'] = '/bestaat/niet';
        $this->assertContains('avatar_dir bestaat niet', validateConfig(['avatar_mode' => 'ldap'] + $c));
        $this->assertSame([], validateConfig(['avatar_mode' => 'none'] + $c));
        $this->assertStringContainsString('avatar_mode', implode(validateConfig(['avatar_mode' => 'x'] + $c)));
    }

    #[DataProvider('fieldProvider')]
    public function testFieldValue(array|string $spec, array $entry, string $expected): void
    {
        $n = normalizeFieldMap(['c' => $spec])['c'];
        $this->assertSame($expected, fieldValue($entry, $n));
    }

    public static function fieldProvider(): array
    {
        $tel = ['telephonenumber' => [0 => '070-3611234']];
        $title = ['title' => [0 => 'medewerker ICT']];
        $rep = ['attribute' => 'title', 'replace' => ['medewerker ' => 'Mdw. ', ' medewerker' => '']];
        return [
            'plain string'          => ['telephonenumber', $tel, '070-3611234'],
            'last 3'                => [['attribute' => 'telephonenumber', 'transform' => 'last:3'], $tel, '234'],
            'last longer than text' => [['attribute' => 'telephonenumber', 'transform' => 'last:99'], $tel, '070-3611234'],
            'first 3'               => [['attribute' => 'telephonenumber', 'transform' => 'first:3'], $tel, '070'],
            'lower'                 => [['attribute' => 'title', 'transform' => 'lower'], $title, 'medewerker ict'],
            'upper'                 => [['attribute' => 'title', 'transform' => 'upper'], ['title' => [0 => 'Zoë']], 'ZOË'],
            'transform list'        => [['attribute' => 'telephonenumber', 'transform' => ['last:7', 'first:3']], $tel, '361'],
            'replace prefix'        => [$rep, $title, 'Mdw. ICT'],
            'replace suffix'        => [$rep, ['title' => [0 => 'ICT medewerker']], 'ICT'],
            'replace no match'      => [$rep, ['title' => [0 => 'Griffier']], 'Griffier'],
            'default if missing'    => [['attribute' => 'department', 'default' => 'onbekend'], [], 'onbekend'],
            'default if empty'      => [['attribute' => 'department', 'default' => 'onbekend'], ['department' => [0 => '']], 'onbekend'],
            'missing no default'    => ['department', [], ''],
            'attribute any case'    => ['Custom-Data', ['custom-data' => [0 => 'x']], 'x'],
        ];
    }

    public function testApplyTransformRejectsUnknown(): void
    {
        $this->expectException(InvalidArgumentException::class);
        applyTransform('x', 'reverse');
    }

    public function testLdapAttributesComeFromFieldMap(): void
    {
        $attrs = ldapAttributes(['field_map' => ['a' => 'Department', 'b' => ['attribute' => 'telephoneNumber'], 'c' => 'department']]);
        $this->assertSame(['samaccountname', 'useraccountcontrol', 'name', 'mail', 'department', 'telephonenumber'], $attrs);
        $this->assertSame(REQUIRED_LDAP_ATTRIBUTES, ldapAttributes([]));
    }

    public function testMissingCbColumnsIsCaseInsensitive(): void
    {
        $config = ['field_map' => ['cb_Data' => 'x', 'cb_weg' => 'y']];
        $this->assertSame(['cb_weg'], missingCbColumns($config, ['id', 'cb_data']));
        $this->assertSame([], missingCbColumns([], []));
    }

    private function validConfig(): array
    {
        return [
            'ldap' => ['uri' => 'ldaps://dc:636', 'user' => 'u', 'password' => 'p'],
            'db' => ['host' => 'h', 'user' => 'u', 'password' => 'p', 'name' => 'j', 'prefix' => 'jos_'],
            'sources' => [['dn' => 'OU=a,DC=b', 'type' => 'o']],
            'disabled_sources' => [['dn' => 'OU=d,DC=b', 'type' => 'g']],
            'avatar_dir' => sys_get_temp_dir(),
        ];
    }

    public function testValidConfig(): void
    {
        $this->assertSame([], validateConfig($this->validConfig()));
    }

    public function testConfigErrors(): void
    {
        $c = $this->validConfig();
        $c['ldap']['uri'] = 'dc.local';
        $c['db']['prefix'] = 'jos';
        $c['sources'] = [['dn' => '', 'type' => 'x']];
        $c['avatar_dir'] = '/bestaat/niet';
        unset($c['db']['name']);

        $errors = implode("\n", validateConfig($c));
        $this->assertStringContainsString('db.name ontbreekt', $errors);
        $this->assertStringContainsString('ldap.uri moet beginnen', $errors);
        $this->assertStringContainsString('underscore', $errors);
        $this->assertStringContainsString('geen dn', $errors);
        $this->assertStringContainsString('ongeldig type', $errors);
        $this->assertStringContainsString('avatar_dir', $errors);
    }

    public function testFieldMapErrors(): void
    {
        $c = $this->validConfig();
        $c['field_map'] = [
            'bad-name'   => 'department',
            'avatar'     => 'department',
            'cb_leeg'    => ['transform' => 'lower'],
            'cb_trans'   => ['attribute' => 'title', 'transform' => 'reverse'],
            'cb_replace' => ['attribute' => 'title', 'replace' => ['' => 'x']],
            'cb_type'    => 5,
        ];
        $errors = implode("\n", validateConfig($c));
        $this->assertStringContainsString("ongeldige kolomnaam 'bad-name'", $errors);
        $this->assertStringContainsString("'avatar' wordt door het script zelf beheerd", $errors);
        $this->assertStringContainsString("'cb_leeg' heeft geen attribute", $errors);
        $this->assertStringContainsString("ongeldige transform 'reverse'", $errors);
        $this->assertStringContainsString("'cb_replace' heeft een ongeldige replace", $errors);
        $this->assertStringContainsString("'cb_type' moet een attribuut", $errors);
    }

    public function testValidFieldMapAndEmptyFieldMapAreOk(): void
    {
        $c = $this->validConfig();
        $c['field_map'] = $this->map();
        $this->assertSame([], validateConfig($c));
        $c['field_map'] = [];
        $this->assertSame([], validateConfig($c));
    }

    public function testEmptySourcesIsError(): void
    {
        $c = $this->validConfig();
        $c['sources'] = [];
        $this->assertContains('sources is leeg', validateConfig($c));
    }

    public function testSampleConfigIsStructurallyValid(): void
    {
        $c = require __DIR__ . '/../../config.sample.php';
        $c['avatar_dir'] = sys_get_temp_dir();
        $this->assertSame([], validateConfig($c));
    }

    #[DataProvider('steps')]
    public function testApplyStep(string $in, array $step, string $expected): void
    {
        $this->assertSame($expected, applyStep($in, $step));
    }

    public static function steps(): array
    {
        return [
            'tekst'          => ['medewerker ICT', ['action' => 'replace', 'search' => 'medewerker ', 'replacement' => 'Mdw. '], 'Mdw. ICT'],
            'geen regex'     => ['a.b', ['action' => 'replace', 'search' => '.', 'replacement' => '-'], 'a-b'],
            'eerste'         => ['Zoë Müller', ['action' => 'first', 'count' => 3], 'Zoë'],
            'laatste'        => ['070-3611234', ['action' => 'last', 'count' => 3], '234'],
            'kort'           => ['12', ['action' => 'last', 'count' => 3], '12'],
            'hoofdletters'   => ['zoë', ['action' => 'upper'], 'ZOË'],
            'kleine letters' => ['ZOË', ['action' => 'lower'], 'zoë'],
            'regex'          => ['+31 70/361', ['action' => 'regex', 'search' => '^\+31\s*(\d+)/', 'replacement' => '0$1-'], '070-361'],
            'regex unicode'  => ['Müller~#/', ['action' => 'regex', 'search' => '[^\p{L}]+', 'replacement' => ''], 'Müller'],
        ];
    }

    public function testStepsRunInOrderAndKeepDefault(): void
    {
        $spec = normalizeFieldMap(['x' => ['attribute' => 'title', 'default' => '-', 'steps' => [
            ['action' => 'upper'],
            ['action' => 'replace', 'search' => 'ict', 'replacement' => 'mag niet'],
            ['action' => 'last', 'count' => 3],
        ]]])['x'];
        $this->assertSame('ICT', fieldValue(['title' => [0 => 'afd ict']], $spec));
        $this->assertSame('-', fieldValue([], $spec));
    }

    public function testInvalidStepsAreReported(): void
    {
        $config = ['field_map' => ['cb_x' => ['attribute' => 'title', 'steps' => [
            ['action' => 'regex', 'search' => '('],
            ['action' => 'last', 'count' => 0],
            ['action' => 'replace', 'search' => ''],
            ['action' => 'eval'],
            ['action' => 'upper'],
        ]]]];
        $errors = array_values(preg_grep('/bewerking/', validateConfig($config, false)));
        $this->assertCount(4, $errors);
        $this->assertStringContainsString("bewerking 1: ongeldige regex '('", $errors[0]);
    }
}
