<?php

namespace USIPS\NCMEC\Tests\Integration;

use League\Flysystem\Adapter\Local;
use League\Flysystem\Filesystem;

/** Real stored fixture bytes, with faults confined to the adapter's read stream. */
final class IntegrityFaultingLocalAdapter extends Local
{
    public int $readCalls = 0;
    public $lastStream;
    private string $faultPath;
    private string $fault;

    public function __construct(string $root, string $faultPath, string $fault)
    {
        parent::__construct($root);
        $this->faultPath = $faultPath;
        $this->fault = $fault;
    }

    public function readStream($path)
    {
        if ($path !== $this->faultPath)
        {
            return parent::readStream($path);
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

        $original = parent::readStream($path);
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
        return ['type' => 'file', 'path' => $path, 'stream' => $stream];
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
        $adapter = \XF::app()->fs()->getFilesystem('internal-data')->getAdapter();
        self::assertInstanceOf(Local::class, $adapter);
        $plainPath = $adapter->applyPathPrefix(substr($abstractedPath, strlen('internal-data://')));
        \XF::db()->update('xf_attachment_data', ['file_path' => $plainPath, 'file_size' => 25], 'data_id = ?', $dataId);
        $submitter = $this->submitter($fixture);
        $submitter->ensureReportOpened();
        $before = $this->registeredTempFiles();

        $results = $submitter->processAttachmentsBatch([\XF::em()->find('XF:AttachmentData', $dataId)], 1);

        $this->assertRejectedWithoutReceipt($fixture, $dataId, $abstractedPath, $results);
        $this->assertStagesRemovedSince($before);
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
        self::assertInstanceOf(Local::class, $originalAdapter);
        $adapter = new IntegrityFaultingLocalAdapter($originalAdapter->getPathPrefix(),
            substr($path, strlen('internal-data://')), $fault);
        $before = $this->registeredTempFiles();
        $fs->mountFilesystem('internal-data', new Filesystem($adapter));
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
}
