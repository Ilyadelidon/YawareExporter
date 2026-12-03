// Збірка підсумкового Excel: xlsx через Python-скрипт або старий HTML-формат.
import fs from 'node:fs/promises';
import path from 'node:path';
import {
  SUMMARY_START_COLUMN_INDEX,
  TASK_TABLE_START_COLUMN_INDEX,
  TASK_TABLE_START_ROW_INDEX,
  pythonScriptsRoot,
  TRELLO_TASKS,
  execFileAsync,
  pythonPath,
} from './config.mjs';
import { reportWarning } from './console.mjs';
import {
  extractWorksheetTableRows,
  buildSecondaryRows,
  buildTaskTableRows,
  buildPrimaryDeltaConfig,
  mergeTablesIntoSheet,
  getPrimaryCellValue,
  buildCombinedExcelHtml,
} from './report-data.mjs';

// Час дня, не покритий жодною таскою (секунди), як його порахував Python при
// збірці Excel. null — розподіл не рахувався: тасок немає, або звіт зібрано
// зі старого HTML-формату, де колонки розподілу взагалі немає.
let outsideTasksSeconds = null;
// Розбір офлайн-активностей (таблиця, зведення, розподіл, звірка) — як у файлі,
// для сайту. null — Python його не порахував (немає офлайну або старий формат).
let offlineAnalysis = null;

async function saveCombinedHtmlExcel(summaryPayload, dayReportPayload, downloadedFilePath, outputDirectory, apiReportDate, reportEmployeeName = '', idleActivitiesRows = null) {
  const downloadedFileBuffer = await fs.readFile(downloadedFilePath);
  const downloadedFileContentUtf8 = downloadedFileBuffer.toString('utf8');
  const downloadedFileContentLatin1 = downloadedFileBuffer.toString('latin1');
  const downloadedFileContent = downloadedFileContentUtf8.includes('<table')
      ? downloadedFileContentUtf8
      : downloadedFileContentLatin1;
  const primaryRows = extractWorksheetTableRows(downloadedFileContent);
  if (primaryRows.length === 0) {
    throw emptyDayError();
  }

  const secondaryRows = buildSecondaryRows(summaryPayload, dayReportPayload, apiReportDate, reportEmployeeName, idleActivitiesRows);
  const taskTableRows = buildTaskTableRows();
  const primaryDeltaConfig = buildPrimaryDeltaConfig(primaryRows);
  const combinedRows = mergeTablesIntoSheet(primaryRows, secondaryRows, SUMMARY_START_COLUMN_INDEX, [
    {
      startColumnIndex: TASK_TABLE_START_COLUMN_INDEX,
      startRowIndex: TASK_TABLE_START_ROW_INDEX,
      rows: taskTableRows,
    },
  ]);

  const primaryEmployeeName = getPrimaryCellValue(primaryRows, 2, 4);
  if (primaryEmployeeName && combinedRows[1]?.[SUMMARY_START_COLUMN_INDEX + 1]) {
    combinedRows[1][SUMMARY_START_COLUMN_INDEX + 1] = {
      ...combinedRows[1][SUMMARY_START_COLUMN_INDEX + 1],
      value: primaryEmployeeName,
      html: '',
    };
  }

  for (let rowIndex = 1; rowIndex < primaryRows.length; rowIndex += 1) {
    if (!combinedRows[rowIndex]?.[3]) {
      continue;
    }

    combinedRows[rowIndex][3] = {
      ...combinedRows[rowIndex][3],
      isDurationCell: true,
    };
  }

  primaryDeltaConfig.formulas.forEach((formula, rowIndex) => {
    if (!formula) {
      return;
    }

    while (combinedRows[rowIndex].length < 11) {
      combinedRows[rowIndex].push({ type: 'td', value: '' });
    }

    combinedRows[rowIndex][10] = {
      type: 'td',
      value: formula,
      isDurationCell: true,
      isPrimaryDeltaCell: true,
    };
  });

  if (primaryDeltaConfig.totalFormula && primaryDeltaConfig.totalRowNumber) {
    const totalRowIndex = primaryDeltaConfig.totalRowNumber - 1;
    while (combinedRows.length <= totalRowIndex) {
      combinedRows.push([]);
    }

    while (combinedRows[totalRowIndex].length < 4) {
      combinedRows[totalRowIndex].push({ type: 'td', value: '' });
    }

    combinedRows[totalRowIndex][3] = {
      type: 'td',
      value: primaryDeltaConfig.primaryDurationTotalFormula,
      isDurationCell: true,
    };

    while (combinedRows[totalRowIndex].length < 11) {
      combinedRows[totalRowIndex].push({ type: 'td', value: '' });
    }

    combinedRows[totalRowIndex][10] = {
      type: 'td',
      value: primaryDeltaConfig.totalFormula,
      isDurationCell: true,
      isPrimaryDeltaCell: true,
      isPrimaryDeltaTotal: true,
    };
  }

  if (!primaryDeltaConfig.totalFormula && primaryDeltaConfig.primaryDurationTotalFormula && primaryDeltaConfig.totalRowNumber) {
    const totalRowIndex = primaryDeltaConfig.totalRowNumber - 1;
    while (combinedRows.length <= totalRowIndex) {
      combinedRows.push([]);
    }

    while (combinedRows[totalRowIndex].length < 4) {
      combinedRows[totalRowIndex].push({ type: 'td', value: '' });
    }

    combinedRows[totalRowIndex][3] = {
      type: 'td',
      value: primaryDeltaConfig.primaryDurationTotalFormula,
      isDurationCell: true,
    };
  }

  const excelHtml = buildCombinedExcelHtml(combinedRows);

  const combinedExcelPath = path.join(outputDirectory, `yaware-report-${apiReportDate}.xls`);
  await fs.writeFile(combinedExcelPath, excelHtml, 'utf8');

  return combinedExcelPath;
}

async function saveCombinedXlsx(summaryPayload, dayReportPayload, downloadedFilePath, outputDirectory, apiReportDate, reportEmployeeName = '', idleActivitiesRows = null, activityTimeline = null) {
  const secondaryRows = buildSecondaryRows(summaryPayload, dayReportPayload, apiReportDate, reportEmployeeName, idleActivitiesRows);
  const combinedExcelPath = path.join(outputDirectory, `yaware-report-${apiReportDate}.xlsx`);
  const pythonScriptPath = path.join(pythonScriptsRoot, 'combine_xlsx.py');
  // Хронологія завелика для змінної середовища, тому передаємо її файлом.
  const activityTimelinePath = path.join(outputDirectory, `.yaware-timeline-${Date.now()}.json`);
  await fs.writeFile(activityTimelinePath, JSON.stringify(activityTimeline), 'utf8');

  let pythonOutput = '';
  try {
    pythonOutput = await runCombinePythonScript(pythonScriptPath, combinedExcelPath, downloadedFilePath, secondaryRows, apiReportDate, activityTimelinePath);
  } finally {
    await fs.rm(activityTimelinePath, { force: true }).catch(() => null);
  }

  if (String(pythonOutput).includes('ACTIVITY_TIMELINE_MISMATCH')) {
    reportWarning('точний час дій з API не збігся зі звітом, паузи пораховано без секунд, «Пропущене» не заповнено.');
  }

  return combinedExcelPath;
}

async function runCombinePythonScript(pythonScriptPath, combinedExcelPath, downloadedFilePath, secondaryRows, apiReportDate, activityTimelinePath) {
  const coveragePath = path.join(path.dirname(combinedExcelPath), `.yaware-coverage-${Date.now()}.json`);
  // Таски — файлом з тієї ж причини, що й хронологія: у змінну середовища
  // великий список не влазить.
  const tasksPath = path.join(path.dirname(combinedExcelPath), `.yaware-tasks-${Date.now()}.json`);
  await fs.writeFile(tasksPath, JSON.stringify(TRELLO_TASKS.map((task) => ({
    name: String(task.name ?? ''),
    comment: String(task.comment ?? ''),
    start: String(task.start ?? ''),
    due: String(task.due ?? ''),
  }))), 'utf8');

  // Python-скрипту не потрібні ні пароль Yaware, ні сирий список тасок.
  const { YAWARE_PASSWORD: _password, YAWARE_TRELLO_TASKS: _rawTasks, ...inheritedEnv } = process.env;

  try {
    const { stdout } = await execFileAsync(pythonPath, [pythonScriptPath], {
      env: {
        ...inheritedEnv,
        TASK_COVERAGE_PATH: coveragePath,
        ACTIVITY_TIMELINE_PATH: activityTimelinePath,
        REPORT_PERIOD: apiReportDate,
        OUTPUT_XLSX_PATH: combinedExcelPath,
        SOURCE_XLSX_PATH: downloadedFilePath,
        SECONDARY_ROWS_JSON: JSON.stringify(secondaryRows.map((row) => row.map((cell) => ({
          value: cell.value ?? '',
          isSectionTitle: Boolean(cell.isSectionTitle),
          // Порожній відступ між таблицями — без рамки.
          isSpacerCell: Boolean(cell.isSpacerCell),
        })))),
        TASK_TABLE_ROWS_JSON: JSON.stringify(buildTaskTableRows().map((row) => row.map((cell) => ({
          value: cell.value ?? '',
          isTaskTableHeader: Boolean(cell.isTaskTableHeader),
        })))),
        SUMMARY_START_COLUMN_INDEX: String(SUMMARY_START_COLUMN_INDEX),
        TASK_TABLE_START_COLUMN_INDEX: String(TASK_TABLE_START_COLUMN_INDEX),
        TASK_TABLE_START_ROW_INDEX: String(TASK_TABLE_START_ROW_INDEX),
        TRELLO_TASKS_PATH: tasksPath,
        REPORT_DATE_ISO: apiReportDate,
      },
      maxBuffer: 10 * 1024 * 1024,
    });

    ({ outsideSeconds: outsideTasksSeconds, offline: offlineAnalysis } = await readTaskCoverage(coveragePath));
    return stdout;
  } finally {
    await fs.rm(coveragePath, { force: true }).catch(() => null);
    await fs.rm(tasksPath, { force: true }).catch(() => null);
  }
}

/**
 * Час поза тасками і розбір офлайну з файлу, який залишив Python. -1 у файлі
 * і будь-яка проблема з читанням дають null: краще віддати звіт, ніж
 * заблокувати його через збій власного ж обміну даними.
 */
async function readTaskCoverage(coveragePath) {
  try {
    const parsed = JSON.parse(await fs.readFile(coveragePath, 'utf8'));
    const seconds = Number(parsed?.outside_seconds);
    const offline = parsed?.offline;

    return {
      outsideSeconds: Number.isFinite(seconds) && seconds >= 0 ? seconds : null,
      offline: offline && typeof offline === 'object' && Array.isArray(offline.rows) ? offline : null,
    };
  } catch {
    return { outsideSeconds: null, offline: null };
  }
}

/** Що Python порахував при останній збірці xlsx: час поза тасками і розбір офлайну. */
export function taskCoverage() {
  return { outsideSeconds: outsideTasksSeconds, offline: offlineAnalysis };
}

const EMPTY_DAY_MESSAGE = 'За обрану дату в Yaware немає даних активності, тому звіт не сформовано. Оберіть інший день.';

// Порожній день — остаточна відповідь Yaware, а не збій: повтор не допоможе.
function emptyDayError() {
  const error = new Error(EMPTY_DAY_MESSAGE);
  error.code = 'EMPTY_DAY';
  return error;
}

export async function saveCombinedExcel(summaryPayload, dayReportPayload, downloadedFilePath, outputDirectory, apiReportDate, reportEmployeeName = '', idleActivitiesRows = null, activityTimeline = null) {
  // Формат — за вмістом, а не за іменем: без локалі (LANG) Chromium не розбирає
  // ім'я з Content-Disposition і зберігає файл як «download» без розширення,
  // і справжній xlsx ішов би в HTML-гілку як «порожній день».
  const fileHeader = await fs.readFile(downloadedFilePath);
  const isZipArchive = fileHeader.length >= 4 && fileHeader[0] === 0x50 && fileHeader[1] === 0x4b;

  if (isZipArchive) {
    return saveCombinedXlsx(summaryPayload, dayReportPayload, downloadedFilePath, outputDirectory, apiReportDate, reportEmployeeName, idleActivitiesRows, activityTimeline);
  }

  // У день без активності Yaware віддає файл з розширенням .xlsx, який насправді
  // не є zip-архівом — Python-скрипт падав би на zipfile.BadZipFile.
  if (path.extname(downloadedFilePath).toLowerCase() === '.xlsx') {
    throw emptyDayError();
  }

  return saveCombinedHtmlExcel(summaryPayload, dayReportPayload, downloadedFilePath, outputDirectory, apiReportDate, reportEmployeeName, idleActivitiesRows);
}
