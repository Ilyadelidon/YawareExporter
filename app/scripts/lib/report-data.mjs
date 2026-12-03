// Дані звіту: розбір відповідей Yaware, форматування часу, рядки зведення, історія дня, HTML-варіант Excel.
import { DAY_REPORT_CATEGORIES, TASK_TABLE_EMPTY_ROW_COUNT } from './config.mjs';

function escapeHtml(value) {
  return String(value)
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#39;');
}

function getNestedValue(source, path) {
  return path.split('.').reduce((current, key) => {
    if (current === null || current === undefined) {
      return undefined;
    }

    return current[key];
  }, source);
}

export function getFirstDefinedValue(source, candidatePaths) {
  for (const candidatePath of candidatePaths) {
    const value = getNestedValue(source, candidatePath);
    if (value !== null && value !== undefined && value !== '') {
      return value;
    }
  }

  return '';
}

function formatPeriodLabel(apiDate) {
  const [year, month, day] = apiDate.split('-').map(Number);
  const months = ['січ', 'лют', 'бер', 'квіт', 'трав', 'чер', 'лип', 'сер', 'вер', 'жовт', 'лист', 'груд'];
  return `${day} ${months[month - 1]} ${year} р.`;
}

function formatTimeValue(value) {
  if (!value && value !== 0) {
    return '';
  }

  const rawValue = String(value).trim();

  if (/^\d{1,2}:\d{2}:\d{2}$/.test(rawValue)) {
    const [hours, minutes, seconds] = rawValue.split(':');
    return `${hours.padStart(2, '0')}:${minutes}:${seconds}`;
  }

  if (/^\d{1,2}:\d{2}$/.test(rawValue)) {
    const [hours, minutes] = rawValue.split(':');
    return `${hours.padStart(2, '0')}:${minutes}:00`;
  }

  if (typeof value === 'number' || /^\d+$/.test(rawValue)) {
    return formatDurationValue(value);
  }

  return rawValue;
}

function formatDurationValue(value) {
  if (!value && value !== 0) {
    return '';
  }

  const rawValue = String(value).trim();
  if (!/^\d+$/.test(rawValue) && typeof value !== 'number') {
    return rawValue;
  }

  const totalSeconds = Number(rawValue);
  if (Number.isNaN(totalSeconds)) {
    return String(value);
  }

  const hours = Math.floor(totalSeconds / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);
  const seconds = totalSeconds % 60;
  const parts = [];

  if (hours) {
    parts.push(`${hours} год`);
  }
  if (minutes) {
    parts.push(`${minutes} хв`);
  }
  if (seconds || parts.length === 0) {
    parts.push(`${seconds} сек`);
  }

  return parts.join(' ');
}

function formatDurationClockValue(value) {
  if (!value && value !== 0) {
    return '';
  }

  const rawValue = String(value).trim();
  const parsedDuration = parseSortableDuration(rawValue);

  if (/^\d{1,2}:\d{2}:\d{2}$/.test(rawValue)) {
    const [hours, minutes, seconds] = rawValue.split(':');
    return `${hours.padStart(2, '0')}:${minutes}:${seconds}`;
  }

  if (/^\d{1,2}:\d{2}$/.test(rawValue)) {
    const [hours, minutes] = rawValue.split(':');
    return `${hours.padStart(2, '0')}:${minutes}:00`;
  }

  if (parsedDuration >= 0) {
    const hours = String(Math.floor(parsedDuration / 3600)).padStart(2, '0');
    const minutes = String(Math.floor((parsedDuration % 3600) / 60)).padStart(2, '0');
    const seconds = String(parsedDuration % 60).padStart(2, '0');
    return `${hours}:${minutes}:${seconds}`;
  }

  if (!/^\d+$/.test(rawValue) && typeof value !== 'number') {
    return rawValue;
  }

  const totalSeconds = Number(rawValue);
  if (Number.isNaN(totalSeconds)) {
    return String(value);
  }

  const hours = String(Math.floor(totalSeconds / 3600)).padStart(2, '0');
  const minutes = String(Math.floor((totalSeconds % 3600) / 60)).padStart(2, '0');
  const seconds = String(totalSeconds % 60).padStart(2, '0');
  return `${hours}:${minutes}:${seconds}`;
}

function calculateLatenessValue(firstActionValue) {
  const normalizedFirstAction = formatTimeValue(firstActionValue);
  const firstActionSeconds = parseSortableDuration(normalizedFirstAction);
  const workdayStartSeconds = parseSortableDuration('09:00:00');

  if (firstActionSeconds < 0 || workdayStartSeconds < 0 || firstActionSeconds <= workdayStartSeconds) {
    return '';
  }

  return formatDurationClockValue(firstActionSeconds - workdayStartSeconds);
}

function calculateLeftEarlierValue(lastActivityValue) {
  const normalizedLastActivity = formatTimeValue(lastActivityValue);
  const lastActivitySeconds = parseSortableDuration(normalizedLastActivity);
  const workdayEndSeconds = parseSortableDuration('18:00:00');

  if (lastActivitySeconds < 0 || workdayEndSeconds < 0 || lastActivitySeconds >= workdayEndSeconds) {
    return '';
  }

  return formatDurationClockValue(workdayEndSeconds - lastActivitySeconds);
}

function findSummaryRecord(payload) {
  if (Array.isArray(payload)) {
    return payload.find((item) => item && typeof item === 'object') || {};
  }

  if (!payload || typeof payload !== 'object') {
    return {};
  }

  const preferredPaths = [
    'data.0',
    'data.rows.0',
    'data.items.0',
    'summary.0',
    'summary.rows.0',
    'rows.0',
    'items.0',
    'result.0',
    'result.rows.0',
    'response.0',
    'response.rows.0',
  ];

  for (const preferredPath of preferredPaths) {
    const candidate = getNestedValue(payload, preferredPath);
    if (candidate && typeof candidate === 'object') {
      return candidate;
    }
  }

  for (const value of Object.values(payload)) {
    if (Array.isArray(value) && value[0] && typeof value[0] === 'object') {
      return value[0];
    }

    if (value && typeof value === 'object') {
      const nested = findSummaryRecord(value);
      if (nested && Object.keys(nested).length > 0) {
        return nested;
      }
    }
  }

  return payload;
}

export function mapSummaryRow(summaryPayload, apiReportDate, reportEmployeeName = '') {
  const summaryRecord = findSummaryRecord(summaryPayload);
  const userName = getFirstDefinedValue(summaryRecord, [
    'user.name',
    'user.fullName',
    'employee.name',
    'employee.fullName',
    'name',
    'fullName',
  ]);
  const userEmail = getFirstDefinedValue(summaryRecord, [
    'user.email',
    'employee.email',
    'email',
  ]);
  const userDisplay = escapeHtml(reportEmployeeName || userName || userEmail || '');

  const firstActionValue = getFirstDefinedValue(summaryRecord, [
    'time_start',
    'firstAction',
    'first_action',
    'firstActionTime',
    'activity.firstAction',
  ]);

  const lastActivityValue = getFirstDefinedValue(summaryRecord, [
    'time_end',
    'lastActivity',
    'last_activity',
    'lastActivityTime',
    'activity.lastActivity',
  ]);

  return {
    'Період': formatPeriodLabel(apiReportDate),
    'Працівник': userDisplay || '',
    'Група': getFirstDefinedValue(summaryRecord, [
      'group',
      'group.name',
      'team.name',
      'department.name',
      'groupName',
    ]),
    'Перша дія': formatTimeValue(firstActionValue),
    'Остання активність': formatTimeValue(lastActivityValue),
    'Запізнення': calculateLatenessValue(firstActionValue),
    'Пішов раніше належного': calculateLeftEarlierValue(lastActivityValue),
    'Непродуктивний час': formatDurationClockValue(getFirstDefinedValue(summaryRecord, [
      'distracting',
      'unproductive',
      'unproductiveTime',
      'times.unproductive',
      'durations.unproductive',
    ])),
    'Невідомо/нейтрально': formatDurationClockValue(getFirstDefinedValue(summaryRecord, [
      'uncategorized',
      'neutral',
      'neutralTime',
      'unknown',
      'unknownNeutral',
      'times.neutral',
      'durations.neutral',
    ])),
    'Продуктивно': formatDurationClockValue(getFirstDefinedValue(summaryRecord, [
      'productive',
      'productiveTime',
      'times.productive',
      'durations.productive',
    ])),
    'Загальний час': formatDurationClockValue(getFirstDefinedValue(summaryRecord, [
      'total',
      'totalTime',
      'times.total',
      'durations.total',
    ])),
  };
}

function decodeHtmlEntities(value) {
  return String(value)
      .replaceAll('&nbsp;', ' ')
      .replaceAll('&amp;', '&')
      .replaceAll('&lt;', '<')
      .replaceAll('&gt;', '>')
      .replaceAll('&quot;', '"')
      .replaceAll('&#39;', "'");
}

function stripHtmlTags(value) {
  return decodeHtmlEntities(
      String(value)
          .replace(/<br\s*\/?>/gi, '\n')
          .replace(/<\/p>/gi, '\n')
          .replace(/<[^>]+>/g, ' ')
          .replace(/\s+\n/g, '\n')
          .replace(/\n\s+/g, '\n')
          .replace(/[ \t]+/g, ' ')
          .trim(),
  );
}

function parseHtmlTableCells(rowHtml) {
  const cells = [];
  const cellRegex = /<(td|th)\b([^>]*)>([\s\S]*?)<\/\1>/gi;
  let match;

  while ((match = cellRegex.exec(rowHtml)) !== null) {
    const [, tagName, rawAttributes, rawContent] = match;
    const colspanMatch = rawAttributes.match(/colspan=["']?(\d+)["']?/i);
    const rowspanMatch = rawAttributes.match(/rowspan=["']?(\d+)["']?/i);

    cells.push({
      type: tagName.toLowerCase(),
      value: stripHtmlTags(rawContent),
      html: rawContent.trim(),
      colspan: colspanMatch ? Number(colspanMatch[1]) : 1,
      rowspan: rowspanMatch ? Number(rowspanMatch[1]) : 1,
    });
  }

  return cells;
}

export function extractWorksheetTableRows(excelFileContent) {
  const tableMatch = excelFileContent.match(/<table\b[\s\S]*?<\/table>/i);
  if (!tableMatch) {
    return [];
  }

  const rows = [];
  const rowRegex = /<tr\b[^>]*>([\s\S]*?)<\/tr>/gi;
  let rowMatch;

  while ((rowMatch = rowRegex.exec(tableMatch[0])) !== null) {
    rows.push(parseHtmlTableCells(rowMatch[1]));
  }

  return rows;
}

export function getPrimaryCellValue(primaryRows, rowNumber, columnIndex) {
  const row = primaryRows[rowNumber - 1];
  if (!row) {
    return '';
  }

  const cell = row[columnIndex];
  return cell ? String(cell.value ?? '') : '';
}

function buildSummaryRows(summaryRow) {
  const columns = Object.keys(summaryRow);
  const values = Object.values(summaryRow);

  return [
    columns.map((column) => ({
      type: 'th',
      value: column,
      isSummaryCell: true,
    })),
    values.map((value, index) => ({
      type: 'td',
      value: columns[index] === 'Працівник'
          ? stripHtmlTags(String(value).replace(/<br\s*\/?>/gi, '\n'))
          : String(value),
      html: columns[index] === 'Працівник' ? String(value) : '',
      column: columns[index],
      isSummaryCell: true,
    })),
  ];
}

function isPlainObject(value) {
  return Boolean(value) && typeof value === 'object' && !Array.isArray(value);
}

function collectObjectArrays(payload, results = [], visited = new Set()) {
  if (!payload || typeof payload !== 'object' || visited.has(payload)) {
    return results;
  }
  visited.add(payload);

  if (Array.isArray(payload)) {
    if (payload.length > 0 && payload.every((item) => isPlainObject(item))) {
      results.push(payload);
    }

    payload.forEach((item) => collectObjectArrays(item, results, visited));
    return results;
  }

  Object.values(payload).forEach((value) => collectObjectArrays(value, results, visited));
  return results;
}

function rowMatchesCategory(row, categoryKeys) {
  const normalizedCategoryKeys = categoryKeys.map((key) => key.toLowerCase());
  const candidateFieldNames = ['productivity', 'type', 'category', 'group', 'kind', 'status'];

  const candidateValues = Object.entries(row)
      .filter(([key, value]) => (
          value !== null
          && value !== undefined
          && value !== ''
          && !Array.isArray(value)
          && !isPlainObject(value)
          && candidateFieldNames.includes(key.toLowerCase())
      ))
      .map(([, value]) => String(value).trim().toLowerCase());

  if (candidateValues.some((value) => normalizedCategoryKeys.includes(value))) {
    return true;
  }

  const searchable = JSON.stringify(row).toLowerCase();
  return normalizedCategoryKeys.some((key) => {
    const escapedKey = key.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return new RegExp(`(^|[^a-z])${escapedKey}([^a-z]|$)`).test(searchable);
  });
}

function pickCategoryRows(reportPayload, categoryKeys) {
  const arrays = collectObjectArrays(reportPayload);
  const matchingArrays = arrays.filter((rows) => rows.some((row) => rowMatchesCategory(row, categoryKeys)));

  const sourceRows = matchingArrays[0] || [];
  return sourceRows.filter((row) => rowMatchesCategory(row, categoryKeys));
}

function formatReportValue(key, value) {
  if (value === null || value === undefined || value === '') {
    return '';
  }

  if (typeof value === 'object') {
    return JSON.stringify(value);
  }

  const normalizedKey = String(key).toLowerCase();
  if (
      normalizedKey.includes('time')
      || normalizedKey.includes('duration')
      || normalizedKey.includes('spent')
      || normalizedKey.includes('seconds')
  ) {
    return formatDurationClockValue(value);
  }

  return String(value);
}

function getReportColumnValue(row, candidateKeys) {
  for (const candidateKey of candidateKeys) {
    const exactValue = row[candidateKey];
    if (exactValue !== null && exactValue !== undefined && exactValue !== '') {
      return exactValue;
    }

    const normalizedCandidateKey = candidateKey.toLowerCase();
    const matchedKey = Object.keys(row).find((key) => key.toLowerCase() === normalizedCandidateKey);
    if (matchedKey) {
      const matchedValue = row[matchedKey];
      if (matchedValue !== null && matchedValue !== undefined && matchedValue !== '') {
        return matchedValue;
      }
    }
  }

  return '';
}

function parseSortableDuration(value) {
  if (value === null || value === undefined || value === '') {
    return -1;
  }

  if (typeof value === 'number') {
    return value;
  }

  const rawValue = String(value).trim().toLowerCase();
  if (/^\d+$/.test(rawValue)) {
    return Number(rawValue);
  }

  if (/^\d{1,2}:\d{2}(:\d{2})?$/.test(rawValue)) {
    const [hours = '0', minutes = '0', seconds = '0'] = rawValue.split(':');
    return (Number(hours) * 3600) + (Number(minutes) * 60) + Number(seconds);
  }

  const hoursMatch = rawValue.match(/(\d+)\s*(год|hours?|hrs?|h)\b/);
  const minutesMatch = rawValue.match(/(\d+)\s*(хв|min(?:ute)?s?|m)\b/);
  const secondsMatch = rawValue.match(/(\d+)\s*(сек|sec(?:ond)?s?|s)\b/);

  if (hoursMatch || minutesMatch || secondsMatch) {
    return (
        (Number(hoursMatch?.[1] || 0) * 3600)
        + (Number(minutesMatch?.[1] || 0) * 60)
        + Number(secondsMatch?.[1] || 0)
    );
  }

  return -1;
}

function localizeDayReportValue(value) {
  const normalizedValue = String(value ?? '').trim().toLowerCase();
  const localizedValues = {
    neutral: 'Нейтрально',
    productive: 'Продуктивно',
    unproductive: 'Непродуктивно',
  };

  return localizedValues[normalizedValue] || String(value ?? '');
}

function mapReportRows(rows) {
  if (!rows.length) {
    return {
      columns: ['Продуктивність', 'Діяльність', 'Категорія', 'Загальний час'],
      rows: [['', 'Немає даних', '', '']],
    };
  }

  const timeAliases = ['time', 'duration', 'spent', 'seconds'];
  const sortedRows = [...rows].sort((leftRow, rightRow) => {
    return (
        parseSortableDuration(getReportColumnValue(rightRow, timeAliases))
        - parseSortableDuration(getReportColumnValue(leftRow, timeAliases))
    );
  });

  return {
    columns: ['Продуктивність', 'Діяльність', 'Категорія', 'Загальний час'],
    rows: sortedRows.map((row) => {
      const rawCategory = String(getReportColumnValue(row, ['category']) || '').trim();
      const localizedCategory = rawCategory.toLowerCase() === 'uncategorized' ? '' : localizeDayReportValue(rawCategory);
      const rawProductivity = getReportColumnValue(row, ['productivity', 'type']);

      return [
        localizeDayReportValue(formatReportValue('productivity', rawProductivity)),
        stripHtmlTags(formatReportValue('activity', getReportColumnValue(row, ['activity', 'title', 'name', 'caption', 'application', 'app', 'domain', 'url']))),
        localizedCategory,
        formatReportValue('time', getReportColumnValue(row, timeAliases)),
      ];
    }),
  };
}

function buildDayReportRows(reportPayload) {
  const rows = [];

  DAY_REPORT_CATEGORIES.forEach(({ title, keys }, categoryIndex) => {
    const categoryRows = pickCategoryRows(reportPayload, keys);
    const table = mapReportRows(categoryRows);
    const totalDurationSeconds = categoryRows.reduce((sum, row) => (
        sum + Math.max(0, parseSortableDuration(getReportColumnValue(row, ['time', 'duration', 'spent', 'seconds'])))
    ), 0);
    const totalDurationValue = formatDurationClockValue(totalDurationSeconds);

    if (rows.length > 0) {
      rows.push([{ type: 'td', value: '', isSpacerCell: true }]);
    }

    rows.push([
      { type: 'th', value: title, isSectionTitle: true, categoryIndex },
      { type: 'th', value: '', isSectionTitle: true, categoryIndex },
      { type: 'th', value: '', isSectionTitle: true, categoryIndex },
      { type: 'th', value: totalDurationValue, isSectionTitle: true, categoryIndex },
    ]);
    rows.push(table.columns.map((column) => ({
      type: 'th',
      value: column,
      isReportCell: true,
      isReportHeader: true,
      categoryIndex,
    })));
    table.rows.forEach((tableRow) => {
      rows.push(tableRow.map((value) => ({
        type: 'td',
        value,
        isReportCell: true,
        categoryIndex,
      })));
    });
  });

  return rows;
}

function durationSecondsValue(value) {
  const seconds = parseSortableDuration(value);
  return seconds >= 0 ? seconds : 0;
}

// Структуровані дані дня для історичної БД на боці Laravel: сирі секунди
// замість відформатованих рядків, щоб по них можна було рахувати аналітику.
export function buildHistoryData(summaryPayload, dayReportPayload, apiReportDate, idleActivitiesRows = null, offlineAnalysis = null) {
  const summaryRecord = findSummaryRecord(summaryPayload);

  const firstActionValue = getFirstDefinedValue(summaryRecord, [
    'time_start',
    'firstAction',
    'first_action',
    'firstActionTime',
    'activity.firstAction',
  ]);
  const lastActivityValue = getFirstDefinedValue(summaryRecord, [
    'time_end',
    'lastActivity',
    'last_activity',
    'lastActivityTime',
    'activity.lastActivity',
  ]);

  const stats = {
    first_action: formatTimeValue(firstActionValue) || null,
    last_action: formatTimeValue(lastActivityValue) || null,
    lateness_seconds: durationSecondsValue(calculateLatenessValue(firstActionValue)),
    left_early_seconds: durationSecondsValue(calculateLeftEarlierValue(lastActivityValue)),
    productive_seconds: durationSecondsValue(getFirstDefinedValue(summaryRecord, [
      'productive',
      'productiveTime',
      'times.productive',
      'durations.productive',
    ])),
    unproductive_seconds: durationSecondsValue(getFirstDefinedValue(summaryRecord, [
      'distracting',
      'unproductive',
      'unproductiveTime',
      'times.unproductive',
      'durations.unproductive',
    ])),
    neutral_seconds: durationSecondsValue(getFirstDefinedValue(summaryRecord, [
      'uncategorized',
      'neutral',
      'neutralTime',
      'unknown',
      'unknownNeutral',
      'times.neutral',
      'durations.neutral',
    ])),
    total_seconds: durationSecondsValue(getFirstDefinedValue(summaryRecord, [
      'total',
      'totalTime',
      'times.total',
      'durations.total',
    ])),
  };

  const activities = [];
  DAY_REPORT_CATEGORIES.forEach(({ keys }) => {
    pickCategoryRows(dayReportPayload, keys).forEach((row) => {
      const rawCategory = String(getReportColumnValue(row, ['category']) || '').trim();

      activities.push({
        productivity: keys[0],
        name: stripHtmlTags(formatReportValue('activity', getReportColumnValue(row, ['activity', 'title', 'name', 'caption', 'application', 'app', 'domain', 'url']))),
        category: rawCategory.toLowerCase() === 'uncategorized' ? null : (rawCategory || null),
        duration_seconds: durationSecondsValue(getReportColumnValue(row, ['time', 'duration', 'spent', 'seconds'])),
      });
    });
  });

  const idleActivities = Array.isArray(idleActivitiesRows)
      ? idleActivitiesRows.map((row) => row.map((cell) => String(cell?.value ?? '')))
      : null;

  return {
    date: apiReportDate,
    stats,
    activities,
    idle_activities: idleActivities,
    offline_analysis: offlineAnalysis,
  };
}

export function buildSecondaryRows(summaryPayload, dayReportPayload, apiReportDate, reportEmployeeName = '', idleActivitiesRows = null) {
  const rows = [
    ...buildSummaryRows(mapSummaryRow(summaryPayload, apiReportDate, reportEmployeeName)),
    [{ type: 'td', value: '', isSpacerCell: true }],
    ...buildDayReportRows(dayReportPayload),
  ];

  if (idleActivitiesRows && idleActivitiesRows.length > 0) {
    const maxCols = Math.max(...idleActivitiesRows.map((row) => row.length), 1);
    rows.push([{ type: 'td', value: '', isSpacerCell: true }]);
    rows.push(Array.from({ length: maxCols }, (_, i) => ({
      type: 'th',
      value: i === 0 ? 'Офлайн активність' : '',
      isSectionTitle: true,
      categoryIndex: 3,
    })));
    idleActivitiesRows.forEach((tableRow, rowIndex) => {
      rows.push(tableRow.map((cell) => ({
        type: rowIndex === 0 ? 'th' : 'td',
        value: cell.value,
        isReportCell: true,
        isReportHeader: rowIndex === 0,
        categoryIndex: 3,
      })));
    });
  }

  return rows;
}

export function buildTaskTableRows() {
  const rows = [
    [
      { type: 'th', value: '', isTaskTableCell: true, isTaskTableHeader: true },
      { type: 'th', value: 'Назва таски', isTaskTableCell: true, isTaskTableHeader: true },
      { type: 'th', value: 'Коментар', isTaskTableCell: true, isTaskTableHeader: true },
      { type: 'th', value: 'Час', isTaskTableCell: true, isTaskTableHeader: true },
    ],
  ];

  for (let rowIndex = 0; rowIndex < TASK_TABLE_EMPTY_ROW_COUNT; rowIndex += 1) {
    rows.push(Array.from({ length: 4 }, () => ({
      type: 'td',
      value: '',
      isTaskTableCell: true,
    })));
  }

  return rows;
}

export function buildPrimaryDeltaConfig(primaryRows) {
  const firstFormulaRowNumber = 3;
  const firstPrimaryDataRowNumber = 2;
  const lastFormulaRowNumber = primaryRows.length;
  const totalRowNumber = lastFormulaRowNumber >= firstPrimaryDataRowNumber
      ? lastFormulaRowNumber + 1
      : null;

  if (lastFormulaRowNumber < firstFormulaRowNumber) {
    return {
      formulas: [],
      primaryDurationTotalFormula: totalRowNumber
          ? `=SUM(D${firstPrimaryDataRowNumber}:D${lastFormulaRowNumber})`
          : null,
      totalFormula: null,
      totalRowNumber,
    };
  }

  const formulas = primaryRows.map((_, rowIndex) => {
    if (rowIndex < firstFormulaRowNumber - 1) {
      return null;
    }

    const rowNumber = rowIndex + 1;
    return `=G${rowNumber}-H${rowNumber - 1}`;
  });

  return {
    formulas,
    primaryDurationTotalFormula: `=SUM(D${firstPrimaryDataRowNumber}:D${lastFormulaRowNumber})`,
    totalFormula: `=SUM(K${firstFormulaRowNumber}:K${lastFormulaRowNumber})`,
    totalRowNumber,
  };
}

export function mergeTablesIntoSheet(primaryRows, secondaryRows, secondaryStartColumnIndex = 10, floatingBlocks = []) {
  const floatingBlockRowCounts = floatingBlocks.map(({ startRowIndex, rows }) => startRowIndex + rows.length);
  const totalRows = Math.max(primaryRows.length, secondaryRows.length, ...floatingBlockRowCounts);
  const mergedRows = [];

  for (let rowIndex = 0; rowIndex < totalRows; rowIndex += 1) {
    const primaryRow = primaryRows[rowIndex] || [];
    const secondaryRow = secondaryRows[rowIndex] || [];
    const row = [];

    primaryRow.forEach((cell) => {
      row.push(cell);
      for (let repeat = 1; repeat < (cell.colspan || 1); repeat += 1) {
        row.push({ type: 'td', value: '' });
      }
    });

    while (row.length < secondaryStartColumnIndex) {
      row.push({ type: 'td', value: '' });
    }

    secondaryRow.forEach((cell) => {
      row.push(cell);
      for (let repeat = 1; repeat < (cell.colspan || 1); repeat += 1) {
        row.push({ type: 'td', value: '' });
      }
    });

    floatingBlocks.forEach(({ startColumnIndex, startRowIndex, rows }) => {
      if (rowIndex < startRowIndex || rowIndex >= startRowIndex + rows.length) {
        return;
      }

      const floatingRow = rows[rowIndex - startRowIndex] || [];
      while (row.length < startColumnIndex) {
        row.push({ type: 'td', value: '' });
      }

      floatingRow.forEach((cell) => {
        row.push(cell);
        for (let repeat = 1; repeat < (cell.colspan || 1); repeat += 1) {
          row.push({ type: 'td', value: '' });
        }
      });
    });

    mergedRows.push(row);
  }

  return mergedRows;
}

export function buildCombinedExcelHtml(sheetRows) {
  const sheetHtmlRows = sheetRows.map((row) => {
    const cellsHtml = row.map((cell, cellIndex) => {
      const tagName = cell.type === 'th' ? 'th' : 'td';
      const attributes = [];
      const styles = [];
      const cellValue = cell.html && cell.column === 'Працівник'
          ? cell.html
          : escapeHtml(cell.value ?? '');

      if (cell.colspan && cell.colspan > 1) {
        attributes.push(`colspan="${cell.colspan}"`);
      }

      if (cell.rowspan && cell.rowspan > 1) {
        attributes.push(`rowspan="${cell.rowspan}"`);
      }

      if (cell.isSummaryCell || cell.isPrimaryDeltaCell) {
        styles.push('border:1px solid #d9d9d9');
      }

      if (cell.isTaskTableCell) {
        styles.push('border:1px solid #000000');
      }

      if (cell.isTaskTableHeader) {
        styles.push('background:#ffff00', 'font-weight:400', 'text-align:left', 'color:#000000');
      } else if (cell.isSectionTitle) {
        styles.push('background:#fff59d', 'font-weight:700', 'text-align:left');
      } else if (cell.isReportHeader) {
        styles.push('background:#eef2ff', 'font-weight:700');
      } else if (cell.isReportTotal) {
        styles.push('background:#f8fafc', 'font-weight:700');
      } else if (cell.isSpacerCell) {
        styles.push('background:#ffffff', 'border:none', 'padding:8px 12px');
      }

      if (cell.isSummaryCell && cell.column === 'Загальний час' && tagName === 'td') {
        styles.push('background:#fff59d', 'font-weight:700');
      }

      if (cell.column === 'Запізнення' || cell.column === 'Непродуктивний час') {
        styles.push('color:#d93025');
      } else if (cell.column === 'Продуктивно') {
        styles.push('color:#2e7d32');
      } else if (cell.column === 'Загальний час') {
        styles.push('color:#1a73e8');
      }

      if (cell.isDurationCell) {
        styles.push('mso-number-format:"[h]\\:mm\\:ss"', 'text-align:center');
      }

      if (cell.isPrimaryDeltaTotal) {
        styles.push('font-weight:700');
      }

      if (styles.length > 0) {
        attributes.push(`style="${styles.join(';')}"`);
      }

      return `<${tagName}${attributes.length ? ` ${attributes.join(' ')}` : ''}>${cellValue}</${tagName}>`;
    }).join('');

    return `<tr>${cellsHtml}</tr>`;
  }).join('\n');

  return `<!DOCTYPE html>
<html>
<head>
  <meta charset="utf-8" />
  <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
  <style>
    body { font-family: Arial, sans-serif; margin: 0; padding: 12px; }
    table { border-collapse: collapse; }
    th, td {
      border: 1px solid #d9d9d9;
      padding: 14px 12px;
      text-align: center;
      vertical-align: middle;
      font-size: 11px;
      line-height: 1.4;
      color: #334155;
    }
    th {
      background: #f3f4f6;
      font-weight: 400;
      color: #1f2937;
    }
    td { background: #ffffff; }
  </style>
</head>
<body>
  <table>
    ${sheetHtmlRows}
  </table>
</body>
</html>`;
}
