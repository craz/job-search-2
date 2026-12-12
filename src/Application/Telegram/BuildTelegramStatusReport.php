<?php
declare(strict_types=1);

namespace JobSearch\Application\Telegram;

use JobSearch\Application\Error\AppErrorStore;
use JobSearch\Application\JobApplication\ApplyOfferStore;
use JobSearch\Application\JobApplication\CountConsiderAcrossResumes;
use JobSearch\Application\Schedule\ScheduleStore;
use JobSearch\Infrastructure\Job\JobBusy;

/**
 * Короткий человеческий status для TG DM.
 */
final class BuildTelegramStatusReport
{
    public function __construct(
        private readonly JobBusy $busy,
        private readonly ScheduleStore $schedule,
        private readonly ApplyOfferStore $offer,
        private readonly CountConsiderAcrossResumes $consider,
        private readonly AppErrorStore $errors,
    ) {}

    public function build(): string
    {
        return implode("\n", [
            '<b>Сейчас</b> · ' . $this->mskNowShort(),
            '',
            $this->jobLine(),
            $this->offerLine(),
            $this->considerLine(),
            $this->errorsLine(),
            '',
            $this->scheduleLine(),
        ]);
    }

    private function jobLine(): string
    {
        $j = $this->busy->read();
        $msg = trim((string) ($j['message'] ?? ''));
        $job = trim((string) ($j['job'] ?? $j['step'] ?? ''));
        $updated = isset($j['updated_at']) ? $this->ago((int) $j['updated_at']) : '';

        if ($this->busy->isBusy()) {
            $what = $msg !== '' ? $msg : ($job !== '' ? $job : 'занят');
            $what = $this->humanJob($what, $job);
            $suffix = $updated !== '' ? ' · с ' . $updated : '';

            return '⚙️ <b>HH</b>: ' . $this->e(mb_substr($what, 0, 120)) . $suffix;
        }

        if ($msg !== '' && strtolower(trim((string) ($j['state'] ?? ''))) === 'done') {
            return '✅ <b>HH</b>: свободен · ' . $this->e(mb_substr($msg, 0, 100))
                . ($updated !== '' ? ' (' . $updated . ')' : '');
        }

        return '✅ <b>HH</b>: свободен'
            . ($updated !== '' ? ' · был ' . $updated : '');
    }

    private function offerLine(): string
    {
        $o = $this->offer->read();
        if (!empty($o['pending_go'])) {
            return '🎯 <b>Оффер</b>: go принят, жду свободный HH';
        }
        if ($o['state'] === ApplyOfferStore::STATE_WAITING) {
            $n = (int) $o['offered_n'];

            return '🎯 <b>Оффер</b>: жду go/no'
                . ($n > 0 ? ' · Смотрим было ' . $n : '');
        }
        if ($o['state'] === ApplyOfferStore::STATE_APPLYING) {
            return '🎯 <b>Оффер</b>: откликаюсь…';
        }
        if ($this->offer->isSnoozed()) {
            $until = $this->mskTimeOnly($o['snooze_until']);
            $why = $this->shortOfferWhy($o['last_message']);

            return '⏸ <b>Оффер</b>: пауза до ' . $this->e($until !== '' ? $until : '—')
                . ($why !== '' ? ' · ' . $this->e($why) : '');
        }

        return '🎯 <b>Оффер</b>: готов спросить, когда Смотрим ≥5';
    }

    private function considerLine(): string
    {
        try {
            $snap = $this->consider->count('recent');
        } catch (\Throwable) {
            return '👀 <b>Смотрим</b>: не смог посчитать';
        }
        $bits = [];
        foreach ($snap['by_resume'] as $meta) {
            $n = (int) ($meta['consider'] ?? 0);
            if ($n <= 0) {
                continue;
            }
            $bits[] = $this->shortTitle((string) ($meta['title'] ?? '')) . ' ' . $n;
        }
        $total = (int) $snap['total'];
        if ($bits === []) {
            return '👀 <b>Смотрим</b>: 0';
        }

        return '👀 <b>Смотрим</b>: ' . $total . ' · ' . $this->e(implode(', ', $bits));
    }

    private function errorsLine(): string
    {
        $n = count($this->errors->openVacancyHints());
        if ($n <= 0) {
            return '🩹 <b>Ошибки</b>: нет';
        }

        return '🩹 <b>Ошибки apply</b>: ' . $n . ' открытых';
    }

    private function scheduleLine(): string
    {
        $tasks = $this->schedule->read()['tasks'] ?? [];
        if (!is_array($tasks) || $tasks === []) {
            return '🗓 <b>Расписание</b>: нет данных';
        }
        $labels = [
            'chats' => 'чаты',
            'resume_views' => 'просмотры',
            'vacancies' => 'вакансии',
            'apply_offer' => 'оффер',
        ];
        $bits = [];
        foreach ($labels as $id => $label) {
            $row = $tasks[$id] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $at = $this->mskTimeOnly((string) ($row['last_run_at'] ?? ''));
            if ($at === '') {
                continue;
            }
            $bits[] = $label . ' ' . $at;
        }
        if ($bits === []) {
            return '🗓 <b>Расписание</b>: ещё не бегало';
        }

        return '🗓 <b>Последнее</b>: ' . $this->e(implode(' · ', $bits));
    }

    private function humanJob(string $msg, string $job): string
    {
        $low = mb_strtolower($msg . ' ' . $job, 'UTF-8');
        if (str_contains($low, 'suitable') || str_contains($low, 'serp') || str_contains($low, 'vacancies')) {
            return $msg !== '' ? $msg : 'качаю вакансии';
        }
        if (str_contains($low, 'chat')) {
            return $msg !== '' ? $msg : 'синк чатов';
        }
        if (str_contains($low, 'apply')) {
            return $msg !== '' ? $msg : 'откликаюсь';
        }

        return $msg !== '' ? $msg : 'работаю';
    }

    private function shortOfferWhy(string $last): string
    {
        $last = trim($last);
        if ($last === '') {
            return '';
        }
        if (str_contains(mb_strtolower($last, 'UTF-8'), 'таймаут')) {
            return 'не было ответа';
        }
        if (preg_match('/\bno\b/iu', $last) === 1) {
            return 'ты написал no';
        }
        if (str_contains(mb_strtolower($last, 'UTF-8'), 'прерван')) {
            return 'apply прервался';
        }

        return mb_strlen($last) > 60 ? (mb_substr($last, 0, 57) . '…') : $last;
    }

    private function shortTitle(string $title): string
    {
        if (preg_match('/php/iu', $title) === 1) {
            return 'PHP';
        }
        if (preg_match('/technical\s+project|delivery\s+manager|\btpm\b/iu', $title) === 1) {
            return 'TPM';
        }
        if (preg_match('/project\s+manager|руководитель\s+it/iu', $title) === 1) {
            return 'PM';
        }

        return mb_strlen($title) > 12 ? (mb_substr($title, 0, 11) . '…') : ($title !== '' ? $title : '—');
    }

    private function mskNowShort(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('H:i');
    }

    private function mskTimeOnly(string $iso): string
    {
        $iso = trim($iso);
        if ($iso === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($iso))
                ->setTimezone(new \DateTimeZone('Europe/Moscow'))
                ->format('H:i');
        } catch (\Exception) {
            return '';
        }
    }

    private function ago(int $ts): string
    {
        if ($ts <= 0) {
            return '';
        }
        try {
            return (new \DateTimeImmutable('@' . $ts))
                ->setTimezone(new \DateTimeZone('Europe/Moscow'))
                ->format('H:i');
        } catch (\Exception) {
            return '';
        }
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
