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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The published version of a paper, or its latest accepted version (findLatestAcceptedDocId()), found from any of its versions or from its paperid
 * (PapersRepository::findPublishedDocId(), Episciences_PapersManager::getPublishedPaperId() in the gpl), against a
 * real MySQL database.
 *
 * Requires TEST_DATABASE_URL (set in CI, see docker-compose.ci.yml); skipped otherwise.
 * The test creates and drops the PAPERS table: it is skipped if it already exists, so that it never touches real data.
 */
class PaperPublishedVersionDatabaseTest extends TestCase
{
    private EntityManagerInterface $entityManager;
    private PapersRepository $repository;

    /** @var list<ClassMetadata<object>> */
    private array $metadata = [];

    private bool $tablesCreated = false;

    protected function setUp(): void
    {
        $url = getenv('TEST_DATABASE_URL') ?: ($_SERVER['TEST_DATABASE_URL'] ?? null);

        if (!$url) {
            $this->markTestSkipped('TEST_DATABASE_URL is not set.');
        }

        $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->enableNativeLazyObjects(true);

        $connection = DriverManager::getConnection(new DsnParser(['mysql' => 'pdo_mysql'])->parse($url), $config);

        if ($connection->createSchemaManager()->tablesExist([Paper::TABLE])) {
            $connection->close();
            $this->markTestSkipped(sprintf('The %s table already exists: the test does not touch existing data.', Paper::TABLE));
        }

        $this->entityManager = new EntityManager($connection, $config);
        $this->metadata = [$this->entityManager->getClassMetadata(Paper::class)];

        // Only this table is created: its foreign keys reference tables that do not exist
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        new SchemaTool($this->entityManager)->createSchema($this->metadata);
        $this->tablesCreated = true;

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->repository = new PapersRepository($registry, new NullLogger());

        $this->insertData();
    }

    protected function tearDown(): void
    {
        if ($this->tablesCreated) {
            new SchemaTool($this->entityManager)->dropSchema($this->metadata);
            $this->entityManager->getConnection()->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
        }

        if (isset($this->entityManager)) {
            $this->entityManager->getConnection()->close();
        }
    }

    /**
     * @param int $requested docid of a version, or paperid
     */
    #[TestWith([10, 12], 'first version (also the paperid), obsolete')]
    #[TestWith([11, 12], 'intermediate version, obsolete')]
    #[TestWith([12, 12], 'the published version itself')]
    #[TestWith([20, null], 'paper without published version')]
    #[TestWith([21, null], 'later version of a paper without published version')]
    #[TestWith([30, 31], 'paperid whose first version is no longer stored')]
    #[TestWith([99, null], 'unknown identifier')]
    public function testThePublishedVersionOfThePaper(int $requested, ?int $expected): void
    {
        $this->assertSame($expected, $this->repository->findPublishedDocId($requested));
    }

    /**
     * @param int $requested docid of a version, or paperid
     */
    #[TestWith([40, 42], 'first version (also the paperid), obsolete')]
    #[TestWith([41, 42], 'intermediate version, obsolete')]
    #[TestWith([42, 42], 'the accepted version itself')]
    #[TestWith([50, 51], 'accepted temporary version')]
    #[TestWith([60, 62], 'several accepted versions: the latest date, also the latest docid')]
    #[TestWith([70, 71], 'several accepted versions: the latest date, not the latest docid')]
    #[TestWith([80, 82], 'several accepted versions of the same date: the latest docid')]
    #[TestWith([20, null], 'paper without accepted version')]
    #[TestWith([10, null], 'published paper')]
    #[TestWith([99, null], 'unknown identifier')]
    public function testTheLatestAcceptedVersionOfThePaper(int $requested, ?int $expected): void
    {
        $this->assertSame($expected, $this->repository->findLatestAcceptedDocId($requested));
    }

    private function insertData(): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();

        // docid => paperid, status, date of the version (the same default date when omitted)
        $papers = [
            10 => [10, Paper::STATUS_OBSOLETE],
            11 => [10, Paper::STATUS_OBSOLETE],
            12 => [10, Paper::STATUS_PUBLISHED],
            20 => [20, Paper::STATUS_OBSOLETE],
            21 => [20, Paper::STATUS_SUBMITTED],
            31 => [30, Paper::STATUS_PUBLISHED], // its first version (docid 30) is not stored
            40 => [40, Paper::STATUS_OBSOLETE],
            41 => [40, Paper::STATUS_OBSOLETE],
            42 => [40, Paper::STATUS_STRICTLY_ACCEPTED],
            50 => [50, Paper::STATUS_OBSOLETE],
            51 => [50, Paper::STATUS_TMP_VERSION_ACCEPTED],
            // several accepted versions: the date is compared before the docid
            60 => [60, Paper::STATUS_OBSOLETE],
            61 => [60, Paper::STATUS_STRICTLY_ACCEPTED, '2020-01-01 00:00:00'],
            62 => [60, Paper::STATUS_STRICTLY_ACCEPTED, '2021-01-01 00:00:00'],
            70 => [70, Paper::STATUS_OBSOLETE],
            71 => [70, Paper::STATUS_STRICTLY_ACCEPTED, '2021-01-01 00:00:00'],
            72 => [70, Paper::STATUS_STRICTLY_ACCEPTED, '2020-01-01 00:00:00'],
            80 => [80, Paper::STATUS_OBSOLETE],
            81 => [80, Paper::STATUS_STRICTLY_ACCEPTED, '2020-01-01 00:00:00'],
            82 => [80, Paper::STATUS_STRICTLY_ACCEPTED, '2020-01-01 00:00:00'],
        ];

        foreach ($papers as $docId => $paper) {
            $row = array_merge($this->requiredColumnDefaults(), [
                'DOCID' => $docId,
                'PAPERID' => $paper[0],
                'RVID' => 1,
                'STATUS' => $paper[1],
                'WHEN' => $paper[2] ?? '2000-01-01 00:00:00',
            ]);
            // the reserved words (WHEN) are quoted
            $connection->insert(Paper::TABLE, array_combine(array_map($platform->quoteSingleIdentifier(...), array_keys($row)), $row));
        }
    }

    /**
     * A value for each NOT NULL column without default, so that only the columns read by the tested query need to
     * be set.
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

            $defaults[trim($column->getName(), "`\"")] = match (true) {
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
