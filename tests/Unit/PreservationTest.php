<?php

namespace USIPS\NCMEC\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use USIPS\NCMEC\Preservation;

class PreservationTest extends TestCase
{
    private PDO $pdo;
    private Preservation $preservation;
    private object $database;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ([
            'CREATE TABLE xf_addon (addon_id TEXT PRIMARY KEY, active INTEGER)',
            'CREATE TABLE xf_thread (thread_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_post (post_id INTEGER PRIMARY KEY, thread_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_conversation_message (message_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_attachment (attachment_id INTEGER PRIMARY KEY, data_id INTEGER, content_type TEXT, content_id INTEGER)',
            'CREATE TABLE xf_attachment_data (data_id INTEGER PRIMARY KEY, user_id INTEGER, attach_count INTEGER DEFAULT 0, usips_ncmec_incident_count INTEGER DEFAULT 0)',
            'CREATE TABLE xf_usips_ncmec_incident (incident_id INTEGER PRIMARY KEY, submitted_on INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_user (incident_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_content (incident_id INTEGER, content_type TEXT, content_id INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_attachment_data (incident_id INTEGER, data_id INTEGER)',
        ] AS $sql)
        {
            $this->pdo->exec($sql);
        }

        $this->pdo->exec('INSERT INTO xf_thread VALUES (10, 1), (11, 2)');
        $this->pdo->exec('INSERT INTO xf_post VALUES (100, 10, 1), (101, 10, 2), (102, 11, 3)');
        $this->pdo->exec("INSERT INTO xf_attachment VALUES (1000, 2000, 'post', 101)");
        $this->pdo->exec('INSERT INTO xf_attachment_data VALUES (2000, 3, 1, 0)');
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident VALUES (1, NULL), (2, 1790856000)');

        $database = new class($this->pdo)
        {
            public array $queries = [];

            public function __construct(private PDO $pdo) {}

            public function fetchOne(string $sql, $params = [])
            {
                $this->queries[] = $sql;
                $sql = preg_replace('/\s+LOCK IN SHARE MODE\s*$/i', '', $sql);
                $statement = $this->pdo->prepare($sql);
                $statement->execute(is_array($params) ? $params : [$params]);
                return $statement->fetchColumn();
            }

            public function fetchAllColumn(string $sql, $params = []): array
            {
                $this->queries[] = $sql;
                $sql = preg_replace('/\s+LOCK IN SHARE MODE\s*$/i', '', $sql);
                $statement = $this->pdo->prepare($sql);
                $statement->execute(is_array($params) ? $params : [$params]);
                return $statement->fetchAll(PDO::FETCH_COLUMN);
            }

            public function fetchAll(string $sql, $params = []): array
            {
                $this->queries[] = $sql;
                $sql = preg_replace('/\s+LOCK IN SHARE MODE\s*$/i', '', $sql);
                $statement = $this->pdo->prepare($sql);
                $statement->execute(is_array($params) ? $params : [$params]);
                return $statement->fetchAll(PDO::FETCH_ASSOC);
            }
        };
        $this->database = $database;
        $this->preservation = new Preservation($database);
    }

    public static function incidentStates(): array
    {
        return ['unsubmitted' => [1], 'submitted' => [2]];
    }

    #[DataProvider('incidentStates')]
    public function testReplyAuthorPreservesWholeThread(int $incidentId): void
    {
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_user VALUES ($incidentId, 2)");

        self::assertTrue($this->preservation->isUserPreserved(2));
        self::assertTrue($this->preservation->isThreadPreserved(10));
        self::assertFalse($this->preservation->isUserPreserved(1));
        self::assertFalse($this->preservation->isThreadPreserved(12));
    }

    public static function threadEvidence(): array
    {
        return [
            'starter' => ['INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 1)'],
            'legacy thread content' => ["INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'thread', 10)"],
            'reply content' => ["INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'post', 101)"],
            'attachment content' => ["INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'attachment', 1000)"],
            'attachment data content' => ["INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'attachment_data', 2000)"],
            'attachment association without count' => ['INSERT INTO xf_usips_ncmec_incident_attachment_data VALUES (1, 2000)'],
            'attachment count without association' => ['UPDATE xf_attachment_data SET usips_ncmec_incident_count = 1 WHERE data_id = 2000'],
            'attachment uploader' => ['INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 3)'],
        ];
    }

    #[DataProvider('threadEvidence')]
    public function testEveryEvidenceSourceBlocksThreadCascade(string $evidenceSql): void
    {
        self::assertFalse($this->preservation->isThreadPreserved(10));
        $this->pdo->exec($evidenceSql);
        self::assertTrue($this->preservation->isThreadPreserved(10));
    }

    public function testAddingIncidentAssociationAfterEarlierReadTakesEffect(): void
    {
        self::assertFalse($this->preservation->isUserPreserved(2));
        self::assertFalse($this->preservation->isThreadPreserved(10));
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 2)');
        self::assertTrue($this->preservation->isUserPreserved(2));
        self::assertTrue($this->preservation->isThreadPreserved(10));
    }

    public function testGuestAssociationDoesNotPreserveAllGuestContent(): void
    {
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 0)');
        $this->pdo->exec('UPDATE xf_thread SET user_id = 0');
        $this->pdo->exec('UPDATE xf_post SET user_id = 0');
        $this->pdo->exec('UPDATE xf_attachment_data SET user_id = 0');

        self::assertFalse($this->preservation->isUserPreserved(0));
        self::assertFalse($this->preservation->isThreadPreserved(10));
        self::assertFalse($this->preservation->isAttachmentDataPreserved(2000));
    }

    public function testUnsubmittedContentPreservesAttachmentRegardlessOfUploader(): void
    {
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'post', 101)");

        self::assertTrue($this->preservation->isAttachmentPreserved(1000, 2000, 'post', 101));
        self::assertFalse($this->preservation->isAttachmentDataPreserved(2000));
    }

    public function testPreservedReplyAuthorPreservesItsAttachment(): void
    {
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 2)');
        self::assertTrue($this->preservation->isAttachmentPreserved(1000, 2000, 'post', 101));
    }

    public function testDataDeletionPreservesIncidentContentEvenWithDifferentUploaderAndNoCount(): void
    {
        self::assertFalse($this->preservation->isAttachmentDataAndContentPreserved(2000));
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'post', 101)");
        self::assertTrue($this->preservation->isAttachmentDataAndContentPreserved(2000));
        self::assertFalse($this->preservation->isAttachmentDataPreserved(2000));
    }

    public function testPreservedMessageAuthorPreservesItsAttachment(): void
    {
        $this->pdo->exec('INSERT INTO xf_conversation_message VALUES (300, 2)');
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 2)');
        self::assertTrue($this->preservation->isAttachmentPreserved(1001, 2000, 'conversation_message', 300));
    }

    public function testUnusedCleanupDoesNotStarveBehindPreservedRows(): void
    {
        $insert = $this->pdo->prepare('INSERT INTO xf_attachment_data VALUES (?, 1, 0, 1)');
        for ($dataId = 1; $dataId <= 1001; $dataId++)
        {
            $insert->execute([$dataId]);
        }
        $this->pdo->exec('INSERT INTO xf_attachment_data VALUES (3000, 1, 0, 0), (3001, 2, 0, 0), (3002, 3, 0, 0), (3003, 1, 0, 0)');
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 2)');
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_attachment_data VALUES (1, 3002)');
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'attachment_data', 3003)");

        self::assertSame([3000], $this->preservation->getUnusedAttachmentDataIds());
        self::assertTrue($this->preservation->isAttachmentDataPreserved(1));
        self::assertTrue($this->preservation->isAttachmentDataPreserved(3001));
        self::assertTrue($this->preservation->isAttachmentDataPreserved(3002));
        self::assertTrue($this->preservation->isAttachmentDataPreserved(3003));
    }

    public function testRemovingAssociationAfterEarlierReadReleasesData(): void
    {
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_attachment_data VALUES (1, 2000)');
        self::assertTrue($this->preservation->isAttachmentDataPreserved(2000));
        $this->pdo->exec('DELETE FROM xf_usips_ncmec_incident_attachment_data');
        self::assertFalse($this->preservation->isAttachmentDataPreserved(2000));
    }

    public function testAllDeletionChecksUseCurrentLockingReads(): void
    {
        $this->preservation->isThreadPreserved(10);
        $this->preservation->isUserPreserved(2);
        $this->preservation->isAttachmentPreserved(1000, 2000, 'post', 101);
        $this->preservation->getUnusedAttachmentDataIds();

        self::assertNotEmpty($this->database->queries);
        foreach ($this->database->queries AS $sql)
        {
            self::assertMatchesRegularExpression('/LOCK IN SHARE MODE\s*$/', $sql);
        }
    }
}
