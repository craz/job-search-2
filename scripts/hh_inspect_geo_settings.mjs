/** Только чтение: география / переезд / формат на HH. */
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
    viewport: { width: 1440, height: 1600 },
  });
  const page = await context.newPage();

  // Profile sections
  await page.goto('https://samara.hh.ru/applicant/profile/me', {
    waitUntil: 'domcontentloaded',
    timeout: 90000,
  });
  await page.waitForTimeout(1200);
  await dismiss(page);
  const profileLinks = await page.evaluate(() =>
    Array.from(document.querySelectorAll('a'))
      .map((a) => ({ href: a.getAttribute('href') || '', text: (a.innerText || '').trim().slice(0, 80) }))
      .filter((a) => /profile\/edit|\/edit\//.test(a.href) || /основн|контакт|переезд|город|услов|желаем/i.test(a.text)),
  );
  console.log(JSON.stringify({ profileLinks }, null, 2));

  for (const href of [
    'https://samara.hh.ru/profile/edit/common',
    'https://samara.hh.ru/profile/edit/contacts',
    'https://samara.hh.ru/profile/edit/education',
    'https://samara.hh.ru/profile/edit/experience',
  ]) {
    await page.goto(href, { waitUntil: 'domcontentloaded', timeout: 60000 }).catch(() => null);
    await page.waitForTimeout(900);
    await dismiss(page);
    const body = await page.evaluate(() => ({
      url: location.href,
      h: document.querySelector('h1,h2')?.innerText || '',
      snips: (document.body.innerText.match(/.{0,40}(прожив|переезд|город|моск|самар|командир).{0,60}/gi) || []).slice(0, 20),
      controls: Array.from(document.querySelectorAll('[data-qa],[aria-label]'))
        .map((el) => ({
          qa: el.getAttribute('data-qa'),
          aria: el.getAttribute('aria-label'),
          text: (el.innerText || '').trim().slice(0, 100),
        }))
        .filter((x) => /area|city|reloc|trip|жител|город|переезд|прожив|моск|самар/i.test(
          `${x.qa || ''} ${x.aria || ''} ${x.text || ''}`,
        ))
        .slice(0, 30),
    }));
    console.log(JSON.stringify({ section: href, ...body }, null, 2));
  }

  // Per-resume: open contacts + position + search for relocation UI via resume-edit-button near header
  const resumeGeo = [];
  for (const r of RESUMES) {
    await page.goto(`https://samara.hh.ru/resume/${r.id}`, {
      waitUntil: 'domcontentloaded',
      timeout: 90000,
    });
    await page.waitForTimeout(1200);
    await dismiss(page);

    // try click contacts edit, then look for city/relocation
    if (await page.locator('[data-qa="resume-edit-button-contacts"]').count()) {
      await page.locator('[data-qa="resume-edit-button-contacts"]').click();
      await page.waitForTimeout(1200);
    }
    const contacts = await page.evaluate(() => ({
      url: location.href,
      text: document.body.innerText.slice(0, 2500),
      qas: Array.from(document.querySelectorAll('[data-qa]'))
        .map((el) => ({ qa: el.getAttribute('data-qa'), text: (el.innerText || '').trim().slice(0, 120) }))
        .filter((x) => /area|city|reloc|address|contact|metro|street/i.test(`${x.qa} ${x.text}`))
        .slice(0, 40),
    }));

    await page.goto(`https://samara.hh.ru/resume/edit/${r.id}/position`, {
      waitUntil: 'domcontentloaded',
      timeout: 90000,
    });
    await page.waitForTimeout(1200);
    await dismiss(page);
    const position = await page.evaluate(() => ({
      employment: document.querySelector('[data-qa="resume-edit-employment-forms"]')?.innerText?.trim(),
      workFormats: document.querySelector('[data-qa="resume-edit-work-formats"]')?.innerText?.trim(),
      travelTime: document.querySelector('[data-qa="resume-edit-travel-time"]')?.innerText?.trim(),
      trips: document.querySelector('[data-qa="resume-edit-business-trip-readiness"]')?.innerText?.trim(),
      all: Array.from(document.querySelectorAll('[data-qa^=resume-edit-]'))
        .map((el) => ({ qa: el.getAttribute('data-qa'), text: (el.innerText || '').trim().slice(0, 160) })),
    }));

    resumeGeo.push({ resume: r.label, id: r.id, contactsUrl: contacts.url, contactsQas: contacts.qas, position });
  }

  console.log(JSON.stringify({ resumeGeo }, null, 2));
  await browser.close();
}

/** @param {import('playwright').Page} page */
async function dismiss(page) {
  const btn = page.locator('[data-qa="cookies-policy-informer-accept"]');
  if (await btn.count()) await btn.first().evaluate((el) => el.click()).catch(() => {});
}

main().catch((e) => {
  console.error(e);
  process.exit(1);
});
