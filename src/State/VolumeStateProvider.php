<?php

namespace App\State;

use ApiPlatform\Doctrine\Orm\Paginator;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Doctrine\UnpaginatedCollectionLimitExtension;
use App\Entity\Review;
use App\Entity\ReviewSetting;
use App\Entity\Volume;
use App\Exception\ResourceNotFoundException;
use App\Repository\VolumeRepository;
use App\Security\ManagedJournals;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class VolumeStateProvider extends AuthenticationStateProvider implements ProviderInterface
{
    public function __construct(
        EntityManagerInterface $entityManager,
        LoggerInterface $logger,
        Pagination $pagination,
        Security $security,
        private readonly UnpaginatedCollectionLimitExtension $unpaginatedCollectionLimit
    )
    {
        parent::__construct($entityManager, $logger, $pagination, $security);
    }

    /**
     * @param Operation $operation
     * @param array $uriVariables
     * @param array $context
     * @return object|array|object[]|null
     * @throws ResourceNotFoundException
     */

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        if ($operation->getClass() !== Volume::class) {
            return null;
        }

        $this->checkAndProcessFilters($context);


        // Récupération des paramètres de pagination (page, limit)
        [$page, , $limit] = $this->pagination->getPagination($operation, $context);

        $iPaginationEnabled = $this->pagination->isEnabled($operation, $context);

        /** @var VolumeRepository $volumeRepo */
        $volumeRepo = $this->entityManager->getRepository(Volume::class);

        if ($operation instanceof CollectionOperationInterface) {
            // the lists: the volumes without published paper of the journals managed by the secretaries and of the
            // volumes assigned to the editors (the unpublished papers are added by VolumeSubscriber)
            $managedJournal = ManagedJournals::managedJournal($this->security);
            $context['filters'][VolumeRepository::MANAGED_JOURNAL_FILTER] = $managedJournal;
            $context['filters'][VolumeRepository::ASSIGNED_VOLUMES_FILTER] = $managedJournal === null ?
                $volumeRepo->findAssignedEditorVolumeIds(ManagedJournals::assignableEditor($this->security)) : [];
            $filters = $context['filters'];

            if ($iPaginationEnabled) {
                $doctrinePaginator = $volumeRepo->listPaginator($page, $limit, $filters);
                return new Paginator($doctrinePaginator);
            }

            // Capped like the Doctrine collections (?pagination=false), see UnpaginatedCollectionLimitExtension
            return $this->unpaginatedCollectionLimit->getResult($volumeRepo->listQuery($filters), Volume::class, $operation, $context);
        }

        // return a single volume
        $vid = $uriVariables['vid'] ?? null;

        if (!$vid) {
            return null;
        }

        $criteria = ['vid' => $vid];

        // the volume must belong to the requested journal (rvcode)
        if (isset($context['filters']['rvid'])) {
            $criteria['rvid'] = $context['filters']['rvid'];
        }

        $volume = $volumeRepo->findOneBy($criteria);

        // Its papers are set by VolumeSubscriber: the published ones, all of them for the users who manage the volume
        return $volume instanceof Volume && $this->isVolumeOpened($volume, $volumeRepo) ? $volume : null;
    }

    /**
     * A volume without published paper only opens when its journal displays the empty volumes (displayEmptyVolumes),
     * as in the lists, or for the users who manage it (secretaries of its journal, editors assigned to it), who have
     * it in their lists; it is not found (404) otherwise. Episciences only applies the setting to its list and opens
     * every volume by its URL (VolumeController::viewAction()): the API deliberately differs, so that the front-ends
     * do not show the volumes the journal hides.
     *
     * The setting is the one of the journal of the volume: the answer does not depend on the requested journal
     * (rvcode), which is optional.
     */
    private function isVolumeOpened(Volume $volume, VolumeRepository $volumeRepo): bool
    {
        $vid = (int)$volume->getVid();

        if ($volumeRepo->hasPublishedPaper($vid) || ManagedJournals::isManaged(ManagedJournals::managedJournal($this->security), $volume->getRvid())) {
            return true;
        }

        $journal = $this->entityManager->getRepository(Review::class)->findOneBy(['rvid' => $volume->getRvid()]);

        if ($journal?->getSetting(ReviewSetting::DISPLAY_EMPTY_VOLUMES)) {
            return true;
        }

        return in_array($vid, $volumeRepo->findAssignedEditorVolumeIds(ManagedJournals::assignableEditor($this->security)), true);
    }
}
