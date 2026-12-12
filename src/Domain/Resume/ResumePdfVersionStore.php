<?php
declare(strict_types=1);

namespace JobSearch\Domain\Resume;

/**
 * Журнал PDF-версий резюме (BLOB в хранилище реализации).
 */
interface ResumePdfVersionStore
{
    /**
     * Сохранить PDF. При совпадении sha256 для того же resume — вернуть существующую запись (без дубля).
     *
     * @return array{version: ResumePdfVersion, created: bool}
     */
    public function put(
        string $resumeExternalId,
        string $title,
        string $pdfBytes,
        string $source = 'hh_converter_pdf',
        string $originalFilename = '',
    ): array;

    /** @return list<ResumePdfVersion> новые сверху */
    public function listForResume(string $resumeExternalId): array;

    /** @return array<string, int> resume_external_id → count */
    public function countsByResume(): array;

    public function get(int $id): ?ResumePdfVersion;

    public function getBytes(int $id): ?string;
}
