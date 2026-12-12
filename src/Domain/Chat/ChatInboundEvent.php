<?php
declare(strict_types=1);

namespace JobSearch\Domain\Chat;

/**
 * Накопленное входящее событие чата HH (история, не «текущий статус»).
 * Идемпотентный ключ: chat_id + message_id + event_type.
 * raw — исходное наблюдение; классификация отдельно и не затирает raw.
 */
final class ChatInboundEvent
{
    public const TYPE_APPLICATION_SENT = 'application_sent';
    /** Подтверждение регистрации отклика / «рассмотрим резюме» — без действия кандидата. */
    public const TYPE_APPLICATION_ACKNOWLEDGEMENT = 'application_acknowledgement';
    public const TYPE_RESUME_VIEW = 'resume_view';
    public const TYPE_AUTO_GREETING = 'auto_greeting';
    public const TYPE_QUESTIONNAIRE_QUESTION = 'questionnaire_question';
    public const TYPE_EMPLOYER_QUESTION = 'employer_question';
    public const TYPE_INFO_REQUEST = 'info_request';
    public const TYPE_EXTERNAL_FORM = 'external_form';
    public const TYPE_TEST_ASSIGNMENT = 'test_assignment';
    public const TYPE_BOT_INTERVIEW_INVITE = 'bot_interview_invite';
    public const TYPE_CALL_INVITE = 'call_invite';
    public const TYPE_INTERVIEW_INVITE = 'interview_invite';
    public const TYPE_JOB_OFFER = 'job_offer';
    public const TYPE_REJECTION = 'rejection';
    public const TYPE_SYSTEM_MESSAGE = 'system_message';
    public const TYPE_UNKNOWN_INBOUND = 'unknown_inbound';
    public const TYPE_STATUS_CHANGE = 'status_change';
    public const TYPE_PREVIEW_CHANGE = 'preview_change';

    public const SOURCE_CHAT_DATA = 'chat_data';
    public const SOURCE_LIST_PREVIEW_DELTA = 'list_preview_delta';
    public const SOURCE_LIST_STATUS_DELTA = 'list_status_delta';

    public const CONFIDENCE_CONFIRMED = 'confirmed';
    public const CONFIDENCE_AMBIGUOUS = 'ambiguous';
    public const CONFIDENCE_LOW = 'low';

    public const TG_PENDING = 'pending';
    public const TG_SENT = 'sent';
    public const TG_SKIPPED = 'skipped';
    public const TG_FAILED = 'failed';
    public const TG_NOT_REQUIRED = 'not_required';

    /** Обнаружено из-за изменения списка/unread (можно уведомлять). */
    public const DISCOVERY_LIVE_DELTA = 'live_delta';
    /** Впервые увидели в истории без изменения списка (бэкфилл — сохранить, не спамить). */
    public const DISCOVERY_HISTORICAL = 'historical_backfill';

    /**
     * @param list<string> $answerOptions
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $raw исходный снимок (отдельно от классификации)
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly string $chatId,
        public readonly string $messageId,
        public readonly string $vacancyExternalId,
        public readonly string $vacancyTitle,
        public readonly string $companyName,
        public readonly string $resumeExternalId,
        public readonly string $resumeTitle,
        public readonly string $messageText,
        public readonly array $answerOptions,
        public readonly string $messageAt,
        public readonly string $authorKind,
        public readonly string $authorName,
        public readonly string $chatUrl,
        public readonly string $vacancyUrl,
        public readonly string $applicantState,
        public readonly bool $needsReply,
        public readonly string $tgStatus,
        public readonly string $detectedAt,
        public readonly string $source = self::SOURCE_CHAT_DATA,
        public readonly string $confidence = self::CONFIDENCE_AMBIGUOUS,
        public readonly array $raw = [],
        public readonly array $meta = [],
        public readonly string $tgError = '',
        public readonly string $tgSentAt = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'vacancy_id' => $this->vacancyExternalId,
            'vacancy_external_id' => $this->vacancyExternalId,
            'vacancy_title' => $this->vacancyTitle,
            'company_name' => $this->companyName,
            'resume_id' => $this->resumeExternalId,
            'resume_external_id' => $this->resumeExternalId,
            'resume_title' => $this->resumeTitle,
            'message_text' => $this->messageText,
            'answer_options' => $this->answerOptions,
            'message_at' => $this->messageAt,
            'author_kind' => $this->authorKind,
            'author_name' => $this->authorName,
            'sender' => $this->authorName !== '' ? $this->authorName : $this->authorKind,
            'chat_url' => $this->chatUrl,
            'vacancy_url' => $this->vacancyUrl,
            'applicant_state' => $this->applicantState,
            'status' => $this->applicantState,
            'needs_reply' => $this->needsReply,
            'tg_status' => $this->tgStatus,
            'tg_error' => $this->tgError,
            'tg_sent_at' => $this->tgSentAt,
            'detected_at' => $this->detectedAt,
            'source' => $this->source,
            'confidence' => $this->confidence,
            'raw' => $this->raw,
            'meta' => $this->meta,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $options = $row['answer_options'] ?? [];
        if (!is_array($options)) {
            $options = [];
        }
        $cleanOptions = [];
        foreach ($options as $opt) {
            $t = trim((string) $opt);
            if ($t !== '') {
                $cleanOptions[] = $t;
            }
        }
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
        $raw = is_array($row['raw'] ?? null) ? $row['raw'] : [];
        $vacancy = trim((string) ($row['vacancy_external_id'] ?? $row['vacancy_id'] ?? ''));
        $resume = trim((string) ($row['resume_external_id'] ?? $row['resume_id'] ?? ''));

        return new self(
            eventId: trim((string) ($row['event_id'] ?? '')),
            eventType: trim((string) ($row['event_type'] ?? '')),
            chatId: trim((string) ($row['chat_id'] ?? '')),
            messageId: trim((string) ($row['message_id'] ?? '')),
            vacancyExternalId: $vacancy,
            vacancyTitle: trim((string) ($row['vacancy_title'] ?? '')),
            companyName: trim((string) ($row['company_name'] ?? '')),
            resumeExternalId: $resume,
            resumeTitle: trim((string) ($row['resume_title'] ?? '')),
            messageText: (string) ($row['message_text'] ?? ''),
            answerOptions: $cleanOptions,
            messageAt: trim((string) ($row['message_at'] ?? '')),
            authorKind: trim((string) ($row['author_kind'] ?? '')),
            authorName: trim((string) ($row['author_name'] ?? $row['sender'] ?? '')),
            chatUrl: trim((string) ($row['chat_url'] ?? '')),
            vacancyUrl: trim((string) ($row['vacancy_url'] ?? '')),
            applicantState: trim((string) ($row['applicant_state'] ?? $row['status'] ?? '')),
            needsReply: (bool) ($row['needs_reply'] ?? false),
            tgStatus: trim((string) ($row['tg_status'] ?? self::TG_NOT_REQUIRED)),
            detectedAt: trim((string) ($row['detected_at'] ?? '')),
            source: trim((string) ($row['source'] ?? self::SOURCE_CHAT_DATA)),
            confidence: trim((string) ($row['confidence'] ?? self::CONFIDENCE_AMBIGUOUS)),
            raw: $raw,
            meta: $meta,
            tgError: trim((string) ($row['tg_error'] ?? '')),
            tgSentAt: trim((string) ($row['tg_sent_at'] ?? '')),
        );
    }

    public function withTgStatus(string $status, string $error = '', string $sentAt = ''): self
    {
        return $this->copy(tgStatus: $status, tgError: $error, tgSentAt: $sentAt !== '' ? $sentAt : $this->tgSentAt);
    }

    /** @param array<string, mixed> $meta */
    public function withMeta(array $meta): self
    {
        return $this->copy(meta: array_merge($this->meta, $meta));
    }

    public function withTgNotRequired(): self
    {
        return $this->copy(tgStatus: self::TG_NOT_REQUIRED, needsReply: $this->needsReply);
    }

    public function discovery(): string
    {
        return trim((string) ($this->meta['discovery'] ?? self::DISCOVERY_HISTORICAL));
    }

    public function questionOpen(): bool
    {
        if (array_key_exists('question_open', $this->meta)) {
            return (bool) $this->meta['question_open'];
        }

        return $this->needsReply;
    }

    /**
     * Нужно ли действие кандидата (отдельно от event_type).
     * При отсутствии meta — fallback на needs_reply.
     */
    public function actionRequired(): bool
    {
        if (array_key_exists('action_required', $this->meta)) {
            return (bool) $this->meta['action_required'];
        }

        return $this->needsReply;
    }

    public function messageAtUsable(): bool
    {
        return $this->messageAt !== '';
    }

    public static function makeEventId(string $chatId, string $messageId, string $eventType): string
    {
        return hash('sha256', $chatId . '|' . $messageId . '|' . $eventType);
    }

    /** Проекция в формат T02.9 event_journal (confirmed только при confidence=confirmed). */
    public function toJournalRow(): array
    {
        $kind = match ($this->eventType) {
            self::TYPE_INTERVIEW_INVITE => 'invite_interview',
            self::TYPE_CALL_INVITE => 'invite_preliminary_call',
            self::TYPE_BOT_INTERVIEW_INVITE => 'automated_interview',
            self::TYPE_QUESTIONNAIRE_QUESTION => 'questionnaire_request',
            self::TYPE_REJECTION => 'rejection',
            self::TYPE_AUTO_GREETING, self::TYPE_SYSTEM_MESSAGE => 'system_message',
            self::TYPE_INFO_REQUEST, self::TYPE_EMPLOYER_QUESTION => 'substantive_reply',
            self::TYPE_APPLICATION_ACKNOWLEDGEMENT => 'application_acknowledgement',
            default => $this->eventType,
        };

        $usable = $this->messageAtUsable();

        return [
            'event_id' => $this->eventId,
            'hh_vacancy_id' => $this->vacancyExternalId,
            'vacancy_id' => $this->vacancyExternalId,
            'resume_id' => $this->resumeExternalId,
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'event_kind' => $kind,
            'event_type' => $this->eventType,
            // Не подменять пустое message_at временем обнаружения (метрики времени).
            'event_at' => $usable ? $this->messageAt : null,
            'event_at_usable' => $usable,
            'detected_at' => $this->detectedAt,
            'text' => $this->messageText,
            'sender' => $this->authorName !== '' ? $this->authorName : $this->authorKind,
            'status' => $this->applicantState,
            'source' => $this->source,
            'discovery' => $this->discovery(),
            'question_open' => $this->questionOpen(),
            'action_required' => $this->actionRequired(),
            'confidence' => $this->confidence,
            'confirmed' => $this->confidence === self::CONFIDENCE_CONFIRMED,
            'confirmed_by' => $this->confidence === self::CONFIDENCE_CONFIRMED
                ? 'auto_' . $this->source
                : 'unconfirmed_' . $this->confidence,
            'recorded_at' => $this->detectedAt,
            'note' => 'auto from SyncChatList inbound store',
        ];
    }

    private function copy(
        ?string $tgStatus = null,
        ?string $tgError = null,
        ?string $tgSentAt = null,
        ?array $meta = null,
        ?bool $needsReply = null,
    ): self {
        return new self(
            eventId: $this->eventId,
            eventType: $this->eventType,
            chatId: $this->chatId,
            messageId: $this->messageId,
            vacancyExternalId: $this->vacancyExternalId,
            vacancyTitle: $this->vacancyTitle,
            companyName: $this->companyName,
            resumeExternalId: $this->resumeExternalId,
            resumeTitle: $this->resumeTitle,
            messageText: $this->messageText,
            answerOptions: $this->answerOptions,
            messageAt: $this->messageAt,
            authorKind: $this->authorKind,
            authorName: $this->authorName,
            chatUrl: $this->chatUrl,
            vacancyUrl: $this->vacancyUrl,
            applicantState: $this->applicantState,
            needsReply: $needsReply ?? $this->needsReply,
            tgStatus: $tgStatus ?? $this->tgStatus,
            detectedAt: $this->detectedAt,
            source: $this->source,
            confidence: $this->confidence,
            raw: $this->raw,
            meta: $meta ?? $this->meta,
            tgError: $tgError ?? $this->tgError,
            tgSentAt: $tgSentAt ?? $this->tgSentAt,
        );
    }
}
