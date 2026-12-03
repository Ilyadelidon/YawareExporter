// GraphQL API Yaware: токен доступу, пошук працівника, зведення, звіт за день, хронологія дій.
import { JWT_GENERATE_URL, GRAPHQL_API_URL } from './config.mjs';
import { getFirstDefinedValue } from './report-data.mjs';

// Сесія Yaware, від імені якої йдуть запити: контекст браузера (context) і
// спосіб увійти заново, коли сесія злетіла (renew). Задає головний скрипт
// одразу після запуску браузера.
let session = null;

export function bindYawareSession(nextSession) {
  session = nextSession;
}

// JWT живе ~300 секунд, тому кешуємо його із запасом і оновлюємо при потребі.
let cachedJwt = null;

// Пауза перед кожною наступною спробою отримати токен.
const JWT_RETRY_DELAYS_MS = [3_000, 10_000, 20_000];

/**
 * Тіло відповіді як JSON. Замість HTML Yaware віддає сторінку входу (сесія
 * злетіла) або сторінку помилки/техобслуговування — тоді ловимо це тут і
 * пояснюємо людською мовою, а не сирим SyntaxError про «<!DOCTYPE».
 */
function parseJsonResponseBody(body, humanMessage) {
  try {
    return JSON.parse(body);
  } catch {
    const error = new Error(humanMessage);
    error.code = 'YAWARE_HTML_RESPONSE';
    throw error;
  }
}

async function requestJwtToken() {
  const response = await session.context.request.get(JWT_GENERATE_URL);
  const body = await response.text();

  if (!response.ok()) {
    throw new Error(`JWT request failed with ${response.status()}: ${body}`);
  }

  return parseJsonResponseBody(
      body,
      'Yaware не видав токен доступу — замість нього повернулась HTML-сторінка (сесія злетіла або сервіс тимчасово недоступний).',
  );
}

async function fetchJwtToken() {
  if (cachedJwt && cachedJwt.expiresAt > Date.now()) {
    return cachedJwt.token;
  }

  let payload = null;

  for (let attempt = 0; ; attempt += 1) {
    try {
      payload = await requestJwtToken();
      break;
    } catch (error) {
      if (error?.code !== 'YAWARE_HTML_RESPONSE' || attempt >= JWT_RETRY_DELAYS_MS.length) {
        throw error;
      }

      await new Promise((resolve) => setTimeout(resolve, JWT_RETRY_DELAYS_MS[attempt]));
      await session.renew();
    }
  }

  const { token, lifetime } = payload;
  if (!token) {
    throw new Error('JWT request did not return a token.');
  }

  const lifetimeSeconds = Math.max(Number(lifetime) || 300, 60);
  cachedJwt = { token, expiresAt: Date.now() + (lifetimeSeconds - 30) * 1000 };
  return token;
}

async function graphqlRequest(requestLabel, query, variables = {}) {
  const token = await fetchJwtToken();
  const response = await session.context.request.post(GRAPHQL_API_URL, {
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    data: { query, variables },
  });

  const body = await response.text();

  if (!response.ok()) {
    throw new Error(`${requestLabel} failed with ${response.status()}: ${body}`);
  }

  const payload = parseJsonResponseBody(
      body,
      'Yaware повернув HTML-сторінку замість даних звіту — сервіс тимчасово недоступний. Спробуйте за кілька хвилин.',
  );

  if (Array.isArray(payload?.errors) && payload.errors.length > 0) {
    throw new Error(`${requestLabel} failed: ${JSON.stringify(payload.errors)}`);
  }

  return payload?.data;
}

// id користувача у GraphQL — base64 від "accountId|USER|userId";
// веб-фільтрам звітів і запитам по даті потрібен саме числовий userId.
function decodeGraphqlUserId(globalId) {
  try {
    const decoded = Buffer.from(String(globalId), 'base64').toString('utf8');
    const numericId = decoded.split('|').pop();
    return /^\d+$/.test(numericId) ? numericId : '';
  } catch {
    return '';
  }
}

async function fetchUserByEmail() {
  const data = await graphqlRequest('getUsers GraphQL request', `
    query {
      account {
        getUsersByFilter(filter: {roleIn: [USER], isActive: true}, limit: 500, internal: true) {
          users { id firstName lastName email }
        }
      }
    }
  `);

  const users = data?.account?.getUsersByFilter?.users || [];
  return {
    data: users.map((user) => ({
      id: decodeGraphqlUserId(user.id),
      name: [user.firstName, user.lastName].filter(Boolean).join(' ').trim(),
      email: user.email || '',
    })),
  };
}

function collectObjectRecords(payload, results = [], visited = new Set()) {
  if (!payload || typeof payload !== 'object' || visited.has(payload)) {
    return results;
  }
  visited.add(payload);

  if (Array.isArray(payload)) {
    payload.forEach((item) => {
      if (item && typeof item === 'object') {
        results.push(item);
        collectObjectRecords(item, results, visited);
      }
    });
    return results;
  }

  Object.values(payload).forEach((value) => {
    if (value && typeof value === 'object') {
      collectObjectRecords(value, results, visited);
    }
  });

  return results;
}

function normalizeEmail(value) {
  return String(value || '').trim().toLowerCase();
}

function resolveEmployeeFromUsersPayload(usersPayload, email) {
  const normalizedEmail = normalizeEmail(email);
  const records = collectObjectRecords(usersPayload);

  const matchingRecord = records.find((record) => normalizeEmail(getFirstDefinedValue(record, [
    'email',
    'user.email',
    'employee.email',
    'login',
    'username',
  ])) === normalizedEmail);

  if (!matchingRecord) {
    throw new Error(`Could not find a Yaware user for email: ${email}`);
  }

  const employeeId = getFirstDefinedValue(matchingRecord, [
    'id',
    'userId',
    'user_id',
    'employeeId',
    'employee_id',
    'uid',
    'user.id',
    'employee.id',
  ]);

  if (!employeeId) {
    throw new Error(`Yaware user found for ${email}, but the API response did not include an employee id.`);
  }

  const employeeName = getFirstDefinedValue(matchingRecord, [
    'name',
    'fullName',
    'user.name',
    'user.fullName',
    'employee.name',
    'employee.fullName',
  ]) || [
    getFirstDefinedValue(matchingRecord, ['firstname', 'first_name', 'firstName']),
    getFirstDefinedValue(matchingRecord, ['lastname', 'last_name', 'lastName']),
  ].filter(Boolean).join(' ').trim();

  return {
    id: String(employeeId).trim(),
    name: String(employeeName || '').trim(),
  };
}

export async function fetchEmployeeByEmail(email) {
  const usersPayload = await fetchUserByEmail(email);
  return resolveEmployeeFromUsersPayload(usersPayload, email);
}

// GraphQL повертає час як "РРРР-ММ-ДД ГГ:ХХ:СС", а формувальник звіту чекає "ГГ:ХХ:СС".
function extractClockTime(value) {
  const match = String(value || '').match(/\d{1,2}:\d{2}(?::\d{2})?$/);
  return match ? match[0] : '';
}

export async function fetchSummaryByPeriod(apiReportDate, employeeId) {
  const data = await graphqlRequest('Summary GraphQL request', `
    query($filter: ProductivityGridFilterInput!) {
      account {
        getProductivityGridByFilter(filter: $filter, limit: 10, offset: 0, groupBy: DAY) {
          ... on ProductivityGridDaily {
            productivityGridDaily {
              userFullName email groupName
              productive unproductive neutral total
              firstActivity lastActivity
            }
          }
        }
      }
    }
  `, {
    filter: {
      dateRange: { fromISO: apiReportDate, toISO: apiReportDate },
      userIdIn: [String(employeeId)],
    },
  });

  const rows = data?.account?.getProductivityGridByFilter?.productivityGridDaily || [];
  return {
    data: rows.map((row) => ({
      name: row.userFullName || '',
      email: row.email || '',
      group: row.groupName || '',
      firstAction: extractClockTime(row.firstActivity),
      lastActivity: extractClockTime(row.lastActivity),
      productive: row.productive ?? 0,
      unproductive: row.unproductive ?? 0,
      neutral: row.neutral ?? 0,
      total: row.total ?? 0,
    })),
  };
}

// Коди продуктивності у GraphQL: 10 — продуктивно, 0 — нейтрально, -10 — непродуктивно.
function mapProductivityCode(code) {
  const numericCode = Number(code) || 0;
  if (numericCode > 0) {
    return 'productive';
  }
  if (numericCode < 0) {
    return 'unproductive';
  }
  return 'neutral';
}

export async function fetchReportByDay(apiReportDate, employeeId) {
  const data = await graphqlRequest('ReportByDay GraphQL request', `
    query($filter: ApplicationGridFilterInput!) {
      account {
        getApplicationGridByFilter(filter: $filter, limit: 1000, offset: 0, groupBy: DAY) {
          ... on ApplicationGrid {
            applicationGrid { appName productivity time }
          }
        }
      }
    }
  `, {
    filter: {
      dateRange: { fromISO: apiReportDate, toISO: apiReportDate },
      userIdIn: [String(employeeId)],
      // Разом з офлайн-активністю суми категорій сходяться зі зведенням до секунди.
      includeIdleActivity: true,
    },
  });

  const rows = data?.account?.getApplicationGridByFilter?.applicationGrid || [];
  return {
    data: rows.map((row) => ({
      activity: row.appName || '',
      time: row.time ?? 0,
      productivity: mapProductivityCode(row.productivity),
    })),
  };
}

function parseClockSeconds(value) {
  const match = /(\d{1,2}):(\d{2}):(\d{2})\s*$/.exec(String(value || ''));
  if (!match) {
    return null;
  }
  return Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3]);
}

// Хронологія дій із точністю до секунди. Без офлайн-активності рядки збігаються
// з XLS-звітом «за додатками» (там час обрізаний до хвилин), а з нею видно,
// чим заповнені паузи між рядками.
export async function fetchActivityTimeline(apiReportDate, employeeId) {
  const query = `
    query($filter: ApplicationGridFilterInput!) {
      account {
        getApplicationGridByFilter(filter: $filter, limit: 10000, offset: 0, groupBy: DAY, orderField: timeStart, orderDirection: ASC) {
          ... on ApplicationGridWithTitle {
            totalCount
            applicationGridWithTitle { timeStart timeEnd }
          }
        }
      }
    }
  `;

  const loadIntervals = async (includeIdleActivity) => {
    const data = await graphqlRequest('ActivityTimeline GraphQL request', query, {
      filter: {
        dateRange: { fromISO: apiReportDate, toISO: apiReportDate },
        userIdIn: [String(employeeId)],
        groupDayByApplication: true,
        includeIdleActivity,
      },
    });
    const grid = data?.account?.getApplicationGridByFilter;
    const rows = grid?.applicationGridWithTitle || [];
    if (Number(grid?.totalCount) > rows.length) {
      throw new Error(`API повернув ${rows.length} з ${grid.totalCount} дій.`);
    }
    return rows.map((row) => ({
      start: parseClockSeconds(row.timeStart),
      end: parseClockSeconds(row.timeEnd),
    }));
  };

  const [windows, allEvents] = await Promise.all([loadIntervals(false), loadIntervals(true)]);
  return { windows, allEvents };
}
