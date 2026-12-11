<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The resources as resolved by API Platform from their attributes:
 * - a class declaring several #[ApiResource] gets its resources renamed (Review, Review2...), which changes
 *   the @type of the items and the names of the schemas: one shortName per class;
 * - the parameters declared on a resource apply to all its operations: a filter declared there also filters
 *   the items (a 404 when the item does not match it), so the filters are declared on the collections;
 * - a filter on a property that is not mapped fails as a server error when it is used.
 *
 * Needs neither a database nor Solr: the requests are rejected before the collection is read.
 */
class ResourceDeclarationsWiringTest extends KernelTestCase
{
    public function testEachResourceClassKeepsASingleShortName(): void
    {
        foreach ($this->resourceClasses() as $resourceClass) {
            $shortNames = [];

            foreach ($this->operations($resourceClass) as $operation) {
                $shortNames[(string)$operation->getShortName()] = true;
            }

            $this->assertLessThanOrEqual(1, count($shortNames), sprintf('%s: %s', $resourceClass, implode(', ', array_keys($shortNames))));
        }
    }

    public function testTheFiltersAreDeclaredOnTheCollectionsOnly(): void
    {
        foreach ($this->resourceClasses() as $resourceClass) {
            foreach ($this->operations($resourceClass) as $operation) {
                if ($operation instanceof CollectionOperationInterface) {
                    continue;
                }

                foreach ($operation->getParameters() ?? [] as $key => $parameter) {
                    $this->assertNull($parameter->getFilter(), sprintf('%s %s: filter %s', $resourceClass, $operation->getName(), $key));
                }
            }
        }
    }

    public function testTheFiltersApplyToMappedProperties(): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');

        foreach ($this->resourceClasses() as $resourceClass) {
            if ($entityManager->getMetadataFactory()->isTransient($resourceClass)) {
                continue;
            }

            foreach ($this->operations($resourceClass) as $operation) {
                foreach ($operation->getParameters() ?? [] as $key => $parameter) {
                    if ($parameter->getFilter() === null || $parameter->getProperty() === null) {
                        continue;
                    }

                    $this->assertTrue(
                        $this->isMapped($entityManager, $resourceClass, $parameter->getProperty()),
                        sprintf('%s %s: filter %s on %s', $resourceClass, $operation->getName(), $key, $parameter->getProperty())
                    );
                }
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function journalCodeListProvider(): array
    {
        return [
            'news' => ['/api/news/?rvcode[]=dev'],
            'pages' => ['/api/pages?rvcode[]=dev'],
        ];
    }

    /**
     * The journal code filter of the collection keeps the check of a single value (422, before the collection is read)
     */
    #[DataProvider('journalCodeListProvider')]
    public function testAJournalCodeGivenAsAListIsRejected(string $uri): void
    {
        self::bootKernel();

        $response = self::$kernel->handle(Request::create($uri, server: ['HTTP_ACCEPT' => 'application/ld+json', 'HTTPS' => 'on']));

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), (string)$response->getContent());
    }

    /**
     * @return list<class-string>
     */
    private function resourceClasses(): array
    {
        /** @var ResourceNameCollectionFactoryInterface $names */
        $names = static::getContainer()->get('api_platform.metadata.resource.name_collection_factory');
        $classes = array_values(array_filter(iterator_to_array($names->create()), static fn(string $class): bool => str_starts_with($class, 'App\\')));
        $this->assertNotEmpty($classes);

        return $classes;
    }

    /**
     * @param class-string $resourceClass
     * @return list<Operation>
     */
    private function operations(string $resourceClass): array
    {
        /** @var ResourceMetadataCollectionFactoryInterface $factory */
        $factory = static::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        $operations = [];

        foreach ($factory->create($resourceClass) as $resource) {
            foreach ($resource->getOperations() ?? [] as $operation) {
                $operations[] = $operation;
            }
        }

        return $operations;
    }

    /**
     * Whether the property path (e.g. `userRoles.rvid`) is a field of the entity, through its associations
     *
     * @param class-string $class
     */
    private function isMapped(EntityManagerInterface $entityManager, string $class, string $propertyPath): bool
    {
        $metadata = $entityManager->getClassMetadata($class);
        $properties = explode('.', $propertyPath);
        $last = array_pop($properties);

        foreach ($properties as $association) {
            if (!$metadata->hasAssociation($association)) {
                return false;
            }

            $metadata = $entityManager->getClassMetadata($metadata->getAssociationTargetClass($association));
        }

        return $metadata->hasField($last) || $metadata->hasAssociation($last);
    }
}
