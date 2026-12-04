<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Security;

use SiloKit\Contracts\Error\ErrorCode;
use SiloKit\Contracts\Error\SiloKitException;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\PolicyRequest;
use SiloKit\Symfony\Http\CurrentContext;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Policy through Symfony's `is_granted()` (framework-integration §3). Attribute
 * `silokit:<ACTION>:<resource_type>`; subject null, a resource id, or `PolicySubject`. Every vote calls
 * Core's Authorization (Policy + Audit) and nothing else; a framework role never stands in for it.
 * Policy denials are audited by Core and vote DENIED. Without a verified Silo context the vote is
 * DENIED. Any other failure propagates, so nothing is allowed by accident.
 */
final class SiloKitVoter implements VoterInterface
{
    private const ATTRIBUTE = '/^silokit:([A-Z][A-Z_]{1,63}):([a-z][a-z0-9_]{1,63})$/D';

    public function __construct(private readonly Authorization $authorization, private readonly CurrentContext $context)
    {
    }

    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
        $result = self::ACCESS_ABSTAIN;
        foreach ($attributes as $attribute) {
            if (!\is_string($attribute) || preg_match(self::ATTRIBUTE, $attribute, $m) !== 1) {
                continue;
            }
            if (!$this->context->has()) {
                return self::ACCESS_DENIED;
            }
            [$id, $attrs, $sensitive] = match (true) {
                $subject instanceof PolicySubject => [$subject->resourceId, $subject->attributes, $subject->sensitive],
                \is_string($subject) || $subject === null => [$subject, [], false],
                default => throw new \InvalidArgumentException('A SiloKit vote takes a resource id or a PolicySubject.'),
            };
            try {
                $this->authorization->authorize(new PolicyRequest($this->context->get(), $m[1], $m[2], $id, $attrs), $sensitive);
            } catch (SiloKitException $e) {
                if ($e->errorCode === ErrorCode::PolicyDenied) {
                    return self::ACCESS_DENIED;
                }
                throw $e;
            }
            $result = self::ACCESS_GRANTED;
        }

        return $result;
    }
}
