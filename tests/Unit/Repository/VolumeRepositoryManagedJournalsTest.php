<?php

declare(strict_types=1);

namespace App\Tests\Unit\Repository;

use App\Entity\Volume;
use App\Repository\PapersRepository;
use App\Repository\VolumePaperRepository;
use App\Repository\VolumeRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The volumes holding no published paper are only listed for the journals managed by the user
 * (VolumeRepository::MANAGED_JOURNAL_FILTER): the journal of the token, and for the
 * volumes assigned to the editor (VolumeRepository::ASSIGNED_VOLUMES_FILTER), even without any paper,
 * as the management of the volumes in Episciences.
 */
class VolumeRepositoryManagedJournalsTest extends TestCase
{
    private const int TOKEN_JOURNAL = 5;
    private const int OTHER_JOURNAL = 1;

    /** Volumes: vid => [rvid, holds a published paper, holds a paper] */
    private const array VOLUMES = [
        10 => [self::OTHER_JOURNAL, true, true],
        11 => [self::OTHER_JOURNAL, false, true],
        20 => [self::TOKEN_JOURNAL, true, true],
        21 => [self::TOKEN_JOURNAL, false, true],
        22 => [self::TOKEN_JOURNAL, false, true],
        23 => [self::TOKEN_JOURNAL, false, false], // without any paper
    ];

    /** Volume assigned to the editor */
    private const array ASSIGNED = [21];

    private VolumeRepository&MockObject $repository;

    /** DQL of the last query of a facet (getRange(), getTypes()) */
    private string $facetDql = '';

    protected function setUp(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(Volume::class));
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn(): QueryBuilder => new QueryBuilder($entityManager));
        // the facets run their query: its DQL is kept, without result
        $entityManager->method('createQuery')->willReturnCallback(function (string $dql): Query {
            $this->facetDql = $dql;
            $query = $this->createStub(Query::class);
            $query->method('setParameters')->willReturnSelf();
            $query->method('setFirstResult')->willReturnSelf();
            $query->method('setMaxResults')->willReturnSelf();
            $query->method('getResult')->willReturn([]);

            return $query;
        });

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $secondaryVolumes = $this->createStub(VolumePaperRepository::class);
        $secondaryVolumes->method('getNoEmptySecondaryVolumes')->willReturn($this->queryBuilderReturning([]));

        $this->repository = $this->getMockBuilder(VolumeRepository::class)
            ->setConstructorArgs([$registry, $this->createStub(PapersRepository::class), $secondaryVolumes, new NullLogger()])
            ->onlyMethods(['getNoEmptyMasterVolumesQuery', 'getVolumesIdentifiers'])
            ->getMock();

        $this->repository->method('getNoEmptyMasterVolumesQuery')->willReturnCallback(
            fn(?int $rvId = null, bool $strictlyPublished = true, int|array|null $ids = null): QueryBuilder => $this->queryBuilderReturning(
                array_map(static fn(int $vid): array => ['vid' => $vid], array_keys(array_filter(
                    self::VOLUMES,
                    static fn(array $volume, int $vid): bool => ($rvId === null || $volume[0] === $rvId)
                        && ($strictlyPublished ? $volume[1] : $volume[2])
                        && ($ids === null || in_array($vid, (array)$ids, true)),
                    ARRAY_FILTER_USE_BOTH
                )))
            )
        );

        // every volume of the journal, whatever its papers
        $this->repository->method('getVolumesIdentifiers')->willReturnCallback(
            static fn(?int $rvId, int|array|null $ids = null): array => array_keys(array_filter(
                self::VOLUMES,
                static fn(array $volume, int $vid): bool => ($rvId === null || $volume[0] === $rvId) && ($ids === null || in_array($vid, (array)$ids, true)),
                ARRAY_FILTER_USE_BOTH
            ))
        );
    }

    /**
     * @return iterable<string, array{0: int|null, 1: int|null, 2: list<int>, 3?: list<int>}>
     */
    public static function listProvider(): iterable
    {
        yield 'offline mode, every journal' => [null, null, [10, 20]];
        // every volume of the managed journal, the volume 23 without any paper included
        yield 'managed journal requested' => [self::TOKEN_JOURNAL, self::TOKEN_JOURNAL, [20, 21, 22, 23]];
        yield 'other journal requested' => [self::OTHER_JOURNAL, self::TOKEN_JOURNAL, [10]];
        yield 'every journal, managed one included' => [null, self::TOKEN_JOURNAL, [10, 20, 21, 22, 23]];
        yield 'editor, every journal' => [null, null, [10, 20, 21], self::ASSIGNED];
        yield 'editor, journal of the token' => [self::TOKEN_JOURNAL, null, [20, 21], self::ASSIGNED];
        yield 'editor, other journal' => [self::OTHER_JOURNAL, null, [10], self::ASSIGNED];
        yield 'editor assigned to a volume without any paper' => [self::TOKEN_JOURNAL, null, [20, 23], [23]];
    }

    /**
     * @param list<int> $expectedVids
     * @param list<int> $assignedVolumes
     */
    #[DataProvider('listProvider')]
    public function testListedVolumes(?int $rvId, ?int $managedJournal, array $expectedVids, array $assignedVolumes = []): void
    {
        $dql = $this->repository->listQuery([
            'rvid' => $rvId,
            VolumeRepository::MANAGED_JOURNAL_FILTER => $managedJournal,
            VolumeRepository::ASSIGNED_VOLUMES_FILTER => $assignedVolumes,
        ])->getDQL();

        preg_match_all('/v\.vid = (\d+)/', $dql, $matches);
        $vids = array_map(intval(...), $matches[1]);
        sort($vids);

        self::assertSame($expectedVids, $vids);
    }

    /**
     * The facets of the list (ApiCollectionNormalizer) count the volumes it returns, also without requested journal,
     * so that no year or type is offered whose choice returns no volume.
     *
     * @param list<int> $expectedVids
     * @param list<int> $assignedVolumes
     */
    #[DataProvider('listProvider')]
    public function testTheFacetsCountTheListedVolumes(?int $rvId, ?int $managedJournal, array $expectedVids, array $assignedVolumes = []): void
    {
        foreach (['getRange', 'getTypes'] as $facet) {
            $this->repository->{$facet}($rvId, false, $managedJournal, $assignedVolumes, true);

            self::assertSame($expectedVids, $this->facetVids(), $facet);
        }
    }

    /**
     * Without $visibleOnly, the facets of every journal count every volume: the check of the requested types
     * (QueryTrait::processTypes()) accepts the types of every volume.
     */
    public function testTheFacetsOfEveryJournalCountEveryVolumeByDefault(): void
    {
        foreach (['getRange', 'getTypes'] as $facet) {
            $this->repository->{$facet}();

            self::assertStringNotContainsString('v.vid', $this->facetDql, $facet);
        }
    }

    public function testTheFacetsOfAJournalDisplayingTheEmptyVolumesCountAllItsVolumes(): void
    {
        foreach (['getRange', 'getTypes'] as $facet) {
            $this->repository->{$facet}(self::OTHER_JOURNAL, true, null, [], true);

            self::assertStringNotContainsString('v.vid', $this->facetDql, $facet);
            self::assertStringContainsString('v.rvid = :rvId', $this->facetDql, $facet);
        }
    }

    public function testAVolumeHoldsAPublishedPaper(): void
    {
        self::assertTrue($this->repository->hasPublishedPaper(10));
        // with an unpublished paper only, then without any
        self::assertFalse($this->repository->hasPublishedPaper(21));
        self::assertFalse($this->repository->hasPublishedPaper(23));
    }

    /**
     * @return list<int>
     */
    private function facetVids(): array
    {
        preg_match_all('/v\.vid = (\d+)/', $this->facetDql, $matches);
        $vids = array_map(intval(...), $matches[1]);
        sort($vids);

        return $vids;
    }

    /**
     * @param list<array{vid: int}> $rows
     */
    private function queryBuilderReturning(array $rows): QueryBuilder
    {
        $query = $this->createStub(Query::class);
        $query->method('getArrayResult')->willReturn($rows);
        $query->method('getResult')->willReturn($rows);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getQuery')->willReturn($query);

        return $queryBuilder;
    }
}
