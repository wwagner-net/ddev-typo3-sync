<?php

// #ddev-generated
//
// typo3-sync: three-way merge of TYPO3 site settings (config/sites/<site>/settings.yaml),
// key by key. Used by `ddev sync-sites` (inside the web container) and by the
// Deployer recipe (on the deployment runner).
//
//   php merge-site-settings.php [--labels=server,local] <base> <theirs> <ours> <out>
//       Files that do not exist count as empty. Writes <out> on success.
//   php merge-site-settings.php [--labels=server,local] --inline <base> <theirs> <ours>
//       Arguments are "b64:<base64 of the file content>". Prints the result to stdout.
//
// "theirs" is the server version, "ours" the local working copy or the Git version.
// Exit codes: 0 merged, 1 conflict (details on stderr, nothing written), 2 error.

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

final class Typo3SyncSiteSettingsMerger
{
    private const MISSING = "\0typo3-sync-missing\0";

    /**
     * Parse settings YAML into a flat map of dotted keys. Older nested files
     * are flattened; list values stay as values.
     *
     * @return array<string, mixed>
     */
    public static function parse(string $yaml): array
    {
        $data = Yaml::parse($yaml);
        if ($data === null || $data === '') {
            return [];
        }
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Site settings must be a YAML map');
        }
        return self::flatten($data);
    }

    /**
     * @param array<mixed> $data
     * @return array<string, mixed>
     */
    public static function flatten(array $data, string $prefix = ''): array
    {
        $flat = [];
        foreach ($data as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                $flat += self::flatten($value, $path . '.');
            } else {
                $flat[$path] = $value;
            }
        }
        return $flat;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $theirs
     * @param array<string, mixed> $ours
     * @return array{0: array<string, mixed>, 1: list<array{key: string, base: mixed, theirs: mixed, ours: mixed}>}
     */
    public static function merge(array $base, array $theirs, array $ours): array
    {
        $result = [];
        $conflicts = [];
        // Order: as on the server, then keys only present locally / in Git.
        $keys = array_keys($theirs);
        foreach (array_keys($ours) as $key) {
            if (!array_key_exists($key, $theirs)) {
                $keys[] = $key;
            }
        }
        foreach ($keys as $key) {
            $b = array_key_exists($key, $base) ? $base[$key] : self::MISSING;
            $t = array_key_exists($key, $theirs) ? $theirs[$key] : self::MISSING;
            $o = array_key_exists($key, $ours) ? $ours[$key] : self::MISSING;
            $theirsChanged = $t !== $b;
            $oursChanged = $o !== $b;
            if ($theirsChanged && $oursChanged && $t !== $o) {
                $conflicts[] = [
                    'key' => (string)$key,
                    'base' => $b === self::MISSING ? null : $b,
                    'theirs' => $t === self::MISSING ? null : $t,
                    'ours' => $o === self::MISSING ? null : $o,
                ];
                continue;
            }
            $value = $theirsChanged ? $t : $o;
            if ($value !== self::MISSING) {
                $result[(string)$key] = $value;
            }
        }
        return [$result, $conflicts];
    }

    /**
     * Same output as TYPO3's SiteWriter::writeSettings().
     *
     * @param array<string, mixed> $settings
     */
    public static function dump(array $settings): string
    {
        if ($settings === []) {
            return '# No site specific settings defined';
        }
        return Yaml::dump($settings, 99, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP);
    }

    /**
     * @param list<array{key: string, base: mixed, theirs: mixed, ours: mixed}> $conflicts
     */
    public static function describeConflicts(array $conflicts, string $theirsLabel, string $oursLabel): string
    {
        $lines = [];
        foreach ($conflicts as $conflict) {
            $lines[] = sprintf(
                '  %s: base=%s, %s=%s, %s=%s',
                $conflict['key'],
                self::show($conflict['base']),
                $theirsLabel,
                self::show($conflict['theirs']),
                $oursLabel,
                self::show($conflict['ours'])
            );
        }
        return implode("\n", $lines) . "\n";
    }

    private static function show(mixed $value): string
    {
        return $value === null ? '(not set)' : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

/**
 * @param list<string> $argv
 */
function typo3SyncMergeMain(array $argv): int
{
    $args = array_slice($argv, 1);
    $labels = ['server', 'local'];
    $inline = false;
    $positional = [];
    foreach ($args as $arg) {
        if (str_starts_with($arg, '--labels=')) {
            $labels = explode(',', substr($arg, 9), 2) + [1 => 'local'];
        } elseif ($arg === '--inline') {
            $inline = true;
        } else {
            $positional[] = $arg;
        }
    }

    $read = static function (string $source) use ($inline): string {
        if ($inline) {
            if (!str_starts_with($source, 'b64:')) {
                throw new \InvalidArgumentException('Inline arguments must start with "b64:"');
            }
            $decoded = base64_decode(substr($source, 4), true);
            if ($decoded === false) {
                throw new \InvalidArgumentException('Invalid base64 argument');
            }
            return $decoded;
        }
        return is_file($source) ? (string)file_get_contents($source) : '';
    };

    if (count($positional) !== ($inline ? 3 : 4)) {
        fwrite(STDERR, "usage: merge-site-settings.php [--labels=server,local] <base> <theirs> <ours> <out>\n"
            . "       merge-site-settings.php [--labels=server,local] --inline b64:<base> b64:<theirs> b64:<ours>\n");
        return 2;
    }

    try {
        [$base, $theirs, $ours] = array_map(
            static fn (string $s): array => Typo3SyncSiteSettingsMerger::parse($read($s)),
            array_slice($positional, 0, 3)
        );
    } catch (\Throwable $e) {
        fwrite(STDERR, 'typo3-sync: cannot read site settings: ' . $e->getMessage() . "\n");
        return 2;
    }

    [$result, $conflicts] = Typo3SyncSiteSettingsMerger::merge($base, $theirs, $ours);
    if ($conflicts !== []) {
        fwrite(STDERR, "typo3-sync: conflicting changes to the same setting:\n"
            . Typo3SyncSiteSettingsMerger::describeConflicts($conflicts, $labels[0], $labels[1]));
        return 1;
    }

    $yaml = Typo3SyncSiteSettingsMerger::dump($result);
    if ($inline) {
        fwrite(STDOUT, $yaml);
        return 0;
    }
    if (file_put_contents($positional[3], $yaml) === false) {
        fwrite(STDERR, 'typo3-sync: cannot write ' . $positional[3] . "\n");
        return 2;
    }
    return 0;
}

function typo3SyncFindAutoloader(): ?string
{
    $candidates = [];
    if (getenv('TYPO3_SYNC_AUTOLOAD')) {
        $candidates[] = (string)getenv('TYPO3_SYNC_AUTOLOAD');
    }
    $candidates[] = getcwd() . '/vendor/autoload.php';
    // Add-on installed in <project>/.ddev/typo3-sync/bin, or the add-on repository itself.
    $candidates[] = dirname(__DIR__, 3) . '/vendor/autoload.php';
    $candidates[] = dirname(__DIR__, 2) . '/vendor/autoload.php';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return null;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $autoloader = typo3SyncFindAutoloader();
    if ($autoloader === null) {
        fwrite(STDERR, "typo3-sync: vendor/autoload.php not found (symfony/yaml is needed); run from the project root\n");
        exit(2);
    }
    require_once $autoloader;
    exit(typo3SyncMergeMain($argv));
}
