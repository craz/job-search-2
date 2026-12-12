<?php
declare(strict_types=1);

namespace JobSearch\Domain\Resume;

/**
 * Одна версия PDF-резюме в журнале (метаданные; bytes — отдельно через store).
 */
final class ResumePdfVersion
{
    public function __construct(
        public readonly int $id,
        public readonly string $resumeExternalId,
        public readonly string $title,
        public readonly string $sha256,
        public readonly int $sizeBytes,
        public readonly string $capturedAt,
        public readonly string $source,
        public readonly string $originalFilename,
    ) {}

    /** @return array{id: int, resume_external_id: string, title: string, sha256: string, size_bytes: int, captured_at: string, source: string, original_filename: string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'resume_external_id' => $this->resumeExternalId,
            'title' => $this->title,
            'sha256' => $this->sha256,
            'size_bytes' => $this->sizeBytes,
            'captured_at' => $this->capturedAt,
            'source' => $this->source,
            'original_filename' => $this->originalFilename,
        ];
    }
}
