// Консоль воркера: прогрес, попередження, запити до користувача в ручному режимі, збережені креди.
import fs from 'node:fs/promises';
import path from 'node:path';
import { stdin as input, stdout as output, platform } from 'node:process';
import {
  CREDENTIALS_FILE_NAME,
  WORKER_MODE,
  ENV_YAWARE_EMAIL,
  ENV_YAWARE_PASSWORD,
  ENV_YAWARE_DATE,
  execFileAsync,
} from './config.mjs';

const CHANGE_CREDENTIALS_SHORTCUT = 'CTRL+I';
const CHANGE_CREDENTIALS_HINT = `[ ${CHANGE_CREDENTIALS_SHORTCUT} ] - змінити пошту`;
const HOTKEY_TRIGGERED = Symbol('hotkey-triggered');

const credentialsFilePath = path.resolve(process.cwd(), CREDENTIALS_FILE_NAME);

export async function loadSavedCredentials() {
  try {
    const rawConfig = await fs.readFile(credentialsFilePath, 'utf8');
    const parsedConfig = JSON.parse(rawConfig);
    const email = typeof parsedConfig?.email === 'string' ? parsedConfig.email.trim() : '';
    const password = typeof parsedConfig?.password === 'string' ? parsedConfig.password : '';

    if (!email || !password) {
      return null;
    }

    return { email, password };
  } catch (error) {
    if (error && 'code' in error && error.code === 'ENOENT') {
      return null;
    }

    throw new Error(`Не вдалося прочитати збережені облікові дані: ${error.message}`);
  }
}

export async function saveCredentials(email, password) {
  const payload = JSON.stringify({ email, password }, null, 2);
  await fs.writeFile(credentialsFilePath, `${payload}\n`, { mode: 0o600 });
}

function isValidDisplayDate(value) {
  return /^\d{2}\.\d{2}\.\d{4}$/.test(value);
}

function renderProgressBar(progress, label) {
  if (WORKER_MODE) {
    return;
  }

  const normalizedProgress = Math.max(0, Math.min(100, Math.round(progress)));
  const barWidth = 28;
  const filledWidth = Math.round((normalizedProgress / 100) * barWidth);
  const bar = `${'█'.repeat(filledWidth)}${'░'.repeat(barWidth - filledWidth)}`;
  output.write(`\rПрогрес: [${bar}] ${String(normalizedProgress).padStart(3, ' ')}% · ${label.padEnd(45, ' ')}`);
}

// YAWARE_TIMING=true — у stderr час кожного кроку і XHR-запити, яких чекав
// воркер (заміри й налагодження очікувань); у звичайному режимі мовчить.
const TIMING_ENABLED = process.env.YAWARE_TIMING === 'true';
const timingStartedAt = Date.now();

export function logTiming(message) {
  if (TIMING_ENABLED) {
    console.error(`[timing] +${((Date.now() - timingStartedAt) / 1000).toFixed(1)}s ${message}`);
  }
}

export function updateProgress(progress, label) {
  logTiming(label);
  renderProgressBar(progress, label);
}

export function finishProgress(label) {
  if (WORKER_MODE) {
    return;
  }

  renderProgressBar(100, label);
  output.write('\n');
}

export function clearProgressBar() {
  if (WORKER_MODE) {
    return;
  }

  output.write('\r');
  clearConsoleLine();
}

function clearConsoleLine() {
  output.clearLine?.(0);
  output.cursorTo?.(0);
}

// У worker-режимі попередження додатково збираються і віддаються в підсумковому JSON.
export const workerWarnings = [];

export function reportWarning(message) {
  workerWarnings.push(message);
  clearProgressBar();
  output.write(`Попередження: ${message}\n`);
}

async function promptInput(question, options = {}) {
  const {
    hidden = false,
    hint = '',
    allowChangeCredentialsHotkey = false,
  } = options;

  return new Promise((resolve) => {
    let value = '';

    const cleanup = () => {
      input.setRawMode?.(false);
      input.pause();
      input.removeListener('data', onData);
    };

    const finish = (result) => {
      cleanup();
      resolve(result);
    };

    const redrawValue = () => {
      clearConsoleLine();
      output.write(`> ${hidden ? '*'.repeat(value.length) : value}`);
    };

    const onData = (key) => {
      if (key === '\u0003') {
        output.write('\n');
        cleanup();
        process.exit(130);
      }

      if (allowChangeCredentialsHotkey && key === '\t') {
        output.write('\n');
        finish(HOTKEY_TRIGGERED);
        return;
      }

      if (key === '\r' || key === '\n') {
        output.write('\n');
        finish(value.trim());
        return;
      }

      if (key === '\u007f' || key === '\b') {
        if (value.length > 0) {
          value = value.slice(0, -1);
          redrawValue();
        }
        return;
      }

      if (key >= ' ') {
        value += key;
        redrawValue();
      }
    };

    output.write(`${question}\n`);
    if (hint) {
      output.write(`${hint}\n`);
    }
    clearConsoleLine();
    output.write('> ');

    input.resume();
    input.setRawMode?.(true);
    input.setEncoding('utf8');
    input.on('data', onData);
  });
}

function convertDisplayDateToApiDate(displayDate) {
  const [day, month, year] = displayDate.split('.').map(Number);
  const utcDate = new Date(Date.UTC(year, month - 1, day));

  if (
      Number.isNaN(utcDate.getTime())
      || utcDate.getUTCFullYear() !== year
      || utcDate.getUTCMonth() !== month - 1
      || utcDate.getUTCDate() !== day
  ) {
    throw new Error('Некоректна дата. Використовуйте формат ДД.ММ.РРРР, наприклад 16.03.2026.');
  }

  return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

async function promptReportDate(options = {}) {
  const answer = await promptInput('Введіть дату для вигрузки та формування звітів (ДД.ММ.РРРР):', options);

  if (answer === HOTKEY_TRIGGERED) {
    return HOTKEY_TRIGGERED;
  }

  const reportDate = answer.trim();

  if (!isValidDisplayDate(reportDate)) {
    throw new Error('Некоректний формат дати. Використовуйте формат ДД.ММ.РРРР, наприклад 16.03.2026.');
  }

  return {
    reportDate,
    apiReportDate: convertDisplayDateToApiDate(reportDate),
  };
}

async function promptHidden(question) {
  return promptInput(question, { hidden: true });
}

export async function promptRuntimeConfig(savedCredentials) {
  const storedEmail = savedCredentials?.email || '';
  const storedPassword = savedCredentials?.password || '';
  let email = ENV_YAWARE_EMAIL || storedEmail;
  let password = ENV_YAWARE_PASSWORD || storedPassword;
  let shouldPersistCredentials = !savedCredentials && !ENV_YAWARE_EMAIL && !ENV_YAWARE_PASSWORD;
  const canChangeSavedCredentials = Boolean(storedEmail && storedPassword && !ENV_YAWARE_EMAIL && !ENV_YAWARE_PASSWORD);

  if (canChangeSavedCredentials) {
    output.write(`${CHANGE_CREDENTIALS_HINT}\n\n`);
  }

  output.write('Підготовка вигрузки Yaware.\n');

  if (!email) {
    email = (await promptInput('Пошта:')).trim();
    if (!email) {
      throw new Error('Пошта є обовʼязковою.');
    }
  } else if (canChangeSavedCredentials) {
    output.write(`Використовуються збережені облікові дані для ${storedEmail}.\n`);
  }

  if (!password) {
    password = await promptHidden('Пароль:');
    if (!password) {
      throw new Error('Пароль є обовʼязковим.');
    }
  }

  if (ENV_YAWARE_DATE) {
    const rawDate = ENV_YAWARE_DATE.trim();
    if (!isValidDisplayDate(rawDate)) {
      throw new Error('Некоректний формат дати в YAWARE_DATE. Використовуйте формат ДД.ММ.РРРР.');
    }
    return {
      email,
      password,
      reportDate: rawDate,
      apiReportDate: convertDisplayDateToApiDate(rawDate),
      shouldPersistCredentials,
    };
  }

  let dateConfig = await promptReportDate({
    allowChangeCredentialsHotkey: canChangeSavedCredentials,
  });

  if (dateConfig === HOTKEY_TRIGGERED) {
    output.write('Зміна облікових даних.\n');

    email = (await promptInput('Пошта:')).trim();
    if (!email) {
      throw new Error('Пошта є обовʼязковою.');
    }

    password = await promptHidden('Пароль:');
    if (!password) {
      throw new Error('Пароль є обовʼязковим.');
    }

    shouldPersistCredentials = true;
    dateConfig = await promptReportDate({ allowChangeCredentialsHotkey: true });
    if (dateConfig === HOTKEY_TRIGGERED) {
      dateConfig = await promptReportDate();
    }
  }

  return {
    email,
    password,
    ...dateConfig,
    shouldPersistCredentials,
  };
}

export async function promptCredentialsRetry() {
  const email = (await promptInput('Пошта:')).trim();

  if (!email) {
    throw new Error('Пошта є обовʼязковою.');
  }

  const password = await promptHidden('Пароль:');
  if (!password) {
    throw new Error('Пароль є обовʼязковим.');
  }

  return { email, password };
}

export async function openDirectory(directoryPath) {
  if (platform === 'win32') {
    await execFileAsync('explorer.exe', [directoryPath]);
    return;
  }

  if (platform === 'darwin') {
    await execFileAsync('open', [directoryPath]);
    return;
  }

  await execFileAsync('xdg-open', [directoryPath]);
}
