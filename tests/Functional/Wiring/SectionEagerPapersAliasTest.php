<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Doctrine\Orm\Extension\EagerLoadingExtension;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Entity\Section;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The access conditions of the sections (AppQueryItemCollectionExtension) are set on the papers joined by the eager
 * loading of API Platform, applied after them: the alias they use must be the one this join gets, else the query of
 * the sections fails. Needs no database: the query is only compiled.
 */
class SectionEagerPapersAliasTest extends KernelTestCase
{
    public function testTheConditionsOfTheSectionsUseTheAliasOfTheEagerLoadedPapers(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(Section::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof GetCollection) {
                    $operation = $candidate;
                }
            }
        }

        $this->assertNotNull($operation);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        $queryBuilder = $entityManager->createQueryBuilder()->select('o')->from(Section::class, 'o');
        $queryNameGenerator = new QueryNameGenerator();
        $context = ['filters' => [], 'operation' => $operation];

        // in the order of the collection provider: this extension (offline mode), then the eager loading
        $container->get(AppQueryItemCollectionExtension::class)->applyToCollection($queryBuilder, $queryNameGenerator, Section::class, $operation, $context);
        $container->get(EagerLoadingExtension::class)->applyToCollection($queryBuilder, $queryNameGenerator, Section::class, $operation, $context);

        $this->assertStringContainsString('o.papers papers_a1', $queryBuilder->getDQL());
        $this->assertStringContainsString('papers_a1.status= :published', $queryBuilder->getDQL());
        // compiled without error: every alias of the conditions is defined
        $this->assertNotSame('', $queryBuilder->getQuery()->getSQL());
    }
}
