<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigQuery;

/**
 * Читает config/sidegigs/profiles.json — правки без смены кода.
 */
final class SideGigProfileCatalog
{
    /** @param array<string, mixed> $raw */
    public function __construct(private readonly array $raw) {}

    public static function load(string $projectRoot): self
    {
        $path = rtrim($projectRoot, '/') . '/config/sidegigs/profiles.json';
        $json = is_file($path) ? (string) file_get_contents($path) : '{}';
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid sidegigs profiles.json');
        }

        return new self($data);
    }

    /**
     * @return list<array{id: string, title: string, text: string}>
     */
    public function list(): array
    {
        $out = [];
        $profiles = is_array($this->raw['profiles'] ?? null) ? $this->raw['profiles'] : [];
        foreach ($profiles as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'title' => trim((string) ($row['title'] ?? $id)),
                'text' => trim((string) ($row['text'] ?? '')),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function get(string $profileId): ?array
    {
        $profileId = trim($profileId);
        foreach ($this->list() as $row) {
            if ($row['id'] === $profileId) {
                $full = null;
                foreach (($this->raw['profiles'] ?? []) as $p) {
                    if (is_array($p) && trim((string) ($p['id'] ?? '')) === $profileId) {
                        $full = $p;
                        break;
                    }
                }

                return is_array($full) ? $full : $row;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function defaults(): array
    {
        return is_array($this->raw['defaults'] ?? null) ? $this->raw['defaults'] : [];
    }

    public function queryFor(string $profileId, int $page = 0): SideGigQuery
    {
        $profile = $this->get($profileId);
        if ($profile === null) {
            throw new \InvalidArgumentException('Unknown sidegig profile: ' . $profileId);
        }
        $d = $this->defaults();
        $employment = $profile['employment_form'] ?? $d['employment_form'] ?? ['PROJECT', 'PART'];
        $work = $profile['work_format'] ?? $d['work_format'] ?? ['REMOTE'];
        if (!is_array($employment)) {
            $employment = ['PROJECT', 'PART'];
        }
        if (!is_array($work)) {
            $work = ['REMOTE'];
        }
        $employment = array_values(array_filter(array_map(
            static fn ($v): string => strtoupper(trim((string) $v)),
            $employment,
        ), static fn (string $v): bool => $v !== ''));
        $work = array_values(array_filter(array_map(
            static fn ($v): string => strtoupper(trim((string) $v)),
            $work,
        ), static fn (string $v): bool => $v !== ''));

        $area = $profile['area'] ?? $d['area'] ?? null;
        $salary = $profile['salary'] ?? $d['salary'] ?? null;
        $period = $profile['period'] ?? $d['period'] ?? null;

        return new SideGigQuery(
            text: trim((string) ($profile['text'] ?? '')),
            employmentForms: $employment !== [] ? $employment : ['PROJECT', 'PART'],
            workFormats: $work !== [] ? $work : ['REMOTE'],
            orderBy: trim((string) ($profile['order_by'] ?? $d['order_by'] ?? 'publication_time')),
            itemsOnPage: max(1, min(100, (int) ($profile['items_on_page'] ?? $d['items_on_page'] ?? 50))),
            page: max(0, $page),
            area: $area !== null && trim((string) $area) !== '' ? trim((string) $area) : null,
            salary: is_numeric($salary) ? (int) $salary : null,
            periodDays: is_numeric($period) ? (int) $period : null,
            profileId: $profileId,
        );
    }

    public function maxPages(string $profileId): int
    {
        $profile = $this->get($profileId) ?? [];
        $d = $this->defaults();

        return max(1, min(10, (int) ($profile['max_pages'] ?? $d['max_pages'] ?? 3)));
    }

    public function maxIngest(string $profileId): int
    {
        $profile = $this->get($profileId) ?? [];
        $d = $this->defaults();

        return max(1, min(100, (int) ($profile['max_ingest'] ?? $d['max_ingest'] ?? 25)));
    }
}
