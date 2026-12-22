<?php

namespace App\Repository;

use App\Entity\Paper;
use App\Entity\ReviewSetting;
use App\Entity\User;
use App\Entity\UserAssignment;
use App\Entity\Volume;
use App\Entity\VolumePaper;
use App\Entity\VolumePaperPosition;
use App\Security\ManagedJournals;
use App\Traits\CommitteeTrait;
use App\Traits\ToolsTrait;
use App\Traits\VolumeTrait;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator as DoctrinePaginator;


class VolumeRepository extends AbstractRepository implements RangeInterface
{
    use CommitteeTrait;
    use ToolsTrait;
    use VolumeTrait;

    /**
     * Filter of the journals whose volumes holding no published paper are listed, with their unpublished papers:
     * the journal of the token when the user manages it (ManagedJournals::managedJournal()), null otherwise.
     */
    public const string MANAGED_JOURNAL_FILTER = 'managedJournal';

    /**
     * Filter of the volumes the user is assigned to as editor (findAssignedEditorVolumeIds()): listed even without
     * published paper, with their unpublished papers.
     */
    public const string ASSIGNED_VOLUMES_FILTER = 'assignedVolumes';

    /** @var array<string, list<int>> volumes assigned to an editor, by uid and journal */
    private array $assignedEditorVolumeIds = [];

    public function __construct(ManagerRegistry $registry, private readonly PapersRepository $papersRepository, private readonly VolumePaperRepository $volumePaperRepository, private readonly LoggerInterface $logger)
    {
        parent::__construct($registry, Volume::class);
    }

    /**
     * The years of the volumes of the journal (every journal when null).
     *
     * @param int|null $managedJournal journal whose volumes holding no published paper are counted (MANAGED_JOURNAL_FILTER)
     * @param list<int> $assignedVolumes volumes counted even without published paper (ASSIGNED_VOLUMES_FILTER)
     * @param bool $visibleOnly count the volumes listed by listQuery() only, also for every journal (see applyVisibleVolumes())
     */
    public function getRange(int|string|null $journalIdentifier = null, bool $isEmptyVolumeDisplayed = false, ?int $managedJournal = null, array $assignedVolumes = [], bool $visibleOnly = false): array
    {
        $qb = $this->createQueryBuilder('v');
        $qb->distinct();
        $qb->select("v.vol_year AS year");

        $this->applyVisibleVolumes($qb, $journalIdentifier, $isEmptyVolumeDisplayed, $managedJournal, $assignedVolumes, $visibleOnly);

        $qb->orderBy('year', \SortDirection::Descending);
        $result = $this->arrayCleaner(array_column(array_values($qb->getQuery()->getResult()), 'year'));
        $this->processYearRanges($result);
        return $result;

    }


    /**
     * The types of the volumes of the journal (every journal when null).
     *
     * @param int|null $managedJournal journal whose volumes holding no published paper are counted (MANAGED_JOURNAL_FILTER)
     * @param list<int> $assignedVolumes volumes counted even without published paper (ASSIGNED_VOLUMES_FILTER)
     * @param bool $visibleOnly count the volumes listed by listQuery() only, also for every journal (see applyVisibleVolumes())
     */
    public function getTypes(int|string|null $journalIdentifier = null, bool $isEmptyVolumeDisplayed = false, ?int $managedJournal = null, array $assignedVolumes = [], bool $visibleOnly = false): array
    {
        $distinctTypes = [];
        $qb = $this->createQueryBuilder('v');
        $qb->distinct();
        $qb->select("v.vol_type AS type");
        $qb->andWhere('v.vol_type IS NOT NULL');

        $this->applyVisibleVolumes($qb, $journalIdentifier, $isEmptyVolumeDisplayed, $managedJournal, $assignedVolumes, $visibleOnly);

        $set = $qb->getQuery()->getResult();

        foreach ($set as $type) {
            $diff = $this->checkArrayEquality($distinctTypes, $type['type']);
            $outOfDistinctTypes = $diff['arrayDiff']['out'] ?? [];
            if (!empty($outOfDistinctTypes)) {
                foreach ($outOfDistinctTypes as $value) {
                    $distinctTypes[] = $value;
                }
            }
        }

        return $distinctTypes;

    }

    /**
     * Restricts the facets to the volumes the list returns (listQuery()), so that a year or a type is only offered
     * when choosing it returns a volume: the volumes holding a published paper, all the volumes of the managed
     * journal and those assigned to the editor; every volume of a journal displaying the empty volumes.
     *
     * Without a journal, the facets were computed on every volume, while the list of every journal already hides the
     * volumes without published paper: $visibleOnly applies the same rule there. It is off by default, as the check
     * of the requested types (QueryTrait::processTypes()) accepts the types of every volume.
     *
     * @param list<int> $assignedVolumes
     */
    private function applyVisibleVolumes(QueryBuilder $qb, int|string|null $journalIdentifier, bool $isEmptyVolumeDisplayed, ?int $managedJournal, array $assignedVolumes, bool $visibleOnly): void
    {
        $rvId = $journalIdentifier ? (int)$journalIdentifier : null;

        if ($rvId !== null) {
            $qb->andWhere('v.rvid = :rvId');
            $qb->setParameter('rvId', $rvId);
        }

        if ($isEmptyVolumeDisplayed || ($rvId === null && !$visibleOnly)) {
            return;
        }

        $this->andOrExp($qb, 'v.vid', $this->getVisibleVolumesIdentifiers($rvId, $managedJournal, null, $assignedVolumes), false);
    }

    /**
     * The editors of the volume, ordered by last name (public: no account identifier)
     * @return list<array{civ: ?string, screenName: string, orcid: ?string}>
     */
    public function getCommittee(int $rvId, int $vid): array
    {
        try {
            return $this->committee($rvId, $vid, 'volume', Volume::class, 'vid');
        } catch (\Exception $e) {
            $this->logger->critical($e->getMessage());
            return [];
        }
    }

    public function fetchSortedPapers(?int $vid = null): array
    {
        if ($vid === null) {
            return ['privateCollection' => new ArrayCollection(), 'publicCollection' => new ArrayCollection()];
        }

        return $this->fetchSortedPapersByVolumes([$vid])[$vid];
    }

    /**
     * Fetches the sorted papers of several volumes (primary and secondary) in a single query.
     *
     * @param int[] $vids
     * @return array<int, array{privateCollection: ArrayCollection, publicCollection: ArrayCollection}> indexed by vid
     * @throws Exception
     */
    public function fetchSortedPapersByVolumes(array $vids): array
    {
        $vids = array_values(array_unique(array_map('intval', $vids)));
        $sorted = [];

        foreach ($vids as $vid) {
            $sorted[$vid] = ['privateCollection' => new ArrayCollection(), 'publicCollection' => new ArrayCollection()];
        }

        if ($vids === []) {
            return $sorted;
        }

        $result = $this->sortedPaperRows($vids);

        $processed = [];

        foreach ($result as $values) {

            $vid = (int)$values['VID'];
            $paperId = (int)$values['PAPERID'];

            // Several versions of the same paper may be attached to the volume: the latest one (highest DOCID) is kept
            // To be checked : Inconsistency in the database: duplicate position
            if (isset($processed[$vid][$paperId])) {
                continue;
            }

            $processed[$vid][$paperId] = true;

            $paper = new Paper()
                ->setDocid((int)$values['DOCID'])
                ->setPaperid($paperId)
                ->setVid($vid)
                ->setStatus((int)$values['STATUS']);

            // Only create VolumePaperPosition if position is not NULL
            if ($values['POSITION'] !== null) {
                $paper->setVolumePaperPosition(
                    new VolumePaperPosition()
                        ->setVid($vid)
                        ->setPaperid($paperId)
                        ->setPosition((int)$values['POSITION'])
                );
            } else {
                $paper->setVolumePaperPosition(null);
            }

            $sorted[$vid][$paper->isPublished() ? 'publicCollection' : 'privateCollection']->add($paper);
        }

        return $sorted;
    }

    /**
     * The papers of the volumes (rows VID, DOCID, PAPERID, STATUS, POSITION), obsolete versions excluded:
     * the papers of which it is the volume and the papers attached to it (VOLUME_PAPER),
     * ordered by volume, position (the papers without position last), paper and latest version first.
     *
     * @param int[] $vids
     * @return list<array{VID: int, DOCID: int, PAPERID: int, STATUS: int, POSITION: int|null}>
     */
    private function sortedPaperRows(array $vids): array
    {
        $select = static fn(string $vid): array => [$vid . ' AS VID', 'paper.docid AS DOCID', 'paper.paperid AS PAPERID', 'paper.status AS STATUS', 'position.position AS POSITION'];

        $volumePapers = $this->getEntityManager()->createQueryBuilder()
            ->select(...$select('paper.vid'))
            ->from(Paper::class, 'paper')
            ->leftJoin(VolumePaperPosition::class, 'position', Join::WITH, 'position.vid = paper.vid AND position.paperid = paper.paperid')
            ->andWhere('paper.vid IN (:vids)')
            ->andWhere('paper.status != :obsolete')
            ->setParameter('vids', $vids, ArrayParameterType::INTEGER)
            ->setParameter('obsolete', Paper::STATUS_OBSOLETE)
            ->getQuery()
            ->getScalarResult();

        $attachedPapers = $this->getEntityManager()->createQueryBuilder()
            ->select(...$select('attached.vid'))
            ->from(VolumePaper::class, 'attached')
            ->innerJoin(Paper::class, 'paper', Join::WITH, 'paper.docid = attached.docid')
            ->leftJoin(VolumePaperPosition::class, 'position', Join::WITH, 'position.vid = attached.vid AND position.paperid = paper.paperid')
            ->andWhere('attached.vid IN (:vids)')
            ->andWhere('paper.status != :obsolete')
            ->setParameter('vids', $vids, ArrayParameterType::INTEGER)
            ->setParameter('obsolete', Paper::STATUS_OBSOLETE)
            ->getQuery()
            ->getScalarResult();

        $rows = array_map(static fn(array $row): array => [
            'VID' => (int)$row['VID'],
            'DOCID' => (int)$row['DOCID'],
            'PAPERID' => (int)$row['PAPERID'],
            'STATUS' => (int)$row['STATUS'],
            'POSITION' => $row['POSITION'] === null ? null : (int)$row['POSITION'],
        ], array_merge($volumePapers, $attachedPapers));

        // as the previous SQL query: ORDER BY VID, COALESCE(POSITION, 999999), PAPERID, DOCID DESC
        usort($rows, static fn(array $a, array $b): int => [$a['VID'], $a['POSITION'] ?? 999999, $a['PAPERID'], $b['DOCID']] <=> [$b['VID'], $b['POSITION'] ?? 999999, $b['PAPERID'], $a['DOCID']]);

        return $rows;
    }

    public function listQuery(array $filters = []): QueryBuilder
    {
        $alias = 'v';

        $rvId = $filters['rvid'] ?? null;
        $types = $filters['type'] ?? [];
        $years = $filters['year'] ?? null;
        $vIds = $filters['vid'] ?? null;

        $isDisplayEmptyVolume = $filters[ReviewSetting::DISPLAY_EMPTY_VOLUMES] ?? false;

        $qb = $this->createQueryBuilder($alias);

        if ($rvId) {
            $qb->andWhere("$alias.rvid = :rvId");
            $qb->setParameter('rvId', $rvId);
        }

        if (!$isDisplayEmptyVolume) {  //   all volumes with published papers
            $this->andOrExp($qb, sprintf('%s.vid', $alias ), $this->getVisibleVolumesIdentifiers($rvId, $filters[self::MANAGED_JOURNAL_FILTER] ?? null, null, $filters[self::ASSIGNED_VOLUMES_FILTER] ?? []), false);
        }

        if (!empty($types)){
            $this->andOrLikeExp($qb,sprintf('%s.vol_type', $alias), $types);
        }

        if ($years) {
            $this->andOrLikeExp($qb, sprintf('%s.vol_year', $alias), $years);
        }

        if ($vIds) {
            $this->andOrExp($qb, sprintf('%s.vid', $alias), $vIds);
        }

        $qb->orderBy(sprintf('%s.position',$alias), \SortDirection::Ascending);

        return $qb;
    }

    public function listPaginator(int $page, int $itemPerPage, array $filtersContext = []): DoctrinePaginator
    {
        return $this->getPaginatedItems($this->listQuery($filtersContext), $page, $itemPerPage);
    }


    /**
     * @param int|null $rvId
     * @param bool $strictlyPublished
     * @param int|array|null $ids
     * @return QueryBuilder
     */
    public function getNoEmptyMasterVolumesQuery(?int $rvId = null, bool $strictlyPublished = true, int|array|null $ids = null): QueryBuilder
    {
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->select('p.vid')->from(Paper::class, 'p')->distinct();
        $qb->where('p.vid > 0');
        $this->addWhere($rvId, $qb, $strictlyPublished, $ids);
        return $qb;
    }

    /**
     * @param int|null $rvId
     * @param bool $onlyPublished
     * @param int|array|null $ids // for a specific volume's ids
     * @return array
     */

    private function getNoEmptyVolumesIdentifiers(?int $rvId = null, bool $onlyPublished = true, int|array|null $ids = null): array
    {
        $noEmptyMasterIds = array_column(array_values($this->getNoEmptyMasterVolumesQuery($rvId, $onlyPublished, $ids)->getQuery()->getArrayResult()), 'vid');
        $noEmptySecondaryVolumesIds = array_column(array_values($this->volumePaperRepository->getNoEmptySecondaryVolumes($rvId, $onlyPublished, $ids)->getQuery()->getResult()), 'vid');
        return [...$noEmptyMasterIds, ...$noEmptySecondaryVolumesIds];

    }

    /**
     * Whether the volume holds a published paper, as its main volume or as a secondary one.
     */
    public function hasPublishedPaper(int $vid): bool
    {
        return $this->getNoEmptyVolumesIdentifiers(null, true, $vid) !== [];
    }

    /**
     * Identifiers of the volumes listed to the user (of the journal when given):
     * - for everyone, the volumes holding a published paper (the public list, without the setting of the journal on
     *   the empty volumes);
     * - for the secretaries (and the roles above), every volume of the journal they manage, even without any paper,
     *   as the management of the volumes in Episciences (VolumeController::listAction() lists $review->getVolumes());
     * - for the editors, the volumes they are assigned to as editor, even without any paper.
     *
     * @param ?int $managedJournal journal managed by the user (ManagedJournals::managedJournal())
     * @param int|list<int>|null $ids for specific volume ids
     * @param list<int> $assignedVolumes volumes assigned to the editor
     * @return list<int>
     */
    private function getVisibleVolumesIdentifiers(?int $rvId, ?int $managedJournal, int|array|null $ids = null, array $assignedVolumes = []): array
    {
        // the requested journal is the managed one: all its volumes
        if (ManagedJournals::isManaged($managedJournal, $rvId)) {
            return $this->getVolumesIdentifiers($rvId, $ids);
        }

        $identifiers = $this->getNoEmptyVolumesIdentifiers($rvId, true, $ids);

        // every journal requested: all the volumes of the managed one, the volumes with a published paper of the others
        if ($managedJournal !== null && $rvId === null) {
            $identifiers = [...$identifiers, ...$this->getVolumesIdentifiers($managedJournal, $ids)];
        }

        $assignedVolumes = $ids === null ? $assignedVolumes : array_values(array_intersect($assignedVolumes, (array)$ids));

        // the volumes assigned to the editor, kept when they belong to the requested journal
        if ($assignedVolumes !== []) {
            $identifiers = [...$identifiers, ...$this->getVolumesIdentifiers($rvId, $assignedVolumes)];
        }

        return array_values(array_unique($identifiers));
    }

    /**
     * Identifiers of the volumes of the journal (every journal when null), whatever their papers.
     *
     * @param int|list<int>|null $ids restricted to these volumes
     * @return list<int>
     */
    public function getVolumesIdentifiers(?int $rvId, int|array|null $ids = null): array
    {
        $queryBuilder = $this->createQueryBuilder('volume')->select('volume.vid');

        if ($rvId !== null) {
            $queryBuilder->andWhere('volume.rvid = :rvId')->setParameter('rvId', $rvId);
        }

        if ($ids !== null) {
            $queryBuilder->andWhere('volume.vid IN (:ids)')->setParameter('ids', (array)$ids, ArrayParameterType::INTEGER);
        }

        return array_map(intval(...), array_column($queryBuilder->getQuery()->getArrayResult(), 'vid'));
    }

    /**
     * Volumes of the journal of the token to which the editor is currently assigned as editor (none without editor),
     * read once per request.
     *
     * @return list<int>
     */
    public function findAssignedEditorVolumeIds(?User $editor): array
    {
        if (!$editor instanceof User) {
            return [];
        }

        $key = sprintf('%s-%s', $editor->getUid(), $editor->getCurrentJournalID());

        if (!isset($this->assignedEditorVolumeIds[$key])) {
            $queryBuilder = ManagedJournals::assignedItemsQuery($this->getEntityManager(), 'editorAss');
            ManagedJournals::setAssignedItemsParameters($queryBuilder, UserAssignment::ITEM_VOLUME, $editor);

            $this->assignedEditorVolumeIds[$key] = array_values(array_unique(array_map(intval(...), array_column($queryBuilder->getQuery()->getArrayResult(), 'itemid'))));
        }

        return $this->assignedEditorVolumeIds[$key];
    }

    /**
     * Dans la BDD, le champ vol_year, précédemment saisi sous forme d'année,
     * est désormais saisi sous forme de chaîne de caractères (AAAA | AAAA-AAAA)
     * afin de permettre la saisie de l'année de début et de l'année de fin,
     * Ce qui a conduit à ce traitement particulier pour maintenir le fonctionnement actuel du filtre "year".
     * @param array $years
     * @return void
     */

    private function processYearRanges(array &$years = []): void
    {

        if ($years === []) {
            return;
        }

        $tmpYears = [];

        foreach ($years as $currentYear) {

            if (!$this->isValideVolumeYear($currentYear)) {
                continue;
            }

            $separator = '-';

            if (str_contains((string) $currentYear, $separator)) {

                $parts = explode($separator, (string) $currentYear);

                $start = (int)$parts[0];
                $end = isset($parts[1]) ? (int)$parts[1] : 0;

                if ($end && $start > $end) {
                    [$start, $end] = [$end, $start];
                }

                $tmpYears = array_unique([...$tmpYears, ...[$start, $end]]);

            } else {
                $tmpYears = array_unique([...$tmpYears, ...[(int)$currentYear]]);
            }
        }

        rsort($tmpYears, SORT_NUMERIC);
        $years = $tmpYears;

    }


}
