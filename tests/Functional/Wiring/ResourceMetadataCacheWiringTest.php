<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Doctrine\Orm\Metadata\Resource\DoctrineOrmResourceCollectionMetadataFactory;
use ApiPlatform\Metadata\Resource\Factory\CachedResourceMetadataCollectionFactory;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Metadata\SingleValueQueryParametersResourceMetadataCollectionFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The resource metadata are read once per resource class: the cache is the outermost factory, as in API Platform
 * 5.0. Outside of it (API Platform 4.4 wiring), the Doctrine ORM factory ran on every call, i.e. once per item
 * normalized in JSON-LD (to get its @type).
 *
 * Needs neither a database nor Solr.
 */
class ResourceMetadataCacheWiringTest extends KernelTestCase
{
    public function testTheResourceMetadataFactoriesAreBehindTheCache(): void
    {
        self::bootKernel();

        $factory = static::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        $this->assertInstanceOf(CachedResourceMetadataCollectionFactory::class, $factory);

        $inner = array_map(static fn(object $decorated): string => $decorated::class, $this->decoratedChain($factory));

        $this->assertContains(DoctrineOrmResourceCollectionMetadataFactory::class, $inner);
        $this->assertContains(SingleValueQueryParametersResourceMetadataCollectionFactory::class, $inner);
    }

    /**
     * @return list<ResourceMetadataCollectionFactoryInterface> the factories decorated by $factory, outermost first
     */
    private function decoratedChain(ResourceMetadataCollectionFactoryInterface $factory): array
    {
        $chain = [];

        while (($reflection = new \ReflectionObject($factory))->hasProperty('decorated')) {
            $decorated = $reflection->getProperty('decorated')->getValue($factory);

            if (!$decorated instanceof ResourceMetadataCollectionFactoryInterface) {
                break;
            }

            $chain[] = $factory = $decorated;
        }

        return $chain;
    }
}
