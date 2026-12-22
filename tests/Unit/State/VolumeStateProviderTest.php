<?php

declare(strict_types=1);

namespace App\Tests\Unit\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\Pagination\Pagination;
use App\Doctrine\CollectionItemCounter;
use App\Doctrine\UnpaginatedCollectionLimitExtension;
use App\Entity\Review;
use App\Entity\ReviewSetting;
use App\Entity\User;
use App\Entity\Volume;
use App\Repository\ReviewRepository;
use App\Repository\VolumeRepository;
use App\State\VolumeStateProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * The volumes requested without pagination are capped like the Doctrine collections.
 * A single volume is only returned for the requested journal.
 * A page lower than 1 is rejected.
 */
class VolumeStateProviderTest extends TestCase
{
    private const int MAX_ITEMS = 2;

    private Request $request;

    protected function setUp(): void
    {
        $this->request = new Request();
    }

    public function testUnpaginatedVolumesAboveTheMaximumAreTruncatedAndFlagged(): void
    {
        $volumes = $this->createVolumes(self::MAX_ITEMS + 1);

        $result = $this->provide($volumes);

        $this->assertSame(array_slice($volumes, 0, self::MAX_ITEMS), $result);
        $this->assertSame(self::MAX_ITEMS, $this->request->attributes->get(UnpaginatedCollectionLimitExtension::TRUNCATED_ATTRIBUTE));
        $this->assertSame(self::MAX_ITEMS + 1, $this->request->attributes->get(UnpaginatedCollectionLimitExtension::TOTAL_ITEMS_ATTRIBUTE));
    }

    public function testUnpaginatedVolumesWithinTheMaximumAreUnchanged(): void
    {
        $volumes = $this->createVolumes(self::MAX_ITEMS);

        $this->assertSame($volumes, $this->provide($volumes));
        $this->assertFalse($this->request->attributes->has(UnpaginatedCollectionLimitExtension::TRUNCATED_ATTRIBUTE));
        $this->assertFalse($this->request->attributes->has(UnpaginatedCollectionLimitExtension::TOTAL_ITEMS_ATTRIBUTE));
    }

    public function testVolumeIsSearchedInTheRequestedJournal(): void
    {
        $this->assertCriteria(['rvid' => 8], ['vid' => 1083, 'rvid' => 8]);
    }

    public function testVolumeIsSearchedInAllJournalsWithoutJournal(): void
    {
        $this->assertCriteria([], ['vid' => 1083]);
    }

    /**
     * In the lists, the role of the token only opens the volumes without published paper of its journal, EPI
     * administrators included, or the volumes assigned to the editor
     */
    #[TestWith([['ROLE_MEMBER'], null, []])]
    #[TestWith([['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], null, [7]])]
    #[TestWith([['ROLE_MEMBER', 'ROLE_COPYEDITOR'], null, []])]
    #[TestWith([['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR', 'ROLE_SECRETARY'], 8, []])]
    #[TestWith([['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR', 'ROLE_SECRETARY', 'ROLE_EPIADMIN'], 8, []])]
    public function testTheManagedJournalsArePassedToTheRepository(array $roles, ?int $managedJournal, array $assignedVolumes): void
    {
        $user = new User();
        $user->setCurrentJournalID(8);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        $volumeRepository = $this->createMock(VolumeRepository::class);
        // the volumes assigned to the user as editor, read only when they do not manage the journal
        $volumeRepository->method('findAssignedEditorVolumeIds')->willReturnCallback(
            static fn(?User $editor): array => $editor instanceof User && in_array('ROLE_GUEST_EDITOR', $roles, true) ? [7] : []
        );
        // the filters of the list are checked, then the reading stops: the pagination of the result is not tested here
        $volumeRepository->expects($this->once())->method('listPaginator')
            ->with(1, 30, $this->callback(static fn(array $filters): bool =>
                $filters[VolumeRepository::MANAGED_JOURNAL_FILTER] === $managedJournal &&
                $filters[VolumeRepository::ASSIGNED_VOLUMES_FILTER] === $assignedVolumes
            ))
            ->willThrowException(new \LogicException('filters checked'));

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($volumeRepository);

        $pagination = new Pagination();

        $provider = new VolumeStateProvider(
            $entityManager,
            $this->createStub(LoggerInterface::class),
            $pagination,
            $security,
            new UnpaginatedCollectionLimitExtension($pagination, $this->createStub(ManagerRegistry::class), new RequestStack(), $this->createStub(CollectionItemCounter::class))
        );

        $operation = new GetCollection(class: Volume::class);

        $this->expectExceptionMessage('filters checked');

        $provider->provide($operation, [], ['operation' => $operation, 'filters' => []]);
    }

    /**
     * A volume without published paper opens when its journal displays the empty volumes, or for the users who manage
     * it: the secretaries of its journal (8) and the editors assigned to it
     *
     * @param list<string> $roles roles of the token, in the journal $tokenJournal
     * @param list<int> $assignedVolumes
     */
    #[TestWith([true, null, [], 8, [], true])] // holds a published paper
    #[TestWith([false, '1', [], 8, [], true])] // displayed by its journal
    #[TestWith([false, '0', [], 8, [], false])]
    #[TestWith([false, null, [], 8, [], false])] // setting never saved
    #[TestWith([false, '0', ['ROLE_SECRETARY'], 8, [], true])]
    #[TestWith([false, '0', ['ROLE_SECRETARY'], 9, [], false])] // secretary of another journal
    #[TestWith([false, '0', ['ROLE_GUEST_EDITOR'], 8, [1083], true])]
    #[TestWith([false, '0', ['ROLE_GUEST_EDITOR'], 8, [7], false])] // assigned to another volume
    public function testAVolumeWithoutPublishedPaper(bool $hasPublishedPaper, ?string $displayEmptyVolumes, array $roles, int $tokenJournal, array $assignedVolumes, bool $isOpened): void
    {
        $volume = $this->createStub(Volume::class);
        $volume->method('getVid')->willReturn(1083);
        $volume->method('getRvid')->willReturn(8);

        $volumeRepository = $this->createStub(VolumeRepository::class);
        $volumeRepository->method('findOneBy')->willReturn($volume);
        $volumeRepository->method('hasPublishedPaper')->willReturn($hasPublishedPaper);
        $volumeRepository->method('findAssignedEditorVolumeIds')->willReturnCallback(static fn(?User $editor): array => $editor instanceof User ? $assignedVolumes : []);

        $journal = $this->createStub(Review::class);
        $journal->method('getSetting')->willReturnCallback(static fn(string $name): ?string => $name === ReviewSetting::DISPLAY_EMPTY_VOLUMES ? $displayEmptyVolumes : null);

        // the setting is the one of the journal of the volume, without rvcode
        $reviewRepository = $this->createStub(ReviewRepository::class);
        $reviewRepository->method('findOneBy')->willReturnCallback(static fn(array $criteria): ?Review => $criteria === ['rvid' => 8] ? $journal : null);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(static fn(string $class): object => $class === Review::class ? $reviewRepository : $volumeRepository);

        $user = new User();
        $user->setCurrentJournalID($tokenJournal);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($roles === [] ? null : $user);
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        $pagination = new Pagination();

        $provider = new VolumeStateProvider(
            $entityManager,
            $this->createStub(LoggerInterface::class),
            $pagination,
            $security,
            new UnpaginatedCollectionLimitExtension($pagination, $this->createStub(ManagerRegistry::class), new RequestStack(), $this->createStub(CollectionItemCounter::class))
        );

        $operation = new Get(class: Volume::class);

        $this->assertSame($isOpened ? $volume : null, $provider->provide($operation, ['vid' => 1083], ['operation' => $operation, 'filters' => []]));
    }

    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['abc'])]
    public function testPageLowerThanOneIsRejected(string $page): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($this->createStub(VolumeRepository::class));

        $pagination = new Pagination();

        $provider = new VolumeStateProvider(
            $entityManager,
            $this->createStub(LoggerInterface::class),
            $pagination,
            $this->createStub(Security::class),
            new UnpaginatedCollectionLimitExtension($pagination, $this->createStub(ManagerRegistry::class), new RequestStack(), $this->createStub(CollectionItemCounter::class))
        );

        $operation = new GetCollection(class: Volume::class);

        $this->expectException(BadRequestHttpException::class);

        $provider->provide($operation, [], ['operation' => $operation, 'filters' => ['page' => $page]]);
    }

    private function assertCriteria(array $filters, array $expectedCriteria): void
    {
        $volume = $this->createStub(Volume::class);
        $volume->method('getVid')->willReturn(1083);

        $volumeRepository = $this->createMock(VolumeRepository::class);
        $volumeRepository->expects($this->once())->method('findOneBy')->with($expectedCriteria)->willReturn($volume);
        $volumeRepository->method('hasPublishedPaper')->willReturn(true);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($volumeRepository);

        $pagination = new Pagination();

        $provider = new VolumeStateProvider(
            $entityManager,
            $this->createStub(LoggerInterface::class),
            $pagination,
            $this->createStub(Security::class),
            new UnpaginatedCollectionLimitExtension($pagination, $this->createStub(ManagerRegistry::class), new RequestStack(), $this->createStub(CollectionItemCounter::class))
        );

        $operation = new Get(class: Volume::class);

        $this->assertSame($volume, $provider->provide($operation, ['vid' => 1083], ['operation' => $operation, 'filters' => $filters]));
    }

    /**
     * @param Volume[] $volumes volumes returned by the database
     * @return mixed
     */
    private function provide(array $volumes): mixed
    {
        $query = $this->createStub(Query::class);
        $query->method('getResult')->willReturn($volumes);

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('getDQLPart')->willReturn([]);
        $queryBuilder->method('getQuery')->willReturn($query);
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->expects($this->once())->method('setMaxResults')->with(self::MAX_ITEMS + 1)->willReturnSelf();

        $volumeRepository = $this->createStub(VolumeRepository::class);
        $volumeRepository->method('listQuery')->willReturn($queryBuilder);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($volumeRepository);

        $pagination = new Pagination(['client_enabled' => true, 'maximum_items_per_page' => self::MAX_ITEMS]);

        $requestStack = new RequestStack();
        $requestStack->push($this->request);

        $provider = new VolumeStateProvider(
            $entityManager,
            $this->createStub(LoggerInterface::class),
            $pagination,
            $this->createStub(Security::class),
            new UnpaginatedCollectionLimitExtension($pagination, $this->createStub(ManagerRegistry::class), $requestStack, $this->itemCounter(count($volumes)))
        );

        $operation = new GetCollection(class: Volume::class);

        return $provider->provide($operation, [], ['operation' => $operation, 'filters' => ['pagination' => 'false']]);
    }

    private function itemCounter(int $total): CollectionItemCounter
    {
        $counter = $this->createStub(CollectionItemCounter::class);
        $counter->method('count')->willReturn($total);

        return $counter;
    }

    /**
     * @return Volume[]
     */
    private function createVolumes(int $count): array
    {
        return array_map(static fn(): Volume => new Volume(), range(1, $count));
    }
}
