<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Channels\WebhookAnswer;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Idempotency\IdempotencyKey;

/** module-channels as the bundle uses it: remembers receive, handOnDue and purgeClosed calls. */
final class FakeChannels implements Channels
{
    /** @var list<array{0: string, 1: SiloContext, 2: mixed, 3: mixed}> */
    public array $calls = [];
    public WebhookAnswer $answer;

    public function __construct()
    {
        $this->answer = new WebhookAnswer(200, 'ok', 'text/plain');
    }

    public function receive(SiloContext $system, Id $connectionId, WebhookRequest $request): WebhookAnswer
    {
        $this->calls[] = ['receive', $system, $connectionId, $request];

        return $this->answer;
    }

    public function handOnDue(SiloContext $context, InboundHandler $handler, int $limit = 50): int
    {
        $this->calls[] = ['handOnDue', $context, $handler, $limit];

        return 2;
    }

    public function purgeClosed(SiloContext $context, int $limit = 500): int
    {
        $this->calls[] = ['purgeClosed', $context, null, $limit];

        return 1;
    }

    public function createConnection(SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException('unused'); }
    public function connection(SiloContext $context, Id $connectionId): array { throw new \LogicException('unused'); }
    public function pause(SiloContext $context, Id $connectionId, string $reason, IdempotencyKey $key): array { throw new \LogicException('unused'); }
    public function resume(SiloContext $context, Id $connectionId, string $reason, IdempotencyKey $key): array { throw new \LogicException('unused'); }
    public function registerTemplate(SiloContext $context, array $template, IdempotencyKey $key): array { throw new \LogicException('unused'); }
    public function setSettings(SiloContext $context, array $settings, IdempotencyKey $key): array { throw new \LogicException('unused'); }
    public function inboundMessage(SiloContext $context, Id $inboundId): array { throw new \LogicException('unused'); }

    public function fetchMedia(SiloContext $context, Id $inboundId): \SiloKit\Contracts\Channels\InboundMedia
    {
        throw new \LogicException('not used');
    }
}
