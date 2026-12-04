<?php

declare(strict_types=1);

namespace SiloKit\Symfony;

use SiloKit\Contracts\Context\SiloResolver;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Identity\PersonDirectory;
use SiloKit\Contracts\Policy\Authorization;
use SiloKit\Symfony\Auth\SignInBridge;
use SiloKit\Symfony\DependencyInjection\CoreServices;
use SiloKit\Symfony\Http\CurrentContext;
use SiloKit\Symfony\Http\ProblemDetailsListener;
use SiloKit\Symfony\Http\RequestPrincipal;
use SiloKit\Symfony\Http\SiloContextListener;
use SiloKit\Symfony\Messenger\MessengerBrokerPublisher;
use SiloKit\Symfony\Security\SiloKitVoter;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * SiloKit for Symfony (contracts docs/framework-integration.md). An adapter only: it holds no Policy,
 * Audit, Ledger or Silo logic and never touches SiloKit's tables; everything goes through Core's
 * public interfaces. Core never depends on it.
 *
 *     silokit:
 *         application_id: shop                 # auth_refs are app:shop
 *         integration_principal: spn_…         # the service principal directory calls run as
 *         silo_id: SILO-MY-SHOP                # sign-in Silo and the default requested Silo
 *         onboarding: [{ role: buyer }]        # PERSONAs a new user gets
 *         runtime_file: '%kernel.project_dir%/config/silokit/runtime.php'  # Core's runtime configuration
 *
 * The application implements Http\RequestPrincipal (who is acting on a request) and registers it as a
 * service; credentials stay in the runtime file's environment or vault, never in this configuration.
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
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        Id::of(IdType::ServicePrincipal, $config['integration_principal']); // fails at boot, not mid-request
        $s = $container->services();

        $s->set('silokit.application', \SiloKit\Core\Boot\Application::class)
            ->factory([CoreServices::class, 'boot'])
            ->args(['%kernel.project_dir%', $config['runtime_file']]);
        $s->set(SiloResolver::class)->factory([CoreServices::class, 'resolver'])->args([service('silokit.application')]);
        $s->set(Authorization::class)->factory([CoreServices::class, 'authorization'])->args([service('silokit.application')]);
        $s->set(PersonDirectory::class)->factory([CoreServices::class, 'persons'])->args([service('silokit.application')]);

        $s->set(CurrentContext::class)->args([service('request_stack')]);
        $s->set(SignInBridge::class)->args([
            service(PersonDirectory::class), $config['application_id'], $config['integration_principal'],
            $config['silo_id'], array_map(static fn (array $g): array => ['role' => $g['role'], 'attributes' => $g['attributes'] ?? []], $config['onboarding']),
        ]);
        // After the firewall (priority 8), before controllers.
        $s->set(SiloContextListener::class)
            ->args([service(SiloResolver::class), service(RequestPrincipal::class), $config['silo_id'], $config['silo_header']])
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'priority' => 4]);
        $s->set(ProblemDetailsListener::class)->tag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'priority' => 0]);

        if (interface_exists(VoterInterface::class)) {
            $s->set(SiloKitVoter::class)->args([service(Authorization::class), service(CurrentContext::class)])->tag('security.voter');
        }
        if (interface_exists(MessageBusInterface::class)) {
            $s->set(MessengerBrokerPublisher::class)->args([service('messenger.default_bus')->nullOnInvalid()]);
        }
    }
}
