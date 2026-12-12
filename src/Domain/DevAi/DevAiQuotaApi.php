<?php
declare(strict_types=1);

namespace JobSearch\Domain\DevAi;

/**
 * Снимок usage/quota провайдеров DevAI router (`GET /v1/provider-quotas`).
 */
interface DevAiQuotaApi
{
    /**
     * @return array<string, mixed> карта provider → snapshot
     */
    public function providerQuotas(?string $provider = null): array;
}
