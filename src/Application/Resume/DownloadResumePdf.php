<?php
declare(strict_types=1);

namespace JobSearch\Application\Resume;

use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\Resume\ResumePdfVersion;
use JobSearch\Domain\Resume\ResumePdfVersionStore;
use JobSearch\Domain\Resume\ResumeSummary;

/**
 * Скачать PDF резюме с hh.ru (конвертер type=pdf) и записать в журнал версий.
 */
final class DownloadResumePdf
{
    public function __construct(
        private readonly BrowserGateway $browser,
        private readonly ApplicantPages $pages,
        private readonly ResumePdfVersionStore $store,
    ) {}

    /**
     * @param list<ResumeSummary|array{external_id?: string, title?: string}> $items
     * @return list<array{version: ResumePdfVersion, created: bool}>
     */
    public function downloadMany(string $storageStatePath, array $items): array
    {
        if (!is_readable($storageStatePath)) {
            throw new \RuntimeException('login_required');
        }

        $context = $this->browser->openChromium($storageStatePath);
        try {
            $page = $context->newPage();
            $out = [];
            foreach ($items as $item) {
                if ($item instanceof ResumeSummary) {
                    $id = $item->externalId;
                    $title = $item->title;
                } elseif (is_array($item)) {
                    $id = isset($item['external_id']) ? (string) $item['external_id'] : '';
                    $title = isset($item['title']) ? (string) $item['title'] : '';
                } else {
                    continue;
                }
                if ($id === '' || $title === '') {
                    continue;
                }
                $pdf = $this->pages->readResumePdf($page, $id, $title);
                $out[] = $this->store->put($id, $title, $pdf['bytes'], 'hh_converter_pdf', $pdf['filename']);
            }

            return $out;
        } finally {
            $context->close();
        }
    }
}
