<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use ApiPlatform\Symfony\EventListener\EventPriorities;
use App\Entity\Paper;
use App\Entity\User;
use App\Repository\PapersRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;

/**
 * Sets the papers of the user returned by GET /api/me and GET /api/users/{uid}: the IRIs of the papers they
 * submitted at least one version of, one by paper (its latest version, see
 * PapersRepository::findLatestDocIdsBySubmitter()), in the journal of the token (in every journal for a token
 * without journal), built from their identifiers only. Loading the papers to render their IRIs read the DOCUMENT of every paper of the user
 * (e.g. 1,432 papers: 12 MB read, 80 MB of memory).
 */
readonly class SetUserPapersSubscriber implements EventSubscriberInterface
{
    /** Normalization groups serializing User::$papers */
    private const array PAPERS_GROUPS = ['read:User', 'read:Me'];

    public function __construct(
        private PapersRepository      $papersRepository,
        private IriConverterInterface $iriConverter,
        private Security              $security
    )
    {
    }

    public function setUserPapers(ViewEvent $event): void
    {
        $user = $event->getControllerResult();
        $operation = $event->getRequest()->attributes->get('_api_operation');

        if (!$user instanceof User || !$operation instanceof Operation || !$this->serializesPapers($operation)) {
            return;
        }

        $tokenUser = $this->security->getUser();
        $rvId = $tokenUser instanceof User ? $tokenUser->getCurrentJournalID() : null;

        $user->setPapers(array_map(
            fn(int $docId): string => $this->iriConverter->getIriFromResource(
                Paper::class,
                UrlGeneratorInterface::ABS_PATH,
                null,
                ['uri_variables' => ['docid' => $docId]]
            ),
            $this->papersRepository->findLatestDocIdsBySubmitter($user->getUid(), $rvId)
        ));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::VIEW => ['setUserPapers', EventPriorities::PRE_SERIALIZE],
        ];
    }

    private function serializesPapers(Operation $operation): bool
    {
        $groups = (array)($operation->getNormalizationContext()[AbstractNormalizer::GROUPS] ?? []);

        return array_intersect(self::PAPERS_GROUPS, $groups) !== [];
    }
}
