/**
 * Разделить «ООО Здравсити / Спарго Технологии» на два места по ЭТК.
 *
 *   node scripts/hh_split_spargo_zdravsiti.mjs --apply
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

const RESUME_ID = 'd511f1d1ff1145b22e0039ed1f4e6946685076';
const MONTHS = [
  '', 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
  'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
];

/** По ЭТК: Спарго 24.10.2022–26.04.2023 → Здравсити 27.04.2023–28.07.2023 */
const SPLITS = [
  {
    company: 'АО «Спарго Технологии»',
    position: 'Лидер по работе с людьми и процессами / Delivery Manager',
    startMonth: 10,
    startYear: 2022,
    endMonth: 4,
    endYear: 2023,
    description:
      'Мобильный продукт «Моё здоровье». Отдел программного обеспечения Суперапп.\n\n'
      + 'Координировал поставку Scrum-команд: планирование, зависимости, релизы.\n'
      + '- Вёл релизы до двух раз в неделю, без откатов.\n'
      + '- Унифицировал формат задач, критерии приёмки и правила backlog.\n'
      + '- Ввёл WIP-лимиты и синхронизации между командами.\n'
      + '- Вёл отчётность по статусам, рискам и зависимостям.\n\n'
      + 'Стек: Jira, Confluence, Git, CI/CD, Scrum, Kanban-практики, User Story Mapping.',
  },
  {
    company: 'ООО «Здравсити»',
    position: 'Менеджер команды развития пациентских программ / Team Lead',
    startMonth: 4,
    startYear: 2023,
    endMonth: 7,
    endYear: 2023,
    description:
      'Продолжение поставки мобильного продукта «Моё здоровье» после перевода из Спарго.\n'
      + 'Группа инженерной команды: планирование, зависимости, релизы, приёмка.\n\n'
      + 'Стек: Jira, Confluence, Git, CI/CD, Scrum, Kanban-практики.',
  },
];

async function main() {
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: storage,
    locale: 'ru-RU',
    viewport: { width: 1440, height: 1100 },
  });
  const page = await context.newPage();

  await openResume(page);
  const found = await findCombined(page);
  if (found?.editQa) {
    console.log('delete combined', found.editQa);
    await page.locator(`[data-qa="${found.editQa}"]`).first().click();
    await page.waitForTimeout(1200);
    await dismissCookies(page);
    await page.locator('[data-qa="resume-partial-edit-experience-delete"]').first()
      .evaluate((el) => el.click());
    await page.waitForTimeout(700);
    await confirmDelete(page);
    await saveForm(page);
    await page.waitForTimeout(2000);
    console.log('combined deleted');
  } else {
    console.log('combined already gone');
  }

  await openResume(page);
  const existing = await listCompanies(page);
  const need = SPLITS.filter(
    (s) => !existing.some((c) => c.toLowerCase().includes(s.company.toLowerCase().replace(/[«»"']/g, ''))
      || (s.company.includes('Спарго') && /спарго/i.test(c))
      || (s.company.includes('Здравсити') && /здравсити/i.test(c) && !/спарго/i.test(c))),
  );
  // simpler filter:
  const need2 = SPLITS.filter((s) => {
    if (/спарго/i.test(s.company)) {
      return !existing.some((c) => /спарго/i.test(c) && !/здравсити/i.test(c));
    }
    return !existing.some((c) => /здравсити/i.test(c) && !/спарго/i.test(c));
  });
  console.log('to_add', need2.map((s) => s.company), 'existing', existing);

  for (const item of need2) {
    await openResume(page);
    await addOne(page, item);
    console.log('added', item.company);
  }

  await openResume(page);
  const companies = await listCompanies(page);
  const check = {
    combinedGone: !companies.some((c) => /здравсити/i.test(c) && /спарго/i.test(c)),
    spargo: companies.some((c) => /спарго/i.test(c) && !/здравсити/i.test(c)),
    zdrav: companies.some((c) => /здравсити/i.test(c) && !/спарго/i.test(c)),
    companies: companies.filter((c) => /спарго|здравсити/i.test(c)),
  };
  console.log(JSON.stringify(check, null, 2));
  await browser.close();
  if (!check.combinedGone || !check.spargo || !check.zdrav) process.exit(2);
}

/** @param {import('playwright').Page} page */
async function openResume(page) {
  await page.goto(`https://samara.hh.ru/resume/${RESUME_ID}`, {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1400);
  await dismissCookies(page);
  await expandExperience(page);
}

/** @param {import('playwright').Page} page */
async function expandExperience(page) {
  const btn = page.locator('[data-qa=resume-list-card-experience] button:has-text("Развернуть")');
  if (await btn.count()) {
    await btn.first().click().catch(() => {});
    await page.waitForTimeout(700);
  }
}

/** @param {import('playwright').Page} page */
async function listCompanies(page) {
  return page.evaluate(() =>
    Array.from(document.querySelectorAll('[data-qa=profile-experience-company-card]'))
      .map((el) => ((el.innerText || '').split('\n')[0] || '').trim()),
  );
}

/** @param {import('playwright').Page} page */
async function findCombined(page) {
  return page.evaluate(() => {
    const cards = Array.from(
      document.querySelectorAll('[data-qa=profile-experience-company-card]'),
    );
    for (const el of cards) {
      const text = el.innerText || '';
      if (!(/Здравсити/i.test(text) && /Спарго/i.test(text))) continue;
      let node = el;
      for (let i = 0; i < 8 && node; i++) {
        const btn = node.querySelector?.(
          '[data-qa^=edit-experience-button-]:not([data-qa$="-svg"])',
        );
        if (btn) return { editQa: btn.getAttribute('data-qa') };
        node = node.parentElement;
      }
    }
    return null;
  });
}

/** @param {import('playwright').Page} page */
async function dismissCookies(page) {
  const btn = page.locator('[data-qa="cookies-policy-informer-accept"]');
  if (await btn.count()) {
    await btn.first().evaluate((el) => el.click()).catch(() => {});
    await page.waitForTimeout(200);
  }
}

/** @param {import('playwright').Page} page */
async function confirmDelete(page) {
  await page.evaluate(() => {
    for (const root of document.querySelectorAll('[role="dialog"], [class*="modal"], [class*="overlay"]')) {
      const btn = Array.from(root.querySelectorAll('button')).find((b) =>
        /удалить/i.test((b.innerText || '').trim()),
      );
      if (btn) {
        btn.click();
        return;
      }
    }
  });
  await page.waitForTimeout(800);
}

/** @param {import('playwright').Page} page */
async function saveForm(page) {
  const save = page.locator('[data-qa="profile-layout-save-button"]');
  if (await save.count()) {
    await save.first().evaluate((el) => el.click());
    await page.waitForTimeout(2500);
  }
}

/**
 * @param {import('playwright').Page} page
 * @param {(typeof SPLITS)[number]} item
 */
async function addOne(page, item) {
  const add = page.locator('[data-qa=resume-list-card-experience] [data-qa="link"]', {
    hasText: 'Добавить',
  });
  await add.first().click();
  await page.waitForTimeout(1200);
  await dismissCookies(page);
  await page.locator('[data-qa="list-add"]', { hasText: 'Добавить новый' }).first().click();
  await page.waitForTimeout(1500);
  await dismissCookies(page);

  await fill(page, '[data-qa*="experience-specific-company-input"]', item.company);
  await page.waitForTimeout(400);
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(250);
  await page.keyboard.press('Escape').catch(() => {});
  await fill(page, '[data-qa*="experience-specific-position-input"]', item.position);
  await page.keyboard.press('Escape').catch(() => {});

  await setMonth(page, 0, item.startMonth);
  await fill(page, '[data-qa="resume-editor-experience-start-year-input"]', String(item.startYear));

  const present = page.locator('[data-qa="resume-editor-experience-present-checkbox"]');
  if (await present.count() && await present.isChecked().catch(() => false)) {
    await present.click();
    await page.waitForTimeout(250);
  }

  await setMonth(page, 1, item.endMonth);
  await fill(page, '[data-qa="resume-editor-experience-end-year-input"]', String(item.endYear));
  await fill(page, '[data-qa="resume-editor-experience-description-input"]', item.description);

  const expand = page.locator('[data-qa="profile-resumes-list-expand-button"]');
  if (await expand.count()) await expand.first().click().catch(() => {});
  await page.waitForTimeout(300);
  await page.evaluate(() => {
    document.querySelectorAll('input[data-qa^=profile-resumes-list-checkbox-]').forEach((el) => {
      if (el instanceof HTMLInputElement && !el.checked) el.click();
    });
  });

  await saveForm(page);
}

/** @param {import('playwright').Page} page @param {string} sel @param {string} value */
async function fill(page, sel, value) {
  const loc = page.locator(sel).first();
  await loc.waitFor({ state: 'visible', timeout: 10000 });
  await loc.click();
  await loc.fill(value);
}

/** @param {import('playwright').Page} page @param {number} index @param {number} month */
async function setMonth(page, index, month) {
  const monthName = MONTHS[month];
  await page.locator('[data-qa="resume-editor-experience-start-year-input"]')
    .waitFor({ state: 'visible', timeout: 10000 });
  const clicked = await page.evaluate((idx) => {
    const years = [
      document.querySelector('[data-qa="resume-editor-experience-start-year-input"]'),
      document.querySelector('[data-qa="resume-editor-experience-end-year-input"]'),
    ];
    const yearEl = years[idx];
    if (!yearEl) return false;
    let row = yearEl.parentElement;
    for (let i = 0; i < 5 && row; i++) {
      const monthInput = row.querySelector('input[aria-label="Месяц"]');
      if (monthInput) {
        monthInput.click();
        return true;
      }
      row = row.parentElement;
    }
    return false;
  }, index);
  if (!clicked) {
    await page.locator('input[aria-label="Месяц"]').nth(index).click({ force: true });
  }
  await page.waitForTimeout(350);
  const option = page.getByRole('option', { name: monthName });
  if (await option.count()) await option.first().click();
  else await page.locator(`text=${monthName}`).first().click({ timeout: 3000 });
  await page.waitForTimeout(200);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
