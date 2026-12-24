<?php
declare(strict_types=1);

namespace App\Repository;

use App\AppConstants;
use App\Entity\Paper;
use App\Entity\PaperLog;
use App\Entity\Review;
use App\Entity\Section;
use App\Entity\Volume;
use App\Entity\VolumePaper;
use App\Service\Stats;
use App\Service\SubmissionFigures;
use App\Traits\QueryTrait;
use App\Traits\ToolsTrait;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/**
 * @method Paper|null find($id, $lockMode = null, $lockVersion = null)
 * @method Paper|null findOneBy(array $criteria, array $orderBy = null)
 * @method Paper[]    findAll()
 * @method Paper[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 *
 * @extends \Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository<\App\Entity\Paper>
 */
class PapersRepository extends ServiceEntityRepository
{
    use ToolsTrait;
    use QueryTrait;

    public const TOTAL_ARTICLE = 'totalPublishedArticles';

    public const PAPERS_ALIAS = 'p';
    public const LOCAL_REPOSITORY = 0;

    public const AVAILABLE_FLAG_VALUES = [
        'imported' => 'imported',
        'submitted' => 'submitted'
    ];

    public function __construct(ManagerRegistry $registry, private LoggerInterface $logger)
    {
        parent::__construct($registry, Paper::class);
    }

    /**
     * The latest version of a paper (same paperid, latest submission date), null when the paper is
     * itself the latest version or has no paperid (Episciences_Paper::findLatestVersion in the gpl).
     */
    public function findLatestVersion(Paper $paper): ?Paper
    {
        if ($paper->getPaperid() === null) {
            return null;
        }

        // the latest docid for the same date, as latestVersionsAssignedDql() of the paper lists
        $latest = $this->findOneBy(['paperid' => $paper->getPaperid()], ['when' => 'DESC', 'docid' => 'DESC']);

        return $latest instanceof Paper && $latest->getDocid() !== $paper->getDocid() ? $latest : null;
    }

    /**
     * The docid of the published version of a paper, given by the docid of any of its versions or by its paperid
     * (the docid of its first version), null when none is published: Episciences_PapersManager::getPublishedPaperId()
     * in the gpl, used to redirect from a version the user may not read (redirectFromUnpublishedVersion()).
     */
    public function findPublishedDocId(int $docIdOrPaperId): ?int
    {
        // a paper has a single published version; the latest one is kept if the data hold several
        $published = $this->createQueryBuilder('published')
            ->select('published.docid')
            ->where('published.paperid = :paperId')
            ->andWhere('published.status = :published')
            ->setParameter('paperId', $this->findPaperId($docIdOrPaperId))
            ->setParameter('published', Paper::STATUS_PUBLISHED)
            ->orderBy('published.docid', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $published === null ? null : (int)$published['docid'];
    }

    /**
     * The docid of the latest accepted version of a paper, given by the docid of any of its versions or by its
     * paperid, null when none is accepted. The accepted papers are public in the API (only_accepted).
     */
    public function findLatestAcceptedDocId(int $docIdOrPaperId): ?int
    {
        // the latest date, then the latest docid, as findLatestVersion()
        $accepted = $this->createQueryBuilder('accepted')
            ->select('accepted.docid')
            ->where('accepted.paperid = :paperId')
            ->andWhere('accepted.status IN (:accepted)')
            ->setParameter('paperId', $this->findPaperId($docIdOrPaperId))
            ->setParameter('accepted', Paper::STATUS_ACCEPTED)
            ->orderBy('accepted.when', 'DESC')
            ->addOrderBy('accepted.docid', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $accepted === null ? null : (int)$accepted['docid'];
    }

    /**
     * The paperid of the requested version; an identifier which is not a docid is taken as a paperid
     */
    private function findPaperId(int $docIdOrPaperId): int
    {
        $version = $this->createQueryBuilder('version')
            ->select('version.paperid')
            ->where('version.docid = :docId')
            ->setParameter('docId', $docIdOrPaperId)
            ->getQuery()
            ->getOneOrNullResult();

        return (int)($version['paperid'] ?? $docIdOrPaperId);
    }

    /**
     * Identifiers (docid) of the latest versions of the papers the user submitted at least one version of, in the
     * given journal (every journal when null), in ascending order. The latest version is the one of the latest date,
     * then of the latest docid, as findLatestVersion(); it may have been submitted by another account (e.g. a
     * published version submitted by the journal staff): the author still gets their paper, once. Reads the
     * identifiers only, not the papers.
     *
     * @return list<int>
     */
    public function findLatestDocIdsBySubmitter(int $uid, ?int $rvId = null): array
    {
        $em = $this->getEntityManager();

        $submitted = $em->createQueryBuilder()
            ->select('submitted.paperid')
            ->from(Paper::class, 'submitted')
            ->where('IDENTITY(submitted.user) = :uid')
            ->andWhere('submitted.paperid IS NOT NULL');

        $newerVersion = $em->createQueryBuilder()
            ->select('newerVersion.docid')
            ->from(Paper::class, 'newerVersion')
            ->where('newerVersion.paperid = latest.paperid')
            ->andWhere('newerVersion.when > latest.when OR (newerVersion.when = latest.when AND newerVersion.docid > latest.docid)');

        $qb = $this->createQueryBuilder('latest');
        $expr = $qb->expr();

        $qb->select('latest.docid')
            ->where($expr->orX(
                // a paper without paperid has a single version
                'latest.paperid IS NULL AND IDENTITY(latest.user) = :uid',
                $expr->andX(
                    $expr->in('latest.paperid', $submitted->getDQL()),
                    $expr->not($expr->exists($newerVersion->getDQL()))
                )
            ))
            ->setParameter('uid', $uid)
            ->orderBy('latest.docid', 'ASC');

        // the versions of a paper belong to the same journal
        if ($rvId !== null) {
            $qb->andWhere('latest.rvid = :rvId')->setParameter('rvId', $rvId);
        }

        return array_map(intval(...), $qb->getQuery()->getSingleColumnResult());
    }

    /**
     * @param QueryBuilder $qb
     * @param array $filters
     * @param string $date
     * @return QueryBuilder
     */
    private function addQueryFilters(QueryBuilder $qb, array $filters, string $date = 'submissionDate'): QueryBuilder
    {
        if (empty($filters['is'])) {
            return $qb;
        }

        $dateYearFilters = [AppConstants::SUBMISSION_DATE, AppConstants::YEAR_PARAM];
        $dateAfterFilters = [AppConstants::START_AFTER_DATE];

        foreach ($filters['is'] as $name => $value) {
            if ($name === AppConstants::WITH_DETAILS) {
                continue;
            }

            $isEmptyValue = $value === null || $value === '' || $value === []; // [] = no year requested
            $isAllowedFilter = in_array($name, AppConstants::AVAILABLE_FILTERS, true);

            if ($isEmptyValue || !$isAllowedFilter) {
                continue;
            }

            // the submission date of a paper is the one of its first version: common to all its versions
            if ($date === 'submissionDate' && (in_array($name, $dateYearFilters, true) || in_array($name, $dateAfterFilters, true))) {
                $this->andFirstSubmission($qb, $name, $value);
                continue;
            }

            if (in_array($name, $dateYearFilters, true)) {
                if ($name === AppConstants::SUBMISSION_DATE) { // old stats by year @see PapersStatsProvider; one or several years
                    $qb->andWhere(sprintf('YEAR(%s.%s) IN (:%s)', self::PAPERS_ALIAS, $date, $name));
                    $value = array_map('intval', (array)$value);
                } else { // YEAR_PARAM
                    $this->andOrExp($qb, sprintf('YEAR(%s.%s)', self::PAPERS_ALIAS, $date), (array)$value);
                }
            } elseif (in_array($name, $dateAfterFilters, true)) {
                $qb->andWhere(sprintf('%s.%s >=:%s', self::PAPERS_ALIAS, $date, $name));
            } elseif (is_array($value)) {
                $qb->andWhere(sprintf('%s.%s IN (:%s)', self::PAPERS_ALIAS, $name, $name));
            } else {
                $qb->andWhere(sprintf('%s.%s =:%s', self::PAPERS_ALIAS, $name, $name));
            }

            if ($name !== AppConstants::YEAR_PARAM) {
                $qb->setParameter($name, $value);
            }
        }

        return $qb;
    }

    /**
     * Filters on the first submission of the paper (the oldest submission date of its versions): a paper whose versions
     * were submitted in different years is counted once, in the year of its first submission.
     */
    private function andFirstSubmission(QueryBuilder $qb, string $filter, mixed $value): void
    {
        $alias = 'firstSubmission' . ucfirst($filter);
        $condition = match ($filter) {
            AppConstants::SUBMISSION_DATE, AppConstants::YEAR_PARAM => sprintf('YEAR(MIN(%s.submissionDate)) IN (:%s)', $alias, $alias),
            default => sprintf('MIN(%s.submissionDate) >= :%s', $alias, $alias), // startAfterDate
        };

        $qb
            ->andWhere(sprintf('%1$s.paperid IN (SELECT %2$s.paperid FROM %3$s %2$s GROUP BY %2$s.paperid HAVING %4$s)', self::PAPERS_ALIAS, $alias, Paper::class, $condition))
            ->setParameter($alias, $filter === AppConstants::START_AFTER_DATE ? $value : array_map('intval', (array)$value));
    }

    public function getAvailableRepositories(?array $filters = null, $strict = true): array
    {

        $repositories = [];

        $alias = self::PAPERS_ALIAS;
        $qb = $this->createQueryBuilder(self::PAPERS_ALIAS);
        $qb->select("$alias.repoid");

        $qb = $this->addQueryFilters($qb, $filters);
        // the local repository holds the temporary versions, not a submission
        $qb->andWhere("$alias.repoid != :localRepository")->setParameter('localRepository', self::LOCAL_REPOSITORY);

        $qb->groupBy("$alias.repoid");

        $result = $qb->getQuery()->getResult();

        foreach ($result as $value) {
            $repoId = $value['repoid'];
            if ($strict) {
                $repositories[] = $repoId;
            }
        }

        return $repositories;
    }

    /**
     * @param string $resourceClass
     * @param int $status
     * @param int|array|null $identifiers
     * @param int|null $rvId
     * @return QueryBuilder
     */

    public function getTotalArticlesBySectionOrVolumeQuery(
        string    $resourceClass = Section::class,
        int       $status = Paper::STATUS_PUBLISHED,
        int|array|null $identifiers = null,
        ?int       $rvId = null
    ): QueryBuilder
    {

        $withoutIdentifier = in_array($identifiers, [0, [], null], true);

        $tableId = 'sid'; // section id

        if ($resourceClass === Volume::class) {
            $tableId = 'vid'; // volume id
        }

        $qb = $this->createQueryBuilder(self::PAPERS_ALIAS);

        if (
            !$withoutIdentifier ||
            $rvId
        ) {
            $qb->select(
                sprintf('COUNT(DISTINCT(%s.paperid)) AS %s', self::PAPERS_ALIAS, self::TOTAL_ARTICLE)
            );
        } else {
            $qb->select(
                sprintf('%s.rvid, %s.%s, COUNT(DISTINCT(%s.paperid)) AS %s', self::PAPERS_ALIAS, self::PAPERS_ALIAS, $tableId, self::PAPERS_ALIAS, self::TOTAL_ARTICLE)
            );
        }

        $qb->andWhere(sprintf('%s.status =:status', self::PAPERS_ALIAS))
            ->setParameter('status', $status);

        if ($rvId) {
            $qb->andWhere(sprintf('%s.rvid = :rvid', self::PAPERS_ALIAS))
                ->setParameter('rvid', $rvId);
        }

        if (!$withoutIdentifier) { // vId(s) or sId(s) en paramètres

            if (is_int($identifiers)) {
                $identifiers = (array)$identifiers;
            }

            if ($resourceClass === Volume::class) { // Include papers published in secondary volumes
                $qb->leftJoin(VolumePaper::class, 'vp', Join::ON, sprintf('%s.docid = vp.docid', self::PAPERS_ALIAS));
                $qb->andWhere(sprintf('%1$s.%2$s IN (:identifiers) OR vp.%2$s IN (:identifiers)', self::PAPERS_ALIAS, $tableId))
                    ->setParameter('identifiers', array_map('intval', $identifiers), ArrayParameterType::INTEGER);
            } else {
                $this->andOrExp($qb, sprintf("%s.%s", self::PAPERS_ALIAS, $tableId), $identifiers);
            }

        } elseif ($resourceClass === Volume::class) { // Include papers published in secondary volumes
            $qb->leftJoin(VolumePaper::class, 'vp', Join::ON, sprintf('%s.docid = vp.docid', self::PAPERS_ALIAS));
            $qb->andWhere(sprintf('%s.%s > 0 OR vp.%s > 0 ', self::PAPERS_ALIAS, $tableId, $tableId));
        } else { // section
            $qb->andWhere(sprintf('%s.%s > 0', self::PAPERS_ALIAS, $tableId));
        }

        // only for the grouped select: with identifiers, a single total is counted (even without a journal)
        if ($withoutIdentifier && !$rvId) {
            $qb->addGroupBy(sprintf('%s.rvid', self::PAPERS_ALIAS));
            $qb->addGroupBy(sprintf('%s.%s', self::PAPERS_ALIAS, $tableId));
            $qb->addOrderBy(sprintf('%s.rvid', self::PAPERS_ALIAS), \SortDirection::Descending);
        }

        return $qb;
    }

    public function getTotalArticleBySectionOrVolume(string $resourceClass = Section::class, int $status = Paper::STATUS_PUBLISHED, int|array|null $identifiers = null, ?int $rvId = null): array|float|bool|int|string|null
    {

        $resultQuery = $this->getTotalArticlesBySectionOrVolumeQuery($resourceClass, $status, $identifiers, $rvId)->getQuery();

        if ($identifiers || $rvId) {
            try {
                return [self::TOTAL_ARTICLE => $resultQuery->getSingleScalarResult()];
            } catch (NoResultException|NonUniqueResultException $e) {
                $this->logger->critical($e->getMessage());
                return [self::TOTAL_ARTICLE => null];
            }
        }

        $result = $resultQuery->getArrayResult();

        $currentRvId = null;
        $total = [];

        foreach ($result as $values) {

            if ($values['rvid'] !== $currentRvId) {
                $currentRvId = $values['rvid'];
            }

            $total[$currentRvId][self::TOTAL_ARTICLE] = isset($total[$currentRvId][self::TOTAL_ARTICLE]) ? $total[$currentRvId][self::TOTAL_ARTICLE] + (int)$values[self::TOTAL_ARTICLE] : (int)$values[self::TOTAL_ARTICLE];
        }

        return [self::TOTAL_ARTICLE => array_sum(array_column($total, self::TOTAL_ARTICLE))];
    }

    public function getTypes(array $filters = [], bool $strict = true): array
    {
        $types = [];
        $qb = $this->createQueryBuilder('p');
        $qb->select("DISTINCT JSON_UNQUOTE(JSON_EXTRACT(p.type, '$.title')) AS type");
        $qb->andWhere("JSON_EXTRACT(p.type, '$.title') IS NOT NULL");
        $this->andWhere($qb, $filters, $strict);

        $result = array_values($qb->getQuery()->getArrayResult());

        foreach ($result as $type) {
            $type = strtolower((string) $type['type']);
            if (!in_array($type, $types, true)) {
                $types[] = $type;
            }
        }

        sort($types);

        return $types;

    }

    public function getRange(array $filters = []): array
    {
        $qb = $this->createQueryBuilder('p');
        $qb->distinct();
        $qb->select("YEAR(p.publicationDate) AS year");

        $this->andWhere($qb, $filters);

        $qb->orderBy('year', \SortDirection::Descending);

        return $this->arrayCleaner(array_column(array_values($qb->getQuery()->getResult()), 'year'));

    }

    /**
     * Number of papers by type (lowercase, as getTypes()) on the scope of $filters (see andWhere()),
     * restricted to the given publication years, as the year[] filter of the list of papers.
     *
     * @param array<string, mixed> $filters
     * @param string|array<mixed> $years
     *
     * @return array<string, int>
     */
    public function countByType(array $filters = [], string|array $years = []): array
    {
        $qb = $this->createQueryBuilder('p');
        $qb->select("JSON_UNQUOTE(JSON_EXTRACT(p.type, '$.title')) AS type", 'COUNT(p.docid) AS total')
            ->andWhere("JSON_EXTRACT(p.type, '$.title') IS NOT NULL")
            ->groupBy('type');
        $this->andWhere($qb, $filters);
        $this->andOrExp($qb, 'YEAR(p.publicationDate)', $this->scalarValues($years));

        $counts = [];

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $type = strtolower((string)$row['type']);
            $counts[$type] = ($counts[$type] ?? 0) + (int)$row['total'];
        }

        ksort($counts);

        return $counts;
    }

    /**
     * Number of published papers by publication year on the scope of $filters (see andWhere()),
     * restricted to the given types, as the type[] filter of the list of papers.
     *
     * @param array<string, mixed> $filters
     * @param string|array<mixed> $types
     *
     * @return array<int, int> the most recent year first
     */
    public function countByPublicationYear(array $filters = [], string|array $types = []): array
    {
        $qb = $this->createQueryBuilder('p');
        $qb->select('YEAR(p.publicationDate) AS year', 'COUNT(p.docid) AS total')
            ->andWhere('p.publicationDate IS NOT NULL')
            ->groupBy('year')
            ->orderBy('year', \SortDirection::Descending);
        $this->andWhere($qb, $filters);
        $this->andOrExp($qb, "JSON_EXTRACT(p.type, '$.title')", $this->scalarValues($types));

        $counts = [];

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $counts[(int)$row['year']] = (int)$row['total'];
        }

        return $counts;
    }

    private function andWhere(QueryBuilder $qb, array $filters = [], bool $strict = true): QueryBuilder
    {
        $isOnlyAccepted = isset($filters['isOnlyAccepted']) && $filters['isOnlyAccepted'];

        foreach ($filters as $key => $value) {

            if (!in_array($key, ['rvid', 'sid', 'vid'], true) || $value === null) {
                continue;
            }

            // a single value or a list (e.g. vid[]=1&vid[]=2), the empty and invalid values are ignored
            $values = array_values(array_unique(array_filter(
                array_map(intval(...), array_filter((array)$value, is_scalar(...)))
            )));

            if ($values === []) {
                continue;
            }

            $parameter = sprintf('%sScope', $key);
            $qb->andWhere(sprintf('p.%s IN (:%s)', $key, $parameter))
                ->setParameter($parameter, $values);

        }

        if ($strict) {

            if ($isOnlyAccepted) {
                $this->andOrExp($qb, 'p.status', Paper::STATUS_ACCEPTED);
            } else {
                $qb->andWhere('p.status =:status')
                    ->setParameter('status', Paper::STATUS_PUBLISHED);
            }

        }

        return $qb;
    }

    /**
     * Generates a range of years between the date of first submission and the date of last submission.
     * @param int|null $rvId
     * @param string|null $flag 'submitted' or 'imported' (see AVAILABLE_FLAG_VALUES); null: all the papers, as the
     * years of the dashboard (SubmissionFigures::years()), which count the imported papers too
     * @return list<int>
     */

    public function getYearRange(?int $rvId = null, ?string $flag = 'submitted'): array
    {

        $years = [];
        $qb = $this->getEntityManager()->createQueryBuilder();
        $qb->from(Paper::class, 'p');
        $qb->addSelect("YEAR(MIN(p.submissionDate)) as minYear ");
        $qb->addSelect("GREATEST(
        YEAR(MAX(p.submissionDate)),
        YEAR(COALESCE(MAX(p.publicationDate), MAX(p.submissionDate)))
        ) as maxYear"
        );

        if ($flag !== null) {
            $qb->andWhere("p.flag = :flag")->setParameter('flag', self::AVAILABLE_FLAG_VALUES[$flag]);
        }

        if ($rvId) {
            $qb->andWhere("p.rvid = :rvId")->setParameter('rvId', $rvId);
        } else {
            $this->andActiveJournals($qb, 'p.rvid');
        }

        $result = $qb->getQuery()->getResult();

        // a journal without any submission (e.g. a new one): no year, instead of range(null, null)
        if (!isset($result[0]['minYear'], $result[0]['maxYear'])) {
            return [];
        }

        foreach (range($result[0]['minYear'], $result[0]['maxYear']) as $value) {

            if ($value < Stats::REF_YEAR) {
                continue;
            }

            $years[] = $value;

        }

        return $years;

    }

    /**
     * @param int $docId
     * @param int|null $rvId
     * @param string $path
     * @param bool $strict : only published
     * @return string|null
     */

    public function paperToJson(int $docId, ?int $rvId = null, string $path = 'all', bool $strict = true): ?string
    {
        $toJson = null;

        $qb = $this->createQueryBuilder('p');

        if ($path === 'all') {
            $qb->select('p.document');
        } else {
            $qb->select(sprintf("JSON_UNQUOTE(JSON_EXTRACT(p.document, '$.%s')) AS toJson", $path));
        }

        $qb->andWhere('p.docid = :docId')->setParameter('docId', $docId);

        if ($rvId) {
            $qb->andWhere('p.rvid = :rvId')->setParameter('rvId', $rvId);
        }

        if ($strict) {
            $qb->orWhere('p.paperid = :paperId')->setParameter('paperId', $docId);
            $qb->andWhere('p.status = :status')->setParameter('status', Paper::STATUS_PUBLISHED);
        }

        try {
            $toJson = $qb->getQuery()->getOneOrNullResult(AbstractQuery::HYDRATE_SCALAR_COLUMN);
        } catch (NonUniqueResultException $e) {
            $this->logger->critical($e->getMessage());
        }

        return $toJson;

    }

    /**
     * The DOCID of the latest version of each paper
     *
     * @param int[] $paperIds
     * @return array<int, int> DOCID indexed by PAPERID
     */
    public function getLatestDocIds(array $paperIds): array
    {
        $docIds = [];

        foreach (array_chunk(array_values(array_unique($paperIds)), 1000) as $chunk) {
            $rows = $this->createQueryBuilder(self::PAPERS_ALIAS)
                ->select(sprintf('%1$s.paperid AS paperid, MAX(%1$s.docid) AS docid', self::PAPERS_ALIAS))
                ->where(sprintf('%s.paperid IN (:paperIds)', self::PAPERS_ALIAS))
                ->setParameter('paperIds', $chunk)
                ->groupBy('paperid')
                ->getQuery()
                ->getScalarResult();

            foreach ($rows as $row) {
                $docIds[(int)$row['paperid']] = (int)$row['docid'];
            }
        }

        return $docIds;
    }

    /**
     * The submissions of a journal (of the active journals without journal), with what their category is computed
     * from (see SubmissionFigures).
     *
     * A submission is not a paper (PAPERID): a refused paper that the journal accepts to receive again keeps its row
     * (status "refused", identifier suffixed with "-REFUSED") and its new submission is a new row with the same
     * PAPERID (see Episciences_Submit in Episciences). So a submission is the chain of the versions of a paper, by
     * DOCID, up to its first non-obsolete version, which stands for it (DOCID, current status): the submissions are
     * the rows of the list of papers of the journal in Episciences (obsolete, deleted and removed versions excluded).
     *
     * - firstSubmissionDate: the oldest submission date of its versions (a refused paper submitted again gets the
     *   date of its new submission);
     * - flag: "imported" only if all its versions are imported;
     * - repoid: the repository of its first version outside Episciences (null if all its versions are local);
     * - acceptanceDate / refusalDate: the date of the last acceptance / refusal logged on one of its versions;
     * - publicationDate: the publication date of the version it ends with (null if not published), the year of a
     *   published submission without acceptance in the history (see SubmissionFigures::inCategory()).
     *
     * Native SQL: DQL has no window function. The decisions are joined to the versions by DOCID (not the other way
     * round): MySQL would otherwise look up the history of each version of the platform (seconds instead of a third).
     *
     * With a start date, the submissions having a date within the period (first submission, decision or publication),
     * with this date as "periodStart": each figure only counts those whose own date is within it (see SubmissionFigures).
     *
     * @param string|null $startAfterDate the start of the period, included (YYYY-MM-DD)
     * @return list<array{rvid: int, paperid: int, docid: int, status: int, flag: string, repoid: int|null, firstSubmissionDate: string, acceptanceDate: string|null, refusalDate: string|null, publicationDate: string|null, category: string, periodStart: string|null}> sorted by DOCID
     */
    public function getSubmissions(?int $rvId = null, ?string $startAfterDate = null): array
    {
        $journal = $rvId
            ? 'p.RVID = :rvId'
            : sprintf('p.RVID IN (SELECT r.RVID FROM %s r WHERE r.STATUS = :enabledJournal)', Review::TABLE);

        $sql = sprintf(<<<'SQL'
            -- the last acceptance and refusal of each version, read from the covering index
            -- (status, RVID, PAPERID, DATE, DOCID) of the history
            WITH decisions AS (
                SELECT l.DOCID,
                       MAX(CASE WHEN l.STATUS IN (:acceptedStatuses) THEN l.DATE END) AS ACCEPTANCE_DATE,
                       MAX(CASE WHEN l.STATUS = :refused THEN l.DATE END) AS REFUSAL_DATE
                FROM %2$s l
                WHERE l.STATUS IN (:decisionStatuses) AND %5$s
                GROUP BY l.DOCID
            ),
            versions AS (
                SELECT p.DOCID, p.PAPERID, p.STATUS, p.FLAG, p.REPOID, p.SUBMISSION_DATE, d.ACCEPTANCE_DATE, d.REFUSAL_DATE,
                       -- number of non-obsolete versions before this one: the index of its submission in the paper
                       COALESCE(SUM(p.STATUS <> :obsolete) OVER (
                           PARTITION BY p.PAPERID ORDER BY p.DOCID ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                       ), 0) AS SUBMISSION_INDEX
                FROM %1$s p
                LEFT JOIN decisions d ON d.DOCID = p.DOCID
                WHERE %3$s AND p.PAPERID IS NOT NULL
            ),
            submissions AS (
                SELECT PAPERID,
                       MAX(CASE WHEN STATUS <> :obsolete THEN DOCID END) AS DOCID,
                       MIN(SUBMISSION_DATE) AS FIRST_SUBMISSION_DATE,
                       MAX(FLAG = :submittedFlag) AS HAS_SUBMITTED_VERSION,
                       MIN(CASE WHEN REPOID <> :localRepository THEN DOCID END) AS REPOSITORY_DOCID,
                       MAX(ACCEPTANCE_DATE) AS ACCEPTANCE_DATE,
                       MAX(REFUSAL_DATE) AS REFUSAL_DATE
                FROM versions
                GROUP BY PAPERID, SUBMISSION_INDEX
                -- versions all obsolete, after the last submission: not a submission
                HAVING SUM(STATUS <> :obsolete) > 0
            )
            SELECT p.RVID AS rvid, s.PAPERID AS paperid, s.DOCID AS docid, p.STATUS AS status,
                   CASE WHEN s.HAS_SUBMITTED_VERSION = 1 THEN :submittedFlag ELSE :importedFlag END AS flag,
                   repository.REPOID AS repoid,
                   s.FIRST_SUBMISSION_DATE AS firstSubmissionDate, s.ACCEPTANCE_DATE AS acceptanceDate, s.REFUSAL_DATE AS refusalDate,
                   p.PUBLICATION_DATE AS publicationDate
            FROM submissions s
            JOIN %1$s p ON p.DOCID = s.DOCID
            LEFT JOIN %1$s repository ON repository.DOCID = s.REPOSITORY_DOCID
            WHERE p.STATUS NOT IN (:deleted, :removed) %4$s
            ORDER BY s.DOCID
            SQL,
            Paper::TABLE,
            PaperLog::TABLE,
            $journal,
            self::isValidDate($startAfterDate)
                ? 'AND (s.FIRST_SUBMISSION_DATE >= :startAfterDate OR s.ACCEPTANCE_DATE >= :startAfterDate OR s.REFUSAL_DATE >= :startAfterDate OR p.PUBLICATION_DATE >= :startAfterDate)'
                : '',
            str_replace('p.RVID', 'l.RVID', $journal)
        );

        $parameters = [
            'obsolete' => Paper::STATUS_OBSOLETE,
            'deleted' => Paper::STATUS_DELETED,
            'removed' => Paper::STATUS_REMOVED,
            'refused' => PaperLogRepository::REFUSED_STATUS,
            'acceptedStatuses' => PaperLogRepository::ACCEPTED_STATUSES,
            'decisionStatuses' => [...PaperLogRepository::ACCEPTED_STATUSES, PaperLogRepository::REFUSED_STATUS],
            'submittedFlag' => self::AVAILABLE_FLAG_VALUES['submitted'],
            'importedFlag' => self::AVAILABLE_FLAG_VALUES['imported'],
            'localRepository' => self::LOCAL_REPOSITORY,
        ];
        $types = ['acceptedStatuses' => ArrayParameterType::INTEGER, 'decisionStatuses' => ArrayParameterType::INTEGER];

        if ($rvId) {
            $parameters['rvId'] = $rvId;
        } else {
            $parameters['enabledJournal'] = Review::STATUS_ENABLED;
        }

        if (self::isValidDate($startAfterDate)) {
            $parameters['startAfterDate'] = $startAfterDate;
        }

        $rows = $this->getEntityManager()->getConnection()->executeQuery($sql, $parameters, $types)->fetchAllAssociative();

        $periodStart = self::isValidDate($startAfterDate) ? $startAfterDate : null;

        return array_map(static function (array $row) use ($periodStart): array {
            $submission = [
                'rvid' => (int)$row['rvid'],
                'paperid' => (int)$row['paperid'],
                'docid' => (int)$row['docid'],
                'status' => (int)$row['status'],
                'flag' => (string)$row['flag'],
                'repoid' => $row['repoid'] === null ? null : (int)$row['repoid'],
                'firstSubmissionDate' => (string)$row['firstSubmissionDate'],
                'acceptanceDate' => $row['acceptanceDate'] === null ? null : (string)$row['acceptanceDate'],
                'refusalDate' => $row['refusalDate'] === null ? null : (string)$row['refusalDate'],
                'publicationDate' => $row['publicationDate'] === null ? null : (string)$row['publicationDate'],
                'periodStart' => $periodStart,
            ];
            $submission['category'] = SubmissionFigures::category($submission);

            return $submission;
        }, $rows);
    }

    public function partialQuery(array $cols = ['rvid', 'docid', 'paperid', 'vid', 'sid', 'status', 'version', 'flag'], string $alias = self::PAPERS_ALIAS): QueryBuilder
    {

        $partialStr = implode(',', $cols);

        return
            $this->createQueryBuilder($alias)
                ->select(sprintf('partial %s.{%s}', $alias, $partialStr));
    }

    /**
     * @param int $docId
     * @return Paper|null
     */

    public function fetchPartialByDocId(int $docId): ?Paper
    {

        $partialQb = $this->partialQuery();
        $alias = $partialQb->getRootAliases()[0];

        try {
            return
                $partialQb
                    ->andWhere("$alias.docid = :val")
                    ->setParameter('val', $docId)
                    ->getQuery()
                    ->getOneOrNullResult();
        } catch (NonUniqueResultException $e) {
            $this->logger->critical($e->getMessage());
            return null;
        }
    }

}
