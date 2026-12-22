<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Get;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\User;
use App\Exception\ResourceNotFoundException;
use App\Repository\ReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * GET /api/papers/{docid} opens a paper in the requested journal only (rvcode), as the volumes and the sections, and
 * as Episciences (PaperController::viewAction() compares the journal of the paper with RVID). Without rvcode, a
 * paper opens in every journal: its docid (paperid) is unique across the journals.
 */
class PaperItemRequestedJournalTest extends TestCase
{
    private const int TOKEN_JOURNAL = 5;
    private const int REQUESTED_JOURNAL = 3;

    private function queryBuilder(): QueryBuilder
    {
        $repository = $this->createStub(ReviewRepository::class);
        $repository->method('getJournalByIdentifier')->willReturnCallback(
            fn(string $code): ?Review => $code === 'dev' ? $this->journal() : null
        );

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn(): QueryBuilder => new QueryBuilder($entityManager));

        return new QueryBuilder($entityManager)->select('o')->from(Paper::class, 'o');
    }

    private function journal(): Review
    {
        $journal = $this->createStub(Review::class);
        $journal->method('getRvid')->willReturn(self::REQUESTED_JOURNAL);

        return $journal;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function itemQuery(array $filters, bool $withToken): QueryBuilder
    {
        $security = $this->createStub(Security::class);

        if ($withToken) {
            $user = new User();
            $user->setUid(42);
            $user->setCurrentJournalID(self::TOKEN_JOURNAL);
            $security->method('getUser')->willReturn($user);
            $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => $role === 'ROLE_MEMBER');
        }

        $queryBuilder = $this->queryBuilder();

        new AppQueryItemCollectionExtension($security)->applyToItem(
            $queryBuilder,
            $this->createStub(QueryNameGeneratorInterface::class),
            Paper::class,
            ['docid' => 10],
            new Get(),
            ['filters' => $filters]
        );

        return $queryBuilder;
    }

    public function testAPaperOpensInTheRequestedJournalOnlyWithoutToken(): void
    {
        $queryBuilder = $this->itemQuery(['rvcode' => 'dev'], false);

        self::assertStringContainsString('o.rvid = :rvId', $queryBuilder->getDQL());
        self::assertSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('rvId')?->getValue());
    }

    /**
     * With a token, the requested journal also applies to the papers open to everyone, which are read whatever the
     * journal of the token.
     */
    public function testAPaperOpensInTheRequestedJournalOnlyWithAToken(): void
    {
        $queryBuilder = $this->itemQuery(['rvcode' => 'dev'], true);

        self::assertStringContainsString('o.rvid = :requestedRvId', $queryBuilder->getDQL());
        self::assertSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('requestedRvId')?->getValue());
    }

    public function testAPaperOfAnUnknownJournalIsNotFound(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('Oops! not found Journal unknown');

        $this->itemQuery(['rvcode' => 'unknown'], false);
    }

    /**
     * As in Episciences, a falsy rvcode ("0" included, the journal 0 being the portal) is no requested journal.
     */
    public function testAPaperOpensInEveryJournalWithoutRequestedJournal(): void
    {
        foreach ([[], ['rvcode' => ''], ['rvcode' => '0']] as $filters) {
            foreach ([false, true] as $withToken) {
                $queryBuilder = $this->itemQuery($filters, $withToken);

                self::assertNull($queryBuilder->getParameter('requestedRvId'));
                self::assertNotSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('rvId')?->getValue());
            }
        }
    }
}
