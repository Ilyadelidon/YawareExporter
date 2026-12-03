// Сторінки Yaware в браузері: вхід, фільтри звіту, вивантаження звіту офлайн-активностей.
import fs from 'node:fs/promises';
import path from 'node:path';
import {
  IDLE_ACTIVITIES_URL,
  downloadDirectory,
  TEMP_DOWNLOAD_PREFIX,
  execFileAsync,
  pythonPath,
  pythonScriptsRoot,
} from './config.mjs';
import { logTiming } from './console.mjs';
import { extractWorksheetTableRows } from './report-data.mjs';

/**
 * Стежить за XHR/fetch сторінки від моменту створення. settle() чекає, поки
 * сторінка довантажить те, що запустили дії: після останнього запиту минуло
 * quietMs і нічого не в польоті. Замінює фіксовані паузи після networkidle —
 * той після першого затишшя сторінки резолвиться миттєво і нічого не чекав.
 *
 * Якщо жоден запит так і не стартував, settle() чекає fallbackMs — стільки,
 * скільки раніше тривала фіксована пауза. Запит, що висить довше за
 * STUCK_REQUEST_MS (довге опитування), тишу не блокує; maxMs — загальна стеля.
 */
const STUCK_REQUEST_MS = 5_000;

function trackDataRequests(page) {
  const inFlight = new Map();
  let lastActivityAt = 0;
  let seenRequest = false;

  // Лише запити самого Yaware (сайт і GraphQL data-api-3.yaware.com): аналітика
  // сторінки (Amplitude, GA, LinkedIn) шле XHR постійно і не має відношення до даних звіту.
  const isDataRequest = (request) => ['xhr', 'fetch'].includes(request.resourceType())
    && /(^|\.)yaware\.com(\.ua)?$/.test(new URL(request.url()).hostname);
  const onRequest = (request) => {
    if (!isDataRequest(request)) {
      return;
    }
    seenRequest = true;
    lastActivityAt = Date.now();
    inFlight.set(request, lastActivityAt);
    logTiming(`  xhr ${request.method()} ${request.url().slice(0, 160)}`);
  };
  const onDone = (request) => {
    if (inFlight.delete(request)) {
      lastActivityAt = Date.now();
    }
  };

  page.on('request', onRequest);
  page.on('requestfinished', onDone);
  page.on('requestfailed', onDone);

  return {
    async settle({ quietMs = 700, fallbackMs = 3_000, maxMs = 15_000 } = {}) {
      const settleStartedAt = Date.now();
      try {
        for (;;) {
          const now = Date.now();
          if (now - settleStartedAt >= maxMs) {
            logTiming('  settle: стеля очікування');
            return;
          }
          if (!seenRequest) {
            if (now - settleStartedAt >= fallbackMs) {
              return;
            }
          } else {
            const activeCount = [...inFlight.values()].filter((startedAt) => now - startedAt < STUCK_REQUEST_MS).length;
            const quietSince = Math.max(lastActivityAt, settleStartedAt);
            if (activeCount === 0 && now - quietSince >= quietMs) {
              return;
            }
          }
          await new Promise((resolve) => setTimeout(resolve, 100));
        }
      } finally {
        page.off('request', onRequest);
        page.off('requestfinished', onDone);
        page.off('requestfailed', onDone);
      }
    },
  };
}

// Strip "Name, email@host" → "Name" and return a lowercase word-set.
export function idleNameWordSet(s) {
  const withoutEmail = (s || '').replace(/,\s*\S+@\S+/g, '').trim();
  const words = withoutEmail.toLowerCase().replace(/\s+/g, ' ').split(' ').filter(Boolean);
  return new Set(words);
}

// Two display names match when every word of the smaller set appears in the larger.
function idleNamesMatch(a, b) {
  const wa = idleNameWordSet(a);
  const wb = idleNameWordSet(b);
  if (wa.size === 0 || wb.size === 0) return false;
  const [small, large] = wa.size <= wb.size ? [wa, wb] : [wb, wa];
  return [...small].every((w) => large.has(w));
}

// Резервне зіставлення по email з клітинки "Працівник" ("Імʼя, email@host") —
// стійке до проблем з кодуванням кириличних імен.
export function idleRowMatchesEmployee(cellValue, employeeName, employeeEmail) {
  if (idleNamesMatch(cellValue, employeeName)) {
    return true;
  }

  const normalizedEmail = String(employeeEmail || '').trim().toLowerCase();
  if (!normalizedEmail) {
    return false;
  }

  const cellEmail = String(cellValue || '').match(/\S+@\S+/);
  return Boolean(cellEmail && cellEmail[0].toLowerCase() === normalizedEmail);
}

async function setIdleActivitiesUserFilter(page, targetName) {
  const selectBtn = page.locator('.ywr-report-filter__select .ywr-select-btn').first();

  const btnFound = await selectBtn.waitFor({ state: 'visible', timeout: 30_000 }).then(() => true).catch(() => false);
  if (!btnFound) return;

  if (idleNameWordSet(targetName).size === 0) return; // No usable target — skip

  // Open the dropdown to read the real checkbox states
  await selectBtn.click();
  const menu = page.locator('.ywr-select-menu').first();
  await menu.waitFor({ state: 'visible', timeout: 10_000 });

  // Exclude the "Вибрати все" (Select All) header option
  const options = await page.evaluate(() =>
    [...document.querySelectorAll('.ywr-select-list__option:not(.ywr-select-list__option--head)')].map((li) => ({
      title: li.getAttribute('title') || '',
      text: (li.querySelector('.ywr-select-option__text')?.textContent || '').trim(),
      checked: li.querySelector('input[type="checkbox"]')?.checked || false,
    }))
  );

  const checkedOptions = options.filter((o) => o.checked);
  const targetOption = options.find((o) => idleNamesMatch(o.title || o.text, targetName));

  if (process.env.YAWARE_IDLE_DEBUG === 'true') {
    console.error('[idle-debug] filter target:', targetName);
    console.error('[idle-debug] filter options:', JSON.stringify(options));
    console.error('[idle-debug] matched option:', JSON.stringify(targetOption ?? null));
  }

  if (!targetOption) {
    // No option matches target name — close without changes
    await page.locator('body').click({ position: { x: 0, y: 0 } }).catch(() => null);
    return;
  }

  const isAlreadyCorrect = checkedOptions.length === 1
    && checkedOptions[0].title === targetOption.title;

  if (isAlreadyCorrect) {
    await page.locator('body').click({ position: { x: 0, y: 0 } }).catch(() => null);
    await page.waitForTimeout(300);
    return;
  }

  const requests = trackDataRequests(page);

  // Strategy: check target FIRST (keeps at least 1 selection, menu stays open),
  // then uncheck all other options.
  if (!targetOption.checked) {
    const targetLiFirst = menu.locator(`li[title="${targetOption.title}"]`).first();
    if ((await targetLiFirst.count()) > 0) {
      await targetLiFirst.locator('input[type="checkbox"]').click();
      await page.waitForTimeout(200);
    }
  }

  // Uncheck all other checked employee options (skip "Вибрати все" header)
  const employeeCheckboxes = menu.locator(
    '.ywr-select-list__option:not(.ywr-select-list__option--head) input[type="checkbox"]'
  );
  const count = await employeeCheckboxes.count();
  for (let i = 0; i < count; i++) {
    const cb = employeeCheckboxes.nth(i);
    if (!(await cb.isChecked())) continue;
    const parentTitle = await cb.evaluate((el) => el.closest('li[title]')?.getAttribute('title') ?? '');
    if (parentTitle === targetOption.title) continue; // keep the target
    await cb.click();
    await page.waitForTimeout(80);
  }

  await page.locator('body').click({ position: { x: 0, y: 0 } }).catch(() => null);
  await requests.settle();
}

async function setIdleActivitiesDate(page, reportDate) {
  const [targetDay, targetMonth, targetYear] = reportDate.split('.').map(Number);
  const requests = trackDataRequests(page);

  const datePickerWrapper = page.locator('.date-picker-wrapper').first();
  await datePickerWrapper.waitFor({ state: 'visible', timeout: 30_000 });

  const prevBtn = page.locator('.date-picker__btn-prev').first();
  const nextBtn = page.locator('.date-picker__btn-next').first();

  // Read current date: try Vue instance first, then input value, then fall back to today
  const currentInfo = await page.evaluate(() => {
    const parseDateStr = (val) => {
      if (!val) return null;
      const m1 = val.trim().match(/^(\d{2})\.(\d{2})\.(\d{4})$/);
      if (m1) return { year: +m1[3], month: +m1[2], day: +m1[1] };
      const m2 = val.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
      if (m2) return { year: +m2[1], month: +m2[2], day: +m2[3] };
      return null;
    };

    // Try the date-picker-wrapper Vue component
    const wrapper = document.querySelector('.date-picker-wrapper');
    const wVue = wrapper?.__vue__;
    if (wVue) {
      for (const key of ['value', 'date', 'currentDate', 'modelValue']) {
        const d = wVue[key] ?? wVue.$data?.[key];
        if (d instanceof Date && !isNaN(d)) {
          return { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() };
        }
      }
    }

    // Try the inner El Date Picker Vue component
    const picker = document.querySelector('.date-picker-wrapper .el-date-editor');
    const pVue = picker?.__vue__;
    if (pVue) {
      for (const key of ['value', 'parsedValue', 'date']) {
        const d = pVue[key] ?? pVue.$data?.[key];
        if (d instanceof Date && !isNaN(d)) {
          return { year: d.getFullYear(), month: d.getMonth() + 1, day: d.getDate() };
        }
      }
    }

    // Try the readonly input value
    const input = document.querySelector('.date-picker-wrapper .el-input__inner');
    const parsed = parseDateStr(input?.value);
    if (parsed) return parsed;

    return null;
  });

  // Fall back to today if nothing could be read
  const now = new Date();
  const current = currentInfo ?? { year: now.getFullYear(), month: now.getMonth() + 1, day: now.getDate() };

  const targetTs = Date.UTC(targetYear, targetMonth - 1, targetDay);
  const currentTs = Date.UTC(current.year, current.month - 1, current.day);
  const diffDays = Math.round((targetTs - currentTs) / 86400000);

  if (diffDays !== 0) {
    const btn = diffDays > 0 ? nextBtn : prevBtn;
    const clicks = Math.min(Math.abs(diffDays), 365);
    for (let i = 0; i < clicks; i++) {
      await btn.click();
      await page.waitForTimeout(200);
    }
  }

  await requests.settle({ fallbackMs: diffDays === 0 ? 0 : 2_000 });
}

export async function downloadIdleActivitiesXls(page, reportDate, employeeName) {
  const pageLoadRequests = trackDataRequests(page);
  await page.goto(IDLE_ACTIVITIES_URL, { waitUntil: 'domcontentloaded' });
  await page.waitForLoadState('networkidle').catch(() => null);
  await pageLoadRequests.settle({ quietMs: 1_000, fallbackMs: 4_000 });

  logTiming('офлайн-звіт: сторінка відкрита');
  await setIdleActivitiesDate(page, reportDate);
  logTiming('офлайн-звіт: дату виставлено');
  await setIdleActivitiesUserFilter(page, employeeName);
  logTiming('офлайн-звіт: працівника вибрано');

  const exportBtn = page
      .locator('button[title="Експорт в xls"]')
      .or(page.locator('.yaware-grid-toolbar__button--xls'))
      .first();

  await exportBtn.waitFor({ state: 'visible', timeout: 30_000 });

  const downloadPromise = page.waitForEvent('download', { timeout: 60_000 }).catch(() => null);
  await exportBtn.click();

  const download = await downloadPromise;
  if (!download) {
    return null;
  }

  const suggestedFilename = download.suggestedFilename();
  const tempPath = path.join(downloadDirectory, `${TEMP_DOWNLOAD_PREFIX}idle-${suggestedFilename}`);
  await download.saveAs(tempPath);
  return tempPath;
}

export async function parseIdleActivitiesXls(filePath) {
  const buffer = await fs.readFile(filePath);
  const contentUtf8 = buffer.toString('utf8');

  if (contentUtf8.includes('<table')) {
    return extractWorksheetTableRows(contentUtf8);
  }

  const contentLatin1 = buffer.toString('latin1');
  if (contentLatin1.includes('<table')) {
    return extractWorksheetTableRows(contentLatin1);
  }

  // Binary XLSX format — extract rows via Python

  const { stdout } = await execFileAsync(pythonPath, [path.join(pythonScriptsRoot, 'parse_idle_xls.py')], {
    env: {
      ...process.env,
      IDLE_XLS_PATH: filePath,
      // Без цього stdout Python на Windows — cp1251, і кирилиця в іменах ламається.
      PYTHONIOENCODING: 'utf-8',
    },
    maxBuffer: 10 * 1024 * 1024,
  });

  const rawRows = JSON.parse(stdout.trim());
  return rawRows.map((row) => row.map((value) => ({ value: String(value ?? ''), type: 'td' })));
}

export async function performLogin(page, email, password) {
  const emailSelectors = [
    'input[type="email"]',
    'input[name="email"]',
    'input[name="login"]',
    'input[name="username"]',
    '#email',
    '#login',
  ];

  const passwordSelectors = [
    'input[type="password"]',
    'input[name="password"]',
    '#password',
  ];

  let emailFilled = false;
  for (const selector of emailSelectors) {
    const field = page.locator(selector).first();
    if (await field.count()) {
      await field.fill(email);
      emailFilled = true;
      break;
    }
  }

  if (!emailFilled) {
    throw new Error('Could not find the login/email input on the Yaware login page.');
  }

  let passwordFilled = false;
  for (const selector of passwordSelectors) {
    const field = page.locator(selector).first();
    if (await field.count()) {
      await field.fill(password);
      passwordFilled = true;
      break;
    }
  }

  if (!passwordFilled) {
    throw new Error('Could not find the password input on the Yaware login page.');
  }

  const loginButton = page.locator('#login-submit').or(page.getByRole('button', { name: 'Вхід у систему' })).first();
  await loginButton.waitFor({ state: 'visible', timeout: 15_000 });
  await Promise.all([
    page.waitForLoadState('networkidle').catch(() => null),
    loginButton.click(),
  ]);

  const invalidLoginMessage = await page.evaluate(() => {
    const errorHints = [
      'невір',
      'неправиль',
      'invalid',
      'incorrect',
      'wrong',
      'парол',
      'password',
      'пошт',
      'email',
      'логін',
    ];

    const elements = [
      ...document.querySelectorAll('.alert, .error, .errors, .help-block, .text-danger, .invalid-feedback, [role="alert"]'),
    ];

    for (const element of elements) {
      const message = element.textContent?.trim();
      const normalizedMessage = message?.toLowerCase();
      if (normalizedMessage && errorHints.some((hint) => normalizedMessage.includes(hint))) {
        return message;
      }
    }

    return '';
  });

  const currentUrl = page.url();
  const stillOnLoginPage = currentUrl.includes('/login') || currentUrl.includes('/signin');
  if (invalidLoginMessage || stillOnLoginPage) {
    const error = new Error(invalidLoginMessage || 'Неправильна пошта або пароль.');
    error.code = 'INVALID_CREDENTIALS';
    throw error;
  }
}

// Сторінка звітів з 2026-10-28 — Vue + Element UI (як офлайн-звіт), а не ExtJS:
// дата — el-date-picker типу daterange, працівник — ywr-select з іменами,
// таблиця — el-table, експорт формує xlsx у браузері з GraphQL data-api-3.
function reportPageChangedError(what, cause) {
  const error = new Error(`На сторінці звітів Yaware не знайдено ${what}. Найімовірніше, Yaware змінив сторінку — скрипт потребує оновлення; рідше причина в тому, що акаунту не надано доступу до звітів.`);
  error.code = 'REPORTS_PAGE_UNAVAILABLE';
  error.cause = cause;
  return error;
}

export async function setReportDate(page, reportDate) {
  const rangeEditor = page.locator('.el-range-editor').first();

  try {
    await rangeEditor.waitFor({ state: 'visible', timeout: 30_000 });
  } catch (cause) {
    throw reportPageChangedError('поле вибору дати', cause);
  }

  const [day, month, year] = reportDate.split('.').map(Number);
  const isoDate = `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
  const requests = trackDataRequests(page);
  // Дата застосована, коли сторінка запитала дані саме за неї: внутрішнє
  // значення пікера нормалізується в часовому поясі акаунта і з датою
  // браузера напряму не порівнюється.
  const dateApplied = page.waitForRequest((request) => {
    const body = request.postData() || '';
    return request.url().includes('/graphql/')
      && body.includes(`"fromISO":"${isoDate}"`)
      && body.includes(`"toISO":"${isoDate}"`);
  }, { timeout: 15_000 });
  dateApplied.catch(() => null);
  // Обгортка date-range-picker пробрасує onInput([від, до]) у фільтр звіту —
  // так само, як вибір дати в календарі.
  await page.evaluate(({ y, m, d }) => {
    const picker = document.querySelector('.el-range-editor')?.__vue__;
    if (!picker || typeof picker.onInput !== 'function') {
      throw new Error('Could not find the date range picker component.');
    }
    const date = new Date(y, m - 1, d);
    picker.onInput([date, new Date(date)]);
  }, { y: year, m: month, d: day });

  try {
    await dateApplied;
  } catch (cause) {
    throw reportPageChangedError(`запиту даних за ${reportDate} після вибору дати`, cause);
  }

  await requests.settle();
}

export async function setEmployeeFilter(page, employeeName) {
  // Груп і користувачів — два однакові ywr-select; потрібен той, де є працівник.
  const userSelect = page
      .locator('.ywr-report-filter__select')
      .filter({ has: page.locator('.ywr-select-list__option') })
      .last();

  try {
    await userSelect.locator('.ywr-select-btn').waitFor({ state: 'visible', timeout: 30_000 });
  } catch (cause) {
    throw reportPageChangedError('фільтр працівників', cause);
  }

  await userSelect.locator('.ywr-select-btn').click();
  const menu = userSelect.locator('.ywr-select-menu');
  await menu.waitFor({ state: 'visible', timeout: 10_000 });

  const options = await menu.locator('.ywr-select-list__option').evaluateAll((items) => items.map((item) => ({
    title: item.getAttribute('title') || '',
    checked: Boolean(item.querySelector('input[type="checkbox"]')?.checked),
  })));
  // У списку «Ім'я Прізвище», в API — «Прізвище Ім'я»: зіставляємо за словами.
  const matches = options.filter((option) => idleNamesMatch(option.title, employeeName));
  if (matches.length !== 1) {
    await page.locator('body').click({ position: { x: 0, y: 0 } }).catch(() => null);
    throw new Error(matches.length === 0
      ? `У фільтрі працівників Yaware немає «${employeeName}».`
      : `У фільтрі працівників Yaware кілька збігів для «${employeeName}».`);
  }
  const target = matches[0];

  const requests = trackDataRequests(page);
  // Чекбокси сховані стилями — клікаємо підписи. Спершу ціль, щоб вибір
  // ніколи не ставав порожнім, потім знімаємо решту.
  if (!target.checked) {
    await menu.locator(`li[title="${target.title}"]`).first().locator('label').click();
  }
  for (const option of options) {
    if (option.checked && option.title !== target.title) {
      await menu.locator(`li[title="${option.title}"]`).first().locator('label').click();
    }
  }

  await page.waitForFunction((targetTitle) => {
    const checked = [...document.querySelectorAll('.ywr-select-list__option')]
        .filter((item) => item.querySelector('input[type="checkbox"]')?.checked)
        .map((item) => item.getAttribute('title'));
    return checked.length === 1 && checked[0] === targetTitle;
  }, target.title, { timeout: 10_000 });

  await page.locator('body').click({ position: { x: 0, y: 0 } }).catch(() => null);
  await requests.settle();
}

export async function filterByFirstAction(page) {
  const firstActionHeader = page.locator('th', { has: page.locator('.column-content', { hasText: 'Перша дія' }) }).first();

  try {
    await firstActionHeader.waitFor({ state: 'visible', timeout: 30_000 });
  } catch (cause) {
    throw reportPageChangedError('колонку «Перша дія»', cause);
  }

  // el-table перемикає сортування по колу: ascending → descending → без сортування.
  for (let attempt = 0; attempt < 3; attempt += 1) {
    if (((await firstActionHeader.getAttribute('class')) || '').split(/\s+/).includes('ascending')) {
      return;
    }
    const requests = trackDataRequests(page);
    await firstActionHeader.locator('.cell').click();
    await requests.settle();
  }
}
