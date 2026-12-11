<?php

declare(strict_types=1);

namespace App\OpenApi;

/**
 * Reusable JSON schema fragments for the properties whose PHP type (array) does not describe the serialized JSON.
 *
 * An associative PHP array is serialized as a JSON object, but as an empty JSON array when it is empty:
 * "type: [object, array]" with "maxItems: 0" accepts both.
 */
final class OpenApiSchemas
{
    /** Text indexed by language code, e.g. {"en": "...", "fr": "..."} */
    public const array TRANSLATED_TEXT = [
        'type' => ['object', 'array'],
        'additionalProperties' => ['type' => 'string'],
        'maxItems' => 0,
        'example' => ['en' => 'English text', 'fr' => 'Texte en français'],
    ];

    public const array NULLABLE_TRANSLATED_TEXT = ['type' => ['object', 'array', 'null']] + self::TRANSLATED_TEXT;

    /** JSON object with free-form content */
    public const array OBJECT = ['type' => ['object', 'array'], 'maxItems' => 0];

    public const array NULLABLE_OBJECT = ['type' => ['object', 'array', 'null'], 'maxItems' => 0];

    /**
     * Document of a paper: the JSON built by Episciences (gpl) and stored as is. Only its first levels are described,
     * the other keys are left open: the content is defined by Episciences and varies between the papers.
     */
    public const array PAPER_DOCUMENT = [
        'type' => 'object',
        'required' => ['database', 'journal'],
        'properties' => [
            'database' => [
                'type' => 'object',
                'description' => 'Data of the paper in Episciences',
                'properties' => [
                    'current' => [
                        'type' => 'object',
                        'description' => 'The requested version: status, dates, journal, volume, section, repository, files, identifiers, metrics...',
                    ],
                    'first_version_item_number' => ['type' => 'integer', 'description' => 'Document identifier (docid) of the first version'],
                    'latest_version_item_number' => ['type' => 'integer', 'description' => 'Document identifier (docid) of the latest version'],
                    'previous_versions' => [
                        'type' => ['array', 'null'],
                        'items' => ['type' => 'object'],
                        'description' => 'The previous versions, null without any',
                    ],
                ],
            ],
            'journal' => [
                'type' => 'object',
                'description' => 'Bibliographic metadata, close to the Crossref deposit',
                'properties' => [
                    'journal_metadata' => ['type' => 'object', 'description' => 'The journal: title, ISSN, language'],
                    'journal_issue' => ['type' => 'object', 'description' => 'The issue (volume, number, publication date); absent when the paper is in no volume'],
                    'journal_article' => ['type' => 'object', 'description' => 'The article: titles, contributors, abstract, keywords, dates, DOI, references...'],
                ],
            ],
        ],
    ];

    /**
     * Assignments of the users to a paper (editors, reviewers...), by uid: a JSON object, or an empty array
     * without assignment
     */
    public const array ASSIGNMENTS_BY_UID = [
        'type' => ['object', 'array'],
        'maxItems' => 0,
        'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'object']],
    ];

    /** Conflicts of interest of a paper, by answer ("yes" or "no"), then by uid of the user who answered */
    public const array CONFLICTS_BY_ANSWER = [
        'type' => ['object', 'array'],
        'maxItems' => 0,
        'properties' => [
            'yes' => self::CONFLICTS_BY_UID,
            'no' => self::CONFLICTS_BY_UID,
        ],
        'additionalProperties' => false,
    ];

    private const array CONFLICTS_BY_UID = [
        'type' => 'object',
        'additionalProperties' => [
            'type' => 'object',
            'properties' => [
                'paperId' => ['type' => 'integer'],
                'by' => ['type' => 'integer'],
                'answer' => ['type' => 'string', 'enum' => ['yes', 'no']],
                'message' => ['type' => ['string', 'null']],
                'date' => ['type' => 'string', 'format' => 'date-time'],
            ],
        ],
    ];

    /** Free-form value of a statistic: a number, or the details of the statistic (the number comes first for the example) */
    public const array STAT_VALUE = ['type' => ['number', 'object', 'array', 'null']];

    /** Count of a statistic (its breakdown, when requested, is in `details`) */
    public const array STAT_COUNT = ['type' => ['integer', 'null']];

    /** Delay between two steps of the editorial process */
    public const array STAT_DELAY = [
        'type' => 'object',
        'properties' => [
            'value' => ['type' => ['number', 'null'], 'example' => 359],
            'unit' => ['type' => 'string', 'example' => 'DAY'],
            'method' => ['type' => 'string', 'enum' => ['average', 'median'], 'example' => 'average'],
        ],
    ];

    /** IRI of a related resource */
    public const array NULLABLE_IRI = ['type' => ['string', 'null'], 'format' => 'iri-reference', 'example' => '/api/users/1'];

    /**
     * Appends a sentence to a description, ending the description with a period when it has no final punctuation
     */
    public static function appendSentence(mixed $description, string $sentence): string
    {
        $description = is_string($description) ? rtrim($description) : '';

        if ($description === '') {
            return $sentence;
        }

        return (preg_match('/[.!?:]$/', $description) ? $description : $description . '.') . ' ' . $sentence;
    }
}
