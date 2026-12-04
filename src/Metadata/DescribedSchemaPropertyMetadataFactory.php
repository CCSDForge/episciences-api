<?php

declare(strict_types=1);

namespace App\Metadata;

use ApiPlatform\JsonSchema\Metadata\Property\Factory\SchemaPropertyMetadataFactory;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;

/**
 * Keeps the description of the properties whose JSON schema is declared in their attribute
 * (`#[ApiProperty(description: '…', schema: […])]`): API Platform does not complete such a schema, so the
 * description was missing from the OpenAPI documentation. It is added to the schema, unless the schema
 * already has its own.
 */
final readonly class DescribedSchemaPropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    public function __construct(private PropertyMetadataFactoryInterface $decorated)
    {
    }

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $propertyMetadata = $this->decorated->create($resourceClass, $property, $options);

        $schema = $propertyMetadata->getSchema();
        $description = $propertyMetadata->getDescription();

        if (
            $schema === null ||
            $description === null ||
            array_key_exists('description', $schema) ||
            true !== ($propertyMetadata->getExtraProperties()[SchemaPropertyMetadataFactory::JSON_SCHEMA_USER_DEFINED] ?? false)
        ) {
            return $propertyMetadata;
        }

        return $propertyMetadata->withSchema([...$schema, 'description' => $description]);
    }
}
