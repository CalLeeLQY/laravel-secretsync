<?php

declare(strict_types=1);

namespace UmarJimoh\SecretSync\Support;

use UmarJimoh\SecretSync\Interfaces\SecretProviderInterface;
use UmarJimoh\SecretSync\Providers\DopplerProvider;
use UmarJimoh\SecretSync\Providers\InfisicalProvider;

class SecretProviderFactory
{
    public static function make(?string $providerKey = null): ?SecretProviderInterface
    {
        $providerKey ??= config('secretsync.provider');

        return match ($providerKey) {
            'infisical' => new InfisicalProvider(),
            'doppler' => new DopplerProvider(),
            default => null,
        };
    }
}
