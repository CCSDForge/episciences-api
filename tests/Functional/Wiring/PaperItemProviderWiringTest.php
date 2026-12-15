<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Entity\Paper;
use App\State\PaperItemProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * GET /api/papers/{docid} is read by PaperItemProvider (published version of an unreadable version), which wraps
 * the Doctrine item provider of API Platform. Needs no database.
 */
class PaperItemProviderWiringTest extends KernelTestCase
{
    public function testThePaperItemIsReadByThePaperItemProvider(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $providers = [];

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(Paper::class) as $resource) {
            foreach ($resource->getOperations() as $operation) {
                if ($operation instanceof Get) {
                    $providers[] = $operation->getProvider();
                }
            }
        }

        $this->assertSame([PaperItemProvider::class], $providers);
        $this->assertInstanceOf(PaperItemProvider::class, $container->get(PaperItemProvider::class));
    }
}
