<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Application\Error\ReconcileApplyErrorsFromChats;
use JobSearch\Application\JobApplication\AppliedByVacancyStore;
use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\Chat\ChatStore;

/**
 * Use case: скачать список чатов HH → накопительные события → replaceAll Core.
 */
final class SyncChatList
{
    public function __construct(
        private readonly BrowserGateway $browser,
        private readonly ApplicantPages $pages,
        private readonly ChatStore $store,
        private readonly ?AppliedByVacancyStore $appliedResumes = null,
        private readonly ?ChatRejectionArchive $rejectionArchive = null,
        private readonly ?ReconcileApplyErrorsFromChats $reconcileErrors = null,
        private readonly ?ProcessChatInboundEvents $inboundEvents = null,
    ) {}

    /**
     * @return array{ok: bool, count: int, message: string, archived: int}
     */
    public function sync(string $storageStatePath): array
    {
        if (!is_readable($storageStatePath)) {
            return [
                'ok' => false,
                'count' => 0,
                'archived' => 0,
                'message' => 'Нет browser-сессии. Сначала login.',
            ];
        }

        $context = $this->browser->openChromium($storageStatePath);
        try {
            $page = $context->newPage();
            $previous = [];
            try {
                $previous = $this->store->listAll();
            } catch (\Throwable) {
                $previous = [];
            }

            $chats = $this->pages->listChats($page);
            $this->appliedResumes?->mergeFromChats($chats);
            $errorsClosed = $this->reconcileErrors?->run($chats) ?? 0;
            // До replaceAll — иначе leave/wipe сотрёт DISCARD из Core.
            $archived = $this->rejectionArchive?->mergeFromChats($chats) ?? 0;

            // Накопительные события — до overwrite списка в Core.
            $inbound = null;
            if ($this->inboundEvents !== null) {
                try {
                    $inbound = $this->inboundEvents->process($page, $chats, $previous);
                } catch (\Throwable $e) {
                    $inbound = [
                        'inspected' => 0,
                        'new_events' => 0,
                        'tg_sent' => 0,
                        'tg_failed' => 0,
                        'tg_skipped' => 0,
                        'errors' => [$e->getMessage()],
                    ];
                    error_log('[chat_inbound] ' . $e->getMessage());
                }
            }

            $saved = $this->store->replaceAll($chats);

            $message = $saved > 0
                ? sprintf('Скачано чатов: %d.', $saved)
                : 'Чатов на HH не найдено.';
            if ($archived > 0) {
                $message .= sprintf(' В архив отказов: +%d.', $archived);
            }
            if ($errorsClosed > 0) {
                $message .= sprintf(' Ошибок apply закрыто по чатам: %d.', $errorsClosed);
            }
            if (is_array($inbound) && (int) ($inbound['new_events'] ?? 0) > 0) {
                $message .= sprintf(
                    ' Входящих событий: +%d (TG sent=%d fail=%d).',
                    (int) $inbound['new_events'],
                    (int) ($inbound['tg_sent'] ?? 0),
                    (int) ($inbound['tg_failed'] ?? 0),
                );
            }
            if (is_array($inbound) && ($inbound['errors'] ?? []) !== []) {
                error_log('[chat_inbound] ' . implode('; ', array_map('strval', $inbound['errors'])));
            }
            if (is_array($inbound) && (int) ($inbound['queued'] ?? 0) > 0) {
                $message .= sprintf(' В очереди chat_data: %d.', (int) $inbound['queued']);
            }

            return [
                'ok' => true,
                'count' => $saved,
                'archived' => $archived,
                'errors_closed' => $errorsClosed,
                'inbound' => $inbound,
                'message' => $message,
            ];
        } finally {
            $context->close();
        }
    }
}
