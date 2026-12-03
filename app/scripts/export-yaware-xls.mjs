// Воркер звіту Yaware: вхід у Yaware через Chromium, вивантаження звіту за день,
// збірка підсумкового Excel. Частини — у lib/*.mjs, Python-скрипти — у python/.
import fs from 'node:fs/promises';
import path from 'node:path';
import { stdout as output, platform } from 'node:process';
import { chromium } from 'playwright';
import {
  LOGIN_URL,
  WORKER_MODE,
  ENV_YAWARE_EMAIL,
  ENV_YAWARE_PASSWORD,
  ENV_YAWARE_DATE,
  downloadDirectory,
  YAWARE_HEADLESS,
  TARGET_EMPLOYEE_EMAIL,
  REPORT_URL,
  TEMP_DOWNLOAD_PREFIX,
} from './lib/config.mjs';
import {
  loadSavedCredentials,
  promptRuntimeConfig,
  updateProgress,
  logTiming,
  clearProgressBar,
  promptCredentialsRetry,
  reportWarning,
  saveCredentials,
  finishProgress,
  workerWarnings,
  openDirectory,
} from './lib/console.mjs';
import { extractWorksheetTableRows, getPrimaryCellValue, buildHistoryData, mapSummaryRow } from './lib/report-data.mjs';
import {
  bindYawareSession,
  fetchEmployeeByEmail,
  fetchSummaryByPeriod,
  fetchReportByDay,
  fetchActivityTimeline,
} from './lib/yaware-api.mjs';
import { saveCombinedExcel, taskCoverage } from './lib/excel.mjs';
import {
  performLogin,
  setReportDate,
  setEmployeeFilter,
  filterByFirstAction,
  downloadIdleActivitiesXls,
  parseIdleActivitiesXls,
  idleNameWordSet,
  idleRowMatchesEmployee,
} from './lib/yaware-pages.mjs';

/**
 * Повторний вхід перед наступною спробою: якщо сесія жива, Yaware одразу
 * відкриває застосунок і форми входу на сторінці немає — така «помилка» входу
 * нічого не означає, справжня перевірка це повторний запит токена.
 */
async function renewYawareSession() {
  // Окрема вкладка (кукі спільні з контекстом): GraphQL-запити йдуть паралельно
  // з налаштуванням фільтрів, і перехід основної вкладки на логін зірвав би їх.
  const loginPage = await context.newPage();
  try {
    await loginPage.goto(LOGIN_URL, { waitUntil: 'domcontentloaded' });
    await performLogin(loginPage, yawareEmail, yawarePassword);
  } catch (error) {
    if (error?.code === 'INVALID_CREDENTIALS') {
      throw error;
    }
  } finally {
    await loginPage.close().catch(() => null);
  }
}

if (WORKER_MODE && (!ENV_YAWARE_EMAIL || !ENV_YAWARE_PASSWORD || !ENV_YAWARE_DATE)) {
  console.error('Worker-режим вимагає env-змінні YAWARE_EMAIL, YAWARE_PASSWORD та YAWARE_DATE.');
  process.exit(2);
}

const savedCredentials = await loadSavedCredentials();
const {
  email: INITIAL_YAWARE_EMAIL,
  password: INITIAL_YAWARE_PASSWORD,
  reportDate: REPORT_DATE,
  apiReportDate: API_REPORT_DATE,
  shouldPersistCredentials: SHOULD_PERSIST_CREDENTIALS,
} = await promptRuntimeConfig(savedCredentials);

let yawareEmail = INITIAL_YAWARE_EMAIL;
let yawarePassword = INITIAL_YAWARE_PASSWORD;

await fs.mkdir(downloadDirectory, { recursive: true });

updateProgress(5, 'Запуск браузера');

const browser = await chromium.launch({
  headless: YAWARE_HEADLESS !== 'false',
  // OpenVZ-контейнери (наш VPS) не дають Chromium створити пісочницю —
  // на Linux вимикаємо її; YAWARE_CHROMIUM_SANDBOX=true повертає назад.
  chromiumSandbox: platform === 'win32' || process.env.YAWARE_CHROMIUM_SANDBOX === 'true',
});

const context = await browser.newContext({
  acceptDownloads: true,
  downloadsPath: downloadDirectory,
});

// Аналітика й реклама на сторінках Yaware не потрібні для звіту, але без
// кінця шлють запити: networkidle після входу через них чекав повний таймаут
// (30 с замість ~6). Обриваємо їх на рівні браузера.
const TRACKER_HOST_PATTERN = /(^|\.)(amplitude\.com|google-analytics\.com|googletagmanager\.com|doubleclick\.net|linkedin\.com|licdn\.com|facebook\.(com|net)|hotjar\.(com|io)|clarity\.ms|yandex\.(ru|net)|bing\.com)$/;
const blockedTrackerHosts = new Set();
await context.route((url) => TRACKER_HOST_PATTERN.test(url.hostname), (route) => {
  const { hostname } = new URL(route.request().url());
  if (!blockedTrackerHosts.has(hostname)) {
    blockedTrackerHosts.add(hostname);
    logTiming(`  трекер заблоковано: ${hostname}`);
  }
  return route.abort();
});

const page = await context.newPage();

bindYawareSession({ context, renew: renewYawareSession });

try {
  updateProgress(12, 'Відкриття сторінки входу');
  let isLoggedIn = false;
  while (!isLoggedIn) {
    await page.goto(LOGIN_URL, { waitUntil: 'domcontentloaded' });

    try {
      await performLogin(page, yawareEmail, yawarePassword);
      isLoggedIn = true;
    } catch (error) {
      if (error?.code !== 'INVALID_CREDENTIALS' || WORKER_MODE) {
        throw error;
      }

      clearProgressBar();
      output.write('\n\x1b[31mНеправильна пошта або пароль\x1b[0m\n');
      const retriedCredentials = await promptCredentialsRetry();
      yawareEmail = retriedCredentials.email;
      yawarePassword = retriedCredentials.password;
    }
  }

  updateProgress(28, 'Вхід виконано');

  // Режим перевірки логіну: підтверджуємо креди, повертаємо дані працівника і виходимо.
  if (WORKER_MODE && process.env.YAWARE_CHECK_LOGIN === 'true') {
    let checkEmployee = null;
    try {
      checkEmployee = await fetchEmployeeByEmail(TARGET_EMPLOYEE_EMAIL || yawareEmail);
    } catch {
      // Логін валідний, навіть якщо API не знайшло профіль — employee лишиться null.
    }
    output.write(`${JSON.stringify({ status: 'ok', check: 'login', employee: checkEmployee })}\n`);
    await context.close();
    await browser.close();
    process.exit(0);
  }

  const employee = await fetchEmployeeByEmail(TARGET_EMPLOYEE_EMAIL || yawareEmail);
  const employeeId = employee.id;
  updateProgress(40, 'Отримано ID працівника');

  // Дані GraphQL не залежать від фільтрів сторінки — тягнемо їх, поки браузер
  // налаштовує фільтри й вивантажує Excel. Помилку перехопить await нижче;
  // порожній catch лише не дає Node вбити процес як «необроблену» відмову.
  const reportPayloadsPromise = Promise.all([
    fetchSummaryByPeriod(API_REPORT_DATE, employeeId),
    fetchReportByDay(API_REPORT_DATE, employeeId),
  ]);
  reportPayloadsPromise.catch(() => null);
  const activityTimelinePromise = fetchActivityTimeline(API_REPORT_DATE, employeeId).catch((timelineError) => {
    reportWarning(`не вдалось отримати точний час дій: ${timelineError.message}`);
    return null;
  });

  await page.goto(REPORT_URL, { waitUntil: 'domcontentloaded' });
  updateProgress(52, 'Налаштування фільтрів звіту');

  await setReportDate(page, REPORT_DATE);
  logTiming('дату виставлено');
  await setEmployeeFilter(page, employee.name);
  logTiming('працівника вибрано');
  await filterByFirstAction(page);
  updateProgress(65, 'Фільтри застосовано');

  const exportButton = page
      .locator('button[title="Експорт в xls"]')
      .or(page.locator('.yaware-grid-toolbar__button--xls'))
      .first();

  await exportButton.waitFor({ state: 'visible', timeout: 30_000 });

  const downloadPromise = page.waitForEvent('download', { timeout: 60_000 }).catch(() => null);
  await exportButton.click();
  updateProgress(75, 'Очікування завантаження файлу');

  const download = await downloadPromise;
  if (download) {
    const suggestedFilename = download.suggestedFilename();
    const temporarySourcePath = path.join(downloadDirectory, `${TEMP_DOWNLOAD_PREFIX}${suggestedFilename}`);
    await download.saveAs(temporarySourcePath);
    updateProgress(85, 'Файл завантажено, формується підсумковий звіт');

    let idleXlsPath = null;
    try {
      const [summaryPayload, dayReportPayload] = await reportPayloadsPromise;
      updateProgress(88, 'Завантаження звіту офлайн активності');
      let idleActivitiesRows = null;
      try {
        // Prefer the employee display name from the primary report (E2 cell) over the API name,
        // as that is the exact name Yaware uses in its own dropdowns.
        let idleEmployeeName = employee.name;
        try {
          const primaryBuf = await fs.readFile(temporarySourcePath);
          const primaryUtf8 = primaryBuf.toString('utf8');
          const primaryLatin1 = primaryBuf.toString('latin1');
          const primaryContent = primaryUtf8.includes('<table') ? primaryUtf8 : primaryLatin1;
          if (primaryContent.includes('<table')) {
            const primaryRows = extractWorksheetTableRows(primaryContent);
            const nameFromE2 = getPrimaryCellValue(primaryRows, 2, 4);
            if (nameFromE2) idleEmployeeName = nameFromE2;
          }
        } catch (_nameErr) {}
        // Лише після основного вивантаження і в тій самій вкладці: фільтр
        // користувачів у Yaware спільний для сесії, і паралельна вкладка з
        // офлайн-звітом підміняла його основному — Excel виходив по всіх
        // працівниках (перевірено заміром на проді 2026-10-12).
        idleXlsPath = await downloadIdleActivitiesXls(page, REPORT_DATE, idleEmployeeName);
        if (idleXlsPath) {
          const allIdleRows = await parseIdleActivitiesXls(idleXlsPath);
          if (process.env.YAWARE_IDLE_DEBUG === 'true') {
            console.error('[idle-debug] target name:', idleEmployeeName);
            console.error('[idle-debug] rows count:', allIdleRows.length);
            console.error('[idle-debug] col0/col1 per row:', JSON.stringify(allIdleRows.map((r) => [r[0]?.value ?? '', r[1]?.value ?? ''])));
          }
          if (!allIdleRows || allIdleRows.length === 0) {
            reportWarning('звіт офлайн активності завантажено, але таблиця виявилась порожньою.');
          } else if (idleEmployeeName && idleNameWordSet(idleEmployeeName).size > 0) {
            // Filter to only the target employee (column 1 = "Працівник")
            const [headerRow, ...dataRows] = allIdleRows;
            const idleTargetEmail = TARGET_EMPLOYEE_EMAIL || yawareEmail;
            const filteredRows = dataRows.filter((row) => idleRowMatchesEmployee(row[1]?.value || '', idleEmployeeName, idleTargetEmail));
            idleActivitiesRows = filteredRows.length > 0 ? [headerRow, ...filteredRows] : null;
            if (!idleActivitiesRows) {
              reportWarning('офлайн активності для цього працівника за обрану дату відсутні.');
            }
          } else {
            idleActivitiesRows = allIdleRows;
          }
        } else {
          reportWarning('звіт офлайн активності не завантажено (файл не отримано від браузера).');
        }
      } catch (idleErr) {
        reportWarning(`не вдалось завантажити звіт офлайн активності: ${idleErr.message}`);
      }
      const activityTimeline = await activityTimelinePromise;
      const combinedExcelPath = await saveCombinedExcel(summaryPayload, dayReportPayload, temporarySourcePath, downloadDirectory, API_REPORT_DATE, employee.name, idleActivitiesRows, activityTimeline);
      if (SHOULD_PERSIST_CREDENTIALS) {
        await saveCredentials(yawareEmail, yawarePassword);
      }
      let historyDataPath = null;
      if (WORKER_MODE) {
        try {
          const historyData = buildHistoryData(summaryPayload, dayReportPayload, API_REPORT_DATE, idleActivitiesRows, taskCoverage().offline);
          historyDataPath = path.join(downloadDirectory, `history-data-${API_REPORT_DATE}.json`);
          await fs.writeFile(historyDataPath, JSON.stringify(historyData), 'utf8');
        } catch (historyError) {
          historyDataPath = null;
          reportWarning(`дані для історичної БД не сформовано: ${historyError.message}`);
        }
      }
      finishProgress(`Готово · ${path.basename(combinedExcelPath)}`);
      if (WORKER_MODE) {
        output.write(`${JSON.stringify({
          status: 'ok',
          file: combinedExcelPath,
          dataFile: historyDataPath,
          // Час дня, не покритий тасками (секунди); null — не рахувався.
          outsideSeconds: taskCoverage().outsideSeconds,
          employee: { id: employeeId, name: employee.name },
          summary: mapSummaryRow(summaryPayload, API_REPORT_DATE, employee.name),
          warnings: workerWarnings,
        })}\n`);
      } else {
        await openDirectory(path.dirname(combinedExcelPath)).catch((error) => {
          console.warn(`Could not open download directory automatically: ${error.message}`);
        });
      }
    } finally {
      await fs.rm(temporarySourcePath, { force: true }).catch(() => null);
      if (idleXlsPath) {
        await fs.rm(idleXlsPath, { force: true }).catch(() => null);
      }
    }
  } else {
    finishProgress('Завершено без файлу');
    throw new Error('Після натискання кнопки експорту файл не був завантажений протягом 60 секунд.');
  }
} catch (error) {
  if (!WORKER_MODE) {
    throw error;
  }

  // Скріншот сторінки в момент падіння — лишається на диску в теці звіту
  // (storage/app/reports/{id}) для діагностики; у веб-інтерфейс не потрапляє.
  // Для перевірки логіну і неправильних кредів скріншот не потрібен.
  let screenshotPath = null;
  if (process.env.YAWARE_CHECK_LOGIN !== 'true' && error?.code !== 'INVALID_CREDENTIALS') {
    screenshotPath = path.join(downloadDirectory, 'error-screenshot.png');
    try {
      await fs.mkdir(downloadDirectory, { recursive: true });
      await page.screenshot({ path: screenshotPath, fullPage: true });
    } catch {
      screenshotPath = null;
    }
  }

  console.error(error?.stack || String(error));
  output.write(`${JSON.stringify({
    status: 'error',
    message: error?.message || 'Невідома помилка генерації звіту.',
    // Бекенд за кодом вирішує, чи варто пробувати ще раз: неправильні креди
    // чи порожній день повтор не виправить, а мережевий збій — цілком.
    code: typeof error?.code === 'string' ? error.code : null,
    screenshot: screenshotPath,
  })}\n`);
  process.exitCode = 1;
} finally {
  await context.close();
  await browser.close();
}
