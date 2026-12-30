<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Test Ldap tegen een echte LDAP server met de gegevens uit tests/ldap/data.php (starten: tests/ldap/start.sh). */
final class LdapTest extends TestCase
{
    private const USER = 'CN=sync,DC=test';
    private const PASSWORD = 'sync-test';
    private array $log = [];

    protected function setUp(): void
    {
        if (!self::available()) {
            $this->markTestSkipped('Geen LDAP testserver beschikbaar (zie tests/ldap/start.sh)');
        }
    }

    private static function available(): bool
    {
        $address = parse_url(self::uri());
        $socket = @fsockopen($address['host'], $address['port'] ?? 389, $code, $error, 1);
        return $socket && fclose($socket);
    }

    private static function uri(): string
    {
        return getenv('TEST_LDAP_URI') ?: 'ldap://127.0.0.1:33389';
    }

    private function ldap(): Ldap
    {
        return new Ldap(self::uri(), self::USER, self::PASSWORD, '', function (string $m, string $level): void { $this->log[] = "$level: $m"; });
    }

    /** @return string[] */
    private function names(string $dn, string $type): array
    {
        $names = array_map(fn(array $e) => attr($e, 'samaccountname'), $this->ldap()->users($dn, $type, ['samaccountname']));
        sort($names);
        return $names;
    }

    public function testWrongPasswordIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LDAP bind mislukt: Invalid credentials');
        new Ldap(self::uri(), self::USER, 'fout', '', fn() => null);
    }

    public function testUnreachableServerIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("LDAP bind mislukt: Can't contact LDAP server");
        new Ldap('ldap://127.0.0.1:1', self::USER, self::PASSWORD, '', fn() => null);
    }

    public function testOuContainsUsersOfSubOusButNoComputers(): void
    {
        $this->assertSame(['jjansen', 'puit', 'zmuller'], $this->names('OU=Medewerkers,DC=test', 'o'));
        $this->assertSame([], $this->names('OU=Leeg,DC=test', 'o'));
    }

    public function testAttributesAreReadAsUtf8WithLowerCaseKeys(): void
    {
        [$user] = $this->ldap()->users('OU=Zuid,OU=Medewerkers,DC=test', 'o', ['samaccountname', 'name', 'department', 'useraccountcontrol']);
        $this->assertSame('Zoë Müller', attr($user, 'name'));
        $this->assertSame('Beheer & Co (Zuid)', attr($user, 'department'));
        $this->assertFalse(isDisabled($user));
        $this->assertEqualsIgnoringCase('CN=Zoë Müller,OU=Zuid,OU=Medewerkers,DC=test', self::decodeDn($user['dn']));
    }

    /** De server geeft er hoogstens 1000 per keer, dus dit lukt alleen met paging. */
    public function testMoreThanThousandUsers(): void
    {
        $names = $this->names('OU=Veel,DC=test', 'o');
        $this->assertCount(2500, $names);
        $this->assertCount(2500, array_unique($names));
    }

    public function testGroupMembersAreReadAndUnreadableMemberGivesWarning(): void
    {
        $this->assertSame(['jjansen', 'zmuller'], $this->names('CN=Klein,OU=Groepen,DC=test', 'g'));
        $this->assertCount(1, $this->log);
        $this->assertStringStartsWith('warning: Waarschuwing: kan CN=Geheim,OU=Geheim,DC=test niet lezen', $this->log[0]);
        $this->assertSame([], $this->names('CN=Leeg,OU=Groepen,DC=test', 'g'));
    }

    public function testLargeGroupIsReadInBlocks(): void
    {
        $this->assertCount(2500, array_unique($this->names('CN=Groot,OU=Groepen,DC=test', 'g')));
    }

    public function testPhotoIsReadUnchanged(): void
    {
        $entry = $this->ldap()->read('CN=Jansen\\, Jan,OU=Medewerkers,DC=test', ['thumbnailphoto']);
        $this->assertSame([300, 200], array_slice(getimagesizefromstring($entry['thumbnailphoto'][0]), 0, 2));
    }

    public function testUnknownSourceStopsTheRun(): void
    {
        foreach (['o' => 'LDAP zoeken in OU=Weg,DC=test mislukt', 'g' => 'LDAP groep OU=Weg,DC=test lezen mislukt'] as $type => $message) {
            try {
                $this->ldap()->users('OU=Weg,DC=test', $type, ['samaccountname']);
                $this->fail('verwachtte een exception');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith($message, $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $this->ldap()->users('OU=Leeg,DC=test', 'x', []);
    }

    /** LDAP geeft bijzondere tekens in een DN terug als \C3\AB. */
    private static function decodeDn(string $dn): string
    {
        return preg_replace_callback('/\\\\([0-9A-Fa-f]{2})/', fn(array $m) => chr(hexdec($m[1])), $dn);
    }
}
