<?php
declare(strict_types=1);

namespace JobSearch\Presentation\Cli;

use JobSearch\Infrastructure\Job\JobBusy;

/**
 * Маркер фонового UI/schedule-job: статус в PostgresCache (js2_cache.job_status).
 */
final class JobStatus
{
    private readonly JobBusy $busy;

    public function __construct(JobBusy $busy)
    {
        $this->busy = $busy;
    }

    public static function fromProjectRoot(string $root): self
    {
        return new self(JobBusy::fromProjectRoot($root));
    }

    public function busy(): JobBusy
    {
        return $this->busy;
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        if (!isset($data['slot']) && isset($data['job'])) {
            $data['slot'] = JobBusy::slotForCommand((string) $data['job']);
        }
        $this->busy->write($data);
    }
}
