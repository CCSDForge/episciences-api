<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * GET /api/users/{uid}: the news of the user are rendered as IRIs only, they must not be fetch-joined by the eager
 * loading of API Platform. Joined with the roles of the user, a to-many relation multiplies the rows of the item
 * query (roles x papers, each row repeating the DOCUMENT of the paper, before the papers were set from their
 * identifiers by SetUserPapersSubscriber). Needs no database.
 */
class UserItemEagerLoadingTest extends KernelTestCase
{
    public function testTheToManyRelationsOfTheUserItemAreNotFetchJoined(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(User::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof Get && str_starts_with((string)$candidate->getUriTemplate(), '/users/{uid}{')) {
                    $operation = $candidate;
                }
            }
        }

        $this->assertInstanceOf(Get::class, $operation);

        $queryBuilder = $container->get(EntityManagerInterface::class)->getRepository(User::class)->createQueryBuilder('o');

        $container->get('api_platform.doctrine.orm.query_extension.eager_loading')
            ->applyToItem($queryBuilder, new QueryNameGenerator(), User::class, ['uid' => 1], $operation);

        $dql = $queryBuilder->getDQL();

        $this->assertStringContainsString('o.userRoles', $dql); // still embedded: joined, no query by user
        $this->assertStringNotContainsString('o.papers', $dql);
        $this->assertStringNotContainsString('o.news', $dql);
    }
}
