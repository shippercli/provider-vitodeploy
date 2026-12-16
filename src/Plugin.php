<?php

declare(strict_types=1);

namespace ShipperCli\VitoDeploy;

use ShipperCli\Contracts\ShipperPluginInterface;

final class Plugin implements ShipperPluginInterface
{
    public function providers(): array
    {
        return ['vitodeploy' => Provider::class];
    }
}
