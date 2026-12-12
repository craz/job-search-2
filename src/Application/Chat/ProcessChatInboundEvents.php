<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Chat\ChatInboundEvent;
use JobSearch\Domain\Chat\ChatSummary;
use JobSearch\Infrastructure\Cache\Cache;
use Playwright\Page\PageInterface;

/**
 * Накопительная регистрация событий до replaceAll.
 * Приоритет fetch: unread / delta → очередь хвоста; TG только live+open.
 * Статичный DISCARD/INTERVIEW — один chat_data на отпечаток карточки (не вечный backfill).
 * Часовой sync: высокий MAX_FETCH — проходим всех кандидатов за один прогон, затем TG.
 */
final class ProcessChatInboundEvents
{
    /** Лимит digests за sync; schedule раз в час → покрываем весь ranked-хвост. */
    public const MAX_FETCH = 500;
    public const QUEUE_CACHE_KEY = 'chat_inbound_fetch_queue';

    private readonly ChatInboundFetchedStore $fetched;

    public function __construct(
        private readonly ApplicantPages $pages,
        private readonly ChatInboundEventClassifier $classifier,
        private readonly ChatInboundEventStore $store,
        private readonly ChatInboundNotifier $notifier,
        private readonly ?Cache $cache = null,
        private readonly ?ChatInboundPrimaryStore $primary = null,
        ?ChatInboundFetchedStore $fetched = null,
    ) {
        $this->fetched = $fetched ?? new ChatInboundFetchedStore($cache);
    }

    /**
     * @param list<ChatSummary> $chats
     * @param list<ChatSummary> $previousChats
     *
     * @return array{
     *   inspected: int,
     *   new_events: int,
     *   tg_sent: int,
     *   tg_failed: int,
     *   tg_skipped: int,
     *   queued: int,
     *   errors: list<string>
     * }
     */
    public function process(PageInterface $page, array $chats, array $previousChats = []): array
    {
        $this->store->ensureHydratedFromJsonl();

        $errors = [];
        $inspected = 0;
        $newEvents = [];
        $detectedAt = gmdate('c');

        $prevById = [];
        foreach ($previousChats as $prev) {
            if ($prev instanceof ChatSummary && $prev->chatId !== '') {
                $prevById[$prev->chatId] = $prev;
            }
        }

        // Уже есть события по чату → не гонять статичный DISCARD/INTERVIEW снова (схлоп очереди).
        $this->seedFetchedFromKnownEvents($chats);

        $ranked = $this->rankCandidates($chats, $prevById);
        $maxFetch = $this->maxFetchLimit();
        $toFetch = array_slice($ranked, 0, $maxFetch);
        $overflow = array_slice($ranked, $maxFetch);
        /** @var list<array{chat: ChatSummary, live: bool, score: int}> $requeue */
        $requeue = [];

        $fetchedIds = [];
        foreach ($toFetch as $row) {
            /** @var ChatSummary $chat */
            $chat = $row['chat'];
            $live = (bool) $row['live'];
            try {
                $data = $this->pages->fetchChatData($page, $chat->chatId);
                $inspected++;
                $fetchedIds[$chat->chatId] = true;
                // Primary до classify — все сообщения независимо от типа.
                if ($this->primary !== null) {
                    $this->primary->ingestChatData($data, $detectedAt);
                    foreach ($this->primary->consumeErrors() as $pe) {
                        $errors[] = 'primary: ' . $pe;
                    }
                }
                $events = $this->classifier->classifyChatData($data, $detectedAt);
                $events = $this->tagDiscovery($events, $live);
                foreach ($this->store->appendNew($events) as $added) {
                    $newEvents[] = $added;
                }
                // Успешный digests — запомнить fingerprint (статичный DISCARD больше не в backfill).
                $this->fetched->remember($chat);
                usleep(150_000);
            } catch (\Throwable $e) {
                // Ошибка fetch — вернуть в очередь с сохранённым live, не терять хвост.
                $requeue[] = ['chat' => $chat, 'live' => $live, 'score' => 0];
                $errors[] = $chat->chatId . ': ' . mb_substr($e->getMessage(), 0, 200);
                try {
                    $deltas = $this->classifier->classifyListDelta(
                        $chat,
                        $prevById[$chat->chatId] ?? null,
                        $detectedAt,
                    );
                    $deltas = $this->tagDiscovery($deltas, $live);
                    foreach ($this->store->appendNew($deltas) as $added) {
                        $newEvents[] = $added;
                    }
                } catch (\Throwable $e2) {
                    $errors[] = $chat->chatId . ':delta: ' . mb_substr($e2->getMessage(), 0, 160);
                }
            }
        }
        $this->persistQueue(array_merge($overflow, $requeue));

        foreach ($chats as $chat) {
            if (!$chat instanceof ChatSummary || $chat->chatId === '' || isset($fetchedIds[$chat->chatId])) {
                continue;
            }
            $prev = $prevById[$chat->chatId] ?? null;
            $live = $this->isLiveDelta($chat, $prev);
            if ($prev === null) {
                $previewLower = mb_strtolower(str_replace("\u{00A0}", ' ', $chat->lastMessagePreview), 'UTF-8');
                if ($previewLower === '' || str_starts_with($previewLower, 'отклик на')) {
                    continue;
                }
            } elseif (!$live) {
                continue;
            }
            try {
                $deltas = $this->classifier->classifyListDelta($chat, $prev, $detectedAt);
                $deltas = $this->tagDiscovery($deltas, $live);
                foreach ($this->store->appendNew($deltas) as $added) {
                    $newEvents[] = $added;
                }
            } catch (\Throwable $e) {
                $errors[] = $chat->chatId . ':list_delta: ' . mb_substr($e->getMessage(), 0, 160);
            }
        }

        $tg = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        try {
            // Сразу после проверки: новые → retry failed → весь pending, требующий внимания.
            $tg = $this->notifier->notifyNew($newEvents);
            $retry = $this->notifier->retryFailed();
            $flush = $this->notifier->flushPendingAttention();
            foreach ([$retry, $flush] as $part) {
                $tg['sent'] += (int) ($part['sent'] ?? 0);
                $tg['failed'] += (int) ($part['failed'] ?? 0);
                $tg['skipped'] += (int) ($part['skipped'] ?? 0);
            }
        } catch (\Throwable $e) {
            $errors[] = 'tg: ' . mb_substr($e->getMessage(), 0, 200);
        }

        return [
            'inspected' => $inspected,
            'new_events' => count($newEvents),
            'tg_sent' => (int) ($tg['sent'] ?? 0),
            'tg_failed' => (int) ($tg['failed'] ?? 0),
            'tg_skipped' => (int) ($tg['skipped'] ?? 0),
            'queued' => count($overflow) + count($requeue),
            'errors' => $errors,
        ];
    }

    /**
     * @param list<ChatSummary> $chats
     * @param array<string, ChatSummary> $prevById
     *
     * @return list<array{chat: ChatSummary, live: bool, score: int}>
     */
    private function rankCandidates(array $chats, array $prevById): array
    {
        $queued = $this->loadQueue();
        $rows = [];
        foreach ($chats as $chat) {
            if (!$chat instanceof ChatSummary || $chat->chatId === '') {
                continue;
            }
            $prev = $prevById[$chat->chatId] ?? null;
            $qInfo = $queued[$chat->chatId] ?? null;
            $want = $this->shouldInspect($chat, $prev);
            $queuedLive = is_array($qInfo) && !empty($qInfo['live']);
            // Старый хвост очереди: не тащить статичный уже снятый DISCARD/INTERVIEW вечно.
            if (!$want && $qInfo !== null) {
                $stillLive = $this->isLiveDelta($chat, $prev) || $chat->unreadCount > 0;
                if (!$stillLive && !$queuedLive) {
                    continue;
                }
                if (!$stillLive && $queuedLive && $this->fetched->alreadyFetched($chat)) {
                    continue;
                }
            }
            if (!$want && $qInfo === null) {
                continue;
            }
            // live_delta из прошлой очереди сохраняем, даже если список уже «стабилен».
            $live = $this->isLiveDelta($chat, $prev) || $queuedLive;
            $score = 0;
            if ($chat->unreadCount > 0) {
                $score += 1000 + min(50, $chat->unreadCount);
            }
            if ($live) {
                $score += 500;
            }
            if ($qInfo !== null) {
                // Хвост прошлой очереди — выше статичных бэкфиллов, ниже нового live.
                $ord = (int) ($qInfo['ord'] ?? 0);
                $score += 200 - min(199, $ord);
            }
            // Свежее lastMessageAt выше.
            $score += $this->recencyBonus($chat->lastMessageAt);
            $rows[] = ['chat' => $chat, 'live' => $live || $chat->unreadCount > 0, 'score' => $score];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($a['score'] === $b['score']) {
                return strcmp($b['chat']->lastMessageAt, $a['chat']->lastMessageAt);
            }

            return $b['score'] <=> $a['score'];
        });

        return $rows;
    }

    /**
     * @param list<ChatInboundEvent> $events
     *
     * @return list<ChatInboundEvent>
     */
    private function tagDiscovery(array $events, bool $live): array
    {
        $out = [];
        foreach ($events as $event) {
            // message_at давно до detected_at → исторический контент, даже если чат в live-очереди.
            $eventLive = $live && !$this->messagePredatesDetection($event);
            $discovery = $eventLive
                ? ChatInboundEvent::DISCOVERY_LIVE_DELTA
                : ChatInboundEvent::DISCOVERY_HISTORICAL;
            $tagged = $event->withMeta(['discovery' => $discovery]);
            if (!$eventLive || !$tagged->actionRequired() || !$tagged->questionOpen()) {
                // Бэкфилл / без действия / закрытый вопрос — не pending в TG.
                if ($tagged->tgStatus === ChatInboundEvent::TG_PENDING) {
                    $tagged = $tagged->withTgStatus(ChatInboundEvent::TG_NOT_REQUIRED);
                }
            }
            $out[] = $tagged;
        }

        return $out;
    }

    /** Сообщение создано заметно раньше обнаружения → не live для TG. */
    private function messagePredatesDetection(ChatInboundEvent $event): bool
    {
        if ($event->messageAt === '' || $event->detectedAt === '') {
            return false;
        }
        try {
            $msg = new \DateTimeImmutable($event->messageAt);
            $det = new \DateTimeImmutable($event->detectedAt);
        } catch (\Throwable) {
            return false;
        }

        return $msg < $det->sub(new \DateInterval('PT12H'));
    }

    private function isLiveDelta(ChatSummary $chat, ?ChatSummary $previous): bool
    {
        if ($chat->unreadCount > 0) {
            return true;
        }
        if ($previous === null) {
            // Новый чат в инбоксе — live только если не «голый» отклик.
            $preview = mb_strtolower(str_replace("\u{00A0}", ' ', $chat->lastMessagePreview), 'UTF-8');

            return $preview !== '' && !str_starts_with($preview, 'отклик на');
        }

        return $previous->lastMessagePreview !== $chat->lastMessagePreview
            || $previous->lastMessageAt !== $chat->lastMessageAt
            || $previous->applicantState !== $chat->applicantState
            || $previous->statusLabel !== $chat->statusLabel
            || $previous->unreadCount !== $chat->unreadCount;
    }

    private function shouldInspect(ChatSummary $chat, ?ChatSummary $previous): bool
    {
        if ($chat->unreadCount > 0) {
            return true;
        }
        if ($this->isLiveDelta($chat, $previous)) {
            $preview = mb_strtolower(str_replace("\u{00A0}", ' ', $chat->lastMessagePreview), 'UTF-8');
            if ($preview !== '' && !str_starts_with($preview, 'отклик на')) {
                return true;
            }
            if ($previous !== null && $previous->applicantState !== $chat->applicantState) {
                return true;
            }
        }

        // Статичный бэкфилл (keywords / DISCARD / INTERVIEW) — один digests на fingerprint.
        if ($this->fetched->alreadyFetched($chat)) {
            return false;
        }

        $preview = mb_strtolower(str_replace("\u{00A0}", ' ', $chat->lastMessagePreview), 'UTF-8');
        if ($preview === '' || str_starts_with($preview, 'отклик на')) {
            return false;
        }
        if (str_contains($preview, '?')) {
            return true;
        }
        foreach ([
            'собеседован', 'приглаш', 'созвон', 'звонок', 'оффер',
            'тестов', 'анкет', 'интервью', 'подходит ли', 'к сожалению',
        ] as $needle) {
            if (str_contains($preview, $needle)) {
                return true;
            }
        }
        $state = strtoupper($chat->applicantState);

        return $state === 'INTERVIEW' || $state === 'DISCARD';
    }

    private function recencyBonus(string $lastMessageAt): int
    {
        if ($lastMessageAt === '') {
            return 0;
        }
        try {
            $ts = (new \DateTimeImmutable($lastMessageAt))->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
        $ageH = max(0, (int) ((time() - $ts) / 3600));

        return max(0, 100 - min(100, $ageH));
    }

    /** CHATS_INBOUND_MAX_FETCH перекрывает дефолт (1…2000). */
    private function maxFetchLimit(): int
    {
        $env = getenv('CHATS_INBOUND_MAX_FETCH');
        if ($env !== false && trim((string) $env) !== '' && ctype_digit(trim((string) $env))) {
            return max(1, min(2000, (int) trim((string) $env)));
        }

        return self::MAX_FETCH;
    }

    /**
     * Bootstrap fingerprint для статичных отказов/интервью, по которым digests уже писали события.
     *
     * @param list<ChatSummary> $chats
     */
    private function seedFetchedFromKnownEvents(array $chats): void
    {
        $known = [];
        foreach ($this->store->all() as $event) {
            if ($event instanceof ChatInboundEvent && $event->chatId !== '') {
                $known[$event->chatId] = true;
            }
        }
        if ($known === []) {
            return;
        }
        foreach ($chats as $chat) {
            if (!$chat instanceof ChatSummary || $chat->chatId === '' || $chat->unreadCount > 0) {
                continue;
            }
            $state = strtoupper($chat->applicantState);
            if ($state !== 'DISCARD' && $state !== 'INTERVIEW') {
                continue;
            }
            if (!isset($known[$chat->chatId])) {
                continue;
            }
            if ($this->fetched->alreadyFetched($chat)) {
                continue;
            }
            $this->fetched->remember($chat);
        }
    }

    /**
     * @param list<array{chat: ChatSummary, live: bool, score: int}> $overflow
     */
    private function persistQueue(array $overflow): void
    {
        if ($this->cache === null) {
            return;
        }
        $items = [];
        foreach ($overflow as $i => $row) {
            $items[$row['chat']->chatId] = [
                'ord' => $i,
                'live' => (bool) ($row['live'] ?? false),
            ];
        }
        $this->cache->set(self::QUEUE_CACHE_KEY, [
            'updated_at' => gmdate('c'),
            'items' => $items,
        ]);
    }

    /**
     * @return array<string, array{ord: int, live: bool}>
     */
    private function loadQueue(): array
    {
        if ($this->cache === null) {
            return [];
        }
        $entry = $this->cache->get(self::QUEUE_CACHE_KEY);
        $payload = $entry?->payload;
        if (!is_array($payload) || !is_array($payload['items'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($payload['items'] as $id => $val) {
            if (is_array($val)) {
                $out[(string) $id] = [
                    'ord' => (int) ($val['ord'] ?? 0),
                    'live' => (bool) ($val['live'] ?? false),
                ];
            } else {
                // Старый формат: chatId => ord.
                $out[(string) $id] = [
                    'ord' => (int) $val,
                    'live' => false,
                ];
            }
        }

        return $out;
    }
}
