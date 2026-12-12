<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\DevAi;

use JobSearch\Domain\DevAi\DevAiException;
use JobSearch\Domain\DevAi\DevAiQuotaApi;
use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\Http\CurlHttpClient;
use JobSearch\Infrastructure\Http\HttpClient;
use JobSearch\Infrastructure\Http\HttpTransportException;

/**
 * HTTP-клиент `GET /v1/provider-quotas` DevAI router.
 */
final class CurlDevAiQuotaClient implements DevAiQuotaApi
{
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $baseUrl,
        private readonly string $routerKey,
    ) {}

    public static function fromConfig(Config $config, ?HttpClient $http = null): self
    {
        $base = rtrim(
            $config->get('DEVAI_BASE_URL', 'http://127.0.0.1:8190') ?? 'http://127.0.0.1:8190',
            '/',
        );
        $key = trim((string) ($config->get('DEVAI_ROUTER_KEY', '') ?? ''));

        return new self(
            $http ?? new CurlHttpClient('', 30),
            $base,
            $key,
        );
    }

    public function providerQuotas(?string $provider = null): array
    {
        $provider = $provider !== null ? trim($provider) : '';
        $url = $this->baseUrl . '/v1/provider-quotas';
        if ($provider !== '') {
            $url .= '?provider=' . rawurlencode($provider);
        }

        $headers = ['Accept' => 'application/json'];
        if ($this->routerKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->routerKey;
        }

        try {
            $response = $this->http->get($url, $headers);
        } catch (HttpTransportException $e) {
            throw new DevAiException('DevAI quotas transport: ' . $e->getMessage(), 0, $e);
        }

        $payload = $response->jsonObject();
        if ($response->status === 401) {
            throw new DevAiException('devai_auth_failed');
        }
        if ($response->status < 200 || $response->status >= 300 || !is_array($payload)) {
            $msg = is_array($payload)
                ? (string) ($payload['error']['message'] ?? $payload['message'] ?? 'HTTP ' . $response->status)
                : 'HTTP ' . $response->status;
            throw new DevAiException('devai_quotas_error: ' . $msg);
        }

        return $payload;
    }
}
