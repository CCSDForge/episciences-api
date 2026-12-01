<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use App\Entity\Paper;
use App\EventSubscriber\PaperFullListingSubscriber;
use App\Service\PaperFullListing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * GET /api/papers/?full=true is validated before the list is read.
 */
class PaperFullListingSubscriberTest extends TestCase
{
    public function testMarksAValidRequestAndKeepsItsFilters(): void
    {
        foreach (['full=true&itemsPerPage=5&sid=66', 'full=true', 'full=true&docid%5B%5D=2484&docid%5B%5D=2485'] as $query) {
            $request = $this->handle($query);

            $this->assertTrue($request->attributes->get(PaperFullListing::REQUEST_ATTRIBUTE), $query);
            $this->assertNull($request->attributes->get('_api_filters'), 'Unchanged filters: read from the query string');
        }
    }

    public function testRejectsMoreThan30Papers(): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->handle('full=true&itemsPerPage=31');
    }

    public function testReadsTheFiltersOfTheRequestAttribute(): void
    {
        $request = Request::create('/api/papers/?full=true');
        $request->attributes->set('_api_operation', new GetCollection(name: Paper::COLLECTION_NAME));
        $request->attributes->set('_api_filters', ['full' => 'true', 'itemsPerPage' => '50']);

        $this->expectException(BadRequestHttpException::class);

        $this->createSubscriber()->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    public function testIgnoresTheRequestWithoutFull(): void
    {
        $request = $this->handle('full=false');

        $this->assertFalse($request->attributes->has(PaperFullListing::REQUEST_ATTRIBUTE));
        $this->assertNull($request->attributes->get('_api_filters'));
    }

    public function testIgnoresTheOtherOperations(): void
    {
        foreach ([new GetCollection(name: '_api_/volumes/_get_collection'), new Get(name: '_api_/papers/{docid}_get')] as $operation) {
            $request = $this->handle('full=true', $operation);

            $this->assertFalse($request->attributes->has(PaperFullListing::REQUEST_ATTRIBUTE));
        }
    }

    private function handle(string $query, ?Operation $operation = null): Request
    {
        $request = Request::create('/api/papers/?' . $query);
        $request->attributes->set('_api_operation', $operation ?? new GetCollection(name: Paper::COLLECTION_NAME));

        $this->createSubscriber()->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    private function createSubscriber(): PaperFullListingSubscriber
    {
        return new PaperFullListingSubscriber(new PaperFullListing(new Pagination(['client_enabled' => true, 'client_items_per_page' => true])));
    }
}
