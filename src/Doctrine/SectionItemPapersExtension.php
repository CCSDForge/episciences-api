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
 * GET /api/sections/{sid}: as in Episciences (SectionController::viewAction()), every section opens, even without a
 * paper the user may read, with the papers the user may read only.
 *
 * The papers are fetch-joined by the eager loading of API Platform (EagerLoadingExtension, priority -8 for the
 * items), after AppQueryItemCollectionExtension: a WHERE condition on them would leave out the section itself (404)
 * when none matches. This extension, applied after the eager loading, moves the condition into the join instead
 * (LEFT JOIN ... WITH): the section is always found, and only the readable papers are loaded with it.
 *
 * The lists keep the WHERE condition (AppQueryItemCollectionExtension::sectionAccess()): as in Episciences, they only
 * hold the sections with a readable paper.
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
    }
}
