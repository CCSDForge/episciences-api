<?php

declare(strict_types=1);

namespace App\Tests\Unit\Serializer;

use ApiPlatform\State\SerializerContextBuilderInterface;
use App\Entity\Paper;
use App\Serializer\PaperFullListingContextBuilder;
use App\Service\PaperFullListing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * GET /api/papers/?full=true: the papers are also serialized with the group of the item.
 */
class PaperFullListingContextBuilderTest extends TestCase
{
    public function testAddsTheItemGroupToAValidatedRequest(): void
    {
        $context = $this->build(Paper::COLLECTION_NAME, true);

        $this->assertSame(['read:Papers', 'read:Paper'], $context['groups']);
    }

    public function testKeepsTheGroupsWithoutFull(): void
    {
        $this->assertSame(['read:Papers'], $this->build(Paper::COLLECTION_NAME, false)['groups']);
    }

    public function testKeepsTheGroupsOfTheOtherOperations(): void
    {
        $this->assertSame(['read:Papers'], $this->build('_api_/volumes/_get_collection', true)['groups']);
    }

    public function testKeepsTheDenormalizationContext(): void
    {
        $this->assertSame(['read:Papers'], $this->build(Paper::COLLECTION_NAME, true, false)['groups']);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $operationName, bool $validated, bool $normalization = true): array
    {
        $decorated = $this->createStub(SerializerContextBuilderInterface::class);
        $decorated->method('createFromRequest')->willReturn(['operation_name' => $operationName, 'groups' => ['read:Papers']]);

        $request = Request::create('/api/papers/?full=true');

        if ($validated) {
            $request->attributes->set(PaperFullListing::REQUEST_ATTRIBUTE, true);
        }

        return new PaperFullListingContextBuilder($decorated)->createFromRequest($request, $normalization);
    }
}
