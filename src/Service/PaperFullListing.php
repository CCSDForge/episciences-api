<?php

declare(strict_types=1);

namespace App\Service;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use App\AppConstants;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Rules of the `full` query parameter of the list of papers (GET /api/papers/?full=true): each paper also holds
 * the content of the item (`read:Paper` group: `document`, as GET /api/papers/{docid}), for a bounded number of papers.
 *
 * The list follows the usual pagination, within the default page size (MAX_ITEMS): the default page size or an
 * `itemsPerPage` up to MAX_ITEMS is kept; a greater `itemsPerPage` or a disabled pagination is a bad request (400).
 */
final readonly class PaperFullListing
{
    public const string PARAM = 'full';

    /**
     * Default page size: `full=true` alone is accepted. Tied to it, so that a change of the default page size
     * does not reject `full=true` alone.
     */
    public const int MAX_ITEMS = AppConstants::DEFAULT_ITEM_PER_PAGE;

    /** Request attribute set once the request is validated: the papers are serialized with their content */
    public const string REQUEST_ATTRIBUTE = '_app_papers_full';

    public function __construct(private Pagination $pagination)
    {
    }

    /**
     * @param array<string, mixed> $filters
     */
    public static function isRequested(array $filters): bool
    {
        $value = $filters[self::PARAM] ?? null;

        // A list or an invalid value is rejected by the validation of the parameter (422)
        return is_string($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Checks that a page of the list, `full` being requested, holds at most MAX_ITEMS papers.
     *
     * @param array<string, mixed> $filters
     *
     * @throws BadRequestHttpException more than MAX_ITEMS papers could be returned
     */
    public function validate(Operation $operation, array $filters): void
    {
        if (!$this->pagination->isEnabled($operation, ['filters' => $filters])) {
            throw new BadRequestHttpException(sprintf('With %s=true, the pagination cannot be disabled: at most %d papers are returned per page.', self::PARAM, self::MAX_ITEMS));
        }

        $itemsPerPageParameter = $this->pagination->getOptions()['items_per_page_parameter_name'] ?? 'itemsPerPage';
        $itemsPerPage = $filters[$itemsPerPageParameter] ?? null;

        // Without itemsPerPage, the default page size (MAX_ITEMS); a list or a value that is not an integer
        // is left to the validation of the pagination
        if (is_string($itemsPerPage) && filter_var($itemsPerPage, FILTER_VALIDATE_INT) !== false && (int)$itemsPerPage > self::MAX_ITEMS) {
            throw new BadRequestHttpException(sprintf('With %s=true, %s cannot exceed %d.', self::PARAM, $itemsPerPageParameter, self::MAX_ITEMS));
        }
    }
}
