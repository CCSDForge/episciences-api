<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Entity\Paper;
use App\Entity\Volume;
use App\Entity\VolumePaperPosition;
use Doctrine\Common\Collections\ArrayCollection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The papers of a volume are serialized with their status, which tells the unpublished papers listed in the view of
 * the managers of the journal, through the API Platform normalizers. Needs neither a database nor Solr.
 */
class VolumePapersSerializationTest extends KernelTestCase
{
    public function testThePapersHoldTheirStatus(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(Volume::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof Get) {
                    $operation = $candidate;
                }
            }
        }

        $this->assertNotNull($operation);

        $papers = [
            new Paper()->setDocid(2)->setPaperid(2)->setRvid(3)->setVid(7)->setStatus(Paper::STATUS_PUBLISHED)
                ->setVolumePaperPosition(new VolumePaperPosition()->setVid(7)->setPaperid(2)->setPosition(0)),
            new Paper()->setDocid(3)->setPaperid(3)->setRvid(3)->setVid(7)->setStatus(Paper::STATUS_SUBMITTED)
                ->setVolumePaperPosition(null),
        ];

        $volume = new Volume()->setVid(7)->setRvid(3)->setPapers(new ArrayCollection($papers));

        /** @var NormalizerInterface $serializer */
        $serializer = $container->get('serializer');

        $data = $serializer->normalize($volume, 'jsonld', $operation->getNormalizationContext() + [
            'operation' => $operation,
            'resource_class' => Volume::class,
        ]);

        $this->assertIsArray($data);
        $this->assertIsArray($data['papers'] ?? null);
        $this->assertSame([2, 3], array_column($data['papers'], 'paperid'));
        $this->assertSame([Paper::STATUS_PUBLISHED, Paper::STATUS_SUBMITTED], array_column($data['papers'], 'status'));
        $this->assertSame([0, null], array_column($data['papers'], 'paperPosition'));
    }
}
