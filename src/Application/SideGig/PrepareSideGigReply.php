<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Подготовка черновика отклика без Playwright submit (контур sidegig).
 * До D7 отправка на HH запрещена.
 */
final class PrepareSideGigReply
{
    public const DRAFTS_KEY = 'sidegigs_reply_drafts';

    public function __construct(
        private readonly SideGigOfferStore $offers,
        private readonly SideGigAssessmentStore $assessments,
        private readonly Cache $cache,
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
        $assessment = $this->assessments->get($source, $externalId);
        $questions = is_array($assessment['questions_to_client'] ?? null)
            ? $assessment['questions_to_client']
            : [];
        $unknowns = is_array($assessment['unknowns'] ?? null) ? $assessment['unknowns'] : [];
        $reason = trim((string) ($assessment['reason'] ?? ''));

        $lines = [];
        $lines[] = 'Здравствуйте!';
        $lines[] = '';
        $lines[] = 'Готов обсудить проект «' . trim((string) ($offer['title'] ?? '')) . '».';
        if ($reason !== '') {
            $lines[] = '';
            $lines[] = 'Кратко по релевантности: ' . $reason;
        }
        if ($questions !== []) {
            $lines[] = '';
            $lines[] = 'Уточнения:';
            foreach ($questions as $q) {
                $lines[] = '— ' . $q;
            }
        }
        if ($unknowns !== []) {
            $lines[] = '';
            $lines[] = 'Нужно прояснить: ' . implode('; ', $unknowns);
        }
        $lines[] = '';
        $lines[] = 'С уважением';

        $draft = [
            'contour' => 'sidegig',
            'source' => $source,
            'external_id' => $externalId,
            'text' => implode("\n", $lines),
            'prepared_at' => gmdate('c'),
            'send_enabled' => false,
            'note' => 'Отправка отключена до завершения T02.9 D7 (17.12.2026).',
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
            'message' => 'Черновик подготовлен. Отправка на HH до D7 отключена.',
            'draft' => $draft,
        ];
    }
}
