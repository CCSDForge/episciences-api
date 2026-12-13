<?php

declare(strict_types=1);

namespace App\OpenApi;

use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * - Documents the properties added to the output by the custom serializer normalizers: to the volumes and sections
 *   in every format, to their JSON-LD collections and to the JSON-LD collection of the papers (facets).
 * - Documents the properties of the paper (`document`, and the confidential ones according to the role) returned in
 *   the list of papers with `full=true`: those of the schema of the paper missing from the schema of the list.
 * - Documents the JSON-LD objects returned as blank nodes (without `@id`): the outputs that are not API resources
 *   (e.g. "Review.DashboardOutput.jsonld-…", see ApiObjectNormalizer) and the statistics (see ApiItemNormalizer).
 * - Removes component schemas that are not referenced, directly or transitively, by any path
 *   (e.g. schemas generated for operations whose responses are documented manually).
 */
final readonly class OpenApiNormalizer implements NormalizerInterface
{
    private const string SCHEMA_REF_PREFIX = '#/components/schemas/';

    private const string JSONLD = 'application/ld+json';

    /** JSON-LD schemas of the volumes and sections */
    private const string VOLUME_SECTION_JSONLD_SCHEMA = '/^(Volume|Section)\.jsonld-/';

    /** Schemas of the volumes and sections, in every format (e.g. "Volume-read.Volume", "Section.xml-read.Sections") */
    private const string VOLUME_SECTION_SCHEMA = '/^(Volume|Section)(\.[a-z]+)?-/';

    /** Added to each volume and section, in every format, by App\Serializer\Normalizer\ApiItemNormalizer */
    private const array VOLUME_SECTION_PROPERTIES = [
        'committee' => [
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'civ' => ['type' => ['string', 'null']],
                    'screenName' => ['type' => 'string'],
                    'orcid' => ['type' => ['string', 'null']],
                ],
            ],
        ],
        'totalPublishedArticles' => ['type' => 'integer', 'description' => 'Number of published papers, whatever the papers listed in `papers` (with a token, the managers of the journal also get the unpublished ones there)'],
    ];

    /**
     * Added to the collections of volumes and sections by App\Serializer\Normalizer\ApiCollectionNormalizer.
     * The "hydra:" prefix (here and in collectionMemberRef()) requires api_platform.serializer.hydra_prefix: true,
     * as the normalizers of App\Serializer\Normalizer do (see ApiPlatformConfigTest).
     */
    private const array VOLUME_SECTION_JSONLD_COLLECTION_PROPERTIES = [
        'hydra:totalPublishedArticles' => ['type' => ['integer', 'null']],
    ];

    /**
     * JSON-LD schemas of the objects returned as blank nodes: the outputs that are not API resources, named
     * "<resource>.<output class>.jsonld-…" (their generated IRI is removed), and the statistics
     */
    private const string BLANK_NODE_JSONLD_SCHEMA = '/^(\w+\.\w+|Statistic)\.jsonld-/';

    private const string HYDRA_ITEM_SCHEMA_REF = self::SCHEMA_REF_PREFIX . 'HydraItemBaseSchema';

    /** Hydra item without the required `@id` (provided by API Platform for the objects without identifier) */
    private const string HYDRA_ITEM_WITHOUT_ID = 'HydraItemBaseSchemaWithoutId';

    /** JSON-LD schemas of the papers */
    private const string PAPER_JSONLD_SCHEMA = '/^Paper\.jsonld-/';

    /**
     * Schemas of the papers of the list, in every format (e.g. "Paper-read.Papers", "Paper.jsonld-read.Papers"),
     * and the suffix of the schema of the paper in the same format ("Paper-read.Paper")
     */
    private const string PAPER_LIST_SCHEMA = '/^Paper(\.[a-z]+)?-read\.Papers$/';

    private const string PAPER_ITEM_SCHEMA_SUFFIX = '-read.Paper';

    /** Added to the description of the properties of the paper that the list only returns with `full=true` */
    public const string FULL_LISTING_NOTE = 'In the list of papers, only returned with `full=true`.';

    /** The properties added to the schemas of the items, by pattern of their name */
    private const array ITEM_PROPERTIES = [
        self::VOLUME_SECTION_SCHEMA => self::VOLUME_SECTION_PROPERTIES,
    ];

    /** Number of papers of each value of a facet (the value is the key) */
    private const array FACET_COUNTS = [
        'type' => 'object',
        'additionalProperties' => ['type' => 'integer', 'minimum' => 0],
    ];

    /**
     * Added to the collection of papers by App\Serializer\Normalizer\ApiCollectionNormalizer
     */
    private const array PAPER_JSONLD_COLLECTION_PROPERTIES = [
        'hydra:range' => [
            'type' => 'object',
            'description' => 'Facets of the list, to build its filters: the publication years and the types of the papers of the requested journal, section (`sid`) and volume(s) (`vid`), whatever the requested `year[]` and `type[]`, so that choosing a value does not hide the other ones. They always describe the public papers (the published ones, or the accepted ones with `only_accepted`), whoever the user and whatever `scope`. Without the years with `only_accepted`.',
            'properties' => [
                'publicationYears' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'The publication years, the most recent first.',
                ],
                'types' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'The types of the papers, lowercase, in alphabetical order.',
                ],
                'counts' => [
                    'type' => 'object',
                    'description' => 'The number of papers of each value of the lists (0 for a value without paper). The count of each facet follows the filter of the other one, as the list of papers: the years are counted among the requested `type[]`, the types in the requested `year[]` (except with `only_accepted`, whose list ignores the years).',
                    'properties' => [
                        'publicationYears' => self::FACET_COUNTS,
                        'types' => self::FACET_COUNTS,
                    ],
                ],
            ],
            'example' => [
                'publicationYears' => [2015, 2014],
                'types' => ['article', 'conferenceobject'],
                'counts' => [
                    'publicationYears' => ['2015' => 85, '2014' => 81],
                    'types' => ['article' => 2, 'conferenceobject' => 164],
                ],
            ],
        ],
    ];

    /** The properties added to the JSON-LD collections, by pattern of the schema of their members */
    private const array JSONLD_COLLECTION_PROPERTIES = [
        self::VOLUME_SECTION_JSONLD_SCHEMA => self::VOLUME_SECTION_JSONLD_COLLECTION_PROPERTIES,
        self::PAPER_JSONLD_SCHEMA => self::PAPER_JSONLD_COLLECTION_PROPERTIES,
    ];

    public function __construct(
        private NormalizerInterface $decorated
    ) {}

    /**
     * @return array<mixed>|string|int|float|bool|\ArrayObject<array-key, mixed>|null
     */
    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        $openApi = $this->decorated->normalize($data, $format, $context);

        return is_array($openApi) ? $this->removeUnusedSchemas($this->addComputedProperties($openApi)) : $openApi;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->decorated->supportsNormalization($data, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return $this->decorated->getSupportedTypes($format);
    }

    /**
     * @param array<string, mixed> $openApi
     *
     * @return array<string, mixed>
     */
    private function addComputedProperties(array $openApi): array
    {
        foreach ($openApi['components']['schemas'] ?? [] as $name => $schema) {
            foreach (self::ITEM_PROPERTIES as $pattern => $properties) {
                if (preg_match($pattern, (string) $name)) {
                    $openApi['components']['schemas'][$name] = $this->addProperties($schema, $properties);
                }
            }

            if (preg_match(self::BLANK_NODE_JSONLD_SCHEMA, (string) $name)) {
                $openApi = $this->withoutRequiredId($openApi, (string) $name);
            }

            if (preg_match(self::PAPER_LIST_SCHEMA, (string) $name, $matches)) {
                $itemSchema = $openApi['components']['schemas']['Paper' . ($matches[1] ?? '') . self::PAPER_ITEM_SCHEMA_SUFFIX] ?? null;
                $properties = $itemSchema === null ? [] : $this->fullListingProperties($itemSchema, $schema);

                if ($properties !== []) {
                    $openApi['components']['schemas'][$name] = $this->addProperties($schema, $properties);
                }
            }
        }

        foreach ($openApi['paths'] ?? [] as $path => $pathItem) {
            foreach ($pathItem as $method => $operation) {
                $memberRef = $this->collectionMemberRef($operation['responses']['200']['content'][self::JSONLD]['schema'] ?? null);
                $properties = $memberRef === null ? null : $this->collectionProperties(substr($memberRef, strlen(self::SCHEMA_REF_PREFIX)));

                if ($properties === null) {
                    continue;
                }

                // From the current path item: several methods of the same path may be updated
                $openApi['paths'][$path] = $this->updateIn(
                    $openApi['paths'][$path],
                    [$method, 'responses', '200', 'content', self::JSONLD, 'schema'],
                    fn(array|\ArrayObject $schema): array|\ArrayObject => $this->addProperties($schema, $properties)
                );
            }
        }

        return $openApi;
    }

    /**
     * Makes the schema extend the Hydra item without the required `@id` instead of the Hydra item
     *
     * @param array<string, mixed> $openApi
     *
     * @return array<string, mixed>
     */
    private function withoutRequiredId(array $openApi, string $name): array
    {
        $schemas = $openApi['components']['schemas'];
        $allOf = $schemas[$name]['allOf'] ?? null;

        if (!is_array($allOf) || ($allOf[0]['$ref'] ?? null) !== self::HYDRA_ITEM_SCHEMA_REF) {
            return $openApi;
        }

        if (!isset($schemas[self::HYDRA_ITEM_WITHOUT_ID]) && isset($schemas['HydraItemBaseSchema'])) {
            $withoutId = $schemas['HydraItemBaseSchema'];
            $withoutId = $withoutId instanceof \ArrayObject ? $withoutId->getArrayCopy() : $withoutId;
            $withoutId['required'] = array_values(array_diff($withoutId['required'] ?? [], ['@id']));
            $schemas[self::HYDRA_ITEM_WITHOUT_ID] = $withoutId;
        }

        if (!isset($schemas[self::HYDRA_ITEM_WITHOUT_ID])) {
            return $openApi;
        }

        $schema = $schemas[$name];
        $allOf[0] = ['$ref' => self::SCHEMA_REF_PREFIX . self::HYDRA_ITEM_WITHOUT_ID];
        $schema['allOf'] = $allOf;
        $schemas[$name] = $schema;
        $openApi['components']['schemas'] = $schemas;

        return $openApi;
    }

    /**
     * The properties of the paper missing from the paper of the list, returned with `full=true`, noted as such
     *
     * @param array<string, mixed>|\ArrayObject<string, mixed> $itemSchema
     * @param array<string, mixed>|\ArrayObject<string, mixed> $listSchema
     *
     * @return array<string, mixed>
     */
    private function fullListingProperties(array|\ArrayObject $itemSchema, array|\ArrayObject $listSchema): array
    {
        $listed = $this->properties($listSchema);
        $properties = [];

        foreach ($this->properties($itemSchema) as $property => $definition) {
            if (array_key_exists($property, $listed) || !(is_array($definition) || $definition instanceof \ArrayObject)) {
                continue;
            }

            $definition = $definition instanceof \ArrayObject ? $definition->getArrayCopy() : $definition;
            $definition['description'] = OpenApiSchemas::appendSentence($definition['description'] ?? null, self::FULL_LISTING_NOTE);
            $properties[(string) $property] = $definition;
        }

        return $properties;
    }

    /**
     * The properties of an object schema, or of the parts of an "allOf" schema
     *
     * @param array<string, mixed>|\ArrayObject<string, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    private function properties(array|\ArrayObject $schema): array
    {
        $properties = [];

        foreach ([$schema, ...($schema['allOf'] ?? [])] as $part) {
            $partProperties = $part['properties'] ?? [];
            $properties = [...$properties, ...($partProperties instanceof \ArrayObject ? $partProperties->getArrayCopy() : $partProperties)];
        }

        return $properties;
    }

    /**
     * The properties added to a JSON-LD collection whose members have the given schema, null when none
     *
     * @return array<string, mixed>|null
     */
    private function collectionProperties(string $memberSchema): ?array
    {
        foreach (self::JSONLD_COLLECTION_PROPERTIES as $pattern => $properties) {
            if (preg_match($pattern, $memberSchema)) {
                return $properties;
            }
        }

        return null;
    }

    /**
     * Reference of the member schema of a hydra collection schema
     */
    private function collectionMemberRef(mixed $schema): ?string
    {
        foreach ($schema['allOf'] ?? [] as $part) {
            $ref = $part['properties']['hydra:member']['items']['$ref'] ?? null;

            if (is_string($ref)) {
                return $ref;
            }
        }

        return null;
    }

    /**
     * Adds properties to an object schema, or to the parts of an "allOf" schema that declare properties
     *
     * @param array<string, mixed>|\ArrayObject<string, mixed> $schema
     * @param array<string, mixed> $properties
     *
     * @return array<string, mixed>|\ArrayObject<string, mixed>
     */
    private function addProperties(array|\ArrayObject $schema, array $properties): array|\ArrayObject
    {
        if (isset($schema['allOf'])) {
            $allOf = $schema['allOf'];

            foreach ($allOf as $index => $part) {
                if (isset($part['properties'])) {
                    $allOf[$index] = $this->addProperties($part, $properties);
                }
            }

            $schema['allOf'] = $allOf;

            return $schema;
        }

        $existing = $schema['properties'] ?? [];
        $schema['properties'] = [...($existing instanceof \ArrayObject ? $existing->getArrayCopy() : $existing), ...$properties];

        return $schema;
    }

    /**
     * Replaces the value found by following the keys, keeping the arrays and \ArrayObject of the document
     *
     * @param array<array-key, mixed>|\ArrayObject<array-key, mixed> $node
     * @param string[] $keys
     *
     * @return array<array-key, mixed>|\ArrayObject<array-key, mixed>
     */
    private function updateIn(array|\ArrayObject $node, array $keys, callable $update): array|\ArrayObject
    {
        $key = array_shift($keys);

        if (!isset($node[$key])) {
            return $node;
        }

        $node[$key] = $keys === [] ? $update($node[$key]) : $this->updateIn($node[$key], $keys, $update);

        return $node;
    }

    /**
     * @param array<string, mixed> $openApi
     *
     * @return array<string, mixed>
     */
    private function removeUnusedSchemas(array $openApi): array
    {
        $schemas = $openApi['components']['schemas'] ?? null;

        if ($schemas instanceof \ArrayObject) {
            $schemas = $schemas->getArrayCopy();
        }

        if (!is_array($schemas)) {
            return $openApi;
        }

        $withoutSchemas = $openApi;
        unset($withoutSchemas['components']['schemas']);

        $used = [];
        $queue = $this->collectSchemaRefs($withoutSchemas);

        while ($queue !== []) {
            $name = array_pop($queue);

            if (isset($used[$name])) {
                continue;
            }

            $used[$name] = true;

            if (isset($schemas[$name])) {
                array_push($queue, ...$this->collectSchemaRefs($schemas[$name]));
            }
        }

        $openApi['components']['schemas'] = new \ArrayObject(array_intersect_key($schemas, $used));

        return $openApi;
    }

    /**
     * @return string[] referenced schema names
     */
    private function collectSchemaRefs(mixed $node): array
    {
        if (!is_iterable($node)) {
            return [];
        }

        $refs = [];

        foreach ($node as $key => $value) {
            if ($key === '$ref' && is_string($value) && str_starts_with($value, self::SCHEMA_REF_PREFIX)) {
                $refs[] = substr($value, strlen(self::SCHEMA_REF_PREFIX));
                continue;
            }

            array_push($refs, ...$this->collectSchemaRefs($value));
        }

        return $refs;
    }
}
