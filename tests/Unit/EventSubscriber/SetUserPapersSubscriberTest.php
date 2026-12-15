<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Symfony\EventListener\EventPriorities;
use App\Entity\Paper;
use App\Entity\User;
use App\EventSubscriber\SetUserPapersSubscriber;
use App\Repository\PapersRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class SetUserPapersSubscriberTest extends TestCase
{
    private PapersRepository&MockObject $papersRepository;
    private Security&MockObject $security;
    private SetUserPapersSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->papersRepository = $this->createMock(PapersRepository::class);
        $this->security = $this->createMock(Security::class);

        $iriConverter = $this->createStub(IriConverterInterface::class);
        $iriConverter->method('getIriFromResource')->willReturnCallback(
            static fn(string $resource, int $referenceType, ?Operation $operation, array $context): string =>
                $resource === Paper::class ? '/api/papers/' . $context['uri_variables']['docid'] : 'unexpected'
        );

        $this->subscriber = new SetUserPapersSubscriber($this->papersRepository, $iriConverter, $this->security);
    }

    public function testItRunsBeforeTheSerialization(): void
    {
        $this->assertSame(
            [KernelEvents::VIEW => ['setUserPapers', EventPriorities::PRE_SERIALIZE]],
            SetUserPapersSubscriber::getSubscribedEvents()
        );
    }

    public function testThePapersAreThoseOfTheJournalOfTheToken(): void
    {
        $this->security->method('getUser')->willReturn($this->user(1, 7)); // e.g. a secretary of journal 7
        $user = $this->user(42);

        $this->papersRepository->expects($this->once())->method('findLatestDocIdsBySubmitter')->with(42, 7)->willReturn([3, 10]);

        $this->subscriber->setUserPapers($this->event($user, ['read:User']));

        $this->assertSame(['/api/papers/3', '/api/papers/10'], $user->getPapers());
    }

    public function testATokenWithoutJournalGetsThePapersOfEveryJournal(): void
    {
        $user = $this->user(42);
        $this->security->method('getUser')->willReturn($this->user(42));

        $this->papersRepository->expects($this->once())->method('findLatestDocIdsBySubmitter')->with(42, null)->willReturn([5]);

        $this->subscriber->setUserPapers($this->event($user, ['read:Me']));

        $this->assertSame(['/api/papers/5'], $user->getPapers());
    }

    public function testAnOperationNotSerializingThePapersReadsNothing(): void
    {
        $user = $this->user(42);
        $this->papersRepository->expects($this->never())->method('findLatestDocIdsBySubmitter');

        $this->subscriber->setUserPapers($this->event($user, ['read:Users'], new GetCollection()));

        $this->assertSame([], $user->getPapers());
    }

    public function testAResultOtherThanAUserIsIgnored(): void
    {
        $this->papersRepository->expects($this->never())->method('findLatestDocIdsBySubmitter');

        $this->subscriber->setUserPapers($this->event(new \stdClass(), ['read:User']));
    }

    private function user(int $uid, ?int $rvId = null): User
    {
        return new User()->setUid($uid)->setCurrentJournalID($rvId);
    }

    /**
     * @param list<string> $groups
     */
    private function event(mixed $result, array $groups, ?Operation $operation = null): ViewEvent
    {
        $request = Request::create('/api/users/42');
        $request->attributes->set('_api_operation', ($operation ?? new Get())->withNormalizationContext(['groups' => $groups]));

        return new ViewEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $result);
    }
}
