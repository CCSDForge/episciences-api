<?php

namespace App\Tests\Unit\EventSubscriber;

use App\Entity\Paper;
use App\Entity\User;
use App\Entity\Volume;
use App\Entity\VolumePaperPosition;
use App\EventSubscriber\VolumeSubscriber;
use App\Repository\VolumeRepository;
use ApiPlatform\Doctrine\Orm\Paginator;
use Doctrine\ORM\Query;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class VolumeSubscriberTest extends TestCase
{
    private Security&MockObject $security;
    private VolumeRepository&MockObject $volumeRepo;
    private VolumeSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->security    = $this->createMock(Security::class);
        $this->volumeRepo  = $this->createMock(VolumeRepository::class);
        $this->subscriber  = new VolumeSubscriber($this->security, $this->volumeRepo);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Connects a user holding the roles (with their parents) in the journal of the token.
     *
     * @param list<string> $roles
     */
    private function connectAs(array $roles, int $rvId): void
    {
        $user = new User();
        $user->setCurrentJournalID($rvId);

        $this->security->method('getUser')->willReturn($user);
        $this->security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));
    }

    /**
     * A volume of the journal, whose two papers are expected to be set: one private, one public.
     */
    private function volumeWithPapers(int $rvId, int $expectedCount): Volume
    {
        $this->volumeRepo
            ->method('fetchSortedPapersByVolumes')
            ->with([1])
            ->willReturn([1 => [
                'privateCollection' => new ArrayCollection([$this->createMock(Paper::class)]),
                'publicCollection' => new ArrayCollection([$this->createMock(Paper::class)]),
            ]]);

        $volume = $this->createMock(Volume::class);
        $volume->method('getVid')->willReturn(1);
        $volume->method('getRvid')->willReturn($rvId);
        $volume->expects($this->once())
            ->method('setPapers')
            ->with($this->callback(static fn(ArrayCollection $c): bool => count($c) === $expectedCount))
            ->willReturnSelf();
        $volume->method('getPapers')->willReturn(new ArrayCollection());

        return $volume;
    }

    private function makeEvent(mixed $result): ViewEvent
    {
        $kernel  = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/api/volumes');
        return new ViewEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $result);
    }

    // ------------------------------------------------------------------ metadata

    public function testGetSubscribedEventsListensOnViewPreSerialize(): void
    {
        $events = VolumeSubscriber::getSubscribedEvents();
        $this->assertArrayHasKey(KernelEvents::VIEW, $events);
        $this->assertSame('processVolumePapersCollection', $events[KernelEvents::VIEW][0]);
    }

    // ------------------------------------------------------------------ single Volume item — secretary of its journal sees private + public

    public function testSecretaryOfTheJournalSeesAllPapers(): void
    {
        $this->connectAs(['ROLE_SECRETARY'], 1);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->volumeWithPapers(1, 2)));
    }

    // ------------------------------------------------------------------ the managed volume lists its papers in the order of the volume

    public function testTheManagedVolumeKeepsTheOrderOfTheVolume(): void
    {
        $this->connectAs(['ROLE_SECRETARY'], 1);

        $paper = static fn(int $paperId, ?int $position, int $status): Paper => new Paper()
            ->setPaperid($paperId)
            ->setStatus($status)
            ->setVolumePaperPosition($position === null ? null : new VolumePaperPosition()->setVid(1)->setPaperid($paperId)->setPosition($position));

        $this->volumeRepo
            ->method('fetchSortedPapersByVolumes')
            ->willReturn([1 => [
                'privateCollection' => new ArrayCollection([$paper(30, 1, Paper::STATUS_SUBMITTED), $paper(10, null, Paper::STATUS_SUBMITTED)]),
                'publicCollection' => new ArrayCollection([$paper(20, 0, Paper::STATUS_PUBLISHED), $paper(40, 2, Paper::STATUS_PUBLISHED), $paper(5, null, Paper::STATUS_PUBLISHED)]),
            ]]);

        $volume = new Volume()->setVid(1)->setRvid(1);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($volume));

        $this->assertSame(
            [20, 30, 40, 5, 10],
            array_map(static fn(Paper $paper): int => $paper->getPaperid(), $volume->getPapers()->toArray())
        );
    }

    // ------------------------------------------------------------------ single Volume item — secretary of another journal sees only public

    public function testSecretaryOfAnotherJournalSeesOnlyPublicPapers(): void
    {
        $this->connectAs(['ROLE_SECRETARY'], 2);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->volumeWithPapers(1, 1)));
    }

    // ------------------------------------------------------------------ single Volume item — editor assigned to the volume sees private + public

    public function testEditorAssignedToTheVolumeSeesAllPapers(): void
    {
        $this->connectAs(['ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 1);
        $this->volumeRepo->method('findAssignedEditorVolumeIds')->willReturn([1]);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->volumeWithPapers(1, 2)));
    }

    // ------------------------------------------------------------------ single Volume item — editor not assigned to the volume sees only public

    public function testEditorNotAssignedToTheVolumeSeesOnlyPublicPapers(): void
    {
        $this->connectAs(['ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 1);
        $this->volumeRepo->method('findAssignedEditorVolumeIds')->willReturn([2]);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->volumeWithPapers(1, 1)));
    }

    // ------------------------------------------------------------------ single Volume item — EPI administrator of another journal sees only public

    public function testEpiAdminOfAnotherJournalSeesOnlyPublicPapers(): void
    {
        $this->connectAs(['ROLE_EPIADMIN', 'ROLE_SECRETARY'], 2);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->volumeWithPapers(1, 1)));
    }

    // ------------------------------------------------------------------ single Volume item — non-secretary sees only public

    public function testNonSecretarySeesOnlyPublicPapers(): void
    {
        $paper2 = $this->createMock(Paper::class);
        $publicCollection = new ArrayCollection([$paper2]);

        $this->volumeRepo
            ->method('fetchSortedPapersByVolumes')
            ->willReturn([1 => ['privateCollection' => new ArrayCollection(), 'publicCollection' => $publicCollection]]);


        $volume = $this->createMock(Volume::class);
        $volume->method('getVid')->willReturn(1);
        $volume->expects($this->once())
            ->method('setPapers')
            ->with($publicCollection)
            ->willReturnSelf();
        $volume->method('getPapers')->willReturn(new ArrayCollection());

        $this->subscriber->processVolumePapersCollection($this->makeEvent($volume));
    }

    // ------------------------------------------------------------------ empty fetchSortedPapersByVolumes result falls back to empty collections

    public function testEmptyFetchSortedPapersByVolumesUsesEmptyCollections(): void
    {
        $this->volumeRepo->method('fetchSortedPapersByVolumes')->willReturn([]);

        $volume = $this->createMock(Volume::class);
        $volume->method('getVid')->willReturn(1);
        $volume->expects($this->once())
            ->method('setPapers')
            ->with($this->callback(static fn(ArrayCollection $c) => $c->isEmpty()))
            ->willReturnSelf();
        $volume->method('getPapers')->willReturn(new ArrayCollection());

        $this->subscriber->processVolumePapersCollection($this->makeEvent($volume));
    }

    // ------------------------------------------------------------------ paginated collection

    /**
     * @param list<Volume> $volumes
     */
    private function paginator(array $volumes): Paginator
    {
        $query = $this->createStub(Query::class);
        $query->method('getFirstResult')->willReturn(0);
        $query->method('getMaxResults')->willReturn(30);

        $doctrinePaginator = $this->createStub(DoctrinePaginator::class);
        $doctrinePaginator->method('getQuery')->willReturn($query);
        $doctrinePaginator->method('getIterator')->willReturn(new \ArrayIterator($volumes));

        return new Paginator($doctrinePaginator);
    }

    public function testPaginatedVolumesAreProcessed(): void
    {
        $this->connectAs(['ROLE_SECRETARY'], 1);

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->paginator([$this->volumeWithPapers(1, 2)])));
    }

    /**
     * As for the item and the array, a failure on a page of volumes is not swallowed: the response is an error, not
     * volumes whose papers were not processed.
     */
    public function testAFailureOnPaginatedVolumesPropagates(): void
    {
        $this->volumeRepo->method('fetchSortedPapersByVolumes')->willThrowException(new \RuntimeException('query failed'));

        $volume = $this->createMock(Volume::class);
        $volume->method('getVid')->willReturn(1);
        $volume->expects($this->never())->method('setPapers');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('query failed');

        $this->subscriber->processVolumePapersCollection($this->makeEvent($this->paginator([$volume])));
    }

    // ------------------------------------------------------------------ array of volumes

    public function testArrayOfVolumesIsProcessed(): void
    {
        $this->volumeRepo->method('fetchSortedPapersByVolumes')->willReturn([]);

        $volume = $this->createMock(Volume::class);
        $volume->method('getVid')->willReturn(1);
        $volume->expects($this->once())->method('setPapers')->willReturnSelf();
        $volume->method('getPapers')->willReturn(new ArrayCollection());

        $this->subscriber->processVolumePapersCollection($this->makeEvent([$volume]));
    }

    // ------------------------------------------------------------------ array with non-Volume items skips them

    public function testArrayWithNonVolumeItemsSkipsNonVolumes(): void
    {
        // No volumeRepo call expected since no Volume in array
        $this->volumeRepo->expects($this->never())->method('fetchSortedPapersByVolumes');

        $this->subscriber->processVolumePapersCollection($this->makeEvent([new \stdClass()]));
    }

    // ------------------------------------------------------------------ unrelated result is ignored

    public function testUnrelatedResultIsIgnored(): void
    {
        $this->volumeRepo->expects($this->never())->method('fetchSortedPapersByVolumes');

        $this->subscriber->processVolumePapersCollection($this->makeEvent(new \stdClass()));
    }

    // ------------------------------------------------------------------ multiple volumes in array — fetched in a single query, each processed independently

    public function testMultipleVolumesInArrayAreEachProcessed(): void
    {
        $this->volumeRepo
            ->expects($this->once())
            ->method('fetchSortedPapersByVolumes')
            ->with([1, 2])
            ->willReturn([]);

        $volume1 = $this->createMock(Volume::class);
        $volume1->method('getVid')->willReturn(1);
        $volume1->expects($this->once())->method('setPapers')->willReturnSelf();
        $volume1->method('getPapers')->willReturn(new ArrayCollection());

        $volume2 = $this->createMock(Volume::class);
        $volume2->method('getVid')->willReturn(2);
        $volume2->expects($this->once())->method('setPapers')->willReturnSelf();
        $volume2->method('getPapers')->willReturn(new ArrayCollection());

        $this->subscriber->processVolumePapersCollection($this->makeEvent([$volume1, $volume2]));
    }
}
