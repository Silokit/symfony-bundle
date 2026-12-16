<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Channels\InboundHandoff;
use SiloKit\Contracts\Channels\WebhookAnswer;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Symfony\Auth\PhoneSignIn;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Channels\InboundWorker;
use SiloKit\Symfony\Channels\WebhookController;
use SiloKit\Symfony\SiloKitBundle;
use SiloKit\Symfony\Tests\Doubles\FakeChannels;
use SiloKit\Symfony\Tests\Doubles\FakePhoneAuthentication;
use SiloKit\Symfony\Tests\Doubles\InMemoryPersonDirectory;
use SiloKit\Symfony\Tests\Doubles\RecordingResolver;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/** WhatsApp in through the bundle (D60): the webhook, the hand-on worker, and signing a sender in by assertion. */
final class ChannelsTest extends TestCase
{
    private const PLATFORM = 'spn_01JFVR8Z00000000000000P1AT';
    private const ZW = 'spn_01JFVR8Z0000000000000000ZW';
    private const META = 'chn_01JFVR8Z000000000000000MET';
    private const TWILIO = 'chn_01JFVR8Z000000000000000TW1';

    private FakeChannels $channels;
    private RecordingResolver $resolver;
    private SignInBridge $bridge;
    private WebhookController $webhook;

    protected function setUp(): void
    {
        $this->channels = new FakeChannels();
        $this->resolver = new RecordingResolver();
        $this->bridge = new SignInBridge(new InMemoryPersonDirectory(), 'rankini', self::PLATFORM, 'SILO-PLATFORM', [], ['SILO-ZW' => self::ZW]);
        $this->webhook = new WebhookController($this->channels, $this->resolver, $this->bridge, [self::META => 'SILO-PLATFORM', self::TWILIO => 'SILO-ZW']);
    }

    public function testMetasPostReachesModuleChannelsAsSignedWithTheOwningSilosIntegrationPrincipal(): void
    {
        $body = '{"object":"whatsapp_business_account","entry":[]}';
        $request = Request::create('/webhooks/channels/' . self::META, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=abc'], $body);
        $response = ($this->webhook)($request, self::META);
        self::assertSame([200, 'ok', 'no-store, private'], [$response->getStatusCode(), $response->getContent(), $response->headers->get('Cache-Control')]);
        [$op, $context, $connection, $received] = $this->channels->calls[0];
        self::assertSame(['receive', self::META, 'SILO-PLATFORM', self::PLATFORM], [$op, $connection->value, $context->siloId->value, $context->principal->servicePrincipalId?->value]);
        self::assertInstanceOf(WebhookRequest::class, $received);
        self::assertSame($body, $received->rawBody, 'the exact bytes Meta signed');
        self::assertSame('sha256=abc', $received->header('X-Hub-Signature-256'));
        self::assertSame([], $received->form);
    }

    public function testMetasHandshakeKeepsDotsAndTwiliosFormKeepsItsNames(): void
    {
        ($this->webhook)(Request::create('/webhooks/channels/' . self::META . '?hub.mode=subscribe&hub.verify_token=t%20k&hub.challenge=1158201444', 'GET'), self::META);
        self::assertSame(['hub.mode' => 'subscribe', 'hub.verify_token' => 't k', 'hub.challenge' => '1158201444'], $this->channels->calls[0][3]->query);

        $form = 'MessageSid=SM1&From=whatsapp%3A%2B263771234567&Body=1+2&NumMedia=0';
        ($this->webhook)(Request::create('/webhooks/channels/' . self::TWILIO, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded; charset=utf-8',
            'HTTP_X_TWILIO_SIGNATURE' => 'sig='], $form), self::TWILIO);
        [, $context, , $received] = $this->channels->calls[1];
        self::assertSame(['MessageSid' => 'SM1', 'From' => 'whatsapp:+263771234567', 'Body' => '1 2', 'NumMedia' => '0'], $received->form);
        self::assertSame(['SILO-ZW', self::ZW], [$context->siloId->value, $context->principal->servicePrincipalId?->value]);
    }

    public function testAnUnknownConnectionIsNotFoundAndARejectionIsPassedOn(): void
    {
        $response = ($this->webhook)(Request::create('/webhooks/channels/chn_01JFVR8Z0000000000000000XX', 'POST', [], [], [], [], '{}'), 'chn_01JFVR8Z0000000000000000XX');
        self::assertSame([404, ''], [$response->getStatusCode(), $response->getContent()]);
        self::assertSame([], $this->channels->calls, 'nothing reached module-channels');

        $this->channels->answer = new WebhookAnswer(400, '');
        self::assertSame(400, ($this->webhook)(Request::create('/x', 'POST', [], [], [], [], '{}'), self::META)->getStatusCode());
    }

    public function testWithAnOwningSiloEveryConnectionGoesThere(): void
    {
        $webhook = new WebhookController($this->channels, $this->resolver, $this->bridge, [self::TWILIO => 'SILO-ZW'], 'SILO-PLATFORM');
        $made = 'chn_01JFVR8Z0000000000000NEW00';
        ($webhook)(Request::create('/x', 'POST', [], [], [], [], '{}'), $made);
        ($webhook)(Request::create('/x', 'POST', [], [], [], [], '{}'), self::TWILIO);
        self::assertSame([[$made, 'SILO-PLATFORM'], [self::TWILIO, 'SILO-ZW']],
            array_map(static fn (array $c): array => [$c[2]->value, $c[1]->siloId->value], $this->channels->calls));
        self::assertSame(404, ($webhook)(Request::create('/x', 'POST'), 'chn_bad')->getStatusCode());

        $worker = new InboundWorker($this->channels, $this->resolver, $this->bridge, new class () implements InboundHandler {
            public function handle(InboundHandoff $handoff): void
            {
            }
        }, [], 'SILO-PLATFORM');
        self::assertSame(2, $worker->handOnDue());
    }

    public function testTheWorkerHandsOnInEverySiloThatOwnsAConnection(): void
    {
        $handler = new class () implements InboundHandler {
            public function handle(InboundHandoff $handoff): void
            {
            }
        };
        $worker = new InboundWorker($this->channels, $this->resolver, $this->bridge, $handler, [self::META => 'SILO-PLATFORM', self::TWILIO => 'SILO-ZW']);
        self::assertSame(4, $worker->handOnDue(limit: 20));
        self::assertSame([['handOnDue', 'SILO-PLATFORM', 20], ['handOnDue', 'SILO-ZW', 20]],
            array_map(static fn (array $c): array => [$c[0], $c[1]->siloId->value, $c[3]], $this->channels->calls));
        self::assertSame($handler, $this->channels->calls[0][2]);
        self::assertSame(1, $worker->purgeClosed('SILO-ZW'));
        $this->expectException(\InvalidArgumentException::class);
        $worker->handOnDue('SILO-OTHER');
    }

    public function testASenderIsSignedInByTheAssertionAsTheIntegrationPrincipal(): void
    {
        $auth = new FakePhoneAuthentication();
        $directory = new InMemoryPersonDirectory();
        $directory->persons[$auth->personId] = ['person_id' => $auth->personId, 'status' => 'active', 'display_name' => '+263 •••• 4567', 'auth_refs' => []];
        $phone = new PhoneSignIn($auth, $this->resolver, new SignInBridge($directory, 'rankini', self::PLATFORM, 'SILO-PLATFORM', [['role' => 'client']], ['SILO-ZW' => self::ZW]));
        $assertion = ['channel' => 'whatsapp', 'phone' => '+263771234567', 'asserted_at' => '2026-12-16T08:00:00Z', 'provider_message_ref' => 'wamid.1'];
        $session = $phone->signInByAssertion($assertion, 'client', 'whatsapp:inb_1', 'SILO-ZW');
        [$op, $caller, $request] = $auth->calls[0];
        self::assertSame(['startSessionByAssertion', self::ZW, 'SILO-ZW'], [$op, $caller->principal->servicePrincipalId?->value, $caller->siloId->value]);
        self::assertSame(['assertion' => $assertion, 'audience' => 'client', 'device_id' => 'whatsapp:inb_1'], $request);
        self::assertSame($auth->personId, $session->signedIn->personId->value);
    }

    public function testChannelsAreWiredOnlyWhenEnabledAndConnectionIdsAreCheckedAtBoot(): void
    {
        $base = ['application_id' => 'rankini', 'integration_principal' => self::PLATFORM, 'silo_id' => 'SILO-PLATFORM'];
        self::assertFalse(self::container($base)->hasDefinition(WebhookController::class));
        $c = self::container($base + ['channels' => ['enabled' => true, 'connections' => [self::META => 'SILO-PLATFORM']]]);
        self::assertTrue($c->getDefinition(WebhookController::class)->isPublic());
        self::assertSame([self::META => 'SILO-PLATFORM'], $c->getDefinition(WebhookController::class)->getArgument(3), 'connection ids keep their underscores');
        self::assertTrue($c->getDefinition(\SiloKit\Contracts\Channels\Channels::class)->isLazy());
        self::assertTrue($c->hasDefinition(InboundWorker::class));
        self::assertSame('SILO-PLATFORM', self::container($base + ['channels' => ['enabled' => true, 'silo' => 'SILO-PLATFORM']])
            ->getDefinition(WebhookController::class)->getArgument(4));
        try {
            self::container($base + ['channels' => ['enabled' => true]]);
            self::fail('No Silo owns the connections.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(\SiloKit\Contracts\Error\SiloKitException::class);
        self::container($base + ['channels' => ['enabled' => true, 'connections' => ['chn_nope' => 'SILO-PLATFORM']]]);
    }

    private static function container(array $config): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.project_dir', sys_get_temp_dir());
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.debug', false);
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = (new SiloKitBundle())->getContainerExtension();
        $builder->registerExtension($extension);
        $extension->load([$config], $builder);

        return $builder;
    }
}
