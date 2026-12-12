<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\DevAi\DevAiException;
use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Подготовка черновика отклика через DevAI (без Playwright submit).
 * До D7 отправка на HH запрещена.
 */
final class PrepareSideGigReply
{
    public const DRAFTS_KEY = 'sidegigs_reply_drafts';

    public function __construct(
        private readonly SideGigOfferStore $offers,
        private readonly SideGigAssessmentStore $assessments,
        private readonly Cache $cache,
        private readonly ?GenerateSideGigReply $generator = null,
    ) {}

    /**
     * @return array{ok: bool, message: string, draft: array<string, mixed>|null}
     */
    public function prepare(string $source, string $externalId): array
    {
        $offer = $this->offers->get($source, $externalId);
        if ($offer === null) {
            return ['ok' => false, 'message' => 'Предложение не найдено.', 'draft' => null];
        }
        if ($this->generator === null) {
            return [
                'ok' => false,
                'message' => 'Генератор черновика не настроен (нужен DevAI).',
                'draft' => null,
            ];
        }

        $assessment = $this->assessments->get($source, $externalId);
        try {
            $text = $this->generator->generate($offer, $assessment);
        } catch (DevAiException | \Throwable $e) {
            return [
                'ok' => false,
                'message' => 'DevAI не смог подготовить черновик: ' . mb_substr($e->getMessage(), 0, 180),
                'draft' => null,
            ];
        }

        $draft = [
            'contour' => 'sidegig',
            'source' => $source,
            'external_id' => $externalId,
            'text' => $text,
            'prepared_at' => gmdate('c'),
            'send_enabled' => false,
            'note' => 'Отправка отключена до завершения T02.9 D7 (17.12.2026).',
            'via' => 'devai',
        ];

        $entry = $this->cache->get(self::DRAFTS_KEY);
        $items = [];
        if ($entry !== null && is_array($entry->payload)) {
            $items = is_array($entry->payload['items'] ?? null)
                ? $entry->payload['items']
                : $entry->payload;
        }
        if (!is_array($items)) {
            $items = [];
        }
        $key = $source . "\0" . $externalId;
        $byKey = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $k = trim((string) ($row['source'] ?? '')) . "\0" . trim((string) ($row['external_id'] ?? ''));
            if ($k !== "\0") {
                $byKey[$k] = $row;
            }
        }
        $byKey[$key] = $draft;
        $this->cache->set(self::DRAFTS_KEY, ['items' => array_values($byKey)]);

        $offer['status'] = SideGigOfferStatus::PREPARED;
        $offer['reply_draft'] = $draft['text'];
        $this->offers->upsert($offer);

        return [
            'ok' => true,
            'message' => 'Черновик подготовлен через DevAI. Отправка на HH до D7 отключена.',
            'draft' => $draft,
        ];
    }
}
