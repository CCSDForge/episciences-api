<?php

namespace App\Serializer\Normalizer;

use App\Entity\AbstractVolumeSection;
use App\Entity\EntityIdentifierInterface;
use App\Entity\Paper;
use App\Entity\Review;
use App\Entity\User;
use App\Repository\PaperConflictsRepository;
use App\Repository\PapersRepository;
use App\Repository\SectionRepository;
use App\Repository\VolumeRepository;
use App\Resource\Statistic;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionClass;
use ReflectionException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;

class ApiItemNormalizer implements NormalizerInterface, SerializerAwareInterface
{
    use SkolemIriRemoverTrait;

    private SerializerInterface $serializer;

    public function __construct(
        private readonly NormalizerInterface $decorated,
        private readonly EntityManagerInterface $entityManager,
        private readonly PaperConflictsRepository $paperConflictsRepository,
        private readonly ?Security $security = null,
    ) {

    }


    /**
     * @throws ReflectionException
     * @throws ExceptionInterface
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {

        $data = $this->decorated->normalize($object, $format, $context);

        if ($object instanceof User && is_array($data) && is_array($data['userRoles'] ?? null)) {
            $data['userRoles'] = $this->visibleRoles($object, $data['userRoles']);
        }

        if (
            $object instanceof Paper &&
            is_array($data) &&
            array_key_exists('conflicts', $data) &&
            $object->getPaperid() !== null &&
            $object->getConflicts()->isEmpty()
        ) {
            $object->setConflicts($this->paperConflictsRepository->findByPaperId($object->getPaperid()));
            // Without conflict, an empty list: the empty collection would be normalized as a collection of the
            // current operation in JSON-LD (hydra:Collection, with the facets of the list of papers). The conflicts
            // are nested in the paper: normalized as such, by answer then by uid, and not as a collection either
            $data['conflicts'] = $object->getConflicts()->isEmpty()
                ? []
                : $this->serializer->normalize($object->getConflicts(), $format, ['api_sub_level' => true] + $context);
        }

        if (
            $object instanceof AbstractVolumeSection &&
            is_array($data) &&
            new ReflectionClass($object::class)->implementsInterface(EntityIdentifierInterface::class)
        ) {
            /** @var SectionRepository | VolumeRepository $currentRepo */
            $currentRepo = $this->entityManager->getRepository($object::class);
            $committee = $currentRepo->getCommittee($object->getRvid(), $object->getIdentifier());
            $object->setCommittee($committee);
            // already set when the papers are not loaded (e.g. the sections assigned to the board members)
            if ($object->getTotalPublishedArticles() === null) {
                $object->setTotalPublishedArticles();
            }
            $data['committee'] = $object->getCommittee();
            $data[PapersRepository::TOTAL_ARTICLE] = $object->getTotalPublishedArticles();
        }

        // The settings of a journal are only returned to its managers (Review::SETTINGS_SECURITY), which hides the
        // whole property from the other readers. Those get the settings that Episciences already shows to everyone
        // (its footer, its exports and the list of journals of its portal API), read by the front-ends (ISSN, notice).
        // Only on the item (read:Review group), as the full settings.
        if (
            $object instanceof Review &&
            is_array($data) &&
            !array_key_exists('settings', $data) &&
            in_array('read:Review', (array)($context['groups'] ?? []), true)
        ) {
            $data['settings'] = $object->getPublicSettings();
        }

        // A statistic is a value computed from the request filters (journal, years, unit...), not a resource
        // of its own: a blank node, as the other computed objects
        if ($object instanceof Statistic && is_array($data)) {
            unset($data['@id']);
        }

        return $this->removeSkolemIri($data);
    }

    /**
     * The roles of a user in the journal of the token only, as in Episciences (the users of a journal are listed with
     * their roles in this journal); the connected user gets all their own roles (e.g. GET /api/me). Filtered once
     * normalized: the roles of the managed entity are left untouched (orphanRemoval).
     *
     * @param array<mixed> $roles normalized UserRoles
     * @return list<mixed>
     */
    private function visibleRoles(User $user, array $roles): array
    {
        $currentUser = $this->security?->getUser();

        if ($currentUser instanceof User && $user->getUid() !== null && $currentUser->getUid() === $user->getUid()) {
            return array_values($roles);
        }

        $journal = $currentUser instanceof User ? $currentUser->getCurrentJournalID() : null;

        return array_values(array_filter(
            $roles,
            static fn(mixed $role): bool => $journal !== null && is_array($role) && ($role['rvid'] ?? null) === $journal
        ));
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $this->decorated->supportsNormalization($data, $format, $context);
    }

    public function getSupportedTypes(?string $format): array
    {
        return $this->decorated->getSupportedTypes($format);
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        $this->serializer = $serializer;

        if ($this->decorated instanceof SerializerAwareInterface) {
            $this->decorated->setSerializer($serializer);
        }
    }
}
