<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs the Deployer recipe against a localhost "server" in a temporary directory.
 */
final class DeployerRecipeTest extends TestCase
{
    private const REPO = __DIR__ . '/../..';

    private string $dir;
    private string $project;
    private string $shared;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/typo3-sync-deployer-' . bin2hex(random_bytes(4));
        $this->project = $this->dir . '/project';
        $this->shared = $this->dir . '/server/shared';
        mkdir($this->project . '/config/sites/main', 0777, true);
        mkdir($this->shared, 0777, true);
        $recipe = realpath(self::REPO . '/typo3-sync/deployer/site-settings.php');
        file_put_contents($this->dir . '/deploy.php', <<<PHP
<?php
namespace Deployer;
require 'recipe/common.php';
require '{$recipe}';
set('typo3_sync_project_root', '{$this->project}');
set('shared_files', ['config/system/additional.php']);
localhost('test')->set('deploy_path', '{$this->dir}/server');
task('test:merge-and-print', ['typo3:site-settings:merge', 'test:print-shared']);
task('test:print-shared', function () {
    writeln('SHARED=' . implode(',', get('shared_files')));
});
PHP);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function git(string $yaml, string $site = 'main'): void
    {
        @mkdir($this->project . '/config/sites/' . $site, 0777, true);
        file_put_contents($this->project . '/config/sites/' . $site . '/settings.yaml', $yaml);
    }

    private function server(string $yaml, string $site = 'main'): void
    {
        @mkdir($this->shared . '/config/sites/' . $site, 0777, true);
        file_put_contents($this->shared . '/config/sites/' . $site . '/settings.yaml', $yaml);
    }

    private function base(string $yaml, string $site = 'main'): void
    {
        @mkdir($this->shared . '/.typo3-sync/site-settings', 0777, true);
        file_put_contents($this->shared . '/.typo3-sync/site-settings/' . $site . '.yaml', $yaml);
    }

    private function serverFile(string $site = 'main'): string
    {
        return (string)@file_get_contents($this->shared . '/config/sites/' . $site . '/settings.yaml');
    }

    private function baseFile(string $site = 'main'): string
    {
        return (string)@file_get_contents($this->shared . '/.typo3-sync/site-settings/' . $site . '.yaml');
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function dep(string $task = 'typo3:site-settings:merge'): array
    {
        $cmd = sprintf(
            'cd %s && %s %s %s test -f %s --no-interaction 2>&1',
            escapeshellarg(realpath(self::REPO)),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(realpath(self::REPO . '/vendor/bin/dep')),
            escapeshellarg($task),
            escapeshellarg($this->dir . '/deploy.php')
        );
        exec($cmd, $output, $code);
        return [$code, implode("\n", $output)];
    }

    #[Test]
    public function taskRunsBeforeDeployShared(): void
    {
        $cmd = sprintf(
            'cd %s && %s %s tree deploy -f %s 2>&1',
            escapeshellarg(realpath(self::REPO)),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(realpath(self::REPO . '/vendor/bin/dep')),
            escapeshellarg($this->dir . '/deploy.php')
        );
        exec($cmd, $output);
        $tree = implode("\n", $output);

        $merge = strpos($tree, 'typo3:site-settings:merge');
        $shared = strpos($tree, 'deploy:shared');
        self::assertNotFalse($merge, $tree);
        self::assertNotFalse($shared, $tree);
        self::assertLessThan($shared, $merge);
    }

    #[Test]
    public function committedChangeReachesTheServer(): void
    {
        $this->base("a: 1\nb: 1\n");
        $this->server("a: 1\nb: 1\n");
        $this->git("a: 1\nb: 2\n");

        [$code, $out] = $this->dep();

        self::assertSame(0, $code, $out);
        self::assertSame("a: 1\nb: 2\n", $this->serverFile());
        self::assertSame("a: 1\nb: 2\n", $this->baseFile());
    }

    #[Test]
    public function backendChangeSurvivesAndIsCombinedWithGitChange(): void
    {
        $this->base("page.logo.width: 500\npage.color: red\n");
        $this->server("page.logo.width: 600\npage.color: red\n");
        $this->git("page.logo.width: 500\npage.color: blue\n");

        [$code, $out] = $this->dep();

        self::assertSame(0, $code, $out);
        self::assertSame("page.logo.width: 600\npage.color: blue\n", $this->serverFile());
    }

    #[Test]
    public function backendChangeSurvivesWhenGitIsUnchanged(): void
    {
        $this->base("a: 1\n");
        $this->server("a: 5\n");
        $this->git("a: 1\n");

        [$code, $out] = $this->dep();

        self::assertSame(0, $code, $out);
        self::assertSame("a: 5\n", $this->serverFile());
        self::assertStringContainsString('main settings unchanged', $out);
    }

    #[Test]
    public function firstDeploymentKeepsAllServerValues(): void
    {
        $this->server("a: 5\nb: 7\n");
        $this->git("a: 1\nb: 1\n");

        [$code, $out] = $this->dep();

        self::assertSame(0, $code, $out);
        self::assertSame("a: 5\nb: 7\n", $this->serverFile());
        self::assertSame("a: 1\nb: 1\n", $this->baseFile());
    }

    #[Test]
    public function newSiteGetsTheGitVersionNotAnEmptyFile(): void
    {
        $this->git("a: 1\n");
        $this->git("x: 9\n", 'touched');
        $this->server('', 'touched'); // what Deployer's `touch` leaves behind

        [$code, $out] = $this->dep();

        self::assertSame(0, $code, $out);
        self::assertSame("a: 1\n", $this->serverFile());
        self::assertSame("x: 9\n", $this->serverFile('touched'));
    }

    #[Test]
    public function conflictStopsTheDeploymentAndChangesNothing(): void
    {
        $this->base("page.logo.width: 500\n");
        $this->server("page.logo.width: 600\n");
        $this->git("page.logo.width: 700\n");
        $this->git("ok: 1\n", 'other');
        $this->server("ok: 0\n", 'other');
        $this->base("ok: 0\n", 'other');

        [$code, $out] = $this->dep();

        self::assertNotSame(0, $code);
        self::assertStringContainsString('[main]', $out);
        self::assertStringContainsString('page.logo.width: base=500, server=600, git=700', $out);
        self::assertSame("page.logo.width: 600\n", $this->serverFile());
        self::assertSame("page.logo.width: 500\n", $this->baseFile());
        // all or nothing: the other site was not updated either
        self::assertSame("ok: 0\n", $this->serverFile('other'));
    }

    #[Test]
    public function allSitesBecomeSharedFiles(): void
    {
        $this->git("a: 1\n");
        $this->git("b: 1\n", 'second');

        [$code, $out] = $this->dep('test:merge-and-print');

        self::assertSame(0, $code, $out);
        self::assertStringContainsString(
            'SHARED=config/system/additional.php,config/sites/main/settings.yaml,config/sites/second/settings.yaml',
            $out
        );
    }
}
