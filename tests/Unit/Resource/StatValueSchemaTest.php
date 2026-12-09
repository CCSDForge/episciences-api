<?php

declare(strict_types=1);

namespace App\Tests\Unit\Resource;

use ApiPlatform\Metadata\Property\Factory\AttributePropertyMetadataFactory;
use App\OpenApi\OpenApiSchemas;
use App\Resource\AbstractStatResource;
use App\Resource\DashboardOutput;
use App\Resource\SubmissionAcceptanceDelayOutput;
use App\Resource\SubmissionOutput;
use App\Resource\SubmissionPublicationDelayOutput;
use App\Resource\UsersStatsOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The schema of the value of each statistic is declared by its class: API Platform reads the ApiProperty of the
 * property first, so the parent class must not declare one on `value`.
 */
class StatValueSchemaTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<AbstractStatResource>, array<string, mixed>|null}>
     */
    public static function statProvider(): iterable
    {
        yield 'acceptance delay' => [SubmissionAcceptanceDelayOutput::class, OpenApiSchemas::STAT_DELAY];
        yield 'publication delay' => [SubmissionPublicationDelayOutput::class, OpenApiSchemas::STAT_DELAY];
        yield 'submissions' => [SubmissionOutput::class, OpenApiSchemas::STAT_VALUE];
        yield 'users' => [UsersStatsOutput::class, OpenApiSchemas::STAT_VALUE];
        yield 'dashboard' => [DashboardOutput::class, null];
    }

    /**
     * @param class-string<AbstractStatResource> $class
     * @param array<string, mixed>|null $expectedSchema
     */
    #[DataProvider('statProvider')]
    public function testTheValueIsDocumentedByTheStatistic(string $class, ?array $expectedSchema): void
    {
        $value = new AttributePropertyMetadataFactory()->create($class, 'value');

        $this->assertStringStartsWith(AbstractStatResource::VALUE_DESCRIPTION, (string) $value->getDescription());

        if ($expectedSchema === null) {
            $this->assertSame('object', $value->getSchema()['type'] ?? null);
            $this->assertArrayHasKey('submissionAcceptanceTime', $value->getSchema()['properties'] ?? []);
        } else {
            $this->assertSame($expectedSchema, $value->getSchema());
        }
    }
}
