<?php

namespace App\Tests\Unit\Serializer\Normalizer;

use App\Entity\Paper;
use App\Entity\PaperConflicts;
use App\Entity\Section;
use App\Repository\PaperConflictsRepository;
use App\Resource\Statistic;
use App\Repository\SectionRepository;
use App\Serializer\Normalizer\ApiItemNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

class ApiItemNormalizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function statisticProvider(): iterable
    {
        yield 'publication indicator' => ['median-submission-publication', null];
        yield 'publication indicator of a journal' => ['median-submission-publication', 'dev'];
        yield 'evaluation indicator' => ['reviews-received', null];
        yield 'evaluation indicator of a journal' => ['reviews-received', 'dev'];
        yield 'without operation' => ['nb-submissions-details', null];
    }

    /**
     * A statistic depends on the request filters (journal, years, unit...): a blank node, without the IRI
     * API Platform gives to every statistic (the one of the first item operation).
     */
    #[DataProvider('statisticProvider')]
    public function testStatisticIsABlankNode(string $name, ?string $journal): void
    {
        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn(['@id' => '/api/statistics/nb-submissions', '@type' => 'Statistic', 'name' => $name]);

        $normalizer = new ApiItemNormalizer($decorated, $this->createStub(EntityManagerInterface::class), $this->createStub(PaperConflictsRepository::class));
        $data = $normalizer->normalize(new Statistic()->setName($name)->setJournal($journal), 'jsonld');

        $this->assertSame(['@type' => 'Statistic', 'name' => $name], $data);
    }

    public function testGeneratedIriIsRemoved(): void
    {
        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn(['@id' => '/api/.well-known/genid/0d0108f11563968581ce', '@type' => 'Solr', 'values' => []]);

        $normalizer = new ApiItemNormalizer($decorated, $this->createStub(EntityManagerInterface::class), $this->createStub(PaperConflictsRepository::class));

        $this->assertSame(['@type' => 'Solr', 'values' => []], $normalizer->normalize(new \stdClass(), 'jsonld'));
    }

    public function testTotalPublishedArticlesIsCountedFromThePapers(): void
    {
        $this->assertSame(0, $this->normalizeSection(new Section()->setRvid(3)->setSid(9))['totalPublishedArticles']);
    }

    /**
     * The sections assigned to the board members are built without their papers, with the number
     * of published articles counted by the query: it must not be recounted from the empty collection.
     */
    public function testTotalPublishedArticlesAlreadySetIsKept(): void
    {
        $section = new Section()->setRvid(3)->setSid(9);
        $section->setTotalPublishedArticles(12);

        $this->assertSame(12, $this->normalizeSection($section)['totalPublishedArticles']);
    }

    /**
     * Without conflict, the conflicts are an empty list, in every format: the empty collection is not normalized
     * (in JSON-LD it would be a collection of the current operation)
     */
    public function testAPaperWithoutConflictHasAnEmptyListOfConflicts(): void
    {
        $serializer = $this->conflictsSerializer();

        $this->assertSame([], $this->normalizeConflicts([], $serializer)['conflicts']);
        $this->assertSame(0, $serializer->calls);
    }

    public function testTheConflictsOfAPaperAreNormalized(): void
    {
        $conflict = new PaperConflicts();
        $conflict->setAnswer('no');
        $conflict->setBy(7);

        $serializer = $this->conflictsSerializer();

        // grouped by answer by Paper::getConflicts()
        $this->assertSame(['normalized' => ['no']], $this->normalizeConflicts([$conflict], $serializer)['conflicts']);
        $this->assertSame(1, $serializer->calls);
        // nested in the paper, not normalized as a collection of the current operation
        $this->assertTrue($serializer->context['api_sub_level'] ?? false);
        $this->assertSame(Paper::class, $serializer->context['resource_class'] ?? null);
    }

    /**
     * A serializer giving the keys of the normalized collection, and counting its calls
     */
    private function conflictsSerializer(): SerializerInterface&NormalizerInterface
    {
        return new class implements SerializerInterface, NormalizerInterface {
            public int $calls = 0;

            /** @var array<string, mixed> */
            public array $context = [];

            public function serialize(mixed $data, string $format, array $context = []): string
            {
                return '';
            }

            public function deserialize(mixed $data, string $type, string $format, array $context = []): mixed
            {
                return null;
            }

            /**
             * @return array<string, mixed>
             */
            public function normalize(mixed $data, ?string $format = null, array $context = []): array
            {
                ++$this->calls;
                $this->context = $context;

                return ['normalized' => array_keys($data->toArray())];
            }

            public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
            {
                return true;
            }

            public function getSupportedTypes(?string $format): array
            {
                return ['*' => true];
            }
        };
    }

    /**
     * @param list<PaperConflicts> $conflicts
     *
     * @return array<string, mixed>
     */
    private function normalizeConflicts(array $conflicts, SerializerInterface $serializer): array
    {
        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn(['paperid' => 5, 'conflicts' => ['@type' => 'hydra:Collection']]);

        $repository = $this->createStub(PaperConflictsRepository::class);
        $repository->method('findByPaperId')->willReturn($conflicts);

        $normalizer = new ApiItemNormalizer($decorated, $this->createStub(EntityManagerInterface::class), $repository);
        $normalizer->setSerializer($serializer);

        return $normalizer->normalize(new Paper()->setPaperid(5), 'jsonld', ['resource_class' => Paper::class]);
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeSection(Section $section): array
    {
        $decorated = $this->createStub(NormalizerInterface::class);
        $decorated->method('normalize')->willReturn(['sid' => 9]);

        $sectionRepository = $this->createStub(SectionRepository::class);
        $sectionRepository->method('getCommittee')->willReturn([]);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($sectionRepository);

        $normalizer = new ApiItemNormalizer($decorated, $entityManager, $this->createStub(PaperConflictsRepository::class));

        return $normalizer->normalize($section, 'jsonld', []);
    }
}
