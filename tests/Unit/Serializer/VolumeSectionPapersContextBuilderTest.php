<?php

declare(strict_types=1);

namespace App\Tests\Unit\Serializer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\State\SerializerContextBuilderInterface;
use App\OpenApi\QueryParameters;
use App\Entity\Paper;
use App\Entity\Section;
use App\Entity\Volume;
use App\Serializer\VolumeSectionPapersContextBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraints\Choice;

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
     * @return array<string, array{class-string}>
     */
    public static function resourceProvider(): array
    {
        return [
            'volumes' => [Volume::class],
            'sections' => [Section::class],
        ];
    }

    /**
     * A value other than a boolean is rejected (422) by the QueryParameter of each operation, not by the builder.
     *
     * @param class-string $resourceClass
     */
    #[DataProvider('resourceProvider')]
    public function testEachOperationValidatesTheParameter(string $resourceClass): void
    {
        $operations = [];

        // Volume declares its item and collection operations in two ApiResource
        foreach (new \ReflectionClass($resourceClass)->getAttributes(ApiResource::class) as $attribute) {
            foreach ($attribute->newInstance()->getOperations() ?? [] as $operation) {
                $operations[] = $operation;
            }
        }

        $this->assertCount(2, $operations); // Get and GetCollection

        foreach ($operations as $operation) {
            $parameter = $operation->getParameters()?->get(Section::PAPERS_PARAM, QueryParameter::class);
            $this->assertInstanceOf(QueryParameter::class, $parameter, sprintf('%s: no "papers" parameter', $operation::class));

            $choices = array_values(array_filter($parameter->getConstraints() ?? [], static fn($constraint): bool => $constraint instanceof Choice));
            $this->assertCount(1, $choices);
            $this->assertSame(QueryParameters::BOOLEAN_VALUES, $choices[0]->choices);
        }
    }

    /**
     * @param class-string $resourceClass
     * @param array<string, mixed> $decoratedContext
     * @return array<string, mixed>
     */
    private function build(string $query, string $resourceClass = Section::class, bool $normalization = true, array $decoratedContext = []): array
    {
        // the path is not read: the resource comes from the context of the decorated builder
        $decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $decorated->method('createFromRequest')->willReturn(['resource_class' => $resourceClass, ...$decoratedContext]);

        return new VolumeSectionPapersContextBuilder($decorated)->createFromRequest(Request::create('/?' . $query), $normalization);
    }
}
