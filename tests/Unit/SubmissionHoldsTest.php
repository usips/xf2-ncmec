<?php

namespace USIPS\NCMEC\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use USIPS\NCMEC\SubmissionHolds;

class SubmissionHoldsTest extends TestCase
{
    private PDO $pdo;
    private object $database;
    private SubmissionHolds $holds;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE xf_addon (addon_id TEXT PRIMARY KEY, active INTEGER)',
            'CREATE TABLE xf_data_registry (data_key TEXT PRIMARY KEY, data_value BLOB)',
            'CREATE TABLE xf_option (option_id TEXT PRIMARY KEY, option_value TEXT)',
            'CREATE TABLE xf_user (user_id INTEGER PRIMARY KEY)',
            'CREATE TABLE xf_thread (thread_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_post (post_id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_conversation_master (conversation_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_conversation_message (message_id INTEGER PRIMARY KEY, conversation_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_conversation_recipient (conversation_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_attachment_data (data_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_attachment (attachment_id INTEGER PRIMARY KEY, data_id INTEGER, content_type TEXT, content_id INTEGER)',
            'CREATE TABLE xf_report (content_type TEXT, content_id INTEGER, report_state TEXT)',
        ] as $sql)
        {
            $this->pdo->exec($sql);
        }
        $this->pdo->exec("INSERT INTO xf_addon VALUES ('HappyBoard/Misc', 1)");
        $this->pdo->exec("INSERT INTO xf_option VALUES ('hbLitigationThreadIds', ''), ('hbLitigationUserIds', '')");
        $this->pdo->exec('INSERT INTO xf_user VALUES (1), (2), (3), (4), (5), (6), (7), (8)');
        $this->pdo->exec('INSERT INTO xf_thread VALUES (10, 1), (11, 3)');
        $this->pdo->exec('INSERT INTO xf_post VALUES (100, 10, 1), (101, 10, 2), (102, 11, 3)');
        $this->pdo->exec('INSERT INTO xf_conversation_master VALUES (20, 4)');
        $this->pdo->exec('INSERT INTO xf_conversation_message VALUES (200, 20, 4), (201, 20, 5)');
        $this->pdo->exec('INSERT INTO xf_conversation_recipient VALUES (20, 4), (20, 6)');
        $this->pdo->exec('INSERT INTO xf_attachment_data VALUES (2000, 7), (2001, 8)');
        $this->pdo->exec("INSERT INTO xf_attachment VALUES (1000, 2000, 'post', 101), (1001, 2001, 'conversation_message', 201)");

        $this->database = new class($this->pdo)
        {
            public array $queries = [];
            public bool $failSchema = false;

            public function __construct(private PDO $pdo) {}

            private function statement(string $sql, $params)
            {
                $this->queries[] = $sql;
                $sql = preg_replace('/\s+LOCK IN SHARE MODE\s*$/i', '', $sql);
                $statement = $this->pdo->prepare($sql);
                $statement->execute(is_array($params) ? $params : [$params]);
                return $statement;
            }

            public function fetchOne(string $sql, $params = [])
            {
                return $this->statement($sql, $params)->fetchColumn();
            }

            public function fetchRow(string $sql, $params = [])
            {
                return $this->statement($sql, $params)->fetch(PDO::FETCH_ASSOC);
            }

            public function fetchAll(string $sql, $params = []): array
            {
                return $this->statement($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
            }

            public function getSchemaManager()
            {
                if ($this->failSchema)
                {
                    throw new \RuntimeException('Schema unavailable.');
                }
                return new class($this->pdo)
                {
                    public function __construct(private PDO $pdo) {}

                    public function tableExists(string $table): bool
                    {
                        $statement = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
                        $statement->execute([$table]);
                        return (bool) $statement->fetchColumn();
                    }

                    public function columnExists(string $table, string $column): bool
                    {
                        foreach ($this->pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $definition)
                        {
                            if ($definition['name'] === $column)
                            {
                                return true;
                            }
                        }
                        return false;
                    }
                };
            }
        };
        $this->holds = new SubmissionHolds($this->database);
    }

    private function option(string $name, ?string $value): void
    {
        $statement = $this->pdo->prepare('UPDATE xf_option SET option_value = ? WHERE option_id = ?');
        $statement->execute([$value, $name]);
    }

    private function dmcaSchema(bool $installed = true): void
    {
        $this->pdo->exec('CREATE TABLE xf_hb_dmca_content (dmca_id INTEGER, content_type TEXT, content_id INTEGER)');
        $this->pdo->exec('CREATE TABLE xf_hb_dmca_claim (dmca_id INTEGER PRIMARY KEY, status TEXT)');
        if ($installed)
        {
            $this->pdo->exec('CREATE TABLE xf_hb_dmca_document (document_id INTEGER PRIMARY KEY)');
            $this->pdo->exec("INSERT INTO xf_addon VALUES ('HappyBoard/Censorship', 0)");
        }
    }

    public function testUnheldContentAndMissingDataAreOrdinaryNoHoldOutcomes(): void
    {
        foreach ([['post', 100], ['thread', 10], ['conversation', 20], ['conversation_message', 200], ['user', 1], ['attachment', 1000]] as [$type, $id])
        {
            self::assertNull($this->holds->content($type, $id));
        }
        self::assertNull($this->holds->attachmentData(2000));
        self::assertNull($this->holds->attachmentData(9999));
        $this->pdo->exec('DROP TABLE xf_option');
        self::assertNull($this->holds->attachmentData(9999));
    }

    public function testMissingOptionsAreAllowedOnlyWhenTheirOwnerIsUninstalled(): void
    {
        $this->pdo->exec('DELETE FROM xf_option');
        self::assertSame('guard_error', $this->holds->content('post', 100));
        $this->pdo->exec("UPDATE xf_addon SET active = 0 WHERE addon_id = 'HappyBoard/Misc'");
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        $this->pdo->exec("DELETE FROM xf_addon WHERE addon_id = 'HappyBoard/Misc'");
        self::assertNull($this->holds->content('post', 100));
        self::assertNull($this->holds->attachmentData(2000));
    }

    public static function retainedBackups(): array
    {
        return [
            'former thread hold' => [serialize(['hbLitigationThreadIds' => '10', 'hbLitigationUserIds' => ''])],
            'former uploader hold' => [serialize(['hbLitigationThreadIds' => '', 'hbLitigationUserIds' => '7'])],
            'empty retained marker' => [serialize(['hbLitigationThreadIds' => '', 'hbLitigationUserIds' => ''])],
            'malformed payload' => ['malformed'],
            'malformed fields' => [serialize(['hbLitigationThreadIds' => 'nope', 'hbLitigationUserIds' => null])],
            'null payload' => [null],
        ];
    }

    #[DataProvider('retainedBackups')]
    public function testRetainedBackupMarkerBlocksCleanupAfterOwnerAndOptionsAreRemoved(?string $backup): void
    {
        $this->pdo->exec('DELETE FROM xf_option');
        $this->pdo->exec("DELETE FROM xf_addon WHERE addon_id = 'HappyBoard/Misc'");
        self::assertNull($this->holds->content('post', 101));
        $statement = $this->pdo->prepare("INSERT INTO xf_data_registry VALUES ('hbPruneLitigationBackup', ?)");
        $statement->execute([$backup]);
        self::assertSame('guard_error', $this->holds->content('post', 101));
        self::assertSame('guard_error', $this->holds->content('thread', 10));
        self::assertSame('guard_error', $this->holds->content('conversation_message', 201));
        self::assertSame('guard_error', $this->holds->content('user', 7));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        self::assertNull($this->holds->attachmentData(9999));
    }

    public function testRetainedMarkerCannotBeBypassedByStaleCurrentOptions(): void
    {
        $statement = $this->pdo->prepare("INSERT INTO xf_data_registry VALUES ('hbPruneLitigationBackup', ?)");
        $statement->execute([serialize(['hbLitigationThreadIds' => '10', 'hbLitigationUserIds' => '7'])]);
        // These current rows may be defaults imported by an interrupted reinstall.
        self::assertSame('guard_error', $this->holds->content('post', 101));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        $this->option('hbLitigationThreadIds', '11');
        $this->option('hbLitigationUserIds', '8');
        self::assertSame('guard_error', $this->holds->content('post', 101));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        $this->pdo->exec("DELETE FROM xf_data_registry WHERE data_key = 'hbPruneLitigationBackup'");
        self::assertNull($this->holds->content('post', 101));
        self::assertNull($this->holds->attachmentData(2000));
    }

    public static function malformedOptions(): array
    {
        return ['null' => [null], 'negative' => ['-1'], 'decimal' => ['1.5'], 'text' => ['1, nope'], 'overflow' => ['4294967296'], 'huge overflow' => ['99999999999999999999999999999999']];
    }

    #[DataProvider('malformedOptions')]
    public function testMalformedOptionsFailClosed(?string $value): void
    {
        $this->option('hbLitigationUserIds', $value);
        self::assertSame('guard_error', $this->holds->content('thread', 10));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
    }

    public function testCurrentOptionsCoverThreadAuthorsReplyAuthorsAndAttachedData(): void
    {
        self::assertNull($this->holds->content('post', 100));
        $this->option('hbLitigationThreadIds', "0, 0010\n10");
        self::assertSame('litigation_thread', $this->holds->content('post', 100));
        self::assertSame('litigation_thread', $this->holds->attachmentData(2000));
        $this->option('hbLitigationThreadIds', '');
        $this->option('hbLitigationUserIds', '2');
        self::assertSame('litigation_user', $this->holds->content('thread', 10));
        self::assertSame('litigation_user', $this->holds->content('post', 100));
        self::assertSame('litigation_user', $this->holds->content('post', 101));
        self::assertNull($this->holds->content('post', 102));
        $this->option('hbLitigationUserIds', '1');
        self::assertSame('litigation_user', $this->holds->content('thread', 10));
        self::assertSame('litigation_user', $this->holds->content('user', 1));
        $this->option('hbLitigationUserIds', '');
        self::assertNull($this->holds->content('thread', 10));
    }

    public static function conversationUsers(): array
    {
        return ['starter' => [4], 'message author' => [5], 'recipient' => [6]];
    }

    #[DataProvider('conversationUsers')]
    public function testConversationLegalHoldsIncludeAuthorsAndRecipients(int $userId): void
    {
        $this->option('hbLitigationUserIds', (string) $userId);
        self::assertSame('litigation_user', $this->holds->content('conversation', 20));
        self::assertSame('litigation_user', $this->holds->content('conversation_message', 200));
        self::assertSame('litigation_user', $this->holds->attachmentData(2001));
    }

    public function testUploaderHoldCoversUnattachedData(): void
    {
        $this->pdo->exec('DELETE FROM xf_attachment');
        $this->option('hbLitigationUserIds', '7');
        self::assertSame('litigation_user', $this->holds->attachmentData(2000));
        self::assertNull($this->holds->attachmentData(2001));
    }

    public function testEveryAttachmentSharingDataIsChecked(): void
    {
        $this->pdo->exec("UPDATE xf_attachment SET content_id = 102 WHERE attachment_id = 1000");
        $this->pdo->exec("INSERT INTO xf_attachment VALUES (1002, 2000, 'post', 101)");
        $this->option('hbLitigationThreadIds', '10');
        self::assertSame('litigation_thread', $this->holds->attachmentData(2000));
    }

    public static function reportTargets(): array
    {
        return [
            'exact post' => ['post', 101, 'post', 101, 2000],
            'thread' => ['thread', 10, 'post', 101, 2000],
            'thread reply' => ['post', 100, 'thread', 10, 2000],
            'conversation' => ['conversation', 20, 'conversation_message', 201, 2001],
            'conversation child' => ['conversation_message', 200, 'conversation', 20, 2001],
            'exact user' => ['user', 1, 'user', 1, null],
            'attachment' => ['attachment', 1000, 'attachment', 1000, 2000],
        ];
    }

    #[DataProvider('reportTargets')]
    public function testOpenOrAssignedReportsCoverExactAndChildContent(string $reportType, int $reportId, string $checkedType, int $checkedId, ?int $dataId): void
    {
        $statement = $this->pdo->prepare('INSERT INTO xf_report VALUES (?, ?, ?)');
        foreach (['open', 'assigned', 'resolved', 'rejected'] as $state)
        {
            $this->pdo->exec('DELETE FROM xf_report');
            $statement->execute([$reportType, $reportId, $state]);
            $expected = in_array($state, ['open', 'assigned'], true) ? 'report' : null;
            self::assertSame($expected, $this->holds->content($checkedType, $checkedId));
            if ($dataId !== null)
            {
                self::assertSame($expected, $this->holds->attachmentData($dataId));
            }
        }
    }

    public function testExactDataReportsCoverUnattachedData(): void
    {
        $this->pdo->exec('DELETE FROM xf_attachment');
        $this->pdo->exec("INSERT INTO xf_report VALUES ('attachment_data', 2000, 'assigned')");
        self::assertSame('report', $this->holds->attachmentData(2000));
        self::assertNull($this->holds->attachmentData(2001));
    }

    public static function dmcaStatuses(): array
    {
        return ['pending' => ['pending', 'dmca'], 'active' => ['active', 'dmca'], 'counter' => ['counter_filed', 'dmca'], 'litigation' => ['litigation', 'dmca'], 'hidden' => ['resolved_hidden', 'dmca'], 'unknown' => ['unexpected', 'dmca'], 'null' => [null, 'dmca'], 'restored' => ['restored', null], 'visible' => ['resolved_visible', null]];
    }

    #[DataProvider('dmcaStatuses')]
    public function testInactiveInstalledDmcaAndThreadSiblingMappingsRemainAuthoritative(?string $status, ?string $expected): void
    {
        $this->dmcaSchema();
        $statement = $this->pdo->prepare('INSERT INTO xf_hb_dmca_claim VALUES (1, ?)');
        $statement->execute([$status]);
        $this->pdo->exec("INSERT INTO xf_hb_dmca_content VALUES (1, 'post', 100)");
        self::assertSame($expected, $this->holds->content('post', 100));
        self::assertSame($expected, $this->holds->content('post', 101));
        self::assertSame($expected, $this->holds->content('thread', 10));
        self::assertSame($expected, $this->holds->attachmentData(2000));
        self::assertNull($this->holds->content('thread', 11));
    }

    public function testRetainedDmcaTablesAndOrphanMappingsFailClosed(): void
    {
        $this->dmcaSchema(false);
        $this->pdo->exec("INSERT INTO xf_hb_dmca_content VALUES (99, 'post', 101)");
        self::assertSame('dmca', $this->holds->content('post', 101));
        self::assertSame('dmca', $this->holds->attachmentData(2000));
        $this->pdo->exec('DELETE FROM xf_hb_dmca_content');
        self::assertNull($this->holds->content('post', 101));
    }

    public static function partialDmcaSchemas(): array
    {
        return [
            'installed absent' => ["INSERT INTO xf_addon VALUES ('HappyBoard/Censorship', 1)"],
            'content only' => ['CREATE TABLE xf_hb_dmca_content (dmca_id INTEGER, content_type TEXT, content_id INTEGER)'],
            'claim only' => ['CREATE TABLE xf_hb_dmca_claim (dmca_id INTEGER, status TEXT)'],
            'document only' => ['CREATE TABLE xf_hb_dmca_document (document_id INTEGER)'],
            'missing columns' => ['CREATE TABLE xf_hb_dmca_content (dmca_id INTEGER); CREATE TABLE xf_hb_dmca_claim (dmca_id INTEGER, status TEXT)'],
            'installed missing document' => ["INSERT INTO xf_addon VALUES ('HappyBoard/Censorship', 0); CREATE TABLE xf_hb_dmca_content (dmca_id INTEGER, content_type TEXT, content_id INTEGER); CREATE TABLE xf_hb_dmca_claim (dmca_id INTEGER, status TEXT)"],
        ];
    }

    #[DataProvider('partialDmcaSchemas')]
    public function testPartialDmcaSchemaFailsClosed(string $sql): void
    {
        $this->pdo->exec($sql);
        self::assertSame('guard_error', $this->holds->content('thread', 10));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
    }

    public function testSqlAndSchemaFailuresCannotAuthorizeCleanup(): void
    {
        $this->database->failSchema = true;
        self::assertSame('guard_error', $this->holds->content('post', 100));
        $this->database->failSchema = false;
        $this->pdo->exec('DROP TABLE xf_report');
        self::assertSame('guard_error', $this->holds->content('post', 100));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
    }

    public function testMissingCoreRegistryCannotAuthorizeCleanup(): void
    {
        $this->pdo->exec('DROP TABLE xf_data_registry');
        self::assertSame('guard_error', $this->holds->content('post', 101));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
    }

    public static function missingAttachedContent(): array
    {
        return [
            'post deleted' => ['DELETE FROM xf_post WHERE post_id = 101', 1000, 2000],
            'post thread deleted' => ['DELETE FROM xf_thread WHERE thread_id = 10', 1000, 2000],
            'message deleted' => ['DELETE FROM xf_conversation_message WHERE message_id = 201', 1001, 2001],
            'message conversation deleted' => ['DELETE FROM xf_conversation_master WHERE conversation_id = 20', 1001, 2001],
            'direct thread deleted' => ["UPDATE xf_attachment SET content_type = 'thread', content_id = 99 WHERE attachment_id = 1000", 1000, 2000],
            'direct conversation deleted' => ["UPDATE xf_attachment SET content_type = 'conversation', content_id = 99 WHERE attachment_id = 1000", 1000, 2000],
            'direct user deleted' => ["UPDATE xf_attachment SET content_type = 'user', content_id = 99 WHERE attachment_id = 1000", 1000, 2000],
        ];
    }

    #[DataProvider('missingAttachedContent')]
    public function testDanglingAttachmentsRetainDataWhenTheirOwnerOrParentIsMissing(string $sql, int $attachmentId, int $dataId): void
    {
        $this->pdo->exec($sql);
        self::assertSame('guard_error', $this->holds->content('attachment', $attachmentId));
        self::assertSame('guard_error', $this->holds->attachmentData($dataId));
    }

    public function testUnrecognizedLinkedContentAndInvalidIdsFailClosed(): void
    {
        $this->pdo->exec("UPDATE xf_attachment SET content_type = 'unsupported' WHERE attachment_id = 1000");
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        self::assertSame('guard_error', $this->holds->content('unsupported', 1));
        self::assertSame('guard_error', $this->holds->content('post', 0));
        self::assertSame('guard_error', $this->holds->attachmentData(-1));
    }

    public function testSourceIncidentAssociationsAreOutsideThisIndependentGuard(): void
    {
        $this->pdo->exec('CREATE TABLE xf_usips_ncmec_incident_content (content_type TEXT, content_id INTEGER)');
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_content VALUES ('post', 101), ('attachment_data', 2000)");
        self::assertNull($this->holds->content('post', 101));
        self::assertNull($this->holds->attachmentData(2000));
    }

    public function testEverySafetyDataReadUsesCurrentLockingSql(): void
    {
        $this->option('hbLitigationUserIds', '99');
        $this->dmcaSchema();
        $this->holds->content('thread', 10);
        $this->holds->content('post', 100);
        $this->holds->content('conversation_message', 200);
        $this->holds->content('user', 1);
        $this->holds->attachmentData(2000);
        $this->holds->attachmentData(2001);
        $statement = $this->pdo->prepare("INSERT INTO xf_data_registry VALUES ('hbPruneLitigationBackup', ?)");
        $statement->execute(['malformed']);
        self::assertSame('guard_error', $this->holds->content('post', 101));
        self::assertSame('guard_error', $this->holds->attachmentData(2000));
        self::assertNotEmpty($this->database->queries);
        foreach ($this->database->queries as $sql)
        {
            self::assertMatchesRegularExpression('/LOCK IN SHARE MODE\s*$/', $sql);
        }
    }
}
