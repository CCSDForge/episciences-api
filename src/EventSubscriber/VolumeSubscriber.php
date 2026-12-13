<?php

namespace App\EventSubscriber;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Symfony\EventListener\EventPriorities;
use App\Entity\Volume;
use App\Repository\VolumeRepository;
use App\Security\ManagedJournals;
use App\Security\Voter\PapersVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Bundle\SecurityBundle\Security;

readonly class VolumeSubscriber implements EventSubscriberInterface
{

    public function __construct(private Security $security, private VolumeRepository $volumeRepository, private LoggerInterface $logger)
    {

    }

    /**
     * La collection originale de papiers ne comprend que ceux du volume principal.
     * Cela permettra de résoudre le problème en retravaillant la collection avant la sérialisation
     * @param ViewEvent $event
     * @return void
     */
    public function processVolumePapersCollection(ViewEvent $event): void
    {
        $object = $event->getControllerResult();

        if ($object instanceof Volume) { // applied to Item
            $this->processVolumes([$object]);

        } elseif ($object instanceof Paginator) { // applied to paginated Collection

            try {
                $this->processVolumes(iterator_to_array($object->getIterator(), false));
            } catch (\Exception $e) {
                $this->logger->error($e->getMessage());
            }

        } elseif (is_array($object)) { // applied to Collection without pagination
            $this->processVolumes($object);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::VIEW => ['processVolumePapersCollection', EventPriorities::PRE_SERIALIZE],];
    }

    /**
     * Fetches the papers of all the volumes in a single query (avoids one query per volume).
     */
    private function processVolumes(array $objects): void
    {
        /** @var Volume[] $volumes */
        $volumes = array_values(array_filter(
            $objects,
            static fn($object): bool => $object instanceof Volume && $object->getVid() !== null
        ));

        if ($volumes === []) {
            return;
        }

        $sortedPapers = $this->volumeRepository->fetchSortedPapersByVolumes(
            array_map(static fn(Volume $volume): int => $volume->getVid(), $volumes)
        );

        // the unpublished papers are only listed in the volumes of the journals managed by the secretaries,
        // and in the volumes assigned to the editors
        $managedJournal = ManagedJournals::managedJournal($this->security);
        $assignedVolumes = $managedJournal === null ?
            $this->volumeRepository->findAssignedEditorVolumeIds(ManagedJournals::assignableEditor($this->security)) : [];

        foreach ($volumes as $volume) {
            $isManaged = ManagedJournals::isManaged($managedJournal, $volume->getRvid()) || in_array($volume->getVid(), $assignedVolumes, true);
            $this->processVolume($volume, $sortedPapers[$volume->getVid()] ?? [], $isManaged);
        }
    }

    private function processVolume(Volume $volume, array $sortedPapers, bool $isManaged): void
    {
        $privateCollection = $sortedPapers['privateCollection'] ?? new ArrayCollection();
        $publicCollection = $sortedPapers['publicCollection'] ?? new ArrayCollection();

        if ($isManaged) {
            // The repository reads the papers in the order of the volume but splits them by status: appended to each
            // other, the two collections listed the unpublished papers first, whatever their position. Hence the merged
            // list is sorted again in the order of the volume (position, the papers without position last, then paper).
            $volume->setPapers(new ArrayCollection(Volume::sortPapers(array_merge($privateCollection->toArray(), $publicCollection->toArray()))));
        } else {
            $volume->setPapers($publicCollection);
        }
    }
}
