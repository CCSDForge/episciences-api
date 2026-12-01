<?php

declare(strict_types=1);

namespace App\Tests\Unit\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Entity\Paper;
use App\Entity\Section;
use App\Entity\Volume;
use App\Serializer\VolumeSectionPapersContextBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * GET /api/volumes and /api/sections with papers=false: the papers are not serialized.
 */
class VolumeSectionPapersContextBuilderTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function excludedProvider(): array
    {
        return [
            'false' => ['papers=false'],
            'zero' => ['papers=0'],
        ];
    }

    #[DataProvider('excludedProvider')]
    public function testIgnoresThePapersOfTheSections(string $query): void
    {
        $this->assertSame(['papers'], $this->build($query)['ignored_attributes']);
    }

    #[DataProvider('excludedProvider')]
    public function testIgnoresThePapersOfTheVolumes(string $query): void
    {
        $this->assertSame(['papers'], $this->build($query, Volume::class)['ignored_attributes']);
    }

    public function testKeepsTheIgnoredAttributesOfTheContext(): void
    {
        $context = $this->build('papers=false', Section::class, true, ['ignored_attributes' => ['settings']]);

        $this->assertSame(['settings', 'papers'], $context['ignored_attributes']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keptProvider(): array
    {
        return [
            'no parameter' => [''],
            'true' => ['papers=true'],
            'one' => ['papers=1'],
            // rejected by the validation of the parameter (422)
            'invalid value' => ['papers=abc'],
            'list' => ['papers%5B%5D=false'],
        ];
    }

    #[DataProvider('keptProvider')]
    public function testKeepsThePapers(string $query): void
    {
        $this->assertArrayNotHasKey('ignored_attributes', $this->build($query));
    }

    public function testKeepsThePapersOfTheOtherResources(): void
    {
        $this->assertArrayNotHasKey('ignored_attributes', $this->build('papers=false', Paper::class));
    }

    public function testKeepsTheDenormalizationContext(): void
    {
        $this->assertArrayNotHasKey('ignored_attributes', $this->build('papers=false', Section::class, false));
    }

    /**
     * @param class-string $resourceClass
     * @param array<string, mixed> $decoratedContext
     * @return array<string, mixed>
     */
    private function build(string $query, string $resourceClass = Section::class, bool $normalization = true, array $decoratedContext = []): array
    {
        $decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $decorated->method('createFromRequest')->willReturn(['resource_class' => $resourceClass, ...$decoratedContext]);

        return new VolumeSectionPapersContextBuilder($decorated)->createFromRequest(Request::create('/api/sections/1?' . $query), $normalization);
    }
}
