/**
 * В каждом резюме включить «Подработка» (PART_TIME) + оставить «Постоянная».
 * Отдельной «проектной» на HH больше нет.
 *
 *   node scripts/hh_enable_part_time_employment.mjs --apply
 */
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..');
const require = createRequire(import.meta.url);
const { chromium } = require(
  path.join(root, 'vendor/playwright-php/playwright/bin/node_modules/playwright'),
);
const storage = path.join(root, 'data/hh_storage_state.json');
if (!process.argv.includes('--apply')) {
  console.error('Нужен --apply');
  process.exit(1);
}

const RESUMES = [
  { id: 'd7cf4e9eff11521f2e0039ed1f504a67754631', label: 'PHP' },
  { id: 'd511f1d1ff1145b22e0039ed1f4e6946685076', label: 'TPM' },
  { id: 'f3e5e5f7ff0f50d3e50039ed1f4436664d7338', label: 'PM' },
];

async function main() {
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: storage,
    locale: 'ru-RU',
    viewport: { width: 1440, height: 1100 },
  });
  const page = await context.newPage();
  const results = [];
  for (const resume of RESUMES) {
    results.push(await processResume(page, resume));
  }
  await browser.close();
  console.log(JSON.stringify({ results }, null, 2));
  if (results.some((r) => r.status !== 'ok')) process.exit(2);
}

/**
 * @param {import('playwright').Page} page
 * @param {{id: string, label: string}} resume
 */
async function processResume(page, resume) {
  await page.goto(`https://samara.hh.ru/resume/edit/${resume.id}/position`, {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1500);
  await dismissCookies(page);

  await page.locator('[data-qa="resume-edit-employment-forms"]').click();
  await page.waitForTimeout(500);

  const part = page.locator('[data-qa="magritte-select-option-PART_TIME"]');
  await part.waitFor({ state: 'visible', timeout: 10000 });
  if ((await part.getAttribute('aria-selected')) !== 'true') {
    await part.click({ force: true });
    await page.waitForTimeout(400);
  }
  // FULL должен остаться
  const full = page.locator('[data-qa="magritte-select-option-FULL"]');
  if ((await full.getAttribute('aria-selected')) !== 'true') {
    await full.click({ force: true });
    await page.waitForTimeout(300);
  }

  const selected = await page.evaluate(() =>
    Array.from(
      document.querySelectorAll('[data-qa^=magritte-select-option-][aria-selected="true"]'),
    ).map((el) => el.getAttribute('data-qa')),
  );

  // Magritte multiselect: без «Выбрать» значение не коммитится в форму
  await page.locator('[data-qa="magritte-select-apply"]').click();
  await page.waitForTimeout(500);

  const trigger = (await page.locator('[data-qa="resume-edit-employment-forms"]').innerText())
    .replace(/\s+/g, ' ')
    .trim();

  await page.locator('[data-qa="resume-partial-edit-save"]').click();
  await page.waitForTimeout(2500);

  await page.goto(`https://samara.hh.ru/resume/${resume.id}`, {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1400);
  const viewText = await page.evaluate(() => {
    const el = document.querySelector('[data-qa="resume-position-field-employmentForms"]');
    return (el?.innerText || '').trim();
  });

  const ok = /подработ/i.test(viewText) && /постоянн/i.test(viewText);

  return {
    resume: resume.label,
    id: resume.id,
    status: ok ? 'ok' : 'verify_failed',
    selectedAtSave: selected,
    trigger,
    viewText,
  };
}

/** @param {import('playwright').Page} page */
async function dismissCookies(page) {
  const btn = page.locator('[data-qa="cookies-policy-informer-accept"]');
  if (await btn.count()) {
    await btn.first().evaluate((el) => el.click()).catch(() => {});
  }
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
