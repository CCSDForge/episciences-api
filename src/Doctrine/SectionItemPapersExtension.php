<?php

declare(strict_types=1);

namespace App\Doctrine;

use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use App\Entity\Section;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * GET /api/sections/{sid}: a section opens with the papers the user may read only, and is not found (404) when it
 * holds none, as it is then left out of the lists. Episciences has no setting to display the empty sections, unlike
 * the volumes (displayEmptyVolumes, see VolumeStateProvider). Its page of an empty section opens all the same
 * (SectionController::viewAction()): the API deliberately differs, so that the front-ends do not show empty pages.
 *
 * The users who manage the section (secretaries of its journal, editors assigned to it) always open it, even empty,
 * as it is in their lists.
 *
 * The papers are fetch-joined by the eager loading of API Platform (EagerLoadingExtension, priority -8 for the
 * items), after AppQueryItemCollectionExtension. This extension, applied after the eager loading, sets the condition
 * on the papers into the join (LEFT JOIN ... WITH), so that a managed section without paper is still found.
 */
#[AsTaggedItem(priority: -10)]
final readonly class SectionItemPapersExtension implements QueryItemExtensionInterface
{
    public function __construct(private Security $security)
    {
    }

    public function applyToItem(
        QueryBuilder $queryBuilder,
        QueryNameGeneratorInterface $queryNameGenerator,
        string $resourceClass,
        array $identifiers,
        ?Operation $operation = null,
        array $context = []
    ): void
    {
        if ($resourceClass !== Section::class) {
            return;
        }

        $rootAlias = $queryBuilder->getRootAliases()[0];
        $joinsByAlias = $queryBuilder->getDQLPart('join');
        $isPapersJoinFound = false;

        foreach ($joinsByAlias as $fromAlias => $joins) {
            foreach ($joins as $index => $join) {
                if (!$join instanceof Join || $join->getAlias() !== AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS) {
                    continue;
                }

                $condition = (string)AppQueryItemCollectionExtension::sectionPapersCondition($this->security, $queryBuilder, $rootAlias);

                // a condition already set on the join (none from the eager loading today) is kept
                if ($join->getCondition() !== null) {
                    $condition = sprintf('(%s) AND (%s)', $join->getCondition(), $condition);
                }

                $joinsByAlias[$fromAlias][$index] = new Join(
                    $join->getJoinType(),
                    $join->getJoin(),
                    $join->getAlias(),
                    Join::WITH,
                    $condition,
                    $join->getIndexBy()
                );

                $isPapersJoinFound = true;
            }
        }

        // Without the join, the papers would be loaded lazily, all of them, whatever the user: fail rather than return
        // unpublished papers (e.g. if the eager loading of API Platform no longer joins them, or under another alias)
        if (!$isPapersJoinFound) {
            throw new \LogicException(sprintf('The papers of the section are not joined as "%s": their access cannot be restricted.', AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS));
        }

        // the joins are rebuilt in the same order, the papers one with its condition
        $queryBuilder->resetDQLPart('join');

        foreach ($joinsByAlias as $fromAlias => $joins) {
            foreach ($joins as $join) {
                $queryBuilder->add('join', [$fromAlias => $join], true);
            }
        }

        // a section without readable paper is only found by the users who manage it
        $hasReadablePaper = AppQueryItemCollectionExtension::EAGER_PAPERS_ALIAS . '.docid IS NOT NULL';
        $managedSections = AppQueryItemCollectionExtension::managedSectionsCondition($this->security, $queryBuilder, $rootAlias, 'openedAss');

        $queryBuilder->andWhere($managedSections === null ? $hasReadablePaper : $queryBuilder->expr()->orX($managedSections, $hasReadablePaper));
    }
}
