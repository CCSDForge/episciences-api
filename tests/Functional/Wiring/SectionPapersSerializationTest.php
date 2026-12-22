<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Entity\Paper;
use App\Entity\Section;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The papers of a section are serialized without their obsolete versions, as the papers of the volumes and
 * Episciences, through the API Platform normalizers. Needs neither a database nor Solr.
 */
class SectionPapersSerializationTest extends KernelTestCase
{
    public function testTheObsoleteVersionsAreNotSerialized(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(Section::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof Get) {
                    $operation = $candidate;
                }
            }
        }

        $this->assertNotNull($operation);

        $section = new Section();
        $section->setSid(9);
        $section->setRvid(3);

        foreach ([1 => Paper::STATUS_OBSOLETE, 2 => Paper::STATUS_PUBLISHED, 3 => Paper::STATUS_SUBMITTED] as $docId => $status) {
            $section->addPaper(new Paper()->setDocid($docId)->setPaperid(1)->setRvid(3)->setStatus($status)
                ->setPublicationDate($status === Paper::STATUS_PUBLISHED ? new \DateTime('2024-03-01') : null));
        }

        /** @var NormalizerInterface $serializer */
        $serializer = $container->get('serializer');

        $data = $serializer->normalize($section, 'jsonld', $operation->getNormalizationContext() + [
            'operation' => $operation,
            'resource_class' => Section::class,
        ]);

        $this->assertIsArray($data);
        $this->assertIsArray($data['papers'] ?? null);
        // a list (not an object keyed by the positions in the collection) of the papers without the obsolete version
        $this->assertTrue(array_is_list($data['papers']));
        $this->assertSame(['/api/papers/2', '/api/papers/3'], array_column($data['papers'], '@id'));
        // the status tells the unpublished papers, listed in the view of the managers of the journal
        $this->assertSame([Paper::STATUS_PUBLISHED, Paper::STATUS_SUBMITTED], array_column($data['papers'], 'status'));
    }
}
