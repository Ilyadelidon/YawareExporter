<script setup>
// Офлайн-активність дня — той самий розбір, що в xlsx-звіті: детальна таблиця
// (разом із «Пропущено» — проміжками без жодних подій), зведення по
// активностях, розподіл за тривалістю і звірка часу. Для днів, сформованих до
// появи розбору, лишається сирий знімок таблиці Yaware.
import { computed, ref, watch } from 'vue';
import Message from 'primevue/message';
import client from '../api/client';

const props = defineProps({
  employeeId: { type: Number, required: true },
  date: { type: String, required: true },
  version: { type: String, default: '' },
});

const MISSED = 'Пропущено';
const CANCELLED_NOTE = 'Особисте, Перерва, Відсутність світла, Інше без пояснення і Пропущено';

const loading = ref(true);
const errorMessage = ref('');
const analysis = ref(null);
const rawIdle = ref(null);

// Завжди Г:ХХ:СС, як у файлі: скорочене «0:35» поруч із «0:12:30» читалось би
// як секунди. Нуль у звірці — значуще число, а не «немає даних».
const clock = (seconds) => {
  if (seconds === null || seconds === undefined) return '—';
  const value = Math.max(0, Math.round(seconds));
  const pad = (n) => String(n).padStart(2, '0');
  return `${Math.floor(value / 3600)}:${pad(Math.floor((value % 3600) / 60))}:${pad(value % 60)}`;
};

const rows = computed(() => analysis.value?.rows || []);

const headNote = computed(() => {
  const overall = analysis.value?.overall;
  if (!overall?.count) return '';
  return `${overall.count} · ${clock(overall.total_seconds)}`;
});

// Звірка як у файлі: «Час офлайн зі звіту» має дорівнювати різниці активності
// й часу за комп'ютером, а детальна таблиця — «Часу офлайн зі звіту».
const reconciliation = computed(() => {
  const r = analysis.value?.reconciliation;
  if (!r) return null;
  const mismatch = (a, b) => (a == null || b == null ? null : Math.abs(a - b) || null);
  return [
    { label: "Час за комп'ютером", value: r.computer_seconds },
    { label: 'Загальна активність', value: r.activity_seconds },
    { label: 'Час на завдання', value: r.task_seconds },
    { label: 'Різниця', value: r.difference_seconds, strong: true },
    { label: 'Час офлайн зі звіту', value: r.pause_seconds, strong: true, delta: mismatch(r.pause_seconds, r.difference_seconds) },
    { label: 'Час офлайн з детальної таблиці', value: r.detail_seconds, strong: true, delta: mismatch(r.detail_seconds, r.pause_seconds) },
    { label: 'Пропущене (без жодних подій)', value: r.missed_seconds },
    { label: 'Неточність Yaware', value: r.inaccuracy_seconds },
  ].filter((item) => item.value !== null && item.value !== undefined);
});

// Сирий знімок Yaware: перший рядок — заголовки, порожні колонки прибираємо.
const rawTable = computed(() => {
  const table = rawIdle.value;
  if (!Array.isArray(table) || table.length < 2) return null;
  const width = Math.max(...table.map((row) => row.length));
  const used = Array.from({ length: width }, (_, i) => i)
    .filter((i) => table.some((row) => String(row[i] ?? '').trim() !== ''));
  const pick = (row) => used.map((i) => String(row[i] ?? ''));
  return { header: pick(table[0]), rows: table.slice(1).map(pick) };
});

async function load() {
  loading.value = true;
  errorMessage.value = '';
  try {
    const { data } = await client.get('/stats/offline', {
      params: { employee_id: props.employeeId, date: props.date },
    });
    analysis.value = data.data?.analysis || null;
    rawIdle.value = data.data?.idle_activities || null;
  } catch (error) {
    analysis.value = null;
    rawIdle.value = null;
    errorMessage.value = error.response?.data?.message || 'Не вдалося завантажити офлайн-активність.';
  } finally {
    loading.value = false;
  }
}

watch(() => [props.employeeId, props.date, props.version], load, { immediate: true });
</script>

<template>
  <section v-if="loading || errorMessage || analysis || rawTable" class="offline-section">
    <div class="section-head">
      <h2>Офлайн активність</h2>
      <span v-if="headNote" class="section-note">{{ headNote }}</span>
    </div>

    <div v-if="loading" class="skeleton offline-skeleton"></div>

    <Message v-else-if="errorMessage" severity="warn" :closable="false">
      {{ errorMessage }}
    </Message>

    <template v-else-if="analysis">
      <div class="panel scroll-panel">
        <table class="plain-table">
          <thead>
            <tr>
              <th>Початок</th>
              <th>Кінець</th>
              <th>Активність</th>
              <th>Коментар</th>
              <th class="num">Тривалість</th>
              <th class="num">Діапазон</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in rows" :key="i" :class="{ 'is-missed': row.name === MISSED }">
              <td class="mono">{{ row.start || '—' }}</td>
              <td class="mono">{{ row.end || '—' }}</td>
              <td>{{ row.name || '—' }}</td>
              <td class="comment">{{ row.comment || '' }}</td>
              <td class="num mono strong">{{ clock(row.duration_seconds) }}</td>
              <td class="num">{{ row.bucket || '' }}</td>
            </tr>
          </tbody>
          <tfoot>
            <tr>
              <td colspan="4">Разом</td>
              <td class="num mono strong">{{ clock(analysis.overall.total_seconds) }}</td>
              <td></td>
            </tr>
          </tfoot>
        </table>
      </div>

      <div class="offline-grid" :class="{ 'no-recon': !reconciliation }">
        <div class="panel scroll-panel summary-panel">
          <h3>Зведення по активностях</h3>
          <table class="plain-table">
            <thead>
              <tr>
                <th>Активність</th>
                <th>Коментарі</th>
                <th class="num">Разів</th>
                <th class="num">Разом</th>
                <th class="num">Середнє</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="group in analysis.groups" :key="group.name">
                <td>{{ group.name }}</td>
                <td class="comment">{{ group.comments.join(', ') }}</td>
                <td class="num mono">{{ group.count }}</td>
                <td class="num mono strong">{{ clock(group.total_seconds) }}</td>
                <td class="num mono">{{ clock(group.average_seconds) }}</td>
              </tr>
            </tbody>
            <tfoot>
              <tr>
                <td colspan="2">Загалом</td>
                <td class="num mono">{{ analysis.overall.count }}</td>
                <td class="num mono strong">{{ clock(analysis.overall.total_seconds) }}</td>
                <td></td>
              </tr>
              <tr>
                <td colspan="2">Відміна <span class="hint">({{ CANCELLED_NOTE }})</span></td>
                <td class="num mono">{{ analysis.cancelled.count }}</td>
                <td class="num mono strong">{{ clock(analysis.cancelled.total_seconds) }}</td>
                <td></td>
              </tr>
            </tfoot>
          </table>
        </div>

        <div class="panel scroll-panel">
          <h3>За тривалістю <span class="hint">без «Пропущено»</span></h3>
          <table class="plain-table">
            <thead>
              <tr>
                <th></th>
                <th>Межі</th>
                <th class="num">Разів</th>
                <th class="num">Разом</th>
                <th class="num">Середнє</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="bucket in analysis.distribution" :key="bucket.label">
                <td class="strong">{{ bucket.label }}</td>
                <td class="mono muted">{{ bucket.range }}</td>
                <td class="num mono">{{ bucket.count }}</td>
                <td class="num mono strong">{{ clock(bucket.total_seconds) }}</td>
                <td class="num mono">{{ bucket.count ? clock(bucket.average_seconds) : '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="reconciliation" class="panel">
          <h3>Звірка</h3>
          <dl class="recon">
            <template v-for="item in reconciliation" :key="item.label">
              <dt :class="{ strong: item.strong }">{{ item.label }}</dt>
              <dd :class="{ strong: item.strong }">
                <span class="mono">{{ clock(item.value) }}</span>
                <span v-if="item.delta" class="delta mono" title="Розбіжність із рядком вище">±{{ clock(item.delta) }}</span>
              </dd>
            </template>
          </dl>
        </div>
      </div>
    </template>

    <div v-else-if="rawTable" class="panel scroll-panel">
      <table class="plain-table">
        <thead>
          <tr>
            <th v-for="(cell, i) in rawTable.header" :key="i">{{ cell }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, r) in rawTable.rows" :key="r">
            <td v-for="(cell, i) in row" :key="i">{{ cell }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style scoped>
.offline-section {
  margin-top: 18px;
  animation: fadeUp 0.35s ease both;
}

.section-head {
  display: flex;
  align-items: baseline;
  gap: 10px;
  margin-bottom: 10px;
}

.section-head h2 {
  margin: 0;
  font-size: 14.5px;
  font-weight: 700;
  color: var(--ink);
}

.section-note {
  font-size: 12px;
  color: var(--muted);
  font-weight: 500;
  font-variant-numeric: tabular-nums;
}

.offline-skeleton {
  height: 180px;
}

/* Ширину рахуємо від самої секції, а не вікна: поруч може бути бічне меню */
.offline-section {
  container-type: inline-size;
}

/* Три блоки в один ряд — однакової висоти, без порожнечі під коротшим */
.offline-grid {
  display: grid;
  grid-template-columns: minmax(0, 1.5fr) minmax(0, 1.25fr) minmax(0, 1fr);
  gap: 14px;
  margin-top: 14px;
  align-items: stretch;
}

.offline-grid.no-recon {
  grid-template-columns: minmax(0, 3fr) minmax(0, 2fr);
}

.offline-grid > .panel {
  min-width: 0;
}

/* У вузьких колонках — щільніші клітинки, щоб таблиці не скролились */
.offline-grid .plain-table th,
.offline-grid .plain-table td {
  padding-left: 8px;
  padding-right: 8px;
}

.offline-grid .plain-table th:first-child,
.offline-grid .plain-table td:first-child {
  padding-left: 12px;
}

.offline-grid .plain-table th:last-child,
.offline-grid .plain-table td:last-child {
  padding-right: 12px;
}

.offline-grid .scroll-panel .plain-table {
  min-width: 320px;
}

/* Середня ширина: зведення на всю ширину, під ним два менші блоки поруч */
@container (max-width: 1040px) {
  .offline-grid,
  .offline-grid.no-recon {
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  }

  .offline-grid .summary-panel {
    grid-column: 1 / -1;
  }
}

@container (max-width: 640px) {
  .offline-grid,
  .offline-grid.no-recon {
    grid-template-columns: minmax(0, 1fr);
  }
}

.panel h3 {
  margin: 0;
  padding: 12px 12px 4px;
  font-size: 13px;
  font-weight: 700;
  color: var(--ink);
}

.scroll-panel {
  overflow-x: auto;
}

.plain-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.plain-table th {
  text-align: left;
  font-size: 11.5px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.04em;
  color: var(--muted);
  padding: 8px 12px;
  border-bottom: 1px solid var(--line);
  white-space: nowrap;
}

.plain-table td {
  padding: 7px 12px;
  border-bottom: 1px solid var(--line);
  color: var(--text-dim);
  vertical-align: top;
}

.plain-table tbody tr:last-child td {
  border-bottom: none;
}

.plain-table tfoot td {
  border-top: 1px solid var(--line);
  border-bottom: none;
  font-weight: 700;
  color: var(--ink);
}

.plain-table tfoot tr + tr td {
  border-top: none;
}

.num {
  text-align: right;
  white-space: nowrap;
}

.plain-table th.num {
  text-align: right;
}

.mono {
  font-variant-numeric: tabular-nums;
}

.strong {
  font-weight: 600;
  color: var(--ink);
}

.muted,
.hint {
  color: var(--muted);
  font-weight: 500;
}

.hint {
  font-size: 11.5px;
}

.comment {
  overflow-wrap: break-word;
}

/* На вузькому екрані таблиця скролиться в межах панелі, а не рве слова */
.scroll-panel .plain-table {
  min-width: 480px;
}

.mono {
  white-space: nowrap;
}

/* «Пропущено» — проміжок без жодних подій Yaware, не внесена працівником активність */
.is-missed td {
  background: #fbf3e4;
}

.recon {
  display: grid;
  grid-template-columns: 1fr auto;
  margin: 0;
  padding: 6px 12px 12px;
  font-size: 13px;
}

.recon dt,
.recon dd {
  margin: 0;
  padding: 6px 0;
  border-bottom: 1px solid var(--line);
  color: var(--text-dim);
}

.recon dd {
  text-align: right;
  white-space: nowrap;
}

.recon dt:nth-last-of-type(1),
.recon dd:last-of-type {
  border-bottom: none;
}

.delta {
  margin-left: 8px;
  color: #c0392b;
  font-weight: 700;
}
</style>
