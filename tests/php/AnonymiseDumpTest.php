<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../typo3-sync/bin/anonymise-dump.php';

final class AnonymiseDumpTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../typo3-sync/bin/anonymise-dump.php';

    private const CREATE_FE_USERS = <<<'SQL'
        CREATE TABLE `fe_users` (
          `uid` int(10) unsigned NOT NULL AUTO_INCREMENT,
          `username` varchar(255) NOT NULL DEFAULT '',
          `password` varchar(100) NOT NULL DEFAULT '',
          `email` varchar(255) NOT NULL DEFAULT '',
          `address` text,
          `mfa` mediumblob DEFAULT NULL,
          PRIMARY KEY (`uid`),
          KEY `username` (`username`(100))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

        SQL;

    /**
     * @return array{0: string, 1: string} [stdout, stderr]
     */
    private function anonymise(string $dump, string $rules): array
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        fwrite($in, $dump);
        rewind($in);
        typo3SyncAnonymise($in, $out, $err, typo3SyncParseRules($rules));
        rewind($out);
        rewind($err);
        return [stream_get_contents($out), stream_get_contents($err)];
    }

    #[Test]
    public function replacesConfiguredColumnsAndKeepsTheRest(): void
    {
        $dump = self::CREATE_FE_USERS
            . "INSERT INTO `fe_users` VALUES (3,'erika','\$argon2i\$x','erika@example.org','Main St. 1, (back)',_binary 'secret'),"
            . "(12,'o\\'brien','h','ob@example.org','Line\\nBreak',NULL);\n";

        [$out, $err] = $this->anonymise($dump, 'fe_users.username=pseudonym fe_users.password=password fe_users.email=email fe_users.mfa=null');

        self::assertStringContainsString(
            "INSERT INTO `fe_users` VALUES (3,'username-3','" . TYPO3_SYNC_PASSWORD_HASH . "','email-3@example.com','Main St. 1, (back)',NULL),"
            . "(12,'username-12','" . TYPO3_SYNC_PASSWORD_HASH . "','email-12@example.com','Line\\nBreak',NULL);\n",
            $out
        );
        self::assertStringStartsWith(self::CREATE_FE_USERS, $out);
        self::assertSame("typo3-sync: anonymised 2 rows of fe_users (username, password, email, mfa)\n", $err);
    }

    #[Test]
    public function passwordHashMatchesPasswordInTypo3BcryptFormat(): void
    {
        self::assertTrue(password_verify(base64_encode(hash('sha384', 'password', true)), TYPO3_SYNC_PASSWORD_HASH));
    }

    #[Test]
    public function handlesOneRowPerLineAsWrittenByNewerMysqldump(): void
    {
        $dump = self::CREATE_FE_USERS
            . "INSERT INTO `fe_users` VALUES\n"
            . "(1,'erika','x','erika@example.org','a;',NULL),\n"
            . "(2,'max','y','max@example.org','b),(',NULL);\n"
            . "INSERT INTO `pages` VALUES\n(1,'Home');\n";

        [$out] = $this->anonymise($dump, 'fe_users.email=email');

        self::assertStringContainsString(
            "INSERT INTO `fe_users` VALUES (1,'erika','x','email-1@example.com','a;',NULL),(2,'max','y','email-2@example.com','b),(',NULL);\n"
            . "INSERT INTO `pages` VALUES\n(1,'Home');\n",
            $out
        );
        self::assertStringNotContainsString('@example.org', $out);
    }

    #[Test]
    public function usesExplicitColumnListOfCompleteInserts(): void
    {
        $dump = "INSERT INTO `fe_users` (`email`, `uid`) VALUES ('a@example.org',5),('b@example.org',6);\n";

        [$out] = $this->anonymise($dump, 'fe_users.email=empty');

        self::assertSame("INSERT INTO `fe_users` (`email`, `uid`) VALUES ('',5),('',6);\n", $out);
    }

    #[Test]
    public function numbersRowsOfTablesWithoutUid(): void
    {
        $dump = "CREATE TABLE `log` (\n  `msg` text,\n  `ip` varchar(45)\n);\n"
            . "INSERT INTO `log` VALUES ('a','1.2.3.4'),('b','5.6.7.8');\n"
            . "INSERT INTO `log` VALUES ('c','9.9.9.9');\n";

        [$out] = $this->anonymise($dump, 'log.ip=pseudonym');

        self::assertStringContainsString("VALUES ('a','ip-1'),('b','ip-2');\n", $out);
        self::assertStringContainsString("VALUES ('c','ip-3');\n", $out);
    }

    #[Test]
    public function leavesOtherTablesAndStatementsUntouched(): void
    {
        $dump = "-- Dump of TYPO3 Connection \"Default\"\n"
            . "/*!40000 ALTER TABLE `pages` DISABLE KEYS */;\n"
            . "INSERT INTO `pages` VALUES (1,'it''s (odd',NULL);\n"
            . "INSERT INTO `fe_users_x` VALUES (broken\n";

        [$out, $err] = $this->anonymise($dump, 'fe_users.email=email');

        self::assertSame($dump, $out);
        self::assertSame('', $err);
    }

    #[Test]
    public function laterRulesWinAndKeepRemovesARule(): void
    {
        self::assertSame(
            ['fe_users' => ['email' => 'empty']],
            typo3SyncParseRules("fe_users.username=pseudonym fe_users.email=email\nfe_users.email=empty fe_users.username=keep")
        );
        self::assertSame([], typo3SyncParseRules('fe_users.email=keep'));
    }

    #[Test]
    public function rejectsInvalidRules(): void
    {
        $this->expectException(InvalidArgumentException::class);
        typo3SyncParseRules('fe_users.email=scramble');
    }

    #[Test]
    public function warnsOnceAboutMissingColumns(): void
    {
        $dump = self::CREATE_FE_USERS
            . "INSERT INTO `fe_users` VALUES (1,'a','b','c','d',NULL);\n"
            . "INSERT INTO `fe_users` VALUES (2,'a','b','c','d',NULL);\n";

        [$out, $err] = $this->anonymise($dump, 'fe_users.telephone=empty fe_users.email=empty');

        self::assertStringContainsString("VALUES (2,'a','b','','d',NULL);", $out);
        self::assertSame(
            "typo3-sync: WARNING - column fe_users.telephone not found, nothing to anonymise there\n"
            . "typo3-sync: anonymised 2 rows of fe_users (email)\n",
            $err
        );
    }

    #[Test]
    public function stopsInsteadOfPassingUnparsableData(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->anonymise(self::CREATE_FE_USERS . "INSERT INTO `fe_users` VALUES (1,'a','b','c','d',NULL)\n", 'fe_users.email=email');
    }

    #[Test]
    public function stopsOnRowsWithUnexpectedColumnCount(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->anonymise(self::CREATE_FE_USERS . "INSERT INTO `fe_users` VALUES (1,'a');\n", 'fe_users.email=email');
    }

    #[Test]
    public function commandLineExitsWithErrorAndNoDataOnFailure(): void
    {
        $process = proc_open(
            [PHP_BINARY, self::SCRIPT, 'fe_users.email=email'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], self::CREATE_FE_USERS . "INSERT INTO `fe_users` VALUES (1,'a','b','secret@example.org");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($process);

        self::assertSame(1, $code);
        self::assertStringNotContainsString('secret@example.org', $out);
        self::assertStringContainsString('anonymisation failed', $err);
    }
}
