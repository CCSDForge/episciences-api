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
        // the item schema of the papers only gets `document` (with `full=true`), not the facets
        $this->assertSame(['docid', 'document'], array_keys($openApi['components']['schemas']['Paper.jsonld-read.Papers']['properties']));

        $this->assertArrayNotHasKey('hydra:range', $properties('/api/volumes'));
        $this->assertArrayHasKey('hydra:totalPublishedArticles', $properties('/api/volumes'));
    }

    /**
     * `document` (with `full=true`) is documented on the papers of the list, in every format, not on the paper itself
     */
    public function testTheDocumentOfThePapersOfTheListIsDocumented(): void
    {
        $ref = static fn(string $schema): array => ['schema' => ['$ref' => '#/components/schemas/' . $schema]];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn([
            'paths' => [
                '/api/papers/' => ['get' => ['responses' => ['200' => ['content' => [
                    'application/ld+json' => $ref('Paper.jsonld-read.Papers'),
                    'application/json' => $ref('Paper-read.Papers'),
                ]]]]],
                '/api/papers/{docid}' => ['get' => ['responses' => ['200' => ['content' => [
                    'application/json' => $ref('Paper-read.Paper'),
                ]]]]],
            ],
            'components' => [
                'schemas' => new \ArrayObject([
                    'Paper.jsonld-read.Papers' => ['type' => 'object', 'properties' => ['docid' => ['type' => 'integer']]],
                    'Paper-read.Papers' => ['type' => 'object', 'properties' => ['docid' => ['type' => 'integer']]],
                    'Paper-read.Paper' => ['type' => 'object', 'properties' => ['paperid' => ['type' => 'integer']]],
                ]),
            ],
        ]);

        $schemas = (new OpenApiNormalizer($decorated))->normalize(new \stdClass())['components']['schemas'];

        foreach (['Paper.jsonld-read.Papers', 'Paper-read.Papers'] as $name) {
            $this->assertSame(['docid', 'document'], array_keys($schemas[$name]['properties']), $name);
            $this->assertStringContainsString('full=true', $schemas[$name]['properties']['document']['description']);
        }

        $this->assertSame(['paperid'], array_keys($schemas['Paper-read.Paper']['properties']));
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

    public function testDocumentWithoutSchemasIsUnchanged(): void
    {
        $document = ['paths' => [], 'components' => []];

        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn($document);

        $this->assertSame($document, (new OpenApiNormalizer($decorated))->normalize(new \stdClass()));
    }
}
