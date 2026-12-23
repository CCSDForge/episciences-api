<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Doctrine\SectionItemPapersExtension;
use App\Entity\News;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\Section;
use App\Entity\User;
use App\Entity\UserAssignment;
use App\Exception\ResourceNotFoundException;
use App\Repository\ReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Sections read with a token, as in Episciences (gpl): every section of the journal of the token for the
 * secretaries (EPI administrators included), the sections they are assigned to as editor for
 * the editors; the other sections are read as in offline mode, and the requested journal (rvcode) is always applied.
 */
class SectionPrivateAccessTest extends TestCase
{
    private const int TOKEN_JOURNAL = 5;
    private const int REQUESTED_JOURNAL = 3;
    private const int EDITOR_UID = 42;

    /** Roles with their parents, as the role hierarchy */
    private const array MEMBER = ['ROLE_MEMBER'];
    private const array EDITOR = ['ROLE_MEMBER', 'ROLE_REVIEWER', 'ROLE_GUEST_EDITOR', 'ROLE_EDITOR'];
    private const array COPY_EDITOR = ['ROLE_MEMBER', 'ROLE_COPYEDITOR'];
    private const array SECRETARY = [...self::EDITOR, 'ROLE_SECRETARY'];
    private const array EPIADMIN = [...self::SECRETARY, 'ROLE_ADMINISTRATOR', 'ROLE_CHIEF_EDITOR', 'ROLE_EPIADMIN'];

    private const string PUBLISHED_ONLY = 'papers_a1.status = :published';
    private const string MANAGED_OR_PUBLISHED = 'o.rvid = :managedRvId OR papers_a1.status = :published';
    private const string REQUESTED_JOURNAL_CONDITION = 'o.rvid = :rvId';
    private const string ASSIGNED_OR_PUBLISHED = '(o.sid IN(SELECT editorAss.itemid FROM App\\Entity\\UserAssignment editorAss';

    /**
     * @param list<string> $roles
     */
    private function extension(array $roles): AppQueryItemCollectionExtension
    {
        $user = new User();
        $user->setUid(self::EDITOR_UID);
        $user->setCurrentJournalID(self::TOKEN_JOURNAL);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        return new AppQueryItemCollectionExtension($security);
    }

    private function queryBuilder(): QueryBuilder
    {
        $journal = $this->createMock(Review::class);
        $journal->method('getRvid')->willReturn(self::REQUESTED_JOURNAL);

        $repository = $this->createMock(ReviewRepository::class);
        $repository->method('getJournalByIdentifier')->with('dev')->willReturn($journal);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Review::class)->willReturn($repository);
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());
        $entityManager->method('createQueryBuilder')->willReturnCallback(static fn(): QueryBuilder => new QueryBuilder($entityManager));

        return new QueryBuilder($entityManager)->select('o')->from(Section::class, 'o');
    }

    /**
     * @param list<string> $roles
     */
    private function collectionQuery(array $roles): QueryBuilder
    {
        $queryBuilder = $this->queryBuilder();

        $this->extension($roles)->applyToCollection(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            Section::class,
            new GetCollection(),
            ['filters' => ['rvcode' => 'dev']]
        );

        return $queryBuilder;
    }

    public function testMemberReadsThePublishedSectionsOfTheRequestedJournal(): void
    {
        $queryBuilder = $this->collectionQuery(self::MEMBER);
        $dql = $queryBuilder->getDQL();

        self::assertStringContainsString(self::PUBLISHED_ONLY, $dql);
        self::assertStringNotContainsString('editorAss', $dql);
        self::assertStringContainsString(self::REQUESTED_JOURNAL_CONDITION, $dql);
        self::assertSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('rvId')?->getValue());
    }

    /**
     * As in Episciences, the sections (volumes) a copy editor is assigned to are only displayed: they open no paper.
     */
    public function testCopyEditorReadsThePublishedSectionsOnly(): void
    {
        $dql = $this->collectionQuery(self::COPY_EDITOR)->getDQL();

        self::assertStringContainsString(self::PUBLISHED_ONLY, $dql);
        self::assertStringNotContainsString('editorAss', $dql);
    }

    public function testEditorReadsTheSectionsTheyAreAssignedToAsEditor(): void
    {
        $queryBuilder = $this->collectionQuery(self::EDITOR);
        $dql = $queryBuilder->getDQL();

        self::assertStringContainsString(self::ASSIGNED_OR_PUBLISHED, $dql);
        self::assertStringContainsString(' OR ' . self::PUBLISHED_ONLY, $dql);
        // the latest assignment of the editor to the section, in the journal of the token
        self::assertStringContainsString('NOT(EXISTS(SELECT later_editorAss.id', $dql);
        self::assertStringContainsString('later_editorAss.id > editorAss.id', $dql);
        self::assertSame(UserAssignment::ITEM_SECTION, $queryBuilder->getParameter('editorItem')?->getValue());
        self::assertSame(self::TOKEN_JOURNAL, $queryBuilder->getParameter('editorRvId')?->getValue());
        self::assertSame(self::EDITOR_UID, $queryBuilder->getParameter('editorUid')?->getValue());
        self::assertSame(UserAssignment::ROLE_EDITOR, $queryBuilder->getParameter('editorRole')?->getValue());
        self::assertSame(UserAssignment::STATUS_ACTIVE, $queryBuilder->getParameter('activeEditorAssignment')?->getValue());
        // not every section of the journal of the token
        self::assertStringNotContainsString(':managedRvId', $dql);
        self::assertStringContainsString(self::REQUESTED_JOURNAL_CONDITION, $dql);
    }

    public function testSecretaryReadsEverySectionOfTheirJournalAndTheOtherJournalsAsInOfflineMode(): void
    {
        $queryBuilder = $this->collectionQuery(self::SECRETARY);
        $dql = $queryBuilder->getDQL();

        self::assertStringContainsString(self::MANAGED_OR_PUBLISHED, $dql);
        self::assertSame(self::TOKEN_JOURNAL, $queryBuilder->getParameter('managedRvId')?->getValue());
        self::assertSame(Paper::STATUS_PUBLISHED, $queryBuilder->getParameter('published')?->getValue());
        // the requested journal is kept, instead of being replaced by the journal of the token
        self::assertStringContainsString(self::REQUESTED_JOURNAL_CONDITION, $dql);
        self::assertSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('rvId')?->getValue());
    }

    /**
     * The papers of an item are not joined yet: SectionItemPapersExtension sets the conditions on them.
     */
    public function testASectionIsReadWithoutConditionOnItsPapers(): void
    {
        $queryBuilder = $this->queryBuilder();

        $this->extension(self::SECRETARY)->applyToItem(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            Section::class,
            ['sid' => 1],
            new Get(),
        );

        self::assertStringNotContainsString('papers_a1', $queryBuilder->getDQL());
    }

    /**
     * The section of another journal is read by a secretary as in offline mode: the condition is set on the join of
     * the papers, and the section opens without readable paper in the journal of the token only.
     */
    public function testSecretaryReadsASectionOfAnotherJournalWithItsPublishedPapersOnly(): void
    {
        $queryBuilder = $this->queryBuilder()->leftJoin('o.papers', 'papers_a1');

        $this->itemPapersExtension(self::SECRETARY)->applyToItem($queryBuilder, $this->createMock(QueryNameGeneratorInterface::class), Section::class, ['sid' => 1], new Get());

        self::assertStringContainsString('LEFT JOIN o.papers papers_a1 WITH ' . self::MANAGED_OR_PUBLISHED, $queryBuilder->getDQL());
        self::assertStringEndsWith('WHERE o.rvid = :managedRvId OR papers_a1.docid IS NOT NULL', $queryBuilder->getDQL());
        self::assertSame(self::TOKEN_JOURNAL, $queryBuilder->getParameter('managedRvId')?->getValue());
    }

    public function testAnEditorReadsTheSectionTheyAreAssignedToWithAllItsPapers(): void
    {
        $queryBuilder = $this->queryBuilder()->leftJoin('o.papers', 'papers_a1');

        $this->itemPapersExtension(self::EDITOR)->applyToItem($queryBuilder, $this->createMock(QueryNameGeneratorInterface::class), Section::class, ['sid' => 1], new Get());

        self::assertStringContainsString('LEFT JOIN o.papers papers_a1 WITH ' . self::ASSIGNED_OR_PUBLISHED, $queryBuilder->getDQL());
        // opened even without paper; another alias than the one of the join, in the same query
        self::assertStringContainsString('WHERE (o.sid IN(SELECT openedAss.itemid', $queryBuilder->getDQL());
        self::assertStringEndsWith('OR papers_a1.docid IS NOT NULL', $queryBuilder->getDQL());
    }

    public function testAMemberReadsASectionWithItsPublishedPapersOnly(): void
    {
        $queryBuilder = $this->queryBuilder()->leftJoin('o.papers', 'papers_a1');

        $this->itemPapersExtension(self::MEMBER)->applyToItem($queryBuilder, $this->createMock(QueryNameGeneratorInterface::class), Section::class, ['sid' => 1], new Get());

        self::assertStringEndsWith('LEFT JOIN o.papers papers_a1 WITH ' . self::PUBLISHED_ONLY . ' WHERE papers_a1.docid IS NOT NULL', $queryBuilder->getDQL());
    }

    /**
     * Without the join, the papers would be loaded lazily, all of them: the request fails instead.
     */
    public function testASectionWithoutJoinedPapersIsRefused(): void
    {
        $this->expectException(\LogicException::class);

        $this->itemPapersExtension(self::MEMBER)->applyToItem($this->queryBuilder(), $this->createMock(QueryNameGeneratorInterface::class), Section::class, ['sid' => 1], new Get());
    }

    /**
     * @param list<string> $roles
     */
    private function itemPapersExtension(array $roles): SectionItemPapersExtension
    {
        $user = new User();
        $user->setUid(self::EDITOR_UID);
        $user->setCurrentJournalID(self::TOKEN_JOURNAL);

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        return new SectionItemPapersExtension($security);
    }

    /**
     * @param class-string $resourceClass
     * @param array<string, mixed> $filters
     */
    private function itemQuery(string $resourceClass, array $filters, ?QueryBuilder $queryBuilder = null): QueryBuilder
    {
        $queryBuilder ??= $this->queryBuilder();

        $this->extension(self::MEMBER)->applyToItem(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            $resourceClass,
            ['sid' => 1],
            new Get(),
            ['filters' => $filters]
        );

        return $queryBuilder;
    }

    /**
     * As a volume (VolumeStateProvider) and as in Episciences (SectionsManager::find($sid, RVID)), a section only
     * opens in the requested journal: a section of another journal is not found.
     */
    public function testASectionOpensInTheRequestedJournalOnly(): void
    {
        $queryBuilder = $this->itemQuery(Section::class, ['rvcode' => 'dev']);

        self::assertStringContainsString(self::REQUESTED_JOURNAL_CONDITION, $queryBuilder->getDQL());
        self::assertSame(self::REQUESTED_JOURNAL, $queryBuilder->getParameter('rvId')?->getValue());
    }

    public function testASectionOfAnUnknownJournalIsNotFound(): void
    {
        $repository = $this->createMock(ReviewRepository::class);
        $repository->method('getJournalByIdentifier')->willReturn(null);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(Review::class)->willReturn($repository);

        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('Oops! not found Journal unknown');

        $this->itemQuery(Section::class, ['rvcode' => 'unknown'], new QueryBuilder($entityManager)->select('o')->from(Section::class, 'o'));
    }

    public function testASectionOpensInEveryJournalWithoutRequestedJournal(): void
    {
        foreach ([[], ['rvcode' => '']] as $filters) {
            $queryBuilder = $this->itemQuery(Section::class, $filters);

            self::assertStringNotContainsString(self::REQUESTED_JOURNAL_CONDITION, $queryBuilder->getDQL());
            self::assertNull($queryBuilder->getParameter('rvId'));
        }
    }

    /**
     * The requested journal only applies to the section and paper items: the other items keep ignoring it.
     */
    public function testTheOtherItemsIgnoreTheRequestedJournal(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('getRepository');
        $entityManager->method('getExpressionBuilder')->willReturn(new Expr());

        $queryBuilder = $this->itemQuery(News::class, ['rvcode' => 'dev'], new QueryBuilder($entityManager)->select('o')->from(News::class, 'o'));

        self::assertNull($queryBuilder->getParameter('rvId'));
    }

    public function testEpiAdminOnlyReadsEverySectionOfTheJournalOfTheToken(): void
    {
        $queryBuilder = $this->collectionQuery(self::EPIADMIN);
        $dql = $queryBuilder->getDQL();

        self::assertStringContainsString(self::MANAGED_OR_PUBLISHED, $dql);
        self::assertSame(self::TOKEN_JOURNAL, $queryBuilder->getParameter('managedRvId')?->getValue());
        self::assertStringContainsString(self::REQUESTED_JOURNAL_CONDITION, $dql);
    }
}
