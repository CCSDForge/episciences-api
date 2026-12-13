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
 * volumes assigned to the editor (VolumeRepository::ASSIGNED_VOLUMES_FILTER).
 */
class VolumeRepositoryManagedJournalsTest extends TestCase
{
    private const int TOKEN_JOURNAL = 5;
    private const int OTHER_JOURNAL = 1;

    /** Volumes of the master volumes query: vid => [rvid, holds a published paper] */
    private const array VOLUMES = [
        10 => [self::OTHER_JOURNAL, true],
        11 => [self::OTHER_JOURNAL, false],
        20 => [self::TOKEN_JOURNAL, true],
        21 => [self::TOKEN_JOURNAL, false],
        22 => [self::TOKEN_JOURNAL, false],
    ];

    /** Volume assigned to the editor */
    private const array ASSIGNED = [21];

    private VolumeRepository&MockObject $repository;

    protected function setUp(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(Volume::class));
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn(): QueryBuilder => new QueryBuilder($entityManager));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $secondaryVolumes = $this->createStub(VolumePaperRepository::class);
        $secondaryVolumes->method('getNoEmptySecondaryVolumes')->willReturn($this->queryBuilderReturning([]));

        $this->repository = $this->getMockBuilder(VolumeRepository::class)
            ->setConstructorArgs([$registry, $this->createStub(PapersRepository::class), $secondaryVolumes, new NullLogger()])
            ->onlyMethods(['getNoEmptyMasterVolumesQuery', 'findOneBy'])
            ->getMock();

        $this->repository->method('getNoEmptyMasterVolumesQuery')->willReturnCallback(
            fn(?int $rvId = null, bool $strictlyPublished = true, int|array|null $ids = null): QueryBuilder => $this->queryBuilderReturning(
                array_map(static fn(int $vid): array => ['vid' => $vid], array_keys(array_filter(
                    self::VOLUMES,
                    static fn(array $volume, int $vid): bool => ($rvId === null || $volume[0] === $rvId)
                        && (!$strictlyPublished || $volume[1])
                        && ($ids === null || in_array($vid, (array)$ids, true)),
                    ARRAY_FILTER_USE_BOTH
                )))
            )
        );
        $this->repository->method('findOneBy')->willReturnCallback(static fn(): Volume => new Volume());
    }

    /**
     * @return iterable<string, array{0: int|null, 1: int|null, 2: list<int>, 3?: list<int>}>
     */
    public static function listProvider(): iterable
    {
        yield 'offline mode, every journal' => [null, null, [10, 20]];
        yield 'managed journal requested' => [self::TOKEN_JOURNAL, self::TOKEN_JOURNAL, [20, 21, 22]];
        yield 'other journal requested' => [self::OTHER_JOURNAL, self::TOKEN_JOURNAL, [10]];
        yield 'every journal, managed one included' => [null, self::TOKEN_JOURNAL, [10, 20, 21, 22]];
        yield 'editor, every journal' => [null, null, [10, 20, 21], self::ASSIGNED];
        yield 'editor, journal of the token' => [self::TOKEN_JOURNAL, null, [20, 21], self::ASSIGNED];
        yield 'editor, other journal' => [self::OTHER_JOURNAL, null, [10], self::ASSIGNED];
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
     * @return iterable<string, array{0: int, 1: int|null, 2: bool, 3?: list<int>}>
     */
    public static function itemProvider(): iterable
    {
        yield 'published volume, offline mode' => [10, null, true];
        yield 'unpublished volume, offline mode' => [21, null, false];
        yield 'unpublished volume of the managed journal' => [21, self::TOKEN_JOURNAL, true];
        yield 'unpublished volume of another journal' => [11, self::TOKEN_JOURNAL, false];
        yield 'unpublished volume assigned to the editor' => [21, null, true, self::ASSIGNED];
        yield 'unpublished volume not assigned to the editor' => [22, null, false, self::ASSIGNED];
    }

    /**
     * @param list<int> $assignedVolumes
     */
    #[DataProvider('itemProvider')]
    public function testFoundVolume(int $vid, ?int $managedJournal, bool $isFound, array $assignedVolumes = []): void
    {
        $volume = $this->repository->findOneByWithContext(['vid' => $vid], null, [
            VolumeRepository::MANAGED_JOURNAL_FILTER => $managedJournal,
            VolumeRepository::ASSIGNED_VOLUMES_FILTER => $assignedVolumes,
        ]);

        self::assertSame($isFound, $volume instanceof Volume);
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
