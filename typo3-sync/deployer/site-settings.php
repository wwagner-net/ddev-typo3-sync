<?php

// #ddev-generated
//
// typo3-sync Deployer recipe: keep TYPO3 site settings edited in the backend
// on the server AND changes committed to Git.
//
// Include it in deploy.php:
//
//     require __DIR__ . '/.ddev/typo3-sync/deployer/site-settings.php';
//
// Every config/sites/<site>/settings.yaml in the checkout becomes a shared file
// automatically (no need to list them in shared_files). Before deploy:shared the
// server version is merged with the Git version, setting by setting, using the
// Git version of the previous deployment as the common base. On a conflict the
// deployment stops before anything is changed on the server.
//
// Options:
//   typo3_sync_project_root  project root on the deploying machine (default: three levels above this file)
//   typo3_sync_local_php     PHP binary on the deploying machine (default: php)

declare(strict_types=1);

namespace Deployer;

use Deployer\Exception\Exception;
use Deployer\Exception\RunException;

set('typo3_sync_project_root', static fn (): string => dirname(__DIR__, 3));
set('typo3_sync_local_php', 'php');

desc('Merges site settings edited on the server with the versions from Git');
task('typo3:site-settings:merge', static function (): void {
    $projectRoot = get('typo3_sync_project_root');
    $sites = [];
    foreach (glob($projectRoot . '/config/sites/*/settings.yaml') ?: [] as $file) {
        $sites[] = basename(dirname($file));
    }
    if ($sites === []) {
        info('typo3-sync: no config/sites/*/settings.yaml in the checkout, nothing to merge');
        return;
    }

    $shared = '{{deploy_path}}/shared';
    $baseDir = $shared . '/.typo3-sync/site-settings';
    run('mkdir -p ' . escapeshellarg(parse($baseDir)));

    $tmp = sys_get_temp_dir() . '/typo3-sync-' . bin2hex(random_bytes(6));
    mkdir($tmp, 0700, true);
    $merger = dirname(__DIR__) . '/bin/merge-site-settings.php';

    try {
        $results = [];
        $conflicts = [];
        foreach ($sites as $site) {
            $git = $projectRoot . '/config/sites/' . $site . '/settings.yaml';
            $remoteFile = $shared . '/config/sites/' . $site . '/settings.yaml';
            $remoteBase = $baseDir . '/' . $site . '.yaml';
            $server = $tmp . '/' . $site . '.server.yaml';
            $base = $tmp . '/' . $site . '.base.yaml';
            $out = $tmp . '/' . $site . '.merged.yaml';

            // An empty shared file is what Deployer creates with `touch` when nothing
            // was there: treat it like a missing one.
            $hasServer = test('[ -s ' . escapeshellarg(parse($remoteFile)) . ' ]');
            if ($hasServer) {
                download($remoteFile, $server, ['options' => ['--ignore-times']]);
            } else {
                copy($git, $server);
            }
            // First deployment with this recipe: Git is the base, so every value
            // that differs on the server counts as a server-side change and survives.
            if (test('[ -f ' . escapeshellarg(parse($remoteBase)) . ' ]')) {
                download($remoteBase, $base, ['options' => ['--ignore-times']]);
            } else {
                copy($git, $base);
            }

            try {
                runLocally(implode(' ', array_map('escapeshellarg', [
                    get('typo3_sync_local_php'), $merger, '--labels=server,git', $base, $server, $git, $out,
                ])));
            } catch (RunException $e) {
                $conflicts[$site] = trim($e->getErrorOutput() !== '' ? $e->getErrorOutput() : $e->getOutput());
                continue;
            }
            $results[$site] = [
                'out' => $out,
                'changed' => !$hasServer || file_get_contents($out) !== file_get_contents($server),
                'remoteFile' => $remoteFile,
                'remoteBase' => $remoteBase,
            ];
        }

        if ($conflicts !== []) {
            $message = "typo3-sync: site settings changed on the server and in Git in conflicting ways.\n"
                . "Nothing was changed on the server. Run `ddev sync-sites <env>` locally, resolve, commit and deploy again.\n";
            foreach ($conflicts as $site => $details) {
                $message .= "\n[$site]\n" . $details . "\n";
            }
            throw new Exception($message);
        }

        foreach ($results as $site => $result) {
            if ($result['changed']) {
                run('mkdir -p ' . escapeshellarg(dirname(parse($result['remoteFile']))));
                upload($result['out'], $result['remoteFile'], ['options' => ['--ignore-times']]);
                info("typo3-sync: $site settings merged and updated on the server");
            } else {
                info("typo3-sync: $site settings unchanged");
            }
            upload($projectRoot . '/config/sites/' . $site . '/settings.yaml', $result['remoteBase'], ['options' => ['--ignore-times']]);
        }

        $sharedFiles = get('shared_files');
        foreach ($sites as $site) {
            $file = 'config/sites/' . $site . '/settings.yaml';
            if (!in_array($file, $sharedFiles, true)) {
                $sharedFiles[] = $file;
            }
        }
        set('shared_files', $sharedFiles);
    } finally {
        array_map('unlink', glob($tmp . '/*') ?: []);
        rmdir($tmp);
    }
});

before('deploy:shared', 'typo3:site-settings:merge');
