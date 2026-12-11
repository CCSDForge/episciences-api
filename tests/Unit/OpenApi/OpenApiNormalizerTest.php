<?php

declare(strict_types=1);

namespace App\Tests\Unit\OpenApi;

use App\OpenApi\OpenApiNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class OpenApiNormalizerTest extends TestCase
{
    public function testUnreferencedSchemasAreRemoved(): void
    {
        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => [
                '/api/papers' => [
                    'get' => [
                        'responses' => [
                            '200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Paper']]]],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => new \ArrayObject([
                    'Paper' => ['properties' => ['volume' => ['$ref' => '#/components/schemas/Volume']]],
                    'Volume' => ['type' => 'object'],
                    'User' => ['properties' => ['roles' => ['$ref' => '#/components/schemas/UserRoles']]],
                    'UserRoles' => ['type' => 'object'],
                ]),
            ],
        ]);

        $openApi = (new OpenApiNormalizer($decorated))->normalize(new \stdClass());

        $this->assertSame(['Paper', 'Volume'], array_keys($openApi['components']['schemas']->getArrayCopy()));
    }

    public function testComputedPropertiesOfVolumesAndSectionsAreDocumented(): void
    {
        $collectionSchema = static fn(string $member): array => [
            'type' => 'object',
            'allOf' => [
                ['$ref' => '#/components/schemas/HydraCollectionBaseSchema'],
                ['type' => 'object', 'properties' => ['hydra:member' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $member]]]],
            ],
        ];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => [
                '/api/volumes' => [
                    'get' => [
                        'responses' => [
                            '200' => ['content' => [
                                'application/ld+json' => ['schema' => $collectionSchema('Volume.jsonld-read.Volumes')],
                                'application/json' => ['schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Volume-read.Volumes']]],
                                'application/xml' => ['schema' => ['$ref' => '#/components/schemas/Section.xml-read.Section']],
                                'text/html' => ['schema' => ['$ref' => '#/components/schemas/VolumeSetting-read.Volumes']],
                            ]],
                        ],
                    ],
                ],
                '/api/news' => [
                    'get' => [
                        'responses' => [
                            '200' => ['content' => ['application/ld+json' => ['schema' => $collectionSchema('News.jsonld-read.News')]]],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => new \ArrayObject([
                    'HydraCollectionBaseSchema' => ['type' => 'object'],
                    'Volume.jsonld-read.Volumes' => new \ArrayObject([
                        'allOf' => [
                            ['$ref' => '#/components/schemas/HydraCollectionBaseSchema'],
                            ['type' => 'object', 'properties' => ['vid' => ['type' => 'integer']]],
                        ],
                    ]),
                    'Volume-read.Volumes' => ['type' => 'object', 'properties' => ['vid' => ['type' => 'integer']]],
                    'Section.xml-read.Section' => ['type' => 'object', 'properties' => ['sid' => ['type' => 'integer']]],
                    'VolumeSetting-read.Volumes' => ['type' => 'object', 'properties' => ['setting' => ['type' => 'string']]],
                    'News.jsonld-read.News' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                ]),
            ],
        ]);

        $openApi = (new OpenApiNormalizer($decorated))->normalize(new \stdClass());
        $schemas = $openApi['components']['schemas'];

        $this->assertSame(['vid', 'committee', 'totalPublishedArticles'], array_keys($schemas['Volume.jsonld-read.Volumes']['allOf'][1]['properties']));
        // the items get the same properties in every format (App\Serializer\Normalizer\ApiItemNormalizer)
        $this->assertSame(['vid', 'committee', 'totalPublishedArticles'], array_keys($schemas['Volume-read.Volumes']['properties']));
        $this->assertSame(['sid', 'committee', 'totalPublishedArticles'], array_keys($schemas['Section.xml-read.Section']['properties']));
        $this->assertSame(['setting'], array_keys($schemas['VolumeSetting-read.Volumes']['properties']));
        $this->assertSame(['id'], array_keys($schemas['News.jsonld-read.News']['properties']));

        $volumesContent = $openApi['paths']['/api/volumes']['get']['responses']['200']['content'];
        $this->assertArrayHasKey('hydra:totalPublishedArticles', $volumesContent['application/ld+json']['schema']['allOf'][1]['properties']);
        $this->assertArrayNotHasKey('properties', $volumesContent['application/json']['schema']);

        $newsSchema = $openApi['paths']['/api/news']['get']['responses']['200']['content']['application/ld+json']['schema'];
        $this->assertArrayNotHasKey('hydra:totalPublishedArticles', $newsSchema['allOf'][1]['properties']);
    }

    /**
     * The facets of the papers (hydra:range) are documented on their JSON-LD collection only
     */
    public function testTheFacetsOfThePapersAreDocumented(): void
    {
        $collection = static fn(string $member): array => ['get' => ['responses' => ['200' => ['content' => [
            'application/ld+json' => ['schema' => [
                'type' => 'object',
                'allOf' => [
                    ['$ref' => '#/components/schemas/HydraCollectionBaseSchema'],
                    ['type' => 'object', 'properties' => ['hydra:member' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $member]]]],
                ],
            ]],
        ]]]]];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => [
                '/api/papers/' => $collection('Paper.jsonld-read.Papers'),
                '/api/volumes' => $collection('Volume.jsonld-read.Volumes'),
            ],
            'components' => [
                'schemas' => new \ArrayObject([
                    'HydraCollectionBaseSchema' => ['type' => 'object'],
                    'Paper.jsonld-read.Papers' => ['type' => 'object', 'properties' => ['docid' => ['type' => 'integer']]],
                    'Volume.jsonld-read.Volumes' => ['type' => 'object', 'properties' => ['vid' => ['type' => 'integer']]],
                ]),
            ],
        ]);

        $openApi = (new OpenApiNormalizer($decorated))->normalize(new \stdClass());
        $properties = static fn(string $path): array => $openApi['paths'][$path]['get']['responses']['200']['content']['application/ld+json']['schema']['allOf'][1]['properties'];

        $range = $properties('/api/papers/')['hydra:range'];
        $this->assertSame(['publicationYears', 'types', 'counts'], array_keys($range['properties']));
        $this->assertSame(['publicationYears', 'types'], array_keys($range['properties']['counts']['properties']));
        $this->assertArrayNotHasKey('hydra:totalPublishedArticles', $properties('/api/papers/'));
        // the item schema of the papers is unchanged (without schema of the paper, nothing is added for `full=true`)
        $this->assertSame(['docid'], array_keys($openApi['components']['schemas']['Paper.jsonld-read.Papers']['properties']));

        $this->assertArrayNotHasKey('hydra:range', $properties('/api/volumes'));
        $this->assertArrayHasKey('hydra:totalPublishedArticles', $properties('/api/volumes'));
    }

    /**
     * The properties of the paper missing from the papers of the list (`document`, the confidential ones) are
     * documented on the list, in every format, as returned with `full=true`; the paper itself is unchanged
     */
    public function testThePropertiesOfThePaperReturnedWithFullAreDocumentedOnTheList(): void
    {
        $ref = static fn(string $schema): array => ['schema' => ['$ref' => '#/components/schemas/' . $schema]];
        $itemProperties = static fn(): array => [
            'paperid' => ['type' => 'integer', 'description' => 'Paper'],
            'document' => ['type' => 'object', 'description' => 'Metadata'],
            'editors' => new \ArrayObject(['type' => 'object', 'description' => 'Editors. Confidential field.']),
            'user' => ['$ref' => '#/components/schemas/User-read.Paper'],
        ];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => [
                '/api/papers/' => ['get' => ['responses' => ['200' => ['content' => [
                    'application/ld+json' => $ref('Paper.jsonld-read.Papers'),
                    'application/json' => $ref('Paper-read.Papers'),
                    'application/xml' => $ref('Paper.xml-read.Papers'),
                ]]]]],
                '/api/papers/{docid}' => ['get' => ['responses' => ['200' => ['content' => [
                    'application/ld+json' => $ref('Paper.jsonld-read.Paper'),
                    'application/json' => $ref('Paper-read.Paper'),
                ]]]]],
            ],
            'components' => [
                'schemas' => new \ArrayObject([
                    'Paper.jsonld-read.Papers' => ['allOf' => [
                        ['$ref' => '#/components/schemas/HydraItemBaseSchema'],
                        ['type' => 'object', 'properties' => ['docid' => ['type' => 'integer'], 'paperid' => ['type' => 'integer']]],
                    ]],
                    'Paper-read.Papers' => ['type' => 'object', 'properties' => new \ArrayObject(['docid' => ['type' => 'integer'], 'paperid' => ['type' => 'integer']])],
                    // without schema of the paper in this format: unchanged
                    'Paper.xml-read.Papers' => ['type' => 'object', 'properties' => ['docid' => ['type' => 'integer']]],
                    'Paper.jsonld-read.Paper' => ['allOf' => [
                        ['$ref' => '#/components/schemas/HydraItemBaseSchema'],
                        ['type' => 'object', 'properties' => $itemProperties()],
                    ]],
                    'Paper-read.Paper' => ['type' => 'object', 'properties' => $itemProperties()],
                    'HydraItemBaseSchema' => ['type' => 'object'],
                    'User-read.Paper' => ['type' => 'object'],
                ]),
            ],
        ]);

        $schemas = (new OpenApiNormalizer($decorated))->normalize(new \stdClass())['components']['schemas'];
        $note = OpenApiNormalizer::FULL_LISTING_NOTE;

        foreach (['Paper.jsonld-read.Papers' => $schemas['Paper.jsonld-read.Papers']['allOf'][1], 'Paper-read.Papers' => $schemas['Paper-read.Papers']] as $name => $schema) {
            $properties = $schema['properties'];
            // the properties of the list are kept as they are (paperid is not noted)
            $this->assertSame(['docid', 'paperid', 'document', 'editors', 'user'], array_keys($properties), $name);
            $this->assertArrayNotHasKey('description', $properties['paperid'], $name);
            $this->assertSame('Metadata. ' . $note, $properties['document']['description'], $name);
            $this->assertSame('Editors. Confidential field. ' . $note, $properties['editors']['description'], $name);
            $this->assertSame(['$ref' => '#/components/schemas/User-read.Paper', 'description' => $note], $properties['user'], $name);
        }

        $this->assertSame(['docid'], array_keys($schemas['Paper.xml-read.Papers']['properties']));
        $this->assertSame(['paperid', 'document', 'editors', 'user'], array_keys($schemas['Paper-read.Paper']['properties']));
        $this->assertSame('Metadata', $schemas['Paper-read.Paper']['properties']['document']['description']);
        // still referenced through the list
        $this->assertArrayHasKey('User-read.Paper', $schemas);
    }

    /**
     * Each method of a path is updated from the current path item: the previous updates are kept.
     */
    public function testJsonLdCollectionPropertiesAreAddedToEveryMethodOfAPath(): void
    {
        $operation = static fn(): array => [
            'responses' => [
                '200' => ['content' => ['application/ld+json' => ['schema' => [
                    'type' => 'object',
                    'allOf' => [
                        ['$ref' => '#/components/schemas/HydraCollectionBaseSchema'],
                        ['type' => 'object', 'properties' => ['hydra:member' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Volume.jsonld-read.Volumes']]]],
                    ],
                ]]]],
            ],
        ];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => ['/api/volumes' => ['get' => $operation(), 'post' => $operation()]],
            'components' => [
                'schemas' => new \ArrayObject([
                    'HydraCollectionBaseSchema' => ['type' => 'object'],
                    'Volume.jsonld-read.Volumes' => ['type' => 'object', 'properties' => ['vid' => ['type' => 'integer']]],
                ]),
            ],
        ]);

        $openApi = (new OpenApiNormalizer($decorated))->normalize(new \stdClass());

        foreach (['get', 'post'] as $method) {
            $schema = $openApi['paths']['/api/volumes'][$method]['responses']['200']['content']['application/ld+json']['schema'];
            $this->assertArrayHasKey('hydra:totalPublishedArticles', $schema['allOf'][1]['properties'], $method);
        }
    }

    /**
     * The outputs that are not API resources and the statistics are blank nodes: `@id` is not required
     */
    public function testBlankNodesDoNotRequireAnId(): void
    {
        $item = static fn(string $base): array => ['allOf' => [
            ['$ref' => '#/components/schemas/' . $base],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
        ]];
        $names = ['Review.DashboardOutput.jsonld-read.stats.Review', 'Statistic.jsonld-read.Statistic', 'Review.jsonld-read.Review', 'Review.DashboardOutput-read.stats.Review'];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => ['/api/stats' => ['get' => ['responses' => ['200' => ['content' => array_combine(
                ['a/ld', 'b/ld', 'c/ld', 'd/json'],
                array_map(static fn(string $name): array => ['schema' => ['$ref' => '#/components/schemas/' . $name]], $names)
            )]]]]],
            'components' => [
                'schemas' => new \ArrayObject([
                    'HydraItemBaseSchema' => ['type' => 'object', 'required' => ['@id', '@type']],
                    $names[0] => $item('HydraItemBaseSchema'),
                    $names[1] => $item('HydraItemBaseSchema'),
                    $names[2] => $item('HydraItemBaseSchema'),
                    $names[3] => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
                ]),
            ],
        ]);

        $schemas = (new OpenApiNormalizer($decorated))->normalize(new \stdClass())['components']['schemas'];

        $this->assertSame(['type' => 'object', 'required' => ['@type']], $schemas['HydraItemBaseSchemaWithoutId']);
        $this->assertSame('#/components/schemas/HydraItemBaseSchemaWithoutId', $schemas[$names[0]]['allOf'][0]['$ref']);
        $this->assertSame('#/components/schemas/HydraItemBaseSchemaWithoutId', $schemas[$names[1]]['allOf'][0]['$ref']);
        // a resource keeps its IRI; the other formats have no Hydra item
        $this->assertSame('#/components/schemas/HydraItemBaseSchema', $schemas[$names[2]]['allOf'][0]['$ref']);
        $this->assertSame(['type' => 'object', 'properties' => ['name' => ['type' => 'string']]], $schemas[$names[3]]);
        $this->assertSame(['name'], array_keys($schemas[$names[0]]['allOf'][1]['properties']));
    }

    /**
     * A blank node that does not extend the Hydra item, or a document without the Hydra item, is left as is
     */
    public function testBlankNodesWithoutHydraItemAreUnchanged(): void
    {
        $name = 'Statistic.jsonld-read.Statistic';
        $notExtending = ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]];
        $extending = ['allOf' => [['$ref' => '#/components/schemas/HydraItemBaseSchema'], $notExtending]];

        foreach ([$notExtending, $extending] as $schema) {
            $decorated = $this->createStub(NormalizerInterface::class);
            $decorated->method('normalize')->willReturn([
                'paths' => ['/api/stats' => ['get' => ['responses' => ['200' => ['content' => [
                    'application/ld+json' => ['schema' => ['$ref' => '#/components/schemas/' . $name]],
                ]]]]]],
                'components' => ['schemas' => new \ArrayObject([$name => $schema])],
            ]);

            $schemas = (new OpenApiNormalizer($decorated))->normalize(new \stdClass())['components']['schemas'];

            $this->assertSame([$name => $schema], $schemas->getArrayCopy());
        }
    }

    public function testDocumentWithoutSchemasIsUnchanged(): void
    {
        $document = ['paths' => [], 'components' => []];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn($document);

        $this->assertSame($document, (new OpenApiNormalizer($decorated))->normalize(new \stdClass()));
    }
}
