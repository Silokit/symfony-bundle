<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Symfony\Http\CurrentContext;
use SiloKit\Symfony\Http\ProblemDetailsListener;
use SiloKit\Symfony\Http\RequestPrincipal;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Tests\Doubles\Contexts;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/** framework-integration §2 (Silo context per request) and §4 (errors keep their contract code). */
final class HttpTest extends TestCase
{
    /** @var list<AuthenticatedRequest> */
    private array $resolved = [];
    private ?array $who = null;
    private ?\Throwable $resolveFails = null;

    private ?string $chosen = null;

    private function listener(): SiloContextListener
    {
        $resolver = new class($this) implements SiloResolver {
            public function __construct(private readonly HttpTest $test)
            {
            }

            public function resolve(AuthenticatedRequest $request, bool $requireLiveMembership = false): SiloContext
            {
                return $this->test->resolve($request);
            }
        };
        $principals = new class($this) implements RequestPrincipal {
            public function __construct(private readonly HttpTest $test)
            {
            }

            public function principal(Request $request): ?array
            {
                return $this->test->who();
            }
        };

        $silos = new class($this) implements \SiloKit\Symfony\Http\RequestSilo {
            public function __construct(private readonly HttpTest $test)
            {
            }

            public function siloId(Request $request): ?string
            {
                return $this->test->chosen();
            }
        };

        return new SiloContextListener($resolver, $principals, 'SILO-SHOP', 'X-Silo-Id', $silos);
    }

    /** @internal */
    public function chosen(): ?string
    {
        return $this->chosen;
    }

    public function testTheApplicationMayChooseEachRequestsSiloAndAHeaderStillComesFirst(): void
    {
        $this->who = [Contexts::persona(), Contexts::security()];
        $this->chosen = 'SILO-ZW';
        ($this->listener())(self::event(new Request()));
        ($this->listener())(self::event(new Request(server: ['HTTP_X_SILO_ID' => 'SILO-ZA'])));
        $this->chosen = null;
        ($this->listener())(self::event(new Request()));
        self::assertSame(['SILO-ZW', 'SILO-ZA', 'SILO-SHOP'], array_map(static fn ($r) => $r->requestedSiloId, $this->resolved));
    }

    /** @internal */
    public function resolve(AuthenticatedRequest $request): SiloContext
    {
        $this->resolved[] = $request;
        if ($this->resolveFails !== null) {
            throw $this->resolveFails;
        }

        return Contexts::context($request->requestedSiloId ?? 'SILO-NONE');
    }

    /** @internal */
    public function who(): ?array
    {
        return $this->who;
    }

    private static function event(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        return new RequestEvent(new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                throw new \LogicException();
            }
        }, $request, $type);
    }

    public function testAnAnonymousRequestGetsNoContextAndBusinessCodeCannotPretendOtherwise(): void
    {
        $request = new Request();
        $request->attributes->set(SiloContextListener::ATTRIBUTE, Contexts::context()); // planted before resolution
        ($this->listener())(self::event($request));
        $stack = new RequestStack();
        $stack->push($request);
        self::assertFalse((new CurrentContext($stack))->has());
        self::assertSame([], $this->resolved);
        try {
            (new CurrentContext($stack))->get();
            self::fail('no context');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::SiloContextUnverified, $e->errorCode);
        }
    }

    public function testTheRequestedSiloIsAHintPassedToCoreWithTracingIdsKept(): void
    {
        $this->who = [Contexts::persona(), Contexts::security()];
        $requestId = (string) Id::generate(IdType::Request);
        $request = new Request(server: ['HTTP_X_SILO_ID' => 'SILO-OTHER', 'HTTP_X_REQUEST_ID' => $requestId, 'HTTP_X_CORRELATION_ID' => 'not-an-id']);
        ($this->listener())(self::event($request));
        self::assertSame('SILO-OTHER', $this->resolved[0]->requestedSiloId);
        self::assertSame($requestId, $this->resolved[0]->requestId->value);
        self::assertStringStartsWith('cor_', $this->resolved[0]->correlationId->value, 'a malformed id is replaced');
        $stack = new RequestStack();
        $stack->push($request);
        self::assertSame('SILO-OTHER', (new CurrentContext($stack))->get()->siloId->value);
        $assistant = (new CurrentContext($stack))->forAssistant();
        self::assertSame(['SILO-OTHER', 'assistant'], [$assistant->siloId->value, $assistant->security->initiatedVia->value], 'D64');
        self::assertSame('direct', (new CurrentContext($stack))->get()->security->initiatedVia->value, 'the request keeps its own context');

        $default = new Request();
        ($this->listener())(self::event($default));
        self::assertSame('SILO-SHOP', $this->resolved[1]->requestedSiloId);
        ($this->listener())(self::event(new Request(), HttpKernelInterface::SUB_REQUEST));
        self::assertCount(2, $this->resolved, 'sub-requests are not resolved again');
    }

    public function testAResolutionFailureEndsTheRequestAndIsNeverRetriedElsewhere(): void
    {
        $this->who = [Contexts::persona(), Contexts::security()];
        $this->resolveFails = new SiloKitException(ErrorCode::SiloAccessDenied, 'no');
        $request = new Request(server: ['HTTP_X_SILO_ID' => 'SILO-OTHER']);
        try {
            ($this->listener())(self::event($request));
            self::fail('resolved');
        } catch (SiloKitException $e) {
            self::assertSame(ErrorCode::SiloAccessDenied, $e->errorCode);
        }
        self::assertCount(1, $this->resolved);
        self::assertFalse($request->attributes->has(SiloContextListener::ATTRIBUTE));
    }

    public function testCoreErrorsAreProblemJsonWithTheirCodeAndNoInternalText(): void
    {
        $request = new Request();
        ($this->listener())(self::event($request));
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                throw new \LogicException();
            }
        };
        foreach ([[ErrorCode::PolicyDenied, 403], [ErrorCode::ProviderOutcomeUnknown, null]] as [$code, $status]) {
            $event = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new SiloKitException($code, 'secret internal detail'));
            (new ProblemDetailsListener())($event);
            $body = json_decode((string) $event->getResponse()?->getContent(), true);
            self::assertSame($code->value, $body['code']);
            self::assertSame($code->httpStatus(), $event->getResponse()->getStatusCode());
            if ($status !== null) {
                self::assertSame($status, $event->getResponse()->getStatusCode());
            }
            self::assertSame('application/problem+json', $event->getResponse()->headers->get('Content-Type'));
            self::assertSame('en', $event->getResponse()->headers->get('Content-Language'), 'Core titles are English until they have catalogues');
            self::assertStringNotContainsString('secret internal detail', (string) $event->getResponse()->getContent());
            self::assertSame($request->attributes->get(SiloContextListener::REQUEST_ID)->value, $body['request_id']);
        }
        $other = new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('app error'));
        (new ProblemDetailsListener())($other);
        self::assertNull($other->getResponse(), "the application's own errors keep its own handling");
    }
}
