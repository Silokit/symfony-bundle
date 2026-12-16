<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Channels;

use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\WebhookRequest;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Symfony\Auth\SignInBridge;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A WhatsApp provider's webhook (D60; contracts `/webhooks/channels/{connection_id}`, GET for Meta's handshake,
 * POST for messages and status updates). The route is the application's:
 *
 *     silokit_channels_webhook:
 *         path: /webhooks/channels/{connectionId}
 *         controller: SiloKit\Symfony\Channels\WebhookController
 *         methods: [GET, POST]
 *
 * It must be reachable without a session, a CSRF token or a same-origin check: the provider's signature is the
 * proof, and module-channels checks it. The controller passes the exact bytes received, the provider's own field
 * names (`hub.mode`, not PHP's `hub_mode`) and lowercase headers, and calls receive() as the integration principal
 * of the Silo that owns the connection (`silokit.channels.connections`, else `silokit.channels.silo`). It answers what module-channels answers:
 * 200 once a message is stored, 400 for a forged or misaddressed request (reported to Sniffer Dog). A connection it
 * does not know (not listed, and no owning Silo configured) is 404 without a body. Anything else (the database down) is an error the provider retries.
 */
final class WebhookController
{
    /**
     * @param array<string, string> $connections connection id => Silo id
     * @param string|null $owner the Silo that owns every connection not listed
     */
    public function __construct(
        private readonly Channels $channels,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
        private readonly array $connections,
        private readonly ?string $owner = null,
    ) {
    }

    public function __invoke(Request $request, string $connectionId): Response
    {
        $silo = $this->connections[$connectionId] ?? $this->owner;
        if ($silo === null || preg_match('/^chn_[0-9A-HJKMNP-TV-Z]{26}$/D', $connectionId) !== 1) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }
        $raw = $request->getContent();
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }
        $form = str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'application/x-www-form-urlencoded')
            ? WebhookRequest::parseQuery($raw) : [];
        $answer = $this->channels->receive($this->resolver->resolve($this->bridge->integrationRequest($silo)), Id::of(IdType::Connection, $connectionId),
            new WebhookRequest($request->getMethod(), $headers, WebhookRequest::parseQuery((string) $request->server->get('QUERY_STRING', '')), $raw, $form));

        return new Response($answer->body, $answer->status, ['Content-Type' => $answer->contentType, 'Cache-Control' => 'no-store']);
    }
}
