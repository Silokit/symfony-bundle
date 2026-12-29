<?php

declare(strict_types=1);

namespace SiloKit\Symfony\DependencyInjection;

use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Contracts\Authentication\Passkeys;
use SiloKit\Contracts\Authentication\PhoneAuthentication;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Database\AppendOnlyExpiry;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\Disclosure;
use SiloKit\Core\Boot\Application;
use SiloKit\Core\Boot\Boot;
use SiloKit\Core\Time\SystemClock;

/**
 * Container factories over Core's booted Application, its public entry point. Only contracts
 * interfaces leave here, so the rest of the bundle never depends on Core internals.
 */
final class CoreServices
{
    public static function boot(string $projectDir, string $runtimeFile): Application
    {
        if (!class_exists(Boot::class)) {
            throw new \LogicException('silokit/module-core is not installed.');
        }
        if (!is_file($runtimeFile)) {
            throw new \LogicException("SiloKit runtime configuration not found: {$runtimeFile}.");
        }
        $runtime = require $runtimeFile; // reads credentials from the environment or a vault, never committed

        return Boot::application($projectDir, $runtime, new SystemClock());
    }

    public static function resolver(Application $app): SiloResolver
    {
        return $app->kernel->resolver();
    }

    public static function authorization(Application $app): Authorization
    {
        return $app->kernel->authorizer();
    }

    /** Reads through Policy's field rules (D71). */
    public static function disclosure(Application $app): Disclosure
    {
        return $app->kernel->disclosure();
    }

    public static function persons(Application $app): PersonDirectory
    {
        return $app->persons ?? throw new \LogicException('This Core has no PERSON directory.');
    }

    /** module-auth's phone sign-in (D52), booted by Core with the application's modules. */
    public static function phone(Application $app, string $siloId): PhoneAuthentication
    {
        $ext = $app->facade($siloId)->extension('auth');
        $phone = property_exists($ext, 'phone') ? $ext->phone : null;

        return $phone instanceof PhoneAuthentication ? $phone : throw new \LogicException('silokit.phone_sign_in needs silokit/module-auth in Core.');
    }

    /** module-auth's agent delegations (D73), when it is configured with auth.agents. */
    public static function agents(Application $app, string $siloId): AgentDelegations
    {
        $ext = $app->facade($siloId)->extension('auth');
        $agents = property_exists($ext, 'agents') ? $ext->agents : null;

        return $agents instanceof AgentDelegations ? $agents : throw new \LogicException('silokit.agents needs silokit/module-auth 0.6 (D73) in Core.');
    }

    /** module-auth's passkeys (D65), when it is configured with auth.passkeys. */
    public static function passkeys(Application $app, string $siloId): Passkeys
    {
        $ext = $app->facade($siloId)->extension('auth');
        $passkeys = property_exists($ext, 'passkeys') ? $ext->passkeys : null;

        return $passkeys instanceof Passkeys ? $passkeys : throw new \LogicException('Passkeys need silokit/module-auth 0.1 with D65 in Core.');
    }

    /** Deletes the expired rows of the application's expiring append-only tables (D70). */
    public static function expiry(Application $app): AppendOnlyExpiry
    {
        return $app->expiry ?? throw new \LogicException('This Core has no append-only expiry (D70 needs silokit/module-core with Silo migration 0007).');
    }

    /** Core's Silo unit of work, for the application's own tables (D53; framework-integration §8). */
    public static function work(Application $app): SiloWork
    {
        return $app->work();
    }
}
