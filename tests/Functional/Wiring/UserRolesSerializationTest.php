<?php

declare(strict_types=1);

namespace App\Tests\Functional\Wiring;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use App\Entity\User;
use App\Entity\UserRoles;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * The users read by the secretaries of a journal hold their roles in this journal only, as in Episciences; the
 * connected user gets all their own roles. Through the API Platform normalizers, needs no database.
 */
class UserRolesSerializationTest extends KernelTestCase
{
    private const int JOURNAL = 3;
    private const int OTHER_JOURNAL = 5;

    #[TestWith(['jsonld'])]
    #[TestWith(['json'])]
    public function testAnotherUserHoldsTheRolesOfTheJournalOfTheTokenOnly(string $format): void
    {
        $this->assertSame([[self::JOURNAL, 'editor']], $this->normalizedRoles(user: $this->userWithRoles(8), connectedUid: 7, format: $format));
    }

    #[TestWith(['jsonld'])]
    #[TestWith(['json'])]
    public function testTheConnectedUserHoldsAllTheirRoles(string $format): void
    {
        $this->assertSame(
            [[self::JOURNAL, 'editor'], [self::OTHER_JOURNAL, 'chief_editor']],
            $this->normalizedRoles(user: $this->userWithRoles(7), connectedUid: 7, format: $format)
        );
    }

    private function userWithRoles(int $uid): User
    {
        $user = new User();
        $user->setUid($uid);
        $user->addUserRoles(new UserRoles($uid, self::JOURNAL, 'editor'));
        $user->addUserRoles(new UserRoles($uid, self::OTHER_JOURNAL, 'chief_editor'));

        return $user;
    }

    /**
     * @return list<array{0: mixed, 1: mixed}> rvid and roleid of the normalized roles
     */
    private function normalizedRoles(User $user, int $connectedUid, string $format): array
    {
        self::bootKernel();
        $container = static::getContainer();

        $connected = new User();
        $connected->setUid($connectedUid);
        $connected->setCurrentJournalID(self::JOURNAL);
        $connected->setRoles(['ROLE_SECRETARY']);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($connected, 'api', ['ROLE_SECRETARY']));

        $operation = null;

        foreach ($container->get(ResourceMetadataCollectionFactoryInterface::class)->create(User::class) as $resource) {
            foreach ($resource->getOperations() as $candidate) {
                if ($candidate instanceof Get && $candidate->getUriTemplate() === '/users/{uid}{._format}') {
                    $operation = $candidate;
                }
            }
        }

        $this->assertNotNull($operation);

        /** @var NormalizerInterface $serializer */
        $serializer = $container->get('serializer');

        $data = $serializer->normalize($user, $format, $operation->getNormalizationContext() + [
            'operation' => $operation,
            'resource_class' => User::class,
        ]);

        $this->assertIsArray($data);
        $this->assertIsArray($data['userRoles'] ?? null);
        $this->assertTrue(array_is_list($data['userRoles']));

        return array_map(static fn(array $role): array => [$role['rvid'] ?? null, $role['roleid'] ?? null], $data['userRoles']);
    }
}
