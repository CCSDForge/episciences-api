<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\State\Pagination\Pagination;
use App\AppConstants;
use App\Service\PaperFullListing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * GET /api/papers/?full=true: at most the default page size (30 papers) per page.
 */
class PaperFullListingTest extends TestCase
{
    private PaperFullListing $paperFullListing;

    protected function setUp(): void
    {
        // Pagination options of the API (config/packages/api_platform.yaml)
        $this->paperFullListing = new PaperFullListing(new Pagination([
            'client_enabled' => true,
            'client_items_per_page' => true,
            'items_per_page' => AppConstants::DEFAULT_ITEM_PER_PAGE,
            'maximum_items_per_page' => AppConstants::MAXIMUM_ITEMS_PER_PAGE,
        ]));
    }

    public function testTheMaximumIsTheDefaultPageSize(): void
    {
        $this->assertSame(AppConstants::DEFAULT_ITEM_PER_PAGE, PaperFullListing::MAX_ITEMS);
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function requestedProvider(): array
    {
        return [
            'absent' => [[], false],
            'true' => [['full' => 'true'], true],
            'one' => [['full' => '1'], true],
            'false' => [['full' => 'false'], false],
            'zero' => [['full' => '0'], false],
            'invalid value (rejected by the validation)' => [['full' => 'abc'], false],
            'list (rejected by the validation)' => [['full' => ['true']], false],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     */
    #[DataProvider('requestedProvider')]
    public function testIsRequested(array $filters, bool $expected): void
    {
        $this->assertSame($expected, PaperFullListing::isRequested($filters));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function acceptedProvider(): array
    {
        return [
            'default page size' => [['full' => 'true', 'sid' => '66']],
            'itemsPerPage of 30' => [['full' => 'true', 'itemsPerPage' => '30']],
            'itemsPerPage below 30' => [['full' => 'true', 'itemsPerPage' => '20']],
            // the page is bounded by the default page size, whatever the number of identifiers
            'more than 30 identifiers' => [['full' => 'true', 'docid' => array_map('strval', range(1, 40))]],
            'pagination enabled' => [['full' => 'true', 'pagination' => 'true']],
            // page size as read by the pagination: (int) of the value
            'itemsPerPage of 30.0' => [['full' => 'true', 'itemsPerPage' => '30.0']],
            'itemsPerPage that is not a number (empty page)' => [['full' => 'true', 'itemsPerPage' => 'abc']],
            // rejected by the validation of the pagination (422)
            'itemsPerPage sent as a list' => [['full' => 'true', 'itemsPerPage' => ['50']]],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     */
    #[DataProvider('acceptedProvider')]
    #[DoesNotPerformAssertions]
    public function testAcceptsAPageOfAtMost30Papers(array $filters): void
    {
        $this->paperFullListing->validate(new GetCollection(), $filters);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badRequestProvider(): array
    {
        return [
            'itemsPerPage above 30' => [['full' => 'true', 'itemsPerPage' => '31'], 'itemsPerPage cannot exceed 30'],
            'itemsPerPage above 30 with identifiers' => [['full' => 'true', 'itemsPerPage' => '50', 'docid' => ['1']], 'itemsPerPage cannot exceed 30'],
            // read as an integer by the pagination
            'itemsPerPage as a decimal' => [['full' => 'true', 'itemsPerPage' => '100.0'], 'itemsPerPage cannot exceed 30'],
            'itemsPerPage in exponent notation' => [['full' => 'true', 'itemsPerPage' => '1e2'], 'itemsPerPage cannot exceed 30'],
            'itemsPerPage with a sign' => [['full' => 'true', 'itemsPerPage' => '+50'], 'itemsPerPage cannot exceed 30'],
            'itemsPerPage above the maximum of the API' => [['full' => 'true', 'itemsPerPage' => '5000'], 'itemsPerPage cannot exceed 30'],
            'pagination disabled' => [['full' => 'true', 'pagination' => 'false', 'itemsPerPage' => '10'], 'pagination cannot be disabled'],
        ];
    }

    /**
     * @param array<string, mixed> $filters
     */
    #[DataProvider('badRequestProvider')]
    public function testRejectsMoreThan30Papers(array $filters, string $message): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage($message);

        $this->paperFullListing->validate(new GetCollection(), $filters);
    }

    /**
     * A negative page size is rejected by the pagination (400, InvalidPaginationSubscriber).
     */
    public function testLeavesANegativeItemsPerPageToThePagination(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->paperFullListing->validate(new GetCollection(), ['full' => 'true', 'itemsPerPage' => '-1']);
    }
}
