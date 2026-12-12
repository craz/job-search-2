<?php
declare(strict_types=1);

namespace JobSearch\Presentation\View;

/**
 * UI «Подработки» — тот же визуальный язык, что страница вакансий (компактный список).
 */
final class SideGigsPageView implements View
{
    public function __construct(private readonly ?ViteAssets $vite = null) {}

    /** @param array<string, mixed> $data */
    public function render(array $data): void
    {
        header('Content-Type: text/html; charset=utf-8');
        echo $this->page($data);
    }

    /** @param array<string, mixed> $data */
    private function page(array $data): string
    {
        $flash = $this->str($data['flash'] ?? null);
        $ok = !empty($data['ok']);
        $filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $profile = $this->str($filters['profile'] ?? '');
        $rec = $this->str($filters['recommendation'] ?? '');
        $status = $this->str($filters['status'] ?? '');
        $sort = $this->str($filters['sort'] ?? 'discovered') ?: 'discovered';
        $counts = is_array($data['counts'] ?? null) ? $data['counts'] : [];
        $profiles = is_array($data['profiles'] ?? null) ? $data['profiles'] : [];
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $selectedId = $this->str($data['selected'] ?? ($_GET['id'] ?? ''));
        $sendEnabled = !empty($data['apply_send_enabled']);
        $viteTags = $this->vite !== null ? $this->vite->tags('ui') : '';
        $cssV = (string) (@filemtime(dirname(__DIR__, 3) . '/public/style.css') ?: time());

        $selected = null;
        if ($selectedId !== '') {
            foreach ($items as $row) {
                if (is_array($row) && $this->str($row['external_id'] ?? '') === $selectedId) {
                    $selected = $row;
                    break;
                }
            }
        }
        if ($selected === null && $items !== [] && is_array($items[0])) {
            $selected = $items[0];
            $selectedId = $this->str($selected['external_id'] ?? '');
        }

        return '<!DOCTYPE html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Подработки — job_search_2</title>
  <style>html,body{margin:0;background:#0f1115;color:#e8edf5}</style>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@24,500,0,0&display=swap">
  <link rel="icon" href="/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/style.css?v=' . $this->e($cssV) . '">
  ' . $viteTags . '
</head>
<body>
  ' . $this->topbar() . '
  <main class="wrap wrap-wide">
    <section class="panel vacancies-page">
      <div class="panel-head">
        <div>
          ' . CountBadge::title('Подработки', (int) ($counts['total'] ?? count($items))) . '
          <p class="muted vacancies-page-sub">HH · проект / частичная · удалёнка. Отклик до 17.12 выкл.</p>
        </div>
        <div class="vacancies-page-head-actions">
          <a class="btn btn-sm btn-secondary" href="/">← На главную</a>
        </div>
      </div>
      ' . ($flash !== '' ? '<p class="' . ($ok ? 'ok' : 'err') . '">' . $this->e($flash) . '</p>' : '') . '
      ' . $this->actions($profiles, $profile) . '
      ' . $this->filters($profile, $rec, $status, $sort, $counts, $profiles) . '
      ' . $this->layout($items, $selected, $selectedId, $profile, $rec, $status, $sort, $sendEnabled) . '
    </section>
  </main>
  <footer class="footer"><div class="footer-inner">sidegigs · js2_cache</div></footer>
</body>
</html>';
    }

    private function topbar(): string
    {
        return '<header class="topbar">
  <div class="topbar-inner">
    <a class="brand" href="/">job_search_2</a>
    <nav class="top-nav">
      <a class="top-nav-link" href="/">Главная</a>
      <a class="top-nav-link" href="http://127.0.0.1:3000/d/job-search-2/poisk-raboty?orgId=1&amp;refresh=30s" target="_blank" rel="noopener">Статистика</a>
      <a class="top-nav-link" href="/?page=applications">Отклики</a>
      <a class="top-nav-link" href="/?page=vacancies">Вакансии</a>
      <a class="top-nav-link is-active" href="/?page=sidegigs">Подработки</a>
      <a class="top-nav-link" href="/?page=companies">Компании</a>
      <a class="top-nav-link" href="/?page=exclusions">Исключения</a>
      <a class="top-nav-link" href="/?page=rejections">Отказы</a>
    </nav>
    <div class="topbar-right">
      <a class="top-nav-link" href="/?page=rehydrate">Перекачка</a>
      <a class="top-nav-link" href="/?page=errors">Ошибки</a>
      <a class="top-nav-link" href="/?page=chats">Чат</a>
    </div>
  </div>
</header>';
    }

    /** @param list<array{id: string, title: string}> $profiles */
    private function actions(array $profiles, string $currentProfile): string
    {
        $opts = '<option value="">Все профили</option>';
        foreach ($profiles as $p) {
            if (!is_array($p)) {
                continue;
            }
            $id = $this->str($p['id'] ?? '');
            $title = $this->str($p['title'] ?? $id);
            $sel = $id === $currentProfile ? ' selected' : '';
            $opts .= '<option value="' . $this->e($id) . '"' . $sel . '>' . $this->e($title) . '</option>';
        }

        return '<div class="vacancies-page-head-actions" style="justify-content:flex-start;gap:.5rem;flex-wrap:wrap;margin:0 0 12px">
  <form method="get" action="/" class="vacancies-search" style="margin:0">
    <input type="hidden" name="busy" value="sidegigs_search">
    <input type="hidden" name="return" value="sidegigs">
    <select name="profile" class="vacancies-search-input" style="max-width:16rem">' . $opts . '</select>
    <button class="btn btn-sm" type="submit">Искать на HH</button>
  </form>
  <a class="btn btn-sm btn-secondary" href="/?busy=sidegigs_score&amp;return=sidegigs">Оценить</a>
  <a class="btn btn-sm btn-secondary" href="/?busy=sidegigs_prepare&amp;limit=50&amp;return=sidegigs">Черновики писем</a>
</div>';
    }

    /**
     * @param array<string, mixed> $counts
     * @param list<array{id: string, title: string}> $profiles
     */
    private function filters(
        string $profile,
        string $rec,
        string $status,
        string $sort,
        array $counts,
        array $profiles,
    ): string {
        $qs = static function (array $extra) use ($profile, $rec, $status, $sort): string {
            $p = array_merge([
                'page' => 'sidegigs',
                'profile' => $profile,
                'recommendation' => $rec,
                'status' => $status,
                'sort' => $sort,
            ], $extra);
            $parts = ['page=sidegigs'];
            foreach ($p as $k => $v) {
                if ($k === 'page') {
                    continue;
                }
                $v = trim((string) $v);
                if ($v === '') {
                    continue;
                }
                $parts[] = rawurlencode($k) . '=' . rawurlencode($v);
            }

            return '/?' . implode('&', $parts);
        };

        $recTabs = [
            '' => [(int) ($counts['total'] ?? 0), 'Все'],
            'APPLY' => [(int) ($counts['apply'] ?? 0), 'APPLY'],
            'MAYBE' => [(int) ($counts['maybe'] ?? 0), 'MAYBE'],
            'SKIP' => [(int) ($counts['skip'] ?? 0), 'SKIP'],
            'unscored' => [(int) ($counts['unscored'] ?? 0), 'Без оценки'],
        ];
        $html = '<div class="filter-tabs">';
        foreach ($recTabs as $key => [$n, $label]) {
            $active = ($key === '' && $rec === '')
                || ($key !== '' && strtoupper($rec) === strtoupper($key));
            $href = $qs(['recommendation' => $key]);
            $cls = $active ? 'filter-tab is-active' : 'filter-tab';
            $html .= '<a class="' . $cls . '" href="' . $href . '">'
                . CountBadge::tabLabel($label, $n) . '</a>';
        }
        $html .= '</div>';

        $html .= '<form class="vacancies-search" method="get" action="/">'
            . '<input type="hidden" name="page" value="sidegigs">'
            . '<label class="vacancies-search-label">Профиль</label>'
            . '<select name="profile" class="vacancies-search-input" style="max-width:14rem"><option value="">Все</option>';
        foreach ($profiles as $p) {
            $id = $this->str($p['id'] ?? '');
            $sel = $id === $profile ? ' selected' : '';
            $html .= '<option value="' . $this->e($id) . '"' . $sel . '>'
                . $this->e((string) ($p['title'] ?? $id)) . '</option>';
        }
        $html .= '</select>'
            . '<label class="vacancies-search-label">Сорт.</label>'
            . '<select name="sort" class="vacancies-search-input" style="max-width:10rem">'
            . $this->opt('discovered', 'Новые', $sort)
            . $this->opt('economy', 'Экономика', $sort)
            . $this->opt('pay_speed', 'Скорость оплаты', $sort)
            . '</select>'
            . '<input type="hidden" name="recommendation" value="' . $this->e($rec) . '">'
            . ($status !== '' ? '<input type="hidden" name="status" value="' . $this->e($status) . '">' : '')
            . '<button class="btn btn-sm btn-secondary" type="submit">Применить</button>'
            . '</form>';

        return $html;
    }

    private function opt(string $value, string $label, string $current): string
    {
        $sel = $value === $current ? ' selected' : '';

        return '<option value="' . $this->e($value) . '"' . $sel . '>' . $this->e($label) . '</option>';
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed>|null $selected
     */
    private function layout(
        array $items,
        ?array $selected,
        string $selectedId,
        string $profile,
        string $rec,
        string $status,
        string $sort,
        bool $sendEnabled,
    ): string {
        if ($items === []) {
            return '<p class="muted">Пока пусто — нажмите «Искать на HH».</p>';
        }

        $list = '<div class="vacancies-list" role="list">';
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ext = $this->str($row['external_id'] ?? '');
            $title = $this->str($row['title'] ?? '');
            $employer = $this->str($row['employer'] ?? '');
            $verdict = strtoupper($this->str($row['recommendation'] ?? ''));
            $toneClass = match ($verdict) {
                'APPLY' => 'is-consider',
                'SKIP' => 'is-skip',
                default => '',
            };
            $active = $ext !== '' && $ext === $selectedId ? ' is-active' : '';
            $href = '/?page=sidegigs'
                . ($profile !== '' ? '&amp;profile=' . rawurlencode($profile) : '')
                . ($rec !== '' ? '&amp;recommendation=' . rawurlencode($rec) : '')
                . ($status !== '' ? '&amp;status=' . rawurlencode($status) : '')
                . ($sort !== '' ? '&amp;sort=' . rawurlencode($sort) : '')
                . '&amp;id=' . rawurlencode($ext);

            $flags = '';
            if (!empty($row['already_applied'])) {
                $flags .= '<span class="vacancies-list-flag vacancies-list-applied" title="Уже откликались">'
                    . '<span class="material-symbols-outlined">check_circle</span></span>';
            }
            $date = RuDate::dateTime($row['discovered_at'] ?? null);
            $salary = $this->str($row['salary_text'] ?? '');
            $list .= '<a class="vacancies-list-item vacancies-page-item ' . $toneClass . $active
                . '" href="' . $href . '" role="listitem">'
                . '<div class="vacancies-list-main">'
                . '<span class="vacancies-list-title">' . $this->e($title !== '' ? $title : $ext) . '</span>'
                . '<span class="vacancies-list-company">' . $this->e($employer) . '</span>'
                . ($salary !== '' ? '<span class="muted" style="font-size:.85rem">' . $this->e($salary) . '</span>' : '')
                . '</div>'
                . '<div class="vacancies-list-flags">' . $flags
                . '<span class="vacancies-list-verdict">' . $this->e($verdict !== '' ? $verdict : '—') . '</span>'
                . ($date !== '' ? '<span class="vacancies-list-date">' . $this->e($date) . '</span>' : '')
                . '</div></a>';
        }
        $list .= '</div>';

        return '<div class="vacancies-layout">'
            . '<div class="vacancies-layout-list">' . $list . '</div>'
            . '<div class="vacancies-layout-detail">' . $this->detail($selected, $sendEnabled) . '</div>'
            . '</div>';
    }

    /** @param array<string, mixed>|null $item */
    private function detail(?array $item, bool $sendEnabled): string
    {
        if ($item === null) {
            return '<p class="muted">Выберите предложение слева.</p>';
        }
        $title = $this->str($item['title'] ?? '');
        $employer = $this->str($item['employer'] ?? '');
        $url = $this->str($item['url'] ?? '');
        $ext = $this->str($item['external_id'] ?? '');
        $source = $this->str($item['source'] ?? 'hh');
        $rec = strtoupper($this->str($item['recommendation'] ?? ''));
        $profileTitle = $this->str($item['profile_title'] ?? $item['profile_id'] ?? '');
        $salary = $this->str($item['salary_text'] ?? '');
        $hourly = $item['hourly_rate'] ?? null;
        $assessment = is_array($item['assessment'] ?? null) ? $item['assessment'] : null;
        $reason = $assessment ? $this->str($assessment['reason'] ?? '') : '';
        $scoringSource = $assessment ? $this->str($assessment['scoring_source'] ?? '') : '';
        // Шаблонный текст heuristic не засоряет карточку.
        if (str_contains($reason, 'Эвристика без LLM') || str_contains($reason, 'heuristic')) {
            $reason = '';
        }
        $unknowns = [];
        $questions = [];
        if ($assessment && !str_contains($scoringSource, 'heuristic')) {
            $unknowns = is_array($assessment['unknowns'] ?? null) ? $assessment['unknowns'] : [];
            $questions = is_array($assessment['questions_to_client'] ?? null)
                ? $assessment['questions_to_client'] : [];
        }

        $meta = array_values(array_filter([
            $profileTitle,
            $salary,
            ($hourly !== null && $hourly !== '') ? ('≈ ' . $hourly . '/ч') : '',
            $employer,
            RuDate::dateTime($item['discovered_at'] ?? null),
        ], static fn (string $v): bool => $v !== ''));

        $verdictHtml = $rec !== ''
            ? '<p class="vacancies-list-verdict" style="display:inline-block;margin:0 0 .5rem">'
                . $this->e($rec) . '</p>'
            : '';
        if (!empty($item['already_applied'])) {
            $verdictHtml .= ' <span class="muted">уже откликались</span>';
        }

        $body = '';
        if ($reason !== '') {
            $body .= '<p class="vacancy-meta">' . $this->e($reason) . '</p>';
        }
        if ($unknowns !== []) {
            $body .= '<p class="muted">Неизвестно: '
                . $this->e(implode('; ', array_map('strval', $unknowns))) . '</p>';
        }
        if ($questions !== []) {
            $body .= '<p class="muted">Вопросы: '
                . $this->e(implode('; ', array_map('strval', $questions))) . '</p>';
        }

        $desc = $this->str($item['description'] ?? '');
        if ($desc !== '') {
            $body .= '<div class="vacancy-description">' . nl2br($this->e(mb_substr($desc, 0, 6000))) . '</div>';
        }

        $draft = $this->str($item['reply_draft'] ?? '');
        if ($draft !== '') {
            $body .= '<pre class="muted" style="white-space:pre-wrap">' . $this->e($draft) . '</pre>';
        }

        $actions = '<div class="vacancies-detail-actions">';
        if ($url !== '') {
            $actions .= '<a class="btn btn-sm btn-secondary" href="' . $this->e($url)
                . '" target="_blank" rel="noopener">Открыть на hh.ru</a> ';
        }
        $actions .= '<a class="btn btn-sm btn-secondary" href="/?page=sidegigs&amp;action=prepare'
            . '&amp;source=' . rawurlencode($source)
            . '&amp;vacancy=' . rawurlencode($ext)
            . '&amp;id=' . rawurlencode($ext)
            . '">Подготовить отклик</a>';
        if (!$sendEnabled) {
            $actions .= ' <span class="muted" style="margin-left:.5rem">Отклик с HH — после 17.12</span>';
        }
        $actions .= '</div>';

        return '<div>'
            . '<h2 class="vacancies-detail-title">' . $this->e($title !== '' ? $title : $ext) . '</h2>'
            . $verdictHtml
            . '<p class="vacancy-meta">' . $this->e(implode(' · ', $meta)) . '</p>'
            . $actions
            . $body
            . '</div>';
    }

    private function str(mixed $v): string
    {
        return is_string($v) || is_numeric($v) ? trim((string) $v) : '';
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
