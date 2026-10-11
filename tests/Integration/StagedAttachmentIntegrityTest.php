<?php

namespace USIPS\NCMEC\Tests\Integration;

use League\Flysystem\Adapter\AbstractAdapter;
use League\Flysystem\AdapterInterface;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use USIPS\NCMEC\Entity\ReportFile;

/** Real stored fixture bytes, with faults confined to the adapter's read stream. */
final class IntegrityFaultingAdapter extends AbstractAdapter
{
    public int $readCalls = 0;
    public $lastStream;
    private string $faultPath;
    private string $fault;
    private AdapterInterface $inner;

    public function __construct(AdapterInterface $inner, string $faultPath, string $fault)
    {
        $this->inner = $inner;
        $this->faultPath = $faultPath;
        $this->fault = $fault;
    }

    public function has($path)
    {
        return $this->inner->has($path);
    }

    public function read($path)
    {
        return $this->inner->read($path);
    }

    public function readStream($path)
    {
        if ($path !== $this->faultPath)
        {
            return $this->inner->readStream($path);
        }
        $this->readCalls++;
        if ($this->fault === 'throw')
        {
            throw new \RuntimeException('Fixture storage read failure.');
        }
        if ($this->fault === 'false')
        {
            return false;
        }

        $original = $this->inner->readStream($path);
        if (!$original || !isset($original['stream']) || !is_resource($original['stream']))
        {
            return $original;
        }
        $bytes = stream_get_contents($original['stream']);
        fclose($original['stream']);
        if ($this->fault === 'read-error')
        {
            if (!in_array('ncmec-read-error', stream_get_wrappers(), true))
            {
                stream_wrapper_register('ncmec-read-error', IntegrityFailingReadStream::class);
            }
            $stream = fopen('ncmec-read-error://fixture', 'rb');
        }
        else
        {
            if ($this->fault === 'truncate')
            {
                $bytes = substr($bytes, 0, -1);
            }
            elseif ($this->fault === 'corrupt')
            {
                $bytes[0] = $bytes[0] === 'X' ? 'Y' : 'X';
            }
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
        }
        $this->lastStream = $stream;
        $original['stream'] = $stream;
        return $original;
    }

    public function listContents($directory = '', $recursive = false)
    {
        return $this->inner->listContents($directory, $recursive);
    }

    public function getMetadata($path)
    {
        return $this->inner->getMetadata($path);
    }

    public function getSize($path)
    {
        return $this->inner->getSize($path);
    }

    public function getMimetype($path)
    {
        return $this->inner->getMimetype($path);
    }

    public function getTimestamp($path)
    {
        return $this->inner->getTimestamp($path);
    }

    public function getVisibility($path)
    {
        return $this->inner->getVisibility($path);
    }

    public function write($path, $contents, Config $config)
    {
        return $this->inner->write($path, $contents, $config);
    }

    public function writeStream($path, $resource, Config $config)
    {
        return $this->inner->writeStream($path, $resource, $config);
    }

    public function update($path, $contents, Config $config)
    {
        return $this->inner->update($path, $contents, $config);
    }

    public function updateStream($path, $resource, Config $config)
    {
        return $this->inner->updateStream($path, $resource, $config);
    }

    public function rename($path, $newpath)
    {
        return $this->inner->rename($path, $newpath);
    }

    public function copy($path, $newpath)
    {
        return $this->inner->copy($path, $newpath);
    }

    public function delete($path)
    {
        return $this->inner->delete($path);
    }

    public function deleteDir($dirname)
    {
        return $this->inner->deleteDir($dirname);
    }

    public function createDir($dirname, Config $config)
    {
        return $this->inner->createDir($dirname, $config);
    }

    public function setVisibility($path, $visibility)
    {
        return $this->inner->setVisibility($path, $visibility);
    }
}

/** A read starts successfully, then fails without claiming EOF. */
final class IntegrityFailingReadStream
{
    public $context;
    private bool $read = false;

    public function stream_open($path, $mode, $options, &$openedPath): bool
    {
        return true;
    }

    public function stream_read($count)
    {
        if ($this->read)
        {
            return false;
        }
        $this->read = true;
        return 'NCMEC';
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

/** Fault only the low-level write; staging, hashing and receipts stay real. */
final class IntegrityWriteFaultSubmitter extends RuntimeSubmitter
{
    public string $writeFault = '';
    public int $writeCalls = 0;

    protected function writeAttachmentStageChunk($destination, string $chunk)
    {
        $this->writeCalls++;
        if ($this->writeFault === 'false')
        {
            return false;
        }
        if ($this->writeFault === 'zero')
        {
            return 0;
        }
        if ($this->writeFault === 'short-then-fail' && $this->writeCalls > 1)
        {
            return false;
        }
        if ($this->writeFault === 'short' || $this->writeFault === 'short-then-fail')
        {
            $chunk = substr($chunk, 0, 3);
        }
        return parent::writeAttachmentStageChunk($destination, $chunk);
    }
}

/** Inject failures from the real ReportFile::save() pre-save path. */
final class IntegrityFailingReportFile extends ReportFile
{
    public string $failureKind = '';
    public int $failureCount = 0;
    public array $stagePathsAtSnapshotSave = [];
    public array $stageFilesAtSnapshotSave = [];

    protected function _preSave()
    {
        parent::_preSave();
        if ($this->failureKind === '')
        {
            return;
        }

        foreach ($this->stagePathsAtSnapshotSave as $path)
        {
            $this->stageFilesAtSnapshotSave[$path] = is_file($path) && @filesize($path) > 0;
        }
        $this->failureCount++;

        if ($this->failureKind === 'error')
        {
            throw new \Error('Injected ReportFile metadata Error.');
        }
        throw new \RuntimeException('Injected ReportFile metadata save failure.');
    }
}

/** Per-instance integration faulting for post-stage save and later prepare failures. */
final class IntegrityMetadataFaultSubmitter extends RuntimeSubmitter
{
    public ?int $failureDataId = null;
    public string $failureKind = '';
    public ?int $prepareFailureDataId = null;
    public array $stagedPathsByDataId = [];
    public array $stageFilesAtPrepareFailure = [];
    /** @var array<int, IntegrityFailingReportFile> */
    private array $failureReportFilesByDataId = [];

    public function failAtSnapshotSave(int $dataId, string $failureKind): void
    {
        $this->failureDataId = $dataId;
        $this->failureKind = $failureKind;
        $this->prepareFailureDataId = null;
        $this->stagedPathsByDataId = [];
        $this->stageFilesAtPrepareFailure = [];
        $this->failureReportFilesByDataId = [];
    }

    public function failAtPrepare(int $dataId): void
    {
        $this->failureDataId = null;
        $this->failureKind = '';
        $this->prepareFailureDataId = $dataId;
        $this->stagedPathsByDataId = [];
        $this->stageFilesAtPrepareFailure = [];
        $this->failureReportFilesByDataId = [];
    }

    public function failureReportFile(int $dataId): ?IntegrityFailingReportFile
    {
        return $this->failureReportFilesByDataId[$dataId] ?? null;
    }

    protected function prepareReportFileForAttachment(\XF\Entity\AttachmentData $attachmentData): ReportFile
    {
        $dataId = (int)$attachmentData->data_id;
        if ($dataId === $this->prepareFailureDataId)
        {
            foreach ($this->stagedPathsByDataId as $path)
            {
                $this->stageFilesAtPrepareFailure[$path] = is_file($path) && @filesize($path) > 0;
            }
            throw new \RuntimeException('Injected later ReportFile prepare failure.');
        }

        $reportFile = parent::prepareReportFileForAttachment($attachmentData);
        if ($dataId !== $this->failureDataId)
        {
            return $reportFile;
        }

        $failingReportFile = $this->makeFailingReportFile($reportFile);
        $failingReportFile->failureKind = $this->failureKind;
        $this->failureReportFilesByDataId[$dataId] = $failingReportFile;
        return $failingReportFile;
    }

    private function makeFailingReportFile(ReportFile $reportFile): IntegrityFailingReportFile
    {
        $extension = \XF::extension();
        $extensionMap = new \ReflectionProperty($extension, 'extensionMap');
        $extensionMap->setAccessible(true);
        $inverseExtensionMap = new \ReflectionProperty($extension, 'inverseExtensionMap');
        $inverseExtensionMap->setAccessible(true);
        $previousExtensionMap = $extensionMap->getValue($extension);
        $previousInverseExtensionMap = $inverseExtensionMap->getValue($extension);

        try
        {
            // Entity's constructor resolves rootClass and requires the test-only
            // subclass to have an extension-map entry, even though it adds no
            // class extension. Restore both maps immediately after construction.
            $extension->extendClass(IntegrityFailingReportFile::class);
            return new IntegrityFailingReportFile(
                $this->em(),
                $this->em()->getEntityStructure('USIPS\\NCMEC:ReportFile'),
                $reportFile->toArray(false)
            );
        }
        finally
        {
            $extensionMap->setValue($extension, $previousExtensionMap);
            $inverseExtensionMap->setValue($extension, $previousInverseExtensionMap);
        }
    }

    protected function stageAttachmentToTemp(\XF\Entity\AttachmentData $attachmentData): ?string
    {
        $path = parent::stageAttachmentToTemp($attachmentData);
        if ($path !== null)
        {
            $dataId = (int)$attachmentData->data_id;
            $this->stagedPathsByDataId[$dataId] = $path;
            if (isset($this->failureReportFilesByDataId[$dataId]))
            {
                $this->failureReportFilesByDataId[$dataId]->stagePathsAtSnapshotSave = array_values($this->stagedPathsByDataId);
            }
        }
        return $path;
    }
}

final class StagedAttachmentIntegrityTest extends RuntimeTestCase
{
    public function testTruncatedStorageReadCannotReachTheUpload(): void
    {
        $this->assertStorageFaultRejected('truncate');
    }

    public function testSameLengthCorruptStorageReadCannotReachTheUpload(): void
    {
        $this->assertStorageFaultRejected('corrupt');
    }

    public function testStorageAdapterReturningFalseKeepsTheOriginal(): void
    {
        $this->assertStorageFaultRejected('false');
    }

    public function testStorageAdapterExceptionKeepsTheOriginal(): void
    {
        $this->assertStorageFaultRejected('throw');
    }

    public function testReadFailureAfterPartialBytesRemovesThePartialStage(): void
    {
        $this->assertStorageFaultRejected('read-error');
    }

    public function testFailedDiskWriteKeepsTheOriginalAndRemovesTheStage(): void
    {
        $this->assertWriteFaultRejected('false');
    }

    public function testZeroByteDiskWriteKeepsTheOriginalAndRemovesTheStage(): void
    {
        $this->assertWriteFaultRejected('zero');
    }

    public function testFailedWriteAfterPositiveShortWriteRemovesThePartialStage(): void
    {
        $this->assertWriteFaultRejected('short-then-fail');
    }

    public function testPositiveShortWritesMustCompleteBeforeUpload(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        $submitter = $this->writeFaultSubmitter($fixture, 'short');
        $submitter->ensureReportOpened();
        $before = $this->registeredTempFiles();

        $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);

        self::assertTrue($results[$dataId]['ok'], json_encode($results[$dataId], JSON_THROW_ON_ERROR));
        self::assertGreaterThan(1, $submitter->writeCalls);
        self::assertSame(1, $this->client->uploadCalls);
        self::assertSame(1, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        $this->assertEvidenceRetained($fixture, $dataId, $path);
        $this->assertStagesRemovedSince($before);
    }

    public function testSnapshotSaveThrowablesRemoveCurrentAndEarlierStagesAcrossSameProcessRetries(): void
    {
        $fixture = $this->caseFixture();
        $dataIds = [$this->evidence($fixture), $this->evidence($fixture)];
        $paths = array_map(fn($dataId) => $this->evidencePath($dataId), $dataIds);
        $submitter = new IntegrityMetadataFaultSubmitter(\XF::app(),
            \XF::em()->find('USIPS\\NCMEC:CaseFile', $fixture['case_id']),
            \XF::em()->find('XF:User', $fixture['user_id']));
        $submitter->ensureReportOpened();
        $openedReportCalls = $this->client->submitCalls;

        foreach ([
            [$dataIds[0], 'exception', 1],
            [$dataIds[1], 'exception', 2],
            [$dataIds[0], 'error', 1],
            [$dataIds[1], 'error', 2],
        ] as [$failureDataId, $failureKind, $stagesBeforeFailure])
        {
            $submitter->failAtSnapshotSave($failureDataId, $failureKind);
            $before = $this->registeredTempFiles();
            $thrown = null;
            try
            {
                $submitter->processAttachmentsBatch(array_map(
                    static fn($dataId) => \XF::em()->find('XF:AttachmentData', $dataId),
                    $dataIds
                ), 1);
            }
            catch (\Throwable $e)
            {
                $thrown = $e;
            }

            $expectedFailureClass = $failureKind === 'error' ? \Error::class : \RuntimeException::class;
            self::assertInstanceOf($expectedFailureClass, $thrown);
            self::assertSame($expectedFailureClass, get_class($thrown));
            self::assertSame($failureKind === 'error'
                ? 'Injected ReportFile metadata Error.'
                : 'Injected ReportFile metadata save failure.', $thrown->getMessage());
            $failingReportFile = $submitter->failureReportFile($failureDataId);
            self::assertInstanceOf(IntegrityFailingReportFile::class, $failingReportFile);
            self::assertSame(1, $failingReportFile->failureCount);
            self::assertCount($stagesBeforeFailure, $failingReportFile->stageFilesAtSnapshotSave);
            self::assertNotContains(false, $failingReportFile->stageFilesAtSnapshotSave,
                'Every current and earlier stage must still exist when ReportFile::save() fails.');

            $newStages = array_values(array_diff($this->registeredTempFiles(), $before));
            self::assertCount($stagesBeforeFailure, $newStages);
            $savedStagePaths = array_values($failingReportFile->stagePathsAtSnapshotSave);
            sort($savedStagePaths, SORT_STRING);
            sort($newStages, SORT_STRING);
            self::assertSame($savedStagePaths, $newStages);
            $this->assertStagesRemovedSince($before);

            foreach ($dataIds as $index => $dataId)
            {
                $this->assertEvidenceRetained($fixture, $dataId, $paths[$index]);
                $this->assertNoNcmecReceipt($dataId);
            }
            self::assertSame($openedReportCalls, $this->client->submitCalls);
            self::assertSame(0, $this->client->uploadCalls);
            self::assertSame(0, $this->client->detailCalls);
            self::assertSame(0, $this->client->finishCalls);
        }
    }

    public function testLaterPrepareThrowableRemovesEarlierStageImmediately(): void
    {
        $fixture = $this->caseFixture();
        $dataIds = [$this->evidence($fixture), $this->evidence($fixture)];
        $paths = array_map(fn($dataId) => $this->evidencePath($dataId), $dataIds);
        $submitter = new IntegrityMetadataFaultSubmitter(\XF::app(),
            \XF::em()->find('USIPS\\NCMEC:CaseFile', $fixture['case_id']),
            \XF::em()->find('XF:User', $fixture['user_id']));
        $submitter->ensureReportOpened();
        $openedReportCalls = $this->client->submitCalls;
        $submitter->failAtPrepare($dataIds[1]);
        $before = $this->registeredTempFiles();

        $thrown = null;
        try
        {
            $submitter->processAttachmentsBatch([
                \XF::em()->find('XF:AttachmentData', $dataIds[0]),
                \XF::em()->find('XF:AttachmentData', $dataIds[1]),
            ], 1);
        }
        catch (\Throwable $e)
        {
            $thrown = $e;
        }

        self::assertInstanceOf(\RuntimeException::class, $thrown);
        self::assertSame('Injected later ReportFile prepare failure.', $thrown->getMessage());
        self::assertCount(1, $submitter->stageFilesAtPrepareFailure);
        self::assertNotContains(false, $submitter->stageFilesAtPrepareFailure);
        $this->assertStagesRemovedSince($before);
        foreach ($dataIds as $index => $dataId)
        {
            $this->assertEvidenceRetained($fixture, $dataId, $paths[$index]);
            $this->assertNoNcmecReceipt($dataId);
        }
        self::assertSame($openedReportCalls, $this->client->submitCalls);
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
    }

    public function testRecordedSizeMismatchKeepsTheOriginal(): void
    {
        $this->assertMetadataMismatchRejected(['file_size' => 25]);
    }

    public function testRecordedMd5MismatchKeepsTheOriginal(): void
    {
        $this->assertMetadataMismatchRejected(['file_hash' => md5('different complete original')]);
    }

    public function testLegacyPlainPathAlsoRequiresCompleteMatchingBytes(): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $abstractedPath = $this->evidencePath($dataId);
        $plainPath = \XF\Util\File::getTempFile();
        self::assertNotFalse(file_put_contents($plainPath, 'NCMEC runtime fixture bytes'));
        \XF::db()->update('xf_attachment_data', ['file_path' => $plainPath, 'file_size' => 25], 'data_id = ?', $dataId);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $before = $this->registeredTempFiles();

        try
        {
            $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);

            $this->assertRejectedWithoutReceipt($fixture, $dataId, $abstractedPath, $results);
            $this->assertStagesRemovedSince($before);
        }
        finally
        {
            @unlink($plainPath);
        }
    }

    private function assertStorageFaultRejected(string $fault): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $fs = \XF::app()->fs();
        $original = $fs->getFilesystem('internal-data');
        $originalAdapter = $original->getAdapter();
        self::assertInstanceOf(AdapterInterface::class, $originalAdapter);
        $adapter = new IntegrityFaultingAdapter($originalAdapter,
            substr($path, strlen('internal-data://')), $fault);
        $before = $this->registeredTempFiles();
        $fs->mountFilesystem('internal-data', new Filesystem($adapter, $original->getConfig()));
        try
        {
            $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);
        }
        finally
        {
            $fs->mountFilesystem('internal-data', $original);
        }

        self::assertSame(1, $adapter->readCalls, 'The real staging path must use the faulty storage adapter.');
        self::assertFalse(is_resource($adapter->lastStream), 'The failed read stream must be closed.');
        $this->assertRejectedWithoutReceipt($fixture, $dataId, $path, $results);
        $this->assertStagesRemovedSince($before);
    }

    private function assertWriteFaultRejected(string $fault): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        $submitter = $this->writeFaultSubmitter($fixture, $fault);
        $submitter->ensureReportOpened();
        $before = $this->registeredTempFiles();

        $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);

        self::assertGreaterThan(0, $submitter->writeCalls);
        $this->assertRejectedWithoutReceipt($fixture, $dataId, $path, $results);
        $this->assertStagesRemovedSince($before);
    }

    private function assertMetadataMismatchRejected(array $metadata): void
    {
        $fixture = $this->caseFixture();
        $dataId = $this->evidence($fixture);
        $path = $this->evidencePath($dataId);
        \XF::db()->update('xf_attachment_data', $metadata, 'data_id = ?', $dataId);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $before = $this->registeredTempFiles();

        $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);

        $this->assertRejectedWithoutReceipt($fixture, $dataId, $path, $results);
        $this->assertStagesRemovedSince($before);
    }

    private function writeFaultSubmitter(array $fixture, string $fault): IntegrityWriteFaultSubmitter
    {
        $submitter = new IntegrityWriteFaultSubmitter(\XF::app(),
            \XF::em()->find('USIPS\NCMEC:CaseFile', $fixture['case_id']),
            \XF::em()->find('XF:User', $fixture['user_id']));
        $submitter->writeFault = $fault;
        return $submitter;
    }

    private function assertRejectedWithoutReceipt(array $fixture, int $dataId, string $path, array $results): void
    {
        self::assertFalse($results[$dataId]['ok']);
        self::assertStringContainsString('recorded size and MD5', $results[$dataId]['error']);
        self::assertSame(1, $this->client->submitCalls, 'Staging failure must not reopen the existing report.');
        self::assertSame(0, $this->client->uploadCalls);
        self::assertSame(0, $this->client->detailCalls);
        self::assertSame(0, $this->client->finishCalls);
        $receipt = $this->receipt($dataId);
        self::assertEmpty($receipt['ncmec_file_id']);
        self::assertSame(0, (int)$receipt['file_details_submitted']);
        self::assertEmpty($receipt['attachment_snapshot']);
        $this->assertEvidenceRetained($fixture, $dataId, $path);
    }

    private function registeredTempFiles(): array
    {
        return (new \ReflectionProperty(\XF\Util\File::class, 'tempFiles'))->getValue();
    }

    private function assertStagesRemovedSince(array $before): void
    {
        $paths = array_values(array_diff($this->registeredTempFiles(), $before));
        self::assertNotEmpty($paths, 'The real staging attempt must allocate a temporary copy.');
        foreach ($paths as $path)
        {
            self::assertFalse(str_starts_with($path, '/tmp/'), 'Staging must use the disk-backed test directory.');
            self::assertFileDoesNotExist($path, 'A rejected or already uploaded stage must be removed immediately.');
        }
    }

    private function assertNoNcmecReceipt(int $dataId): void
    {
        $receipt = \XF::db()->fetchRow('SELECT ncmec_file_id, file_details_submitted
            FROM xf_usips_ncmec_report_file WHERE data_id = ?', $dataId);
        if ($receipt)
        {
            self::assertEmpty($receipt['ncmec_file_id']);
            self::assertSame(0, (int)$receipt['file_details_submitted']);
        }
    }
}
