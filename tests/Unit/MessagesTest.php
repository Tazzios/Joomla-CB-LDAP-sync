<?php
declare(strict_types=1);

namespace Tazzios\LdapSync;

use PHPUnit\Framework\TestCase;

final class MessagesTest extends TestCase
{
    protected function tearDown(): void
    {
        Messages::$translator = null;
    }

    private function ini(string $tag): array
    {
        return parse_ini_file(__DIR__ . "/../../plugin/language/$tag/plg_task_cbldapsync.ini", false, INI_SCANNER_RAW);
    }

    public function testLanguageFilesHaveEveryTextWithTheSamePlaceholders(): void
    {
        [$nl, $en] = [$this->ini('nl-NL'), $this->ini('en-GB')];
        $this->assertSame(array_keys($en), array_keys($nl));
        foreach (Messages::TEXTS as $key => $text) {
            $this->assertSame($text, $nl["PLG_TASK_CBLDAPSYNC_LOG_$key"] ?? null, $key);
            preg_match_all('/%[a-z]/', $text, $expected);
            preg_match_all('/%[a-z]/', $en["PLG_TASK_CBLDAPSYNC_LOG_$key"], $actual);
            $this->assertSame($expected, $actual, $key);
        }
    }

    public function testEveryUsedKeyExists(): void
    {
        $code = '';
        foreach (['src/*.php', 'plugin/src/*.php', 'plugin/src/*/*.php'] as $pattern) {
            foreach (glob(__DIR__ . "/../../$pattern") as $file) {
                $code .= file_get_contents($file);
            }
        }
        preg_match_all("/msg\\('([A-Z_]+)'/", $code, $used);
        $this->assertSame([], array_diff($used[1], array_keys(Messages::TEXTS)));
        foreach (array_keys(Messages::TEXTS) as $key) {
            $rest = str_replace("'$key' =>", '', $code);
            $used = str_contains($rest, "'$key'") || str_contains($rest, "'" . preg_replace('/_DRY$/', '', $key) . "'");
            $this->assertTrue($used, "$key wordt niet gebruikt");
        }
    }

    public function testTranslatorIsUsedWithDutchAsFallback(): void
    {
        Messages::$translator = fn(string $key): ?string => $key === 'ERROR' ? 'ERROR: %s' : null;
        $this->assertSame('ERROR: x', msg('ERROR', 'x'));
        $this->assertSame('ldap ontbreekt', msg('CFG_MISSING', 'ldap'));
    }

    public function testLogValuesCannotAddLines(): void
    {
        $lines = [];
        $log = new RunLog(function (string $m, string $level) use (&$lines): void { $lines[] = "$level: $m"; });
        $log("a\r\n2026-01-01 ERROR nep", 'warning');
        $this->assertSame(['warning: a 2026-01-01 ERROR nep'], $lines);
        $this->assertSame(1, $log->levels['warning']);
    }
}
