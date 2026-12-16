<?php

declare(strict_types=1);

namespace App\Tests\Unit\State;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Paper;
use App\Repository\PapersRepository;
use App\State\PaperItemProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A paper version the user may not read leads to the published version of the paper, as the redirection of
 * Episciences (redirectFromUnpublishedVersion() in the gpl); both readings go through the Doctrine item provider.
 */
class PaperItemProviderTest extends TestCase
{
    public function testAReadableVersionIsReturnedAsIs(): void
    {
        $paper = new Paper();

        $itemProvider = $this->createMock(ProviderInterface::class);
        $itemProvider->expects($this->once())->method('provide')->with($this->anything(), ['docid' => 10])->willReturn($paper);

        $papersRepository = $this->createMock(PapersRepository::class);
        $papersRepository->expects($this->never())->method('findPublishedDocId');

        $this->assertSame($paper, new PaperItemProvider($itemProvider, $papersRepository)->provide(new Get(), ['docid' => 10]));
    }

    public function testAVersionTheUserMayNotReadLeadsToThePublishedVersion(): void
    {
        $published = new Paper();
        $calls = [];

        $itemProvider = $this->createMock(ProviderInterface::class);
        $itemProvider->expects($this->exactly(2))->method('provide')->willReturnCallback(
            static function ($operation, array $uriVariables) use (&$calls, $published): ?Paper {
                $calls[] = $uriVariables['docid'];

                return $uriVariables['docid'] === 12 ? $published : null;
            }
        );

        $papersRepository = $this->createMock(PapersRepository::class);
        $papersRepository->expects($this->once())->method('findPublishedDocId')->with(10)->willReturn(12);

        $this->assertSame($published, new PaperItemProvider($itemProvider, $papersRepository)->provide(new Get(), ['docid' => '10']));
        // the requested version, then the published one: the access restrictions apply to both
        $this->assertSame(['10', 12], $calls);
    }

    /**
     * The published version is read with the same context: the requested journal (rvcode) applies to it too.
     */
    public function testThePublishedVersionIsReadInTheRequestedJournal(): void
    {
        $contexts = [];

        $itemProvider = $this->createMock(ProviderInterface::class);
        $itemProvider->expects($this->exactly(2))->method('provide')->willReturnCallback(
            static function ($operation, array $uriVariables, array $context) use (&$contexts): ?Paper {
                $contexts[] = $context;

                return null;
            }
        );

        $papersRepository = $this->createStub(PapersRepository::class);
        $papersRepository->method('findPublishedDocId')->willReturn(12);

        $context = ['filters' => ['rvcode' => 'dev']];

        $this->assertNull(new PaperItemProvider($itemProvider, $papersRepository)->provide(new Get(), ['docid' => 10], $context));
        $this->assertSame([$context, $context], $contexts);
    }

    /**
     * No published version, or the published version is the requested one (not readable either): not found
     */
    #[TestWith([null])]
    #[TestWith([10])]
    public function testNotFoundWithoutAnotherPublishedVersion(?int $publishedDocId): void
    {
        $itemProvider = $this->createMock(ProviderInterface::class);
        $itemProvider->expects($this->once())->method('provide')->willReturn(null);

        $papersRepository = $this->createStub(PapersRepository::class);
        $papersRepository->method('findPublishedDocId')->willReturn($publishedDocId);

        $this->assertNull(new PaperItemProvider($itemProvider, $papersRepository)->provide(new Get(), ['docid' => 10]));
    }

    public function testAnIdentifierWhichIsNotAnIntegerIsNotFound(): void
    {
        $itemProvider = $this->createStub(ProviderInterface::class);
        $itemProvider->method('provide')->willReturn(null);

        $papersRepository = $this->createMock(PapersRepository::class);
        $papersRepository->expects($this->never())->method('findPublishedDocId');

        $this->assertNull(new PaperItemProvider($itemProvider, $papersRepository)->provide(new Get(), ['docid' => 'abc']));
    }
}
