<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Identity;

use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Identity\PersonEraser;
use SiloKit\Symfony\Auth\SignInBridge;

/**
 * Applies ordered PERSON erasures (D68): every unapplied tombstone, in the Hub and each Silo, then the final Hub step,
 * as the integration principal of the bundle's Silo (the operator; Core builds its contexts for other Silos). Run it
 * from the scheduler or `silokit:erasure:apply`, after an order and every few minutes: a failing eraser leaves its
 * tombstone for the next run, and an erasure open for a day is signalled. Safe to repeat.
 *
 * The application's own erasers are its services implementing SiloKit\Contracts\Identity\PersonEraser (autoconfigured
 * with the tag `silokit.person_eraser`); they are registered with Core's PersonErasures here, before the first apply.
 */
final class PersonErasureWorker
{
    private bool $registered = false;

    /**
     * @param \Closure(): object $application Core's booted Application (silokit.application), booted on first apply
     * @param iterable<PersonEraser> $erasers
     */
    public function __construct(
        private readonly \Closure $application,
        private readonly iterable $erasers,
        private readonly SiloResolver $resolver,
        private readonly SignInBridge $bridge,
    ) {
    }

    /** @return array{applied: int, failed: int, completed: int} */
    public function apply(): array
    {
        $erasures = ($this->application)()->erasures ?? null;
        if (!$erasures instanceof \SiloKit\Core\Identity\PersonErasures) {
            throw new SiloKitException(ErrorCode::ErasureUnavailable, 'PERSON erasure is not wired in this installation.');
        }
        if (!$this->registered) {
            foreach ($this->erasers as $eraser) {
                $erasures->register($eraser);
            }
            $this->registered = true;
        }

        return $erasures->apply($this->resolver->resolve($this->bridge->integrationRequest()));
    }
}
