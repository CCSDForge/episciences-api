<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metadata;

use ApiPlatform\JsonSchema\Metadata\Property\Factory\SchemaPropertyMetadataFactory;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use App\Metadata\DescribedSchemaPropertyMetadataFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DescribedSchemaPropertyMetadataFactoryTest extends TestCase
{
    private const array USER_DEFINED = [SchemaPropertyMetadataFactory::JSON_SCHEMA_USER_DEFINED => true];

    public function testTheDescriptionIsAddedToADeclaredSchema(): void
    {
        $property = $this->create(new ApiProperty(description: 'Titles', schema: ['type' => 'object'], extraProperties: self::USER_DEFINED));

        $this->assertSame(['type' => 'object', 'description' => 'Titles'], $property->getSchema());
        $this->assertSame('Titles', $property->getDescription());
    }

    /**
     * @return iterable<string, array{ApiProperty, array<string, mixed>|null}>
     */
    public static function unchangedProvider(): iterable
    {
        yield 'own description of the schema' => [
            new ApiProperty(description: 'Titles', schema: ['type' => 'object', 'description' => 'Own'], extraProperties: self::USER_DEFINED),
            ['type' => 'object', 'description' => 'Own'],
        ];
        yield 'no description' => [
            new ApiProperty(schema: ['type' => 'object'], extraProperties: self::USER_DEFINED),
            ['type' => 'object'],
        ];
        yield 'no schema' => [new ApiProperty(description: 'Titles'), null];
        // a schema built by API Platform already holds the description when it has to
        yield 'schema not declared in the attribute' => [
            new ApiProperty(description: 'Titles', schema: ['type' => 'string']),
            ['type' => 'string'],
        ];
    }

    /**
     * @param array<string, mixed>|null $expectedSchema
     */
    #[DataProvider('unchangedProvider')]
    public function testTheSchemaIsUnchanged(ApiProperty $metadata, ?array $expectedSchema): void
    {
        $this->assertSame($expectedSchema, $this->create($metadata)->getSchema());
    }

    private function create(ApiProperty $metadata): ApiProperty
    {
        $decorated = $this->createStub(PropertyMetadataFactoryInterface::class);
        $decorated->method('create')->willReturn($metadata);

        return (new DescribedSchemaPropertyMetadataFactory($decorated))->create('App\Entity\Volume', 'titles');
    }
}
