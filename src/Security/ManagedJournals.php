<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Entity\UserAssignment;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Journal, volumes and sections managed by the connected user, as in Episciences (gpl). The roles of a token
 * are those of its journal (currentJournalID), the EPI administrators included: they never apply to the other
 * journals, which are read as in offline mode.
 *
 * - The secretaries (and the roles above: administrators, chief editors, EPI administrators) manage every
 *   volume and section of their journal (volume-* and section-* resources of the gpl).
 * - The editors (guest editors, editors) only read the papers of the volumes and sections they are assigned
 *   to as editor.
 */
final class ManagedJournals
{
    /** Role managing every volume and section of the journal */
    public const string MANAGING_ROLE = 'ROLE_SECRETARY';

    /** Roles that may be assigned to a volume or a section as editor (guest editor, editor, chief editor in the gpl) */
    public const string ASSIGNABLE_EDITOR_ROLE = 'ROLE_GUEST_EDITOR';

    /**
     * Journal managed with the role: the journal of the token when its user holds the role there, null otherwise.
     */
    public static function managedJournal(Security $security, string $role = self::MANAGING_ROLE): ?int
    {
        $user = $security->getUser();

        if (!$user instanceof User || !$security->isGranted($role)) {
            return null;
        }

        return $user->getCurrentJournalID();
    }

    /**
     * Whether the journal is the one returned by managedJournal().
     */
    public static function isManaged(?int $managedJournal, ?int $rvId): bool
    {
        return $managedJournal !== null && $managedJournal === $rvId;
    }

    /**
     * The connected user when they may be assigned to volumes or sections as editor in the journal of the token.
     */
    public static function assignableEditor(Security $security): ?User
    {
        $user = $security->getUser();

        if (!$user instanceof User || $user->getCurrentJournalID() === null || !$security->isGranted(self::ASSIGNABLE_EDITOR_ROLE)) {
            return null;
        }

        return $user;
    }

    /**
     * Ids of the items (volumes or sections) of the journal of the editor to which they are currently assigned
     * as editor: their latest assignment (the highest id, as Episciences_Section::loadEditors() and
     * Episciences_Volume in the gpl) is active. The parameters are set by setAssignedItemsParameters().
     */
    public static function assignedItemsQuery(EntityManagerInterface $entityManager, string $alias): QueryBuilder
    {
        $later = "later_$alias";

        $laterAssignment = $entityManager->createQueryBuilder()
            ->select("$later.id")
            ->from(UserAssignment::class, $later)
            ->where("$later.item = $alias.item")
            ->andWhere("$later.itemid = $alias.itemid")
            ->andWhere("$later.uid = $alias.uid")
            ->andWhere("$later.tmpUser = false")
            ->andWhere("$later.roleid = $alias.roleid")
            ->andWhere("$later.id > $alias.id");

        $queryBuilder = $entityManager->createQueryBuilder();

        return $queryBuilder
            ->select("$alias.itemid")
            ->from(UserAssignment::class, $alias)
            ->where("$alias.item = :editorItem")
            ->andWhere("$alias.rvid = :editorRvId")
            ->andWhere("$alias.uid = :editorUid")
            // a temporary user has an id of another table than the uid of the users
            ->andWhere("$alias.tmpUser = false")
            ->andWhere("$alias.roleid = :editorRole")
            ->andWhere("$alias.status = :activeEditorAssignment")
            ->andWhere($queryBuilder->expr()->not($queryBuilder->expr()->exists($laterAssignment->getDQL())));
    }

    /**
     * Parameters of assignedItemsQuery(), on the query holding it.
     *
     * @param string $item UserAssignment::ITEM_VOLUME or UserAssignment::ITEM_SECTION
     */
    public static function setAssignedItemsParameters(QueryBuilder $queryBuilder, string $item, User $editor): QueryBuilder
    {
        return $queryBuilder
            ->setParameter('editorItem', $item)
            ->setParameter('editorRvId', $editor->getCurrentJournalID())
            ->setParameter('editorUid', $editor->getUid())
            ->setParameter('editorRole', UserAssignment::ROLE_EDITOR)
            ->setParameter('activeEditorAssignment', UserAssignment::STATUS_ACTIVE);
    }
}
