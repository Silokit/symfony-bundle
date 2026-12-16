<?php

declare(strict_types=1);

namespace SiloKit\Symfony\Channels;

use SiloKit\Contracts\Channels\Channels;
use SiloKit\Core\Boot\Application;

/** module-channels (D60) as Core booted it. Only the contracts interface leaves here. */
final class ChannelServices
{
    public static function channels(Application $app, string $siloId): Channels
    {
        $ext = $app->facade($siloId)->extension('channels');
        $channels = property_exists($ext, 'channels') ? $ext->channels : null;

        return $channels instanceof Channels ? $channels : throw new \LogicException('silokit.channels needs silokit/module-channels in Core.');
    }
}
