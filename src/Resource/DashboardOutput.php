<?php

declare(strict_types=1);

namespace App\Resource;

use ApiPlatform\Metadata\ApiProperty;
use App\OpenApi\OpenApiSchemas;

#[ApiProperty(property: 'value', description: self::VALUE_DESCRIPTION . ': the indicators of the dashboard', schema: [
    'type' => 'object',
    'properties' => [
        'nbImportedPublished' => ['type' => 'integer'],
        'nbSubmissions' => ['type' => 'integer'],
        'nbImported' => ['type' => 'integer'],
        'nbPublished' => ['type' => 'integer'],
        'nbRefused' => ['type' => 'integer'],
        'nbAccepted' => ['type' => 'integer'],
        'nbOtherStatus' => ['type' => 'integer'],
        'nbAcceptedNotYetPublished' => ['type' => 'integer'],
        'submissionAcceptanceTime' => OpenApiSchemas::STAT_DELAY,
        'submissionPublicationTime' => OpenApiSchemas::STAT_DELAY,
        'submissionAcceptanceTimeMedian' => OpenApiSchemas::STAT_DELAY,
        'submissionPublicationTimeMedian' => OpenApiSchemas::STAT_DELAY,
        'rates' => [
            'type' => 'object',
            'properties' => [
                'publication' => ['type' => ['number', 'null'], 'example' => 42.05],
                'acceptance' => ['type' => ['number', 'null'], 'example' => 43.72],
                'refusal' => ['type' => ['number', 'null'], 'example' => 56.28],
            ],
        ],
        'nbUsers' => ['type' => 'integer'],
        'papers' => [
            'type' => 'object',
            'description' => 'With `withPapers`: the papers counted by each figure: one DOCID by submission (the version it ends with) for the submissions, imported, accepted, refused and other ones; one DOCID by paper (its latest version) for the others',
            'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'integer']],
        ],
        'hiddenPapers' => [
            'type' => 'object',
            'description' => 'With `withPapers`: the number of papers of each figure not listed because of a conflict of interest',
            'additionalProperties' => ['type' => 'integer'],
        ],
    ],
])]
final class DashboardOutput extends AbstractStatResource
{}
