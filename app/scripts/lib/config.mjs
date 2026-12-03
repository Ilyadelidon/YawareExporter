// Налаштування воркера: шляхи, параметри з оточення, адреси Yaware, розкладка звіту.
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import { platform } from 'node:process';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

// Цей файл лежить у app/scripts/lib
const appRoot = path.resolve(__dirname, '..', '..');    // D:\YawareExporter\app
const portableRoot = path.resolve(appRoot, '..');       // D:\YawareExporter
// Python: на Windows — портативний з теки python/, на Linux-сервері — системний python3
// (потрібен openpyxl); YAWARE_PYTHON_BINARY перевизначає обидва варіанти.
export const pythonPath = process.env.YAWARE_PYTHON_BINARY
  || (platform === 'win32' ? path.join(portableRoot, 'python', 'python.exe') : 'python3');
// Python-частина воркера: збірка підсумкового xlsx і розбір офлайн-звіту.
export const pythonScriptsRoot = path.join(appRoot, 'scripts', 'python');

export const {
  YAWARE_EMAIL: ENV_YAWARE_EMAIL,
  YAWARE_PASSWORD: ENV_YAWARE_PASSWORD,
  YAWARE_HEADLESS = 'true',
  YAWARE_DOWNLOAD_DIR,
  YAWARE_DATE: ENV_YAWARE_DATE,
} = process.env;

// Worker-режим: без інтерактиву та прогрес-бара; параметри з env,
// результат — JSON останнім рядком stdout (для запуску з Laravel-черги).
export const WORKER_MODE = process.env.YAWARE_WORKER === 'true';
export const TARGET_EMPLOYEE_EMAIL = process.env.YAWARE_TARGET_EMAIL || '';

// Таски Trello за дату звіту: [{name, comment, start: 'Y-m-d H:i', due: 'Y-m-d H:i'}].
// Без них звіт генерується як раніше — з порожньою табличкою тасок.
// Бекенд передає їх файлом (YAWARE_TRELLO_TASKS_FILE): змінна середовища має
// ліміт розміру, і великий список тасок у неї не влазить. Сама змінна
// YAWARE_TRELLO_TASKS лишається для ручного запуску.
export const TRELLO_TASKS = (() => {
  // Файл від бекенда читаємо без страховки: якщо його не прочитати, звіт
  // мовчки вийшов би «без тасок» — краще впасти, і бекенд повторить спробу.
  if (process.env.YAWARE_TRELLO_TASKS_FILE) {
    const parsed = JSON.parse(readFileSync(process.env.YAWARE_TRELLO_TASKS_FILE, 'utf8'));
    return Array.isArray(parsed) ? parsed : [];
  }

  try {
    const parsed = JSON.parse(process.env.YAWARE_TRELLO_TASKS || '[]');
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
})();

export const TEMP_DOWNLOAD_PREFIX = '.yaware-source-';
export const CREDENTIALS_FILE_NAME = '.yaware-credentials.json';

export const LOGIN_URL = 'https://app.yaware.com.ua/';
export const REPORT_URL = 'https://app.yaware.com.ua/reports/by-application';
export const IDLE_ACTIVITIES_URL = 'https://app.yaware.com.ua/reports/by-idle-activities';
export const downloadDirectory = path.resolve(process.cwd(), YAWARE_DOWNLOAD_DIR || 'downloads');

// Дані звітів беремо з GraphQL API, яким користується сам веб-додаток Yaware.
// Старий канал через RapidAPI (api4yaware) власник API вимкнув (405 "provider has
// disabled request access"), тому авторизуємось JWT-токеном із залогіненої сесії.
export const GRAPHQL_API_URL = 'https://data-api-3.yaware.com/graphql/v1';
export const JWT_GENERATE_URL = 'https://app.yaware.com.ua/jwt/generate';
// Розкладка звіту — у спільному з бекендом файлі: GoogleSheets-частина
// (App\Services\Google\MonthSheet) шукає таблицю тасок за тими самими числами.
const REPORT_LAYOUT = JSON.parse(readFileSync(path.join(appRoot, 'report-layout.json'), 'utf8'));
export const SUMMARY_START_COLUMN_INDEX = REPORT_LAYOUT.summaryStartColumnIndex;
export const TASK_TABLE_START_COLUMN_INDEX = REPORT_LAYOUT.taskTableStartColumnIndex;
export const TASK_TABLE_START_ROW_INDEX = REPORT_LAYOUT.taskTableStartRowIndex;
export const TASK_TABLE_EMPTY_ROW_COUNT = 10;
export const DAY_REPORT_CATEGORIES = [
  { title: 'Нейтрально', keys: ['neutral'] },
  { title: 'Продуктивно', keys: ['productive'] },
  { title: 'Непродуктивно', keys: ['unproductive', 'distracting'] },
];

export const execFileAsync = promisify(execFile);
