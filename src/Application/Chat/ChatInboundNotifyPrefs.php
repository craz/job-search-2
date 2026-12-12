<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Chat\ChatInboundEvent;

/**
 * Prefs TG: тип уведомления отдельно от analytics confidence.
 */
final class ChatInboundNotifyPrefs
{
    /**
     * @param array<string, bool> $notify
     * @param list<string> $allowAmbiguous
     * @param list<string> $requireConfirmed
     */
    public function __construct(
        private readonly array $notify,
        private readonly array $allowAmbiguous,
        private readonly array $requireConfirmed,
        private readonly bool $requireLiveDelta = true,
        private readonly bool $requireOpenQuestion = true,
        private readonly int $maxRetryFailed = 15,
        /** Preview списка: слать при action_required (лучше лишний ping, чем пропуск). */
        private readonly bool $allowListPreview = true,
    ) {
    }

    public static function fromFile(string $path): self
    {
        $defaults = [
            ChatInboundEvent::TYPE_APPLICATION_SENT => false,
            ChatInboundEvent::TYPE_APPLICATION_ACKNOWLEDGEMENT => false,
            ChatInboundEvent::TYPE_RESUME_VIEW => false,
            ChatInboundEvent::TYPE_AUTO_GREETING => false,
            ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION => true,
            ChatInboundEvent::TYPE_EMPLOYER_QUESTION => true,
            ChatInboundEvent::TYPE_INFO_REQUEST => true,
            ChatInboundEvent::TYPE_EXTERNAL_FORM => true,
            ChatInboundEvent::TYPE_TEST_ASSIGNMENT => true,
            ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE => true,
            ChatInboundEvent::TYPE_CALL_INVITE => true,
            ChatInboundEvent::TYPE_INTERVIEW_INVITE => true,
            ChatInboundEvent::TYPE_JOB_OFFER => true,
            ChatInboundEvent::TYPE_REJECTION => false,
            ChatInboundEvent::TYPE_SYSTEM_MESSAGE => false,
            ChatInboundEvent::TYPE_UNKNOWN_INBOUND => false,
            ChatInboundEvent::TYPE_STATUS_CHANGE => false,
            ChatInboundEvent::TYPE_PREVIEW_CHANGE => false,
        ];
        $allowAmbiguous = [
            ChatInboundEvent::TYPE_EMPLOYER_QUESTION,
            ChatInboundEvent::TYPE_INFO_REQUEST,
            ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION,
            ChatInboundEvent::TYPE_EXTERNAL_FORM,
            ChatInboundEvent::TYPE_TEST_ASSIGNMENT,
        ];
        $requireConfirmed = [
            ChatInboundEvent::TYPE_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_CALL_INVITE,
            ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_JOB_OFFER,
        ];
        $requireLive = true;
        $requireOpen = true;
        $maxRetry = 15;
        $allowPreview = true;

        if (is_readable($path)) {
            $raw = json_decode((string) file_get_contents($path), true);
            if (is_array($raw)) {
                $map = is_array($raw['notify'] ?? null) ? $raw['notify'] : [];
                foreach ($map as $type => $enabled) {
                    if (is_string($type)) {
                        $defaults[$type] = (bool) $enabled;
                    }
                }
                if (is_array($raw['notify_allow_ambiguous_types'] ?? null)) {
                    $allowAmbiguous = array_values(array_filter(array_map('strval', $raw['notify_allow_ambiguous_types'])));
                }
                if (is_array($raw['notify_require_confirmed_types'] ?? null)) {
                    $requireConfirmed = array_values(array_filter(array_map('strval', $raw['notify_require_confirmed_types'])));
                }
                if (array_key_exists('notify_require_live_delta', $raw)) {
                    $requireLive = (bool) $raw['notify_require_live_delta'];
                }
                if (array_key_exists('notify_require_open_question', $raw)) {
                    $requireOpen = (bool) $raw['notify_require_open_question'];
                }
                if (array_key_exists('notify_allow_list_preview', $raw)) {
                    $allowPreview = (bool) $raw['notify_allow_list_preview'];
                }
                if (isset($raw['max_retry_failed'])) {
                    $maxRetry = max(0, (int) $raw['max_retry_failed']);
                }
            }
        }

        return new self(
            $defaults,
            $allowAmbiguous,
            $requireConfirmed,
            $requireLive,
            $requireOpen,
            $maxRetry,
            $allowPreview,
        );
    }

    public function shouldNotify(string $eventType): bool
    {
        return (bool) ($this->notify[$eventType] ?? false);
    }

    public function maxRetryFailed(): int
    {
        return $this->maxRetryFailed;
    }

    /**
     * TG-гейт: тип + action_required + open + live_delta + confidence.
     * list_preview_delta при allowListPreview — fail-open (лучше лишний ping).
     * Invite из preview не шлём (ждём chat_data).
     */
    public function shouldNotifyEvent(ChatInboundEvent $event): bool
    {
        if (!$this->shouldNotify($event->eventType) || !$event->actionRequired()) {
            return false;
        }
        // Status-only без текста сообщения — не шлём.
        if ($event->source === ChatInboundEvent::SOURCE_LIST_STATUS_DELTA) {
            return false;
        }
        $isPreview = $event->source === ChatInboundEvent::SOURCE_LIST_PREVIEW_DELTA;
        if ($isPreview && !$this->allowListPreview) {
            return false;
        }
        if ($this->requireOpenQuestion && !$event->questionOpen()) {
            return false;
        }
        if ($this->requireLiveDelta && $event->discovery() !== ChatInboundEvent::DISCOVERY_LIVE_DELTA) {
            return false;
        }

        if (in_array($event->eventType, $this->requireConfirmed, true)) {
            // Preview не подтверждает invite — иначе ложные «приглашения».
            if ($isPreview) {
                return false;
            }

            return $event->confidence === ChatInboundEvent::CONFIDENCE_CONFIRMED;
        }
        if (in_array($event->eventType, $this->allowAmbiguous, true)) {
            if ($isPreview) {
                // Preview всегда low confidence — всё равно шлём при action_required.
                return in_array($event->confidence, [
                    ChatInboundEvent::CONFIDENCE_CONFIRMED,
                    ChatInboundEvent::CONFIDENCE_AMBIGUOUS,
                    ChatInboundEvent::CONFIDENCE_LOW,
                ], true);
            }

            return in_array($event->confidence, [
                ChatInboundEvent::CONFIDENCE_CONFIRMED,
                ChatInboundEvent::CONFIDENCE_AMBIGUOUS,
            ], true);
        }

        if ($isPreview) {
            return true;
        }

        return $event->confidence === ChatInboundEvent::CONFIDENCE_CONFIRMED;
    }
}
