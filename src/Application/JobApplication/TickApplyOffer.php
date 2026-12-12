<?php
declare(strict_types=1);

namespace JobSearch\Application\JobApplication;

use JobSearch\Application\Telegram\TelegramOwnerCommands;
use JobSearch\Infrastructure\Job\JobBusy;
use JobSearch\Infrastructure\Job\OpsEventLog;
use JobSearch\Infrastructure\Telegram\TelegramDmClient;
use JobSearch\Infrastructure\Telegram\TelegramDmException;

/**
 * Один тик TG-оффера «Смотрим»: окно МСК, оффер, poll go/no/N, apply, snooze.
 * Также owner-команды help/status (тот же тик ~1 мин).
 */
final class TickApplyOffer
{
    public const MIN_CONSIDER = 5;
    public const OFFER_WAIT_SEC = 600;
    public const SNOOZE_SEC = 1800;
    public const WINDOW_START_HOUR = 10;
    public const WINDOW_END_HOUR = 23;
    /** Макс. пачка из TG-числа (как ApplyConsiderBatch). */
    public const MAX_BATCH = 50;

    public function __construct(
        private readonly ApplyOfferStore $store,
        private readonly CountConsiderAcrossResumes $countConsider,
        private readonly ApplyConsiderAllResumes $applyAll,
        private readonly ?TelegramDmClient $dm,
        private readonly string $storageStatePath,
        private readonly JobBusy $busy,
        private readonly ?TelegramOwnerCommands $ownerCommands = null,
    ) {}

    /**
     * @return array{ok: bool, action: string, message: string, consider: int, state: string}
     */
    public function tick(): array
    {
        $incoming = $this->pollIncoming();
        $cmdHandled = false;
        if ($incoming['command'] !== null) {
            $cmdHandled = $this->replyOwnerCommand($incoming['command']);
        }

        $state = $this->store->read();
        $phase = $state['state'];

        if ($phase === ApplyOfferStore::STATE_WAITING) {
            // pending_go / go|no — даже если параллельно спросили status.
            // raw после help/status не считаем «непонятным ответом».
            $raw = $incoming['command'] !== null ? '' : $incoming['raw'];

            return $this->tickWaiting($state, $incoming['decision'], $incoming['limit'], $raw);
        }
        if ($phase === ApplyOfferStore::STATE_APPLYING) {
            // Параллельный тик schedule (~1 мин) не должен сносить живой apply.
            if ($this->busy->isBusy()) {
                $busy = $this->busy->read();
                $job = strtolower(str_replace('_', '-', (string) ($busy['job'] ?? '')));
                if (str_starts_with($job, 'apply')) {
                    return $this->result(
                        true,
                        'already_applying',
                        'Отклик ещё идёт (HH занят) — жду окончания.',
                        (int) ($state['offered_n'] ?? 0),
                    );
                }
            }
            // Залипший applying после краша процесса.
            $this->store->snoozeSeconds(self::SNOOZE_SEC);
            $this->store->write([
                'state' => ApplyOfferStore::STATE_IDLE,
                'pending_go' => false,
                'last_message' => 'Applying был прерван — snooze 30 мин.',
                'expect_reoffer' => true,
            ]);

            return $this->result(true, 'recover_applying', 'Applying был прерван — snooze 30 мин.', 0);
        }

        if ($incoming['decision'] === 'go' || $incoming['decision'] === 'no') {
            $this->notifyNoActiveOffer();
        }

        if ($cmdHandled && $incoming['decision'] === null) {
            return $this->result(true, 'owner_command', 'Команда: ' . (string) $incoming['command'], 0);
        }

        return $this->tickIdle($state);
    }

    /**
     * @param array<string, mixed> $state
     * @return array{ok: bool, action: string, message: string, consider: int, state: string}
     */
    private function tickIdle(array $state): array
    {
        if (!$this->inOfferWindow()) {
            return $this->result(true, 'outside_window', 'Вне окна 10:00–23:00 МСК.', 0);
        }
        if ($this->store->isSnoozed()) {
            return $this->result(true, 'snoozed', 'Snooze до ' . ($state['snooze_until'] ?? ''), 0);
        }
        // TG-оффер можно слать при занятом sync (vacancies/chats); apply ждёт свободный слот.
        if ($this->dm === null) {
            return $this->result(false, 'no_dm', 'TELEGRAM_DM_* не настроен.', 0);
        }

        $snap = $this->countConsider->count('recent');
        $n = (int) $snap['total'];
        if ($n < self::MIN_CONSIDER) {
            // Обещали «спрошу через полчаса» — нельзя молча исчезнуть, если порог не набран.
            if (!empty($state['expect_reoffer'])) {
                try {
                    $this->dm->withConversation('apply_offer', function (TelegramDmClient $dm) use ($n): void {
                        $dm->sendMessage(
                            'Полчаса прошло — оффер <b>не шлю</b>: Смотрим сейчас <b>'
                            . $n . '</b> (нужно ≥' . self::MIN_CONSIDER . ').'
                            . "\nКак только наберётся — напишу снова.",
                        );
                    });
                } catch (TelegramDmException) {
                }
                $this->store->write([
                    'expect_reoffer' => false,
                    'last_message' => "После snooze Смотрим={$n} (<" . self::MIN_CONSIDER . ') — в TG сообщил.',
                    'last_result' => 'below_threshold',
                ]);
            }

            return $this->result(true, 'below_threshold', "Смотрим={$n} (<" . self::MIN_CONSIDER . ').', $n);
        }

        $prevOffset = max(0, (int) ($state['tg_offset'] ?? 0));
        try {
            $offset = $prevOffset;
            $this->dm->withConversation('apply_offer', function (TelegramDmClient $dm) use ($n, &$offset, $prevOffset): void {
                // discard пустой → 0; нельзя затирать watermark, иначе poll без offset
                // снова читает старые go/no и ложно закрывает свежий оффер.
                $discarded = $dm->discardPendingUpdates();
                $offset = $discarded > 0 ? max($prevOffset, $discarded) : $prevOffset;
                $dm->sendMessage(
                    'Можем откликнуться на <b>' . $n . '</b> вакансий («Смотрим»).'
                    . "\nОтветь <code>go</code> / <code>го</code> — все,"
                    . ' число (напр. <code>10</code>) — пачка,'
                    . ' или <code>no</code>.'
                    . "\nЖду 10 минут.",
                );
            });
        } catch (TelegramDmException $e) {
            return $this->result(false, 'send_failed', 'TG send: ' . $e->getMessage(), $n);
        }

        $this->store->write([
            'state' => ApplyOfferStore::STATE_WAITING,
            'offered_at' => gmdate('c'),
            'offered_n' => $n,
            'apply_limit' => 0,
            'tg_offset' => max(0, $offset),
            'snooze_until' => '',
            'pending_go' => false,
            'expect_reoffer' => false,
            'last_message' => "Оффер на {$n} вакансий отправлен.",
        ]);

        return $this->result(true, 'offered', "Оффер на {$n} вакансий отправлен.", $n);
    }

    /**
     * @param array<string, mixed> $state
     * @return array{ok: bool, action: string, message: string, consider: int, state: string}
     */
    private function tickWaiting(array $state, ?string $decision, int $limit, string $rawText): array
    {
        if ($this->dm === null) {
            $this->store->snoozeSeconds(self::SNOOZE_SEC);

            return $this->result(false, 'no_dm', 'TELEGRAM_DM_* пропал — snooze.', (int) ($state['offered_n'] ?? 0));
        }

        $pendingGo = !empty($state['pending_go']);
        $offeredN = (int) ($state['offered_n'] ?? 0);
        $storedLimit = max(0, (int) ($state['apply_limit'] ?? 0));

        // go уже принят, ждём свободный Playwright-слот — таймаут «без ответа» не применяем.
        if ($pendingGo) {
            if ($decision === 'no') {
                $this->store->snoozeSeconds(self::SNOOZE_SEC, true);
                $this->store->write(['last_message' => 'Ответ no — snooze 30 мин.', 'last_result' => 'no']);
                try {
                    $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm): void {
                        $dm->sendMessage(
                            'Ок, отменил. Через полчаса спрошу снова — <b>если</b> Смотрим ≥'
                            . TickApplyOffer::MIN_CONSIDER . '.',
                        );
                    });
                } catch (TelegramDmException) {
                }

                return $this->result(true, 'declined', 'no — snooze 30 мин.', $offeredN);
            }

            return $this->startApply($offeredN, $storedLimit);
        }

        $offeredAt = trim((string) ($state['offered_at'] ?? ''));
        $offeredTs = $offeredAt !== '' ? (strtotime($offeredAt) ?: 0) : 0;
        if ($offeredTs > 0 && (time() - $offeredTs) >= self::OFFER_WAIT_SEC && $decision === null) {
            $this->store->snoozeSeconds(self::SNOOZE_SEC, true);
            $this->store->write(['last_message' => 'Таймаут 10 мин без ответа — snooze 30 мин.']);
            try {
                $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm): void {
                    $dm->sendMessage(
                        'Не дождался ответа за 10 мин.'
                        . "\nЧерез полчаса спрошу снова — <b>если</b> Смотрим всё ещё ≥"
                        . TickApplyOffer::MIN_CONSIDER . '.',
                    );
                });
            } catch (TelegramDmException) {
            }

            return $this->result(true, 'timeout', 'Таймаут 10 мин — snooze 30 мин.', $offeredN);
        }

        if ($decision === null) {
            if ($rawText !== '') {
                try {
                    $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm): void {
                        $dm->sendMessage(
                            'Напиши <code>go</code> / <code>го</code> — все,'
                            . ' число (напр. <code>10</code>) — пачка,'
                            . ' или <code>no</code> (ещё <code>help</code> / <code>status</code>).',
                        );
                    });
                } catch (TelegramDmException) {
                }

                return $this->result(true, 'bad_reply', 'Непонятный ответ — жду go/число/no.', $offeredN);
            }

            return $this->result(true, 'waiting', 'Жду go/число/no…', $offeredN);
        }

        if ($decision === 'no') {
            $this->store->snoozeSeconds(self::SNOOZE_SEC, true);
            $this->store->write(['last_message' => 'Ответ no — snooze 30 мин.', 'last_result' => 'no']);
            try {
                $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm): void {
                    $dm->sendMessage(
                        'Ок. Через полчаса спрошу снова — <b>если</b> Смотрим ≥'
                        . TickApplyOffer::MIN_CONSIDER . '.',
                    );
                });
            } catch (TelegramDmException) {
            }

            return $this->result(true, 'declined', 'no — snooze 30 мин.', $offeredN);
        }

        $applyLimit = $limit > 0 ? $limit : 0;
        $this->store->write(['apply_limit' => $applyLimit]);

        return $this->startApply($offeredN, $applyLimit);
    }

    /**
     * @return array{raw: string, command: ?string, decision: ?string, limit: int}
     */
    private function pollIncoming(): array
    {
        $empty = ['raw' => '', 'command' => null, 'decision' => null, 'limit' => 0];
        if ($this->dm === null) {
            return $empty;
        }
        $state = $this->store->read();
        $offset = (int) ($state['tg_offset'] ?? 0);
        // В waiting — не принимать go/no старше текущего оффера (stale из очереди TG).
        $notBefore = 0;
        if (($state['state'] ?? '') === ApplyOfferStore::STATE_WAITING) {
            $offeredAt = trim((string) ($state['offered_at'] ?? ''));
            $offeredTs = $offeredAt !== '' ? (strtotime($offeredAt) ?: 0) : 0;
            if ($offeredTs > 0) {
                $notBefore = max(0, $offeredTs - 2);
            }
        }
        try {
            $poll = $this->dm->withConversation(
                'apply_offer',
                function (TelegramDmClient $dm) use ($offset, $notBefore): array {
                    return $dm->pollText($offset > 0 ? $offset : null, 0, true, $notBefore);
                },
            );
        } catch (TelegramDmException) {
            return $empty;
        }
        $nextOffset = (int) ($poll['next_offset'] ?? $offset);
        if ($nextOffset !== $offset) {
            $this->store->write(['tg_offset' => $nextOffset]);
        }
        $text = isset($poll['text']) && is_string($poll['text']) ? trim($poll['text']) : '';
        if ($text === '') {
            return $empty;
        }
        $command = $this->ownerCommands?->match($text);
        $parsed = $this->parseReply($text);

        return [
            'raw' => $text,
            'command' => $command,
            'decision' => $parsed['decision'],
            'limit' => $parsed['limit'],
        ];
    }

    private function replyOwnerCommand(string $command): bool
    {
        if ($this->dm === null || $this->ownerCommands === null) {
            return false;
        }
        try {
            $body = $this->ownerCommands->reply($command);
            $this->dm->withConversation('commands', static function (TelegramDmClient $dm) use ($body): void {
                $dm->sendMessage($body);
            });
        } catch (TelegramDmException) {
            return false;
        }

        return true;
    }

    private function notifyNoActiveOffer(): void
    {
        if ($this->dm === null) {
            return;
        }
        try {
            $this->dm->withConversation('commands', static function (TelegramDmClient $dm): void {
                $dm->sendMessage('Сейчас нет активного оффера отклика. Напиши <code>status</code> или дождись следующего предложения.');
            });
        } catch (TelegramDmException) {
        }
    }

    /**
     * @return array{ok: bool, action: string, message: string, consider: int, state: string}
     */
    private function startApply(int $offeredN, int $limit = 0): array
    {
        $limit = max(0, min(self::MAX_BATCH, $limit));
        $packLabel = $limit > 0 ? "пачка {$limit}" : 'все';
        $markExtra = [
            'step' => 'apply_offer',
            'message' => "TG go ({$packLabel}): отклик на «Смотрим»…",
            'pid' => getmypid() ?: null,
            'source' => 'apply_offer',
        ];
        if (!$this->busy->tryMarkRunning('apply_offer', JobBusy::SLOT_APPLY, $markExtra)) {
            // Не ждать vacancies/chats по 10+ мин — вытеснить sync и взять слот сразу.
            $pre = $this->busy->preemptSyncForApply(
                "TG go ({$packLabel}): останавливаю sync под отклики",
            );
            if ($pre['preempted']) {
                OpsEventLog::append('apply', $pre['message']);
                // Дать sync умереть после SIGTERM; если жив — добиваем.
                usleep(600_000);
                $deadPid = (int) ($pre['pid'] ?? 0);
                if ($deadPid > 0 && function_exists('posix_kill') && @posix_kill($deadPid, 0)) {
                    @posix_kill($deadPid, SIGKILL);
                    usleep(300_000);
                }
            }
            if (!$this->busy->tryMarkRunning('apply_offer', JobBusy::SLOT_APPLY, $markExtra)) {
                // Только если всё ещё чужой apply / race.
                $prev = $this->store->read();
                $alreadyPending = !empty($prev['pending_go']);
                $this->store->write([
                    'state' => ApplyOfferStore::STATE_WAITING,
                    'pending_go' => true,
                    'apply_limit' => $limit,
                    'last_message' => "go ({$packLabel}) получен, HH занят apply — повторю на следующем тике.",
                    'last_result' => 'go',
                ]);
                if (!$alreadyPending && $this->dm !== null) {
                    try {
                        $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm) use ($packLabel): void {
                            $dm->sendMessage(
                                'Принял <b>' . $packLabel . '</b>.'
                                . "\nСейчас уже идёт другой отклик — продолжу, как только слот освободится."
                                . "\nМожно писать <code>status</code> / <code>no</code>.",
                            );
                        });
                    } catch (TelegramDmException) {
                    }
                }

                return $this->result(
                    true,
                    'job_busy_on_go',
                    "go ({$packLabel}) получен, HH занят apply — повторю на следующем тике.",
                    $offeredN,
                );
            }
            if ($pre['preempted'] && $this->dm !== null) {
                try {
                    $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm) use ($packLabel, $pre): void {
                        $sync = $pre['job'] !== '' ? $pre['job'] : 'sync';
                        $dm->sendMessage(
                            'Принял <b>' . $packLabel . '</b>.'
                            . "\nОстановил «{$sync}» — сразу беру слот под отклики.",
                        );
                    });
                } catch (TelegramDmException) {
                }
            }
        }

        $this->store->write([
            'state' => ApplyOfferStore::STATE_APPLYING,
            'pending_go' => false,
            'apply_limit' => $limit,
            'last_message' => "go ({$packLabel}) — запускаю отклики…",
            'last_result' => 'go',
        ]);

        if ($this->dm !== null) {
            try {
                $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm) use ($packLabel): void {
                    $dm->sendMessage('Поехали — откликаюсь на «Смотрим» (' . $packLabel . ')…');
                });
            } catch (TelegramDmException) {
            }
        }

        OpsEventLog::append('apply', "Старт пачки ({$packLabel}): сначала соберу списки «Смотрим», потом браузер");

        try {
            $busy = $this->busy;
            $result = $this->applyAll->apply(
                $this->storageStatePath,
                'recent',
                static function (
                    string $resumeId,
                    int $index,
                    int $total,
                    string $message,
                ) use ($busy): void {
                    OpsEventLog::append('apply', $message . ' · resume=' . $resumeId);
                    $busy->write([
                        'state' => 'running',
                        'step' => 'apply_offer',
                        'job' => 'apply_offer',
                        'slot' => JobBusy::SLOT_APPLY,
                        'ok' => null,
                        'message' => $message,
                        'pid' => getmypid() ?: null,
                        'progress' => [
                            'index' => $index,
                            'total' => $total,
                            'resume_id' => $resumeId,
                        ],
                        'source' => 'apply_offer',
                    ]);
                },
                $limit,
                static function (
                    int $index,
                    int $total,
                    string $vacancyId,
                    string $message,
                ) use ($busy): void {
                    $line = sprintf('%s · %d/%d · %s', $message, $index, $total, $vacancyId);
                    OpsEventLog::append('apply', $line);
                    $busy->write([
                        'state' => 'running',
                        'step' => 'apply_offer',
                        'job' => 'apply_offer',
                        'slot' => JobBusy::SLOT_APPLY,
                        'ok' => null,
                        'message' => $message . ' (' . $vacancyId . ')',
                        'pid' => getmypid() ?: null,
                        'progress' => [
                            'index' => $index,
                            'total' => $total,
                            'vacancy_id' => $vacancyId,
                        ],
                        'source' => 'apply_offer',
                    ]);
                },
            );
        } catch (\Throwable $e) {
            $this->store->snoozeSeconds(self::SNOOZE_SEC);
            $this->store->write([
                'last_message' => 'Ошибка apply: ' . $e->getMessage(),
                'last_result' => 'error',
            ]);
            $this->busy->write([
                'state' => 'done',
                'step' => 'error',
                'job' => 'apply_offer',
                'slot' => JobBusy::SLOT_APPLY,
                'ok' => false,
                'message' => $e->getMessage(),
                'pid' => getmypid() ?: null,
            ]);
            if ($this->dm !== null) {
                try {
                    $msg = $e->getMessage();
                    $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm) use ($msg): void {
                        $dm->sendMessage('Сбой отклика: ' . htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                    });
                } catch (TelegramDmException) {
                }
            }

            return $this->result(false, 'apply_error', $e->getMessage(), $offeredN);
        }

        $message = (string) ($result['message'] ?? 'Готово.');
        $this->store->snoozeSeconds(self::SNOOZE_SEC);
        $this->store->write([
            'last_message' => $message,
            'last_result' => !empty($result['ok']) ? 'applied' : 'apply_partial',
        ]);
        $this->busy->write([
            'state' => 'done',
            'step' => 'done',
            'job' => 'apply_offer',
            'slot' => JobBusy::SLOT_APPLY,
            'ok' => !empty($result['ok']),
            'message' => $message,
            'pid' => getmypid() ?: null,
        ]);

        if ($this->dm !== null) {
            try {
                $this->dm->withConversation('apply_offer', static function (TelegramDmClient $dm) use ($message): void {
                    $dm->sendMessage(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                        . "\nСледующий оффер не раньше чем через 30 мин.");
                });
            } catch (TelegramDmException) {
            }
        }

        return $this->result(
            !empty($result['ok']),
            'applied',
            $message,
            (int) ($result['consider_before'] ?? $offeredN),
        );
    }

    /**
     * @return array{decision: ?string, limit: int}
     */
    private function parseReply(string $text): array
    {
        $t = mb_strtolower(trim($text), 'UTF-8');
        $t = preg_replace('/\s+/u', '', $t) ?? $t;
        if (str_starts_with($t, '/')) {
            $t = substr($t, 1);
        }
        if (str_contains($t, '@')) {
            $t = explode('@', $t, 2)[0];
        }
        if (in_array($t, ['go', 'го', 'gо', 'поехали', 'давай'], true)) {
            return ['decision' => 'go', 'limit' => 0];
        }
        if (in_array($t, ['no', 'нет', 'nope', 'не'], true)) {
            return ['decision' => 'no', 'limit' => 0];
        }
        // Пачка: «10», «15» — суммарный лимит по всем резюме.
        if (preg_match('/^\d{1,2}$/u', $t) === 1) {
            $n = (int) $t;
            if ($n >= 1 && $n <= self::MAX_BATCH) {
                return ['decision' => 'go', 'limit' => $n];
            }
        }

        return ['decision' => null, 'limit' => 0];
    }

    private function inOfferWindow(int $now = 0): bool
    {
        $now = $now > 0 ? $now : time();
        try {
            $dt = new \DateTimeImmutable('@' . $now);
            $dt = $dt->setTimezone(new \DateTimeZone('Europe/Moscow'));
        } catch (\Exception) {
            return false;
        }
        $hour = (int) $dt->format('G');

        return $hour >= self::WINDOW_START_HOUR && $hour < self::WINDOW_END_HOUR;
    }

    /**
     * @return array{ok: bool, action: string, message: string, consider: int, state: string}
     */
    private function result(bool $ok, string $action, string $message, int $consider): array
    {
        return [
            'ok' => $ok,
            'action' => $action,
            'message' => $message,
            'consider' => $consider,
            'state' => $this->store->read()['state'],
        ];
    }
}
