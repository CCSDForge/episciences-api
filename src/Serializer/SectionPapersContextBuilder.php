<?php

declare(strict_types=1);

namespace App\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Entity\Section;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * GET /api/sections/{sid}?papers=false and GET /api/sections?papers=false: the papers of the sections are not
 * serialized. They are still read: the sections without published paper are not listed, and
 * totalPublishedArticles counts them. Without the parameter (or with papers=true), the response is unchanged.
 *
 * The value of the parameter is validated by its QueryParameter (Section): a value other than a boolean is a 422.
 */
final readonly class SectionPapersContextBuilder implements SerializerContextBuilderInterface
{
    public function __construct(private SerializerContextBuilderInterface $decorated)
    {
    }

    public function createFromRequest(Request $request, bool $normalization, ?array $extractedAttributes = null): array
    {
        $context = $this->decorated->createFromRequest($request, $normalization, $extractedAttributes);

        if ($normalization && ($context['resource_class'] ?? null) === Section::class && self::isPapersExcluded($request)) {
            $context[AbstractNormalizer::IGNORED_ATTRIBUTES] = array_values(array_unique([
                ...(array)($context[AbstractNormalizer::IGNORED_ATTRIBUTES] ?? []),
                Section::PAPERS_PARAM,
            ]));
        }

        return $context;
    }

    private static function isPapersExcluded(Request $request): bool
    {
        // read from all(): get() fails on a list, which is rejected by the validation of the parameter
        $value = $request->query->all()[Section::PAPERS_PARAM] ?? null;

        return is_string($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === false;
    }
}
