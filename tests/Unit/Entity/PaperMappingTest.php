<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Paper;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use PHPUnit\Framework\TestCase;

/**
 * Uses the real Doctrine mapping of Paper.
 */
class PaperMappingTest extends TestCase
{
    /**
     * The RECORD column (raw metadata of the repository, several KB per paper) is never read by the API:
     * left unmapped, it is not selected when a paper is loaded (item, latest version, lazy reload).
     */
    public function testRecordColumnIsNotMapped(): void
    {
        $metadata = new ClassMetadata(Paper::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        new AttributeDriver([])->loadMetadataForClass(Paper::class, $metadata);

        $this->assertContains('DOCUMENT', $metadata->getColumnNames());
        $this->assertNotContains('RECORD', $metadata->getColumnNames());
    }
}
