<?php

declare(strict_types=1);

namespace App\Tests\Unit\Doctrine;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use App\Doctrine\AppQueryItemCollectionExtension;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\Section;
use App\Entity\User;
use App\Entity\UserAssignment;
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

    private const string PUBLISHED_ONLY = 'papers_a1.status= :published';
    private const string MANAGED_OR_PUBLISHED = 'o.rvid = :managedRvId OR papers_a1.status = :published';
    private const string REQUESTED_JOURNAL_CONDITION = 'o.rvid = :rvId';
    private const string PUBLISHED_OR_ASSIGNED = 'papers_a1.status = :published OR (o.sid IN(SELECT editorAss.itemid FROM App\\Entity\\UserAssignment editorAss';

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

        self::assertStringContainsString(self::PUBLISHED_OR_ASSIGNED, $dql);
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

    public function testSecretaryReadsASectionOfAnotherJournalAsInOfflineMode(): void
    {
        $queryBuilder = $this->queryBuilder();

        $this->extension(self::SECRETARY)->applyToItem(
            $queryBuilder,
            $this->createMock(QueryNameGeneratorInterface::class),
            Section::class,
            ['sid' => 1],
            new Get(),
        );

        self::assertStringContainsString(self::MANAGED_OR_PUBLISHED, $queryBuilder->getDQL());
        self::assertSame(self::TOKEN_JOURNAL, $queryBuilder->getParameter('managedRvId')?->getValue());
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
