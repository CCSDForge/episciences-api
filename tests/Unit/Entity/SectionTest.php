<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use App\AppConstants;
use App\Entity\Paper;
use App\Entity\Section;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Attribute\Groups;

class SectionTest extends TestCase
{
    private function getCollectionOperation(): GetCollection
    {
        $attributes = (new \ReflectionClass(Section::class))->getAttributes(ApiResource::class);
        self::assertCount(1, $attributes);

        /** @var ApiResource $resource */
        $resource = $attributes[0]->newInstance();

        foreach ($resource->getOperations() ?? [] as $operation) {
            if ($operation instanceof GetCollection) {
                return $operation;
            }
        }

        self::fail('GetCollection operation not found on Section');
    }

    public function testCollectionIsOrderedByJournalThenPositionAsc(): void
    {
        self::assertSame(
            [
                'rvid' => AppConstants::ORDER_DESC,
                'position' => AppConstants::ORDER_ASC,
                'sid' => AppConstants::ORDER_ASC,
            ],
            $this->getCollectionOperation()->getOrder()
        );
    }

    public function testPositionIsExposedInItemAndCollectionGroups(): void
    {
        $attributes = (new \ReflectionProperty(Section::class, 'position'))->getAttributes(Groups::class);
        self::assertCount(1, $attributes);

        $groups = $attributes[0]->newInstance()->groups;
        $sectionGroups = AppConstants::APP_CONST['normalizationContext']['groups']['section'];

        self::assertContains($sectionGroups['item']['read'][0], $groups);
        self::assertContains($sectionGroups['collection']['read'][0], $groups);
    }

    public function testPositionAccessorsReturnNonNullableInt(): void
    {
        $section = (new Section())->setPosition(4);

        self::assertSame(4, $section->getPosition());
        self::assertSame('int', (string)(new \ReflectionMethod(Section::class, 'getPosition'))->getReturnType());
    }

    /**
     * As the papers of the volumes and Episciences: the obsolete versions of the papers are not listed, whatever
     * their other statuses (a manager of the section reads its unpublished papers), and the counts are unchanged.
     */
    public function testThePapersLeaveOutTheObsoleteVersions(): void
    {
        $section = new Section();

        foreach ([1 => Paper::STATUS_OBSOLETE, 2 => Paper::STATUS_PUBLISHED, 3 => Paper::STATUS_OBSOLETE, 4 => Paper::STATUS_SUBMITTED] as $docId => $status) {
            $section->addPaper(new Paper()->setDocid($docId)->setStatus($status));
        }

        self::assertSame([2, 4], array_map(static fn(Paper $paper): int => $paper->getDocid(), $section->getPapers()->toArray()));
        self::assertSame(1, $section->setTotalPublishedArticles()->getTotalPublishedArticles());
    }
}
