<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Infrastructure\Cache\Cache;

/**
 * Первичные сообщения chat_data → тот же chat_inbound_raw.jsonl (kind=message|chat_fetch).
 * Пишется до классификации; идемпотентно по chat_id+message_id+payload_hash.
 */
final class ChatInboundPrimaryStore
{
    public const CACHE_INDEX_KEY = 'chat_inbound_primary_index';
    public const KIND_MESSAGE = 'message';
    public const KIND_CHAT_FETCH = 'chat_fetch';

    /** @var list<string> */
    private array $errors = [];

    public function __construct(
        private readonly Cache $cache,
        private readonly string $rawJsonlPath,
    ) {}

    /** @return list<string> */
    public function consumeErrors(): array
    {
        $err = $this->errors;
        $this->errors = [];

        return $err;
    }

    /**
     * Сохранить все сообщения chat_data до classify.
     *
     * @param array<string, mixed> $chatData
     *
     * @return array{saved: int, unchanged: int, versions: int, has_more: bool|null, chat_id: string}
     */
    public function ingestChatData(array $chatData, string $detectedAt = ''): array
    {
        $detectedAt = $detectedAt !== '' ? $detectedAt : gmdate('c');
        $chat = is_array($chatData['chat'] ?? null) ? $chatData['chat'] : [];
        $resources = is_array($chatData['resources'] ?? null) ? $chatData['resources'] : [];
        $display = is_array($chatData['display'] ?? null) ? $chatData['display'] : [];

        $chatId = trim((string) ($chat['id'] ?? ''));
        if ($chatId === '') {
            return ['saved' => 0, 'unchanged' => 0, 'versions' => 0, 'has_more' => null, 'chat_id' => ''];
        }

        $messagesWrap = is_array($chat['messages'] ?? null) ? $chat['messages'] : [];
        $items = is_array($messagesWrap['items'] ?? null) ? $messagesWrap['items'] : [];
        $hasMore = array_key_exists('hasMore', $messagesWrap)
            ? (bool) $messagesWrap['hasMore']
            : null;

        [$vacancyId, $resumeId] = $this->resolveIds($chat, $resources);
        $participants = is_array($resources['participants'] ?? null) ? $resources['participants'] : [];
        $currentParticipantId = trim((string) ($chat['currentParticipantId'] ?? ''));

        $index = $this->loadIndex();
        $saved = 0;
        $unchanged = 0;
        $versions = 0;

        foreach ($items as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $messageId = trim((string) ($msg['id'] ?? ''));
            if ($messageId === '') {
                continue;
            }
            $payload = $msg;
            unset($payload['_source']);
            $payloadHash = self::payloadHash($payload);
            $messageKey = self::messageKey($chatId, $messageId);
            $prevHash = is_array($index[$messageKey] ?? null)
                ? (string) ($index[$messageKey]['payload_hash'] ?? '')
                : '';
            if ($prevHash === $payloadHash) {
                $unchanged++;
                continue;
            }

            $author = $this->resolveAuthor($msg, $participants, $currentParticipantId);
            $version = 1;
            if ($prevHash !== '') {
                $version = (int) ($index[$messageKey]['version'] ?? 1) + 1;
                $versions++;
            }

            $row = [
                'kind' => self::KIND_MESSAGE,
                'message_key' => $messageKey,
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'vacancy_id' => $vacancyId,
                'resume_id' => $resumeId,
                'author_kind' => $author['kind'],
                'author_name' => $author['name'],
                'message_at' => trim((string) ($msg['creationTime'] ?? '')),
                'detected_at' => $detectedAt,
                'source' => 'chat_data',
                'payload_hash' => $payloadHash,
                'version' => $version,
                'chat_meta' => [
                    'hasMore' => $hasMore,
                    'title' => trim((string) ($display['title'] ?? '')),
                    'subtitle' => trim((string) ($display['subtitle'] ?? '')),
                ],
                'payload' => $payload,
            ];
            $this->appendJsonl($row);
            $index[$messageKey] = [
                'payload_hash' => $payloadHash,
                'version' => $version,
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'vacancy_id' => $vacancyId,
            ];
            $saved++;
        }

        $this->appendJsonl([
            'kind' => self::KIND_CHAT_FETCH,
            'chat_id' => $chatId,
            'vacancy_id' => $vacancyId,
            'resume_id' => $resumeId,
            'detected_at' => $detectedAt,
            'hasMore' => $hasMore,
            'message_count' => count($items),
            'current_participant_id' => $currentParticipantId,
            'source' => 'chat_data',
        ]);
        $this->persistIndex($index);

        return [
            'saved' => $saved,
            'unchanged' => $unchanged,
            'versions' => $versions,
            'has_more' => $hasMore,
            'chat_id' => $chatId,
        ];
    }

    /**
     * Все актуальные (последняя version) сообщения чата / вакансии.
     *
     * @return list<array<string, mixed>>
     */
    public function messagesFor(?string $chatId = null, ?string $vacancyId = null): array
    {
        $latest = [];
        if (!is_readable($this->rawJsonlPath)) {
            return [];
        }
        $fh = fopen($this->rawJsonlPath, 'rb');
        if ($fh === false) {
            $this->errors[] = 'cannot open ' . $this->rawJsonlPath;

            return [];
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row) || ($row['kind'] ?? '') !== self::KIND_MESSAGE) {
                    continue;
                }
                if ($chatId !== null && (string) ($row['chat_id'] ?? '') !== $chatId) {
                    continue;
                }
                if ($vacancyId !== null && (string) ($row['vacancy_id'] ?? '') !== $vacancyId) {
                    continue;
                }
                $key = (string) ($row['message_key'] ?? '');
                if ($key === '') {
                    $key = self::messageKey((string) $row['chat_id'], (string) $row['message_id']);
                }
                $prev = $latest[$key] ?? null;
                if ($prev === null || (int) ($row['version'] ?? 1) >= (int) ($prev['version'] ?? 1)) {
                    $latest[$key] = $row;
                }
            }
        } finally {
            fclose($fh);
        }

        $out = array_values($latest);
        usort($out, static function (array $a, array $b): int {
            return strcmp((string) ($a['message_at'] ?? ''), (string) ($b['message_at'] ?? ''));
        });

        return $out;
    }

    /** Последний известный hasMore по chat_id (из chat_fetch). */
    public function latestHasMore(string $chatId): ?bool
    {
        if (!is_readable($this->rawJsonlPath)) {
            return null;
        }
        $last = null;
        $fh = fopen($this->rawJsonlPath, 'rb');
        if ($fh === false) {
            return null;
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode(trim($line), true);
                if (!is_array($row) || ($row['kind'] ?? '') !== self::KIND_CHAT_FETCH) {
                    continue;
                }
                if ((string) ($row['chat_id'] ?? '') !== $chatId) {
                    continue;
                }
                if (array_key_exists('hasMore', $row)) {
                    $last = $row['hasMore'] === null ? null : (bool) $row['hasMore'];
                }
            }
        } finally {
            fclose($fh);
        }

        return $last;
    }

    /**
     * Собрать минимальный chat_data для повторной классификации без HH.
     *
     * @return array<string, mixed>|null
     */
    public function rebuildChatData(string $chatId): ?array
    {
        $messages = $this->messagesFor($chatId);
        if ($messages === []) {
            return null;
        }
        $first = $messages[0];
        $items = [];
        foreach ($messages as $row) {
            $payload = is_array($row['payload'] ?? null) ? $row['payload'] : [];
            if ($payload !== []) {
                $items[] = $payload;
            }
        }
        if ($items === []) {
            return null;
        }
        $fetch = $this->latestChatFetch($chatId);

        return [
            'chat' => [
                'id' => $chatId,
                'currentParticipantId' => (string) ($fetch['current_participant_id'] ?? ''),
                'resources' => [
                    'VACANCY' => array_values(array_filter([(string) ($first['vacancy_id'] ?? '')])),
                    'RESUME' => [],
                ],
                'messages' => [
                    'items' => $items,
                    'hasMore' => $this->latestHasMore($chatId),
                ],
            ],
            'resources' => [
                'resumeHashById' => [],
                'resumes' => [],
                'vacancies' => [],
                'participants' => [],
                'negotiation_topics' => [[
                    'vacancyId' => (string) ($first['vacancy_id'] ?? ''),
                    'resumeId' => '',
                    'currentApplicantState' => '',
                ]],
            ],
            'display' => [
                'title' => (string) (($first['chat_meta']['title'] ?? '') ?: ''),
                'subtitle' => (string) (($first['chat_meta']['subtitle'] ?? '') ?: ''),
            ],
            '_primary_resume_id' => (string) ($first['resume_id'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private function latestChatFetch(string $chatId): array
    {
        $last = [];
        if (!is_readable($this->rawJsonlPath)) {
            return $last;
        }
        $fh = fopen($this->rawJsonlPath, 'rb');
        if ($fh === false) {
            return $last;
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode(trim($line), true);
                if (!is_array($row) || ($row['kind'] ?? '') !== self::KIND_CHAT_FETCH) {
                    continue;
                }
                if ((string) ($row['chat_id'] ?? '') !== $chatId) {
                    continue;
                }
                $last = $row;
            }
        } finally {
            fclose($fh);
        }

        return $last;
    }

    public static function messageKey(string $chatId, string $messageId): string
    {
        return hash('sha256', $chatId . '|' . $messageId);
    }

    /** @param array<string, mixed> $payload */
    public static function payloadHash(array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = serialize($payload);
        }

        return hash('sha256', $json);
    }

    /**
     * @param array<string, mixed> $chat
     * @param array<string, mixed> $resources
     *
     * @return array{0: string, 1: string}
     */
    private function resolveIds(array $chat, array $resources): array
    {
        $vacancyId = '';
        $resumeInternal = '';
        $chatRes = is_array($chat['resources'] ?? null) ? $chat['resources'] : [];
        if (is_array($chatRes['VACANCY'] ?? null) && isset($chatRes['VACANCY'][0])) {
            $vacancyId = trim((string) $chatRes['VACANCY'][0]);
        }
        if (is_array($chatRes['RESUME'] ?? null) && isset($chatRes['RESUME'][0])) {
            $resumeInternal = trim((string) $chatRes['RESUME'][0]);
        }
        $topics = is_array($resources['negotiation_topics'] ?? null) ? $resources['negotiation_topics'] : [];
        foreach ($topics as $topic) {
            if (!is_array($topic)) {
                continue;
            }
            if ($vacancyId === '' && isset($topic['vacancyId'])) {
                $vacancyId = trim((string) $topic['vacancyId']);
            }
            if ($resumeInternal === '' && isset($topic['resumeId'])) {
                $resumeInternal = trim((string) $topic['resumeId']);
            }
            break;
        }
        $resumeHashById = is_array($resources['resumeHashById'] ?? null) ? $resources['resumeHashById'] : [];
        $resumes = is_array($resources['resumes'] ?? null) ? $resources['resumes'] : [];
        $resume = is_array($resumes[$resumeInternal] ?? null) ? $resumes[$resumeInternal] : [];
        $resumeExt = trim((string) ($resumeHashById[$resumeInternal] ?? ($resume['hash'] ?? '')));

        return [$vacancyId, $resumeExt !== '' ? $resumeExt : $resumeInternal];
    }

    /**
     * @param array<string, mixed> $msg
     * @param array<string, mixed> $participants
     *
     * @return array{kind: string, name: string}
     */
    private function resolveAuthor(array $msg, array $participants, string $currentParticipantId): array
    {
        $participantId = trim((string) ($msg['participantId'] ?? ''));
        $display = is_array($msg['participantDisplay'] ?? null) ? $msg['participantDisplay'] : [];
        $name = trim((string) ($display['name'] ?? ''));
        $isBot = !empty($display['isBot']);
        $part = is_array($participants[$participantId] ?? null) ? $participants[$participantId] : [];
        $partType = strtoupper(trim((string) ($part['type'] ?? '')));
        if ($name === '' && is_array($part['display'] ?? null)) {
            $name = trim((string) ($part['display']['name'] ?? ''));
        }
        if ($participantId !== '' && $participantId === $currentParticipantId) {
            return ['kind' => 'applicant', 'name' => $name];
        }
        if ($isBot || $partType === 'BOT') {
            return ['kind' => 'bot', 'name' => $name !== '' ? $name : 'bot'];
        }
        if ($partType === 'SYSTEM' || str_contains(mb_strtolower($name, 'UTF-8'), 'система')) {
            return ['kind' => 'system', 'name' => $name !== '' ? $name : 'system'];
        }

        return ['kind' => 'employer', 'name' => $name];
    }

    /** @return array<string, array<string, mixed>> */
    private function loadIndex(): array
    {
        $entry = $this->cache->get(self::CACHE_INDEX_KEY);
        $payload = $entry?->payload;
        if (is_array($payload) && is_array($payload['items'] ?? null) && $payload['items'] !== []) {
            /** @var array<string, array<string, mixed>> $items */
            $items = $payload['items'];

            return $items;
        }

        return $this->rebuildIndexFromJsonl();
    }

    /** @return array<string, array<string, mixed>> */
    private function rebuildIndexFromJsonl(): array
    {
        $index = [];
        if (!is_readable($this->rawJsonlPath)) {
            $this->persistIndex($index);

            return $index;
        }
        $fh = fopen($this->rawJsonlPath, 'rb');
        if ($fh === false) {
            return $index;
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode(trim($line), true);
                if (!is_array($row) || ($row['kind'] ?? '') !== self::KIND_MESSAGE) {
                    continue;
                }
                $key = (string) ($row['message_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $index[$key] = [
                    'payload_hash' => (string) ($row['payload_hash'] ?? ''),
                    'version' => (int) ($row['version'] ?? 1),
                    'chat_id' => (string) ($row['chat_id'] ?? ''),
                    'message_id' => (string) ($row['message_id'] ?? ''),
                    'vacancy_id' => (string) ($row['vacancy_id'] ?? ''),
                ];
            }
        } finally {
            fclose($fh);
        }
        $this->persistIndex($index);

        return $index;
    }

    /** @param array<string, array<string, mixed>> $index */
    private function persistIndex(array $index): void
    {
        $this->cache->set(self::CACHE_INDEX_KEY, [
            'updated_at' => gmdate('c'),
            'count' => count($index),
            'items' => $index,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function appendJsonl(array $row): void
    {
        $dir = dirname($this->rawJsonlPath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $msg = 'primary jsonl mkdir failed: ' . $dir;
            $this->errors[] = $msg;
            error_log('[chat_inbound] ' . $msg);

            return;
        }
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            $msg = 'primary jsonl encode failed';
            $this->errors[] = $msg;
            error_log('[chat_inbound] ' . $msg);

            return;
        }
        $ok = @file_put_contents($this->rawJsonlPath, $line . "\n", FILE_APPEND | LOCK_EX);
        if ($ok === false) {
            $msg = 'primary jsonl write failed: ' . $this->rawJsonlPath;
            $this->errors[] = $msg;
            error_log('[chat_inbound] ' . $msg);
        }
    }
}
