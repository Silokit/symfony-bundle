<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Doubles;

use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identifier\SiloId;

final class Contexts
{
    public static function integrationRequest(string $silo = 'SILO-SHOP'): \SiloKit\Contracts\Context\AuthenticatedRequest
    {
        return new \SiloKit\Contracts\Context\AuthenticatedRequest(Principal::service(Id::generate(IdType::ServicePrincipal)), Id::generate(IdType::Request),
            Id::generate(IdType::Correlation), self::security(), $silo);
    }

    public static function security(): SecurityContext
    {
        return new SecurityContext(null, null, AuthenticationAssurance::SingleFactor, RiskLevel::Low);
    }

    public static function persona(): Principal
    {
        return Principal::persona(Id::generate(IdType::Person), Id::generate(IdType::Persona));
    }

    public static function context(string $silo = 'SILO-SHOP'): SiloContext
    {
        return new SiloContext(SiloId::of($silo), self::persona(), Id::generate(IdType::Request), Id::generate(IdType::Correlation),
            self::security(), ['buyer'], 'silo_main', new \DateTimeImmutable());
    }
}
