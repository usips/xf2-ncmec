<?php

namespace USIPS\NCMEC\Tests\Unit;

use PHPUnit\Framework\TestCase;
use USIPS\NCMEC\ContentExport;

class ContentExportTest extends TestCase
{
    public function testSnapshotIgnoresDriverIntegerTypesAndColumnOrder(): void
    {
        self::assertSame(ContentExport::fingerprint(['post_id' => 1, 'message' => 'evidence']),
            ContentExport::fingerprint(['message' => 'evidence', 'post_id' => '1']));
    }

    public function testSnapshotDistinguishesChangedEvidenceAndNullFromEmpty(): void
    {
        $original = ContentExport::fingerprint(['post_id' => 1, 'message' => 'original', 'metadata' => null]);
        self::assertNotSame($original, ContentExport::fingerprint(['post_id' => 1, 'message' => 'changed', 'metadata' => null]));
        self::assertNotSame($original, ContentExport::fingerprint(['post_id' => 1, 'message' => 'original', 'metadata' => '']));
    }

    public function testBinarySourceColumnsArePreservedInSnapshot(): void
    {
        self::assertNotSame(ContentExport::fingerprint(['source' => "\xff\x00"]),
            ContentExport::fingerprint(['source' => "\xfe\x00"]));
    }
}
