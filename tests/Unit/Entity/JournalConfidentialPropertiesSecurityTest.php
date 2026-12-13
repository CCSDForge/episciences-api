<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Review;
use App\Entity\Section;
use App\Entity\User;
use App\Entity\Volume;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\ExpressionLanguage;

/**
 * The confidential properties of a journal, volume or section are only returned for the journal of the token:
 * the roles of a token are those of its journal, ROLE_EPIADMIN included (Episciences_Auth::isRoot() in the gpl).
 */
class JournalConfidentialPropertiesSecurityTest extends TestCase
{
    private const int RVID = 3;

    /** Roles with their parents, as the role hierarchy */
    private const array EDITOR = ['ROLE_MEMBER', 'ROLE_EDITOR'];
    private const array SECRETARY = [...self::EDITOR, 'ROLE_SECRETARY'];
    private const array EPIADMIN = [...self::SECRETARY, 'ROLE_ADMINISTRATOR', 'ROLE_CHIEF_EDITOR', 'ROLE_EPIADMIN'];

    /**
     * @return iterable<string, array{list<string>, int|null, bool, bool}> roles, journal of the token, settings, EPI administrator properties
     */
    public static function userProvider(): iterable
    {
        yield 'anonymous' => [[], null, false, false];
        yield 'editor of the journal' => [self::EDITOR, self::RVID, false, false];
        yield 'secretary of the journal' => [self::SECRETARY, self::RVID, true, false];
        yield 'secretary of another journal' => [self::SECRETARY, self::RVID + 1, false, false];
        yield 'EPI administrator of the journal' => [self::EPIADMIN, self::RVID, true, true];
        yield 'EPI administrator of another journal' => [self::EPIADMIN, self::RVID + 1, false, false];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('userProvider')]
    public function testTheSettingsAreOnlyReturnedToTheSecretariesOfTheJournal(array $roles, ?int $tokenJournal, bool $seesSettings): void
    {
        foreach ([$this->journal(), new Volume()->setRvid(self::RVID), new Section()->setRvid(self::RVID)] as $object) {
            self::assertSame($seesSettings, $this->evaluate(Review::SETTINGS_SECURITY, $roles, $tokenJournal, $object), $object::class);
        }
    }

    /**
     * status, creation, piwikid and doiSettings of the journals
     *
     * @param list<string> $roles
     */
    #[DataProvider('userProvider')]
    public function testTheEpiAdminPropertiesAreOnlyReturnedToTheEpiAdministratorsOfTheJournal(array $roles, ?int $tokenJournal, bool $seesSettings, bool $seesEpiAdminProperties): void
    {
        self::assertSame($seesEpiAdminProperties, $this->evaluate(Review::EPIADMIN_SECURITY, $roles, $tokenJournal, $this->journal()));
    }

    private function journal(): Review
    {
        $journal = $this->createStub(Review::class);
        $journal->method('getRvid')->willReturn(self::RVID);

        return $journal;
    }

    /**
     * @param list<string> $roles
     */
    private function evaluate(string $expression, array $roles, ?int $tokenJournal, object $object): mixed
    {
        $user = null;

        if ($tokenJournal !== null) {
            $user = new User();
            $user->setCurrentJournalID($tokenJournal);
        }

        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturnCallback(static fn(string $role): bool => in_array($role, $roles, true));

        return new ExpressionLanguage()->evaluate($expression, ['auth_checker' => $authChecker, 'user' => $user, 'object' => $object]);
    }
}
