<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Doctrine\Orm\Metadata\Resource\DoctrineOrmResourceCollectionMetadataFactory;
use ApiPlatform\Metadata\Resource\Factory\CachedResourceMetadataCollectionFactory;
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
    public function testTheDoctrineOrmFactoryIsRightBehindTheCache(): void
    {
        self::bootKernel();

        $factory = static::getContainer()->get('api_platform.metadata.resource.metadata_collection_factory');
        $this->assertInstanceOf(CachedResourceMetadataCollectionFactory::class, $factory);

        $decorated = (new \ReflectionProperty(CachedResourceMetadataCollectionFactory::class, 'decorated'))->getValue($factory);
        $this->assertInstanceOf(DoctrineOrmResourceCollectionMetadataFactory::class, $decorated);
    }
}
