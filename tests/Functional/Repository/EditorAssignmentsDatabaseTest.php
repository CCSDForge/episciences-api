<?php

declare(strict_types=1);

namespace App\Tests\Functional\Repository;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Doctrine\SectionItemPapersExtension;
use App\Entity\Paper;
use App\Entity\Section;
use App\Entity\User;
use App\Entity\UserAssignment;
use App\Repository\PapersRepository;
use App\Repository\VolumePaperRepository;
use App\Repository\VolumeRepository;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The volumes and sections opened to the editors by their assignments (ManagedJournals::assignedItemsQuery()), and
 * the papers of the sections read by each role (AppQueryItemCollectionExtension::sectionPapersCondition()), against
 * a real MySQL database: the queries are otherwise only compiled by the unit tests.
 *
 * As in Episciences, an item is assigned to an editor when their latest assignment to it (the highest id), in the
 * journal of the token and as editor, is active; the assignments of the temporary users (TMP_USER, whose UID is the
 * id of another table) are ignored.
 *
 * Requires TEST_DATABASE_URL (set in CI, see docker-compose.ci.yml); skipped otherwise.
 * The test creates and drops the USER_ASSIGNMENT, SECTION and PAPERS tables: it is skipped if one of them already
 * exists, so that it never touches real data.
 */
class EditorAssignmentsDatabaseTest extends TestCase
{
    private const int JOURNAL = 3;
    private const int OTHER_JOURNAL = 5;
    private const int EDITOR_UID = 7;

    private EntityManagerInterface $entityManager;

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

        foreach (['USER_ASSIGNMENT', Section::TABLE, Paper::TABLE] as $table) {
            if ($connection->createSchemaManager()->tablesExist([$table])) {
                $connection->close();
                $this->markTestSkipped(sprintf('The %s table already exists: the test does not touch existing data.', $table));
            }
        }

        $this->entityManager = new EntityManager($connection, $config);
        $this->metadata = array_map($this->entityManager->getClassMetadata(...), [UserAssignment::class, Section::class, Paper::class]);

        // Only these tables are created: their foreign keys reference tables that do not exist
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
        new SchemaTool($this->entityManager)->createSchema($this->metadata);
        $this->tablesCreated = true;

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
     * The volumes assigned to the editor: see the assignments of insertData() for each case
     */
    public function testTheVolumesAssignedToTheEditor(): void
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $volumeRepository = new VolumeRepository($registry, $this->createStub(PapersRepository::class), $this->createStub(VolumePaperRepository::class), new NullLogger());

        $volumes = $volumeRepository->findAssignedEditorVolumeIds($this->user());
        sort($volumes);

        $this->assertSame([10, 12, 18], $volumes);
    }

    /**
     * The lists of sections: the sections with a paper the user may read, with these papers only
     *
     * @param list<string> $roles
     * @param array<int, list<int>> $expected papers (docids) by section (sid)
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('listProvider')]
    public function testTheListOfSections(array $roles, array $expected): void
    {
        $queryBuilder = $this->sectionsQuery();

        new AppQueryItemCollectionExtension($this->security($roles))
            ->applyToCollection($queryBuilder, new QueryNameGenerator(), Section::class, new GetCollection(), ['filters' => []]);

        $this->assertSame($expected, $this->papersBySection($queryBuilder));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: array<int, list<int>>}>
     */
    public static function listProvider(): iterable
    {
        // the published papers only: the sections 20, 22, 23 and 31 hold none
        yield 'member' => [['ROLE_MEMBER'], [21 => [3], 30 => [4]]];
        // every paper of the section 20 they are assigned to, the published ones elsewhere
        yield 'editor' => [['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], [20 => [1], 21 => [3], 23 => [], 30 => [4]]];
        // every section of their journal, empty ones included, with all their papers; the published ones elsewhere
        yield 'secretary' => [['ROLE_MEMBER', 'ROLE_SECRETARY'], [20 => [1], 21 => [2, 3], 22 => [], 23 => [], 30 => [4]]];
    }

    /**
     * An item: a section opens with the papers the user may read only; without any, for its managers only
     *
     * @param list<string> $roles
     * @param list<int>|null $expected papers (docids) of the section, null: not found
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemProvider')]
    public function testASection(array $roles, int $sid, ?array $expected): void
    {
        $queryBuilder = $this->sectionsQuery()->andWhere('o.sid = :sid')->setParameter('sid', $sid);

        new SectionItemPapersExtension($this->security($roles))
            ->applyToItem($queryBuilder, new QueryNameGenerator(), Section::class, ['sid' => $sid], new Get());

        $this->assertSame($expected === null ? [] : [$sid => $expected], $this->papersBySection($queryBuilder));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: int, 2: list<int>|null}>
     */
    public static function itemProvider(): iterable
    {
        yield 'member, section without published paper' => [['ROLE_MEMBER'], 20, null];
        yield 'member, empty section' => [['ROLE_MEMBER'], 22, null];
        yield 'member, section with a published paper' => [['ROLE_MEMBER'], 21, [3]];
        yield 'editor, section assigned to them' => [['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 20, [1]];
        yield 'editor, empty section assigned to them' => [['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 23, []];
        yield 'editor, empty section not assigned to them' => [['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 22, null];
        yield 'editor, section not assigned to them' => [['ROLE_MEMBER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'], 21, [3]];
        yield 'secretary, section of their journal' => [['ROLE_MEMBER', 'ROLE_SECRETARY'], 21, [2, 3]];
        yield 'secretary, empty section of their journal' => [['ROLE_MEMBER', 'ROLE_SECRETARY'], 22, []];
        yield 'secretary, section of another journal' => [['ROLE_MEMBER', 'ROLE_SECRETARY'], 30, [4]];
        yield 'secretary, empty section of another journal' => [['ROLE_MEMBER', 'ROLE_SECRETARY'], 31, null];
    }

    /**
     * The list of papers holds neither the deleted nor the removed ones; the obsolete versions stay listed
     */
    public function testTheListOfPapersOfTheStaff(): void
    {
        $papers = $this->entityManager->createQueryBuilder()->select('o.docid')->from(Paper::class, 'o');

        new AppQueryItemCollectionExtension($this->security(['ROLE_MEMBER', 'ROLE_SECRETARY']))
            ->applyToCollection($papers, new QueryNameGenerator(), Paper::class, new GetCollection(name: Paper::COLLECTION_NAME), ['filters' => []]);

        $docIds = array_map(intval(...), $papers->getQuery()->getSingleColumnResult());
        sort($docIds);

        $this->assertSame([1, 2, 3, 6], $docIds);
    }

    /**
     * The papers read one by one: the deleted and removed ones stay open to the staff of their journal
     */
    #[\PHPUnit\Framework\Attributes\TestWith([7])]
    #[\PHPUnit\Framework\Attributes\TestWith([8])]
    public function testAClosedPaperReadByTheStaff(int $docId): void
    {
        $paper = $this->entityManager->createQueryBuilder()->select('o.docid')->from(Paper::class, 'o')
            ->andWhere('o.docid = :docid')->setParameter('docid', $docId);

        new AppQueryItemCollectionExtension($this->security(['ROLE_MEMBER', 'ROLE_SECRETARY']))
            ->applyToItem($paper, new QueryNameGenerator(), Paper::class, ['docid' => $docId], new Get());

        $this->assertSame([$docId], array_map(intval(...), $paper->getQuery()->getSingleColumnResult()));
    }

    /**
     * The sections and their joined papers, as API Platform joins them (alias of the eager loading)
     */
    private function sectionsQuery(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('o.sid AS sid', AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS . '.docid AS docid')
            ->from(Section::class, 'o')
            ->leftJoin('o.papers', AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS)
            ->orderBy('o.sid')
            ->addOrderBy(AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS . '.docid');
    }

    /**
     * @return array<int, list<int>> papers (docids) by section (sid)
     */
    private function papersBySection(QueryBuilder $queryBuilder): array
    {
        $papers = [];

        foreach ($queryBuilder->getQuery()->getScalarResult() as $row) {
            $papers[(int)$row['sid']] ??= [];

            if ($row['docid'] !== null) {
                $papers[(int)$row['sid']][] = (int)$row['docid'];
            }
        }

        return $papers;
    }

    private function user(): User
    {
        $user = new User();
        $user->setUid(self::EDITOR_UID);
        $user->setCurrentJournalID(self::JOURNAL);

        return $user;
    }

    /**
     * @param list<string> $roles roles of the token, in its journal
     */
    private function security(array $roles): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($this->user());
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        return $security;
    }

    private function insertData(): void
    {
        $connection = $this->entityManager->getConnection();
        $platform = $connection->getDatabasePlatform();
        // the reserved words (WHEN, POSITION) are quoted
        $insert = function (string $table, array $values) use ($connection, $platform): void {
            $row = array_merge($this->requiredColumnDefaults($table), $values);
            $connection->insert($table, array_combine(array_map($platform->quoteSingleIdentifier(...), array_keys($row)), $row));
        };

        $editor = UserAssignment::ROLE_EDITOR;
        $active = UserAssignment::STATUS_ACTIVE;
        $inactive = UserAssignment::STATUS_INACTIVE;
        $volume = UserAssignment::ITEM_VOLUME;
        $section = UserAssignment::ITEM_SECTION;
        $uid = self::EDITOR_UID;

        $assignments = [
            // id => rvid, item, itemid, uid, tmp user, role, status
            1 => [self::JOURNAL, $volume, 10, $uid, 0, $editor, $active],          // assigned
            2 => [self::JOURNAL, $volume, 11, $uid, 0, $editor, $active],
            3 => [self::JOURNAL, $volume, 11, $uid, 0, $editor, $inactive],        // latest one inactive: not assigned
            4 => [self::JOURNAL, $volume, 12, $uid, 0, $editor, $inactive],
            5 => [self::JOURNAL, $volume, 12, $uid, 0, $editor, $active],          // latest one active: assigned
            6 => [self::JOURNAL, $volume, 13, $uid, 1, $editor, $active],          // temporary user: not the editor
            7 => [self::JOURNAL, $volume, 14, $uid, 0, 'copyeditor', $active],     // copy editor: not assigned
            8 => [self::OTHER_JOURNAL, $volume, 15, $uid, 0, $editor, $active],    // another journal
            9 => [self::JOURNAL, $volume, 17, 8, 0, $editor, $active],             // another editor
            10 => [self::JOURNAL, $volume, 18, $uid, 0, $editor, $active],         // assigned: the later assignment
            11 => [self::JOURNAL, $volume, 18, $uid, 1, $editor, $inactive],       // is of a temporary user
            12 => [self::JOURNAL, $section, 16, $uid, 0, $editor, $active],        // a section, not a volume
            13 => [self::JOURNAL, $section, 20, $uid, 0, $editor, $active],        // the section 20 is assigned
            14 => [self::JOURNAL, $section, 23, $uid, 0, $editor, $active],        // and the 23, without paper
        ];

        foreach ($assignments as $id => [$rvId, $item, $itemId, $assignedUid, $tmpUser, $role, $status]) {
            $insert('USER_ASSIGNMENT', [
                'ID' => $id, 'RVID' => $rvId, 'ITEM' => $item, 'ITEMID' => $itemId, 'UID' => $assignedUid,
                'TMP_USER' => $tmpUser, 'ROLEID' => $role, 'STATUS' => $status, 'WHEN' => '2026-01-01 00:00:00',
            ]);
        }

        // sid => rvid: 20 and 21 hold papers, 22 and 23 none; 30 and 31 (without paper) are of another journal
        foreach ([20 => self::JOURNAL, 21 => self::JOURNAL, 22 => self::JOURNAL, 23 => self::JOURNAL, 30 => self::OTHER_JOURNAL, 31 => self::OTHER_JOURNAL] as $sid => $rvId) {
            $insert(Section::TABLE, ['SID' => $sid, 'RVID' => $rvId]);
        }

        // docid => sid, rvid, status
        $papers = [
            1 => [20, self::JOURNAL, Paper::STATUS_SUBMITTED],
            2 => [21, self::JOURNAL, Paper::STATUS_SUBMITTED],
            3 => [21, self::JOURNAL, Paper::STATUS_PUBLISHED],
            4 => [30, self::OTHER_JOURNAL, Paper::STATUS_PUBLISHED],
            5 => [30, self::OTHER_JOURNAL, Paper::STATUS_SUBMITTED],
            // without section
            6 => [0, self::JOURNAL, Paper::STATUS_OBSOLETE],
            7 => [0, self::JOURNAL, Paper::STATUS_DELETED],
            8 => [0, self::JOURNAL, Paper::STATUS_REMOVED],
        ];

        foreach ($papers as $docId => [$sid, $rvId, $status]) {
            $insert(Paper::TABLE, ['DOCID' => $docId, 'PAPERID' => $docId, 'SID' => $sid, 'RVID' => $rvId, 'STATUS' => $status]);
        }
    }

    /**
     * A value for each NOT NULL column without default, so that only the columns read by the tested queries need
     * to be set.
     *
     * @return array<string, int|string>
     */
    private function requiredColumnDefaults(string $table): array
    {
        $defaults = [];

        foreach ($this->entityManager->getConnection()->createSchemaManager()->introspectTableByUnquotedName($table)->getColumns() as $column) {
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
