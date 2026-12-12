<?php
declare(strict_types=1);

namespace JobSearch\Domain\Vacancy;

/**
 * Вакансия с полным описанием для Core ingest.
 */
final class VacancyDetail
{
    /**
     * @param list<string> $keySkills
     */
    public function __construct(
        public readonly string $externalId,
        public readonly string $title,
        public readonly string $url,
        public readonly string $companyName,
        public readonly string $companyExternalId,
        public readonly ?string $description = null,
        public readonly ?string $salaryText = null,
        public readonly ?string $areaText = null,
        public readonly ?string $employmentText = null,
        public readonly ?string $scheduleText = null,
        public readonly ?string $experienceText = null,
        public readonly ?string $workFormatText = null,
        public readonly ?string $conditionsText = null,
        public readonly array $keySkills = [],
        /** Дата публикации HH (Europe/Moscow), если распарсили со страницы. */
        public readonly ?\DateTimeImmutable $publishedAt = null,
        /** «Сейчас смотрят N…» с Magritte-шапки, если есть. */
        public readonly ?string $viewersText = null,
    ) {}

    /**
     * Шапка Magritte (опубликована / ЗП / город / график / условия) + описание + навыки.
     * Поля дублируем в description, чтобы UI/DevAI видели их даже без отдельных колонок.
     */
    public function descriptionForIngest(): ?string
    {
        $parts = [];
        $header = $this->headerBlockForDescription();
        if ($header !== '') {
            $parts[] = $header;
        }
        if ($this->description !== null && $this->description !== '') {
            // `---` переживает схлопывание \\n→пробел в Core: UI режет шапку от тела.
            if ($header !== '') {
                $parts[] = '---';
            }
            $parts[] = $this->description;
        }
        if ($this->keySkills !== []) {
            // Разделитель устойчив к схлопыванию \n→пробел в Core.
            $parts[] = 'Ключевые навыки: ' . implode(' | ', $this->keySkills);
        }
        if ($parts === []) {
            return null;
        }

        return implode("\n\n", $parts);
    }

    /** Блок как на HH: выделенные поля шапки. */
    public function headerBlockForDescription(): string
    {
        $lines = [];
        if ($this->publishedAt !== null) {
            $pub = 'Опубликована: ' . $this->publishedAt->format('d.m.Y');
            $viewers = trim((string) ($this->viewersText ?? ''));
            if ($viewers !== '') {
                $pub .= ' · ' . $viewers;
            }
            $lines[] = $pub;
        }
        if ($this->salaryText !== null && trim($this->salaryText) !== '') {
            $lines[] = 'Зарплата: ' . trim($this->salaryText);
        }
        if ($this->areaText !== null && trim($this->areaText) !== '') {
            $lines[] = 'Где работать: ' . trim($this->areaText);
        }
        $schedule = trim(implode(' · ', array_values(array_filter([
            $this->employmentText !== null ? trim($this->employmentText) : '',
            $this->scheduleText !== null ? trim($this->scheduleText) : '',
        ], static fn (string $v): bool => $v !== ''))));
        if ($schedule !== '') {
            $lines[] = 'График: ' . $schedule;
        }
        $conditions = trim((string) ($this->conditionsText ?? ''));
        if ($conditions === '') {
            $conditions = trim(implode(' · ', array_values(array_filter([
                $this->experienceText !== null && trim($this->experienceText) !== ''
                    ? 'Опыт ' . trim($this->experienceText)
                    : '',
                $this->workFormatText !== null ? trim($this->workFormatText) : '',
            ], static fn (string $v): bool => $v !== ''))));
        }
        if ($conditions !== '') {
            $lines[] = 'Условия: ' . $conditions;
        }

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> тело VacancyIngest для Core */
    public function toIngestPayload(): array
    {
        $payload = [
            'company_name' => $this->companyName,
            'company_external_id' => $this->companyExternalId,
            'source' => 'hh',
            'external_id' => $this->externalId,
            'title' => $this->title,
            'url' => $this->url,
            'description' => $this->descriptionForIngest(),
            'salary_text' => $this->salaryText,
            'area_text' => $this->areaText,
            'employment_text' => $this->employmentText,
            'schedule_text' => $this->scheduleText,
            'experience_text' => $this->experienceText,
            'work_format_text' => $this->workFormatText,
            // Live detail fetch: Core ставит source_status=active (иначе Scoring skip).
            'archived' => false,
        ];

        return array_filter(
            $payload,
            static fn ($v) => $v !== null && $v !== '',
        );
    }
}
