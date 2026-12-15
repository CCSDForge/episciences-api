<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use App\Entity\Paper;
use App\Repository\PapersRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use DoctrineExtensions\Query\Mysql\Greatest;
use DoctrineExtensions\Query\Mysql\Year;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Scienta\DoctrineJsonFunctions\Query\AST\Functions\Mysql\JsonExtract;
use Scienta\DoctrineJsonFunctions\Query\AST\Functions\Mysql\JsonUnquote;

/**
 * Runs the queries of PapersRepository used by the dashboard statistics (years, latest version, repositories)
 * against a real MySQL database. The submissions themselves, see PapersSubmissionsDatabaseTest.
 *
 * Requires TEST_DATABASE_URL (set in CI, see docker-compose.ci.yml); skipped otherwise.
 * The test creates and drops the PAPERS table: it is skipped if the table already exists,
 * so that it never touches real data.
 */
class PapersRepositoryDatabaseTest extends TestCase
{
    private const int RVID = 1;
    private const int OTHER_RVID = 2;
    /** Papers with versions submitted in different years, a temporary version and a change of repository */
    private const int VERSIONS_RVID = 3;
    /** Its first year has only imported papers */
    private const int IMPORTED_RVID = 4;
    /** Published papers in two sections and two volumes, for the facets (types and publication years) */
    private const int FACETS_RVID = 5;

    private EntityManagerInterface $entityManager;
    private PapersRepository $repository;

    /** @var ClassMetadata<Paper> */
    private ClassMetadata $metadata;

    private bool $tableCreated = false;

    protected function setUp(): void
    {
        $url = getenv('TEST_DATABASE_URL') ?: ($_SERVER['TEST_DATABASE_URL'] ?? null);

        if (!$url) {
            $this->markTestSkipped('TEST_DATABASE_URL is not set.');
        }

        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->addCustomStringFunction('YEAR', Year::class);
        $config->addCustomNumericFunction('GREATEST', Greatest::class);
        $config->addCustomStringFunction('JSON_EXTRACT', JsonExtract::class);
        $config->addCustomStringFunction('JSON_UNQUOTE', JsonUnquote::class);

        $connection = DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql'])->parse($url), $config);

        if ($connection->createSchemaManager()->tablesExist([Paper::TABLE])) {
            $connection->close();
            $this->markTestSkipped(sprintf('The %s table already exists: the test does not touch existing data.', Paper::TABLE));
        }

        $this->entityManager = new EntityManager($connection, $config);
        $this->metadata = $this->entityManager->getClassMetadata(Paper::class);

        // Only PAPERS is created: its foreign keys reference tables that do not exist
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        new SchemaTool($this->entityManager)->createSchema([$this->metadata]);
        $this->tableCreated = true;

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->repository = new PapersRepository($registry, new NullLogger());

        $this->insertPapers();
    }

    protected function tearDown(): void
    {
        if ($this->tableCreated) {
            new SchemaTool($this->entityManager)->dropSchema([$this->metadata]);
            $this->entityManager->getConnection()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        if (isset($this->entityManager)) {
            $this->entityManager->getConnection()->close();
        }
    }

    /**
     * A journal without any submission (e.g. a new one) has no year, without the deprecations of range(null, null)
     */
    public function testAJournalWithoutSubmissionHasNoYear(): void
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });

        try {
            $this->assertSame([], $this->repository->getYearRange(99));
            $this->assertNotSame([], $this->repository->getYearRange(self::RVID));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * The years of the statistics count the imported papers too (as those of the dashboard): a year with only
     * imported papers is not refused
     */
    public function testTheYearsOfAllThePapersIncludeTheImportedOnes(): void
    {
        $this->assertSame([2022], $this->repository->getYearRange(self::IMPORTED_RVID));
        $this->assertSame([2021, 2022], $this->repository->getYearRange(self::IMPORTED_RVID, null));
    }

    /**
     * The papers of a submitter (GET /api/me, GET /api/users/{uid}): one docid by paper, its latest version, in the
     * journal of the token, or in every journal without journal; ascending docids.
     */
    public function testASubmitterGetsTheLatestVersionOfEachPaperOfTheJournal(): void
    {
        $connection = $this->entityManager->getConnection();

        foreach ([7, 3, 1, 2] as $docId) { // 1 and 2: two versions of paper 1; 7: another journal
            $connection->update(Paper::TABLE, ['UID' => 42], ['DOCID' => $docId]);
        }

        // a paper without paperid has a single version
        $this->insertPaper(['DOCID' => 30, 'PAPERID' => null, 'RVID' => self::RVID, 'UID' => 42, 'STATUS' => Paper::STATUS_SUBMITTED, 'SUBMISSION_DATE' => '2024-01-01 10:00:00', 'WHEN' => '2024-01-01 10:00:00']);

        $this->assertSame([2, 3, 30], $this->repository->findLatestDocIdsBySubmitter(42, self::RVID));
        $this->assertSame([7], $this->repository->findLatestDocIdsBySubmitter(42, self::OTHER_RVID));
        $this->assertSame([2, 3, 7, 30], $this->repository->findLatestDocIdsBySubmitter(42));
        $this->assertSame([], $this->repository->findLatestDocIdsBySubmitter(43, self::RVID));
    }

    /**
     * Versions submitted by several accounts (e.g. the published version submitted by the journal staff): the
     * author of the first versions gets the latest version of the paper, as the account that submitted it.
     */
    public function testTheAuthorGetsTheLatestVersionSubmittedByAnotherAccount(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->update(Paper::TABLE, ['UID' => 50], ['DOCID' => 13]); // paper 11, version 1: the author
        $connection->update(Paper::TABLE, ['UID' => 51], ['DOCID' => 14]); // paper 11, latest version: another account

        $this->assertSame([14], $this->repository->findLatestDocIdsBySubmitter(50, self::VERSIONS_RVID));
        $this->assertSame([14], $this->repository->findLatestDocIdsBySubmitter(51, self::VERSIONS_RVID));
    }

    /**
     * Two versions of the same date: the latest is the one of the latest docid (as the paper lists), not an arbitrary one
     */
    public function testTheLatestVersionOfTheSameDateIsTheLatestDocid(): void
    {
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();
        $this->entityManager->getConnection()->update(Paper::TABLE, [$platform->quoteSingleIdentifier('WHEN') => '2024-05-01 10:00:00'], ['DOCID' => 14]);

        $firstVersion = $this->entityManager->find(Paper::class, 13);
        $secondVersion = $this->entityManager->find(Paper::class, 14);

        $this->assertSame(14, $this->repository->findLatestVersion($firstVersion)?->getDocid());
        $this->assertNull($this->repository->findLatestVersion($secondVersion));
    }

    /**
     * The temporary versions (local repository) are not counted by repository; paper 11, moved from repository 2
     * to repository 1, is counted in the repository of its first version.
     */
    public function testSubmissionsByRepositoryIgnoreTheTemporaryVersions(): void
    {
        $filters = ['is' => ['rvid' => self::VERSIONS_RVID]];

        $this->assertNotContains(PapersRepository::LOCAL_REPOSITORY, $this->repository->getAvailableRepositories($filters));
    }

    /**
     * The facets of a section or a volume are computed on its own published papers, a list of values is accepted
     */
    public function testTheFacetsAreComputedOnTheRequestedScope(): void
    {
        $this->insertFacetPapers();
        $journal = ['rvid' => self::FACETS_RVID];

        $this->assertSame(['article', 'conferenceobject', 'dataset'], $this->repository->getTypes($journal));
        $this->assertSame([2024, 2015, 2014], $this->repository->getRange($journal));

        $this->assertSame(['article', 'conferenceobject'], $this->repository->getTypes($journal + ['sid' => 66]));
        $this->assertSame([2015, 2014], $this->repository->getRange($journal + ['sid' => 66]));

        $this->assertSame(['dataset'], $this->repository->getTypes($journal + ['vid' => 8]));
        $this->assertSame([2024], $this->repository->getRange($journal + ['vid' => '8']));

        $this->assertSame([2024, 2015, 2014], $this->repository->getRange($journal + ['vid' => ['7', '8']]));
        // no scope value: the whole journal
        $this->assertSame([2024, 2015, 2014], $this->repository->getRange($journal + ['sid' => null, 'vid' => '']));
    }

    /**
     * The counts of each facet on the scope, restricted to the values of the other facet; the unpublished papers
     * are not counted
     */
    public function testTheFacetCountsFollowTheScopeAndTheOtherFacet(): void
    {
        $this->insertFacetPapers();
        $section = ['rvid' => self::FACETS_RVID, 'sid' => 66];

        $this->assertSame(['article' => 1, 'conferenceobject' => 2], $this->repository->countByType($section));
        $this->assertSame([2015 => 2, 2014 => 1], $this->repository->countByPublicationYear($section));

        // year[]=2015: the types of 2015 only; type[]=conferenceobject: the years of the conference objects only
        $this->assertSame(['article' => 1, 'conferenceobject' => 1], $this->repository->countByType($section, ['2015']));
        $this->assertSame([2015 => 1, 2014 => 1], $this->repository->countByPublicationYear($section, ['conferenceobject']));
        $this->assertSame([2015 => 1], $this->repository->countByPublicationYear($section, 'article'));

        // several values, empty values ignored
        $this->assertSame(['article' => 1, 'conferenceobject' => 2], $this->repository->countByType($section, ['2014', '2015', '']));
        $this->assertSame([], $this->repository->countByType($section, ['2024']));
        $this->assertSame([2024 => 1, 2015 => 2, 2014 => 1], $this->repository->countByPublicationYear(['rvid' => self::FACETS_RVID]));
    }

    private function insertFacetPapers(): void
    {
        $papers = [
            // docid, sid, vid, status, type, publication date
            [30, 66, 7, Paper::STATUS_PUBLISHED, 'conferenceobject', '2014-01-01'],
            [31, 66, 7, Paper::STATUS_PUBLISHED, 'conferenceobject', '2015-01-01'],
            [32, 66, 7, Paper::STATUS_PUBLISHED, 'article', '2015-01-01'],
            [33, 67, 8, Paper::STATUS_PUBLISHED, 'dataset', '2024-05-01'],
            // not published: ignored
            [34, 66, 7, Paper::STATUS_SUBMITTED, 'software', '2016-01-01'],
        ];

        foreach ($papers as [$docId, $sid, $vid, $status, $type, $date]) {
            $this->insertPaper([
                'DOCID' => $docId,
                'PAPERID' => $docId,
                'RVID' => self::FACETS_RVID,
                'SID' => $sid,
                'VID' => $vid,
                'STATUS' => $status,
                'TYPE' => json_encode(['title' => $type], JSON_THROW_ON_ERROR),
                'PUBLICATION_DATE' => $date . ' 10:00:00',
            ]);
        }
    }

    /**
     * @param array<string, int|string|null> $values
     */
    private function insertPaper(array $values): void
    {
        $connection = $this->entityManager->getConnection();
        $row = array_merge($this->requiredColumnDefaults(), $values);

        // WHEN is a reserved word
        $connection->insert(Paper::TABLE, array_combine(array_map($connection->getDatabasePlatform()->quoteSingleIdentifier(...), array_keys($row)), $row));
    }

    private function insertPapers(): void
    {
        $papers = [
            // docid, paperid, rvid, repoid, status, flag, submission date
            [1, 1, self::RVID, 1, Paper::STATUS_SUBMITTED, 'submitted', '2022-03-01'],
            [2, 1, self::RVID, 1, Paper::STATUS_PUBLISHED, 'submitted', '2022-06-01'], // new version of paper 1
            [3, 2, self::RVID, 2, Paper::STATUS_SUBMITTED, 'submitted', '2022-07-01'],
            [4, 3, self::RVID, 1, Paper::STATUS_PUBLISHED, 'imported', '2023-01-10'],
            [5, 4, self::RVID, 2, Paper::STATUS_SUBMITTED, 'submitted', '2023-02-10'],
            [6, 5, self::RVID, 1, Paper::STATUS_DELETED, 'submitted', '2023-03-10'],
            [7, 6, self::OTHER_RVID, 1, Paper::STATUS_SUBMITTED, 'submitted', '2023-04-10'],
            // paper 10: v1 in 2023, v2 in 2024 (other submission date), then a temporary version (local repository)
            [10, 10, self::VERSIONS_RVID, 1, Paper::STATUS_OBSOLETE, 'submitted', '2023-11-10'],
            [11, 10, self::VERSIONS_RVID, 1, Paper::STATUS_OBSOLETE, 'submitted', '2024-03-10'],
            [12, 10, self::VERSIONS_RVID, PapersRepository::LOCAL_REPOSITORY, Paper::STATUS_TMP_VERSION, 'submitted', '2024-04-01'],
            // paper 11: first in repository 2, then in repository 1
            [13, 11, self::VERSIONS_RVID, 2, Paper::STATUS_OBSOLETE, 'submitted', '2024-05-01'],
            [14, 11, self::VERSIONS_RVID, 1, Paper::STATUS_SUBMITTED, 'submitted', '2024-06-01'],
            // imported in 2021, then a submission in 2022
            [20, 20, self::IMPORTED_RVID, 1, Paper::STATUS_PUBLISHED, 'imported', '2021-09-01'],
            [21, 21, self::IMPORTED_RVID, 1, Paper::STATUS_SUBMITTED, 'submitted', '2022-02-01'],
        ];

        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        $defaults = $this->requiredColumnDefaults();

        foreach ($papers as [$docId, $paperId, $rvId, $repoId, $status, $flag, $date]) {
            $row = array_merge($defaults, [
                'DOCID' => $docId,
                'PAPERID' => $paperId,
                'RVID' => $rvId,
                'REPOID' => $repoId,
                'STATUS' => $status,
                'FLAG' => $flag,
                'SUBMISSION_DATE' => $date . ' 10:00:00',
                'WHEN' => $date . ' 10:00:00',
            ]);

            // WHEN is a reserved word
            $connection->insert(Paper::TABLE, array_combine(array_map($platform->quoteSingleIdentifier(...), array_keys($row)), $row));
        }
    }

    /**
     * A value for each NOT NULL column without default, so that only the columns
     * read by the tested queries need to be set.
     *
     * @return array<string, int|string>
     */
    private function requiredColumnDefaults(): array
    {
        $defaults = [];
        foreach ($this->entityManager->getConnection()->createSchemaManager()->introspectTableByUnquotedName(Paper::TABLE)->getColumns() as $column) {
            if (!$column->getNotnull() || $column->getDefault() !== null || $column->getAutoincrement()) {
                continue;
            }

            $type = $column->getType();
            $name = trim($column->getName(), "`\"");

            $defaults[$name] = match (true) {
                $type instanceof \Doctrine\DBAL\Types\IntegerType,
                $type instanceof \Doctrine\DBAL\Types\SmallIntType,
                $type instanceof \Doctrine\DBAL\Types\BigIntType,
                $type instanceof \Doctrine\DBAL\Types\BooleanType => 0,
                $type instanceof \Doctrine\DBAL\Types\DateTimeType,
                $type instanceof \Doctrine\DBAL\Types\DateTimeImmutableType => '2000-01-01 00:00:00',
                $type instanceof \Doctrine\DBAL\Types\DateType => '2000-01-01',
                $type instanceof \Doctrine\DBAL\Types\JsonType => '[]',
                default => '',
            };
        }

        return $defaults;
    }
}
