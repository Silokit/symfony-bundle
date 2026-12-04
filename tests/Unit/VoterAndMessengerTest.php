<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Event\BrokerPublisher;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\Effect;
use SiloKit\Contracts\Policy\PolicyDecision;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Symfony\Http\CurrentContext;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Messenger\MessengerBrokerPublisher;
use SiloKit\Symfony\Messenger\SiloKitEventHandler;
use SiloKit\Symfony\Messenger\SiloKitEventMessage;
use SiloKit\Symfony\Security\PolicySubject;
use SiloKit\Symfony\Security\SiloKitVoter;
use SiloKit\Symfony\Tests\Doubles\Contexts;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/** framework-integration §3 (a framework-native path that calls Core and nothing else) and §5 (outbox to the bus). */
final class VoterAndMessengerTest extends TestCase
{
    /** @var list<array{0: PolicyRequest, 1: bool}> */
    public array $asked = [];
    public bool $deny = false;

    private function voter(bool $withContext = true): SiloKitVoter
    {
        $request = new Request();
        if ($withContext) {
            $request->attributes->set(SiloContextListener::ATTRIBUTE, Contexts::context());
        }
        $stack = new RequestStack();
        $stack->push($request);
        $authorization = new class($this) implements Authorization {
            public function __construct(private readonly VoterAndMessengerTest $test)
            {
            }

            public function authorize(PolicyRequest $request, bool $sensitive = false): PolicyDecision
            {
                $this->test->asked[] = [$request, $sensitive];
                if ($this->test->deny) {
                    throw new SiloKitException(ErrorCode::PolicyDenied, 'denied'); // Core audits it
                }

                return new PolicyDecision(Id::generate(IdType::Decision), Effect::Allow, [], 'allowed');
            }
        };

        return new SiloKitVoter($authorization, new CurrentContext($stack));
    }

    public function testVotesAreCoresPolicyDecisions(): void
    {
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter()->vote(new NullToken(), 'ord_1', ['silokit:CONFIRM:order']));
        [$request, $sensitive] = $this->asked[0];
        self::assertSame(['CONFIRM', 'order', 'ord_1', false], [$request->action, $request->resourceType, $request->resourceId, $sensitive]);

        $this->voter()->vote(new NullToken(), new PolicySubject('esc_1', ['is_owner' => true], true), ['silokit:RELEASE:escrow']);
        self::assertSame([['is_owner' => true], true], [$this->asked[1][0]->attributes, $this->asked[1][1]]);

        $this->deny = true;
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter()->vote(new NullToken(), null, ['silokit:READ:order']));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter(false)->vote(new NullToken(), null, ['silokit:READ:order']), 'no context, no access');
        self::assertCount(3, $this->asked, 'without a context Core is not even asked');
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter()->vote(new NullToken(), null, ['ROLE_ADMIN', 'silokit:lowercase:order']));
    }

    public function testOtherFailuresAreNeverAGrant(): void
    {
        $voter = new SiloKitVoter(new class implements Authorization {
            public function authorize(PolicyRequest $request, bool $sensitive = false): PolicyDecision
            {
                throw new SiloKitException(ErrorCode::AuditUnavailable, 'audit down');
            }
        }, (function (): CurrentContext {
            $r = new Request();
            $r->attributes->set(SiloContextListener::ATTRIBUTE, Contexts::context());
            $s = new RequestStack();
            $s->push($r);

            return new CurrentContext($s);
        })());
        $this->expectException(SiloKitException::class);
        $voter->vote(new NullToken(), null, ['silokit:RELEASE:escrow']);
    }

    public function testTheOutboxReachesTheBusAndTheBusReachesCoresConsumers(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message;

                return new Envelope($message);
            }
        };
        $envelope = ['event_id' => (string) Id::generate(IdType::Event), 'type' => 'OrderCreated'];
        (new MessengerBrokerPublisher($bus))->publish($envelope);
        self::assertInstanceOf(SiloKitEventMessage::class, $bus->sent[0]);
        self::assertSame($envelope, $bus->sent[0]->envelope);

        $consumers = new class implements BrokerPublisher {
            public array $got = [];

            public function publish(array $envelope): void
            {
                $this->got[] = $envelope;
            }
        };
        (new SiloKitEventHandler($consumers))($bus->sent[0]);
        self::assertSame([$envelope], $consumers->got);

        $failing = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('transport down');
            }
        };
        $this->expectException(\RuntimeException::class); // the relay retries, then dead-letters
        (new MessengerBrokerPublisher($failing))->publish($envelope);
    }
}
