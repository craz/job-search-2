/**
 * Модалка журнала PDF-версий резюме + запуск скачивания с hh.ru.
 */
export class ResumePdfModal {
  private readonly versions: Record<string, Array<Record<string, unknown>>>;
  private currentResumeId = '';

  public constructor(
    private readonly root: HTMLElement,
    private readonly titleEl: HTMLElement | null,
    private readonly listEl: HTMLElement | null,
    private readonly emptyEl: HTMLElement | null,
    private readonly fetchEl: HTMLAnchorElement | null,
    private readonly triggers: NodeListOf<Element>,
  ) {
    this.versions = this.readVersions();
  }

  public static fromDocument(): ResumePdfModal | null {
    const root = document.getElementById('resume-pdf-modal');
    if (!(root instanceof HTMLElement)) {
      return null;
    }
    const fetch = document.getElementById('resume-pdf-fetch');

    return new ResumePdfModal(
      root,
      document.getElementById('resume-pdf-title'),
      document.getElementById('resume-pdf-list'),
      document.getElementById('resume-pdf-empty'),
      fetch instanceof HTMLAnchorElement ? fetch : null,
      document.querySelectorAll('.js-resume-pdf'),
    );
  }

  public bind(): void {
    this.triggers.forEach((node) => {
      if (!(node instanceof HTMLElement)) {
        return;
      }
      node.addEventListener('click', (event) => {
        event.preventDefault();
        this.showFor(node);
      });
    });

    this.root.querySelectorAll('.js-close-resume-pdf').forEach((node) => {
      node.addEventListener('click', () => this.close());
    });

    document.addEventListener('keydown', (event: KeyboardEvent) => {
      if (event.key === 'Escape' && !this.root.hidden) {
        this.close();
      }
    });
  }

  private showFor(trigger: HTMLElement): void {
    const id = trigger.dataset.resumeId ?? '';
    const title = trigger.dataset.resumeTitle ?? 'PDF резюме';
    this.currentResumeId = id;

    if (this.titleEl !== null) {
      this.titleEl.textContent = title !== '' ? `PDF: ${title}` : 'PDF резюме';
    }
    if (this.fetchEl !== null) {
      this.fetchEl.href =
        id !== '' ? `/?busy=resume_pdf&resume=${encodeURIComponent(id)}` : '#';
      this.fetchEl.toggleAttribute('aria-disabled', id === '');
    }

    const items = id !== '' ? this.versions[id] ?? [] : [];
    this.renderList(items);
    this.root.hidden = false;
  }

  private renderList(items: Array<Record<string, unknown>>): void {
    if (this.listEl === null) {
      return;
    }
    this.listEl.replaceChildren();
    if (items.length === 0) {
      if (this.emptyEl !== null) {
        this.emptyEl.hidden = false;
      }
      return;
    }
    if (this.emptyEl !== null) {
      this.emptyEl.hidden = true;
    }

    for (const row of items) {
      const id = Number(row.id ?? 0);
      const captured = String(row.captured_at ?? '');
      const size = Number(row.size_bytes ?? 0);
      const sha = String(row.sha256 ?? '');
      const li = document.createElement('li');
      li.className = 'resume-pdf-item';
      const meta = document.createElement('div');
      meta.className = 'resume-pdf-item-meta';
      meta.textContent = `${this.formatRu(captured)} · ${this.formatSize(size)} · ${sha.slice(0, 10)}…`;
      const link = document.createElement('button');
      link.type = 'button';
      link.className = 'btn btn-sm btn-secondary';
      link.textContent = 'Скачать';
      const fileName = String(row.original_filename ?? `resume-${id}.pdf`);
      link.addEventListener('click', () => {
        void this.downloadVersion(id, fileName, link);
      });
      li.append(meta, link);
      this.listEl.append(li);
    }
  }

  private close(): void {
    this.root.hidden = true;
  }

  /**
   * Fetch+blob через CLI-bypass прокси. Не navigate на php -S (иначе 0 Б / «Сайт недоступен»).
   * revokeObjectURL откладываем — иначе Chrome обрывает скачивание на 0 байт.
   */
  private async downloadVersion(
    id: number,
    fileName: string,
    button: HTMLButtonElement,
  ): Promise<void> {
    if (id <= 0) {
      return;
    }
    const prev = button.textContent;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.textContent = '…';
    try {
      const res = await fetch(`/?job=resume_pdf_file&id=${id}`, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        signal: AbortSignal.timeout(15_000),
      });
      if (!res.ok) {
        throw new Error(`HTTP ${res.status}`);
      }
      const buf = await res.arrayBuffer();
      if (buf.byteLength <= 0) {
        throw new Error('пустой ответ');
      }
      const blob = new Blob([buf], { type: 'application/pdf' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      // blob: + download с UTF-8 ок в Chrome; подчёркивания вместо кириллицы не нужны.
      a.download = this.safeDownloadName(fileName, id);
      a.rel = 'noopener';
      document.body.append(a);
      a.click();
      a.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    } catch (err) {
      const msg = err instanceof Error ? err.message : String(err);
      window.alert(`Не удалось скачать PDF: ${msg}`);
    } finally {
      button.disabled = false;
      button.removeAttribute('aria-busy');
      button.textContent = prev ?? 'Скачать';
    }
  }

  /** Имя для <a download>: кириллица сохраняется, режем только запрещённые в ФС символы. */
  private safeDownloadName(name: string, id: number): string {
    let base = name.trim() !== '' ? name.trim() : `resume-${id}.pdf`;
    base = base.replace(/[<>:"/\\|?*\x00-\x1f]/g, '_').replace(/\s+/g, ' ').trim();
    if (base === '' || base === '.pdf') {
      base = `resume-${id}.pdf`;
    }
    return base.toLowerCase().endsWith('.pdf') ? base : `${base}.pdf`;
  }

  private readVersions(): Record<string, Array<Record<string, unknown>>> {
    const node = document.getElementById('resume-pdf-versions-data');
    if (!(node instanceof HTMLScriptElement) || node.textContent === null || node.textContent === '') {
      return {};
    }
    try {
      const parsed: unknown = JSON.parse(node.textContent);
      if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) {
        return parsed as Record<string, Array<Record<string, unknown>>>;
      }
    } catch {
      return {};
    }
    return {};
  }

  private formatSize(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) {
      return '0 B';
    }
    if (bytes < 1024) {
      return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
      return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
  }

  private formatRu(iso: string): string {
    if (iso === '') {
      return '—';
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
      return iso;
    }
    const pad = (n: number): string => String(n).padStart(2, '0');
    // Europe/Moscow approx via locale if available
    try {
      return new Intl.DateTimeFormat('ru-RU', {
        timeZone: 'Europe/Moscow',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      }).format(d);
    } catch {
      return `${pad(d.getDate())}.${pad(d.getMonth() + 1)}.${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
    }
  }
}
