<?php
declare(strict_types=1);

namespace JobSearch\Application\Telegram;

use JobSearch\Infrastructure\Cache\Cache;
use JobSearch\Infrastructure\Telegram\TelegramDmClient;
use JobSearch\Infrastructure\Telegram\TelegramDmException;

/**
 * Один раз (или раз в сутки) регистрирует меню «/» у DM-бота.
 */
final class EnsureTelegramBotCommands
{
    private const RESYNC_SEC = 86400;

    public function __construct(
        private readonly Cache $cache,
    ) {}

    public function ensure(?TelegramDmClient $dm, bool $force = false): bool
    {
        if ($dm === null) {
            return false;
        }
        $menu = TelegramOwnerCommands::botMenuCommands();
        $fingerprint = md5((string) json_encode($menu, JSON_UNESCAPED_UNICODE));
        if (!$force) {
            $entry = $this->cache->get(TelegramOwnerCommands::MENU_CACHE_KEY);
            $payload = is_array($entry?->payload) ? $entry->payload : [];
            $prev = (string) ($payload['fingerprint'] ?? '');
            $at = (int) ($payload['synced_at'] ?? 0);
            if ($prev === $fingerprint && $at > 0 && (time() - $at) < self::RESYNC_SEC) {
                return false;
            }
        }
        try {
            $dm->withConversation('commands', static function (TelegramDmClient $client) use ($menu): void {
                $client->setMyCommands($menu);
            });
        } catch (TelegramDmException) {
            return false;
        }
        $this->cache->set(TelegramOwnerCommands::MENU_CACHE_KEY, [
            'fingerprint' => $fingerprint,
            'synced_at' => time(),
            'commands' => $menu,
        ]);

        return true;
    }
}
