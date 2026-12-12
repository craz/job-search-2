<?php
declare(strict_types=1);

namespace JobSearch\Application\Telegram;

/**
 * Команды владельца в TG DM: help / status (и без слэша).
 * Меню «/» в клиенте — через {@see botMenuCommands()} → setMyCommands.
 */
final class TelegramOwnerCommands
{
    public const MENU_CACHE_KEY = 'telegram_bot_commands';

    public function __construct(
        private readonly BuildTelegramStatusReport $status,
    ) {}

    /**
     * Список для Bot API setMyCommands (кнопка «/» в поле ввода).
     *
     * @return list<array{command: string, description: string}>
     */
    public static function botMenuCommands(): array
    {
        return [
            ['command' => 'help', 'description' => 'Список команд'],
            ['command' => 'status', 'description' => 'Jobs, schedule, Смотрим, оффер'],
        ];
    }

    public function helpText(): string
    {
        return implode("\n", [
            '<b>Команды job_search_2</b>',
            '',
            '<code>help</code> / <code>/help</code> / <code>помощь</code> — это сообщение',
            '<code>status</code> / <code>/status</code> / <code>статус</code> — jobs, schedule, оффер, Смотрим',
            '',
            '<b>Оффер отклика</b> (когда бот сам пишет «Можем откликнуться…»):',
            '<code>go</code> / <code>го</code> — откликнуться на всё «Смотрим» (recent)',
            '<code>no</code> — отложить на 30 мин',
            '',
            'Команды читаются ~раз в минуту (тик apply-offer). Меню «/» — setMyCommands.',
        ]);
    }

    /**
     * @return 'help'|'status'|null
     */
    public function match(string $text): ?string
    {
        $t = $this->normalize($text);
        if ($t === '') {
            return null;
        }
        if (in_array($t, ['help', 'start', 'помощь', 'команды', 'commands'], true)) {
            return 'help';
        }
        if (in_array($t, ['status', 'статус', 'stat', 'состояние'], true)) {
            return 'status';
        }

        return null;
    }

    public function reply(string $command): string
    {
        return match ($command) {
            'status' => $this->status->build(),
            default => $this->helpText(),
        };
    }

    private function normalize(string $text): string
    {
        $t = trim($text);
        $t = preg_replace('/\s+/u', '', $t) ?? $t;
        if (str_starts_with($t, '/')) {
            $t = substr($t, 1);
        }
        // /status@MyBot
        if (str_contains($t, '@')) {
            $t = explode('@', $t, 2)[0];
        }

        return mb_strtolower($t, 'UTF-8');
    }
}
