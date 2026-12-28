<?php

declare(strict_types=1);

namespace App\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Paper;
use App\Repository\PapersRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * GET /api/papers/{docid}: the requested version of the paper when the user may read it, else its published version,
 * as Episciences redirects to it (DefaultController::redirectFromUnpublishedVersion() in the gpl), whoever the user:
 * e.g. an obsolete version, or a version under review read without the right role, leads to the published one.
 *
 * A paper without published version leads to its latest accepted version: the accepted papers are public in the API,
 * which lists them (only_accepted) with their paperid.
 *
 * The identifier may also be a paperid (the docid of the first version of the paper), as documented.
 *
 * Both readings go through the Doctrine item provider, and so through the access restrictions of
 * AppQueryItemCollectionExtension: the other version is only returned if the user may read it.
 *
 * @implements ProviderInterface<Paper>
 */
final readonly class PaperItemProvider implements ProviderInterface
{
    /**
     * @param ProviderInterface<Paper> $itemProvider
     */
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.item_provider')]
        private ProviderInterface $itemProvider,
        private PapersRepository $papersRepository,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?object
    {
        $paper = $this->itemProvider->provide($operation, $uriVariables, $context);

        if ($paper !== null) {
            return $paper;
        }

        $requested = filter_var($uriVariables['docid'] ?? null, FILTER_VALIDATE_INT);

        if ($requested === false) {
            return null;
        }

        $publicDocId = $this->papersRepository->findPublishedDocId($requested)
            ?? $this->papersRepository->findLatestAcceptedDocId($requested);

        // no public version, or the requested one itself (read again would give the same answer): not found
        if ($publicDocId === null || $publicDocId === $requested) {
            return null;
        }

        return $this->itemProvider->provide($operation, ['docid' => $publicDocId] + $uriVariables, $context);
    }
}
