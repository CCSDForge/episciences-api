<?php

declare(strict_types=1);

namespace App\Tests\Unit\OpenApi;

use ApiPlatform\Metadata\Property\Factory\AttributePropertyMetadataFactory;
use App\Entity\Paper;
use App\OpenApi\OpenApiSchemas;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OpenApiSchemasTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function descriptionProvider(): iterable
    {
        yield 'without description' => [null, 'Note.'];
        yield 'empty description' => ['  ', 'Note.'];
        yield 'without final punctuation' => ['Editors of the paper ', 'Editors of the paper. Note.'];
        yield 'with a period' => ['Editors of the paper.', 'Editors of the paper. Note.'];
        yield 'with a colon' => ['Editors of the paper:', 'Editors of the paper: Note.'];
    }

    #[DataProvider('descriptionProvider')]
    public function testASentenceIsAppendedToTheDescription(mixed $description, string $expected): void
    {
        $this->assertSame($expected, OpenApiSchemas::appendSentence($description, 'Note.'));
    }

    /**
     * The document of a paper (item and list with `full=true`) describes its first levels, the rest stays open
     */
    public function testTheDocumentOfAPaperDescribesItsFirstLevels(): void
    {
        $schema = new AttributePropertyMetadataFactory()->create(Paper::class, 'document')->getSchema();

        $this->assertSame(OpenApiSchemas::PAPER_DOCUMENT, $schema);
        $this->assertSame(['database', 'journal'], $schema['required']);
        $this->assertArrayNotHasKey('additionalProperties', $schema);
        $this->assertArrayNotHasKey('required', $schema['properties']['journal']);
    }
}
