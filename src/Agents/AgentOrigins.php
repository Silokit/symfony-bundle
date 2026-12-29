<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Agents;

/**
 * `silokit.agents.issuer` and `resource` (D73). The issuer is the application's origin and the resource an absolute
 * URL, both https, except http on a loopback host (localhost, 127.0.0.1, [::1]), which no outside agent can reach.
 * The extension checks literal values when the container is built. Values from `%env()%` are checked here, when a
 * service first needs them, so each deployment can set its own origin.
 */
final class AgentOrigins
{
    private const ORIGIN = '~^(?:https://[^/?#\s@]+|http://(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?)$~D';
    private const URL = '~^(?:https://[^/?#\s@]+|http://(?:localhost|127\.0\.0\.1|\[::1\])(?::\d{1,5})?)(?:/\S*)?$~D';

    /** @throws \InvalidArgumentException an issuer that is not an https origin (or loopback http) */
    public static function issuer(string $issuer): string
    {
        $issuer = rtrim($issuer, '/');
        if (preg_match(self::ORIGIN, $issuer) !== 1) {
            throw new \InvalidArgumentException('silokit.agents.issuer is the application\'s https origin, such as https://shop.example.');
        }

        return $issuer;
    }

    /** @throws \InvalidArgumentException a resource that is not an https URL (or loopback http) */
    public static function resource(?string $resource, string $issuer): string
    {
        if ($resource === null) {
            return self::issuer($issuer);
        }
        if (preg_match(self::URL, $resource) !== 1) {
            throw new \InvalidArgumentException('silokit.agents.resource is an https URL.');
        }

        return $resource;
    }

    /** The RFC 9728 metadata URL a 401 names (MC4). */
    public static function resourceMetadata(string $issuer): string
    {
        return self::issuer($issuer) . '/.well-known/oauth-protected-resource';
    }

    /** Whether a config value is still a `%env()%` placeholder at build time, so it is checked when first used. */
    public static function fromEnv(?string $value): bool
    {
        return $value !== null && (preg_match('~env_[a-f0-9]{16}_~', $value) === 1 || str_contains($value, '%env('));
    }
}
