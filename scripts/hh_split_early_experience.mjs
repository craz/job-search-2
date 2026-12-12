/**
 * Разбить объединённый блок раннего опыта на 5 работодателей (даты по ЭТК).
 *
 *   node scripts/hh_split_early_experience.mjs --apply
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
if (!process.argv.includes('--apply')) {
  console.error('Нужен флаг --apply');
  process.exit(1);
}

const RESUME_ID = 'd511f1d1ff1145b22e0039ed1f4e6946685076'; // общий опыт профиля
const MONTHS = [
  '', 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
  'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь',
];

/**
 * Хронология по ЭТК:
 * СТ-ГРУПП 01.10.2010–08.07.2011
 * СОВКОМБАНК 19.07.2011–15.05.2015 (ООО ИКБ + ПАО)
 * ВолгаЭВМ — в ЭТК под этим брендом нет; окно между банком и Lime
 * Lime — юрлица ГЛОБАЛ / Модные системы / Стиль Трейд 04.2016–03.2019
 * Мозговик — АСКОНА-ВЕК + АКТИВ 03.2019–08.2019 (~5 мес.)
 */
const SPLITS = [
  {
    company: 'СТ-Групп',
    position: 'PHP-разработчик / 1С-Битрикс',
    city: 'Самара',
    startMonth: 10,
    startYear: 2010,
    endMonth: 7,
    endYear: 2011,
    description:
      'Разработчик на 1С-Битрикс (PHP): каталог, компоненты, модули, формы, обмен с 1С; D7, Highload-блоки, ORM Битрикса; схемы таблиц в MySQL/PostgreSQL под задачу (не администрирование БД).\n\nСтек: PHP, 1С-Битрикс, D7, Highload-блоки, ORM, MySQL, PostgreSQL, Git.',
  },
  {
    company: 'Совкомбанк',
    position: 'Специалист технической поддержки',
    city: 'Самара',
    startMonth: 7,
    startYear: 2011,
    endMonth: 5,
    endYear: 2015,
    description:
      'Техподдержка региональной сети (40+ объектов, 100+ рабочих мест).',
  },
  {
    company: 'ГК «ВолгаЭВМкомплекс»',
    position: 'Бизнес-аналитик',
    city: 'Самара',
    startMonth: 9,
    startYear: 2015,
    endMonth: 3,
    endYear: 2016,
    description:
      'Бизнес-аналитик; внедрение СЭД DocsVision 5.',
  },
  {
    company: 'Lime shop',
    position: 'PHP-разработчик / 1С-Битрикс',
    city: 'Самара',
    startMonth: 4,
    startYear: 2016,
    endMonth: 3,
    endYear: 2019,
    description:
      'In-house разработчик на Битриксе (PHP): каталог, компоненты, формы, обмен с 1С; запуск, поддержка, хостинг; Docker, Composer, CI/CD на PHP-проектах; затем руководил подрядчиком.\n\nСтек: PHP, 1С-Битрикс, Composer, Docker, CI/CD, Git, Linux-хостинг.',
  },
  {
    company: 'Мозговик',
    position: 'CTO',
    city: 'Самара',
    startMonth: 4,
    startYear: 2019,
    endMonth: 8,
    endYear: 2019,
    description:
      'CTO (~5 мес.): интеграции Bitrix24 / Ruby on Rails с 1С через REST API; проект закрылся.\n\nСтек: Bitrix24, REST API, Ruby on Rails, интеграции с 1С.',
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

  await page.goto(`https://samara.hh.ru/resume/${RESUME_ID}`, {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1500);
  await dismissCookies(page);
  await expandExperience(page);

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
    await page.goto(`https://samara.hh.ru/resume/${RESUME_ID}`, {
      waitUntil: 'domcontentloaded',
      timeout: 90000,
    });
    await page.waitForTimeout(1500);
    await expandExperience(page);
    console.log('combined deleted');
  } else {
    console.log('combined already gone — only add splits');
  }

  // Не дублировать, если уже есть отдельные карточки
  const existing = await page.evaluate(() =>
    Array.from(document.querySelectorAll('[data-qa=profile-experience-company-card]'))
      .map((el) => ((el.innerText || '').split('\n')[0] || '').trim()),
  );
  const need = SPLITS.filter((s) => !existing.some((c) => c.includes(s.company.replace(/[«»]/g, '')) || c === s.company));
  console.log('to_add', need.map((s) => s.company));
  if (need.length === 0) {
    console.log(JSON.stringify({ status: 'already_split', existing }, null, 2));
    await browser.close();
    return;
  }

  for (const item of need) {
    await page.goto(`https://samara.hh.ru/resume/${RESUME_ID}`, {
      waitUntil: 'domcontentloaded',
      timeout: 90000,
    });
    await page.waitForTimeout(1200);
    await dismissCookies(page);
    await expandExperience(page);
    await addOne(page, item);
    console.log('added', item.company);
  }

  // Verify
  await page.goto(`https://samara.hh.ru/resume/${RESUME_ID}`, {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1500);
  await expandExperience(page);
  const companies = await page.evaluate(() =>
    Array.from(document.querySelectorAll('[data-qa=profile-experience-company-card]'))
      .map((el) => ((el.innerText || '').split('\n')[0] || '').trim()),
  );
  const check = {
    combinedGone: !companies.some((c) => c.includes('·')),
    st: companies.some((c) => /СТ-Групп/i.test(c)),
    sovcom: companies.some((c) => /Совкомбанк/i.test(c)),
    volga: companies.some((c) => /Волга/i.test(c)),
    lime: companies.some((c) => /Lime/i.test(c)),
    mozg: companies.some((c) => /^Мозговик$/i.test(c) || (c.includes('Мозговик') && !c.includes('·'))),
    companies,
  };
  console.log(JSON.stringify(check, null, 2));
  await browser.close();
  if (!check.combinedGone || !check.st || !check.sovcom || !check.volga || !check.lime || !check.mozg) {
    process.exit(2);
  }
}

/** @param {import('playwright').Page} page */
async function dismissCookies(page) {
  const btn = page.locator('[data-qa="cookies-policy-informer-accept"]');
  if (await btn.count()) {
    await btn.first().evaluate((el) => el.click()).catch(() => {});
    await page.waitForTimeout(300);
  }
}

/** @param {import('playwright').Page} page */
async function expandExperience(page) {
  const btn = page.locator('[data-qa=resume-list-card-experience] button:has-text("Развернуть")');
  if (await btn.count()) {
    await btn.first().click().catch(() => {});
    await page.waitForTimeout(800);
  }
}

/** @param {import('playwright').Page} page */
async function findCombined(page) {
  return page.evaluate(() => {
    const cards = Array.from(
      document.querySelectorAll('[data-qa=profile-experience-company-card]'),
    );
    for (const el of cards) {
      const text = el.innerText || '';
      if (!/Мозговик/i.test(text) || !/Lime/i.test(text)) continue;
      let node = el;
      for (let i = 0; i < 8 && node; i++) {
        const btn = node.querySelector?.(
          '[data-qa^=edit-experience-button-]:not([data-qa$="-svg"])',
        );
        if (btn) {
          return { editQa: btn.getAttribute('data-qa'), preview: text.slice(0, 120) };
        }
        node = node.parentElement;
      }
    }
    return null;
  });
}

/** @param {import('playwright').Page} page */
async function confirmDelete(page) {
  await page.evaluate(() => {
    const roots = document.querySelectorAll('[role="dialog"], [class*="modal"], [class*="overlay"]');
    for (const root of roots) {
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
  // Резюме → «Добавить» → экран выбора из профиля → «Добавить новый»
  const add = page.locator('[data-qa=resume-list-card-experience] [data-qa="link"]', {
    hasText: 'Добавить',
  });
  if (await add.count()) {
    await add.first().click();
  } else {
    await page.locator('[data-qa=resume-list-card-experience]').locator('text=Добавить').first().click();
  }
  await page.waitForTimeout(1500);
  await dismissCookies(page);

  const addNew = page.locator('[data-qa="list-add"]', { hasText: 'Добавить новый' });
  await addNew.first().waitFor({ state: 'visible', timeout: 15000 });
  await addNew.first().click();
  await page.waitForTimeout(1500);
  await dismissCookies(page);

  await fillQa(page, '[data-qa*="experience-specific-company-input"]', item.company);
  await page.waitForTimeout(500);
  // HH показывает саджест компаний — закрываем, оставляем свободный текст
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(300);
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(300);
  await fillQa(page, '[data-qa*="experience-specific-position-input"]', item.position);
  await page.keyboard.press('Escape').catch(() => {});
  await page.waitForTimeout(300);

  // Город — появляется не всегда; не валим сценарий
  const cityVisible = page.locator('input[aria-label="Город или регион"]:visible');
  if (await cityVisible.count()) {
    try {
      await cityVisible.first().click({ timeout: 2000 });
      await cityVisible.first().fill(item.city);
      await page.waitForTimeout(600);
      const opt = page.getByRole('option', { name: new RegExp(item.city, 'i') });
      if (await opt.count()) await opt.first().click({ timeout: 2000 });
    } catch {
      console.log('city skipped', item.company);
    }
  }

  await setMonthByIndex(page, 0, item.startMonth);
  await fillQa(page, '[data-qa="resume-editor-experience-start-year-input"]', String(item.startYear));

  const present = page.locator('[data-qa="resume-editor-experience-present-checkbox"]');
  if (await present.count()) {
    const checked = await present.isChecked().catch(() => false);
    if (checked) await present.click();
    await page.waitForTimeout(300);
  }

  await setMonthByIndex(page, 1, item.endMonth);
  await fillQa(page, '[data-qa="resume-editor-experience-end-year-input"]', String(item.endYear));

  await fillQa(page, '[data-qa="resume-editor-experience-description-input"]', item.description);

  // Все резюме в сайдбаре
  const expandResumes = page.locator('[data-qa="profile-resumes-list-expand-button"]');
  if (await expandResumes.count()) {
    await expandResumes.first().click().catch(() => {});
    await page.waitForTimeout(400);
  }
  await page.evaluate(() => {
    document.querySelectorAll('input[data-qa^=profile-resumes-list-checkbox-]').forEach((el) => {
      if (el instanceof HTMLInputElement && !el.checked) el.click();
    });
  });

  await saveForm(page);
}

/**
 * @param {import('playwright').Page} page
 * @param {string} selector
 * @param {string} value
 */
async function fillQa(page, selector, value) {
  const loc = page.locator(selector).first();
  await loc.waitFor({ state: 'visible', timeout: 10000 });
  await loc.click({ timeout: 3000 });
  await loc.fill(value);
}

/**
 * @param {import('playwright').Page} page
 * @param {number} index 0 = начало, 1 = окончание
 * @param {number} month 1..12
 */
async function setMonthByIndex(page, index, month) {
  const monthName = MONTHS[month];
  // Берём только поля месяца рядом с year inputs на форме опыта
  const startYear = page.locator('[data-qa="resume-editor-experience-start-year-input"]');
  await startYear.waitFor({ state: 'visible', timeout: 10000 });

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
      // клик по обёртке Magritte
      const wrap = row.querySelector('[class*="select"], [data-qa="magritte-select-activator-input"]');
      if (wrap && wrap !== yearEl) {
        wrap.click();
        return true;
      }
      row = row.parentElement;
    }
    return false;
  }, index);

  if (!clicked) {
    const months = page.locator('input[aria-label="Месяц"]');
    await months.nth(index).click({ force: true, timeout: 5000 });
  }
  await page.waitForTimeout(400);
  const option = page.getByRole('option', { name: monthName });
  if (await option.count()) {
    await option.first().click();
  } else {
    await page.locator(`text=${monthName}`).first().click({ timeout: 3000 });
  }
  await page.waitForTimeout(250);
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
