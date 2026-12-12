/**
 * Выставить навыки TPM-резюме на HH (Playwright + storageState).
 * HH лимит keySkills = 30; из согласованного списка из 31 выкинут «Тестирование».
 * Usage: node scripts/hh_set_tpm_skills.mjs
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
const outDir = path.join(root, 'data/hh_geo_check');
const TPM_ID = 'd511f1d1ff1145b22e0039ed1f4e6946685076';

/** Целевой набор под лимит HH (30). «Тестирование» отброшен. */
const TARGET = [
  'Управление проектами',
  'Delivery Management',
  'Управление командой',
  'Управление рисками',
  'Управление зависимостями',
  'Управление сроками',
  'Управление бюджетом',
  'Управление подрядчиками',
  'Управление стейкхолдерами',
  'SDLC',
  'Release Management',
  'Agile',
  'Scrum',
  'Kanban',
  'Архитектура информационных систем',
  'Микросервисная архитектура',
  'Code Review',
  'Управление техническим долгом',
  'Нефункциональные требования',
  'REST API',
  'CI/CD',
  'SQL',
  'PHP',
  'Системный анализ',
  'Бизнес-анализ',
  'Управление требованиями',
  'Интеграция информационных систем',
  'Atlassian Jira',
  'Confluence',
  'Bitrix24',
];

async function dismiss(page) {
  const btn = page.locator('[data-qa="cookies-policy-informer-accept"]');
  if (await btn.count()) await btn.first().click().catch(() => {});
}

async function currentChips(page) {
  return page.evaluate(() =>
    Array.from(document.querySelectorAll('[data-qa^="chips-trigger-chip-"]'))
      .map((el) => (el.getAttribute('data-qa') || '').replace(/^chips-trigger-chip-/, ''))
      .filter(Boolean),
  );
}

async function clearAll(page) {
  for (let i = 0; i < 120; i++) {
    const del = page.locator('[data-qa="chip-delete-action"]');
    if ((await del.count()) === 0) break;
    await del.last().click({ force: true }).catch(() => {});
    await page.waitForTimeout(60);
  }
}

async function addSkill(page, skill) {
  const input = page.locator('[data-qa="chips-trigger-input"]');
  await input.click();
  await input.fill(skill);
  await page.waitForTimeout(700);
  const option = page.locator('[role="option"]');
  const n = await option.count();
  for (let i = 0; i < n; i++) {
    const text = (await option.nth(i).innerText()).trim().split('\n')[0].trim();
    if (text.toLowerCase() === skill.toLowerCase()) {
      await option.nth(i).click();
      await page.waitForTimeout(250);
      return;
    }
  }
  for (let i = 0; i < n; i++) {
    const text = (await option.nth(i).innerText()).trim().split('\n')[0].trim();
    if (text.toLowerCase().includes(skill.toLowerCase())) {
      await option.nth(i).click();
      await page.waitForTimeout(250);
      return;
    }
  }
  await input.press('Enter');
  await page.waitForTimeout(250);
}

async function main() {
  fs.mkdirSync(outDir, { recursive: true });
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: storage,
    locale: 'ru-RU',
    viewport: { width: 1440, height: 2200 },
  });
  const page = await context.newPage();
  const editUrl = `https://samara.hh.ru/resume/edit/${TPM_ID}/keySkills`;

  await page.goto(editUrl, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForSelector('[data-qa="chips-trigger-input"]', { timeout: 30000 });
  await dismiss(page);

  await clearAll(page);
  for (const skill of TARGET) {
    await addSkill(page, skill);
    console.log('+', skill);
  }

  const before = await currentChips(page);
  await page.keyboard.press('Escape');
  const save = page.locator('[data-qa="resume-partial-edit-save"]');
  await save.scrollIntoViewIfNeeded();
  await Promise.all([
    page.waitForURL((u) => !String(u).includes('/keySkills'), { timeout: 25000 }).catch(() => null),
    save.click(),
  ]);
  await page.waitForTimeout(1500);

  await page.goto(editUrl, { waitUntil: 'domcontentloaded', timeout: 90000 });
  await page.waitForSelector('[data-qa="chips-trigger-input"]', { timeout: 30000 });
  const persisted = await currentChips(page);
  const missing = TARGET.filter((t) => !persisted.some((v) => v.toLowerCase() === t.toLowerCase()));
  const extra = persisted.filter((v) => !TARGET.some((t) => t.toLowerCase() === v.toLowerCase()));
  const report = {
    hh_limit: 30,
    dropped_for_limit: ['Тестирование'],
    before_save: before,
    persisted,
    missing,
    extra,
    ok: missing.length === 0 && extra.length === 0 && persisted.length === TARGET.length,
  };
  fs.writeFileSync(path.join(outDir, 'tpm_skills_report.json'), JSON.stringify(report, null, 2));
  await page.screenshot({ path: path.join(outDir, 'tpm_skills_after.png'), fullPage: true });
  console.log(JSON.stringify(report, null, 2));
  await browser.close();
  if (!report.ok) process.exitCode = 2;
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
