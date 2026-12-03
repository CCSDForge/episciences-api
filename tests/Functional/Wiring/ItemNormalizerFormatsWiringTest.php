<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use App\Entity\Section;
use App\Serializer\Normalizer\ApiItemNormalizer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\Serializer;

/**
 * ApiItemNormalizer adds data computed outside of the serialization groups (e.g. committee and
 * totalPublishedArticles of the volumes and sections) in JSON-LD and in plain JSON: each format is
 * normalized by an instance of it.
 *
 * Needs neither a database nor Solr.
 */
class ItemNormalizerFormatsWiringTest extends KernelTestCase
{
    public function testTheItemsAreNormalizedByApiItemNormalizerInEachFormat(): void
    {
        self::bootKernel();

        /** @var Serializer $serializer */
        $serializer = static::getContainer()->get('serializer');
        $normalizers = (new \ReflectionProperty(Serializer::class, 'normalizers'))->getValue($serializer);

        foreach (['jsonld', 'json'] as $format) {
            $normalizer = $this->firstSupporting($normalizers, new Section(), $format);

            $this->assertInstanceOf(ApiItemNormalizer::class, $normalizer, $format);
        }
    }

    /**
     * @param array<NormalizerInterface|DenormalizerInterface> $normalizers
     */
    private function firstSupporting(array $normalizers, object $object, string $format): ?object
    {
        $context = ['resource_class' => $object::class];

        foreach ($normalizers as $normalizer) {
            if ($normalizer instanceof NormalizerInterface && $normalizer->supportsNormalization($object, $format, $context)) {
                return $normalizer;
            }
        }

        return null;
    }
}
