<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Applicant;

use Playwright\Page\PageInterface;

/**
 * Общие DOM-операции HH-капчи: детект, crop img, ввод кода, submit.
 */
final class CaptchaForm
{
    /** @var list<string> */
    private const INPUT_SELECTORS = [
        'input[placeholder*="картинки" i]',
        'input[placeholder*="Текст с картинки" i]',
        'input[aria-label*="картинки" i]',
        'input[data-qa="account-login-captcha"]',
        'input[data-qa*="captcha" i]',
        'input[name="captcha-text"]',
        'input[name="captcha"]',
        '[data-qa="captcha"] input[type="text"]',
        '[class*="captcha" i] input[type="text"]',
        'dialog input[type="text"]',
        '[role="dialog"] input[type="text"]',
        '.bloko-modal input[type="text"]',
    ];

    /** @var list<string> */
    private const SUBMIT_SELECTORS = [
        // account/captcha: data-qa*=captcha ловит renew/language/submit → strict mode.
        'button[data-qa="account-captcha-submit"]',
        'button[type="submit"][data-qa="account-captcha-submit"]',
        '[role="dialog"] button:has-text("Отправить")',
        'dialog button:has-text("Отправить")',
        '.bloko-modal button:has-text("Отправить")',
        '[class*="captcha" i] button:has-text("Отправить")',
        'button[data-qa="account-login-submit"]',
        '[role="dialog"] button[type="submit"]',
    ];

    /** @var list<string> */
    private const IMAGE_SELECTORS = [
        '[role="dialog"] img[src*="captcha" i]',
        'dialog img[src*="captcha" i]',
        '.bloko-modal img[src*="captcha" i]',
        '[data-qa*="captcha" i] img',
        '[class*="captcha" i] img',
        'img[src*="captcha" i]',
        'img[src*="hhcaptcha" i]',
        'form img',
        'main img',
        '[role="dialog"] img',
        'dialog img',
        '.bloko-modal img',
        // /account/captcha: картинка без dialog/qa.
        'body img',
    ];

    /** @var list<string> */
    private const REFRESH_SELECTORS = [
        'button[data-qa="captcha-renew-text"]',
        '[role="dialog"] button[aria-label*="Другой" i]',
        '[role="dialog"] button:has-text("Другой текст")',
        'dialog button:has-text("Другой текст")',
        '.bloko-modal button:has-text("Другой текст")',
        '[role="dialog"] button[title*="обнов" i]',
        '[class*="captcha" i] button[aria-label*="refresh" i]',
    ];

    /**
     * Только реальная UI-капча (модалка /account/captcha / img+поле).
     * Не ловим красный текст «подтвердите, что вы не робот» на форме логина
     * без модалки — иначе в TG уходит скрин главной без кода.
     */
    public static function pageHasCaptcha(PageInterface $page): bool
    {
        $hit = $page->evaluate(<<<'JS'
() => {
  const visible = (el) => {
    if (!el) return false;
    const st = window.getComputedStyle(el);
    if (st.display === 'none' || st.visibility === 'hidden' || st.opacity === '0') return false;
    const r = el.getBoundingClientRect();
    return r.width > 8 && r.height > 8;
  };
  const u = location.href || '';
  if (/\/account\/captcha/i.test(u)) return true;

  const captchaInput = document.querySelector(
    'input[placeholder*="картинки" i], input[aria-label*="картинки" i], input[name*="captcha" i], input[data-qa*="captcha" i]'
  );
  if (visible(captchaInput)) return true;

  const captchaRoot = document.querySelector(
    '[data-qa="account-captcha"], [data-qa="account-captcha-submit"], [data-qa="captcha"], .bloko-captcha, iframe[src*="captcha" i]'
  );
  if (visible(captchaRoot)) return true;

  const captchaImg = document.querySelector(
    'img[src*="captcha" i], [data-qa*="captcha" i] img, [class*="captcha" i] img'
  );
  if (visible(captchaImg)) return true;

  // Заголовок модалки — не «не робот» на форме телефона.
  const body = (document.body && document.body.innerText || '').slice(0, 6000);
  if (/пройдите\s+капчу/i.test(body) && /текст\s+с\s+картинки/i.test(body)) return true;

  // Страница вакансии целиком = «Подтвердите, что вы не робот» (+ картинка/кнопка).
  const h1 = ((document.querySelector('h1') || {}).innerText || '').trim();
  const title = (document.title || '').trim();
  const wallTitle = /подтвердите.*не\s*робот|^я\s+не\s+робот$/i.test(h1 + ' ' + title);
  if (wallTitle && (visible(captchaInput) || visible(captchaImg) || visible(captchaRoot))) return true;

  return false;
}
JS);

        return $hit === true;
    }

    /**
     * Страница-заглушка HH «не робот» / DDoS-Guard (без обязательной img-капчи).
     */
    public static function pageLooksLikeBotWall(PageInterface $page): bool
    {
        $hit = $page->evaluate(<<<'JS'
() => {
  const h1 = ((document.querySelector('h1') || {}).innerText || '').trim();
  const title = (document.title || '').trim();
  const body = ((document.body && document.body.innerText) || '').slice(0, 2000);
  const blob = h1 + '\n' + title + '\n' + body;
  return /подтвердите,?\s*что вы не робот|checking your browser|verify your browser|ddos[\s_-]*guard/i.test(blob);
}
JS);

        return $hit === true;
    }

    /**
     * Клик «Я не робот» / «Подтвердить», если это кнопка без текстовой капчи.
     *
     * @return bool true если кликнули
     */
    public static function tryClickNotRobot(PageInterface $page): bool
    {
        $clicked = $page->evaluate(<<<'JS'
() => {
  const nodes = [...document.querySelectorAll('button, a, [role="button"], input[type="submit"], label')];
  const btn = nodes.find((el) => {
    const t = ((el.innerText || el.value || el.getAttribute('aria-label') || '') + '').replace(/\s+/g, ' ').trim();
    return /^(я\s+не\s+робот|подтвердить|continue|i'?m\s+not\s+a\s+robot)$/i.test(t)
      || /^подтвердите,?\s*что вы не робот$/i.test(t);
  });
  if (!btn) return false;
  btn.click();
  return true;
}
JS);

        return $clicked === true;
    }

    /**
     * Скрин только img капчи. False = не нашли элемент.
     */
    public static function cropImage(PageInterface $page, string $path): bool
    {
        $sel = self::firstVisibleSelector($page, self::IMAGE_SELECTORS);
        if ($sel !== null) {
            try {
                $page->locator($sel)->first()->screenshot($path);
                if (is_readable($path) && filesize($path) > 100) {
                    return true;
                }
            } catch (\Throwable) {
                // fallback ниже
            }
        }

        // Magritte /account/captcha: img без qa, иногда isVisible=false.
        $box = $page->evaluate(<<<'JS'
() => {
  const imgs = [...document.querySelectorAll('img, canvas')];
  let best = null;
  let bestArea = 0;
  for (const el of imgs) {
    const r = el.getBoundingClientRect();
    if (r.width < 80 || r.height < 30) continue;
    const area = r.width * r.height;
    if (area > bestArea) {
      bestArea = area;
      best = { x: r.x, y: r.y, width: r.width, height: r.height };
    }
  }
  return best;
}
JS);
        if (!is_array($box) || !isset($box['width'], $box['height'])) {
            return false;
        }
        try {
            $page->screenshot($path, [
                'clip' => [
                    'x' => (float) $box['x'],
                    'y' => (float) $box['y'],
                    'width' => (float) $box['width'],
                    'height' => (float) $box['height'],
                ],
            ]);
        } catch (\Throwable) {
            return false;
        }

        return is_readable($path) && filesize($path) > 100;
    }

    /** Ввести код и нажать Отправить / Enter. */
    public static function typeAndSubmit(PageInterface $page, string $code): void
    {
        $code = trim($code);
        if ($code === '') {
            throw new \InvalidArgumentException('Пустой код капчи');
        }
        $fieldSel = self::firstVisibleSelector($page, self::INPUT_SELECTORS);
        if ($fieldSel === null) {
            // Magritte / account captcha: input есть, но Playwright isVisible врёт.
            $filled = $page->evaluate(
                <<<'JS'
(code) => {
  const inputs = [...document.querySelectorAll('input[type="text"], input:not([type])')];
  const field = inputs.find((el) => {
    if (!el || el.disabled) return false;
    const ph = (el.getAttribute('placeholder') || '') + ' ' + (el.getAttribute('aria-label') || '');
    const name = (el.getAttribute('name') || '') + ' ' + (el.getAttribute('data-qa') || '');
    if (/картинк|captcha/i.test(ph + name)) return true;
    const root = el.closest('[role="dialog"], dialog, .bloko-modal, [class*="captcha" i]');
    return !!root;
  });
  if (!field) return false;
  field.focus();
  field.value = '';
  field.dispatchEvent(new Event('input', { bubbles: true }));
  field.value = code;
  field.dispatchEvent(new Event('input', { bubbles: true }));
  field.dispatchEvent(new Event('change', { bubbles: true }));
  return true;
}
JS,
                $code,
            );
            if ($filled !== true) {
                throw new \RuntimeException('Поле ввода капчи на странице не найдено');
            }
            usleep(random_int(200_000, 600_000));
            $clicked = $page->evaluate(<<<'JS'
() => {
  const btns = [...document.querySelectorAll('button, [role="button"], input[type="submit"]')];
  const send = btns.find((b) => /отправить/i.test((b.textContent || b.value || '').trim()));
  if (!send) return false;
  send.click();
  return true;
}
JS);
            if ($clicked !== true) {
                try {
                    $page->keyboard()->press('Enter');
                } catch (\Throwable) {
                }
            }

            return;
        }
        $loc = $page->locator($fieldSel);
        try {
            $loc->click();
            usleep(random_int(200_000, 500_000));
            $loc->fill('');
        } catch (\Throwable) {
            // best-effort clear
        }
        $loc->pressSequentially($code, ['delay' => 180]);
        usleep(random_int(200_000, 600_000));

        $submitSel = self::firstVisibleSelector($page, self::SUBMIT_SELECTORS);
        if ($submitSel !== null) {
            // Всегда first(): даже точный qa иногда дублируется в DOM.
            $page->locator($submitSel)->first()->click();
        } else {
            try {
                $loc->press('Enter');
            } catch (\Throwable) {
                $page->keyboard()->press('Enter');
            }
        }
    }

    /** Запросить другую картинку (если кнопка есть). */
    public static function refreshImage(PageInterface $page): void
    {
        $sel = self::firstVisibleSelector($page, self::REFRESH_SELECTORS);
        if ($sel === null) {
            return;
        }
        try {
            $page->locator($sel)->click();
            usleep(1_200_000);
        } catch (\Throwable) {
            // ignore
        }
    }

    /**
     * @param list<string> $selectors
     */
    public static function firstVisibleSelector(PageInterface $page, array $selectors): ?string
    {
        foreach ($selectors as $sel) {
            try {
                $loc = $page->locator($sel);
                if ($loc->count() > 0 && $loc->first()->isVisible()) {
                    return $sel;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}
