<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SiloKit\Contracts\Identity\PersonDirectory;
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
        foreach ([PersonDirectory::class, SignInBridge::class, SiloContextListener::class, ProblemDetailsListener::class, SiloKitVoter::class] as $id) {
            self::assertTrue($c->hasDefinition($id), $id);
        }
        self::assertSame([['event' => 'kernel.request', 'priority' => 4]], $c->getDefinition(SiloContextListener::class)->getTag('kernel.event_listener'));
        self::assertTrue($c->getDefinition(SiloKitVoter::class)->hasTag('security.voter'));
    }

    public function testAMisconfiguredIntegrationFailsAtBootNotMidRequest(): void
    {
        $this->expectException(\Throwable::class);
        self::container(['application_id' => 'shop', 'integration_principal' => 'psn_01J00000000000000000000001', 'silo_id' => 'SILO-SHOP']);
    }
}
