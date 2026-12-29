<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Contracts\Localization\Formatter;
use SiloKit\Contracts\Localization\Locales;
use SiloKit\Contracts\Localization\Translator;
use SiloKit\Localization\IcuTranslator;
use SiloKit\Symfony\Localization\ContentLanguageListener;
use SiloKit\Symfony\Localization\LocaleListener;
use SiloKit\Symfony\Localization\SiloKitTranslator;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Http\ProblemDetailsListener;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Security\SiloKitVoter;
use SiloKit\Symfony\SiloKitBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class BundleTest extends TestCase
{
    private static function container(array $config): ContainerBuilder
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('kernel.project_dir', sys_get_temp_dir());
        $builder->setParameter('kernel.environment', 'test');
        $builder->setParameter('kernel.debug', false);
        $builder->setParameter('kernel.build_dir', sys_get_temp_dir());
        $bundle = new SiloKitBundle();
        $bundle->build($builder);
        $extension = $bundle->getContainerExtension();
        $builder->registerExtension($extension);
        $builder->loadFromExtension('silokit', $config);
        $extension->load([$config], $builder);

        return $builder;
    }

    public function testTheBundleWiresCoresInterfacesAndTheFrameworkPaths(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'onboarding' => [['role' => 'buyer']]]);
        foreach ([PersonDirectory::class, SignInBridge::class, SiloContextListener::class, ProblemDetailsListener::class, SiloKitVoter::class,
            \SiloKit\Contracts\Database\SiloWork::class] as $id) {
            self::assertTrue($c->hasDefinition($id), $id);
        }
        self::assertSame([['event' => 'kernel.request', 'priority' => 4]], $c->getDefinition(SiloContextListener::class)->getTag('kernel.event_listener'));
        self::assertTrue($c->getDefinition(SiloKitVoter::class)->hasTag('security.voter'));
        self::assertTrue($c->getDefinition(\SiloKit\Contracts\Database\SiloWork::class)->isLazy(), 'Core boots on first use');
    }

    public function testCoreBootsOnlyWhenARequestNeedsIt(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'runtime_file' => '/nonexistent/runtime.php']);
        $c->register('request_stack', \Symfony\Component\HttpFoundation\RequestStack::class)->setPublic(true);
        $c->register(\SiloKit\Symfony\Http\RequestPrincipal::class, AnonymousOnly::class);
        $c->getDefinition(SiloContextListener::class)->setPublic(true);
        $c->getDefinition(SignInBridge::class)->setPublic(true);
        $c->getDefinition(PersonDirectory::class)->setPublic(true);
        $c->compile();

        $listener = $c->get(SiloContextListener::class); // Core is not booted to build it
        self::assertInstanceOf(SignInBridge::class, $c->get(SignInBridge::class));
        $request = new \Symfony\Component\HttpFoundation\Request();
        $listener(new \Symfony\Component\HttpKernel\Event\RequestEvent(new class implements \Symfony\Component\HttpKernel\HttpKernelInterface {
            public function handle(\Symfony\Component\HttpFoundation\Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response
            {
                throw new \LogicException();
            }
        }, $request, \Symfony\Component\HttpKernel\HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse($request->attributes->has(SiloContextListener::ATTRIBUTE), 'an anonymous request ran without Core');

        $this->expectExceptionMessage('SiloKit runtime configuration not found');
        $c->get(PersonDirectory::class)->personas(\SiloKit\Symfony\Tests\Doubles\Contexts::integrationRequest(), \SiloKit\Contracts\Identifier\Id::generate(\SiloKit\Contracts\Identifier\IdType::Person));
    }

    /** D68: an application's PersonEraser services are tagged and reach the worker; building it boots nothing. */
    public function testTheApplicationsErasersAreTaggedAndHandedToTheWorker(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'runtime_file' => '/nonexistent/runtime.php']);
        $c->register(ShopEraser::class);
        $c->getDefinition(\SiloKit\Symfony\Identity\PersonErasureWorker::class)->setPublic(true);
        $c->compile();
        self::assertTrue($c->getDefinition(ShopEraser::class)->hasTag('silokit.person_eraser'));
        $worker = $c->get(\SiloKit\Symfony\Identity\PersonErasureWorker::class);
        $erasers = (new \ReflectionProperty($worker, 'erasers'))->getValue($worker);
        self::assertSame([ShopEraser::class], array_map(static fn (object $e): string => $e::class, iterator_to_array($erasers, false)));
        $this->expectExceptionMessage('SiloKit runtime configuration not found');
        $worker->apply(); // Core boots only now
    }

    /** D70: Core's AppendOnlyExpiry and `silokit:append-only:expire`; building the command boots nothing. */
    public function testTheAppendOnlyExpiryCommandIsRegistered(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'runtime_file' => '/nonexistent/runtime.php']);
        $console = class_exists(\Symfony\Component\Console\Command\Command::class);
        self::assertSame($console, $c->hasDefinition(\SiloKit\Symfony\Database\ExpireAppendOnlyCommand::class), 'the command only where symfony/console is');
        if ($console) {
            self::assertSame([['command' => 'silokit:append-only:expire']], $c->getDefinition(\SiloKit\Symfony\Database\ExpireAppendOnlyCommand::class)->getTag('console.command'));
        }
        $c->getDefinition(\SiloKit\Contracts\Database\AppendOnlyExpiry::class)->setPublic(true);
        $c->compile();
        $this->expectExceptionMessage('SiloKit runtime configuration not found');
        $c->get(\SiloKit\Contracts\Database\AppendOnlyExpiry::class)->expire(\SiloKit\Symfony\Tests\Doubles\Contexts::context(), 'shop_log'); // Core boots only now
    }

    /** D71: Core's Disclosure is a lazy service; it boots Core only when used. */
    public function testDisclosureIsRegistered(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'runtime_file' => '/nonexistent/runtime.php']);
        $c->getDefinition(\SiloKit\Contracts\Policy\Disclosure::class)->setPublic(true);
        $c->compile();
        $disclosure = $c->get(\SiloKit\Contracts\Policy\Disclosure::class);
        $this->expectExceptionMessage('SiloKit runtime configuration not found');
        $disclosure->disclose(new \SiloKit\Contracts\Policy\PolicyRequest(\SiloKit\Symfony\Tests\Doubles\Contexts::context(), 'READ', 'shop_order', null), []);
    }

    public function testLocalizationIsWiredOnlyWhenEnabled(): void
    {
        $base = ['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP'];
        self::assertFalse(self::container($base)->hasDefinition(LocaleListener::class));

        $c = self::container($base + ['localization' => ['enabled' => true, 'default_locale' => 'en-ZA', 'supported_locales' => ['en-ZA', 'zu']]]);
        foreach ([Locales::class, IcuTranslator::class, Formatter::class, LocaleListener::class, ContentLanguageListener::class, SiloKitTranslator::class] as $id) {
            self::assertTrue($c->hasDefinition($id), $id);
        }
        self::assertSame(IcuTranslator::class, (string) $c->getAlias(Translator::class));
        self::assertSame([['event' => 'kernel.request', 'priority' => 3]], $c->getDefinition(LocaleListener::class)->getTag('kernel.event_listener'),
            'after the Silo context (4)');
        self::assertSame(['en-ZA', ['en-ZA', 'zu'], 'lang', 'locale'], \array_slice($c->getDefinition(LocaleListener::class)->getArguments(), 2));
        self::assertSame('translator', $c->getDefinition(SiloKitTranslator::class)->getDecoratedService()[0]);
    }

    public function testSiloIdsInIntegrationPrincipalsKeepTheirDashes(): void
    {
        $c = self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'integration_principals' => ['SILO-SHOP-ZW' => 'spn_01J00000000000000000000002']]);
        self::assertSame(['SILO-SHOP-ZW' => 'spn_01J00000000000000000000002'], $c->getDefinition(SignInBridge::class)->getArgument(5));
    }

    public function testPhoneSignInIsWiredOnlyWhenEnabled(): void
    {
        $base = ['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP'];
        self::assertFalse(self::container($base)->hasDefinition(\SiloKit\Symfony\Auth\PhoneSignIn::class));

        $c = self::container($base + ['phone_sign_in' => ['enabled' => true, 'audience' => 'client']]);
        foreach ([\SiloKit\Contracts\Authentication\PhoneAuthentication::class, \SiloKit\Symfony\Auth\PhoneSignIn::class,
            \SiloKit\Symfony\Http\AccessTokenPrincipal::class, \SiloKit\Contracts\Authentication\Passkeys::class, \SiloKit\Symfony\Auth\PasskeySignIn::class] as $id) {
            self::assertTrue($c->hasDefinition($id), $id);
        }
        self::assertTrue($c->getDefinition(\SiloKit\Contracts\Authentication\PhoneAuthentication::class)->isLazy(), 'Core boots on first use');
        self::assertSame('client', $c->getDefinition(\SiloKit\Symfony\Http\AccessTokenPrincipal::class)->getArgument(1));
        self::assertTrue($c->getDefinition(\SiloKit\Contracts\Authentication\Passkeys::class)->isLazy(), 'no Core boot until a passkey is used');
        self::assertFileExists(\dirname(__DIR__, 2) . '/public/passkeys.js', 'assets:install publishes it as bundles/silokit/passkeys.js');
    }

    public function testAgentsAreWiredOnlyWhenEnabledAndNeedPhoneSignInAndAnHttpsIssuer(): void
    {
        $base = ['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP'];
        self::assertFalse(self::container($base + ['phone_sign_in' => ['enabled' => true]])->hasDefinition(\SiloKit\Symfony\Agents\AgentAuthorization::class));

        $c = self::container($base + ['phone_sign_in' => ['enabled' => true], 'agents' => ['enabled' => true, 'issuer' => 'https://shop.example']]);
        foreach ([\SiloKit\Contracts\Authentication\AgentDelegations::class, \SiloKit\Symfony\Agents\AgentAuthorization::class,
            \SiloKit\Symfony\Agents\RegistrationController::class, \SiloKit\Symfony\Agents\TokenController::class,
            \SiloKit\Symfony\Agents\MetadataController::class, \SiloKit\Symfony\Http\AgentAccessPrincipal::class] as $id) {
            self::assertTrue($c->hasDefinition($id), $id);
        }
        self::assertTrue($c->getDefinition(\SiloKit\Contracts\Authentication\AgentDelegations::class)->isLazy(), 'Core boots on first use');
        self::assertSame(['authorization' => '/oauth/authorize', 'token' => '/oauth/token', 'registration' => '/oauth/register'],
            $c->getDefinition(\SiloKit\Symfony\Agents\MetadataController::class)->getArgument(2));

        foreach ([['agents' => ['enabled' => true, 'issuer' => 'https://shop.example']], ['phone_sign_in' => ['enabled' => true], 'agents' => ['enabled' => true]],
            ['phone_sign_in' => ['enabled' => true], 'agents' => ['enabled' => true, 'issuer' => 'http://shop.example']]] as $bad) {
            try {
                self::container($base + $bad);
                self::fail('refused at boot: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAnIssuerFromTheEnvironmentIsCheckedWhenFirstUsedAndLoopbackHttpIsAllowed(): void
    {
        $base = ['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'phone_sign_in' => ['enabled' => true]];
        $fromEnv = (new \Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag())->get('env(SHOP_ORIGIN)');
        $c = self::container($base + ['agents' => ['enabled' => true, 'issuer' => $fromEnv, 'resource' => $fromEnv . '/mcp', 'mcp' => ['enabled' => true]]]);
        self::assertSame($fromEnv, $c->getDefinition(\SiloKit\Symfony\Agents\MetadataController::class)->getArgument(1), 'a deployment sets its own origin');
        self::assertSame($fromEnv, $c->getDefinition(\SiloKit\Mcp\McpServer::class)->getArgument(3));

        $c = self::container($base + ['agents' => ['enabled' => true, 'issuer' => 'http://localhost:8088']]);
        self::assertTrue($c->hasDefinition(\SiloKit\Symfony\Agents\MetadataController::class), 'development on loopback http');
    }

    public function testTheMcpEndpointIsWiredWithTheApplicationsTools(): void
    {
        $base = ['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'phone_sign_in' => ['enabled' => true]];
        $agents = ['enabled' => true, 'issuer' => 'https://shop.example', 'resource' => 'https://shop.example/mcp'];
        self::assertFalse(self::container($base + ['agents' => $agents])->hasDefinition(\SiloKit\Mcp\McpServer::class));

        $c = self::container($base + ['agents' => $agents + ['mcp' => ['enabled' => true, 'origins' => ['https://claude.ai']]]]);
        self::assertFalse($c->getDefinition(\SiloKit\Mcp\McpServer::class)->isLazy(), 'a final class cannot be proxied; only the /mcp controller builds it');
        $args = $c->getDefinition(\SiloKit\Mcp\McpServer::class)->getArguments();
        self::assertSame(['https://shop.example', ['https://claude.ai'], 'shop'], [$args[3], $args[4], $args[5]]); // the metadata URL is made at runtime
        self::assertTrue($c->hasDefinition(\SiloKit\Symfony\Mcp\McpController::class));
        self::assertArrayHasKey(\SiloKit\Mcp\McpTool::class, $c->getAutoconfiguredInstanceof(), 'tools are tagged by their interface');

        $this->expectException(\InvalidArgumentException::class); // the resource URL is where the endpoint is
        self::container($base + ['agents' => ['enabled' => true, 'issuer' => 'https://shop.example', 'mcp' => ['enabled' => true]]]);
    }

    public function testABadLocaleConfigurationFailsAtBoot(): void
    {
        $this->expectException(\SiloKit\Contracts\Error\ContractViolation::class);
        self::container(['application_id' => 'shop', 'integration_principal' => 'spn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP',
            'localization' => ['enabled' => true, 'default_locale' => 'fr', 'supported_locales' => ['en']]]);
    }

    public function testAMisconfiguredIntegrationFailsAtBootNotMidRequest(): void
    {
        $this->expectException(\Throwable::class);
        self::container(['application_id' => 'shop', 'integration_principal' => 'psn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP']);
    }
}

/** @internal */
final class AnonymousOnly implements \SiloKit\Symfony\Http\RequestPrincipal
{
    public function principal(\Symfony\Component\HttpFoundation\Request $request): ?array
    {
        return null;
    }
}

final class ShopEraser implements \SiloKit\Contracts\Identity\PersonEraser
{
    public function name(): string
    {
        return 'app:shop';
    }

    public function scope(): string
    {
        return self::SILO;
    }

    public function erase(\SiloKit\Contracts\Database\WorkTransaction $tx, \SiloKit\Contracts\Identity\ErasureSubject $subject): \SiloKit\Contracts\Identity\ErasureReport
    {
        return new \SiloKit\Contracts\Identity\ErasureReport('app:shop');
    }
}
