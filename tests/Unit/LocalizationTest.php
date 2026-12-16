<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Module\Services;
use SiloKit\Localization\IcuTranslator;
use SiloKit\Localization\LocalizationModule;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Localization\ContentLanguageListener;
use SiloKit\Symfony\Localization\LocaleListener;
use SiloKit\Symfony\Localization\LocalizationServices;
use SiloKit\Symfony\Localization\PreferredLocale;
use SiloKit\Symfony\Localization\SiloKitTranslator;
use SiloKit\Symfony\Tests\Doubles\Contexts;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator as SymfonyTranslator;

/** D50: a request's locale, Content-Language, and SiloKit catalogues through Symfony's translator. */
final class LocalizationTest extends TestCase
{
    private const FSI = "\u{2068}";
    private const PDI = "\u{2069}";

    private LocalizationModule $module;
    private IcuTranslator $translator;
    private ?string $preference = null;

    /** The application offers en-ZA (default), zu and en; Silo SILO-ZULU defaults to zu and offers only zu and en. */
    private function boot(): void
    {
        $this->module = self::bootModule();
        $this->translator = LocalizationServices::translator($this->module, LocalizationServices::locales($this->module, self::settings()));
    }

    private function listener(): LocaleListener
    {
        $preferences = new class($this) implements PreferredLocale {
            public function __construct(private readonly LocalizationTest $test)
            {
            }

            public function preferredLocale(Request $request): ?string
            {
                return $this->test->preference();
            }
        };

        return new LocaleListener(LocalizationServices::locales($this->module, self::settings()), $preferences, 'en-ZA', ['en-ZA', 'zu', 'en']);
    }

    /** @internal */
    public function preference(): ?string
    {
        return $this->preference;
    }

    private function resolve(Request $request, ?SiloContext $context = null, int $type = HttpKernelInterface::MAIN_REQUEST): Request
    {
        if ($context !== null) {
            $request->attributes->set(SiloContextListener::ATTRIBUTE, $context);
        }
        ($this->listener())(new RequestEvent($this->kernel(), $request, $type));

        return $request;
    }

    public function testAnAnonymousRequestResolvesAgainstTheApplicationLayer(): void
    {
        $this->boot();

        $r = $this->resolve(self::request('/', [], 'zu-ZA, en;q=0.5'));
        self::assertSame(['locale' => 'zu', 'source' => 'negotiated', 'direction' => 'ltr'], $r->attributes->get(LocaleListener::ATTRIBUTE));
        self::assertSame('zu', $r->getLocale());

        self::assertSame('en', $this->resolve(self::request('/?lang=EN'))->getLocale(), 'explicit, canonicalized');
        self::assertSame('zu', $this->resolve(self::request('/', ['locale' => 'zu']))->getLocale(), 'the cookie');
        self::assertSame('en', $this->resolve(self::request('/?lang=en', ['locale' => 'zu']))->getLocale(), 'the query before the cookie');
        self::assertSame('en-ZA', $this->resolve(self::request('/?lang=fr'))->getLocale(), 'not offered: skipped');
        self::assertSame('en-ZA', $this->resolve(self::request('/?lang[]=zu'))->getLocale(), 'not a string: ignored');
        self::assertSame('en-ZA', $this->resolve(self::request('/?lang=%3Cscript%3E'))->getLocale(), 'malformed: skipped');
        $this->preference = 'zu';
        self::assertSame(['locale' => 'zu', 'source' => 'preference', 'direction' => 'ltr'],
            $this->resolve(self::request('/'))->attributes->get(LocaleListener::ATTRIBUTE));
    }

    public function testWithASiloContextTheSilosSettingsApply(): void
    {
        $this->boot();
        $request = self::request('/', [], 'en-ZA');

        self::assertSame(['locale' => 'en', 'source' => 'negotiated', 'direction' => 'ltr'],
            $this->resolve($request, Contexts::context('SILO-ZULU'))->attributes->get(LocaleListener::ATTRIBUTE), 'en-ZA is not offered there');
        self::assertSame('zu', $this->resolve(self::request('/'), Contexts::context('SILO-ZULU'))->getLocale(), 'the Silo default');
        self::assertSame('en-ZA', $this->resolve(self::request('/'), Contexts::context('SILO-SHOP'))->getLocale());
    }

    public function testAForgedAttributeIsReplacedAndSubRequestsAreLeftAlone(): void
    {
        $this->boot();
        $forged = self::request('/');
        $forged->attributes->set(LocaleListener::ATTRIBUTE, ['locale' => 'fr', 'source' => 'explicit', 'direction' => 'ltr']);
        self::assertSame('en-ZA', $this->resolve($forged)->attributes->get(LocaleListener::ATTRIBUTE)['locale']);

        $sub = $this->resolve(self::request('/?lang=zu'), null, HttpKernelInterface::SUB_REQUEST);
        self::assertFalse($sub->attributes->has(LocaleListener::ATTRIBUTE));
    }

    public function testABadConfigurationFailsAtBoot(): void
    {
        $this->boot();
        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        new LocaleListener(LocalizationServices::locales($this->module, self::settings()), null, 'fr', ['en']);
    }

    public function testResponsesSayTheirLanguageUnlessTheyAlreadyDo(): void
    {
        $this->boot();
        $request = $this->resolve(self::request('/?lang=zu'));
        $response = new Response('x');
        (new ContentLanguageListener())(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame('zu', $response->headers->get('Content-Language'));
        self::assertContains('Accept-Language', $response->getVary());

        $problem = new Response('{}', 404, ['Content-Language' => 'en']);
        (new ContentLanguageListener())(new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $problem));
        self::assertSame('en', $problem->headers->get('Content-Language'), 'a problem response states its own language');

        $none = new Response('x');
        (new ContentLanguageListener())(new ResponseEvent($this->kernel(), self::request('/'), HttpKernelInterface::MAIN_REQUEST, $none));
        self::assertFalse($none->headers->has('Content-Language'), 'nothing resolved, nothing claimed');
    }

    public function testSymfonysTranslatorReadsSiloKitCataloguesAndKeepsItsOwn(): void
    {
        $this->boot();
        $inner = new SymfonyTranslator('en');
        $inner->addLoader('array', new ArrayLoader());
        $inner->addResource('array', ['legacy.title' => 'Old %name%'], 'en');
        $inner->addResource('array', ['app.cart' => 'Validator cart'], 'en', 'validators');
        $stack = new RequestStack();
        $t = new SiloKitTranslator($inner, $this->translator, $this->module->catalogues, $stack, 'en-ZA');

        self::assertSame('Cart', $t->trans('app.cart'), 'no request: the framework translator locale');
        $stack->push($this->resolve(self::request('/?lang=zu')));
        self::assertSame('zu', $t->getLocale());
        self::assertSame('Inqola', $t->trans('app.cart'));
        self::assertSame('Sawubona ' . self::FSI . 'Thandi' . self::PDI, $t->trans('app.hello', ['%name%' => 'Thandi']));
        self::assertSame('Sawubona ' . self::FSI . 'Thandi' . self::PDI, $t->trans('app.hello', ['{name}' => 'Thandi']));
        self::assertSame(self::FSI . '2' . self::PDI . ' items', $t->trans('app.items', ['count' => 2]), 'zu lacks it: en');
        self::assertSame('Hello ' . self::FSI . 'Sipho' . self::PDI, $t->trans('app.hello', ['name' => 'Sipho'], null, 'en_GB'), 'a passed locale wins');
        self::assertSame('Old Thandi', $t->trans('legacy.title', ['%name%' => 'Thandi']), 'not a SiloKit namespace: the framework');
        self::assertSame('Validator cart', $t->trans('app.cart', [], 'validators'), 'another domain: the framework');
        self::assertSame($inner->getCatalogue('en'), $t->getCatalogue('en'));
        $t->setLocale('fr');
        self::assertSame('fr', $inner->getLocale());
    }

    public function testInsideASiloTheSilosDefaultIsOnTheFallbackChain(): void
    {
        $this->boot();
        $stack = new RequestStack();
        $t = new SiloKitTranslator(new SymfonyTranslator('en'), $this->translator, $this->module->catalogues, $stack, 'en-ZA');
        $request = self::request('/?lang=af');
        $request->attributes->set(SiloContextListener::ATTRIBUTE, Contexts::context('SILO-ZULU'));
        $request->attributes->set(LocaleListener::ATTRIBUTE, ['locale' => 'af', 'source' => 'explicit', 'direction' => 'ltr']);
        $stack->push($request);

        self::assertSame('Inqola', $t->trans('app.cart'), 'af → zu (the Silo default) → en');
        $stack->pop();
        $stack->push(self::request('/'));
        self::assertSame('Trolley', $t->trans('app.cart', [], null, 'af'), 'no Silo: the application default en-ZA');
    }

    /** Symfony's Request::create() sends Accept-Language en-us by default; a test states the header or sends none. */
    private static function request(string $uri, array $cookies = [], ?string $acceptLanguage = null): Request
    {
        $request = Request::create($uri, 'GET', [], $cookies);
        $request->headers->remove('Accept-Language');
        if ($acceptLanguage !== null) {
            $request->headers->set('Accept-Language', $acceptLanguage);
        }

        return $request;
    }

    private function kernel(): HttpKernelInterface
    {
        return $this->createStub(HttpKernelInterface::class);
    }

    private static function bootModule(): LocalizationModule
    {
        $services = new class implements Services {
            public function config(): array
            {
                return ['catalogue_dirs' => [\dirname(__DIR__) . '/fixtures/catalogues'], 'application_default_locale' => 'en'];
            }

            public function clock(): \SiloKit\Contracts\Time\Clock { throw new \LogicException(); }
            public function work(): \SiloKit\Contracts\Database\SiloWork { throw new \LogicException(); }
            public function authorization(): \SiloKit\Contracts\Policy\Authorization { throw new \LogicException(); }
            public function ownSessionAuthorization(): \SiloKit\Contracts\Policy\Authorization { throw new \LogicException(); }
            public function ownSessionAudit(): \SiloKit\Contracts\Audit\AuditWriter { throw new \LogicException(); }
            public function hub(): \PDO { throw new \LogicException(); }
            public function freezes(): \SiloKit\Contracts\Security\FreezeCheck { throw new \LogicException(); }
            public function signals(): \SiloKit\Contracts\Security\SecuritySignals { throw new \LogicException(); }
            public function recoveryPause(): \SiloKit\Contracts\Recovery\RecoveryPause { throw new \LogicException(); }
            public function approvedChanges(): \SiloKit\Contracts\Change\ApprovedChanges { throw new \LogicException(); }
            public function environment(): string { throw new \LogicException(); }
            public function securityMode(): string { throw new \LogicException(); }
            public function connectionFor(\SiloKit\Contracts\Identifier\SiloId $siloId): string { throw new \LogicException(); }
            public function platformSiloId(): \SiloKit\Contracts\Identifier\SiloId { throw new \LogicException(); }
        };
        $module = LocalizationModule::boot($services);

        return $module instanceof LocalizationModule ? $module : throw new \LogicException();
    }

    private static function settings(): Settings
    {
        return new class implements Settings {
            private const APP = ['localization.default_locale' => 'en-ZA', 'localization.supported_locales' => ['en-ZA', 'zu', 'en']];
            private const SILOS = ['SILO-ZULU' => ['localization.default_locale' => 'zu', 'localization.supported_locales' => ['zu', 'en']]];

            public function value(SiloContext $context, string $key, ?string $scope = null): mixed
            {
                return self::SILOS[$context->siloId->value][$key] ?? self::APP[$key];
            }

            public function setting(SiloContext $context, string $key, ?string $scope = null): array { throw new \LogicException(); }
            public function settings(SiloContext $context, ?string $scope = null): array { throw new \LogicException(); }
            public function versions(SiloContext $context, string $key, ?string $scope = null): array { throw new \LogicException(); }
            public function set(SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException(); }
            public function clear(SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException(); }
            public function setIn(WorkTransaction $tx, SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException(); }
            public function clearIn(WorkTransaction $tx, SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException(); }
            public function rollback(SiloContext $context, array $request, IdempotencyKey $key): array { throw new \LogicException(); }
            public function overrides(SiloContext $context, string $key): array { throw new \LogicException(); }
        };
    }
}
