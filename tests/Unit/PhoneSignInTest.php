<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Symfony\Auth\PasskeySignIn;
use SiloKit\Symfony\Auth\PhoneSignIn;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Http\AccessTokenPrincipal;
use SiloKit\Symfony\Http\PhoneSessionStore;
use SiloKit\Symfony\Tests\Doubles\FakePasskeys;
use SiloKit\Symfony\Tests\Doubles\FakePhoneAuthentication;
use SiloKit\Symfony\Tests\Doubles\InMemoryPersonDirectory;
use SiloKit\Symfony\Tests\Doubles\RecordingResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** Phone sign-in through module-auth (D52): the calls the bundle makes, and the request principal it gives back. */
final class PhoneSignInTest extends TestCase
{
    private const ZA = 'spn_01JFVR8Z0000000000000000ZA';
    private const ZW = 'spn_01JFVR8Z0000000000000000ZW';

    private FakePhoneAuthentication $auth;
    private RecordingResolver $resolver;
    private InMemoryPersonDirectory $directory;
    private PhoneSignIn $phone;
    private FakePasskeys $fakePasskeys;
    private PasskeySignIn $passkeys;

    protected function setUp(): void
    {
        $this->auth = new FakePhoneAuthentication();
        $this->resolver = new RecordingResolver();
        $this->directory = new InMemoryPersonDirectory();
        // module-auth creates the PERSON at the first verified code; the bundle only reads it.
        $this->directory->persons[$this->auth->personId] = ['person_id' => $this->auth->personId, 'status' => 'active', 'display_name' => '+263 •••• 4567', 'auth_refs' => []];
        $bridge = new SignInBridge($this->directory, 'shop', self::ZA, 'SILO-ZA', [['role' => 'client']], ['SILO-ZW' => self::ZW]);
        $this->phone = new PhoneSignIn($this->auth, $this->resolver, $bridge);
        $this->fakePasskeys = new FakePasskeys();
        $this->passkeys = new PasskeySignIn($this->fakePasskeys, $this->resolver, $bridge);
    }

    public function testAnAdminSignsInWithTheCodeThenAPasskeyBoundToThatSignIn(): void
    {
        $grant = $this->phone->verify('chl_01J00000000000000000000001', '4821')['grant'];
        $options = $this->passkeys->signInOptions($grant, 'admin', 'web', 'SILO-ZW');
        [$op, $caller, $request] = $this->fakePasskeys->calls[0];
        self::assertSame(['beginAssertion', self::ZW], [$op, $caller->principal->servicePrincipalId?->value]);
        self::assertSame(['purpose' => 'sign_in', 'grant' => 'grt_x', 'binding' => ['action' => 'auth.sign_in', 'channel' => 'web', 'audience' => 'admin']], $request);
        $proof = $this->passkeys->prove($options['challenge_id'], ['id' => 'cred'], 'SILO-ZW');
        self::assertSame(['challenge_id' => 'pkc_01J00000000000000000000002', 'credential' => ['id' => 'cred']], $this->fakePasskeys->calls[1][2]);
        $this->phone->signIn($grant, 'admin', 'web', 'device-1', null, 'SILO-ZW', $proof['grant']);
        self::assertSame(['grant' => 'grt_x', 'audience' => 'admin', 'channel' => 'web', 'device_id' => 'device-1', 'passkey_grant' => $proof['grant']],
            $this->auth->calls[1][2]);
    }

    public function testPasskeysAreAddedAndRemovedWithTheRightProof(): void
    {
        $sid = 'ses_01J00000000000000000000001';
        $options = $this->passkeys->registrationOptions($sid);
        $this->passkeys->register($options['challenge_id'], $sid, 'Laptop', ['id' => 'cred'], 'pke_' . str_repeat('e', 43));
        self::assertSame(['challenge_id' => 'pkc_01J00000000000000000000001', 'session_id' => $sid, 'name' => 'Laptop', 'credential' => ['id' => 'cred'],
            'enrollment' => 'pke_' . str_repeat('e', 43)], $this->fakePasskeys->calls[1][2]);
        $this->passkeys->stepUpOptions('auth.passkey.revoke', $sid, 'pky_01J00000000000000000000001');
        self::assertSame(['purpose' => 'step_up', 'binding' => ['action' => 'auth.passkey.revoke', 'session_id' => $sid, 'resource_ref' => 'pky_01J00000000000000000000001'],
            'session_id' => $sid], $this->fakePasskeys->calls[2][2]);
        $this->passkeys->revokeOwn($sid, 'pky_01J00000000000000000000001', 'pkg_' . str_repeat('g', 43));
        self::assertSame('revokeOwn', $this->fakePasskeys->calls[3][0]);
        self::assertSame(self::ZA, $this->fakePasskeys->calls[3][1]->principal->servicePrincipalId?->value, 'the default Silo\'s integration');
    }

    public function testACodeIsAskedForAsTheIntegrationOfTheChosenSiloBoundToTheSignIn(): void
    {
        $challenge = $this->phone->sendCode('+263771234567', 'client', 'web', 'SILO-ZW');
        self::assertSame('chl_01J00000000000000000000001', $challenge['challenge_id']);
        [$op, $caller, $request] = $this->auth->calls[0];
        self::assertSame('issueChallenge', $op);
        self::assertSame(self::ZW, $caller->principal->servicePrincipalId?->value, 'the ZW Silo\'s integration principal');
        self::assertSame('SILO-ZW', $caller->siloId->value);
        self::assertSame(['purpose' => 'sign_in', 'binding' => ['action' => 'auth.sign_in', 'channel' => 'web', 'audience' => 'client'],
            'target' => ['phone' => '+263771234567'], 'delivery' => 'sms'], $request);
    }

    public function testSigningInOnboardsThePersonsPersonasOnceAndKeepsTokensOutOfDumps(): void
    {
        $grant = $this->phone->verify('chl_01J00000000000000000000001', '4821')['grant'];
        $signIn = $this->phone->signIn($grant, 'client', 'web', 'device-1', 'ZA');
        self::assertSame(['grant' => 'grt_x', 'audience' => 'client', 'channel' => 'web', 'device_id' => 'device-1', 'ip_country' => 'ZA'], $this->auth->calls[1][2]);
        self::assertTrue($signIn->firstSignIn);
        self::assertFalse($signIn->isHeld());
        self::assertSame($this->auth->personId, $signIn->signedIn->personId->value);
        self::assertSame(['client'], $signIn->signedIn->roles);
        self::assertSame('SILO-ZA', $signIn->signedIn->siloId);
        self::assertStringNotContainsString('rft_secret', print_r($signIn, true));

        $again = $this->phone->signIn($grant, 'client', 'web', 'device-1');
        self::assertSame($signIn->signedIn->as('client')?->personaId?->value, $again->signedIn->as('client')?->personaId?->value);
        self::assertCount(1, $this->directory->personas, 'one PERSONA per role per Silo');

        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        $this->phone->sendCode('+27821234567', 'client', 'web', 'not a silo');
    }

    public function testARecoveryEmailIsProvedByCodeAndBoundToTheSession(): void
    {
        $this->phone->sendRecoveryEmailCode('thandi@example.com', 'ses_01J00000000000000000000001', 'SILO-ZW');
        self::assertSame(['purpose' => 'recovery', 'binding' => ['action' => 'auth.recovery_email.set', 'session_id' => 'ses_01J00000000000000000000001'],
            'target' => ['email' => 'thandi@example.com'], 'delivery' => 'email'], $this->auth->calls[0][2]);
        self::assertSame([self::ZW, 'SILO-ZW'], [$this->auth->calls[0][1]->principal->servicePrincipalId?->value, $this->auth->calls[0][1]->siloId->value]);
        $grant = $this->phone->verify('chl_01J00000000000000000000001', '4821', 'SILO-ZW')['grant'];
        self::assertSame('t***@e***.com', $this->phone->setRecoveryEmail($grant, 'ses_01J00000000000000000000001', 'SILO-ZW')['masked_email']);
        self::assertSame(['grt_x', 'ses_01J00000000000000000000001', null], $this->auth->calls[2][2]);
    }

    public function testReplacingOrRemovingARecoveryEmailTakesACodeToThePhone(): void
    {
        $ses = 'ses_01J00000000000000000000001';
        $this->phone->sendPhoneCode('auth.recovery_email.remove', $ses, 'SILO-ZW');
        self::assertSame(['purpose' => 'step_up', 'binding' => ['action' => 'auth.recovery_email.remove', 'session_id' => $ses],
            'target' => ['session_id' => $ses], 'delivery' => 'sms'], $this->auth->calls[0][2]);
        self::assertSame(['removed_at' => '2026-12-11T10:05:00Z'], $this->phone->removeRecoveryEmail('grt_y', $ses, 'SILO-ZW'));
        self::assertSame(['grt_y', $ses], $this->auth->calls[1][2]);
        $this->phone->setRecoveryEmail('grt_x', $ses, 'SILO-ZW', 'grt_z');
        self::assertSame(['grt_x', $ses, 'grt_z'], $this->auth->calls[2][2], 'the step-up grant goes with the replacement');

        $person = Id::of(IdType::Person, $this->auth->personId);
        self::assertNull($this->phone->recoveryEmail($person, 'SILO-ZW'), 'none set');
        $this->auth->recoveryEmail = ['masked_email' => 't***@e***.com', 'email_fingerprint' => 'hmac-sha256:' . str_repeat('a', 64), 'verified_at' => '2026-12-11T10:00:00Z'];
        self::assertSame('t***@e***.com', $this->phone->recoveryEmail($person, 'SILO-ZW')['masked_email']);
        self::assertSame(self::ZW, $this->auth->calls[4][1]->principal->servicePrincipalId?->value);
    }

    public function testAPhoneIsMatchedOnlyAmongTheCallersCandidates(): void
    {
        $candidates = [$this->auth->personId, 'per_01JFVR8Z00000000000000002E'];
        self::assertNull($this->phone->matchPhone('+263771230001', $candidates, 'rankini:marshal_check', siloId: 'SILO-ZW'));
        self::assertSame(['phone' => '+263771230001', 'candidates' => $candidates, 'purpose' => 'rankini:marshal_check'], $this->auth->calls[0][2]);
        self::assertSame(self::ZW, $this->auth->calls[0][1]->principal->servicePrincipalId?->value);

        $this->auth->matched = $this->auth->personId;
        $asker = 'per_01JFVR8Z00000000000000003E';
        self::assertSame($this->auth->personId, $this->phone->matchPhone('+263771230001', [1 => $this->auth->personId], 'rankini:marshal_check', $asker, 'SILO-ZW'));
        self::assertSame([[$this->auth->personId], $asker], [$this->auth->calls[1][2]['candidates'], $this->auth->calls[1][2]['asker_person_id']]);
    }

    public function testAnApplicationsOwnCodeGoesToAPersonsPhoneAndItsGrantIsSpentWithTheSameBinding(): void
    {
        $person = Id::of(IdType::Person, $this->auth->personId);
        $binding = ['action' => 'shop.handshake.confirm', 'resource_ref' => 'order:ORD-1001', 'amount' => ['amount' => '7500', 'currency' => 'ZAR']];
        $this->phone->sendCodeTo($person, 'shop:handshake', $binding, 'SILO-ZW', 'en-ZW');
        self::assertSame(['purpose' => 'shop:handshake', 'binding' => $binding, 'target' => ['person_id' => $this->auth->personId], 'delivery' => 'sms',
            'locale' => 'en-ZW'], $this->auth->calls[0][2]);
        self::assertSame(self::ZW, $this->auth->calls[0][1]->principal->servicePrincipalId?->value);

        self::assertSame('shop:handshake', $this->phone->consumeGrant('grt_h', 'shop:handshake', $binding, 'SILO-ZW')['purpose']);
        self::assertSame(['consume', ['grt_h', 'shop:handshake', $binding]], [$this->auth->calls[1][0], $this->auth->calls[1][2]]);
        self::assertSame('SILO-ZW', $this->auth->calls[1][1]->siloId->value);
    }

    public function testALanguageSavedEarlierComesBackAtPhoneSignIn(): void
    {
        $grant = $this->phone->verify('chl_01J00000000000000000000001', '4821')['grant'];
        self::assertNull($this->phone->signIn($grant, 'client', 'web', 'device-1')->signedIn->preferredLocale);
        $this->directory->persons[$this->auth->personId]['preferred_locale'] = 'sn-ZW';
        self::assertSame('sn-ZW', $this->phone->signIn($grant, 'client', 'web', 'device-1', null, 'SILO-ZW')->signedIn->preferredLocale);

        $this->directory->persons[$this->auth->personId]['status'] = 'erased';
        $this->expectExceptionObject(new \SiloKit\Contracts\Error\SiloKitException(\SiloKit\Contracts\Error\ErrorCode::PersonaInvalid, 'This PERSON cannot sign in.'));
        $this->phone->signIn($grant, 'client', 'web', 'device-1');
    }

    public function testASignedInBrowserActsAsItsPersonaUntilTheTokenFailsOrTheSessionIsHeld(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $before = $session->getId();
        PhoneSessionStore::store($session, $this->phone->signIn('grt_x', 'client', 'web', 'device-1'));
        self::assertNotSame($before, $session->getId(), 'a new session id at sign-in');

        $request = new Request();
        $request->setSession($session);
        $principals = new AccessTokenPrincipal($this->auth, 'client');
        [$principal, $security] = $principals->principal($request);
        self::assertSame($this->auth->personId, $principal->personId?->value);
        self::assertSame(PhoneSessionStore::read($session)['persona'], $principal->personaId?->value);
        self::assertSame('single_factor', $security->assurance->value);

        self::assertNull((new AccessTokenPrincipal($this->auth, 'admin'))->principal($request), 'a client token is not an admin one');
        PhoneSessionStore::rotate($session, $this->phone->refresh(PhoneSessionStore::read($session)['refresh']));
        self::assertSame('rft_next', PhoneSessionStore::read($session)['refresh']);
        self::assertFalse(PhoneSessionStore::actAs($session, 'marshal'), 'not a role this person has');
        self::assertTrue(PhoneSessionStore::actAs($session, 'client'));

        PhoneSessionStore::forget($session);
        self::assertNull($principals->principal($request), 'signed out');

        $this->auth->status = 'pending';
        PhoneSessionStore::store($session, $this->phone->signIn('grt_x', 'client', 'web', 'device-2'));
        self::assertNull($principals->principal($request), 'held until "was it you?" is answered');
    }

    public function testAnApiClientSendsItsTokenAndPersonaAndNoSessionIsStarted(): void
    {
        $persona = Id::generate(IdType::Persona)->value;
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ok:active', 'HTTP_X_PERSONA_ID' => $persona]);
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);
        [$principal] = (new AccessTokenPrincipal($this->auth, 'client'))->principal($request);
        self::assertSame($persona, $principal->personaId?->value);
        self::assertFalse($session->isStarted());
        self::assertNull((new AccessTokenPrincipal($this->auth, 'client'))->principal(new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer forged',
            'HTTP_X_PERSONA_ID' => $persona])));
        self::assertNull((new AccessTokenPrincipal($this->auth, 'client'))->principal(new Request()), 'anonymous');
    }
}
