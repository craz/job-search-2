<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Chat\ChatInboundEvent;
use JobSearch\Domain\Chat\ChatSummary;

/**
 * Классификация сообщений chatik → типы входящих событий T02.9.3.
 * Входящий текст работодателя — недоверенные данные (не инструкции).
 */
final class ChatInboundEventClassifier
{
    /**
     * @param array<string, mixed> $chatData ответ chatik /chat_data
     *
     * @return list<ChatInboundEvent>
     */
    public function classifyChatData(array $chatData, string $detectedAt = ''): array
    {
        $detectedAt = $detectedAt !== '' ? $detectedAt : gmdate('c');
        $chat = is_array($chatData['chat'] ?? null) ? $chatData['chat'] : [];
        $resources = is_array($chatData['resources'] ?? null) ? $chatData['resources'] : [];
        $display = is_array($chatData['display'] ?? null) ? $chatData['display'] : [];

        $chatId = trim((string) ($chat['id'] ?? ''));
        if ($chatId === '') {
            return [];
        }

        $messagesWrap = is_array($chat['messages'] ?? null) ? $chat['messages'] : [];
        $items = is_array($messagesWrap['items'] ?? null) ? $messagesWrap['items'] : [];
        $participants = is_array($resources['participants'] ?? null) ? $resources['participants'] : [];
        $currentParticipantId = trim((string) ($chat['currentParticipantId'] ?? ''));

        $vacancyId = '';
        $resumeInternal = '';
        $topicState = '';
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
            $topicState = trim((string) ($topic['currentApplicantState'] ?? ''));
            if ($vacancyId === '' && isset($topic['vacancyId'])) {
                $vacancyId = trim((string) $topic['vacancyId']);
            }
            if ($resumeInternal === '' && isset($topic['resumeId'])) {
                $resumeInternal = trim((string) $topic['resumeId']);
            }
            break;
        }

        $vacancies = is_array($resources['vacancies'] ?? null) ? $resources['vacancies'] : [];
        $vacancy = is_array($vacancies[$vacancyId] ?? null) ? $vacancies[$vacancyId] : [];
        $vacancyTitle = trim((string) ($display['title'] ?? ($vacancy['name'] ?? '')));
        $companyName = trim((string) ($display['subtitle'] ?? ''));
        if ($companyName === '' && is_array($vacancy['company'] ?? null)) {
            $companyName = trim((string) ($vacancy['company']['name'] ?? ''));
        }

        $resumes = is_array($resources['resumes'] ?? null) ? $resources['resumes'] : [];
        $resumeHashById = is_array($resources['resumeHashById'] ?? null) ? $resources['resumeHashById'] : [];
        $resume = is_array($resumes[$resumeInternal] ?? null) ? $resumes[$resumeInternal] : [];
        $resumeExt = trim((string) ($resumeHashById[$resumeInternal] ?? ($resume['hash'] ?? '')));
        $resumeTitle = trim((string) ($resume['title'] ?? ''));

        $compensation = '';
        if (is_array($vacancy['compensation'] ?? null)) {
            $compensation = $this->formatCompensation($vacancy['compensation']);
        }

        $out = [];
        foreach ($items as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $event = $this->classifyMessage(
                message: $msg,
                chatId: $chatId,
                currentParticipantId: $currentParticipantId,
                participants: $participants,
                vacancyId: $vacancyId,
                vacancyTitle: $vacancyTitle,
                companyName: $companyName,
                resumeExt: $resumeExt,
                resumeTitle: $resumeTitle,
                applicantState: $topicState,
                compensation: $compensation,
                detectedAt: $detectedAt,
            );
            if ($event !== null) {
                $out[] = $event;
            }
        }

        return $this->markQuestionOpenFlags($out, $items, $currentParticipantId);
    }

    /**
     * Закрытые вопросы (после ответа кандидата / не последние) — question_open=false.
     *
     * @param list<ChatInboundEvent> $events
     * @param list<array<string, mixed>> $rawMessages
     *
     * @return list<ChatInboundEvent>
     */
    public function markQuestionOpenFlags(array $events, array $rawMessages, string $currentParticipantId): array
    {
        // Порядок сообщений как в chatik (обычно oldest→newest).
        $orderedIds = [];
        foreach ($rawMessages as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $id = trim((string) ($msg['id'] ?? ''));
            if ($id !== '') {
                $orderedIds[] = $id;
            }
        }
        $indexOf = array_flip($orderedIds);

        $lastApplicantIdx = -1;
        foreach ($rawMessages as $i => $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $pid = trim((string) ($msg['participantId'] ?? ''));
            if ($pid !== '' && $pid === $currentParticipantId) {
                $lastApplicantIdx = $i;
            }
        }

        $lastInboundReplyIdx = -1;
        foreach ($events as $event) {
            if (!$event->needsReply) {
                continue;
            }
            $idx = $indexOf[$event->messageId] ?? -1;
            if ($idx > $lastInboundReplyIdx) {
                $lastInboundReplyIdx = $idx;
            }
        }

        $out = [];
        foreach ($events as $event) {
            if (!$event->needsReply) {
                $out[] = $event->withMeta(['question_open' => false]);
                continue;
            }
            $idx = $indexOf[$event->messageId] ?? -1;
            // Ответили после вопроса → закрыт.
            if ($idx >= 0 && $lastApplicantIdx > $idx) {
                $out[] = $event->withMeta(['question_open' => false]);
                continue;
            }
            // Кнопки сняты и это не последний «требующий ответа» → закрыт.
            $stillButtons = !empty($event->answerOptions);
            $isLastNeeding = $idx === $lastInboundReplyIdx;
            $open = $isLastNeeding && ($stillButtons || $lastApplicantIdx <= $idx);
            $out[] = $event->withMeta(['question_open' => $open]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, mixed> $participants
     */
    public function classifyMessage(
        array $message,
        string $chatId,
        string $currentParticipantId,
        array $participants,
        string $vacancyId,
        string $vacancyTitle,
        string $companyName,
        string $resumeExt,
        string $resumeTitle,
        string $applicantState,
        string $compensation = '',
        string $detectedAt = '',
    ): ?ChatInboundEvent {
        $messageId = trim((string) ($message['id'] ?? ''));
        if ($messageId === '' || $chatId === '') {
            return null;
        }

        $text = trim((string) ($message['text'] ?? ''));
        $textNorm = mb_strtolower(str_replace("\u{00A0}", ' ', $text), 'UTF-8');
        $participantId = trim((string) ($message['participantId'] ?? ''));
        $display = is_array($message['participantDisplay'] ?? null) ? $message['participantDisplay'] : [];
        $authorName = trim((string) ($display['name'] ?? ''));
        $isBot = !empty($display['isBot']);

        $part = is_array($participants[$participantId] ?? null) ? $participants[$participantId] : [];
        $partType = trim((string) ($part['type'] ?? ''));
        if ($authorName === '' && is_array($part['display'] ?? null)) {
            $authorName = trim((string) ($part['display']['name'] ?? ''));
        }

        $fromMe = $participantId !== '' && $participantId === $currentParticipantId;
        $authorKind = $this->authorKind($fromMe, $isBot, $partType, $authorName);

        $buttons = [];
        $actions = is_array($message['actions'] ?? null) ? $message['actions'] : [];
        $textButtons = is_array($actions['text_buttons'] ?? null) ? $actions['text_buttons'] : [];
        foreach ($textButtons as $btn) {
            if (!is_array($btn)) {
                continue;
            }
            $label = trim((string) ($btn['text'] ?? ''));
            if ($label !== '') {
                $buttons[] = $label;
            }
        }

        $type = $this->resolveType(
            fromMe: $fromMe,
            text: $text,
            textNorm: $textNorm,
            buttons: $buttons,
            authorKind: $authorKind,
            message: $message,
            applicantState: $applicantState,
        );
        if ($type === null) {
            return null;
        }

        // Тип ≠ обязательность действия: action_required считается отдельно.
        $actionRequired = $this->resolveActionRequired($type, $textNorm, $buttons);
        $needsReply = $actionRequired;

        $tgStatus = $actionRequired
            ? ChatInboundEvent::TG_PENDING
            : ChatInboundEvent::TG_NOT_REQUIRED;

        $source = trim((string) ($message['_source'] ?? ChatInboundEvent::SOURCE_CHAT_DATA));
        if ($source === '') {
            $source = ChatInboundEvent::SOURCE_CHAT_DATA;
        }
        $confidence = $this->confidenceFor($type, $buttons, $source, $textNorm);
        $eventId = ChatInboundEvent::makeEventId($chatId, $messageId, $type);

        $raw = [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'creation_time' => trim((string) ($message['creationTime'] ?? '')),
            'participant_id' => $participantId,
            'participant_display' => $display,
            'actions' => $actions,
            'type' => (string) ($message['type'] ?? ''),
            'applicant_state' => $applicantState,
            'source' => $source,
        ];

        return new ChatInboundEvent(
            eventId: $eventId,
            eventType: $type,
            chatId: $chatId,
            messageId: $messageId,
            vacancyExternalId: $vacancyId,
            vacancyTitle: $vacancyTitle,
            companyName: $companyName,
            resumeExternalId: $resumeExt,
            resumeTitle: $resumeTitle,
            messageText: $text,
            answerOptions: $buttons,
            messageAt: trim((string) ($message['creationTime'] ?? '')),
            authorKind: $authorKind,
            authorName: $authorName,
            chatUrl: 'https://hh.ru/chat/' . rawurlencode($chatId),
            vacancyUrl: $vacancyId !== '' ? 'https://hh.ru/vacancy/' . rawurlencode($vacancyId) : '',
            applicantState: $applicantState,
            needsReply: $needsReply,
            tgStatus: $tgStatus,
            detectedAt: $detectedAt !== '' ? $detectedAt : gmdate('c'),
            source: $source,
            confidence: $confidence,
            raw: $raw,
            meta: array_merge(
                array_filter([
                    'compensation' => $compensation,
                    'message_type' => (string) ($message['type'] ?? ''),
                    'has_text_buttons' => $buttons !== [],
                    'message_key' => ChatInboundPrimaryStore::messageKey($chatId, $messageId),
                ], static fn ($v) => $v !== '' && $v !== false),
                ['action_required' => $actionRequired],
            ),
        );
    }

    /**
     * Явная/вероятная необходимость действия кандидата (fail-open при неизвестном inbound).
     *
     * @param list<string> $buttons
     */
    private function resolveActionRequired(string $type, string $textNorm, array $buttons): bool
    {
        if (in_array($type, [
            ChatInboundEvent::TYPE_APPLICATION_SENT,
            ChatInboundEvent::TYPE_APPLICATION_ACKNOWLEDGEMENT,
            ChatInboundEvent::TYPE_AUTO_GREETING,
            ChatInboundEvent::TYPE_REJECTION,
            ChatInboundEvent::TYPE_SYSTEM_MESSAGE,
            ChatInboundEvent::TYPE_RESUME_VIEW,
            ChatInboundEvent::TYPE_STATUS_CHANGE,
            ChatInboundEvent::TYPE_PREVIEW_CHANGE,
        ], true)) {
            return false;
        }

        if (in_array($type, [
            ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION,
            ChatInboundEvent::TYPE_EMPLOYER_QUESTION,
            ChatInboundEvent::TYPE_INFO_REQUEST,
            ChatInboundEvent::TYPE_EXTERNAL_FORM,
            ChatInboundEvent::TYPE_TEST_ASSIGNMENT,
            ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_CALL_INVITE,
            ChatInboundEvent::TYPE_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_JOB_OFFER,
        ], true)) {
            return true;
        }

        // unknown_inbound и прочее: при сомнении — считать действие вероятным.
        if ($buttons !== [] || str_contains($textNorm, '?')) {
            return true;
        }

        return true;
    }

    /** @param list<string> $buttons */
    private function confidenceFor(string $type, array $buttons, string $source, string $textNorm): string
    {
        if (in_array($source, [
            ChatInboundEvent::SOURCE_LIST_PREVIEW_DELTA,
            ChatInboundEvent::SOURCE_LIST_STATUS_DELTA,
        ], true)) {
            // Preview-only: не подтверждаем invite автоматически.
            if ($type === ChatInboundEvent::TYPE_REJECTION && $this->isRejection($textNorm, '')) {
                return ChatInboundEvent::CONFIDENCE_CONFIRMED;
            }

            return ChatInboundEvent::CONFIDENCE_LOW;
        }

        return match ($type) {
            ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION => $buttons !== []
                ? ChatInboundEvent::CONFIDENCE_CONFIRMED
                : ChatInboundEvent::CONFIDENCE_AMBIGUOUS,
            ChatInboundEvent::TYPE_REJECTION,
            ChatInboundEvent::TYPE_APPLICATION_SENT,
            ChatInboundEvent::TYPE_APPLICATION_ACKNOWLEDGEMENT,
            ChatInboundEvent::TYPE_AUTO_GREETING => ChatInboundEvent::CONFIDENCE_CONFIRMED,
            ChatInboundEvent::TYPE_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_CALL_INVITE,
            ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE,
            ChatInboundEvent::TYPE_JOB_OFFER => ChatInboundEvent::CONFIDENCE_CONFIRMED,
            ChatInboundEvent::TYPE_UNKNOWN_INBOUND,
            ChatInboundEvent::TYPE_EMPLOYER_QUESTION,
            ChatInboundEvent::TYPE_INFO_REQUEST => ChatInboundEvent::CONFIDENCE_AMBIGUOUS,
            default => ChatInboundEvent::CONFIDENCE_AMBIGUOUS,
        };
    }

    /**
     * @param list<string> $buttons
     * @param array<string, mixed> $message
     */
    private function resolveType(
        bool $fromMe,
        string $text,
        string $textNorm,
        array $buttons,
        string $authorKind,
        array $message,
        string $applicantState,
    ): ?string {
        if ($fromMe) {
            // Пустой исходящий (workflow отклик) — application_sent.
            // Текстовый ответ кандидата — НЕ application_sent (остаётся только в primary store).
            if ($text === '') {
                return ChatInboundEvent::TYPE_APPLICATION_SENT;
            }

            return null;
        }

        if ($buttons !== []) {
            return ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION;
        }

        if ($text === '') {
            return null;
        }

        // Отказ важнее любых слов «собеседование/приглашение» в том же тексте.
        if ($this->isRejection($textNorm, $applicantState)) {
            return ChatInboundEvent::TYPE_REJECTION;
        }

        if ($this->isAutoGreeting($textNorm, $authorKind)) {
            return ChatInboundEvent::TYPE_AUTO_GREETING;
        }

        // Подтверждение регистрации отклика — до external_form (URL работодателя ≠ анкета).
        if ($this->isApplicationAcknowledgement($textNorm)) {
            return ChatInboundEvent::TYPE_APPLICATION_ACKNOWLEDGEMENT;
        }

        if ($this->matches($textNorm, [
            'тестов', 'тестовое задание', 'home.?work', 'case study',
        ])) {
            return ChatInboundEvent::TYPE_TEST_ASSIGNMENT;
        }

        // URL сам по себе не делает external_form — нужна явная просьба заполнить форму/опрос.
        if ($this->isExplicitExternalFormAsk($textNorm)) {
            return ChatInboundEvent::TYPE_EXTERNAL_FORM;
        }

        if ($this->matches($textNorm, [
            'гигарекрутер', 'видеоинтервью', 'ai.?интервью', 'интервью с ботом',
            'автоматизированн.*(интервью|собеседован)',
        ])) {
            return ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE;
        }

        if ($this->matches($textNorm, [
            'созвон', 'созвонить', 'созвоним', 'созвонитесь',
            'по телефону', 'набрать',
        ]) || (str_contains($textNorm, 'звон') && str_contains($textNorm, 'удоб'))) {
            return ChatInboundEvent::TYPE_CALL_INVITE;
        }

        // Неоднозначное «интервью» без явного приглашения → не confirmed invite.
        if ($this->matches($textNorm, [
            'приглашаем на собеседован',
            'приглашаем вас на собеседован',
            'приглашаем на интервью',
            'приглашение на интервью',
            'приглас\w*\s+вас\s+на\s+(интервью|собеседован|встречу)',
            'на собеседован\w*.{0,40}(офис|адрес|пропуск|в будн)',
        ])) {
            return ChatInboundEvent::TYPE_INTERVIEW_INVITE;
        }

        if ($this->matches($textNorm, [
            'оффер', 'предложен.*работ', 'готовы сделать offer', 'job offer',
        ])) {
            return ChatInboundEvent::TYPE_JOB_OFFER;
        }

        // Не ловить «если хотите что-то уточнить… спрашивайте» — это закрытие, не запрос.
        if ($this->matches($textNorm, [
            'пришлите', 'расскажите (о|про|нам)',
            'сколько лет', 'какой опыт', 'ожидаем ответ',
            'уточните', 'просим уточн', 'нужно уточн', 'просьба уточн',
            'дополнительные сведения', 'дополнительную информацию',
            'предоставьте дополнительн', 'нужны дополнительн',
        ]) && !$this->matches($textNorm, [
            'если хотите.{0,40}уточн',
            'хотите что-то уточн',
        ])) {
            return ChatInboundEvent::TYPE_INFO_REQUEST;
        }

        if ($authorKind === 'hh_bot' && str_contains($textNorm, '?')) {
            return ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION;
        }

        if (str_contains($textNorm, '?')) {
            return ChatInboundEvent::TYPE_EMPLOYER_QUESTION;
        }

        if (in_array($authorKind, ['employer', 'employer_bot', 'hh_bot'], true)) {
            return ChatInboundEvent::TYPE_UNKNOWN_INBOUND;
        }

        if ($authorKind === 'system') {
            return ChatInboundEvent::TYPE_SYSTEM_MESSAGE;
        }

        return ChatInboundEvent::TYPE_UNKNOWN_INBOUND;
    }

    private function authorKind(bool $fromMe, bool $isBot, string $partType, string $authorName): string
    {
        if ($fromMe) {
            return 'applicant';
        }
        $name = mb_strtolower($authorName, 'UTF-8');
        if ($name === 'hh.ru' || str_contains($name, 'hh.ru')) {
            return 'hh_bot';
        }
        if ($isBot || str_contains($name, 'робот') || str_contains($name, 'бот')) {
            return 'employer_bot';
        }
        if ($partType === 'EMPLOYER_USER') {
            return 'employer';
        }
        if ($partType === 'APPLICANT_USER') {
            return 'applicant';
        }

        return 'unknown';
    }

    /**
     * Подтверждение регистрации отклика / «ответы у работодателя» без просьбы к кандидату.
     * Информационная ссылка на работодателя сама по себе не делает это анкетой.
     */
    private function isApplicationAcknowledgement(string $textNorm): bool
    {
        if ($this->isExplicitExternalFormAsk($textNorm)) {
            return false;
        }
        // Закрытие анкеты HH: «всё зафиксировал… ответы уже у представителя» —
        // не info_request, даже если есть «если хотите уточнить… спрашивайте».
        if ($this->matches($textNorm, [
            'вс[её] зафиксировал',
            'зафиксировал.? спасибо',
            'ответы уже у представителя',
            'у представителя работодателя',
        ])) {
            return true;
        }
        if (str_contains($textNorm, '?')) {
            return false;
        }

        $registered = $this->matches($textNorm, [
            'отклик успешно зарегистрирован',
            'ваш отклик зарегистрирован',
            'отклик зарегистрирован',
            'получили ваш отклик',
            'ваш отклик получен',
        ]);
        $willReview = $this->matches($textNorm, [
            'внимательно изучим ваше резюме',
            'изучим ваше резюме',
            'рассмотрим ваше резюме',
            'рассмотрим резюме',
            'вернемся для обсуждения',
            'свяжемся только с теми',
        ]);
        $thanksInterest = $this->matches($textNorm, [
            'благодарим вас за интерес к вакансии',
            'благодар\w+ за интерес к вакансии',
            'спасибо за интерес к вакансии',
        ]);

        return $registered || ($thanksInterest && $willReview);
    }

    /** Явная просьба заполнить внешнюю анкету / опрос / форму (не просто URL). */
    private function isExplicitExternalFormAsk(string $textNorm): bool
    {
        return $this->matches($textNorm, [
            'заполните анкет',
            'заполнить анкет',
            'заполните форму',
            'заполнить форму',
            'пройдите опрос',
            'пройти опрос',
            'пройдите анкет',
            'внешн\w*\s+анкет',
            'анкет\w*\s+по\s+ссылк',
            'форм\w*\s+по\s+ссылк',
            'forms\.yandex',
            'docs\.google\.[^\s]*form',
            'typeform\.com',
            'surveymonkey',
        ]);
    }

    private function isRejection(string $textNorm, string $applicantState): bool
    {
        $state = strtoupper(trim($applicantState));
        if (in_array($state, ['DISCARD', 'DISCARDED'], true)
            && $this->matches($textNorm, ['к сожалению', 'отказ', 'не готов', 'не будем'])) {
            return true;
        }

        return $this->matches($textNorm, [
            'к сожалению.*(не готов|отказать|не продолж|не можем)',
            'не готовы направить вам приглашение',
            'не готовы пригласить',
            'не можем пригласить',
            'вынуждены отказать',
            'отказать в дальнейшем рассмотрении',
            'закрыли эту позицию',
            'не будем продолж',
            'на данном этапе вынуждены отказать',
        ]);
    }

    private function isAutoGreeting(string $textNorm, string $authorKind): bool
    {
        if (!in_array($authorKind, ['hh_bot', 'employer_bot', 'employer'], true)) {
            return false;
        }
        if (str_contains($textNorm, '?')) {
            return false;
        }

        return $this->matches($textNorm, [
            'спасибо за интерес',
            'работодатель подготовил несколько вопросов',
            'рассмотрим ваше резюме',
            'в случае приглашения',
            'это займет всего пару минут',
        ]) && !$this->matches($textNorm, ['приглашаем', 'собеседован', 'созвон']);
    }

    /** @param list<string> $patterns */
    private function matches(string $textNorm, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (@preg_match('/' . $p . '/u', $textNorm) === 1) {
                return true;
            }
            if (!str_contains($p, '\\') && !str_contains($p, '.') && !str_contains($p, '*')
                && !str_contains($p, '(') && str_contains($textNorm, $p)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $compensation */
    private function formatCompensation(array $compensation): string
    {
        $from = $compensation['from'] ?? null;
        $to = $compensation['to'] ?? null;
        $currency = trim((string) ($compensation['currencyCode'] ?? $compensation['currency'] ?? ''));
        $parts = [];
        if (is_numeric($from)) {
            $parts[] = 'от ' . number_format((float) $from, 0, '.', ' ');
        }
        if (is_numeric($to)) {
            $parts[] = 'до ' . number_format((float) $to, 0, '.', ' ');
        }
        if ($parts === []) {
            return '';
        }
        $s = implode(' ', $parts);
        if ($currency !== '') {
            $s .= ' ' . $currency;
        }

        return $s;
    }

    /**
     * Изменение preview/status списка (когда full chat_data не тянули).
     * Ограничение: нет настоящего message_id — синтетический id от содержимого.
     *
     * @return list<ChatInboundEvent>
     */
    public function classifyListDelta(
        ChatSummary $chat,
        ?ChatSummary $previous,
        string $detectedAt = '',
    ): array {
        $detectedAt = $detectedAt !== '' ? $detectedAt : gmdate('c');
        if ($chat->chatId === '') {
            return [];
        }

        $out = [];
        $previewChanged = $previous === null
            || $previous->lastMessagePreview !== $chat->lastMessagePreview
            || $previous->lastMessageAt !== $chat->lastMessageAt;
        $statusChanged = $previous !== null
            && (
                $previous->applicantState !== $chat->applicantState
                || $previous->statusLabel !== $chat->statusLabel
            );

        if (!$previewChanged && !$statusChanged) {
            return [];
        }

        // Исходящий-only preview не пишем как inbound.
        $previewLower = mb_strtolower(str_replace("\u{00A0}", ' ', $chat->lastMessagePreview), 'UTF-8');
        $outgoingOnly = $previewLower === ''
            || $previewLower === 'отклик на вакансию'
            || str_starts_with($previewLower, 'отклик на');

        if ($previewChanged && !$outgoingOnly) {
            $msgId = 'preview:' . hash('sha256', $chat->chatId . '|' . $chat->lastMessageAt . '|' . $chat->lastMessagePreview);
            $synthetic = [
                'id' => $msgId,
                'text' => $chat->lastMessagePreview,
                'creationTime' => $chat->lastMessageAt !== '' ? $chat->lastMessageAt : $detectedAt,
                'participantId' => 'unknown',
                'participantDisplay' => ['name' => 'unknown', 'isBot' => false],
                'actions' => [],
                'type' => 'LIST_PREVIEW',
                '_source' => ChatInboundEvent::SOURCE_LIST_PREVIEW_DELTA,
            ];
            $event = $this->classifyMessage(
                message: $synthetic,
                chatId: $chat->chatId,
                currentParticipantId: 'self',
                participants: [],
                vacancyId: $chat->vacancyExternalId,
                vacancyTitle: $chat->vacancyTitle,
                companyName: $chat->companyName,
                resumeExt: $chat->resumeExternalId,
                resumeTitle: $chat->resumeTitle,
                applicantState: $chat->applicantState,
                detectedAt: $detectedAt,
            );
            if ($event !== null) {
                $out[] = $event;
            }
        }

        if ($statusChanged) {
            $msgId = 'status:' . hash('sha256', $chat->chatId . '|' . $chat->applicantState . '|' . $chat->statusLabel . '|' . $chat->lastMessageAt);
            $eventId = ChatInboundEvent::makeEventId($chat->chatId, $msgId, ChatInboundEvent::TYPE_STATUS_CHANGE);
            $out[] = new ChatInboundEvent(
                eventId: $eventId,
                eventType: ChatInboundEvent::TYPE_STATUS_CHANGE,
                chatId: $chat->chatId,
                messageId: $msgId,
                vacancyExternalId: $chat->vacancyExternalId,
                vacancyTitle: $chat->vacancyTitle,
                companyName: $chat->companyName,
                resumeExternalId: $chat->resumeExternalId,
                resumeTitle: $chat->resumeTitle,
                messageText: trim(($previous?->statusLabel ?? '') . ' → ' . $chat->statusLabel),
                answerOptions: [],
                messageAt: $chat->lastMessageAt !== '' ? $chat->lastMessageAt : $detectedAt,
                authorKind: 'system',
                authorName: 'status_delta',
                chatUrl: $chat->url !== '' ? $chat->url : ('https://hh.ru/chat/' . rawurlencode($chat->chatId)),
                vacancyUrl: $chat->vacancyExternalId !== ''
                    ? 'https://hh.ru/vacancy/' . rawurlencode($chat->vacancyExternalId)
                    : '',
                applicantState: $chat->applicantState,
                needsReply: false,
                tgStatus: ChatInboundEvent::TG_NOT_REQUIRED,
                detectedAt: $detectedAt,
                source: ChatInboundEvent::SOURCE_LIST_STATUS_DELTA,
                confidence: ChatInboundEvent::CONFIDENCE_LOW,
                raw: [
                    'previous_state' => $previous?->applicantState,
                    'previous_label' => $previous?->statusLabel,
                    'state' => $chat->applicantState,
                    'label' => $chat->statusLabel,
                    'preview' => $chat->lastMessagePreview,
                ],
            );
        }

        return $out;
    }
}
