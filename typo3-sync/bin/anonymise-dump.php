<?php

// #ddev-generated
/*
 * typo3-sync: anonymise columns in a mysqldump stream.
 *
 * Runs on the SERVER, between `typo3 database:export` and gzip, so personal
 * data in the configured columns never leaves the server:
 *
 *   typo3 database:export | php anonymise-dump.php 'fe_users.email=email ...' | gzip
 *
 * Argument: whitespace-separated rules "<table>.<column>=<method>". A later
 * rule for the same column replaces an earlier one; "keep" removes it.
 *
 * Methods:
 *   pseudonym  '<column>-<id>'               e.g. 'last_name-42'
 *   email      '<column>-<id>@example.com'   e.g. 'email-42@example.com'
 *   password   TYPO3 bcrypt hash of "password"
 *   empty      ''
 *   null       NULL
 *   keep       leave the column as it is
 * <id> is the row's uid, or the row number in the dump if the table has no uid.
 *
 * Only INSERT statements of tables with rules are rewritten; everything else
 * is passed through unchanged. If such a statement cannot be parsed, the
 * filter stops with exit code 1 instead of letting the data through.
 */

declare(strict_types=1);

const TYPO3_SYNC_METHODS = ['pseudonym', 'email', 'password', 'empty', 'null', 'keep'];

// Bcrypt hash in TYPO3's format (base64(sha384(password)) before bcrypt) for the password "password".
const TYPO3_SYNC_PASSWORD_HASH = '$2y$12$rtLrXqzby31OysFjThKT4..dtTVfeNUFRU9TQPwl.I1Zk4cVooBy6';

/**
 * @return array<string, array<string, string>> table => column => method
 */
function typo3SyncParseRules(string $spec): array
{
    $rules = [];
    foreach (preg_split('/\s+/', trim($spec), -1, PREG_SPLIT_NO_EMPTY) as $rule) {
        if (!preg_match('/^([A-Za-z0-9_]+)\.([A-Za-z0-9_]+)=([a-z]+)$/', $rule, $m)
            || !in_array($m[3], TYPO3_SYNC_METHODS, true)
        ) {
            throw new InvalidArgumentException(sprintf(
                'invalid anonymisation rule "%s" (expected <table>.<column>=<%s>)',
                $rule,
                implode('|', TYPO3_SYNC_METHODS)
            ));
        }
        if ($m[3] === 'keep') {
            unset($rules[$m[1]][$m[2]]);
        } else {
            $rules[$m[1]][$m[2]] = $m[3];
        }
    }
    return array_filter($rules);
}

function typo3SyncQuote(string $value): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
}

function typo3SyncReplacement(string $method, string $column, string $id): string
{
    return match ($method) {
        'pseudonym' => typo3SyncQuote($column . '-' . $id),
        'email' => typo3SyncQuote($column . '-' . $id . '@example.com'),
        'password' => typo3SyncQuote(TYPO3_SYNC_PASSWORD_HASH),
        'empty' => "''",
        'null' => 'NULL',
    };
}

/**
 * Position after the SQL string literal that starts at $pos (a quote).
 */
function typo3SyncSkipString(string $sql, int $pos): int
{
    $length = strlen($sql);
    $pos++;
    while (true) {
        $pos += strcspn($sql, "\\'", $pos);
        if ($pos >= $length) {
            throw new UnexpectedValueException('unterminated string');
        }
        if ($sql[$pos] === '\\') {
            $pos += 2;
            continue;
        }
        if ($pos + 1 < $length && $sql[$pos + 1] === "'") {
            $pos += 2;
            continue;
        }
        return $pos + 1;
    }
}

/**
 * Split "(1,'a'),(2,'b');" into rows of raw value literals.
 *
 * @return list<list<string>>
 */
function typo3SyncParseRows(string $sql): array
{
    $length = strlen($sql);
    $pos = 0;
    $rows = [];
    while (true) {
        if ($pos >= $length || $sql[$pos] !== '(') {
            throw new UnexpectedValueException('expected "(" at offset ' . $pos);
        }
        $pos++;
        $start = $pos;
        $values = [];
        while (true) {
            $pos += strcspn($sql, "',)", $pos);
            if ($pos >= $length) {
                throw new UnexpectedValueException('unterminated row');
            }
            if ($sql[$pos] === "'") {
                $pos = typo3SyncSkipString($sql, $pos);
                continue;
            }
            $values[] = substr($sql, $start, $pos - $start);
            $isEnd = $sql[$pos] === ')';
            $pos++;
            if ($isEnd) {
                break;
            }
            $start = $pos;
        }
        $rows[] = $values;
        $next = $sql[$pos] ?? '';
        if ($next === ',') {
            $pos++;
            continue;
        }
        if ($next === ';' && $pos === $length - 1) {
            return $rows;
        }
        throw new UnexpectedValueException('unexpected content after row at offset ' . $pos);
    }
}

/**
 * @param resource $in
 * @param resource $out
 * @param resource $err
 * @param array<string, array<string, string>> $rules
 */
function typo3SyncAnonymise($in, $out, $err, array $rules): void
{
    $columns = [];      // table => list of column names from CREATE TABLE
    $createTable = null;
    $stats = [];        // table => rows
    $warned = [];

    while (($line = fgets($in)) !== false) {
        if ($createTable !== null) {
            if (preg_match('/^\s+`((?:[^`]|``)+)`\s/', $line, $m)) {
                $columns[$createTable][] = str_replace('``', '`', $m[1]);
            } elseif (str_starts_with($line, ')')) {
                $createTable = null;
            }
        } elseif (preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \(/', $line, $m)) {
            $table = str_replace('``', '`', $m[1]);
            if (isset($rules[$table])) {
                $createTable = $table;
                $columns[$table] = [];
            }
        } elseif (preg_match('/^(?:INSERT|REPLACE)\b.*?`((?:[^`]|``)+)`/', $line, $t)
            && isset($rules[$table = str_replace('``', '`', $t[1])])
        ) {
            // Collect the whole statement: newer mysqldump versions write every
            // row on a line of its own. Strings never contain a raw line break,
            // so the statement ends with the first line that ends with ";".
            $statement = rtrim($line, "\r\n");
            while (!str_ends_with($statement, ';')) {
                $next = fgets($in);
                if ($next === false) {
                    throw new UnexpectedValueException(sprintf('INSERT for table %s ends without ";"', $table));
                }
                $statement .= rtrim($next, "\r\n");
            }
            if (!preg_match('/^((?:INSERT|REPLACE)(?: [A-Z_]+)* INTO `(?:[^`]|``)+`(?: ?\(([^)]*)\))? VALUES)\s*(.*)$/s', $statement, $m)) {
                throw new UnexpectedValueException(sprintf('unknown INSERT format for table %s', $table));
            }
            $tableColumns = $m[2] !== ''
                ? array_map(static fn (string $c): string => str_replace('``', '`', trim(trim($c), '`')), explode(',', $m[2]))
                : ($columns[$table] ?? []);
            if ($tableColumns === []) {
                throw new UnexpectedValueException(sprintf('columns of table %s unknown, cannot anonymise it', $table));
            }
            $targets = [];
            foreach ($rules[$table] as $column => $method) {
                $index = array_search($column, $tableColumns, true);
                if ($index === false) {
                    if (!isset($warned[$table][$column])) {
                        fwrite($err, sprintf("typo3-sync: WARNING - column %s.%s not found, nothing to anonymise there\n", $table, $column));
                        $warned[$table][$column] = true;
                    }
                    continue;
                }
                $targets[$index] = [$column, $method];
            }
            $uidIndex = array_search('uid', $tableColumns, true);
            try {
                $rows = typo3SyncParseRows($m[3]);
            } catch (UnexpectedValueException $e) {
                throw new UnexpectedValueException(sprintf('cannot parse INSERT for table %s: %s', $table, $e->getMessage()), 0, $e);
            }
            $parts = [];
            foreach ($rows as $row) {
                if (count($row) !== count($tableColumns)) {
                    throw new UnexpectedValueException(sprintf('row of table %s has %d values, expected %d', $table, count($row), count($tableColumns)));
                }
                $stats[$table] = ($stats[$table] ?? 0) + 1;
                $id = $uidIndex !== false && ctype_digit($row[$uidIndex]) ? $row[$uidIndex] : (string)$stats[$table];
                foreach ($targets as $index => [$column, $method]) {
                    $row[$index] = typo3SyncReplacement($method, $column, $id);
                }
                $parts[] = '(' . implode(',', $row) . ')';
            }
            fwrite($out, $m[1] . ' ' . implode(',', $parts) . ";\n");
            continue;
        }
        fwrite($out, $line);
    }

    foreach ($stats as $table => $count) {
        $names = array_keys(array_diff_key($rules[$table], $warned[$table] ?? []));
        fwrite($err, sprintf("typo3-sync: anonymised %d rows of %s (%s)\n", $count, $table, implode(', ', $names)));
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        typo3SyncAnonymise(STDIN, STDOUT, STDERR, typo3SyncParseRules($argv[1] ?? ''));
    } catch (Throwable $e) {
        fwrite(STDERR, 'typo3-sync: anonymisation failed - ' . $e->getMessage() . "\n");
        exit(1);
    }
}
