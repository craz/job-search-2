/**
 * Убрать блок опыта «Job Search: собственный IT-продукт» из всех резюме HH.
 * Сессия: data/hh_storage_state.json
 *
 *   node scripts/hh_remove_job_search_experience.mjs            # dry-run
 *   node scripts/hh_remove_job_search_experience.mjs --apply     # удалить
 */
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const require = createRequire(import.meta.url);
const { chromium } = require(
  path.join(root, 'vendor/playwright-php/playwright/bin/node_modules/playwright'),
);
const storage = path.join(root, 'data/hh_storage_state.json');
const apply = process.argv.includes('--apply');
const MARKER = 'Job Search';

const RESUMES = [
  { id: 'd7cf4e9eff11521f2e0039ed1f504a67754631', label: 'PHP' },
  { id: 'd511f1d1ff1145b22e0039ed1f4e6946685076', label: 'TPM' },
  { id: 'f3e5e5f7ff0f50d3e50039ed1f4436664d7338', label: 'PM' },
];

async function main() {
  if (!fs.existsSync(storage)) {
    throw new Error('нет storageState: ' + storage);
  }
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: storage,
    locale: 'ru-RU',
    viewport: { width: 1400, height: 900 },
  });
  const page = await context.newPage();

  await page.goto('https://hh.ru/applicant/resumes', {
    waitUntil: 'domcontentloaded',
    timeout: 60000,
  });
  await page.waitForTimeout(1200);
  if (/login|account\/login/i.test(page.url())) {
    throw new Error('сессия HH протухла — php bin/hh.php login');
  }

  const results = [];
  for (const resume of RESUMES) {
    results.push(await processResume(page, resume));
  }
  await browser.close();
  console.log(JSON.stringify({ apply, results }, null, 2));
  const failed = results.filter((r) => r.status !== 'deleted' && r.status !== 'already_gone' && !(r.status === 'dry_run_ready'));
  if (apply && failed.length) process.exit(2);
}

/**
 * @param {import('playwright').Page} page
 * @param {{id: string, label: string}} resume
 */
async function processResume(page, resume) {
  await page.goto(`https://hh.ru/resume/${resume.id}`, {
    waitUntil: 'domcontentloaded',
    timeout: 60000,
  });
  await page.waitForTimeout(1800);

  const has = await page.evaluate(
    (m) => (document.body?.innerText ?? '').includes(m),
    MARKER,
  );
  if (!has) {
    return { resume: resume.label, id: resume.id, status: 'already_gone' };
  }

  // Первая карточка опыта = Job Search → edit-experience-button-0
  const editBtn = page.locator('[data-qa="edit-experience-button-0"]');
  if (!(await editBtn.count())) {
    return { resume: resume.label, id: resume.id, status: 'no_edit_button' };
  }
  await editBtn.first().click();
  await page.waitForTimeout(1500);

  // Убедимся, что в форме/модалке виден Job Search
  const formHas = await page.evaluate(
    (m) => (document.body?.innerText ?? '').includes(m),
    MARKER,
  );

  // Кнопки удаления на форме редактирования опыта
  const deleteCandidates = [
    '[data-qa="resume-partial-edit-experience-delete"]',
    '[data-qa*="experience"][data-qa*="delete"]',
    'button:has-text("Удалить место работы")',
    'button:has-text("Удалить опыт")',
    'button:has-text("Удалить")',
  ];

  let deleteSel = null;
  for (const sel of deleteCandidates) {
    const loc = page.locator(sel);
    const n = await loc.count();
    if (n > 0) {
      deleteSel = sel;
      break;
    }
  }

  // Сбор видимых кнопок для отладки
  const visibleButtons = await page.evaluate(() =>
    Array.from(document.querySelectorAll('button, [role="button"], a'))
      .map((el) => ({
        qa: el.getAttribute('data-qa'),
        text: (el.innerText || el.getAttribute('aria-label') || '').trim().slice(0, 80),
      }))
      .filter((b) => /удал|delete|сохран|отмен|закрыт/i.test(b.text + ' ' + (b.qa || '')))
      .slice(0, 40),
  );

  if (!deleteSel) {
    const shot = path.join(
      root,
      'data/documents/labor_book',
      `hh_exp_edit_${resume.label}.png`,
    );
    await page.screenshot({ path: shot, fullPage: true });
    return {
      resume: resume.label,
      id: resume.id,
      status: 'delete_ui_unknown',
      formHas,
      visibleButtons,
      screenshot: shot,
    };
  }

  if (!apply) {
    // Закрыть форму без сохранения
    const cancel = page.locator(
      'button:has-text("Отменить"), button:has-text("Отмена"), [data-qa*="cancel"], [aria-label="Закрыть"]',
    );
    if (await cancel.count()) {
      await cancel.first().click().catch(() => {});
    } else {
      await page.keyboard.press('Escape').catch(() => {});
    }
    return {
      resume: resume.label,
      id: resume.id,
      status: 'dry_run_ready',
      deleteSel,
      formHas,
      visibleButtons,
      message: 'Готово к удалению. Запусти с --apply',
    };
  }

  // Удалить: JS-click — Magritte-overlay часто перехватывает Playwright click.
  await page.locator(deleteSel).first().evaluate((el) => el.click());
  await page.waitForTimeout(1000);

  // Диалог подтверждения (если есть)
  const dialogDelete = page.locator(
    '[data-qa*="modal"] button:has-text("Удалить"),'
      + ' [role="dialog"] button:has-text("Удалить"),'
      + ' [data-qa*="confirm"] button:has-text("Удалить"),'
      + ' [class*="modal"] button:has-text("Удалить")',
  );
  if (await dialogDelete.count()) {
    await dialogDelete.first().evaluate((el) => el.click());
    await page.waitForTimeout(1200);
  } else {
    // Иногда подтверждение — вторая кнопка «Удалить» в оверлее
    const extra = await page.evaluate(() => {
      const overlay = document.querySelector(
        '[class*="overlay"], [class*="modal"], [role="dialog"]',
      );
      if (!overlay) return false;
      const btn = Array.from(overlay.querySelectorAll('button')).find((b) =>
        /удалить/i.test((b.innerText || '').trim()),
      );
      if (!btn) return false;
      btn.click();
      return true;
    });
    if (extra) await page.waitForTimeout(1200);
  }

  // Сохранить изменения резюме
  const saveBtn = page.locator('[data-qa="profile-layout-save-button"]');
  if (await saveBtn.count()) {
    await saveBtn.first().evaluate((el) => el.click());
    await page.waitForTimeout(2500);
  }

  await page.goto(`https://hh.ru/resume/${resume.id}`, {
    waitUntil: 'domcontentloaded',
    timeout: 60000,
  });
  await page.waitForTimeout(2000);
  const still = await page.evaluate(
    (m) => (document.body?.innerText ?? '').includes(m),
    MARKER,
  );

  return {
    resume: resume.label,
    id: resume.id,
    status: still ? 'delete_failed' : 'deleted',
    deleteSel,
    stillThere: still,
  };
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
