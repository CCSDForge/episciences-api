<?php

declare(strict_types=1);

namespace App\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Entity\Paper;
use App\Service\PaperFullListing;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * With `full=true` (validated by PaperFullListingSubscriber), the papers of the list are also serialized with the
 * group of the item (`read:Paper`): they hold `document`, as GET /api/papers/{docid}. The properties restricted
 * by their own security (`papers_manage`) stay restricted.
 *
 * The context is also given to the Doctrine extensions: PaperCollectionPartialExtension then loads `document`.
 */
final readonly class PaperFullListingContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(private SerializerContextBuilderInterface $decorated)
    {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if (
            $normalization &&
            ($context['operation_name'] ?? null) === Paper::COLLECTION_NAME &&
            $request->attributes->get(PaperFullListing::REQUEST_ATTRIBUTE) === true
        ) {
            $context[AbstractNormalizer::GROUPS] = array_values(array_unique([
                ...(array)($context[AbstractNormalizer::GROUPS] ?? []),
                Paper::ITEM_NORMALIZATION_GROUPS,
            ]));
        }

        return $context;
    }
}
