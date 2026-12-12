<?php
declare(strict_types=1);

namespace JobSearch\Application\JobApplication;

use JobSearch\Application\Error\AppErrorStore;
use JobSearch\Application\Vacancy\VacancyPage;
use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Browser\BrowserGateway;

/**
 * Последовательный apply-consider по всем резюме с «Смотрим».
 * $limit=0 — без потолка; >0 — суммарная пачка по всем резюме (TG «10»).
 */
final class ApplyConsiderAllResumes
{
    public function __construct(
        private readonly BrowserGateway $browser,
        private readonly ApplicantPages $pages,
        private readonly VacancyPage $vacancies,
        private readonly CountConsiderAcrossResumes $countConsider,
        private readonly ?AppliedByVacancyStore $appliedResumes = null,
        private readonly ?AppErrorStore $appErrors = null,
    ) {}

    /**
     * @param (callable(string, int, int, string): void)|null $onResumeProgress resumeId, index, total, message
     * @param (callable(int, int, string, string): void)|null $onVacancyProgress index, total, vacancyId, message
     *
     * @return array{
     *   ok: bool,
     *   message: string,
     *   consider_before: int,
     *   submitted: int,
     *   already: int,
     *   failed: int,
     *   skipped: int,
     *   by_resume: array<string, array{consider: int, submitted: int, failed: int, skipped: int, message: string}>
     * }
     */
    public function apply(
        string $storageStatePath,
        string $scope = 'recent',
        ?callable $onResumeProgress = null,
        int $limit = 0,
        ?callable $onVacancyProgress = null,
    ): array {
        $scope = strtolower(trim($scope)) === 'all' ? 'all' : 'recent';
        $limit = max(0, min(50, $limit));
        $snap = $this->countConsider->count($scope);
        $before = (int) $snap['total'];
        if ($before <= 0) {
            return [
                'ok' => true,
                'message' => 'Уже нечего откликаться — «Смотрим» пусто.',
                'consider_before' => 0,
                'submitted' => 0,
                'already' => 0,
                'failed' => 0,
                'skipped' => 0,
                'by_resume' => [],
            ];
        }

        $byResume = [];
        $submitted = 0;
        $already = 0;
        $failed = 0;
        $skipped = 0;
        $index = 0;
        $remaining = $limit;
        /** @var list<string> $withConsider */
        $withConsider = [];
        foreach ($snap['by_resume'] as $rid => $meta) {
            if ((int) ($meta['consider'] ?? 0) > 0) {
                $withConsider[] = $rid;
            }
        }
        $totalResumes = count($withConsider);

        foreach ($withConsider as $resumeId) {
            if ($limit > 0 && $remaining <= 0) {
                break;
            }
            $index++;
            $title = (string) ($snap['by_resume'][$resumeId]['title'] ?? '');
            if ($onResumeProgress !== null) {
                $onResumeProgress(
                    $resumeId,
                    $index,
                    $totalResumes,
                    sprintf('Резюме %d/%d: %s — отклик на «Смотрим»…', $index, $totalResumes, $title !== '' ? $title : $resumeId),
                );
            }
            $batch = new ApplyConsiderBatch(
                $this->browser,
                $this->pages,
                $this->vacancies,
                $this->appliedResumes,
                $title,
                $this->appErrors,
            );
            $batchLimit = $limit > 0 ? $remaining : 0;
            $result = $batch->applyAll(
                $storageStatePath,
                $resumeId,
                $scope,
                $onVacancyProgress,
                $batchLimit,
            );
            $this->persistBatchOutcome($resumeId, $title, $result);
            $sub = (int) ($result['submitted'] ?? 0);
            $alr = (int) ($result['already'] ?? 0);
            $fail = (int) ($result['failed'] ?? 0);
            $skip = (int) ($result['skipped'] ?? 0);
            $submitted += $sub;
            $already += $alr;
            $failed += $fail;
            $skipped += $skip;
            if ($limit > 0) {
                $remaining = max(0, $remaining - ($sub + $alr + $fail + $skip));
            }
            $byResume[$resumeId] = [
                'consider' => (int) ($snap['by_resume'][$resumeId]['consider'] ?? 0),
                'submitted' => $sub,
                'failed' => $fail,
                'skipped' => $skip,
                'message' => (string) ($result['message'] ?? ''),
            ];
        }

        $ok = $submitted > 0 || $already > 0 || $failed === 0;
        $message = sprintf(
            'Отклики: отправлено %d, уже были %d, ошибок %d, пропуск %d (было «Смотрим» %d%s).',
            $submitted,
            $already,
            $failed,
            $skipped,
            $before,
            $limit > 0 ? ', пачка ' . $limit : '',
        );

        return [
            'ok' => $ok,
            'message' => $message,
            'consider_before' => $before,
            'submitted' => $submitted,
            'already' => $already,
            'failed' => $failed,
            'skipped' => $skipped,
            'by_resume' => $byResume,
        ];
    }

    /**
     * Как CLI apply-consider: ошибки → app_errors (уходят из «Смотрим»),
     * успехи → markApplied, TG-skip → markSkipped.
     * Без этого apply-offer крутит одни и те же недоступные вакансии.
     *
     * @param array<string, mixed> $result
     */
    private function persistBatchOutcome(string $resumeId, string $resumeTitle, array $result): void
    {
        if ($this->appErrors === null) {
            return;
        }
        $rows = [];
        $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
        foreach ($errors as $err) {
            if (is_string($err)) {
                $message = trim($err);
                if ($message === '') {
                    continue;
                }
                $rows[] = [
                    'source' => 'apply_offer',
                    'resume_id' => $resumeId,
                    'resume_title' => $resumeTitle,
                    'message' => $message,
                ];
                continue;
            }
            if (!is_array($err)) {
                continue;
            }
            $message = trim((string) ($err['message'] ?? ''));
            if ($message === '') {
                continue;
            }
            $rows[] = [
                'source' => 'apply_offer',
                'resume_id' => $resumeId,
                'resume_title' => $resumeTitle,
                'vacancy_id' => trim((string) ($err['vacancy_id'] ?? '')),
                'vacancy_title' => trim((string) ($err['vacancy_title'] ?? '')),
                'message' => $message,
            ];
        }
        if ($rows !== []) {
            $this->appErrors->appendMany($rows);
        }

        $succeeded = is_array($result['succeeded_ids'] ?? null) ? $result['succeeded_ids'] : [];
        foreach ($succeeded as $vacancyId) {
            if (!is_string($vacancyId) || trim($vacancyId) === '') {
                continue;
            }
            $this->appErrors->markApplied($resumeId, trim($vacancyId));
        }

        $skippedIds = is_array($result['skipped_ids'] ?? null) ? $result['skipped_ids'] : [];
        $notes = is_array($result['skipped_apply_notes'] ?? null) ? $result['skipped_apply_notes'] : [];
        foreach ($skippedIds as $vacancyId) {
            if (!is_string($vacancyId) || trim($vacancyId) === '') {
                continue;
            }
            $vacancyId = trim($vacancyId);
            $note = is_string($notes[$vacancyId] ?? null) ? trim((string) $notes[$vacancyId]) : '';
            $this->appErrors->markSkipped($resumeId, $vacancyId, $note);
        }
    }
}
