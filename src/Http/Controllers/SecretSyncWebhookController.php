<?php

declare(strict_types=1);

namespace UmarJimoh\SecretSync\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use UmarJimoh\SecretSync\Facades\SecretSync as FacadeSecretSync;
use UmarJimoh\SecretSync\Support\SecretProviderFactory;

class SecretSyncWebhookController
{
    public function __invoke(Request $request, string $secretPath): JsonResponse
    {
        $providerKey = config('secretsync.provider');

        return match ($providerKey) {
            'infisical' => $this->processInfisicalWebhook($request, $secretPath),
            default => $this->rejectUnsupportedProvider($providerKey),
        };
    }

    private function processInfisicalWebhook(Request $request, string $secretPath): JsonResponse
    {
        if (! config('secretsync.infisical.webhook.enabled', false)) {
            $this->logWebhookAttempt('warning', 'Infisical webhook rejected because it is disabled.');

            return response()->json(['message' => 'Webhook is disabled.'], 404);
        }

        if (! $this->matchesSecretPath($secretPath)) {
            $this->logWebhookAttempt('warning', 'Infisical webhook rejected because the secret path did not match.');

            return response()->json(['message' => 'Unauthorized webhook path.'], 403);
        }

        if (! $this->hasValidInfisicalSignature($request)) {
            $this->logWebhookAttempt('warning', 'Infisical webhook rejected because the signature was invalid.');

            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        $provider = SecretProviderFactory::make('infisical');
        $secrets = FacadeSecretSync::secretSyncService($provider);

        if (isset($secrets['error'])) {
            $this->logWebhookAttempt('error', 'Infisical webhook secret sync failed.', [
                'error' => $secrets['error'],
            ]);

            return response()->json(['message' => 'Secret sync failed.'], 500);
        }

        $this->logWebhookAttempt('info', 'Infisical webhook synced secrets successfully.');

        return response()->json(['message' => 'Secrets synced successfully.']);
    }

    private function rejectUnsupportedProvider(?string $providerKey): JsonResponse
    {
        $this->logWebhookAttempt('warning', 'Webhook rejected because the configured provider is not supported.', [
            'provider' => $providerKey,
        ]);

        return response()->json(['message' => 'Webhook provider is not supported.'], 400);
    }

    private function matchesSecretPath(string $secretPath): bool
    {
        $configuredPath = (string) config('secretsync.infisical.webhook.secret_path', '');

        return $configuredPath !== '' && hash_equals($configuredPath, $secretPath);
    }

    private function hasValidInfisicalSignature(Request $request): bool
    {
        $secretKey = (string) config('secretsync.infisical.webhook.secret_key', '');
        $signatureHeader = (string) $request->header('x-infisical-signature', '');

        if ($secretKey === '' || $signatureHeader === '') {
            return false;
        }

        $signature = $this->parseInfisicalSignature($signatureHeader);

        if ($signature === null) {
            return false;
        }

        $timestamp = $signature['timestamp'];
        $tolerance = (int) config('secretsync.infisical.webhook.signature_tolerance', 300);

        if ($timestamp !== null && $tolerance > 0 && abs(time() - $timestamp) > $tolerance) {
            return false;
        }

        $expectedSignature = hash_hmac('sha256', $request->getContent(), $secretKey);

        return hash_equals($expectedSignature, $signature['signature']);
    }

    /**
     * Infisical sends platform webhook signatures as: t=<timestamp>;<signature>.
     */
    private function parseInfisicalSignature(string $signatureHeader): ?array
    {
        $parts = preg_split('/[;,]/', $signatureHeader);
        $timestamp = null;
        $signature = null;

        foreach ($parts as $part) {
            $part = trim($part);

            if (str_starts_with($part, 't=')) {
                $timestamp = (int) substr($part, 2);

                continue;
            }

            if (str_starts_with($part, 'v1=')) {
                $signature = substr($part, 3);

                continue;
            }

            $signature = preg_replace('/^sha256=/', '', $part);
        }

        if (! is_string($signature) || $signature === '') {
            return null;
        }

        return [
            'timestamp' => $timestamp,
            'signature' => $signature,
        ];
    }

    private function logWebhookAttempt(string $level, string $message, array $context = []): void
    {
        if (! config('secretsync.infisical.webhook.logging', true)) {
            return;
        }

        Log::log($level, $message, $context);
    }
}
