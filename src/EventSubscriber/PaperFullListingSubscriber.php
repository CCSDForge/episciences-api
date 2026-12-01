<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Util\RequestParser;
use App\Entity\Paper;
use App\Service\PaperFullListing;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Validates `full=true` on the list of papers before it is read (PaperFullListing), and marks the request so that
 * PaperFullListingContextBuilder serializes the papers with their content.
 */
final readonly class PaperFullListingSubscriber implements EventSubscriberInterface
{
    public function __construct(private PaperFullListing $paperFullListing)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the firewall (8) and the operation resolution (AddFormatListener, 28),
            // before the collection is read (ReadListener, 4)
            KernelEvents::REQUEST => ['onKernelRequest', 5],
        ];
    }

    /**
     * @throws BadRequestHttpException
     */
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $operation = $request->attributes->get('_api_operation');

        if (!$operation instanceof Operation || $operation->getName() !== Paper::COLLECTION_NAME) {
            return;
        }

        // Filters read by API Platform (ReadProvider): the request attribute, or the query string
        $filters = $request->attributes->get('_api_filters');

        if (!is_array($filters)) {
            $queryString = RequestParser::getQueryString($request);
            $filters = $queryString ? RequestParser::parseRequestParams($queryString) : [];
        }

        if (!PaperFullListing::isRequested($filters)) {
            return;
        }

        $this->paperFullListing->validate($operation, $filters);

        $request->attributes->set(PaperFullListing::REQUEST_ATTRIBUTE, true);
    }
}
