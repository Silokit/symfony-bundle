<?php

declare(strict_types=1);

namespace SiloKit\Symfony;

use SiloKit\Contracts\Authentication\Passkeys;
use SiloKit\Contracts\Authentication\PhoneAuthentication;
use SiloKit\Contracts\Channels\Channels;
use SiloKit\Contracts\Channels\InboundHandler;
use SiloKit\Contracts\Configuration\Settings;
use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Database\AppendOnlyExpiry;
use SiloKit\Contracts\Database\SiloWork;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Contracts\Localization\Formatter;
use SiloKit\Contracts\Localization\LocaleRules;
use SiloKit\Contracts\Localization\Locales;
use SiloKit\Contracts\Localization\Translator;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Contracts\Policy\Disclosure;
use SiloKit\Localization\Catalogues;
use SiloKit\Localization\IcuTranslator;
use SiloKit\Localization\LocalizationModule;
use SiloKit\Symfony\Auth\PasskeySignIn;
use SiloKit\Symfony\Auth\PhoneSignIn;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\Channels\ChannelServices;
use SiloKit\Symfony\Channels\InboundWorker;
use SiloKit\Symfony\Channels\WebhookController;
use SiloKit\Symfony\Agents\AgentAuthorization;
use SiloKit\Symfony\Agents\AgentOrigins;
use SiloKit\Symfony\Agents\MetadataController;
use SiloKit\Symfony\Agents\RegistrationController;
use SiloKit\Symfony\Agents\TokenController;
use SiloKit\Symfony\Http\AgentAccessPrincipal;
use SiloKit\Mcp\McpServer;
use SiloKit\Mcp\McpTool;
use SiloKit\Symfony\Mcp\McpController;
use SiloKit\Symfony\Mcp\McpServices;
use SiloKit\Contracts\Authentication\AgentDelegations;
use SiloKit\Symfony\DependencyInjection\CoreServices;
use SiloKit\Symfony\Http\AccessTokenPrincipal;
use SiloKit\Symfony\Database\ExpireAppendOnlyCommand;
use SiloKit\Symfony\Identity\ApplyErasuresCommand;
use SiloKit\Symfony\Identity\PersonErasureWorker;
use SiloKit\Symfony\Identity\TagPersonErasersPass;
use SiloKit\Symfony\Http\CurrentContext;
use SiloKit\Symfony\Http\ProblemDetailsListener;
use SiloKit\Symfony\Http\RequestPrincipal;
use SiloKit\Symfony\Http\RequestSilo;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Localization\ContentLanguageListener;
use SiloKit\Symfony\Localization\LocaleListener;
use SiloKit\Symfony\Localization\LocalizationServices;
use SiloKit\Symfony\Localization\PreferredLocale;
use SiloKit\Symfony\Localization\SiloKitTranslator;
use SiloKit\Symfony\Messenger\MessengerBrokerPublisher;
use SiloKit\Symfony\Security\SiloKitVoter;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Translation\TranslatorBagInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * SiloKit for Symfony (contracts docs/framework-integration.md). An adapter only: it holds no Policy,
 * Audit, Ledger or Silo logic and never touches SiloKit's tables; everything goes through Core's
 * public interfaces. Core never depends on it.
 *
 *     silokit:
 *         application_id: shop                 # auth_refs are app:shop
 *         integration_principal: spn_…         # the service principal directory calls run as, scoped to silo_id
 *         integration_principals: { SILO-ZW: spn_… }  # optional: the same for other Silos users sign in to
 *         silo_id: SILO-MY-SHOP                # default sign-in Silo and default requested Silo (Http\RequestSilo may choose per request)
 *         onboarding: [{ role: buyer }]        # PERSONAs a new user gets
 *         runtime_file: '%kernel.project_dir%/config/silokit/runtime.php'  # Core's runtime configuration
 *         localization:                        # optional (D50): needs module-localization and module-configuration
 *             enabled: true
 *             default_locale: en-ZA            # the application layer; a Silo may override both
 *             supported_locales: [en-ZA, zu-ZA, af-ZA]
 *             query_parameter: lang            # explicit choice: ?lang=…, else the cookie
 *             cookie: locale
 *         phone_sign_in:                       # optional (D52): needs module-auth (and module-communications) in Core
 *             enabled: true
 *             audience: client                 # the audience Http\AccessTokenPrincipal accepts tokens for
 *                                              # Auth\PasskeySignIn (D65) when module-auth has auth.passkeys;
 *                                              # the browser side is public/passkeys.js (assets:install)
 *         agents:                              # optional (D73): needs phone_sign_in and module-auth 0.6 with auth.agents
 *             enabled: true
 *             issuer: https://shop.example     # the OAuth issuer: the application's own origin
 *             resource: https://shop.example/mcp  # optional: the protected resource (silokit/mcp's endpoint)
 *             paths: { authorization: /oauth/authorize, token: /oauth/token, registration: /oauth/register }
 *                                              # the routes the application gives the consent page and the controllers
 *             mcp:                             # optional (D73 MC2): needs silokit/mcp; route Mcp\McpController at resource's path
 *                 enabled: true
 *                 origins: [https://claude.ai]  # browser Origins allowed to call it (none sent: allowed)
 *                 name: shop                   # serverInfo; version too
 *                                              # tools: services implementing SiloKit\Mcp\McpTool (autoconfigured)
 *         channels:                            # optional (D60): needs module-channels (and module-communications) in Core
 *             enabled: true
 *             silo: SILO-PLATFORM              # the Silo that owns the connections (they are made at runtime)
 *             connections: { chn_…: SILO-X }   # optional: a connection owned by another Silo
 *
 * Application tables (D53; framework-integration §8): `SiloKit\Contracts\Database\SiloWork` is Core's Silo unit of
 * work. Run the application's own SQL inside `run($context, fn (WorkTransaction $tx) => …)`; its rows commit with
 * the audit records and outbox events of the same unit.
 *
 * The application implements Http\RequestPrincipal (who is acting on a request), or aliases it to
 * Http\AccessTokenPrincipal when it signs people in by phone, and registers it as a service; credentials stay in the runtime file's environment or vault, never in this configuration.
 */
final class SiloKitBundle extends AbstractBundle
{
    protected string $extensionAlias = 'silokit';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('application_id')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('integration_principal')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('silo_id')->isRequired()->cannotBeEmpty()->end()
                ->arrayNode('integration_principals')->useAttributeAsKey('silo')->normalizeKeys(false)->scalarPrototype()->end()->end() // Silo ids keep their dashes
                ->scalarNode('silo_header')->defaultValue('X-Silo-Id')->end()
                ->scalarNode('runtime_file')->defaultValue('%kernel.project_dir%/config/silokit/runtime.php')->end()
                ->arrayNode('onboarding')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('role')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('attributes')->variablePrototype()->end()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('phone_sign_in')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('audience')->defaultValue('client')->end()
                    ->end()
                ->end()
                ->arrayNode('agents')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('issuer')->defaultNull()->end()
                        ->scalarNode('resource')->defaultNull()->end()
                        ->arrayNode('paths')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->scalarNode('authorization')->defaultValue('/oauth/authorize')->end()
                                ->scalarNode('token')->defaultValue('/oauth/token')->end()
                                ->scalarNode('registration')->defaultValue('/oauth/register')->end()
                            ->end()
                        ->end()
                        ->arrayNode('mcp')
                            ->canBeEnabled()
                            ->children()
                                ->arrayNode('origins')->scalarPrototype()->end()->end()
                                ->scalarNode('name')->defaultNull()->end()
                                ->scalarNode('version')->defaultValue('0.1.0')->end()
                                ->scalarNode('instructions')->defaultNull()->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('channels')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('silo')->defaultNull()->end()
                        ->arrayNode('connections')->useAttributeAsKey('connection')->normalizeKeys(false)->scalarPrototype()->end()->end()
                    ->end()
                ->end()
                ->arrayNode('localization')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('default_locale')->defaultValue('en')->end()
                        ->arrayNode('supported_locales')->scalarPrototype()->end()->defaultValue(['en'])->end()
                        ->scalarNode('query_parameter')->defaultValue('lang')->end()
                        ->scalarNode('cookie')->defaultValue('locale')->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Translations (D50): module-localization's Locales, Translator and Formatter as services, the request's
     * locale resolved after its Silo context, `Content-Language` on responses, and SiloKit's catalogues
     * offered to the framework's translator. default_locale and supported_locales are the application layer:
     * pass the same values to `LocalizationModule::settingDefinitions()` in Core's runtime configuration.
     *
     * @param array{default_locale: string, supported_locales: list<string>, query_parameter: string, cookie: string} $l
     */
    private static function localization(array $l, string $siloId, ServicesConfigurator $s): void
    {
        if (!class_exists(LocalizationModule::class)) {
            throw new \LogicException('silokit.localization needs silokit/module-localization.');
        }
        LocaleRules::checkSupported($l['default_locale'], $l['supported_locales']); // fails at boot, not mid-request
        $s->set(LocalizationModule::class)->factory([LocalizationServices::class, 'module'])->args([service('silokit.application'), $siloId]);
        $s->set('silokit.localization.settings', Settings::class)->factory([LocalizationServices::class, 'settings'])
            ->args([service('silokit.application'), $siloId]);
        $s->set(Locales::class)->factory([LocalizationServices::class, 'locales'])
            ->args([service(LocalizationModule::class), service('silokit.localization.settings')]);
        $s->set(IcuTranslator::class)->factory([LocalizationServices::class, 'translator'])->args([service(LocalizationModule::class), service(Locales::class)]);
        $s->alias(Translator::class, IcuTranslator::class);
        $s->set(Formatter::class)->factory([LocalizationServices::class, 'formatter'])->args([service(LocalizationModule::class)]);
        $s->set(Catalogues::class)->factory([LocalizationServices::class, 'catalogues'])->args([service(LocalizationModule::class)]);
        // After the Silo context (priority 4), before controllers.
        $s->set(LocaleListener::class)
            ->args([service(Locales::class), service(PreferredLocale::class)->nullOnInvalid(), $l['default_locale'], $l['supported_locales'],
                $l['query_parameter'], $l['cookie']])
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'priority' => 3]);
        $s->set(ContentLanguageListener::class)->tag('kernel.event_listener', ['event' => KernelEvents::RESPONSE, 'priority' => 0]);
        if (interface_exists(TranslatorBagInterface::class)) {
            $s->set(SiloKitTranslator::class)
                ->decorate('translator', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->args([service('.inner'), service(IcuTranslator::class), service(Catalogues::class), service('request_stack'), $l['default_locale']]);
        }
    }

    /**
     * WhatsApp in (D60): the provider webhook as an invokable controller (the application routes it; see
     * Channels\WebhookController) and Channels\InboundWorker, which hands messages to the application's service
     * aliased to SiloKit\Contracts\Channels\InboundHandler. Both act as the integration principal of the Silo that
     * owns the connection, which needs Policy for RECEIVE_WEBHOOK, HAND_ON and PURGE there. Sending replies is
     * module-communications' channel `whatsapp`; signing the sender in is PhoneSignIn::signInByAssertion().
     *
     * @param array<string, string> $connections connection id => Silo id, for connections not owned by $owner
     * @param string|null $owner the Silo that owns every other connection
     */
    private static function channels(array $connections, ?string $owner, string $siloId, ServicesConfigurator $s): void
    {
        if ($owner === null && $connections === []) {
            throw new \InvalidArgumentException('silokit.channels needs the Silo that owns the connections (silo), or connections.');
        }
        foreach ($connections as $connection => $silo) {
            Id::of(IdType::Connection, (string) $connection); // fails at boot, not mid-request
            if (!\is_string($silo) || $silo === '') {
                throw new \InvalidArgumentException('silokit.channels.connections maps a connection id to the Silo that owns it.');
            }
        }
        $s->set(Channels::class)->factory([ChannelServices::class, 'channels'])->args([service('silokit.application'), $siloId])->lazy();
        $s->set(WebhookController::class)
            ->args([service(Channels::class), service(SiloResolver::class), service(SignInBridge::class), $connections, $owner])
            ->public()->tag('controller.service_arguments');
        $s->set(InboundWorker::class)
            ->args([service(Channels::class), service(SiloResolver::class), service(SignInBridge::class), service(InboundHandler::class), $connections, $owner]);
    }

    /**
     * Agents acting for a person (D73): module-auth's AgentDelegations, Agents\AgentAuthorization for the application's
     * consent page, the registration, token and metadata controllers (the application routes them), and
     * Http\AgentAccessPrincipal, which takes agent tokens and hands every other request to AccessTokenPrincipal.
     *
     * @param array<string, mixed> $config
     */
    private static function agents(array $config, ServicesConfigurator $s): void
    {
        $a = $config['agents'];
        if (!$config['phone_sign_in']['enabled']) {
            throw new \InvalidArgumentException('silokit.agents needs silokit.phone_sign_in: the person signs in before they consent.');
        }
        if (!\is_string($a['issuer'])) {
            throw new \InvalidArgumentException('silokit.agents.issuer is the application\'s https origin, such as https://shop.example.');
        }
        if (!AgentOrigins::fromEnv($a['issuer'])) {
            AgentOrigins::issuer($a['issuer']); // literal values fail the build; %env() ones fail when first used
        }
        if (!AgentOrigins::fromEnv($a['resource']) && !AgentOrigins::fromEnv($a['issuer'])) {
            AgentOrigins::resource($a['resource'], $a['issuer']);
        }
        $s->set(AgentDelegations::class)->factory([CoreServices::class, 'agents'])->args([service('silokit.application'), $config['silo_id']])->lazy();
        $s->set(AgentAuthorization::class)->args([service(AgentDelegations::class), service(SiloResolver::class), service(SignInBridge::class)]);
        foreach ([RegistrationController::class, TokenController::class] as $controller) {
            $s->set($controller)->args([service(AgentAuthorization::class)])->public()->tag('controller.service_arguments');
        }
        $s->set(MetadataController::class)->args([service(AgentAuthorization::class), $a['issuer'], $a['paths'], $a['resource']])
            ->public()->tag('controller.service_arguments');
        $s->set(AgentAccessPrincipal::class)->args([service(AgentDelegations::class), service(SiloResolver::class), service(SignInBridge::class),
            service(PersonDirectory::class), service(AccessTokenPrincipal::class), $config['silo_id'], $config['silo_header'],
            service(RequestSilo::class)->nullOnInvalid()]);

        if ($a['mcp']['enabled']) {
            if (!class_exists(McpServer::class)) {
                throw new \InvalidArgumentException('silokit.agents.mcp needs silokit/mcp (composer require silokit/mcp).');
            }
            if ($a['resource'] === null) {
                throw new \InvalidArgumentException('silokit.agents.mcp needs silokit.agents.resource: the MCP endpoint\'s URL.');
            }
            $s->set(McpServer::class)->factory([McpServices::class, 'server'])->args([service('silokit.application'), service(AgentDelegations::class),
                tagged_iterator('silokit.mcp_tool'), $a['issuer'], $a['mcp']['origins'],
                $a['mcp']['name'] ?? $config['application_id'], $a['mcp']['version'], $a['mcp']['instructions']]); // McpServer is final, so not lazy: only McpController, routed at /mcp, builds it
            $s->set(McpController::class)->args([service(McpServer::class), service(CurrentContext::class)])->public()->tag('controller.service_arguments');
        }
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new TagPersonErasersPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);
        if (interface_exists(McpTool::class)) {
            $container->registerForAutoconfiguration(McpTool::class)->addTag('silokit.mcp_tool'); // D73: the application's MCP tools
        }
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        Id::of(IdType::ServicePrincipal, $config['integration_principal']); // fails at boot, not mid-request
        foreach ($config['integration_principals'] as $principal) {
            Id::of(IdType::ServicePrincipal, (string) $principal);
        }
        $s = $container->services();

        $s->set('silokit.application', \SiloKit\Core\Boot\Application::class)
            ->factory([CoreServices::class, 'boot'])
            ->args(['%kernel.project_dir%', $config['runtime_file']]);
        // Lazy: Core boots (and connects) on first use, so a request that never needs SiloKit, such as an
        // anonymous page, never boots it.
        $s->set(SiloResolver::class)->factory([CoreServices::class, 'resolver'])->args([service('silokit.application')])->lazy();
        $s->set(Authorization::class)->factory([CoreServices::class, 'authorization'])->args([service('silokit.application')])->lazy();
        $s->set(Disclosure::class)->factory([CoreServices::class, 'disclosure'])->args([service('silokit.application')])->lazy();
        $s->set(PersonDirectory::class)->factory([CoreServices::class, 'persons'])->args([service('silokit.application')])->lazy();
        // The application's own tables (D53): Core's Silo unit of work, run with a resolved SiloContext.
        $s->set(SiloWork::class)->factory([CoreServices::class, 'work'])->args([service('silokit.application')])->lazy();

        // PERSON erasure (D68): the application's erasers are its PersonEraser services, tagged silokit.person_eraser
        // by TagPersonErasersPass (whether or not they are autoconfigured).
        $s->set(PersonErasureWorker::class)->args([
            service_closure('silokit.application'), tagged_iterator('silokit.person_eraser'), service(SiloResolver::class), service(SignInBridge::class),
        ]);
        // Expiring append-only tables (D70): only Core deletes their expired rows.
        $s->set(AppendOnlyExpiry::class)->factory([CoreServices::class, 'expiry'])->args([service('silokit.application')])->lazy();
        if (class_exists(Command::class)) {
            $s->set(ExpireAppendOnlyCommand::class)->args([service(AppendOnlyExpiry::class), service(SiloResolver::class), service(SignInBridge::class)])
                ->tag('console.command', ['command' => 'silokit:append-only:expire']);
            $s->set(ApplyErasuresCommand::class)->args([service(PersonErasureWorker::class)])->tag('console.command', ['command' => 'silokit:erasure:apply']);
        }

        $s->set(CurrentContext::class)->args([service('request_stack')]);
        $s->set(SignInBridge::class)->args([
            service(PersonDirectory::class), $config['application_id'], $config['integration_principal'],
            $config['silo_id'], array_map(static fn (array $g): array => ['role' => $g['role'], 'attributes' => $g['attributes'] ?? []], $config['onboarding']),
            $config['integration_principals'],
        ]);
        // After the firewall (priority 8), before controllers.
        $s->set(SiloContextListener::class)
            ->args([service(SiloResolver::class), service(RequestPrincipal::class), $config['silo_id'], $config['silo_header'],
                service(RequestSilo::class)->nullOnInvalid()])
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'priority' => 4]);
        $s->set(ProblemDetailsListener::class)->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => 0]);

        if ($config['phone_sign_in']['enabled']) {
            // Lazy like Core's other services: a page that never signs anyone in never boots Core.
            $s->set(PhoneAuthentication::class)->factory([CoreServices::class, 'phone'])->args([service('silokit.application'), $config['silo_id']])->lazy();
            $s->set(PhoneSignIn::class)->args([service(PhoneAuthentication::class), service(SiloResolver::class), service(SignInBridge::class)]);
            $s->set(AccessTokenPrincipal::class)->args([service(PhoneAuthentication::class), $config['phone_sign_in']['audience']]);
            // Passkeys (D65): only used where module-auth has auth.passkeys; lazy, so no Core boot until then.
            $s->set(Passkeys::class)->factory([CoreServices::class, 'passkeys'])->args([service('silokit.application'), $config['silo_id']])->lazy();
            $s->set(PasskeySignIn::class)->args([service(Passkeys::class), service(SiloResolver::class), service(SignInBridge::class)]);
        }
        if ($config['agents']['enabled']) {
            self::agents($config, $s);
        }
        if ($config['channels']['enabled']) {
            self::channels($config['channels']['connections'], $config['channels']['silo'], $config['silo_id'], $s);
        }
        if ($config['localization']['enabled']) {
            self::localization($config['localization'], $config['silo_id'], $s);
        }
        if (interface_exists(VoterInterface::class)) {
            $s->set(SiloKitVoter::class)->args([service(Authorization::class), service(CurrentContext::class)])->tag('security.voter');
        }
        if (interface_exists(MessageBusInterface::class)) {
            $s->set(MessengerBrokerPublisher::class)->args([service('messenger.default_bus')->nullOnInvalid()]);
        }
    }
}
