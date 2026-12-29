<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * RFC 7591 dynamic client registration for agents (D73 AG1). The route is the application's, POST only, with no
 * session or CSRF check (the agent is not signed in):
 *
 *     silokit_agents_register:
 *         path: /oauth/register
 *         controller: SiloKit\Symfony\Agents\RegistrationController
 *         methods: [POST]
 */
final class RegistrationController
{
    public function __construct(private readonly AgentAuthorization $agents)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!\is_array($body)) {
            return self::json(400, ['error' => 'invalid_client_metadata', 'error_description' => 'The body is a JSON object.']);
        }
        try {
            return self::json(201, $this->agents->register($body));
        } catch (SiloKitException $e) {
            return match ($e->errorCode) {
                ErrorCode::ValidationFailed => self::json(400, ['error' => 'invalid_redirect_uri', 'error_description' => $e->getMessage()]),
                ErrorCode::RateLimited => self::json(429, ['error' => 'slow_down', 'error_description' => 'Too many registrations. Try again later.']),
                default => throw $e,
            };
        }
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
