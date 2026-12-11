<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Tests\Doubles\InMemoryPersonDirectory;

/** framework-integration §1 and §7 conformance point 1 (one PERSON per auth_ref), against the directory's rules. */
final class SignInBridgeTest extends TestCase
{
    private InMemoryPersonDirectory $directory;

    protected function setUp(): void
    {
        $this->directory = new InMemoryPersonDirectory();
    }

    private function bridge(array $onboarding = [['role' => 'buyer']]): SignInBridge
    {
        return new SignInBridge($this->directory, 'shop', (string) Id::generate(IdType::ServicePrincipal), 'SILO-SHOP', $onboarding,
            ['SILO-ZA' => self::ZA, 'SILO-ZW' => self::ZW]);
    }

    private const ZA = 'spn_01JFVR8Z0000000000000000ZA';
    private const ZW = 'spn_01JFVR8Z0000000000000000ZW';

    public function testFirstSignInCreatesOnePersonWithItsOnboardingPersonaAndLaterSignInsFindIt(): void
    {
        $first = $this->bridge()->signIn('member-1042', 'Thandi', 'password');
        self::assertSame(['buyer'], $first->roles);
        self::assertNotNull($first->as('buyer'));
        self::assertSame($first->personId->value, $first->as('buyer')->personId?->value);
        self::assertSame([['provider' => 'app:shop', 'subject' => 'member-1042']], $this->directory->persons[$first->personId->value]['auth_refs']);

        $again = $this->bridge()->signIn('member-1042', 'Thandi');
        self::assertTrue($first->personId->equals($again->personId));
        self::assertSame($first->as('buyer')->personaId?->value, $again->as('buyer')->personaId?->value);
        self::assertCount(1, $this->directory->persons);
        self::assertCount(1, $this->directory->personas);
        self::assertSame(['service'], array_values(array_unique($this->directory->callers)), 'always as the integration, never as the user');
    }

    public function testTheApplicationChoosesTheSignInSiloAndThePersonStaysOne(): void
    {
        $za = $this->bridge()->signIn('member-7', 'Thandi', null, 'SILO-ZA');
        $zw = $this->bridge()->signIn('member-7', 'Thandi', null, 'SILO-ZW');
        self::assertTrue($za->personId->equals($zw->personId), 'one PERSON, whatever the Silo');
        self::assertSame(['SILO-ZA', 'SILO-ZW'], [$za->siloId, $zw->siloId]);
        self::assertNotSame($za->as('buyer')->personaId?->value, $zw->as('buyer')->personaId?->value, 'a PERSONA per Silo');
        self::assertSame(['SILO-ZA', 'SILO-ZW'], array_column($this->directory->personas, 'silo_id'));
        self::assertSame($zw->as('buyer')->personaId?->value, $this->bridge()->signIn('member-7', 'Thandi', null, 'SILO-ZW')->as('buyer')->personaId?->value);
        self::assertCount(2, $this->directory->personas, 'signing in again onboards nothing twice');
        self::assertSame('SILO-SHOP', $this->bridge()->signIn('member-7', 'Thandi')->siloId, 'none named: the configured Silo');
        self::assertContains(self::ZW, $this->directory->servicePrincipals, 'each Silo\'s calls run as that Silo\'s integration principal');
        self::assertContains(self::ZA, $this->directory->servicePrincipals);
        try {
            $this->bridge()->signIn('member-7', 'Thandi', null, 'SILO-KE');
            self::fail('a Silo without an integration principal');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        $this->bridge()->signIn('member-7', 'Thandi', null, 'not a silo');
    }

    public function testAChosenLanguageIsSavedOnThePersonAndComesBackAtSignIn(): void
    {
        $bridge = $this->bridge();
        $first = $bridge->signIn('member-9', 'Sipho');
        self::assertNull($first->preferredLocale);

        $person = $bridge->setPreferredLocale($first->personId, 'ZU-za');
        self::assertSame('zu-ZA', $person['preferred_locale'], 'canonicalized before it is stored');
        self::assertSame('zu-ZA', $bridge->signIn('member-9', 'Sipho')->preferredLocale);
        $bridge->setPreferredLocale($first->personId, 'en');
        self::assertSame('en', $bridge->signIn('member-9', 'Sipho')->preferredLocale, 'a second change is a new change, not a replay');
        $bridge->setPreferredLocale($first->personId, null);
        self::assertNull($bridge->signIn('member-9', 'Sipho')->preferredLocale, 'cleared');
        self::assertSame(['service'], array_values(array_unique($this->directory->callers)), 'as the integration, on the person\'s behalf');

        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        $bridge->setPreferredLocale($first->personId, 'en_GB');
    }

    public function testARacingFirstSignInReplaysTheSameKeyInsteadOfCreatingASecondPerson(): void
    {
        $bridge = $this->bridge();
        // Simulate the race: the other request's create lands between our lookup and our create.
        $first = $bridge->signIn('member-7', 'A');
        unset($this->directory->refs['app:shop|member-7']); // our lookup misses, as it would have before the other commit
        $second = $bridge->signIn('member-7', 'A');
        self::assertTrue($first->personId->equals($second->personId), 'the derived key replays the first creation');
        self::assertCount(1, $this->directory->persons);
    }

    public function testNewOnboardingRolesAreAddedOnceAndOtherApplicationsUsersAreSeparate(): void
    {
        $this->bridge()->signIn('u1', 'U');
        $both = $this->bridge([['role' => 'buyer'], ['role' => 'seller', 'attributes' => ['verified' => false]]])->signIn('u1', 'U');
        self::assertEqualsCanonicalizing(['buyer', 'seller'], $both->roles);
        self::assertCount(2, $this->directory->personas);

        $other = new SignInBridge($this->directory, 'clinic', (string) Id::generate(IdType::ServicePrincipal), 'SILO-SHOP', [['role' => 'buyer']]);
        self::assertFalse($other->signIn('u1', 'U')->personId->equals($both->personId), 'app:clinic u1 is not app:shop u1');
    }

    public function testTheSubjectIsAnOpaqueIdNeverAnEmailOrPhone(): void
    {
        foreach (['thandi@example.com', '+27 82 555 0101'] as $subject) {
            try {
                $this->bridge()->signIn($subject, 'T');
                self::fail("accepted {$subject}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame([], $this->directory->persons);
    }

    public function testAnInactivePersonCannotSignIn(): void
    {
        $person = $this->bridge()->signIn('u9', 'U');
        $this->directory->persons[$person->personId->value]['status'] = 'suspended';
        $this->expectException(\SiloKit\Contracts\Error\SiloKitException::class);
        $this->bridge()->signIn('u9', 'U');
    }
}
