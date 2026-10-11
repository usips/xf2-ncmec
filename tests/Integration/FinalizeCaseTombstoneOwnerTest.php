<?php

namespace USIPS\NCMEC\Tests\Integration;

use USIPS\NCMEC\Entity\CaseFile;
use USIPS\NCMEC\Job\FinalizeCase;
use USIPS\NCMEC\Service\Incident\AttachmentManager;
use USIPS\NCMEC\Service\Incident\Creator;

final class TerminalLockFinalizeCase extends FinalizeCase
{
    public $terminalLockCallback;

    protected function onTerminalCoverageLockAcquired(CaseFile $case): void
    {
        if ($this->terminalLockCallback)
        {
            ($this->terminalLockCallback)($case);
        }
    }
}

/** Injects a post-insert failure from the attachment entity's _postSave path. */
final class ErrorAfterIncidentAttachmentManager extends AttachmentManager
{
    public static bool $throwAfterCountUpdate = false;

    public function updateIncidentCount($dataId)
    {
        parent::updateIncidentCount($dataId);
        if (self::$throwAfterCountUpdate)
        {
            self::$throwAfterCountUpdate = false;
            throw new \Error('injected attachment entity post-save Error');
        }
    }
}

/** Supplies an ordered user-content batch and rejects its first item once. */
final class OneItemFailureIncidentCreator extends Creator
{
    public static int $failedPostId = 0;
    public static int $successfulPostId = 0;
    public static bool $failNextContentItem = false;
    public static int $injectedFailureCount = 0;

    public function collectUserContentWithinTimeLimit($userId, ?int $timeLimitSeconds = null)
    {
        $username = (string)\XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', (int)$userId);

        return array_map(static function (int $postId) use ($userId, $username): array
        {
            return [
                'content_type' => 'post',
                'content_id' => $postId,
                'user_id' => (int)$userId,
                'username' => $username,
            ];
        }, array_values(array_filter([self::$failedPostId, self::$successfulPostId])));
    }

    protected function withAssociationItemTransaction(callable $callback)
    {
        return parent::withAssociationItemTransaction(function () use ($callback)
        {
            if (self::$failNextContentItem)
            {
                self::$failNextContentItem = false;
                self::$injectedFailureCount++;
                throw new \XF\PrintableException('injected per-item validation failure');
            }

            return $callback();
        });
    }
}

final class FinalizeCaseTombstoneOwnerTest extends RuntimeTestCase
{
    public static function tombstonedEvidenceCases(): array
    {
        return [
            'content only, per-user report' => ['content', false],
            'content only, combined report' => ['content', true],
            'attachment owner, per-user report' => ['attachment', false],
            'attachment owner, combined report' => ['attachment', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tombstonedEvidenceCases')]
    public function testTombstonedPseudonymEvidenceHaltsBeforeSubmissionOrCleanup(string $evidenceType, bool $combined): void
    {
        self::assertTrue(\XF::db()->getSchemaManager()->tableExists('xf_hb_pseudonym_post'));
        self::assertTrue(\XF::db()->getSchemaManager()->tableExists('xf_hb_pseudonym_attachment_owner'));

        $fixture = $this->caseFixture();
        if ($combined)
        {
            $this->singleReport($fixture);
        }

        $liveThread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $liveThread['post_id']);

        $ownerId = $this->subject();
        $ownerName = (string)\XF::db()->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $ownerId);
        $liveDataId = 0;
        $livePath = '';
        $tombstonedDataId = 0;
        $tombstonedPath = '';

        if ($evidenceType === 'content')
        {
            $pseudonymThread = $this->thread(['user_id' => 0]);
            $this->insert('xf_hb_pseudonym_post', [
                'post_id' => $pseudonymThread['post_id'],
                'thread_id' => $pseudonymThread['thread_id'],
                'pseudo_id' => 321,
                'avatar_set' => 'generic',
                'real_user_id' => $ownerId,
                'create_date' => \XF::$time,
            ]);

            $this->tombstone($ownerId);
            $this->creator($fixture['incident_id'])->associateContentByIds([
                ['content_type' => 'post', 'content_id' => $pseudonymThread['post_id'], 'user_id' => 0, 'username' => 'Orange Cow'],
            ]);

            $tombstonedPostId = $pseudonymThread['post_id'];
            $tombstonedThreadId = $pseudonymThread['thread_id'];
            $content = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $tombstonedPostId]);
            self::assertNotEmpty($content, 'The deleted pseudonym owner must remain attached to its incident evidence.');
            self::assertSame($ownerId, (int)$content['user_id']);
            self::assertSame('[deleted #' . $ownerId . ']', $content['username']);
        }
        else
        {
            $liveDataId = $this->evidence($fixture);
            $livePath = $this->evidencePath($liveDataId);
            $tombstonedDataId = $this->evidence($fixture);
            $tombstonedPath = $this->evidencePath($tombstonedDataId);

            \XF::db()->delete('xf_usips_ncmec_incident_attachment_data',
                'incident_id = ? AND data_id = ?', [$fixture['incident_id'], $tombstonedDataId]);
            \XF::db()->update('xf_attachment_data', ['user_id' => $ownerId], 'data_id = ?', $tombstonedDataId);
            $this->insert('xf_hb_pseudonym_attachment_owner', [
                'data_id' => $tombstonedDataId,
                'real_user_id' => $ownerId,
                'create_date' => \XF::$time,
            ]);

            $this->tombstone($ownerId);
            $this->creator($fixture['incident_id'])->associateAttachmentsByDataIds([$tombstonedDataId]);

            $attachment = \XF::db()->fetchRow('SELECT * FROM xf_usips_ncmec_incident_attachment_data
                WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $tombstonedDataId]);
            self::assertNotEmpty($attachment, 'The deleted pseudonym uploader must remain attached to its evidence.');
            self::assertSame($ownerId, (int)$attachment['user_id']);
            self::assertSame('[deleted #' . $ownerId . ']', $attachment['username']);
        }

        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $ownerId]),
            'A deleted owner must not be made into a report subject.');

        $errorLogBefore = (int)\XF::db()->fetchOne('SELECT COALESCE(MAX(error_id), 0) FROM xf_error_log');
        $this->runJob($fixture['case_id']);

        self::assertSame(0, $this->client->submitCalls, 'The intercepted API must not receive a report with unverifiable owner coverage.');
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));

        $case = \XF::db()->fetchRow('SELECT finalized_on, submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']);
        self::assertGreaterThan(0, (int)$case['finalized_on']);
        self::assertNull($case['submitted_on'], 'The case must remain finalized but not submitted.');
        $incident = \XF::db()->fetchRow('SELECT finalized_on, submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']);
        self::assertNull($incident['finalized_on']);
        self::assertNull($incident['submitted_on']);

        self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $liveThread['thread_id']));
        self::assertSame('visible', \XF::db()->fetchOne('SELECT message_state FROM xf_post WHERE post_id = ?', $liveThread['post_id']));

        if ($evidenceType === 'content')
        {
            self::assertSame('visible', \XF::db()->fetchOne('SELECT discussion_state FROM xf_thread WHERE thread_id = ?', $tombstonedThreadId));
            self::assertSame('visible', \XF::db()->fetchOne('SELECT message_state FROM xf_post WHERE post_id = ?', $tombstonedPostId));
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $tombstonedPostId]));
        }
        else
        {
            $this->assertEvidenceRetained($fixture, $liveDataId, $livePath);
            $this->assertEvidenceRetained($fixture, $tombstonedDataId, $tombstonedPath);
        }

        $diagnostic = (string)\XF::db()->fetchOne('SELECT message FROM xf_error_log
            WHERE error_id > ? ORDER BY error_id DESC LIMIT 1', $errorLogBefore);
        self::assertNotSame('', $diagnostic, 'Finalization must leave an operator error-log entry.');
        self::assertStringContainsString('details withheld', $diagnostic,
            'The pseudonymous request redactor must keep the error generic.');
        self::assertStringNotContainsString($ownerName, $diagnostic);
        self::assertStringNotContainsString('[deleted #' . $ownerId . ']', $diagnostic);
        self::assertStringNotContainsString((string)$ownerId, $diagnostic,
            'The operator diagnostic must not expose the deleted owner id.');
    }

    public function testHaltedCaseRejectsGenericDisassociationAndStillHaltsOnRetry(): void
    {
        $fixture = $this->caseFixture();
        $liveThread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $liveThread['post_id']);

        $ownerId = $this->subject();
        $pseudonymThread = $this->thread(['user_id' => 0]);
        $this->insert('xf_hb_pseudonym_post', [
            'post_id' => $pseudonymThread['post_id'],
            'thread_id' => $pseudonymThread['thread_id'],
            'pseudo_id' => 987,
            'avatar_set' => 'generic',
            'real_user_id' => $ownerId,
            'create_date' => \XF::$time,
        ]);

        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        \XF::db()->delete('xf_usips_ncmec_incident_attachment_data',
            'incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]);
        \XF::db()->update('xf_attachment_data', ['user_id' => $ownerId], 'data_id = ?', $dataId);
        $this->insert('xf_hb_pseudonym_attachment_owner', [
            'data_id' => $dataId,
            'real_user_id' => $ownerId,
            'create_date' => \XF::$time,
        ]);

        $this->tombstone($ownerId);
        $creator = $this->creator($fixture['incident_id']);
        $creator->associateContentByIds([[
            'content_type' => 'post',
            'content_id' => $pseudonymThread['post_id'],
            'user_id' => 0,
            'username' => 'Orange Cow',
        ]]);
        $creator->associateAttachmentsByDataIds([$dataId]);

        self::assertSame($ownerId, (int)\XF::db()->fetchOne('SELECT user_id FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $pseudonymThread['post_id']]));
        self::assertSame($ownerId, (int)\XF::db()->fetchOne('SELECT user_id FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));

        $this->runJob($fixture['case_id']);
        self::assertSame(0, $this->client->submitCalls, 'The tombstoned evidence must halt the case before any report is submitted.');

        foreach ([
            'content' => static function () use ($creator, $pseudonymThread): void
            {
                $creator->disassociateContent([['post', $pseudonymThread['post_id']]]);
            },
            'attachment' => static function () use ($creator, $dataId): void
            {
                $creator->disassociateAttachments([$dataId]);
            },
            'user' => static function () use ($creator, $fixture): void
            {
                $creator->disassociateUsers([$fixture['user_id']]);
            },
        ] as $kind => $remove)
        {
            try
            {
                $remove();
                self::fail('Generic ' . $kind . ' disassociation must remain closed after the case is finalized.');
            }
            catch (\USIPS\NCMEC\Exception\CaseClosedToChanges $e)
            {
                self::assertInstanceOf(\XF\PrintableException::class, $e);
            }
        }

        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $pseudonymThread['post_id']]));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_user
            WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $fixture['user_id']]));
        $this->assertEvidenceRetained($fixture, $dataId, $path);

        $this->runJob($fixture['case_id']);
        self::assertSame(0, $this->client->submitCalls, 'Retry must still halt on the retained tombstoned evidence.');
        self::assertSame(0, $this->client->finishCalls);
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_report WHERE case_id = ?', $fixture['case_id']));
        $case = \XF::db()->fetchRow('SELECT finalized_on, submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']);
        self::assertGreaterThan(0, (int)$case['finalized_on']);
        self::assertNull($case['submitted_on']);
        $this->assertEvidenceRetained($fixture, $dataId, $path);
    }

    public function testTerminalCoverageLockBlocksConcurrentTombstonedEvidenceAssociation(): void
    {
        $fixture = null;
        $threadIds = [];
        $ownerIds = [];
        $fixture = $this->caseFixture();
        $liveThread = $this->thread($fixture);
        $this->associateContent($fixture, 'post', $liveThread['post_id']);
        $threadIds[] = $liveThread['thread_id'];

        $ownerId = $this->subject();
        $ownerIds[] = $ownerId;
        $pseudonymThread = $this->thread(['user_id' => 0]);
        $threadIds[] = $pseudonymThread['thread_id'];
        $this->insert('xf_hb_pseudonym_post', [
            'post_id' => $pseudonymThread['post_id'],
            'thread_id' => $pseudonymThread['thread_id'],
            'pseudo_id' => 654,
            'avatar_set' => 'generic',
            'real_user_id' => $ownerId,
            'create_date' => \XF::$time,
        ]);
        $this->tombstone($ownerId);
        \XF::db()->commitAll();
        \XF::em()->clearEntityCache();

        $lockAttemptError = null;
        $lockAttemptElapsed = 0.0;
        $lockAttempted = false;
        $terminalLockCallback = function () use ($fixture, $pseudonymThread, $ownerId, &$lockAttemptError, &$lockAttemptElapsed, &$lockAttempted): void
        {
            $lockAttempted = true;
            $app = \XF::app();
            $primaryDb = $app->db();
            $config = $app->config();
            $dbConfig = $config['db'];
            $adapterClass = $dbConfig['adapterClass'];
            unset($dbConfig['adapterClass']);
            $secondDb = new $adapterClass($dbConfig, $config['fullUnicode']);
            $secondDb->query('SET SESSION innodb_lock_wait_timeout = 1');

            $container = $app->container();
            $containerWasLocked = $container->isLocked();
            $container->unlock();
            $container->set('db', $secondDb, false);
            if ($containerWasLocked)
            {
                $container->lock();
            }

            $started = microtime(true);
            try
            {
                $creator = $app->service('USIPS\\NCMEC:Incident\\Creator');
                $creator->setIncident($app->em()->find('USIPS\\NCMEC:Incident', $fixture['incident_id']));
                $creator->associateContentByIds([[
                    'content_type' => 'post',
                    'content_id' => $pseudonymThread['post_id'],
                    'user_id' => $ownerId,
                    'username' => '[deleted #' . $ownerId . ']',
                ]]);
            }
            catch (\Throwable $e)
            {
                $lockAttemptError = $e;
            }
            finally
            {
                $lockAttemptElapsed = microtime(true) - $started;
                $container->unlock();
                $container->set('db', $primaryDb, false);
                if ($containerWasLocked)
                {
                    $container->lock();
                }
                if ($secondDb->inTransaction())
                {
                    $secondDb->rollbackAll();
                }
            }
        };

        try
        {
            $this->runJobWithTerminalBarrier($fixture['case_id'], $terminalLockCallback);
            self::assertTrue($lockAttempted, 'The second writer must run while terminal coverage holds the case row.');
            self::assertNotNull($lockAttemptError, 'The case-row lock must reject a concurrent evidence association.');
            self::assertGreaterThan(0.5, $lockAttemptElapsed, 'The independent connection must wait on the finalizer lock.');
            self::assertStringContainsString('lock wait timeout', strtolower($lockAttemptError->getMessage()));
            self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $pseudonymThread['post_id']]));
            self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_case WHERE case_id = ?', $fixture['case_id']));
            self::assertGreaterThan(0, (int)\XF::db()->fetchOne('SELECT submitted_on FROM xf_usips_ncmec_incident WHERE incident_id = ?', $fixture['incident_id']));
            self::assertSame(1, $this->client->submitCalls);
            self::assertSame(1, $this->client->finishCalls);
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $liveThread['post_id']),
                'The first post remains because its incident export cannot authorize destroying an unrelated reply.');
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $liveThread['reply_id']),
                'Normal submission cleanup must preserve unrelated thread replies.');
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $liveThread['post_id']]),
                'The retained association remains available to the public finder privacy filter.');
            self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $pseudonymThread['post_id']),
                'The refused late evidence remains intact.');
        }
        finally
        {
            $this->cleanupCommittedFixture($fixture, $threadIds, $ownerIds);
        }
    }

    public function testNestedAssociationErrorRestoresTheCallersSavepointDepth(): void
    {
        $fixture = $this->caseFixture();
        $db = \XF::db();
        $depth = $this->savepointDepth($db);

        try
        {
            \USIPS\NCMEC\RecoveryDisposition::withIncidentAssociationTransaction(\XF::app(), $fixture['incident_id'], function () use ($db, $fixture): void
            {
                $db->beginTransaction();
                $db->insert('xf_usips_ncmec_incident_content', [
                    'incident_id' => $fixture['incident_id'],
                    'content_type' => 'post',
                    'content_id' => 987654321,
                    'user_id' => $fixture['user_id'],
                    'username' => 'NcmecFixture',
                ]);
                throw new \Error('injected nested association failure');
            });
            self::fail('The injected Error must escape the association boundary.');
        }
        catch (\Error $e)
        {
            self::assertSame('injected nested association failure', $e->getMessage());
        }

        self::assertTrue($db->inTransaction(), 'The RuntimeTestCase transaction belongs to the caller and must remain open.');
        self::assertSame($depth, $this->savepointDepth($db), 'Every helper-owned transaction/savepoint must be unwound.');
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_id = ?', [$fixture['incident_id'], 987654321]));
    }

    public function testUnexpectedOuterErrorAfterTypedBatchFailureRollsBackAllAssociationWrites(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $creator = $this->creator($fixture['incident_id']);
        $db = \XF::db();
        $depth = $this->savepointDepth($db);

        try
        {
            \USIPS\NCMEC\RecoveryDisposition::withIncidentAssociationTransaction(
                \XF::app(),
                $fixture['incident_id'],
                function () use ($creator, $fixture, $thread): void
                {
                    try
                    {
                        $creator->associateContentByIds([
                            [
                                'content_type' => str_repeat('x', 30),
                                'content_id' => 424242,
                                'user_id' => $fixture['user_id'],
                                'username' => 'BrokenItem',
                            ],
                            [
                                'content_type' => 'post',
                                'content_id' => $thread['post_id'],
                                'user_id' => 0,
                                'username' => '',
                            ],
                        ]);
                        self::fail('The typed batch failure must propagate to the outer caller.');
                    }
                    catch (\RuntimeException $e)
                    {
                        self::assertStringContainsString('association failed', $e->getMessage());
                    }

                    throw new \Error('injected failure after item aggregation');
                }
            );
            self::fail('The unexpected Error must escape and roll back the partial batch.');
        }
        catch (\Error $e)
        {
            self::assertSame('injected failure after item aggregation', $e->getMessage());
        }

        self::assertTrue($db->inTransaction(), 'The test-owned transaction must remain open.');
        self::assertSame($depth, $this->savepointDepth($db), 'The failed wrapper must leave no helper savepoint open.');
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $thread['post_id']]),
            'An unexpected later failure must roll back the otherwise-valid item.');

        // The discarded aggregate state must not contaminate the next operation.
        \XF::em()->clearEntityCache();
        $creator->associateContentByIds([[
            'content_type' => 'post',
            'content_id' => $thread['post_id'],
            'user_id' => 0,
            'username' => '',
        ]]);
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $thread['post_id']]));
    }

    public function testIncidentEntityPostSaveErrorUnwindsEveryOwnedSavepoint(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture, false);
        $db = \XF::db();
        $db->delete('xf_usips_ncmec_incident_attachment_data',
            'incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]);
        $db->update('xf_attachment_data', ['usips_ncmec_incident_count' => 0], 'data_id = ?', $dataId);
        $depth = $this->savepointDepth($db);

        $container = \XF::app()->container();
        $factories = (new \ReflectionProperty($container, 'factory'))->getValue($container);
        $originalServiceFactory = $factories['service'][0];
        $container->factory('service', function ($class, array $params, $serviceContainer) use ($originalServiceFactory)
        {
            $resolved = ltrim(\XF::stringToClass($class, '\\%s\\Service\\%s'), '\\');
            if ($resolved === 'USIPS\\NCMEC\\Service\\Incident\\AttachmentManager')
            {
                return new ErrorAfterIncidentAttachmentManager(\XF::app(), ...$params);
            }
            return $originalServiceFactory($class, $params, $serviceContainer);
        }, false);

        $error = null;
        try
        {
            ErrorAfterIncidentAttachmentManager::$throwAfterCountUpdate = true;
            $this->creator($fixture['incident_id'])->associateAttachmentsByDataIds([$dataId]);
        }
        catch (\Error $e)
        {
            $error = $e;
        }
        finally
        {
            ErrorAfterIncidentAttachmentManager::$throwAfterCountUpdate = false;
            $container->factory('service', $originalServiceFactory, false);
            \XF::em()->clearEntityCache();
        }

        self::assertNotNull($error, 'An Error raised after the entity INSERT must escape the per-item batch handling.');
        self::assertSame('injected attachment entity post-save Error', $error->getMessage());
        self::assertTrue($db->inTransaction(), 'The RuntimeTestCase transaction belongs to the caller.');
        self::assertSame($depth, $this->savepointDepth($db), 'Entity and association savepoints must all be unwound.');
        self::assertSame(0, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertSame(0, (int)$db->fetchOne('SELECT usips_ncmec_incident_count FROM xf_attachment_data WHERE data_id = ?', $dataId));
    }

    public function testUserCascadeKeepsFailedItemReportOpenAfterPartialBatch(): void
    {
        $fixture = $this->caseFixture();
        $successful = $this->thread($fixture);
        $failed = $this->thread($fixture);
        $reportId = $this->insert('xf_report', [
            'content_type' => 'post',
            'content_id' => $failed['post_id'],
            'content_user_id' => $fixture['user_id'],
            'content_info' => '',
            'first_report_date' => \XF::$time,
            'report_state' => 'open',
            'assigned_user_id' => 0,
            'last_modified_date' => \XF::$time,
        ]);

        $container = \XF::app()->container();
        $factories = (new \ReflectionProperty($container, 'factory'))->getValue($container);
        $originalServiceFactory = $factories['service'][0];
        $container->factory('service', function ($class, array $params, $serviceContainer) use ($originalServiceFactory)
        {
            $resolved = ltrim(\XF::stringToClass($class, '\\%s\\Service\\%s'), '\\');
            if ($resolved === 'USIPS\\NCMEC\\Service\\Incident\\Creator')
            {
                return new OneItemFailureIncidentCreator(\XF::app(), ...$params);
            }
            return $originalServiceFactory($class, $params, $serviceContainer);
        }, false);

        $failure = null;
        $injectedFailureCount = 0;
        try
        {
            OneItemFailureIncidentCreator::$failedPostId = $failed['post_id'];
            OneItemFailureIncidentCreator::$successfulPostId = $successful['post_id'];
            OneItemFailureIncidentCreator::$failNextContentItem = true;
            OneItemFailureIncidentCreator::$injectedFailureCount = 0;
            $creator = $this->creator($fixture['incident_id']);
            $creator->associateUserCascade($fixture['user_id'], 0, true, false);
        }
        catch (\RuntimeException $e)
        {
            $failure = $e;
        }
        finally
        {
            $injectedFailureCount = OneItemFailureIncidentCreator::$injectedFailureCount;
            OneItemFailureIncidentCreator::$failedPostId = 0;
            OneItemFailureIncidentCreator::$successfulPostId = 0;
            OneItemFailureIncidentCreator::$failNextContentItem = false;
            OneItemFailureIncidentCreator::$injectedFailureCount = 0;
            $container->factory('service', $originalServiceFactory, false);
        }

        self::assertInstanceOf(\USIPS\NCMEC\Exception\IncidentAssociationBatchFailure::class, $failure,
            'The actual Creator per-item loop must surface its aggregate after partial success.');
        self::assertSame(1, $injectedFailureCount,
            'The test must inject exactly one real per-item validation failure.');
        self::assertStringContainsString('association failed', $failure->getMessage());
        self::assertSame(1, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $successful['post_id']]));
        self::assertSame(0, (int)\XF::db()->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
            WHERE incident_id = ? AND content_type = ? AND content_id = ?',
            [$fixture['incident_id'], 'post', $failed['post_id']]));
        self::assertSame('open', \XF::db()->fetchOne('SELECT report_state FROM xf_report WHERE report_id = ?', $reportId),
            'The failed item must not be closed after the aggregate unwinds composed processing.');
    }

    public function testComposedAttachmentReplacementRollsBackEarlierRemovalOnLateFailure(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $db = \XF::db();
        $depth = $this->savepointDepth($db);
        $attachmentManager = \XF::app()->service('USIPS\\NCMEC:Incident\\AttachmentManager');

        try
        {
            \USIPS\NCMEC\RecoveryDisposition::withIncidentAssociationTransaction(
                \XF::app(),
                $fixture['incident_id'],
                function () use ($attachmentManager, $fixture, $dataId): void
                {
                    $attachmentManager->removeAttachmentFromIncident($fixture['incident_id'], $dataId);
                    throw new \RuntimeException('injected late replacement failure');
                }
            );
            self::fail('The injected late failure must escape the composed attachment edit.');
        }
        catch (\RuntimeException $e)
        {
            self::assertSame('injected late replacement failure', $e->getMessage());
        }

        self::assertTrue($db->inTransaction(), 'The outer RuntimeTestCase transaction belongs to the caller.');
        self::assertSame($depth, $this->savepointDepth($db));
        self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_attachment_data
            WHERE incident_id = ? AND data_id = ?', [$fixture['incident_id'], $dataId]));
        self::assertSame(1, (int)$db->fetchOne('SELECT usips_ncmec_incident_count FROM xf_attachment_data WHERE data_id = ?', $dataId));
    }

    public function testAttachmentUpdateEndpointDiffUsesCurrentRowsAfterConcurrentReplacement(): void
    {
        $fixture = $this->caseFixture();
        $thread = $this->thread($fixture);
        $oldDataId = $this->evidence($fixture, false);
        $newDataId = $this->evidence($fixture, false);
        $attachmentId = $this->insert('xf_attachment', [
            'data_id' => $newDataId,
            'content_type' => 'post',
            'content_id' => $thread['post_id'],
            'attach_date' => \XF::$time,
        ]);

        $primaryDb = \XF::db();
        $app = \XF::app();
        $primaryEm = $app->em();
        $primaryDb->delete('xf_usips_ncmec_incident_attachment_data',
            'incident_id = ? AND data_id = ?', [$fixture['incident_id'], $newDataId]);
        $primaryDb->update('xf_attachment_data', ['usips_ncmec_incident_count' => 0], 'data_id = ?', $newDataId);
        $primaryDb->commitAll();
        \XF::em()->clearEntityCache();

        $originalRequest = $app->request();
        $container = $app->container();
        $containerWasLocked = $container->isLocked();
        $secondDb = null;

        try
        {
            // Model request B already being inside a REPEATABLE READ
            // transaction when request A replaces the association.
            $primaryDb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primaryDb->beginTransaction();
            self::assertSame([$oldDataId], array_map('intval', $primaryDb->fetchAllColumn(
                'SELECT data_id FROM xf_usips_ncmec_incident_attachment_data
                WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $fixture['user_id']]
            )), 'The outer transaction must establish its snapshot while only the old association exists.');

            $config = $app->config();
            $dbConfig = $config['db'];
            $adapterClass = $dbConfig['adapterClass'];
            unset($dbConfig['adapterClass']);
            $secondDb = new $adapterClass($dbConfig, $config['fullUnicode']);
            $secondEm = new \XF\Mvc\Entity\Manager(
                $secondDb,
                $primaryEm->getValueFormatter(),
                $app->extension()
            );

            $container->unlock();
            $container->set('db', $secondDb, false);
            $container->set('em', $secondEm, false);
            if ($containerWasLocked)
            {
                $container->lock();
            }

            \USIPS\NCMEC\RecoveryDisposition::withIncidentAssociationTransaction(
                $app,
                $fixture['incident_id'],
                function () use ($app, $fixture, $oldDataId, $newDataId): void
                {
                    /** @var \USIPS\NCMEC\Service\Incident\AttachmentManager $attachmentManager */
                    $attachmentManager = $app->service('USIPS\\NCMEC:Incident\\AttachmentManager');
                    $attachmentManager->removeAttachmentFromIncident($fixture['incident_id'], $oldDataId);
                    $attachmentManager->addAttachmentToIncident(
                        $fixture['incident_id'], $newDataId, $fixture['user_id'], 'NcmecFixture'
                    );
                }
            );
            if ($secondDb->inTransaction())
            {
                self::fail('The replacement request must commit its complete association update.');
            }

            $container->unlock();
            $container->set('db', $primaryDb, false);
            $container->set('em', $primaryEm, false);
            if ($containerWasLocked)
            {
                $container->lock();
            }

            self::assertSame([$oldDataId], array_map('intval', $primaryDb->fetchAllColumn(
                'SELECT data_id FROM xf_usips_ncmec_incident_attachment_data
                WHERE incident_id = ? AND user_id = ?', [$fixture['incident_id'], $fixture['user_id']]
            )), 'The primary REPEATABLE READ snapshot must still see the old committed view.');
            self::assertSame([$newDataId], array_map('intval', $primaryDb->fetchAllColumn(
                'SELECT data_id FROM xf_usips_ncmec_incident_attachment_data
                WHERE incident_id = ? AND user_id = ? ORDER BY data_id FOR UPDATE',
                [$fixture['incident_id'], $fixture['user_id']]
            )), 'A locking current read must see the independent replacement commit.');

            $request = new \XF\Http\Request(
                $app->inputFilterer(),
                ['attachment_ids' => [$attachmentId]],
                [],
                [],
                [
                    'REQUEST_METHOD' => 'POST',
                    'REMOTE_ADDR' => '127.0.0.1',
                    'REQUEST_URI' => '/admin.php?ncmec-incidents/user/update-attachments',
                    'SERVER_PROTOCOL' => 'HTTP/1.1',
                ]
            );
            $app->container()['request'] = $request;
            $controllerClass = $app->extendClass(\USIPS\NCMEC\Admin\Controller\IncidentUserController::class);
            $controller = new $controllerClass($app, $request);
            $reply = $controller->actionUpdateAttachments(new \XF\Mvc\ParameterBag([
                'incident_id' => $fixture['incident_id'],
                'user_id' => $fixture['user_id'],
            ]));

            self::assertInstanceOf(\XF\Mvc\Reply\Redirect::class, $reply);
            self::assertSame([$newDataId], array_map('intval', $primaryDb->fetchAllColumn(
                'SELECT data_id FROM xf_usips_ncmec_incident_attachment_data
                WHERE incident_id = ? AND user_id = ? ORDER BY data_id FOR UPDATE',
                [$fixture['incident_id'], $fixture['user_id']]
            )), 'The endpoint must preserve the latest attachment association set.');
            self::assertSame(0, (int)$primaryDb->fetchOne('SELECT usips_ncmec_incident_count
                FROM xf_attachment_data WHERE data_id = ? FOR UPDATE', $oldDataId));
            self::assertSame(1, (int)$primaryDb->fetchOne('SELECT usips_ncmec_incident_count
                FROM xf_attachment_data WHERE data_id = ? FOR UPDATE', $newDataId));
            self::assertSame(1, (int)$primaryDb->fetchOne('SELECT COUNT(*) FROM xf_post WHERE post_id = ?', $thread['post_id']),
                'A stale diff must not re-associate and delete content for an attachment that was already linked.');
            self::assertSame(0, (int)$primaryDb->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $thread['post_id']]));
        }
        finally
        {
            if ($secondDb && $secondDb->inTransaction())
            {
                $secondDb->rollbackAll();
            }
            $container->unlock();
            $container->set('db', $primaryDb, false);
            $container->set('em', $primaryEm, false);
            if ($containerWasLocked)
            {
                $container->lock();
            }
            $app->container()['request'] = $originalRequest;
            $this->cleanupCommittedFixture($fixture, [$thread['thread_id']], [], [$attachmentId], [$oldDataId, $newDataId]);
        }
    }

    public function testStaleDirectDeleteUnwindsOnlyItsOwnLevelAndRetainsAssociation(): void
    {
        $fixture = $this->caseFixture();
        $contentId = 987654322;
        $this->associateContent($fixture, 'post', $contentId);
        $db = \XF::db();
        $db->commitAll();

        try
        {
            \XF::em()->clearEntityCache();
            $association = \XF::em()->findOne('USIPS\\NCMEC:IncidentContent', [
                'incident_id' => $fixture['incident_id'],
                'content_type' => 'post',
                'content_id' => $contentId,
            ]);
            self::assertNotNull($association);
            self::assertFalse($association->Incident->isFinalized(), 'Prime the entity relation with stale open-case state.');

            $db->update('xf_usips_ncmec_case', ['finalized_on' => \XF::$time], 'case_id = ?', $fixture['case_id']);
            $originalUsername = (string)$db->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $fixture['user_id']);
            $db->beginTransaction();
            $db->update('xf_user', ['username' => 'UncommittedNcmecMarker'], 'user_id = ?', $fixture['user_id']);

            try
            {
                $association->delete();
                self::fail('A stale direct delete must be rejected by the locked current case state.');
            }
            catch (\USIPS\NCMEC\Exception\CaseClosedToChanges $e)
            {
                self::assertInstanceOf(\XF\PrintableException::class, $e);
                self::assertNotSame([], $e->getMessages());
            }

            self::assertTrue($db->inTransaction(), 'The rejection must not abort the unrelated caller transaction.');
            self::assertFalse($association->isDeleted(), 'The rejected entity is detached and remains usable as stale state.');
            self::assertSame('UncommittedNcmecMarker', $db->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $fixture['user_id']),
                'The caller transaction keeps its own unrelated writes; only the caller may decide to roll back.');
            $db->rollbackAll();
            self::assertSame($originalUsername, $db->fetchOne('SELECT username FROM xf_user WHERE user_id = ?', $fixture['user_id']));
            self::assertSame(1, (int)$db->fetchOne('SELECT COUNT(*) FROM xf_usips_ncmec_incident_content
                WHERE incident_id = ? AND content_type = ? AND content_id = ?',
                [$fixture['incident_id'], 'post', $contentId]), 'The association evidence is retained.');
        }
        finally
        {
            $this->cleanupCommittedFixture($fixture);
        }
    }

    private function creator(int $incidentId): \USIPS\NCMEC\Service\Incident\Creator
    {
        $creator = \XF::app()->service('USIPS\\NCMEC:Incident\\Creator');
        $creator->setIncident(\XF::em()->find('USIPS\\NCMEC:Incident', $incidentId));
        return $creator;
    }

    private function tombstone(int $userId): void
    {
        $db = \XF::db();
        $db->delete('xf_user_option', 'user_id = ?', $userId);
        $db->delete('xf_user_profile', 'user_id = ?', $userId);
        $db->delete('xf_user', 'user_id = ?', $userId);
        \XF::em()->clearEntityCache();
    }

    private function runJobWithTerminalBarrier(int $caseId, callable $callback, int $limit = 80, float $maxRunTime = 0.1): array
    {
        $data = ['case_id' => $caseId];
        $states = [];
        for ($step = 0; $step < $limit; $step++)
        {
            $job = new TerminalLockFinalizeCase(\XF::app(), 0, $data);
            $job->terminalLockCallback = $callback;
            $result = $job->run($maxRunTime);
            $states[] = $job->getData();
            if ($result->result === \XF\Job\JobResult::RESULT_COMPLETED)
            {
                return $states;
            }
            self::assertSame(\XF\Job\JobResult::RESULT_RESUME, $result->result);
            $data = $result->data;
        }

        self::fail('Terminal-lock FinalizeCase did not complete within the bounded number of job chunks.');
    }

    private function cleanupCommittedFixture(
        ?array $fixture,
        array $threadIds = [],
        array $ownerIds = [],
        array $attachmentIds = [],
        array $dataIds = []
    ): void
    {
        if (!$fixture)
        {
            return;
        }

        $db = \XF::db();
        if ($db->inTransaction())
        {
            $db->rollbackAll();
        }

        $caseId = (int)$fixture['case_id'];
        foreach ($db->fetchAllColumn('SELECT report_id FROM xf_usips_ncmec_report WHERE case_id = ?', $caseId) as $reportId)
        {
            \XF::app()->fs()->deleteDir('internal-data://ncmec/report_' . $reportId);
        }

        if ($attachmentIds)
        {
            $db->delete('xf_attachment', 'attachment_id IN (' . $db->quote(array_map('intval', $attachmentIds)) . ')');
        }
        if ($dataIds)
        {
            $db->delete('xf_attachment_data', 'data_id IN (' . $db->quote(array_map('intval', $dataIds)) . ')');
        }

        $postIds = [];
        $nodeIds = [];
        if ($threadIds)
        {
            $postIds = array_map('intval', $db->fetchAllColumn('SELECT post_id FROM xf_post
                WHERE thread_id IN (' . $db->quote($threadIds) . ')'));
            $nodeIds = array_map('intval', $db->fetchAllColumn('SELECT DISTINCT node_id FROM xf_thread
                WHERE thread_id IN (' . $db->quote($threadIds) . ')'));
            if ($postIds)
            {
                $db->delete('xf_hb_pseudonym_post', 'post_id IN (' . $db->quote($postIds) . ')');
            }
            $db->delete('xf_post', 'thread_id IN (' . $db->quote($threadIds) . ')');
            $db->delete('xf_thread', 'thread_id IN (' . $db->quote($threadIds) . ')');
            if ($nodeIds)
            {
                $db->delete('xf_forum', 'node_id IN (' . $db->quote($nodeIds) . ')');
                $db->delete('xf_node', 'node_id IN (' . $db->quote($nodeIds) . ')');
            }
        }

        $incidentId = (int)$fixture['incident_id'];
        $db->delete('xf_usips_ncmec_report_file', 'case_id = ?', $caseId);
        $db->delete('xf_usips_ncmec_recovery_log', 'case_id = ?', $caseId);
        $db->delete('xf_usips_ncmec_report', 'case_id = ?', $caseId);
        $db->delete('xf_usips_ncmec_incident_content', 'incident_id = ?', $incidentId);
        $db->delete('xf_usips_ncmec_incident_attachment_data', 'incident_id = ?', $incidentId);
        $db->delete('xf_usips_ncmec_incident_user', 'incident_id = ?', $incidentId);
        $db->delete('xf_usips_ncmec_incident', 'incident_id = ?', $incidentId);
        $db->delete('xf_usips_ncmec_case', 'case_id = ?', $caseId);

        $ownerIds[] = (int)$fixture['user_id'];
        foreach (array_unique(array_map('intval', $ownerIds)) as $ownerId)
        {
            $db->delete('xf_user_option', 'user_id = ?', $ownerId);
            $db->delete('xf_user_profile', 'user_id = ?', $ownerId);
            $db->delete('xf_user', 'user_id = ?', $ownerId);
        }
        \XF::em()->clearEntityCache();
    }

    private function savepointDepth(\XF\Db\AbstractAdapter $db): int
    {
        $property = new \ReflectionProperty(\XF\Db\AbstractAdapter::class, 'savePoints');
        $property->setAccessible(true);
        $savePoints = $property->getValue($db);
        return is_array($savePoints) ? count($savePoints) : 0;
    }
}
