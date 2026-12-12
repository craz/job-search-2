<?php
declare(strict_types=1);

namespace JobSearch\Domain\Browser;

use Playwright\Browser\BrowserContextInterface;

/**
 * Контракт запуска браузера для сценариев HH (прокси, headless, cookies).
 */
interface BrowserGateway
{
    /**
     * Открывает Chromium. Если $storageStatePath задан и файл есть —
     * поднимает контекст уже с сохранённой сессией (cookies).
     * Контекст обязан закрыть вызывающий.
     */
    public function openChromium(?string $storageStatePath = null): BrowserContextInterface;

    /**
     * Гасит Playwright-клиент / node-сервер после context->close().
     * Иначе процесс node остаётся жить до конца PHP (мешает apply / слоту).
     */
    public function close(): void;
}
