<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\User;
use App\Entity\UserAssignment;
use App\Repository\ReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Checks the restrictions added by AppQueryItemCollectionExtension to GET /api/papers/ for each kind of user.
 */
class PaperPrivateCollectionTest extends TestCase
{
    private const int TOKEN_JOURNAL = 8;
    private const int OTHER_JOURNAL = 3;
    private const int UID = 1234;

    private EntityManagerInterface&MockObject $entityManager;

    /** @var array<string, ?string> settings of the journal of the token */
    private array $tokenJournalSettings = ['encapsulateEditors' => '1', 'encapsulateCopyEditors' => '1'];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $this->entityManager->method('createQueryBuilder')->willReturnCallback(
            fn(): QueryBuilder => new QueryBuilder($this->entityManager)
        );

        $repository = $this->createMock(ReviewRepository::class);
        $repository->method('getJournalByIdentifier')->willReturnCallback(function (string $code): Review {
            $journal = $this->createMock(Review::class);
            $journal->method('getRvid')->willReturn($code === 'dev' ? self::TOKEN_JOURNAL : self::OTHER_JOURNAL);

            return $journal;
        });
        $repository->method('findOneBy')->willReturnCallback(function (array $criteria): ?Review {
            if ($criteria !== ['rvid' => self::TOKEN_JOURNAL]) {
                return null;
            }

            $journal = $this->createPartialMock(Review::class, ['getSetting']);
            $journal->method('getSetting')->willReturnCallback(
                fn(string $key): ?string => $this->tokenJournalSettings[$key] ?? null
            );

            return $journal;
        });

        $this->entityManager->method('getRepository')->with(Review::class)->willReturn($repository);
    }

    private function getCollectionOperation(): GetCollection
    {
        $resource = (new \ReflectionClass(Paper::class))->getAttributes(ApiResource::class)[0]->newInstance();

        foreach ($resource->getOperations() ?? [] as $operation) {
            if ($operation instanceof GetCollection) {
                return $operation->withName(Paper::COLLECTION_NAME);
            }
        }

        self::fail('GetCollection operation not found on Paper');
    }

    /**
     * @param string[] $grantedRoles
     */
    private function security(?User $user, array $grantedRoles = []): Security
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn(string $role): bool => in_array($role, $grantedRoles, true)
        );

        return $security;
    }

    private function user(?int $journalId = self::TOKEN_JOURNAL): User
    {
        $user = $this->createMock(User::class);
        $user->method('getCurrentJournalID')->willReturn($journalId);
        $user->method('getUid')->willReturn(self::UID);

        return $user;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function apply(Security $security, array $filters = []): QueryBuilder
    {
        $queryBuilder = (new QueryBuilder($this->entityManager))->select('o')->from(Paper::class, 'o');
        $operation = $this->getCollectionOperation();

        (new AppQueryItemCollectionExtension($security))->applyToCollection(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            Paper::class,
            $operation,
            ['filters' => $filters, 'operation' => $operation]
        );

        return $queryBuilder;
    }

    private function applyToItem(Security $security): QueryBuilder
    {
        $queryBuilder = (new QueryBuilder($this->entityManager))->select('o')->from(Paper::class, 'o')
            ->andWhere('o.docid = :docid')->setParameter('docid', 42);

        (new AppQueryItemCollectionExtension($security))->applyToItem(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            Paper::class,
            ['docid' => 42],
            null,
            []
        );

        return $queryBuilder;
    }

    private function where(QueryBuilder $queryBuilder): string
    {
        return (string)$queryBuilder->getDQLPart('where');
    }

    private function parameter(QueryBuilder $queryBuilder, string $name): mixed
    {
        return $queryBuilder->getParameter($name)?->getValue();
    }

    public function testAnonymousUserOnlySeesPublishedPapers(): void
    {
        $queryBuilder = $this->apply($this->security(null));

        self::assertStringContainsString('o.status= :published', $this->where($queryBuilder));
        self::assertSame(Paper::STATUS_PUBLISHED, $this->parameter($queryBuilder, 'published'));
    }

    public function testSecretarySeesAllPapersOfTheTokenJournal(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_SECRETARY']));

        self::assertStringContainsString('o.rvid = :rvId', $this->where($queryBuilder));
        self::assertStringNotContainsString('o.user', $this->where($queryBuilder));
        self::assertSame(self::TOKEN_JOURNAL, $this->parameter($queryBuilder, 'rvId'));
    }

    public function testEditorOnlySeesAssignedPapersOfTheTokenJournal(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']));

        self::assertStringContainsString('uAss.uid = :to', $this->where($queryBuilder));
        self::assertStringContainsString('o.rvid = :rvId', $this->where($queryBuilder));
        self::assertSame(self::UID, $this->parameter($queryBuilder, 'to'));
        self::assertSame(self::TOKEN_JOURNAL, $this->parameter($queryBuilder, 'rvId'));
    }

    /**
     * The role of a copy editor is ROLE_COPYEDITOR (role id "copyeditor").
     */
    public function testCopyEditorSeesAssignedPapersOfTheTokenJournal(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_COPYEDITOR']));

        self::assertStringContainsString('uAss.uid = :to', $this->where($queryBuilder));
        self::assertSame(self::UID, $this->parameter($queryBuilder, 'to'));
    }

    /**
     * @return iterable<string, array{string[], array<string, ?string>, bool}> roles, journal settings, every paper of the journal
     */
    public static function encapsulationProvider(): iterable
    {
        yield 'editor, encapsulation disabled ("0")' => [['ROLE_EDITOR'], ['encapsulateEditors' => '0'], true];
        yield 'editor, encapsulation enabled' => [['ROLE_EDITOR'], ['encapsulateEditors' => '1'], false];
        yield 'editor, empty setting' => [['ROLE_EDITOR'], ['encapsulateEditors' => ''], true];
        yield 'editor, setting not set' => [['ROLE_EDITOR'], [], true];
        yield 'editor, only the copy editors not encapsulated' => [['ROLE_EDITOR'], ['encapsulateEditors' => '1', 'encapsulateCopyEditors' => '0'], false];
        yield 'copy editor, encapsulation disabled ("0")' => [['ROLE_COPYEDITOR'], ['encapsulateCopyEditors' => '0'], true];
        yield 'copy editor, empty setting' => [['ROLE_COPYEDITOR'], ['encapsulateCopyEditors' => ''], true];
        yield 'copy editor, setting not set' => [['ROLE_COPYEDITOR'], [], true];
        yield 'copy editor, encapsulation enabled' => [['ROLE_COPYEDITOR'], ['encapsulateCopyEditors' => '1'], false];
        yield 'guest editor' => [['ROLE_GUEST_EDITOR'], ['encapsulateEditors' => '0'], false];
    }

    /**
     * As isEditorialStaffOfEveryPaper in the gpl, an editor (copy editor) reads every paper of the journal
     * unless the journal restricts them (any value but empty or "0", see Review::isEncapsulated()); otherwise,
     * only the papers they are assigned to.
     *
     * @param string[] $roles
     * @param array<string, ?string> $settings
     */
    #[DataProvider('encapsulationProvider')]
    public function testEditorReadsEveryPaperOnlyWhenNotEncapsulated(array $roles, array $settings, bool $everyPaper): void
    {
        $this->tokenJournalSettings = $settings;
        $queryBuilder = $this->apply($this->security($this->user(), $roles));
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('o.rvid = :rvId', $where);
        self::assertSame(self::TOKEN_JOURNAL, $this->parameter($queryBuilder, 'rvId'));

        if ($everyPaper) {
            self::assertStringNotContainsString('uAss.uid', $where);
            self::assertStringNotContainsString('o.user', $where);
        } else {
            self::assertStringContainsString('uAss.uid = :to', $where);
        }
    }

    /**
     * As in the gpl, only a current assignment counts: the latest one of the user in a role, active.
     */
    public function testEditorOnlySeesTheCurrentAssignments(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']));
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('uAss.status = :activeAssignment', $where);
        // the assignments of the temporary users (id of another table) are left out
        self::assertStringContainsString('uAss.tmpUser = false', $where);
        self::assertStringContainsString('later_uAss.tmpUser = false', $where);
        self::assertStringContainsString('NOT(EXISTS(SELECT later_uAss.id', $where);
        self::assertStringContainsString('later_uAss.roleid = uAss.roleid AND (later_uAss.when > uAss.when OR (later_uAss.when = uAss.when AND later_uAss.id > uAss.id))', $where);
        self::assertSame(UserAssignment::STATUS_ACTIVE, $this->parameter($queryBuilder, 'activeAssignment'));
    }

    /**
     * As Episciences_Paper::isAssignedEditorOrCopyEditor in the gpl, the editors and copy editors of
     * the latest version of a paper also read its previous versions.
     */
    public function testEditorAlsoSeesThePreviousVersionsOfTheLatestVersionTheyAreAssignedTo(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']));
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('o.paperid IN(SELECT latestVersion.paperid FROM App\\Entity\\UserAssignment vAss', $where);
        // the latest docid for the same date, as the voter (PapersRepository::findLatestVersion())
        self::assertStringContainsString('newerVersion.when > latestVersion.when OR (newerVersion.when = latestVersion.when AND newerVersion.docid > latestVersion.docid)', $where);
        self::assertStringContainsString('latestVersion.docid = vAss.itemid', $where);
        // a temporary user is not a user (another table), as in the other assignment subqueries
        self::assertStringContainsString('vAss.tmpUser = false', $where);
        self::assertStringContainsString('vAss.roleid IN (:managingRoles)', $where);
        self::assertSame(
            [UserAssignment::ROLE_EDITOR, UserAssignment::ROLE_COPY_EDITOR],
            $this->parameter($queryBuilder, 'managingRoles')
        );
    }

    /**
     * As in the gpl, a deleted or removed paper is closed to its author and co-authors.
     */
    public function testAuthorNoLongerSeesTheirDeletedOrRemovedPapers(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_MEMBER']));

        self::assertStringContainsString('o.status NOT IN (:closedStatuses)', $this->where($queryBuilder));
        self::assertSame([Paper::STATUS_DELETED, Paper::STATUS_REMOVED], $this->parameter($queryBuilder, 'closedStatuses'));
    }

    /**
     * A deleted or removed paper stays readable by its editors and copy editors (administration page of
     * the gpl), not by its reviewers.
     */
    public function testOnlyTheEditorsStillSeeTheDeletedOrRemovedPapersTheyAreAssignedTo(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_REVIEWER']));
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('(o.status NOT IN (:closedStatuses) AND (o.docid IN(SELECT uAss.itemid', $where);
        self::assertStringContainsString('eAss.roleid IN (:managingRoles)', $where);
        self::assertSame([Paper::STATUS_DELETED, Paper::STATUS_REMOVED], $this->parameter($queryBuilder, 'closedStatuses'));
    }

    /**
     * As in the lists of the gpl, the deleted and removed papers are listed to nobody, whatever the role and the
     * scope; the staff of the journal still reads them one by one.
     *
     * @param string[] $roles
     */
    #[DataProvider('connectedRolesProvider')]
    public function testDeletedAndRemovedPapersAreNeverListed(array $roles): void
    {
        $this->tokenJournalSettings = [];

        foreach ([Paper::SCOPE_WORKSPACE, Paper::SCOPE_ALL] as $scope) {
            $queryBuilder = $this->apply($this->security($this->user(), $roles), ['scope' => $scope]);

            self::assertStringEndsWith(' AND o.status NOT IN (:closedStatuses)', $this->where($queryBuilder));
            self::assertSame([Paper::STATUS_DELETED, Paper::STATUS_REMOVED], $this->parameter($queryBuilder, 'closedStatuses'));
        }
    }

    public function testTheStaffStillReadsADeletedOrRemovedPaper(): void
    {
        $queryBuilder = $this->applyToItem($this->security($this->user(), ['ROLE_SECRETARY']));

        self::assertStringNotContainsString('closedStatuses', $this->where($queryBuilder));
        self::assertNull($queryBuilder->getParameter('closedStatuses'));
    }

    public function testAuthorOnlySeesOwnPapersOfTheTokenJournal(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_MEMBER']));

        self::assertStringContainsString('o.user= :currentUser', $this->where($queryBuilder));
        self::assertStringContainsString('o.rvid = :rvId', $this->where($queryBuilder));
        self::assertSame(self::UID, $this->parameter($queryBuilder, 'currentUser'));
        self::assertSame(self::TOKEN_JOURNAL, $this->parameter($queryBuilder, 'rvId'));
    }

    /**
     * As isRestrictedAccess in the gpl, an author also sees the papers of which they are a co-author.
     */
    public function testAuthorAlsoSeesThePapersOfWhichTheyAreCoAuthor(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_MEMBER']));
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('o.user= :currentUser OR (EXISTS(', $where);
        self::assertStringContainsString('coAuthorAss.itemid = o.docid', $where);
        self::assertStringContainsString('coAuthorAss.uid = :currentUser', $where);
        self::assertSame(UserAssignment::ROLE_CO_AUTHOR, $this->parameter($queryBuilder, 'coAuthorRole'));
        self::assertSame(UserAssignment::ITEM_PAPER, $this->parameter($queryBuilder, 'coAuthorItem'));
    }

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function assignedRolesProvider(): iterable
    {
        yield 'editor' => [['ROLE_EDITOR']];
        yield 'copy editor' => [['ROLE_COPYEDITOR']];
        yield 'guest editor' => [['ROLE_GUEST_EDITOR', 'ROLE_REVIEWER']];
        yield 'reviewer' => [['ROLE_REVIEWER']];
    }

    /**
     * As isRestrictedAccess in the gpl, the users limited to the papers they are assigned to also see
     * the papers they submitted or co-authored, in the list and on the page of a paper.
     *
     * @param string[] $roles
     */
    #[DataProvider('assignedRolesProvider')]
    public function testAssignedRolesAlsoSeeTheirOwnPapers(array $roles): void
    {
        foreach ([
            $this->apply($this->security($this->user(), $roles)),
            $this->applyToItem($this->security($this->user(), $roles)),
        ] as $queryBuilder) {
            $where = $this->where($queryBuilder);

            self::assertStringContainsString('uAss.uid = :to', $where);
            self::assertStringContainsString('((o.user= :currentUser OR (EXISTS(', $where);
            self::assertStringContainsString('coAuthorAss.uid = :currentUser', $where);
            self::assertSame(self::UID, $this->parameter($queryBuilder, 'currentUser'));
        }
    }

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function connectedRolesProvider(): iterable
    {
        yield 'secretary' => [['ROLE_SECRETARY']];
        yield 'editor' => [['ROLE_EDITOR']];
        yield 'author' => [['ROLE_MEMBER']];
    }

    /**
     * @param string[] $roles
     */
    #[DataProvider('connectedRolesProvider')]
    public function testRvcodeFilterAppliesInConnectedMode(array $roles): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), $roles), ['rvcode' => 'other']);

        self::assertStringContainsString('o.rvid = :requestedRvId', $this->where($queryBuilder));
        self::assertSame(self::OTHER_JOURNAL, $this->parameter($queryBuilder, 'requestedRvId'));
    }

    /**
     * @param string[] $roles
     */
    #[DataProvider('connectedRolesProvider')]
    public function testYearFilterAppliesInConnectedMode(array $roles): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), $roles), ['year' => ['2023', '2024']]);

        self::assertStringContainsString("YEAR(o.publicationDate) = '2023'", $this->where($queryBuilder));
        self::assertStringContainsString("YEAR(o.publicationDate) = '2024'", $this->where($queryBuilder));
    }

    public function testTypeFilterKeepsTheRequestedTypes(): void
    {
        $queryBuilder = $this->apply($this->security(null), ['type' => ['article', 'dataset']]);

        self::assertStringContainsString("JSON_EXTRACT(o.type, '$.title') = 'article'", $this->where($queryBuilder));
        self::assertStringContainsString("JSON_EXTRACT(o.type, '$.title') = 'dataset'", $this->where($queryBuilder));
    }

    /**
     * An empty type (type[]=) is ignored, as by the counts of the facets: it does not empty the list
     */
    public function testEmptyTypeFilterAddsNoCondition(): void
    {
        foreach ([[''], '', ['', 'article'], [['nested']]] as $types) {
            $where = $this->where($this->apply($this->security(null), ['type' => $types]));

            self::assertStringNotContainsString("= ''", $where);
            self::assertStringNotContainsString('nested', $where);
        }

        self::assertStringContainsString("JSON_EXTRACT(o.type, '$.title') = 'article'", $this->where($this->apply($this->security(null), ['type' => ['', 'article']])));
    }

    public function testNoFilterAddsNoExtraCondition(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_MEMBER']));

        self::assertNull($queryBuilder->getParameter('requestedRvId'));
        self::assertStringNotContainsString('YEAR(', $this->where($queryBuilder));
    }

    // ------------------------------------------------------------------ GET /api/papers/{docid}

    /**
     * @return iterable<string, array{string[]}>
     */
    public static function itemRolesProvider(): iterable
    {
        yield 'secretary' => [['ROLE_SECRETARY']];
        yield 'editor' => [['ROLE_EDITOR']];
        yield 'reviewer' => [['ROLE_REVIEWER']];
        yield 'author' => [['ROLE_MEMBER']];
    }

    /**
     * As isRestrictedAccess in the gpl, a published paper is open to every connected user, whatever the
     * journal of their token; the other papers stay restricted to what their role opens.
     *
     * @param string[] $roles
     */
    #[DataProvider('itemRolesProvider')]
    public function testItemIsReadableWhenPublishedOrOpenedByTheRole(array $roles): void
    {
        $queryBuilder = $this->applyToItem($this->security($this->user(), $roles));
        $where = $this->where($queryBuilder);

        self::assertStringStartsWith('o.docid = :docid AND (o.status IN (:publicStatuses) OR ', $where);
        self::assertStringContainsString('o.rvid = :rvId', $where);
        // As in offline mode, an accepted paper can be read too
        self::assertSame(array_values(array_merge(Paper::STATUS_ACCEPTED, [Paper::STATUS_PUBLISHED])), $this->parameter($queryBuilder, 'publicStatuses'));
        self::assertSame(self::TOKEN_JOURNAL, $this->parameter($queryBuilder, 'rvId'));
    }

    /**
     * The collection keeps listing the papers opened by the role only (the workspace of the user).
     *
     * @param string[] $roles
     */
    #[DataProvider('itemRolesProvider')]
    public function testCollectionDoesNotAddThePublishedPapers(array $roles): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), $roles));

        self::assertStringNotContainsString(':publicStatuses', $this->where($queryBuilder));
        self::assertNull($queryBuilder->getParameter('publicStatuses'));
    }

    // ------------------------------------------------------------------ GET /api/papers?scope=

    /**
     * @return iterable<string, array{?string}>
     */
    public static function workspaceScopeProvider(): iterable
    {
        yield 'no scope' => [null];
        yield 'workspace' => [Paper::SCOPE_WORKSPACE];
        yield 'unknown value (refused by the schema of the parameter)' => ['foo'];
    }

    /**
     * Without scope (or with scope=workspace), the list keeps holding the papers opened by the role.
     */
    #[DataProvider('workspaceScopeProvider')]
    public function testWorkspaceScopeListsThePapersOpenedByTheRole(?string $scope): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']), $scope === null ? [] : ['scope' => $scope]);
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('uAss.uid = :to', $where);
        self::assertStringNotContainsString(':publicStatuses', $where);
        self::assertStringNotContainsString(':published', $where);
    }

    /**
     * scope=public lists the papers as in offline mode, whatever the role.
     *
     * @param string[] $roles
     */
    #[DataProvider('itemRolesProvider')]
    public function testPublicScopeListsThePapersAsInOfflineMode(array $roles): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), $roles), ['scope' => Paper::SCOPE_PUBLIC, 'rvcode' => 'other']);
        $where = $this->where($queryBuilder);

        self::assertStringContainsString('o.status= :published', $where);
        self::assertSame(Paper::STATUS_PUBLISHED, $this->parameter($queryBuilder, 'published'));
        self::assertStringContainsString('o.rvid = :rvId', $where);
        self::assertSame(self::OTHER_JOURNAL, $this->parameter($queryBuilder, 'rvId'));
        self::assertStringNotContainsString('uAss', $where);
        self::assertStringNotContainsString('o.user', $where);
    }

    /**
     * scope=all lists the published papers and those opened by the role, as GET /api/papers/{docid}.
     *
     * @param string[] $roles
     */
    #[DataProvider('itemRolesProvider')]
    public function testAllScopeListsThePublishedPapersAndThoseOpenedByTheRole(array $roles): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), $roles), ['scope' => Paper::SCOPE_ALL]);
        $where = $this->where($queryBuilder);

        self::assertStringStartsWith('(o.status IN (:publicStatuses) OR ', $where);
        self::assertStringContainsString('o.rvid = :rvId', $where);
        self::assertSame([Paper::STATUS_PUBLISHED], $this->parameter($queryBuilder, 'publicStatuses'));
        self::assertSame('o.publicationDate DESC, o.when DESC', implode(', ', array_map('strval', $queryBuilder->getDQLPart('orderBy'))));
    }

    /**
     * The scope is ignored in offline mode.
     */
    public function testScopeIsIgnoredInOfflineMode(): void
    {
        $queryBuilder = $this->apply($this->security(null), ['scope' => Paper::SCOPE_ALL]);

        self::assertStringContainsString('o.status= :published', $this->where($queryBuilder));
        self::assertNull($queryBuilder->getParameter('publicStatuses'));
    }

    // ------------------------------------------------------------------ scope and only_accepted

    /**
     * scope=public with only_accepted lists the accepted papers, as in offline mode.
     */
    public function testPublicScopeWithOnlyAcceptedListsTheAcceptedPapers(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']), ['scope' => Paper::SCOPE_PUBLIC, 'only_accepted' => 'true']);
        $where = $this->where($queryBuilder);

        self::assertStringNotContainsString('o.status= :published', $where);
        self::assertStringNotContainsString('uAss', $where);
        foreach (Paper::STATUS_ACCEPTED as $status) {
            self::assertStringContainsString("o.status = $status", $where);
        }
    }

    /**
     * scope=all with only_accepted: the accepted papers of the public view, and those opened by the role.
     */
    public function testAllScopeWithOnlyAcceptedListsThePublicAcceptedPapersAndThoseOpenedByTheRole(): void
    {
        $queryBuilder = $this->apply($this->security($this->user(), ['ROLE_EDITOR']), ['scope' => Paper::SCOPE_ALL, 'only_accepted' => 'true']);

        self::assertStringContainsString('o.status IN (:publicStatuses) OR ', $this->where($queryBuilder));
        self::assertSame(array_values(Paper::STATUS_ACCEPTED), $this->parameter($queryBuilder, 'publicStatuses'));
    }

    /**
     * With only_accepted, the accepted papers are sorted by modification date as in offline mode, whatever the role and the scope.
     *
     * @param string[] $roles
     */
    #[DataProvider('onlyAcceptedOrderProvider')]
    public function testOnlyAcceptedIsSortedAsInOfflineMode(?array $roles, string $scope): void
    {
        $security = $roles === null ? $this->security(null) : $this->security($this->user(), $roles);
        $queryBuilder = $this->apply($security, ['scope' => $scope, 'only_accepted' => 'true']);

        self::assertSame('o.modificationDate DESC', implode(', ', array_map('strval', $queryBuilder->getDQLPart('orderBy'))));
    }

    /**
     * @return iterable<string, array{?list<string>, string}>
     */
    public static function onlyAcceptedOrderProvider(): iterable
    {
        yield 'offline' => [null, Paper::SCOPE_WORKSPACE];
        yield 'secretary, workspace' => [['ROLE_SECRETARY'], Paper::SCOPE_WORKSPACE];
        yield 'editor, workspace' => [['ROLE_EDITOR'], Paper::SCOPE_WORKSPACE];
        yield 'author, workspace' => [['ROLE_MEMBER'], Paper::SCOPE_WORKSPACE];
        yield 'editor, all' => [['ROLE_EDITOR'], Paper::SCOPE_ALL];
        yield 'editor, public' => [['ROLE_EDITOR'], Paper::SCOPE_PUBLIC];
    }
}
