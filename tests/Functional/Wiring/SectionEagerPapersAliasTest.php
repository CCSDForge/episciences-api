<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Doctrine\Orm\Extension\EagerLoadingExtension;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Doctrine\SectionItemPapersExtension;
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
        $this->assertStringContainsString('WHERE papers_a1.status = :published', $queryBuilder->getDQL());
        // compiled without error: every alias of the conditions is defined
        $this->assertNotSame('', $queryBuilder->getQuery()->getSQL());
    }

    /**
     * An item: the condition on the papers is set on their join by SectionItemPapersExtension, applied after the
     * eager loading (priority -10 for -8); a section without readable paper is not found in offline mode.
     */
    public function testTheItemPapersAreRestrictedOnTheirJoin(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(Section::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof Get) {
                    $operation = $candidate;
                }
            }
        }

        $this->assertNotNull($operation);

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        // the identifier condition, as set by the item provider of API Platform before the extensions
        $queryBuilder = $entityManager->createQueryBuilder()->select('o')->from(Section::class, 'o')
            ->andWhere('o.sid = :sid')->setParameter('sid', 1);
        $queryNameGenerator = new QueryNameGenerator();
        $context = ['operation' => $operation];

        // in the order of the item provider (priorities 0, -8 and -10)
        $container->get(AppQueryItemCollectionExtension::class)->applyToItem($queryBuilder, $queryNameGenerator, Section::class, ['sid' => 1], $operation, $context);
        $container->get(EagerLoadingExtension::class)->applyToItem($queryBuilder, $queryNameGenerator, Section::class, ['sid' => 1], $operation, $context);
        $container->get(SectionItemPapersExtension::class)->applyToItem($queryBuilder, $queryNameGenerator, Section::class, ['sid' => 1], $operation, $context);

        $this->assertStringContainsString('LEFT JOIN o.papers papers_a1 WITH papers_a1.status = :published', $queryBuilder->getDQL());
        $this->assertStringEndsWith('WHERE o.sid = :sid AND papers_a1.docid IS NOT NULL', $queryBuilder->getDQL());
        $this->assertNotSame('', $queryBuilder->getQuery()->getSQL());
    }
}
