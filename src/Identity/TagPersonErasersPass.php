<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Identity;

use SiloKit\Contracts\Identity\PersonEraser;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Tags every service implementing PersonEraser `silokit.person_eraser` (D68), for PersonErasureWorker. */
final class TagPersonErasersPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            $class = $container->getParameterBag()->resolveValue($definition->getClass());
            if ($definition->isAbstract() || !\is_string($class) || $definition->hasTag('silokit.person_eraser')) {
                continue;
            }
            if (class_exists($class) && is_subclass_of($class, PersonEraser::class)) {
                $definition->addTag('silokit.person_eraser');
            }
        }
    }
}
