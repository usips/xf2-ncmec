<?php

namespace USIPS\NCMEC\Tests\Unit;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use USIPS\NCMEC\Preservation;

class ConversationPreservationTest extends TestCase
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
            'CREATE TABLE xf_conversation_master (conversation_id INTEGER PRIMARY KEY, user_id INTEGER)',
            'CREATE TABLE xf_conversation_recipient (conversation_id INTEGER, user_id INTEGER, recipient_state TEXT)',
            'CREATE TABLE xf_conversation_user (conversation_id INTEGER, owner_user_id INTEGER)',
            'CREATE TABLE xf_conversation_message (message_id INTEGER PRIMARY KEY, conversation_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_attachment (attachment_id INTEGER PRIMARY KEY, data_id INTEGER, content_type TEXT, content_id INTEGER)',
            'CREATE TABLE xf_attachment_data (data_id INTEGER PRIMARY KEY, user_id INTEGER, usips_ncmec_incident_count INTEGER DEFAULT 0)',
            'CREATE TABLE xf_usips_ncmec_incident (incident_id INTEGER PRIMARY KEY, submitted_on INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_user (incident_id INTEGER, user_id INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_content (incident_id INTEGER, content_type TEXT, content_id INTEGER)',
            'CREATE TABLE xf_usips_ncmec_incident_attachment_data (incident_id INTEGER, data_id INTEGER)',
        ] AS $sql)
        {
            $this->pdo->exec($sql);
        }

        $this->pdo->exec('INSERT INTO xf_conversation_master VALUES (10, 1), (11, 5)');
        $this->pdo->exec("INSERT INTO xf_conversation_recipient VALUES (10, 2, 'deleted'), (11, 5, 'active')");
        $this->pdo->exec('INSERT INTO xf_conversation_user VALUES (10, 2), (10, 6), (11, 5)');
        $this->pdo->exec('INSERT INTO xf_conversation_message VALUES (100, 10, 1), (101, 10, 3), (102, 11, 5)');
        $this->pdo->exec("INSERT INTO xf_attachment VALUES (1000, 2000, 'conversation_message', 101)");
        $this->pdo->exec('INSERT INTO xf_attachment_data VALUES (2000, 4, 0)');
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident VALUES (1, NULL), (2, 1790856000)');

        $this->database = new class($this->pdo)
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
        };
        $this->preservation = new Preservation($this->database);
    }

    public static function conversationEvidence(): array
    {
        $cases = [
            'starter' => 'INSERT INTO xf_usips_ncmec_incident_user VALUES (%d, 1)',
            'recipient who left' => 'INSERT INTO xf_usips_ncmec_incident_user VALUES (%d, 2)',
            'retained conversation user' => 'INSERT INTO xf_usips_ncmec_incident_user VALUES (%d, 6)',
            'message author' => 'INSERT INTO xf_usips_ncmec_incident_user VALUES (%d, 3)',
            'conversation content' => "INSERT INTO xf_usips_ncmec_incident_content VALUES (%d, 'conversation', 10)",
            'message content' => "INSERT INTO xf_usips_ncmec_incident_content VALUES (%d, 'conversation_message', 101)",
            'attachment content' => "INSERT INTO xf_usips_ncmec_incident_content VALUES (%d, 'attachment', 1000)",
            'attachment data content' => "INSERT INTO xf_usips_ncmec_incident_content VALUES (%d, 'attachment_data', 2000)",
            'attachment association without count' => 'INSERT INTO xf_usips_ncmec_incident_attachment_data VALUES (%d, 2000)',
            'attachment uploader' => 'INSERT INTO xf_usips_ncmec_incident_user VALUES (%d, 4)',
        ];
        $result = [];
        foreach (['unsubmitted' => 1, 'submitted' => 2] AS $state => $incidentId)
        {
            foreach ($cases AS $name => $sql)
            {
                $result[$state . ' ' . $name] = [sprintf($sql, $incidentId)];
            }
        }
        $result['attachment count without association'] = [
            'UPDATE xf_attachment_data SET usips_ncmec_incident_count = 1 WHERE data_id = 2000',
        ];
        $result['retained user association without incident row'] = [
            'INSERT INTO xf_usips_ncmec_incident_user VALUES (999, 3)',
        ];
        return $result;
    }

    #[DataProvider('conversationEvidence')]
    public function testEveryEvidenceSourceBlocksConversationCascade(string $evidenceSql): void
    {
        self::assertFalse($this->preservation->isConversationPreserved(10));
        $this->pdo->exec($evidenceSql);
        self::assertTrue($this->preservation->isConversationPreserved(10));
        self::assertFalse($this->preservation->isConversationPreserved(11));
    }

    public function testGuestAssociationDoesNotPreserveEveryGuestConversation(): void
    {
        $this->pdo->exec('INSERT INTO xf_usips_ncmec_incident_user VALUES (1, 0)');
        foreach (['xf_conversation_master', 'xf_conversation_recipient', 'xf_conversation_message', 'xf_attachment_data'] AS $table)
        {
            $this->pdo->exec('UPDATE ' . $table . ' SET user_id = 0');
        }
        $this->pdo->exec('UPDATE xf_conversation_user SET owner_user_id = 0');

        self::assertFalse($this->preservation->isConversationPreserved(10));
        self::assertFalse($this->preservation->isConversationPreserved(11));
    }

    public function testAssociationChangesAfterEarlierReadTakeEffect(): void
    {
        self::assertFalse($this->preservation->isConversationPreserved(10));
        $this->pdo->exec("INSERT INTO xf_usips_ncmec_incident_content VALUES (1, 'conversation_message', 101)");
        self::assertTrue($this->preservation->isConversationPreserved(10));
        $this->pdo->exec('DELETE FROM xf_usips_ncmec_incident_content');
        self::assertFalse($this->preservation->isConversationPreserved(10));
    }

    public function testConversationChecksUseCurrentLockingReads(): void
    {
        self::assertFalse($this->preservation->isConversationPreserved(10));
        self::assertNotEmpty($this->database->queries);
        foreach ($this->database->queries AS $sql)
        {
            self::assertMatchesRegularExpression('/LOCK IN SHARE MODE\s*$/', $sql);
        }
    }

    public function testInvalidConversationIdsDoNotQueryOrPreserve(): void
    {
        self::assertFalse($this->preservation->isConversationPreserved(0));
        self::assertFalse($this->preservation->isConversationPreserved(-1));
        self::assertSame([], $this->database->queries);
    }
}
