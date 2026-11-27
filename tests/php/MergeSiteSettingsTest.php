<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../typo3-sync/bin/merge-site-settings.php';

final class MergeSiteSettingsTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../typo3-sync/bin/merge-site-settings.php';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/typo3-sync-merge-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function merge(array $base, array $theirs, array $ours): array
    {
        return Typo3SyncSiteSettingsMerger::merge($base, $theirs, $ours);
    }

    #[Test]
    public function changesToDifferentKeysAreBothKept(): void
    {
        $base = ['page.logo.width' => 500, 'page.theme.googleFont.font' => 'Roboto'];
        $theirs = ['page.logo.width' => 600, 'page.theme.googleFont.font' => 'Roboto'];
        $ours = ['page.logo.width' => 500, 'page.theme.googleFont.font' => 'Inter'];

        [$result, $conflicts] = $this->merge($base, $theirs, $ours);

        self::assertSame([], $conflicts);
        self::assertSame(['page.logo.width' => 600, 'page.theme.googleFont.font' => 'Inter'], $result);
    }

    #[Test]
    public function identicalChangeOnBothSidesIsNoConflict(): void
    {
        [$result, $conflicts] = $this->merge(['a' => 1], ['a' => 2], ['a' => 2]);

        self::assertSame([], $conflicts);
        self::assertSame(['a' => 2], $result);
    }

    #[Test]
    public function differentChangesToTheSameKeyConflict(): void
    {
        [, $conflicts] = $this->merge(['a' => 1], ['a' => 2], ['a' => 3]);

        self::assertSame([['key' => 'a', 'base' => 1, 'theirs' => 2, 'ours' => 3]], $conflicts);
    }

    #[Test]
    public function keyRemovedOnOneSideAndUnchangedOnTheOtherIsRemoved(): void
    {
        [$result, $conflicts] = $this->merge(['a' => 1, 'b' => 2], ['a' => 1, 'b' => 2], ['b' => 2]);
        self::assertSame([], $conflicts);
        self::assertSame(['b' => 2], $result);

        [$result, $conflicts] = $this->merge(['a' => 1, 'b' => 2], ['b' => 2], ['a' => 1, 'b' => 2]);
        self::assertSame([], $conflicts);
        self::assertSame(['b' => 2], $result);
    }

    #[Test]
    public function removedOnOneSideAndChangedOnTheOtherConflicts(): void
    {
        [, $conflicts] = $this->merge(['a' => 1], [], ['a' => 5]);

        self::assertSame([['key' => 'a', 'base' => 1, 'theirs' => null, 'ours' => 5]], $conflicts);
    }

    #[Test]
    public function keysAddedOnBothSidesWithDifferentValuesConflict(): void
    {
        [, $conflicts] = $this->merge([], ['a' => 'x'], ['a' => 'y']);

        self::assertCount(1, $conflicts);
    }

    #[Test]
    public function orderFollowsServerAndNewLocalKeysAreAppended(): void
    {
        [$result] = $this->merge(
            ['b' => 1, 'a' => 1],
            ['b' => 1, 'a' => 1, 'server.new' => 1],
            ['a' => 1, 'b' => 1, 'local.new' => 1]
        );

        self::assertSame(['b', 'a', 'server.new', 'local.new'], array_keys($result));
    }

    #[Test]
    public function listValuesAreComparedAsAWhole(): void
    {
        [$result, $conflicts] = $this->merge(['l' => ['a', 'b']], ['l' => ['a', 'b', 'c']], ['l' => ['a', 'b']]);

        self::assertSame([], $conflicts);
        self::assertSame(['l' => ['a', 'b', 'c']], $result);
    }

    #[Test]
    public function nestedFileIsEquivalentToFlatFile(): void
    {
        $nested = Typo3SyncSiteSettingsMerger::parse("page:\n  logo:\n    width: 500\n    file: logo.svg\n");
        $flat = Typo3SyncSiteSettingsMerger::parse("page.logo.width: 500\npage.logo.file: logo.svg\n");

        self::assertSame($flat, $nested);

        [$result, $conflicts] = $this->merge($nested, $flat, $flat);
        self::assertSame([], $conflicts);
        self::assertSame($flat, $result);
    }

    #[Test]
    public function emptyAndCommentOnlyFilesAreEmptySettings(): void
    {
        self::assertSame([], Typo3SyncSiteSettingsMerger::parse(''));
        self::assertSame([], Typo3SyncSiteSettingsMerger::parse('# No site specific settings defined'));
    }

    #[Test]
    public function dumpMatchesTheBackendEditorFormat(): void
    {
        $yaml = Typo3SyncSiteSettingsMerger::dump([
            'page.logo.file' => 'EXT:site/Resources/Public/logo.svg',
            'page.logo.width' => 500,
            'page.theme.googleFont.enable' => false,
            'page.theme.meta.navigationValue' => '99',
            'page.theme.copyright.text' => '<p>Text</p>',
        ]);

        self::assertSame(
            "page.logo.file: 'EXT:site/Resources/Public/logo.svg'\n"
            . "page.logo.width: 500\n"
            . "page.theme.googleFont.enable: false\n"
            . "page.theme.meta.navigationValue: '99'\n"
            . "page.theme.copyright.text: '<p>Text</p>'\n",
            $yaml
        );
        self::assertSame('# No site specific settings defined', Typo3SyncSiteSettingsMerger::dump([]));
    }

    #[Test]
    public function unchangedEditorFileIsReproducedByteForByte(): void
    {
        $original = "page.logo.file: 'EXT:site/Resources/Public/Icons/logo.svg'\n"
            . "page.logo.width: 500\n"
            . "page.theme.navigation.style: inverse\n"
            . "page.theme.meta.navigationValue: '99'\n"
            . "page.theme.cookieconsent.content.href: 'https://example.com/privacy'\n";
        $settings = Typo3SyncSiteSettingsMerger::parse($original);

        [$result] = $this->merge($settings, $settings, $settings);

        self::assertSame($original, Typo3SyncSiteSettingsMerger::dump($result));
    }

    #[Test]
    public function cliWritesResultAndReturnsZero(): void
    {
        file_put_contents($this->dir . '/base.yaml', "a: 1\nb: 1\n");
        file_put_contents($this->dir . '/theirs.yaml', "a: 2\nb: 1\n");
        file_put_contents($this->dir . '/ours.yaml', "a: 1\nb: 3\n");

        [$code, , $stderr] = $this->runCli([
            $this->dir . '/base.yaml', $this->dir . '/theirs.yaml', $this->dir . '/ours.yaml', $this->dir . '/out.yaml',
        ]);

        self::assertSame(0, $code, $stderr);
        self::assertSame("a: 2\nb: 3\n", file_get_contents($this->dir . '/out.yaml'));
    }

    #[Test]
    public function cliTreatsMissingBaseAsEmpty(): void
    {
        file_put_contents($this->dir . '/theirs.yaml', "a: 2\n");
        file_put_contents($this->dir . '/ours.yaml', "b: 3\n");

        [$code] = $this->runCli([
            $this->dir . '/missing.yaml', $this->dir . '/theirs.yaml', $this->dir . '/ours.yaml', $this->dir . '/out.yaml',
        ]);

        self::assertSame(0, $code);
        self::assertSame("a: 2\nb: 3\n", file_get_contents($this->dir . '/out.yaml'));
    }

    #[Test]
    public function cliReportsConflictsAndWritesNothing(): void
    {
        file_put_contents($this->dir . '/base.yaml', "page.logo.width: 500\n");
        file_put_contents($this->dir . '/theirs.yaml', "page.logo.width: 600\n");
        file_put_contents($this->dir . '/ours.yaml', "page.logo.width: 700\n");

        [$code, , $stderr] = $this->runCli([
            '--labels=server,git',
            $this->dir . '/base.yaml', $this->dir . '/theirs.yaml', $this->dir . '/ours.yaml', $this->dir . '/out.yaml',
        ]);

        self::assertSame(1, $code);
        self::assertStringContainsString('page.logo.width: base=500, server=600, git=700', $stderr);
        self::assertFileDoesNotExist($this->dir . '/out.yaml');
    }

    #[Test]
    public function cliInlineModePrintsResult(): void
    {
        [$code, $stdout] = $this->runCli([
            '--inline', 'b64:' . base64_encode("a: 1\n"), 'b64:' . base64_encode("a: 1\nb: 2\n"), 'b64:',
        ]);

        self::assertSame(0, $code);
        self::assertSame("b: 2\n", $stdout);
    }

    #[Test]
    public function cliRejectsInvalidYaml(): void
    {
        file_put_contents($this->dir . '/bad.yaml', "a: [unclosed\n");

        [$code, , $stderr] = $this->runCli([
            $this->dir . '/bad.yaml', $this->dir . '/bad.yaml', $this->dir . '/bad.yaml', $this->dir . '/out.yaml',
        ]);

        self::assertSame(2, $code);
        self::assertStringContainsString('cannot read site settings', $stderr);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCli(array $args): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, self::SCRIPT], $args),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $code = proc_close($process);
        return [$code, (string)$stdout, (string)$stderr];
    }
}
