<?php

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use App\AppConstants;
use App\Entity\News;
use App\Entity\Page;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\ReviewSetting;
use App\Entity\Section;
use App\Entity\User;
use App\Entity\UserAssignment;
use App\Entity\UserRoles;
use App\Exception\ResourceNotFoundException;
use App\Repository\ReviewRepository;
use App\Security\ManagedJournals;
use App\Traits\QueryTrait;
use Doctrine\ORM\Query\Expr\Andx;
use Doctrine\ORM\Query\Expr\Func;
use Doctrine\ORM\Query\Expr\Orx;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Restricts the items and collections to what the current user may read (public access when offline or
 * without journal, access by role in the journal of the token), then applies the query filters of the resource.
 */
class AppQueryItemCollectionExtension implements QueryItemExtensionInterface, QueryCollectionExtensionInterface
{
    use QueryTrait;

    /** Roles reading only the papers they are assigned to (unless they are editorial staff of every paper) */
    private const array ASSIGNED_ROLES = ['ROLE_EDITOR', 'ROLE_COPYEDITOR', 'ROLE_GUEST_EDITOR', 'ROLE_REVIEWER'];

    /**
     * Alias of the papers of the sections, joined by the eager loading of API Platform (EagerLoadingExtension, after
     * this extension): a condition on it also restricts the papers loaded with the sections.
     */
    public const string EAGER_PAPERS_ALIAS = 'papers_a1';

    public function __construct(private Security $security)
    {
    }

    /**
     * @throws ResourceNotFoundException
     */
    public function applyToCollection(
        QueryBuilder                $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string                      $resourceClass,
        ?Operation                  $operation = null,
        array                       $context = []
    ): void
    {
        $context[AppConstants::IS_APP_COLLECTION] = true;

        $this->addWhere($queryBuilder, $resourceClass, $this->withRequestedJournal($queryBuilder, $context));
    }

    /**
     * @throws ResourceNotFoundException
     */
    public function applyToItem(
        QueryBuilder                $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string                      $resourceClass,
        array                       $identifiers,
        ?Operation                  $operation = null,
        array                       $context = []
    ): void
    {
        $context[AppConstants::IS_APP_ITEM] = true;

        // A section or a paper opens in the requested journal only (rvcode), as a volume (VolumeStateProvider) and
        // as in Episciences (SectionsManager::find($sid, RVID), PaperController::viewAction() compares the journal
        // of the paper with RVID). Without rvcode they open in every journal: their identifiers are unique across
        // the journals. The other items ignore rvcode.
        if ($resourceClass === Section::class || $resourceClass === Paper::class) {
            $context = $this->withRequestedJournal($queryBuilder, $context);
        }

        $this->addWhere($queryBuilder, $resourceClass, $context);
    }

    /**
     * Resolves the requested journal (rvcode) into its identifier (filters.rvid), applied by andWhereRequestedJournal().
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     * @throws ResourceNotFoundException when the journal does not exist
     */
    private function withRequestedJournal(QueryBuilder $queryBuilder, array $context): array
    {
        $rvCode = $context['filters']['rvcode'] ?? null;

        // A falsy code ("0" included) means "no requested journal", as in Episciences (defineJournalConstants() in
        // public/const.php tests !$rvCode): the journal 0 stands for the portal, not for a journal to scope to.
        if (!$rvCode) {
            return $context;
        }

        $reviewRepository = $queryBuilder->getEntityManager()->getRepository(Review::class);
        $journal = $reviewRepository instanceof ReviewRepository ? $reviewRepository->getJournalByIdentifier($rvCode) : null;

        if (!$journal) {
            throw new ResourceNotFoundException(sprintf('Oops! not found Journal %s', $rvCode));
        }

        $context['filters']['rvid'] = $journal->getRvid();

        return $context;
    }

    /** @param array<string, mixed> $context */
    private function addWhere(QueryBuilder $queryBuilder, string $resourceClass, array $context): void
    {
        $alias = $queryBuilder->getRootAliases()[0];

        /** @var User|null $currentUser */
        $currentUser = $this->security->getUser();

        if ($currentUser?->getCurrentJournalID()) {
            $this->privateAccessProcess($queryBuilder, $alias, $resourceClass, $currentUser, $context);
        } else {
            $this->publicAccessProcess($queryBuilder, $alias, $resourceClass, $context);
        }

        $this->applyResourceFilters($queryBuilder, $alias, $resourceClass, $context);
    }

    /**
     * Restrictions and filters of a resource, whatever the user.
     *
     * @param array<string, mixed> $context
     */
    private function applyResourceFilters(QueryBuilder $queryBuilder, string $alias, string $resourceClass, array $context): void
    {
        if ($resourceClass === Review::class) {
            $queryBuilder
                ->andWhere("$alias.rvid!= :portal")
                ->setParameter('portal', Review::PORTAL_ID)
                ->andWhere("$alias.status!= :status")
                ->setParameter('status', Review::STATUS_DISABLED);

            return;
        }

        if ($resourceClass === News::class && isset($context['filters'][AppConstants::YEAR_PARAM])) {
            $years = $this->processYears($context['filters'][AppConstants::YEAR_PARAM]);
            $this->processOrExpression($queryBuilder, $alias, $years, $resourceClass);
        }

        if ($resourceClass === Page::class) {
            // `visibility_set` (MySQL SET) of Episciences: public only when it is exactly "public"
            $queryBuilder
                ->andWhere("$alias.visibility = :publicVisibility")
                ->setParameter('publicVisibility', Page::VISIBILITY_PUBLIC);

            return;
        }

        if ($resourceClass === News::class) {
            // `visibility_enum` (MySQL ENUM) of Episciences: public only when it is exactly "public"
            $queryBuilder
                ->andWhere("$alias.visibility = :publicVisibility")
                ->setParameter('publicVisibility', News::VISIBILITY_PUBLIC);

            return;
        }

        if ($resourceClass === Paper::class) {
            // empty values are ignored, as by the counts of the facets (hydra:range)
            $types = $this->scalarValues($context['filters']['type'] ?? []);
            $this->andOrExp($queryBuilder, sprintf("JSON_EXTRACT(%s.type, '$.title')", $alias), $types);
        }
    }

    /**
     * Access of the anonymous users and of the users connected without journal: the published papers,
     * and the sections holding them. The volumes are read by VolumeStateProvider, without these extensions.
     *
     * @param array<string, mixed> $context
     */
    private function publicAccessProcess(QueryBuilder $queryBuilder, string $alias, string $resourceClass, array $context): void
    {
        if ($resourceClass === Paper::class) {
            /** @var HttpOperation|null $operation */
            $operation = $context['operation'] ?? null;
            $isPapersList = $operation?->getName() === Paper::COLLECTION_NAME && $this->isCollection($context);

            if ($isPapersList && $this->isOnlyAccepted($context)) {
                $this->andWhereAcceptedOnly($queryBuilder, $alias);
            } else {
                // an accepted paper can be read, but is only listed with only_accepted
                $this->andWherePublished($queryBuilder, "$alias.status", $resourceClass, $this->isItem($context));
                $this->andWherePublicationYears($queryBuilder, $alias, $context);
            }
        } elseif ($resourceClass === Section::class) {
            $this->sectionAccess($queryBuilder, $alias, $context);

            return;
        } else {
            return;
        }

        $this->andWhereRequestedJournal($queryBuilder, $alias, $context);
    }

    /**
     * Access of the users connected to a journal (the journal of the token).
     *
     * @param array<string, mixed> $context
     */
    private function privateAccessProcess(
        QueryBuilder $queryBuilder,
        string       $alias,
        string       $resourceClass,
        User         $currentUser,
        array        $context
    ): void
    {
        if ($resourceClass === User::class) {
            // @see operation security allowed only for ROLE_SECRETARY
            $queryBuilder
                ->join(UserRoles::class, 'ur', 'ON', "$alias.uid = ur.uid")
                ->andWhere("ur.roleid!= :epiAdminRole")->setParameter('epiAdminRole', User::ROLE_ROOT)
                ->andWhere("$alias.uid!= :systemUid")->setParameter('systemUid', User::EPISCIENCES_UID)
                ->andWhere("ur.rvid= :userVid")->setParameter('userVid', $currentUser->getCurrentJournalID());
        } elseif ($resourceClass === Paper::class) {
            $this->privatePaperAccess($queryBuilder, $alias, $currentUser, $context);
        } elseif ($resourceClass === Section::class) {
            $this->sectionAccess($queryBuilder, $alias, $context);
        }
    }

    /**
     * Sections read by any user (offline or connected), as in Episciences (gpl):
     * - a list holds the sections with at least one paper the user may read (BrowseController::sectionAction()
     *   lists the sections with papers), each with these papers only;
     * - an item opens the same sections, and the empty ones for the users who manage them: see
     *   SectionItemPapersExtension, which sets both conditions once the papers are joined.
     * The volumes follow the same rules in VolumeStateProvider (VolumeRepository), read without these extensions.
     *
     * @param array<string, mixed> $context
     */
    private function sectionAccess(QueryBuilder $queryBuilder, string $alias, array $context): void
    {
        if (!$this->isItem($context)) {
            // the condition on the joined papers leaves out the sections without a readable paper, and restricts the
            // papers loaded with the others
            $queryBuilder->andWhere(self::sectionPapersCondition($this->security, $queryBuilder, $alias));
        }

        $this->andWhereRequestedJournal($queryBuilder, $alias, $context);
    }

    /**
     * Condition on the papers of the sections (alias EAGER_PAPERS_ALIAS) that the current user may read, as in
     * Episciences (gpl): the published papers for everyone; all the papers of every section of the journal of the
     * token for the secretaries (and the roles above, EPI administrators included); all the papers of the sections
     * they are assigned to as editor for the editors. The roles only apply to the journal of the token: the sections
     * of the other journals are read as in offline mode.
     *
     * Used as a WHERE condition for the lists (sectionAccess()) and as a join condition for the items
     * (SectionItemPapersExtension); sets its parameters on the query.
     */
    public static function sectionPapersCondition(Security $security, QueryBuilder $queryBuilder, string $alias): Orx|string
    {
        $papers = self::EAGER_PAPERS_ALIAS;
        $published = "$papers.status = :published";
        $queryBuilder->setParameter('published', Paper::STATUS_PUBLISHED);

        $currentUser = $security->getUser();

        // offline, or connected without journal: no role applies
        if (!$currentUser instanceof User || !$currentUser->getCurrentJournalID()) {
            return $published;
        }

        $managedSections = self::managedSectionsCondition($security, $queryBuilder, $alias, 'editorAss');

        // the other roles (copy editors, reviewers, authors...) read the sections as in offline mode
        return $managedSections === null ? $published : $queryBuilder->expr()->orX($managedSections, $published);
    }

    /**
     * Condition on the sections whose papers are all read by the current user, published or not: those of the journal
     * of the token for the secretaries (and the roles above), those they are currently assigned to as editor for the
     * editors. Null when the user has no such role. Sets its parameters on the query.
     *
     * @param string $assignmentAlias alias of the assignments, unique in the query
     */
    public static function managedSectionsCondition(Security $security, QueryBuilder $queryBuilder, string $alias, string $assignmentAlias): Func|string|null
    {
        $managedJournal = ManagedJournals::managedJournal($security);

        if ($managedJournal !== null) {
            $queryBuilder->setParameter('managedRvId', $managedJournal);

            return "$alias.rvid = :managedRvId";
        }

        $editor = ManagedJournals::assignableEditor($security);

        if (!$editor instanceof User) {
            return null;
        }

        ManagedJournals::setAssignedItemsParameters($queryBuilder, UserAssignment::ITEM_SECTION, $editor);

        return $queryBuilder->expr()->in("$alias.sid", ManagedJournals::assignedItemsQuery($queryBuilder->getEntityManager(), $assignmentAlias)->getDQL());
    }

    /**
     * Papers read by a connected user, according to the `scope` of the list (an item is always read with scope=all).
     * With scope=workspace, the papers are restricted to the journal of the token: a journal other than this one
     * returns no paper; with scope=all, it returns the public papers of this journal.
     *
     * @param array<string, mixed> $context
     */
    private function privatePaperAccess(QueryBuilder $queryBuilder, string $alias, User $currentUser, array $context): void
    {
        $isItem = $this->isItem($context);
        $isOnlyAccepted = $this->isOnlyAccepted($context);
        $scope = $isItem ? Paper::SCOPE_ALL : $this->paperScope($context);

        if ($scope === Paper::SCOPE_PUBLIC) { // the papers listed in offline mode
            $this->publicAccessProcess($queryBuilder, $alias, Paper::class, $context);

            return;
        }

        if ($isOnlyAccepted) {
            $this->andWhereAcceptedOnly($queryBuilder, $alias);
        }

        $access = $this->paperAccessCondition($queryBuilder, $alias, $currentUser);

        if ($scope === Paper::SCOPE_ALL) {
            // The papers open to everyone (as isRestrictedAccess in the gpl), whatever the journal of
            // the token, and those opened by the role; the confidential fields stay protected by the voter.
            $queryBuilder
                ->andWhere($queryBuilder->expr()->orX("$alias.status IN (:publicStatuses)", $access))
                ->setParameter('publicStatuses', $this->publicPaperStatuses($isItem, $isOnlyAccepted));

            if (!$isItem) {
                $queryBuilder
                    ->orderBy("$alias.publicationDate", \SortDirection::Descending)
                    ->addOrderBy("$alias.when", \SortDirection::Descending);
            }
        } else {
            $queryBuilder->andWhere($access);
        }

        if (!$isItem) {
            // No list of the gpl holds the deleted or removed papers for the staff, the editors or the authors
            // (Episciences_Paper::NOT_LISTED_STATUS): the users who manage them read them one by one. The obsolete
            // versions stay listed, unlike in the gpl: ?paperid= is the way to get the versions of a paper.
            $queryBuilder
                ->andWhere("$alias.status NOT IN (:closedStatuses)")
                ->setParameter('closedStatuses', [Paper::STATUS_DELETED, Paper::STATUS_REMOVED]);
        }

        if ($isOnlyAccepted && !$isItem) {
            // the accepted papers sorted as in offline mode (andWhereAcceptedOnly), whatever the role and the scope
            $queryBuilder->orderBy("$alias.modificationDate", \SortDirection::Descending);
        }

        $requestedRvId = $context['filters']['rvid'] ?? null;

        if ($requestedRvId) {
            $queryBuilder->andWhere("$alias.rvid = :requestedRvId")->setParameter('requestedRvId', $requestedRvId);
        }

        $this->andWherePublicationYears($queryBuilder, $alias, $context);
    }

    /**
     * Statuses of the papers open to everyone, as in offline mode (publicAccessProcess): a published
     * or accepted paper can be read; the list holds the published papers, or the accepted ones only
     * with only_accepted.
     *
     * @return list<int>
     */
    private function publicPaperStatuses(bool $isItem, bool $isOnlyAccepted): array
    {
        if ($isItem) {
            return [...Paper::STATUS_ACCEPTED, Paper::STATUS_PUBLISHED];
        }

        return $isOnlyAccepted ? Paper::STATUS_ACCEPTED : [Paper::STATUS_PUBLISHED];
    }

    /**
     * Scope of the papers listed to a connected user (`scope` query parameter, validated by its schema):
     * the papers opened by their role by default.
     *
     * @param array<string, mixed> $context
     */
    private function paperScope(array $context): string
    {
        $scope = $context['filters'][Paper::SCOPE_PARAM] ?? null;

        return is_string($scope) && in_array($scope, Paper::SCOPES, true) ? $scope : Paper::SCOPE_WORKSPACE;
    }

    /**
     * Papers of the journal of the token that the role of the connected user opens to them: every paper
     * for the secretaries (and the roles above) and the editors (copy editors) who are not encapsulated,
     * the assigned papers for the other editorial roles and the reviewers, and, for everyone, the papers
     * they submitted or co-authored (as isRestrictedAccess in the gpl).
     */
    private function paperAccessCondition(QueryBuilder $queryBuilder, string $alias, User $currentUser): Andx
    {
        $expr = $queryBuilder->expr();
        $access = $expr->andX("$alias.rvid = :rvId");
        $queryBuilder->setParameter('rvId', $currentUser->getCurrentJournalID());

        if ($this->security->isGranted('ROLE_SECRETARY') || $this->isEditorialStaffOfEveryPaper($queryBuilder, $currentUser)) {
            $queryBuilder->orderBy("$alias.when", \SortDirection::Descending);

            return $access;
        }

        if (!array_any(self::ASSIGNED_ROLES, fn(string $role): bool => $this->security->isGranted($role))) {
            return $access->add($this->ownPaperCondition($queryBuilder, $alias, $currentUser));
        }

        // Parameters of the assignment subqueries
        $queryBuilder
            ->setParameter('type', UserAssignment::ITEM_PAPER)
            ->setParameter('to', $currentUser->getUid())
            ->setParameter('activeAssignment', UserAssignment::STATUS_ACTIVE)
            ->setParameter('managingRoles', [UserAssignment::ROLE_EDITOR, UserAssignment::ROLE_COPY_EDITOR])
            ->orderBy("$alias.when", \SortDirection::Descending);

        return $access->add($expr->orX(
            // their own papers, as for the other users (also sets :closedStatuses)
            $this->ownPaperCondition($queryBuilder, $alias, $currentUser),
            // a deleted or removed paper is only shown by its administration page, to its editors and copy editors
            $expr->andX(
                "$alias.status NOT IN (:closedStatuses)",
                $expr->in("$alias.docid", $this->currentAssignmentDql($queryBuilder, 'uAss'))
            ),
            $expr->in("$alias.docid", $this->currentAssignmentDql($queryBuilder, 'eAss', true)),
            $expr->in("$alias.paperid", $this->latestVersionsAssignedDql($queryBuilder))
        ));
    }

    /**
     * Papers of the author, whatever their other roles: submitted by them, or of which they are a
     * co-author, except the deleted or removed ones (isRestrictedAccess and paper/view in the gpl).
     */
    private function ownPaperCondition(QueryBuilder $queryBuilder, string $alias, User $currentUser): Andx
    {
        $expr = $queryBuilder->expr();

        $coAuthorAssignment = $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select('coAuthorAss.id')
            ->from(UserAssignment::class, 'coAuthorAss')
            ->where("coAuthorAss.itemid = $alias.docid")
            ->andWhere('coAuthorAss.item = :coAuthorItem')
            ->andWhere('coAuthorAss.roleid = :coAuthorRole')
            ->andWhere('coAuthorAss.uid = :currentUser');

        $queryBuilder
            ->setParameter('currentUser', $currentUser->getUid())
            ->setParameter('coAuthorItem', UserAssignment::ITEM_PAPER)
            ->setParameter('coAuthorRole', UserAssignment::ROLE_CO_AUTHOR)
            ->setParameter('closedStatuses', [Paper::STATUS_DELETED, Paper::STATUS_REMOVED]);

        return $expr->andX(
            $expr->orX(
                "$alias.user= :currentUser",
                $expr->exists($coAuthorAssignment->getDQL())
            ),
            // the page of a deleted or removed paper is closed to its author (paper/view in the gpl)
            "$alias.status NOT IN (:closedStatuses)"
        );
    }

    /**
     * DQL of the docids of the papers the connected user (:to) is currently assigned to: their latest
     * assignment in a role is active (as Episciences_PapersManager::getEditors() and getReviewers() in
     * the gpl), restricted to the editors and copy editors (:managingRoles) when asked. Computed once
     * from the assignments of the user rather than for every paper of the journal.
     */
    private function currentAssignmentDql(QueryBuilder $queryBuilder, string $assignmentAlias, bool $editorsOnly = false): string
    {
        $expr = $queryBuilder->expr();

        $assignment = $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select("$assignmentAlias.itemid")
            ->from(UserAssignment::class, $assignmentAlias)
            ->where("$assignmentAlias.item = :type")
            ->andWhere("$assignmentAlias.uid = :to")
            // a temporary user has an id of another table than the uid of the users
            ->andWhere("$assignmentAlias.tmpUser = false")
            ->andWhere("$assignmentAlias.status = :activeAssignment")
            ->andWhere($expr->not($expr->exists($this->laterAssignmentDql($queryBuilder, $assignmentAlias))));

        if ($editorsOnly) {
            $assignment->andWhere("$assignmentAlias.roleid IN (:managingRoles)");
        }

        return $assignment->getDQL();
    }

    /**
     * DQL of the paperids of the latest versions the connected user (:to) is currently assigned to as editor
     * or copy editor, which open them the previous versions of these papers (Episciences_Paper::isAssignedEditorOrCopyEditor
     * in the gpl). Computed once from the assignments of the user rather than for every paper of the journal.
     */
    private function latestVersionsAssignedDql(QueryBuilder $queryBuilder): string
    {
        $expr = $queryBuilder->expr();

        $newerVersion = $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select('newerVersion.docid')
            ->from(Paper::class, 'newerVersion')
            ->where('newerVersion.paperid = latestVersion.paperid')
            // the latest docid for the same date, as PapersRepository::findLatestVersion() of the voter
            ->andWhere('newerVersion.when > latestVersion.when OR (newerVersion.when = latestVersion.when AND newerVersion.docid > latestVersion.docid)');

        return $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select('latestVersion.paperid')
            ->from(UserAssignment::class, 'vAss')
            ->join(Paper::class, 'latestVersion', 'WITH', 'latestVersion.docid = vAss.itemid')
            ->where('vAss.item = :type')
            ->andWhere('vAss.uid = :to')
            // a temporary user has an id of another table than the uid of the users
            ->andWhere('vAss.tmpUser = false')
            ->andWhere('vAss.status = :activeAssignment')
            ->andWhere('vAss.roleid IN (:managingRoles)')
            ->andWhere($expr->not($expr->exists($this->laterAssignmentDql($queryBuilder, 'vAss'))))
            ->andWhere($expr->not($expr->exists($newerVersion->getDQL())))
            ->getDQL();
    }

    /**
     * DQL of the assignments of the same user, paper and role made after the given one (the latest id
     * first for the same date, as the row kept by the gpl): when there is none, the given assignment is
     * the latest one.
     */
    private function laterAssignmentDql(QueryBuilder $queryBuilder, string $assignmentAlias): string
    {
        $later = "later_$assignmentAlias";

        return $queryBuilder->getEntityManager()->createQueryBuilder()
            ->select("$later.id")
            ->from(UserAssignment::class, $later)
            ->where("$later.itemid = $assignmentAlias.itemid")
            ->andWhere("$later.item = $assignmentAlias.item")
            ->andWhere("$later.uid = $assignmentAlias.uid")
            ->andWhere("$later.tmpUser = false")
            ->andWhere("$later.roleid = $assignmentAlias.roleid")
            ->andWhere("$later.when > $assignmentAlias.when OR ($later.when = $assignmentAlias.when AND $later.id > $assignmentAlias.id)")
            ->getDQL();
    }

    /**
     * Whether the editor (copy editor) reads every paper of the journal of the token, assigned or not:
     * when the journal does not restrict them to their assigned papers (see Review::isEncapsulated()).
     */
    private function isEditorialStaffOfEveryPaper(QueryBuilder $queryBuilder, User $currentUser): bool
    {
        $isEditor = $this->security->isGranted('ROLE_EDITOR');
        $isCopyEditor = $this->security->isGranted('ROLE_COPYEDITOR');

        if (!$isEditor && !$isCopyEditor) {
            return false;
        }

        /** @var Review|null $journal */
        $journal = $queryBuilder->getEntityManager()->getRepository(Review::class)->findOneBy(['rvid' => $currentUser->getCurrentJournalID()]);

        return
            ($isEditor && $journal instanceof Review && !$journal->isEncapsulated(ReviewSetting::ENCAPSULATE_EDITORS)) ||
            ($isCopyEditor && $journal instanceof Review && !$journal->isEncapsulated(ReviewSetting::ENCAPSULATE_COPY_EDITORS));
    }

    /**
     * Published papers (volumes, sections holding them), sorted by publication date for the papers;
     * the accepted papers too when $withAccepted.
     */
    private function andWherePublished(QueryBuilder $queryBuilder, string $statusField, string $resourceClass, bool $withAccepted = false): void
    {
        $alias = $queryBuilder->getRootAliases()[0];

        // A paper read by its paperid, or by a version the user may not read, is replaced by its published version
        // in PaperItemProvider, in both modes: no condition on the paperid here.

        if ($withAccepted) {
            $this->andOrExp($queryBuilder, $statusField, [...Paper::STATUS_ACCEPTED, Paper::STATUS_PUBLISHED]);

            return;
        }

        $queryBuilder->andWhere("$statusField= :published")->setParameter('published', Paper::STATUS_PUBLISHED);

        if ($resourceClass === Paper::class) {
            $queryBuilder->addOrderBy("$alias.publicationDate", \SortDirection::Descending);
        }
    }

    private function andWhereAcceptedOnly(QueryBuilder $queryBuilder, string $alias): void
    {
        $this->andOrExp($queryBuilder, "$alias.status", Paper::STATUS_ACCEPTED);
        $queryBuilder->addOrderBy("$alias.modificationDate", \SortDirection::Descending);
    }

    /**
     * `year` filter of the papers, on their publication date.
     *
     * @param array<string, mixed> $context
     */
    private function andWherePublicationYears(QueryBuilder $queryBuilder, string $alias, array $context): void
    {
        if (isset($context['filters'][AppConstants::YEAR_PARAM])) {
            $years = $this->processYears($context['filters'][AppConstants::YEAR_PARAM]);
            $this->andOrExp($queryBuilder, "YEAR($alias.publicationDate)", $years);
        }
    }

    /**
     * `rvcode` filter, resolved into a journal id by applyToCollection().
     *
     * @param array<string, mixed> $context
     */
    private function andWhereRequestedJournal(QueryBuilder $queryBuilder, string $alias, array $context): void
    {
        $rvId = $context['filters']['rvid'] ?? null;

        if ($rvId) {
            $queryBuilder->andWhere("$alias.rvid = :rvId")->setParameter('rvId', $rvId);
        }
    }

    /** @param array<string, mixed> $context */
    private function isItem(array $context): bool
    {
        return filter_var($context[AppConstants::IS_APP_ITEM] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<string, mixed> $context */
    private function isCollection(array $context): bool
    {
        return filter_var($context[AppConstants::IS_APP_COLLECTION] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<string, mixed> $context */
    private function isOnlyAccepted(array $context): bool
    {
        return filter_var($context['filters']['only_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
