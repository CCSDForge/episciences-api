<?php

declare(strict_types=1);

namespace App\Tests\Unit\OpenApi;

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
}
