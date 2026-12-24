# Збирає підсумковий xlsx-звіт: вивантаження Yaware + зведення, таски, офлайн-активності.
# Запускається воркером export-yaware-xls.mjs; параметри — через змінні середовища.
import copy
import json
import os
import posixpath
import tempfile
import xml.etree.ElementTree as ET
import zipfile

MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
PKG_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships'
XML_NS = 'http://www.w3.org/XML/1998/namespace'
ET.register_namespace('', MAIN_NS)
ET.register_namespace('r', REL_NS)

secondary_rows = json.loads(os.environ['SECONDARY_ROWS_JSON'])
task_table_rows = json.loads(os.environ['TASK_TABLE_ROWS_JSON'])
source_path = os.environ['SOURCE_XLSX_PATH']
output_path = os.environ['OUTPUT_XLSX_PATH']
start_column_index = int(os.environ['SUMMARY_START_COLUMN_INDEX'])
task_table_start_column_index = int(os.environ['TASK_TABLE_START_COLUMN_INDEX'])
task_table_start_row_index = int(os.environ['TASK_TABLE_START_ROW_INDEX'])
trello_tasks_path = os.environ.get('TRELLO_TASKS_PATH') or ''
if trello_tasks_path:
    with open(trello_tasks_path, 'r', encoding='utf-8') as trello_tasks_file:
        trello_tasks = json.load(trello_tasks_file)
else:
    trello_tasks = json.loads(os.environ.get('TRELLO_TASKS_JSON') or '[]')
report_date_iso = os.environ.get('REPORT_DATE_ISO', '')
# Хвіст активності після due, який ще зараховується тасці: due рідко ставлять посекундно.
task_due_grace = int(os.environ.get('TASK_DUE_GRACE_MINUTES') or '15') / 1440.0
# Короткий залишок поза тасками (перемикання, пауза між тасками) не вартий окремого
# рядка — його дописуємо до попередньої таски. Більший лишається «Поза тасками».
task_outside_merge = int(os.environ.get('TASK_OUTSIDE_MERGE_MINUTES') or '15') / 1440.0
# Скільки часу дня не належить жодній тасці — за цим числом бекенд вирішує,
# чи віддавати звіт працівнику. -1 означає, що розподіл не рахувався взагалі
# (тасок немає або в дні немає рядків активності), і це не те саме, що 0.
task_coverage_path = os.environ.get('TASK_COVERAGE_PATH') or ''
outside_seconds_total = -1
# Розбір офлайн-активностей для сайту — те саме, що таблиця «Офлайн активність»
# і зведення під нею у файлі. Іде тим самим файлом, що й outside_seconds.
offline_analysis = None

def column_letter(index):
    index += 1
    result = ''
    while index:
        index, remainder = divmod(index - 1, 26)
        result = chr(65 + remainder) + result
    return result

def split_cell_reference(reference):
    letters = ''.join(ch for ch in reference if ch.isalpha()) or 'A'
    digits = ''.join(ch for ch in reference if ch.isdigit()) or '1'
    return letters, int(digits)

def column_index(column_name):
    value = 0
    for char in column_name:
        value = value * 26 + (ord(char.upper()) - 64)
    return value - 1

# Ширина колонки за замовчуванням у Excel — 8.43 символи.
DEFAULT_COLUMN_WIDTH = 8.43

def get_column_width(worksheet_root, target_column_index):
    column_number = target_column_index + 1
    cols = worksheet_root.find(f'{{{MAIN_NS}}}cols')
    if cols is not None:
        for col in cols.findall(f'{{{MAIN_NS}}}col'):
            minimum = int(col.attrib.get('min', '1'))
            maximum = int(col.attrib.get('max', minimum))
            if minimum <= column_number <= maximum and col.attrib.get('width'):
                return float(col.attrib['width'])
    sheet_format = worksheet_root.find(f'{{{MAIN_NS}}}sheetFormatPr')
    if sheet_format is not None and sheet_format.attrib.get('defaultColWidth'):
        return float(sheet_format.attrib['defaultColWidth'])
    return DEFAULT_COLUMN_WIDTH

def set_column_width(worksheet_root, target_column_index, width):
    column_number = target_column_index + 1
    cols = worksheet_root.find(f'{{{MAIN_NS}}}cols')
    if cols is None:
        # <cols> за схемою стоїть між sheetFormatPr і sheetData.
        cols = ET.Element(f'{{{MAIN_NS}}}cols')
        sheet_data_element = worksheet_root.find(f'{{{MAIN_NS}}}sheetData')
        worksheet_root.insert(list(worksheet_root).index(sheet_data_element), cols)

    target_col = None
    for col in list(cols.findall(f'{{{MAIN_NS}}}col')):
        minimum = int(col.attrib.get('min', '1'))
        maximum = int(col.attrib.get('max', minimum))
        if not minimum <= column_number <= maximum:
            continue
        if minimum == maximum:
            target_col = col
            break
        # Діапазон, що накриває нашу колонку, розрізаємо — сусіди лишаються як були.
        template = dict(col.attrib)
        cols.remove(col)
        if minimum < column_number:
            left = ET.SubElement(cols, f'{{{MAIN_NS}}}col', dict(template))
            left.attrib['min'] = str(minimum)
            left.attrib['max'] = str(column_number - 1)
        target_col = ET.SubElement(cols, f'{{{MAIN_NS}}}col', dict(template))
        target_col.attrib['min'] = str(column_number)
        target_col.attrib['max'] = str(column_number)
        if column_number < maximum:
            right = ET.SubElement(cols, f'{{{MAIN_NS}}}col', dict(template))
            right.attrib['min'] = str(column_number + 1)
            right.attrib['max'] = str(maximum)
        break

    if target_col is None:
        target_col = ET.SubElement(cols, f'{{{MAIN_NS}}}col', {'min': str(column_number), 'max': str(column_number)})

    target_col.attrib['width'] = f'{width:.2f}'
    target_col.attrib['customWidth'] = '1'

    ordered = sorted(cols.findall(f'{{{MAIN_NS}}}col'), key=lambda item: int(item.attrib.get('min', '1')))
    for col in ordered:
        cols.remove(col)
    for col in ordered:
        cols.append(col)

def cell_sort_key(cell):
    column_name, row_number = split_cell_reference(cell.attrib.get('r', 'A1'))
    return (row_number, column_index(column_name))

# Індекс рядків аркуша за номером: ensure_row викликається тисячі разів, і
# лінійний пошук по всіх рядках щоразу забирав половину часу скрипта. Рядки
# додаються лише через ensure_row, тож індекс не застаріває.
row_index_by_sheet = {}

def ensure_row(sheet_data, row_number):
    row_tag = f'{{{MAIN_NS}}}row'
    row_index = row_index_by_sheet.get(id(sheet_data))
    if row_index is None:
        row_index = {int(row.attrib.get('r', '0')): row for row in sheet_data.findall(row_tag)}
        row_index_by_sheet[id(sheet_data)] = row_index

    existing_row = row_index.get(row_number)
    if existing_row is not None:
        return existing_row

    new_row = ET.Element(row_tag, {'r': str(row_number)})
    next_row_numbers = [number for number in row_index if number > row_number]
    if next_row_numbers:
        sheet_data.insert(list(sheet_data).index(row_index[min(next_row_numbers)]), new_row)
    else:
        sheet_data.append(new_row)
    row_index[row_number] = new_row
    return new_row

def remove_existing_cell(row_element, cell_reference):
    cell_tag = f'{{{MAIN_NS}}}c'
    for existing_cell in list(row_element.findall(cell_tag)):
        if existing_cell.attrib.get('r') == cell_reference:
            row_element.remove(existing_cell)

def place_cell(row_element, cell):
    """Ставить клітинку на місце однойменної, зберігаючи порядок колонок —
    без пересортування всього рядка після кожної вставки."""
    remove_existing_cell(row_element, cell.attrib['r'])
    new_key = cell_sort_key(cell)
    for index, existing_cell in enumerate(row_element):
        if cell_sort_key(existing_cell) > new_key:
            row_element.insert(index, cell)
            return
    row_element.append(cell)

def find_cell(row_element, cell_reference):
    cell_tag = f'{{{MAIN_NS}}}c'
    for existing_cell in row_element.findall(cell_tag):
        if existing_cell.attrib.get('r') == cell_reference:
            return existing_cell
    return None

def get_cell_style_id(row_element, cell_reference):
    cell = find_cell(row_element, cell_reference)
    if cell is None:
        return None
    return cell.attrib.get('s')

def load_shared_strings(temp_directory):
    shared_strings_path = os.path.join(temp_directory, 'xl', 'sharedStrings.xml')
    if not os.path.exists(shared_strings_path):
        return []

    shared_strings_tree = ET.parse(shared_strings_path)
    shared_strings_root = shared_strings_tree.getroot()
    values = []
    for item in shared_strings_root.findall(f'{{{MAIN_NS}}}si'):
        text_parts = []
        direct_text = item.find(f'{{{MAIN_NS}}}t')
        if direct_text is not None and direct_text.text is not None:
            text_parts.append(direct_text.text)
        for run_text in item.findall(f'.//{{{MAIN_NS}}}r/{{{MAIN_NS}}}t'):
            if run_text.text is not None:
                text_parts.append(run_text.text)
        values.append(''.join(text_parts))
    return values

def get_cell_text(cell, shared_strings):
    if cell is None:
        return ''

    cell_type = cell.attrib.get('t')
    if cell_type == 'inlineStr':
        text_node = cell.find(f'{{{MAIN_NS}}}is/{{{MAIN_NS}}}t')
        return text_node.text if text_node is not None and text_node.text is not None else ''
    if cell_type == 's':
        value_node = cell.find(f'{{{MAIN_NS}}}v')
        if value_node is None or value_node.text is None:
            return ''
        try:
            index = int(value_node.text)
        except ValueError:
            return ''
        return shared_strings[index] if 0 <= index < len(shared_strings) else ''

    value_node = cell.find(f'{{{MAIN_NS}}}v')
    return value_node.text if value_node is not None and value_node.text is not None else ''

def get_cell_text_by_reference(sheet_data, cell_reference, shared_strings):
    _, row_number = split_cell_reference(cell_reference)
    row_element = ensure_row(sheet_data, row_number)
    return get_cell_text(find_cell(row_element, cell_reference), shared_strings)

def parse_duration_seconds(value):
    raw_value = str(value or '').strip()
    if not raw_value:
        return None

    parts = raw_value.split(':')
    if len(parts) == 2:
        hours_text, minutes_text = parts
        seconds_text = '0'
    elif len(parts) == 3:
        hours_text, minutes_text, seconds_text = parts
    else:
        return None

    if not all(part.isdigit() for part in (hours_text, minutes_text, seconds_text)):
        return None

    hours = int(hours_text)
    minutes = int(minutes_text)
    seconds = int(seconds_text)
    if minutes >= 60 or seconds >= 60:
        return None

    return hours * 3600 + minutes * 60 + seconds

def set_numeric_cell(cell, numeric_value, style_id=None):
    cell.attrib.pop('t', None)
    if style_id is not None:
        cell.attrib['s'] = str(style_id)
    value_node = cell.find(f'{{{MAIN_NS}}}v')
    if value_node is None:
        value_node = ET.SubElement(cell, f'{{{MAIN_NS}}}v')
    value_node.text = f'{numeric_value:.15g}'

    inline_string = cell.find(f'{{{MAIN_NS}}}is')
    if inline_string is not None:
        cell.remove(inline_string)

def convert_existing_cell_to_time(row_element, cell_reference, shared_strings, style_id):
    existing_cell = find_cell(row_element, cell_reference)
    if existing_cell is None:
        return

    duration_seconds = parse_duration_seconds(get_cell_text(existing_cell, shared_strings))
    if duration_seconds is not None:
        set_numeric_cell(existing_cell, duration_seconds / 86400, style_id=style_id)
    else:
        existing_cell.attrib['s'] = str(style_id)

def upsert_inline_string(row_element, cell_reference, value, style_id=None):
    cell_tag = f'{{{MAIN_NS}}}c'

    cell_attributes = {'r': cell_reference, 't': 'inlineStr'}
    if style_id is not None:
        cell_attributes['s'] = str(style_id)
    cell = ET.Element(cell_tag, cell_attributes)
    inline_string = ET.SubElement(cell, f'{{{MAIN_NS}}}is')
    text = ET.SubElement(inline_string, f'{{{MAIN_NS}}}t')
    if value.strip() != value or '\n' in value:
        text.attrib[f'{{{XML_NS}}}space'] = 'preserve'
    text.text = value
    place_cell(row_element, cell)

def upsert_numeric_cell(row_element, cell_reference, numeric_value, style_id=None):
    cell_tag = f'{{{MAIN_NS}}}c'

    cell_attributes = {'r': cell_reference}
    if style_id is not None:
        cell_attributes['s'] = str(style_id)
    cell = ET.Element(cell_tag, cell_attributes)
    value_element = ET.SubElement(cell, f'{{{MAIN_NS}}}v')
    value_element.text = f'{numeric_value:.15g}'
    place_cell(row_element, cell)

def upsert_styled_blank_cell(row_element, cell_reference, style_id):
    cell_tag = f'{{{MAIN_NS}}}c'

    cell = ET.Element(cell_tag, {'r': cell_reference, 's': str(style_id)})
    place_cell(row_element, cell)

def get_numeric_cell_value(row_element, cell_reference):
    cell = find_cell(row_element, cell_reference)
    if cell is None or cell.attrib.get('t'):
        return None
    value_node = cell.find(f'{{{MAIN_NS}}}v')
    if value_node is None or value_node.text is None:
        return None
    try:
        return float(value_node.text)
    except ValueError:
        return None

def trello_time_fraction(value, report_date_iso, default):
    # 'Y-m-d H:i' -> частка доби; дати поза днем звіту обрізаються до меж дня.
    raw_value = str(value or '').strip()
    if not raw_value or not report_date_iso:
        return default
    date_part, _, time_part = raw_value.partition(' ')
    if date_part < report_date_iso:
        return 0.0
    if date_part > report_date_iso:
        return 1.0
    hours_text, _, minutes_text = time_part.partition(':')
    try:
        return (int(hours_text) * 3600 + int(minutes_text) * 60) / 86400.0
    except ValueError:
        return default

def upsert_formula_cell(row_element, cell_reference, formula, style_id=None):
    cell_tag = f'{{{MAIN_NS}}}c'

    cell_attributes = {'r': cell_reference}
    if style_id is not None:
        cell_attributes['s'] = str(style_id)
    cell = ET.Element(cell_tag, cell_attributes)
    formula_element = ET.SubElement(cell, f'{{{MAIN_NS}}}f')
    formula_element.text = formula
    value_element = ET.SubElement(cell, f'{{{MAIN_NS}}}v')
    value_element.text = '0'
    place_cell(row_element, cell)

def load_activity_timeline(sheet_data, primary_row_count):
    # Рядки XLS мають збігатися з API один до одного: той самий порядок і ті самі хвилини.
    try:
        with open(os.environ['ACTIVITY_TIMELINE_PATH'], 'r', encoding='utf-8') as timeline_file:
            timeline = json.load(timeline_file)
    except (KeyError, OSError, ValueError):
        return None
    if not timeline:
        return None

    windows = timeline.get('windows') or []
    if len(windows) != primary_row_count - 1:
        return None

    for offset, window in enumerate(windows):
        row_number = offset + 2
        row_element = ensure_row(sheet_data, row_number)
        if window.get('start') is None or window.get('end') is None:
            return None
        for column, seconds in (('G', window['start']), ('H', window['end'])):
            sheet_value = get_numeric_cell_value(row_element, f'{column}{row_number}')
            # Звіряємо до хвилини: старий експорт Yaware давав «09:07», з 2026-10-28 —
            # «09:07:45», тож секунди відкидаємо з обох боків, а не округлюємо.
            if sheet_value is None or round(sheet_value * 86400) // 60 != seconds // 60:
                return None

    events = sorted(
        (event['start'], event['end'])
        for event in (timeline.get('allEvents') or [])
        if event.get('start') is not None and event.get('end') is not None and event['end'] > event['start']
    )
    return windows, events

def split_gap(gap_start, gap_end, events):
    # Повертає (секунди, покриті подіями, список непокритих проміжків як (початок, кінець)).
    covered_seconds = 0
    uncovered = []
    cursor = gap_start
    for event_start, event_end in events:
        if event_end <= cursor:
            continue
        if event_start >= gap_end:
            break
        if event_start > cursor:
            uncovered.append((cursor, event_start))
        covered_until = min(event_end, gap_end)
        covered_seconds += covered_until - max(event_start, cursor)
        cursor = covered_until
        if cursor >= gap_end:
            break
    if cursor < gap_end:
        uncovered.append((cursor, gap_end))
    return covered_seconds, uncovered

IDLE_NAME_HEADER = "Ім'я офлайн активності"
IDLE_TABLE_HEADERS = ['Період', 'Працівник', 'Група', IDLE_NAME_HEADER, 'Коментар', 'Перша дія', 'Тривалість', 'Остання активність']
MISSED_IDLE_NAME = 'Пропущено'
# Шви по 1–24 с усередині пауз, не покриті жодною подією YAware (як у колонці R «Неточність явар»).
INACCURACY_IDLE_NAME = 'Неточність явар'
# Рядки, які додаємо самі, — кожен потрапляє лише у свою колонку праворуч від таблиці.
GENERATED_IDLE_NAMES = (MISSED_IDLE_NAME, INACCURACY_IDLE_NAME)
# Робочий день для «Відміни» в робочі години — ті самі 9:00–18:00, що й «Запізнення» / «Пішов раніше».
WORKDAY_START_SECONDS = 9 * 3600
WORKDAY_END_SECONDS = 18 * 3600
# Колонка «Час -» основної таблиці (пауза між рядками).
PAUSE_COLUMN = 'K'
# Офлайн-активності Yaware, що йдуть у «Відміну». У зведенні кожна з них стоїть завжди, навіть з нулями,
# рядком «Під час робочих годин (з 9 до 18)». «Пропущено» — першим і парою: ще й рядок
# «Поза робочими годинами (написати пояснення вручну)»; в особистого, перерви і світла рядка поза годинами немає.
SPLIT_IDLE_NAMES = (MISSED_IDLE_NAME, 'Особисте', 'Перерва', 'Відсутність світла')
# «Інше» — теж парою, але ділиться за поясненням: у «Відміну» йде лише без коментаря.
OTHER_IDLE_NAME = 'Інше'
WORKDAY_PART_LABEL = 'Під час робочих годин ( з 9 до 18)'
# Пропущене поза робочими годинами працівник пояснює вручну.
MISSED_OFF_HOURS_PART_LABEL = 'Поза робочими годинами (написати пояснення вручну)'
UNEXPLAINED_PART_LABEL = 'Без коректного пояснення'
CANCELLED_TOTAL_LABEL = 'Відміна (особисте, перерва, світло, інше без коректного поясненя, пропущено)'
CANCELLED_WORKDAY_LABEL = 'Відміна (особисте, перерва, світло,  інше без кор-о поясненя, пропущено) з 9 до 18)'
CANCELLED_OFF_HOURS_LABEL = 'Відміна (поза робочими годинами - особисте, перева, світло, інше без кор-о поясн, пропущено)'
TASKS_NET_LABEL = 'Підсумок загального часу з відміною (особистого, перерва, світло, інше без кор. поясненя, пропущено)'

def is_cancelled_idle(name, comment):
    return name in SPLIT_IDLE_NAMES or name == MISSED_IDLE_NAME or (name == OTHER_IDLE_NAME and not comment)

def seconds_outside_activity(entries, activity_bounds):
    # Частина пауз до першої або після останньої дії: у загальну активність вона не входить,
    # тож і віднімати її від неї не можна. Без часу початку — пауза вважається всередині.
    if activity_bounds is None:
        return 0
    first_action, last_action = activity_bounds
    outside = 0
    for _, _, seconds, start in entries:
        if start is not None:
            outside += seconds - max(0, min(start + seconds, last_action) - max(start, first_action))
    return outside

def workday_overlap_seconds(start_seconds, duration_seconds):
    # Частина офлайн-активності, що лягла між 9:00 і 18:00; без часу початку — уся в робочих годинах.
    if start_seconds is None:
        return duration_seconds
    return max(0, min(start_seconds + duration_seconds, WORKDAY_END_SECONDS) - max(start_seconds, WORKDAY_START_SECONDS))
IDLE_DISTRIBUTION_LABELS = ['1хв', '2хв', '3хв', '4хв', '5хв']
# Ті самі межі, що й у колонках L–R: (назва, діапазон над назвою, нижня межа в секундах, верхня включно або None,
# назва згенерованих рядків, що йдуть лише в цю колонку, або None для звичайних офлайн-активностей).
# Рядки «Пропущено» (проміжки без жодних подій, як у Q) і «Неточність явар» (шви 1–24 с, як у R) — лише у свої колонки.
IDLE_DURATION_BUCKETS = [
    ('1хв', '0:25 – 1:59', 25, 119, None),
    ('2хв', '2:00 – 2:59', 120, 179, None),
    ('3хв', '3:00 – 3:59', 180, 239, None),
    ('4хв', '4:00 – 4:59', 240, 299, None),
    ('5хв', 'від 5:00', 300, None, None),
    ('Пропущене', 'від 0:25', 25, None, MISSED_IDLE_NAME),
    (INACCURACY_IDLE_NAME, '0:01 – 0:24', 1, 24, INACCURACY_IDLE_NAME),
]

def generated_kind(name):
    return name if name in GENERATED_IDLE_NAMES else None

def format_clock(seconds):
    return f'{seconds // 3600:02d}:{seconds % 3600 // 60:02d}:{seconds % 60:02d}'

# Колонка «Коментар» у таблиці тасок (від її першої колонки) і текст порожнього коментаря.
TASK_COMMENT_OFFSET = 2
TASK_COMMENT_PLACEHOLDER = 'to fill'

# Позначка клітинки «Час на завдання»: формулу підставляємо після розподілу тасок.
TASK_TIME_TOTAL_PLACEHOLDER = '__TASK_TIME_TOTAL__'

def task_time_sum_formula(column, first_row, last_row):
    # Вставлений (скопійований) час часто потрапляє в клітинку текстом «1:30:00», а SUM
    # текст пропускає — підсумок не росте. Тому кожну клітинку перетворюємо на число (--),
    # а порожню чи нечислову рахуємо як 0. Покроково, без масивів: так формула однаково
    # працює і в Excel, і в Google Таблицях після конвертації.
    if last_row < first_row:
        return '0'
    return '+'.join(f'IFERROR(--{column}{row},0)' for row in range(first_row, last_row + 1))

def build_idle_table(rows, generated_idle_rows, employee_name, primary_total_row=None, min_title_row_number=None, activity_bounds=None):
    # Таблиця офлайн-активностей іде останньою у secondary_rows: заголовок і рядки до кінця.
    header_index = next(
        (index for index, row in enumerate(rows) if any(cell.get('value') == IDLE_NAME_HEADER for cell in row)),
        None,
    )
    # Офлайн-таблиця заходить у колонки тасок (Z–AC), тож її назва має стояти нижче
    # таблиці тасок і рядка «Час разом»: при короткому звіті за день вона наїжджала б на таски.
    if header_index is not None and min_title_row_number:
        title_index = header_index - 1
        missing_rows = min_title_row_number - (title_index + 1)
        if missing_rows > 0:
            rows[title_index:title_index] = [[{'value': '', 'isSpacerCell': True}] for _ in range(missing_rows)]
            header_index += missing_rows
    if header_index is None:
        if not generated_idle_rows:
            return None
        if min_title_row_number:
            while len(rows) + 2 < min_title_row_number:
                rows.append([{'value': '', 'isSpacerCell': True}])
        rows.append([{'value': ''}])
        rows.append([{'value': 'Офлайн активність' if index == 0 else '', 'isSectionTitle': True} for index in range(len(IDLE_TABLE_HEADERS))])
        rows.append([{'value': header} for header in IDLE_TABLE_HEADERS])
        header_index = len(rows) - 1

    headers = [str(cell.get('value', '')) for cell in rows[header_index]]
    data_rows = rows[header_index + 1:]
    template_row = data_rows[0] if data_rows else []

    def column_of(header):
        return headers.index(header) if header in headers else None

    def template_value(header):
        index = column_of(header)
        return template_row[index].get('value', '') if index is not None and index < len(template_row) else ''

    period_value = template_value('Період') or os.environ.get('REPORT_PERIOD', '')
    employee_value = template_value('Працівник') or employee_name
    group_value = template_value('Група')
    for idle_name, pause_start, pause_end in generated_idle_rows:
        values = {
            'Період': period_value,
            'Працівник': employee_value,
            'Група': group_value,
            IDLE_NAME_HEADER: idle_name,
            'Перша дія': format_clock(pause_start),
            'Тривалість': format_clock(pause_end - pause_start),
            'Остання активність': format_clock(pause_end),
        }
        data_rows.append([{'value': values.get(header, '')} for header in headers])

    start_column = column_of('Перша дія')

    def start_seconds(row):
        if start_column is None or start_column >= len(row):
            return 0
        parsed = parse_duration_seconds(row[start_column].get('value', ''))
        return parsed if parsed is not None else 0

    data_rows = sorted(data_rows, key=start_seconds)

    # Праворуч від таблиці — тривалість кожного рядка у своїй колонці, внизу підсумки.
    table_width = len(headers)
    duration_column = column_of('Тривалість')
    name_column = column_of(IDLE_NAME_HEADER)
    title_row = rows[header_index - 1]
    title_row.extend({'value': '', 'isSectionTitle': True} for _ in range(table_width - len(title_row)))
    rows[header_index].extend({'value': title, 'idleStyle': 'header'} for title, _, _, _, _ in IDLE_DURATION_BUCKETS)
    for row in data_rows:
        row.extend({'value': ''} for _ in range(table_width - len(row)))
        duration_seconds = parse_duration_seconds(row[duration_column].get('value', '')) if duration_column is not None else None
        if duration_seconds is not None:
            # Числом, а не текстом, щоб під колонкою можна було підбити суму.
            row[duration_column] = {'value': row[duration_column].get('value', ''), 'durationSeconds': duration_seconds}
        row_kind = generated_kind(row[name_column].get('value')) if name_column is not None else None
        for _, _, lower_bound, upper_bound, only_name in IDLE_DURATION_BUCKETS:
            if only_name == row_kind and duration_seconds is not None and duration_seconds >= lower_bound and (upper_bound is None or duration_seconds <= upper_bound):
                row.append({'value': '', 'seconds': duration_seconds})
            else:
                row.append({'value': '', 'idleStyle': 'cell'})

    first_data_row_number = header_index + 2
    last_data_row_number = header_index + 1 + len(data_rows)
    total_row = [{'value': '', 'isSpacerCell': True} for _ in range(table_width)]
    if duration_column is not None:
        letter = column_letter(start_column_index + duration_column)
        total_row[duration_column] = {'value': '', 'formula': f'SUM({letter}{first_data_row_number}:{letter}{last_data_row_number})'}
    for bucket_offset in range(len(IDLE_DURATION_BUCKETS)):
        letter = column_letter(start_column_index + table_width + bucket_offset)
        total_row.append({'value': '', 'formula': f'SUM({letter}{first_data_row_number}:{letter}{last_data_row_number})'})
    # Праворуч від підсумків кошиків — їхня сума, для звірки з підсумком «Тривалості».
    first_bucket_letter = column_letter(start_column_index + table_width)
    last_bucket_letter = column_letter(start_column_index + table_width + len(IDLE_DURATION_BUCKETS) - 1)
    total_row_number = last_data_row_number + 1
    total_row.append({'value': '', 'formula': f'SUM({first_bucket_letter}{total_row_number}:{last_bucket_letter}{total_row_number})'})
    # Ліворуч від таблиці (колонка перед зведенням) — порядковий номер рядка, червоним, як у зразку.
    for row_index, row in enumerate(data_rows, start=1):
        row[0]['rowIndexNumber'] = row_index
    rows[header_index + 1:] = data_rows + [total_row]

    # Під таблицею — зведення по кожній офлайн-активності (і коментарю), без заливки й рамок.
    # Починається з колонки назви активності (X), над колонкою середнього — підпис «середнє».
    comment_column = column_of('Коментар')
    summary_groups = {}
    # Кожен рядок таблиці: (назва, коментар, тривалість, початок у секундах).
    summary_entries = []
    for row in data_rows:
        idle_name = str(row[name_column].get('value', '')).strip() if name_column is not None else ''
        comment = str(row[comment_column].get('value', '')).strip() if comment_column is not None else ''
        duration_seconds = row[duration_column].get('durationSeconds') if duration_column is not None else None
        if not idle_name:
            continue
        # Одна активність — один рядок; різні коментарі до неї йдуть через кому.
        group = summary_groups.setdefault(idle_name, [0, 0, []])
        group[0] += 1
        group[1] += duration_seconds or 0
        if comment and comment not in group[2]:
            group[2].append(comment)
        row_start = parse_duration_seconds(row[start_column].get('value', '')) if start_column is not None else None
        summary_entries.append((idle_name, comment, duration_seconds or 0, row_start))
    if summary_groups:
        summary_offset = name_column if name_column is not None else 3
        total_letter = column_letter(start_column_index + summary_offset + 3)
        average_letter = column_letter(start_column_index + summary_offset + 4)

        # Оформлення як у зразку: підписи вирівняні праворуч, шрифт чорний;
        # праворуч від значень — примітки (колонка AC).
        def spacer():
            return {'value': '', 'isSpacerCell': True}

        def summary_row(cells):
            return [spacer() for _ in range(summary_offset)] + cells

        def label(text, bold=False, red=False):
            return {'value': text, 'summaryRole': 'label', 'bold': bold, 'red': red}

        def note(text):
            return {'value': text, 'summaryRole': 'note'}

        def time_value(formula=None, seconds=None, bold=False, red=False, fill=None):
            cell = {'value': '', 'summaryRole': 'time', 'bold': bold, 'red': red, 'fill': fill}
            if formula is not None:
                cell['plainFormula'] = formula
            else:
                cell['plainSeconds'] = seconds
            return cell

        def number_value(number, bold=False):
            return {'value': '', 'summaryRole': 'number', 'plainNumber': number, 'bold': bold}

        def average_header_row(red=False, with_comment=False):
            comment_header = {'value': 'Коментар', 'summaryRole': 'text'} if with_comment else spacer()
            return summary_row([spacer(), comment_header, spacer(), spacer(), {'value': 'середнє', 'summaryRole': 'header', 'red': red}])

        def stats_row(title, count, total_seconds):
            return summary_row([
                label(title),
                spacer(),
                number_value(count),
                time_value(seconds=total_seconds),
                time_value(seconds=round(total_seconds / count)) if count else spacer(),
            ])

        def activity_row(part_label, idle_name, part_entries):
            # Рядок активності; part_entries — (коментар, секунди) рядків таблиці, що в нього потрапили.
            # Порожня частина — нулі числами, як у зразку. Підпис частини (робочі години тощо) — ліворуч, у W.
            count = len(part_entries)
            total_seconds = sum(seconds for _, seconds in part_entries)
            comments = []
            for comment, _ in part_entries:
                if comment and comment not in comments:
                    comments.append(comment)
            cells = [
                label(idle_name),
                {'value': ', '.join(comments), 'plain': True},
            ]
            if count:
                cells += [number_value(count), time_value(seconds=total_seconds), time_value(seconds=round(total_seconds / count))]
            else:
                cells += [number_value(0), number_value(0), number_value(0)]
            part_cell = label(part_label) if part_label else spacer()
            return [spacer() for _ in range(summary_offset - 1)] + [part_cell] + cells

        # Через 1 порожній рядок під таблицею — підписи «Коментар» і «середнє», далі по рядку на активність.
        # Порядок як у зразку: спершу пропущено (парою: у робочі години 9–18 і поза ними), особисте,
        # перерва і відсутність світла (лише рядок робочих годин), далі «Неточність явар», решта активностей у порядку
        # появи, наприкінці «Інше» — з поясненням і без. Пари й «Інше» стоять завжди, навіть з нулями.
        rows.append([spacer()])
        rows.append(average_header_row(red=True, with_comment=True))
        activity_order = list(SPLIT_IDLE_NAMES)
        if any(entry[0] == INACCURACY_IDLE_NAME for entry in summary_entries):
            activity_order.append(INACCURACY_IDLE_NAME)
        for idle_name, _, _, _ in summary_entries:
            if idle_name not in activity_order and idle_name != OTHER_IDLE_NAME:
                activity_order.append(idle_name)
        activity_order.append(OTHER_IDLE_NAME)
        for idle_name in activity_order:
            entries = [entry for entry in summary_entries if entry[0] == idle_name]
            if idle_name in SPLIT_IDLE_NAMES:
                workday_part = []
                off_hours_part = []
                for _, comment, seconds, row_start in entries:
                    inside = workday_overlap_seconds(row_start, seconds)
                    if inside > 0:
                        workday_part.append((comment, inside))
                    if seconds - inside > 0:
                        off_hours_part.append((comment, seconds - inside))
                rows.append(activity_row(WORKDAY_PART_LABEL, idle_name, workday_part))
                # Поза робочими годинами окремим рядком — лише пропущене (пояснюється вручну).
                if idle_name == MISSED_IDLE_NAME:
                    rows.append(activity_row(MISSED_OFF_HOURS_PART_LABEL, idle_name, off_hours_part))
            elif idle_name == OTHER_IDLE_NAME:
                rows.append(activity_row('', idle_name, [(comment, seconds) for _, comment, seconds, _ in entries if comment]))
                rows.append(activity_row(UNEXPLAINED_PART_LABEL, idle_name, [(comment, seconds) for _, comment, seconds, _ in entries if not comment]))
            else:
                rows.append(activity_row('', idle_name, [(comment, seconds) for _, comment, seconds, _ in entries]))

        # Через 1 порожній рядок — «Загалом» по всіх активностях і «Відміна»: особисте, перерва, світло,
        # інше без пояснення й пропущене. На «Відміну» посилається загальний звіт за місяць.
        rows.append([spacer()])
        overall_row_number = len(rows) + 1
        cancelled_entries = [entry for entry in summary_entries if is_cancelled_idle(entry[0], entry[1])]
        rows.append(summary_row([
            label('Загалом', bold=True),
            spacer(),
            number_value(len(summary_entries), bold=True),
            time_value(seconds=sum(entry[2] for entry in summary_entries), bold=True),
        ]))
        rows.append(summary_row([
            label(CANCELLED_TOTAL_LABEL, bold=True),
            spacer(),
            number_value(len(cancelled_entries), bold=True),
            time_value(seconds=sum(entry[2] for entry in cancelled_entries), bold=True),
            spacer(),
            note('посилання на ці данні для загального звіту'),
        ]))
        cancelled_cell = f'{total_letter}{len(rows)}'

        # «Відміна» окремо в робочі години (9:00–18:00) і поза ними.
        workday_cancelled_seconds = sum(workday_overlap_seconds(row_start, seconds) for _, _, seconds, row_start in cancelled_entries)
        off_hours_cancelled_seconds = sum(entry[2] for entry in cancelled_entries) - workday_cancelled_seconds
        rows.append(summary_row([
            label(CANCELLED_WORKDAY_LABEL),
            spacer(),
            spacer(),
            time_value(seconds=workday_cancelled_seconds),
        ]))
        workday_cancelled_cell = f'{total_letter}{len(rows)}'
        rows.append(summary_row([
            label(CANCELLED_OFF_HOURS_LABEL),
            spacer(),
            spacer(),
            time_value(seconds=off_hours_cancelled_seconds),
        ]))
        off_hours_cancelled_cell = f'{total_letter}{len(rows)}'
        # Загальна активність (підсумок H) мінус відміна; без підсумку H — від часу тасок.
        outside_seconds = seconds_outside_activity(cancelled_entries, activity_bounds) if primary_total_row else 0
        net_formula = f'{f"H{primary_total_row}" if primary_total_row else TASK_TIME_TOTAL_PLACEHOLDER}-{workday_cancelled_cell}-{off_hours_cancelled_cell}'
        if outside_seconds > 0:
            net_formula += f'+TIME({outside_seconds // 3600},{outside_seconds % 3600 // 60},{outside_seconds % 60})'
        rows.append(summary_row([
            label(TASKS_NET_LABEL, bold=True),
            spacer(),
            spacer(),
            time_value(formula=net_formula, bold=True),
        ]))

        # Через 1 порожній рядок — розподіл офлайн-активностей за тривалістю (ті самі межі, що й колонки праворуч від таблиці),
        # під ним — «Пропущено» і «Неточність явар» з їхніх рядків зведення.
        rows.append([spacer()])
        rows.append(average_header_row())
        for bucket_label, (_, _, lower_bound, upper_bound, _) in zip(IDLE_DISTRIBUTION_LABELS, IDLE_DURATION_BUCKETS):
            bucket_durations = [
                row[duration_column].get('durationSeconds') for row in data_rows
                if (name_column is None or row[name_column].get('value') not in GENERATED_IDLE_NAMES)
                and row[duration_column].get('durationSeconds') is not None
                and row[duration_column]['durationSeconds'] >= lower_bound
                and (upper_bound is None or row[duration_column]['durationSeconds'] <= upper_bound)
            ] if duration_column is not None else []
            rows.append(stats_row(bucket_label, len(bucket_durations), sum(bucket_durations)))
        for idle_name in (MISSED_IDLE_NAME, INACCURACY_IDLE_NAME):
            count, total_seconds, _ = summary_groups.get(idle_name, (0, 0, []))
            rows.append(stats_row(idle_name, count, total_seconds))

        # Одразу під розподілом — звірка: підсумок «Тривалості» нижньої таблиці і «Загалом» зі зведення.
        # «Нижня таблиця» — підсумок колонки «Офлайн час» основної таблиці (як у зразку, K під даними);
        # без нього — підсумок «Тривалості» таблиці офлайну.
        if primary_total_row:
            offline_table_total_cell = f'{PAUSE_COLUMN}{primary_total_row}'
        else:
            offline_table_total_cell = f'{column_letter(start_column_index + duration_column)}{last_data_row_number + 1}' if duration_column is not None else None
        rows.append(summary_row([
            label('час офлайн для звірки з нижньої таблиці', bold=True),
            spacer(),
            spacer(),
            time_value(formula=offline_table_total_cell, bold=True) if offline_table_total_cell else spacer(),
        ]))
        bottom_check_cell = f'{total_letter}{len(rows)}'
        rows.append(summary_row([
            label('час офлайн для звірки з детальної таблиці', bold=True),
            spacer(),
            spacer(),
            time_value(formula=f'{total_letter}{overall_row_number}', bold=True),
            time_value(formula=f'{total_letter}{len(rows) + 1}-{bottom_check_cell}', bold=True),
            note('різниця між даними з нижньої таблиці та детальною'),
        ]))

        # Через 1 порожній рядок — час за комп'ютером (підсумок D), загальна активність (підсумок H) і час на завдання (сума колонки «Час» таблиці тасок).
        rows.append([spacer()])
        computer_time_cell = f'{total_letter}{len(rows) + 1}'
        activity_time_cell = f'{total_letter}{len(rows) + 2}'
        rows.append(summary_row([
            label('Час за комп-ом'),
            spacer(),
            spacer(),
            time_value(formula=f'D{primary_total_row}') if primary_total_row else spacer(),
        ]))
        rows.append(summary_row([
            label('Загальна активність час'),
            spacer(),
            spacer(),
            time_value(formula=f'H{primary_total_row}') if primary_total_row else spacer(),
        ]))
        rows.append(summary_row([
            label('Час на завдання'),
            spacer(),
            spacer(),
            time_value(formula=TASK_TIME_TOTAL_PLACEHOLDER, fill='FFD9D9D9'),
            spacer(),
            note('посилання формула на клітину підсумку таблиці з часом завдань'),
        ]))

        # Різниця активності й часу за комп'ютером і звірка її з нижньою таблицею та детальною.
        rows.append(summary_row([
            label('Різниця між часом за компьютером та активністью'),
            spacer(),
            spacer(),
            time_value(formula=f'{activity_time_cell}-{computer_time_cell}', bold=True) if primary_total_row else spacer(),
        ]))
        difference_cell = f'{total_letter}{len(rows)}'
        bottom_row_number = len(rows) + 1
        rows.append(summary_row([
            label('Час офлайн для звірки з нижніх даних', bold=True),
            spacer(),
            spacer(),
            time_value(formula=offline_table_total_cell, bold=True) if offline_table_total_cell else spacer(),
            time_value(formula=f'{difference_cell}-{total_letter}{bottom_row_number}', bold=True, fill='FFEFEFEF') if primary_total_row else spacer(),
            note('різниця між часом за компьютером та активністью та часом офлайн з нижьої таблиці'),
        ]))
        report_mismatch_cell = f'{average_letter}{bottom_row_number}' if primary_total_row else None
        rows.append(summary_row([
            label('Час офлайн для звірки з детальної таблиці', bold=True),
            spacer(),
            spacer(),
            time_value(formula=f'{total_letter}{overall_row_number}', bold=True),
            time_value(formula=f'{total_letter}{bottom_row_number}-{total_letter}{len(rows) + 1}', bold=True),
            note('різниця між даними з нижньої таблиці та детальною'),
        ]))

        # Через 1 порожній рядок — «Загальна відміна»: відміна плюс час, якого не видно в нижній таблиці.
        rows.append([spacer()])
        rows.append(summary_row([
            label('Загальна відміна', bold=True),
            spacer(),
            spacer(),
            time_value(formula=f'{cancelled_cell}+{report_mismatch_cell}' if report_mismatch_cell else cancelled_cell, bold=True, fill='FFEFEFEF'),
        ]))

    # Розбір лише для сайту: його збій не має ламати сам файл.
    try:
        return idle_analysis(data_rows, column_of, name_column, comment_column, duration_column)
    except Exception:
        return None

def idle_analysis(data_rows, column_of, name_column, comment_column, duration_column):
    # Ті самі цифри, що й таблиця «Офлайн активність» та зведення під нею, — для сайту.
    end_column = column_of('Остання активність')
    start_column = column_of('Перша дія')

    def text(row, column):
        return str(row[column].get('value', '')).strip() if column is not None and column < len(row) else ''

    def bucket_of(seconds, row_kind):
        for label, _, lower_bound, upper_bound, only_name in IDLE_DURATION_BUCKETS:
            if only_name == row_kind and seconds is not None and seconds >= lower_bound and (upper_bound is None or seconds <= upper_bound):
                return label
        return None

    def stats(durations):
        total = sum(durations)
        return {
            'count': len(durations),
            'total_seconds': total,
            'average_seconds': round(total / len(durations)) if durations else 0,
        }

    rows = []
    for row in data_rows:
        name = text(row, name_column)
        seconds = row[duration_column].get('durationSeconds') if duration_column is not None and duration_column < len(row) else None
        rows.append({
            'name': name,
            'comment': text(row, comment_column),
            'start': text(row, start_column),
            'end': text(row, end_column),
            'duration_seconds': seconds,
            'bucket': bucket_of(seconds, generated_kind(name)),
        })

    groups = {}
    for row in rows:
        if not row['name']:
            continue
        group = groups.setdefault(row['name'], {'name': row['name'], 'comments': [], 'durations': []})
        group['durations'].append(row['duration_seconds'] or 0)
        if row['comment'] and row['comment'] not in group['comments']:
            group['comments'].append(row['comment'])

    distribution = []
    for label, (_, range_label, lower_bound, upper_bound, _) in zip(IDLE_DISTRIBUTION_LABELS, IDLE_DURATION_BUCKETS):
        durations = [
            row['duration_seconds'] for row in rows
            if row['name'] not in GENERATED_IDLE_NAMES and row['duration_seconds'] is not None
            and row['duration_seconds'] >= lower_bound and (upper_bound is None or row['duration_seconds'] <= upper_bound)
        ]
        distribution.append({'label': label, 'range': range_label, **stats(durations)})

    return {
        'rows': rows,
        'groups': [
            {'name': group['name'], 'comments': group['comments'], **stats(group['durations'])}
            for group in groups.values()
        ],
        'overall': stats([duration for group in groups.values() for duration in group['durations']]),
        'cancelled': stats([row['duration_seconds'] or 0 for row in rows if row['name'] and is_cancelled_idle(row['name'], row['comment'])]),
        'distribution': distribution,
    }

def get_or_create_child(parent, tag_name):
    child = parent.find(f'{{{MAIN_NS}}}{tag_name}')
    if child is None:
        child = ET.SubElement(parent, f'{{{MAIN_NS}}}{tag_name}')
    return child

def ensure_default_fills(styles_root):
    fills = get_or_create_child(styles_root, 'fills')
    while len(fills) < 2:
        fill = ET.SubElement(fills, f'{{{MAIN_NS}}}fill')
        pattern = ET.SubElement(fill, f'{{{MAIN_NS}}}patternFill', {'patternType': 'none' if len(fills) == 0 else 'gray125'})
    fills.attrib['count'] = str(len(fills))
    return fills

def ensure_default_borders(styles_root):
    borders = get_or_create_child(styles_root, 'borders')
    if len(borders) == 0:
        border = ET.SubElement(borders, f'{{{MAIN_NS}}}border')
        for tag_name in ('left', 'right', 'top', 'bottom', 'diagonal'):
            ET.SubElement(border, f'{{{MAIN_NS}}}{tag_name}')
    borders.attrib['count'] = str(len(borders))
    return borders

def set_font_size(font, size):
    size_element = font.find(f'{{{MAIN_NS}}}sz')
    if size_element is None:
        size_element = ET.SubElement(font, f'{{{MAIN_NS}}}sz')
    size_element.attrib['val'] = str(size)

def ensure_default_fonts(styles_root, size=11):
    fonts = get_or_create_child(styles_root, 'fonts')
    if len(fonts) == 0:
        font = ET.SubElement(fonts, f'{{{MAIN_NS}}}font')
        ET.SubElement(font, f'{{{MAIN_NS}}}name', {'val': 'Calibri'})
    for font in fonts.findall(f'{{{MAIN_NS}}}font'):
        set_font_size(font, size)
    fonts.attrib['count'] = str(len(fonts))
    return fonts

def ensure_default_num_fmts(styles_root):
    num_fmts = styles_root.find(f'{{{MAIN_NS}}}numFmts')
    if num_fmts is None:
        num_fmts = ET.Element(f'{{{MAIN_NS}}}numFmts', {'count': '0'})
        styles_root.insert(0, num_fmts)
    num_fmts.attrib['count'] = str(len(num_fmts))
    return num_fmts

def get_or_create_num_fmt_id(styles_root, format_code):
    num_fmts = ensure_default_num_fmts(styles_root)
    for num_fmt in num_fmts.findall(f'{{{MAIN_NS}}}numFmt'):
        if num_fmt.attrib.get('formatCode') == format_code:
            return int(num_fmt.attrib['numFmtId'])

    existing_ids = [int(num_fmt.attrib.get('numFmtId', '163')) for num_fmt in num_fmts.findall(f'{{{MAIN_NS}}}numFmt')]
    next_id = max(existing_ids, default=163) + 1
    ET.SubElement(num_fmts, f'{{{MAIN_NS}}}numFmt', {'numFmtId': str(next_id), 'formatCode': format_code})
    num_fmts.attrib['count'] = str(len(num_fmts))
    return next_id

def ensure_default_cell_xfs(styles_root):
    cell_xfs = get_or_create_child(styles_root, 'cellXfs')
    if len(cell_xfs) == 0:
        ET.SubElement(cell_xfs, f'{{{MAIN_NS}}}xf', {'numFmtId': '0', 'fontId': '0', 'fillId': '0', 'borderId': '0', 'xfId': '0'})
    cell_xfs.attrib['count'] = str(len(cell_xfs))
    return cell_xfs

def create_border_style(styles_root, *, fill_id=0, bold=False, font_color=None, num_fmt_code=None, horizontal_alignment=None, include_border=True, wrap_text=False, font_size='10'):
    border_id = 0
    if include_border:
        borders = ensure_default_borders(styles_root)
        border = ET.SubElement(borders, f'{{{MAIN_NS}}}border')
        for side in ('left', 'right', 'top', 'bottom'):
            side_element = ET.SubElement(border, f'{{{MAIN_NS}}}{side}', {'style': 'thin'})
            ET.SubElement(side_element, f'{{{MAIN_NS}}}color', {'auto': '1'})
        ET.SubElement(border, f'{{{MAIN_NS}}}diagonal')
        border_id = len(borders) - 1
        borders.attrib['count'] = str(len(borders))

    font_id = 0
    if bold or font_color:
        fonts = ensure_default_fonts(styles_root)
        font = ET.SubElement(fonts, f'{{{MAIN_NS}}}font')
        if bold:
            ET.SubElement(font, f'{{{MAIN_NS}}}b')
        if font_color:
            ET.SubElement(font, f'{{{MAIN_NS}}}color', {'rgb': font_color})
        ET.SubElement(font, f'{{{MAIN_NS}}}sz', {'val': font_size})
        ET.SubElement(font, f'{{{MAIN_NS}}}name', {'val': 'Calibri'})
        font_id = len(fonts) - 1
        fonts.attrib['count'] = str(len(fonts))

    num_fmt_id = get_or_create_num_fmt_id(styles_root, num_fmt_code) if num_fmt_code else 0

    cell_xfs = ensure_default_cell_xfs(styles_root)
    xf_attributes = {
        'numFmtId': str(num_fmt_id),
        'fontId': str(font_id),
        'fillId': str(fill_id),
        'borderId': str(border_id),
        'xfId': '0',
        'applyBorder': '1' if include_border else '0',
        'applyFill': '1' if fill_id else '0',
    }
    if bold or font_color:
        xf_attributes['applyFont'] = '1'
    if num_fmt_code:
        xf_attributes['applyNumberFormat'] = '1'
    xf = ET.SubElement(cell_xfs, f'{{{MAIN_NS}}}xf', xf_attributes)
    if horizontal_alignment or wrap_text:
        alignment_attributes = {}
        if horizontal_alignment:
            alignment_attributes['horizontal'] = horizontal_alignment
        if wrap_text:
            alignment_attributes['wrapText'] = '1'
        ET.SubElement(xf, f'{{{MAIN_NS}}}alignment', alignment_attributes)
        xf.attrib['applyAlignment'] = '1'
    xf_id = len(cell_xfs) - 1
    cell_xfs.attrib['count'] = str(len(cell_xfs))
    return xf_id

def derive_style(styles_root, style_id, *, red=False, wrap=False, center=False):
    # Копія наявного стилю клітинки (зі шрифтом, рамкою, заливкою) з червоним шрифтом / переносом рядків.
    cell_xfs = ensure_default_cell_xfs(styles_root)
    source_index = int(style_id) if style_id is not None else 0
    xf = copy.deepcopy(cell_xfs[source_index] if source_index < len(cell_xfs) else cell_xfs[0])
    if red:
        fonts = ensure_default_fonts(styles_root)
        source_font_index = int(xf.attrib.get('fontId', '0'))
        font = copy.deepcopy(fonts[source_font_index] if source_font_index < len(fonts) else fonts[0])
        for color in font.findall(f'{{{MAIN_NS}}}color'):
            font.remove(color)
        ET.SubElement(font, f'{{{MAIN_NS}}}color', {'rgb': 'FFFF0000'})
        fonts.append(font)
        fonts.attrib['count'] = str(len(fonts))
        xf.attrib['fontId'] = str(len(fonts) - 1)
        xf.attrib['applyFont'] = '1'
    if wrap or center:
        alignment = xf.find(f'{{{MAIN_NS}}}alignment')
        if alignment is None:
            alignment = ET.Element(f'{{{MAIN_NS}}}alignment')
            xf.insert(0, alignment)
        if wrap:
            alignment.attrib['wrapText'] = '1'
        if center:
            alignment.attrib['horizontal'] = 'center'
        xf.attrib['applyAlignment'] = '1'
    cell_xfs.append(xf)
    cell_xfs.attrib['count'] = str(len(cell_xfs))
    return len(cell_xfs) - 1

def create_solid_fill(styles_root, rgb):
    fills = ensure_default_fills(styles_root)
    fill = ET.SubElement(fills, f'{{{MAIN_NS}}}fill')
    pattern = ET.SubElement(fill, f'{{{MAIN_NS}}}patternFill', {'patternType': 'solid'})
    ET.SubElement(pattern, f'{{{MAIN_NS}}}fgColor', {'rgb': rgb})
    ET.SubElement(pattern, f'{{{MAIN_NS}}}bgColor', {'indexed': '64'})
    fill_id = len(fills) - 1
    fills.attrib['count'] = str(len(fills))
    return fill_id

def normalize_target_path(target):
    cleaned = target.lstrip('/')
    return cleaned if cleaned.startswith('xl/') else posixpath.normpath(posixpath.join('xl', cleaned))

with tempfile.TemporaryDirectory() as temp_directory:
    with zipfile.ZipFile(source_path, 'r') as source_archive:
        source_archive.extractall(temp_directory)
    shared_strings = load_shared_strings(temp_directory)

    workbook_tree = ET.parse(os.path.join(temp_directory, 'xl', 'workbook.xml'))
    workbook_root = workbook_tree.getroot()
    first_sheet = workbook_root.find(f'{{{MAIN_NS}}}sheets/{{{MAIN_NS}}}sheet')
    if first_sheet is None:
        raise RuntimeError('Could not find a worksheet in the downloaded XLSX file.')

    relationship_id = first_sheet.attrib.get(f'{{{REL_NS}}}id')
    rels_tree = ET.parse(os.path.join(temp_directory, 'xl', '_rels', 'workbook.xml.rels'))
    rels_root = rels_tree.getroot()
    worksheet_target = None
    for relationship in rels_root.findall(f'{{{PKG_REL_NS}}}Relationship'):
        if relationship.attrib.get('Id') == relationship_id:
            worksheet_target = relationship.attrib.get('Target')
            break
    if not worksheet_target:
        raise RuntimeError('Could not resolve the first worksheet relationship in the downloaded XLSX file.')

    worksheet_path = os.path.join(temp_directory, normalize_target_path(worksheet_target))
    worksheet_tree = ET.parse(worksheet_path)
    worksheet_root = worksheet_tree.getroot()
    sheet_data = worksheet_root.find(f'{{{MAIN_NS}}}sheetData')
    if sheet_data is None:
        raise RuntimeError('Could not find sheetData in the downloaded XLSX worksheet.')

    primary_row_count = max((int(row.attrib.get('r', '0')) for row in sheet_data.findall(f'{{{MAIN_NS}}}row')), default=0)
    primary_employee_name = get_cell_text_by_reference(sheet_data, 'E2', shared_strings)

    styles_path = os.path.join(temp_directory, 'xl', 'styles.xml')
    styles_tree = ET.parse(styles_path)
    styles_root = styles_tree.getroot()
    summary_border_style_id = create_border_style(styles_root)
    summary_header_red_style_id = create_border_style(styles_root, font_color='FFFF0000', horizontal_alignment='center', wrap_text=True)
    yellow_fill_id = create_solid_fill(styles_root, 'FFFF00')
    summary_highlight_style_id = create_border_style(styles_root, fill_id=yellow_fill_id)
    # Колонки J–R зафарбовані світло-червоним повністю, а не лише там, де є час, і з межами клітинок.
    light_red_fill_id = create_solid_fill(styles_root, 'FFFFCCCC')
    primary_delta_duration_style_id = create_border_style(styles_root, fill_id=light_red_fill_id, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    primary_delta_total_style_id = create_border_style(styles_root, fill_id=light_red_fill_id, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    # Колонка «Офлайн час» (K) з межами клітинок, як L–R, уся залита червоним трохи темніше за них.
    gap_fill_id = create_solid_fill(styles_root, 'FFEA9999')
    gap_duration_style_id = create_border_style(styles_root, fill_id=gap_fill_id, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    gap_total_style_id = create_border_style(styles_root, fill_id=gap_fill_id, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    primary_column_d_style_id = create_border_style(styles_root, num_fmt_code='[h]:mm:ss', horizontal_alignment='center', include_border=False)
    primary_column_d_total_style_id = create_border_style(styles_root, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center', include_border=False)
    primary_time_style_id = create_border_style(styles_root, num_fmt_code='hh:mm:ss', horizontal_alignment='center', include_border=False)
    primary_time_total_style_id = create_border_style(styles_root, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center', include_border=False)
    task_table_header_style_id = create_border_style(styles_root, fill_id=yellow_fill_id, horizontal_alignment='left')
    task_table_cell_style_id = create_border_style(styles_root)
    # Порожні клітинки «Час» у таблиці тасок — у форматі часу, щоб уписаний вручну час одразу рахувався в підсумок.
    task_table_time_cell_style_id = create_border_style(styles_root, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    # Порожній коментар до таски — «to fill» на світло-червоному, як у зразку (і в десктоп-версії).
    task_table_to_fill_style_id = create_border_style(styles_root, fill_id=light_red_fill_id)
    # Підсумок часу тасок — під таблицею, лише в колонці «Час», без підпису й заливки.
    task_table_time_total_style_id = create_border_style(styles_root, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center')
    # Колонки розподілу офлайн-активностей: без рамок; назви колонок — Light Yellow 3, клітинки з часом — Light Gray 3.
    light_yellow_3_fill_id = create_solid_fill(styles_root, 'FFFFF2CC')
    light_gray_3_fill_id = create_solid_fill(styles_root, 'FFF3F3F3')
    idle_bucket_plain_style_id = create_border_style(styles_root, horizontal_alignment='center', include_border=False)
    idle_bucket_header_style_id = create_border_style(styles_root, fill_id=light_yellow_3_fill_id, horizontal_alignment='center', include_border=False)
    idle_bucket_style_id = create_border_style(styles_root, fill_id=light_gray_3_fill_id, num_fmt_code='[h]:mm:ss', horizontal_alignment='center', include_border=False)
    idle_duration_style_id = create_border_style(styles_root, num_fmt_code='[hh]:mm:ss', horizontal_alignment='left')
    idle_bucket_total_style_id =create_border_style(styles_root, bold=True, num_fmt_code='[h]:mm:ss', horizontal_alignment='center', include_border=False)
    idle_summary_duration_style_id = create_border_style(styles_root, num_fmt_code='[h]:mm:ss', include_border=False)
    idle_summary_bold_style_id = create_border_style(styles_root, bold=True, include_border=False)
    idle_summary_red_style_id = create_border_style(styles_root, bold=True, font_color='FFFF0000', num_fmt_code='[h]:mm:ss', include_border=False)
    idle_summary_bold_duration_style_id = create_border_style(styles_root, bold=True, num_fmt_code='[h]:mm:ss', include_border=False)
    # Стилі зведення під таблицею офлайну (як у зразку): роль клітинки, жирність, червоний шрифт, заливка.
    summary_style_cache = {}
    summary_fill_cache = {}

    def summary_style(role, bold=False, red=False, fill=None):
        key = (role, bool(bold), bool(red), fill)
        if key not in summary_style_cache:
            if fill and fill not in summary_fill_cache:
                summary_fill_cache[fill] = create_solid_fill(styles_root, fill)
            summary_style_cache[key] = create_border_style(
                styles_root,
                fill_id=summary_fill_cache[fill] if fill else 0,
                bold=bool(bold),
                font_color='FFFF0000' if red else None,
                num_fmt_code='[h]:mm:ss' if role == 'time' else None,
                horizontal_alignment={'label': 'right', 'note': 'left', 'index': None, 'text': None}.get(role, 'center'),
                include_border=False,
                font_size='11',
            )
        return summary_style_cache[key]

    header_row_element = ensure_row(sheet_data, 1)
    primary_header_style_id = get_cell_style_id(header_row_element, 'H1')
    # Як у зразку: заголовки D, H, I, J червоні, у H, I, J — перенос рядків.
    red_header_style_id = derive_style(styles_root, get_cell_style_id(header_row_element, 'D1'), red=True)
    red_wrapped_header_style_id = derive_style(styles_root, primary_header_style_id, red=True, wrap=True)
    upsert_inline_string(header_row_element, 'D1', 'Час за компом', style_id=red_header_style_id)
    upsert_inline_string(header_row_element, 'H1', 'Остання активність/загальна активність', style_id=red_wrapped_header_style_id)
    upsert_inline_string(header_row_element, 'I1', 'Завдання (назва, заповнення вручну)', style_id=red_wrapped_header_style_id)
    # Заголовок «Офлайн час» — як у H1 (з рамкою), але з тією ж заливкою, що вся колонка.
    header_cell_xfs = ensure_default_cell_xfs(styles_root)
    header_source_index = int(primary_header_style_id) if primary_header_style_id is not None else 0
    header_source_xf = header_cell_xfs[header_source_index] if header_source_index < len(header_cell_xfs) else header_cell_xfs[0]
    gap_header_xf = copy.deepcopy(header_source_xf)
    gap_header_xf.attrib['fillId'] = str(gap_fill_id)
    gap_header_xf.attrib['applyFill'] = '1'
    header_cell_xfs.append(gap_header_xf)
    header_cell_xfs.attrib['count'] = str(len(header_cell_xfs))
    gap_header_style_id = len(header_cell_xfs) - 1
    upsert_inline_string(header_row_element, 'J1', 'Час на завдання (назва, заповнення вручну)', style_id=red_wrapped_header_style_id)
    upsert_inline_string(header_row_element, f'{PAUSE_COLUMN}1', 'Офлайн час', style_id=gap_header_style_id)
    upsert_inline_string(header_row_element, 'L1', '1хв', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'M1', '2хв', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'N1', '3хв', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'O1', '4хв', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'P1', '5хв', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'Q1', 'Пропущене', style_id=primary_header_style_id)
    upsert_inline_string(header_row_element, 'R1', 'Неточність явар', style_id=primary_header_style_id)

    for row_number in range(2, primary_row_count + 1):
        row_element = ensure_row(sheet_data, row_number)
        convert_existing_cell_to_time(row_element, f'D{row_number}', shared_strings, primary_column_d_style_id)
        convert_existing_cell_to_time(row_element, f'G{row_number}', shared_strings, primary_time_style_id)
        convert_existing_cell_to_time(row_element, f'H{row_number}', shared_strings, primary_time_style_id)

    # (колонка, нижня межа в секундах, верхня межа включно або None)
    duration_bucket_columns = [
        ('L', 25, 119),
        ('M', 120, 179),
        ('N', 180, 239),
        ('O', 240, 299),
        ('P', 300, None),
    ]
    # Короткі паузи (1–24 с) не рахуються ніде, зокрема й у «Час -».
    missed_gap_column = 'Q'
    # Шви по 1–24 с між записами YAware усередині довгих пауз (не перерва в роботі).
    inaccuracy_column = 'R'
    min_pause_seconds = 25

    # Паузи з колонки P як (назва, початок, кінець) у секундах — дублюються в таблицю офлайн-активностей.
    generated_idle_rows = []
    missed_seconds_total = 0
    inaccuracy_seconds_total = 0

    activity_timeline = load_activity_timeline(sheet_data, primary_row_count) if primary_row_count >= 2 else None
    if activity_timeline is None:
        print('ACTIVITY_TIMELINE_MISMATCH')
    else:
        windows, events = activity_timeline
        for offset, window in enumerate(windows):
            row_element = ensure_row(sheet_data, offset + 2)
            upsert_numeric_cell(row_element, f'G{offset + 2}', window['start'] / 86400, style_id=primary_time_style_id)
            upsert_numeric_cell(row_element, f'H{offset + 2}', window['end'] / 86400, style_id=primary_time_style_id)

    for row_number in range(3, primary_row_count + 1):
        row_element = ensure_row(sheet_data, row_number)
        if activity_timeline is None:
            gap_expression = f'G{row_number}-H{row_number - 1}'
            upsert_formula_cell(row_element, f'{PAUSE_COLUMN}{row_number}', f'IF(ROUND(({gap_expression})*86400,0)>={min_pause_seconds},{gap_expression},"")', style_id=gap_duration_style_id)
            # Без точної хронології лишається грубий розрахунок по «Час -» (час без секунд).
            for column_letter_value, lower_bound, upper_bound in duration_bucket_columns:
                seconds_expression = f'ROUND(N({PAUSE_COLUMN}{row_number})*86400,0)'
                condition = f'{seconds_expression}>={lower_bound}'
                if upper_bound is not None:
                    condition = f'AND({condition},{seconds_expression}<={upper_bound})'
                upsert_formula_cell(row_element, f'{column_letter_value}{row_number}', f'IF({condition},{PAUSE_COLUMN}{row_number},"")', style_id=primary_delta_duration_style_id)
            continue

        # Пауза між рядками: коротша за 25 с не рахується ніде (навіть у «Час -»); довша — офлайн-активність у L–P,
        # проміжки без жодних подій — у «Пропущене».
        gap_start = windows[row_number - 3]['end']
        gap_end = windows[row_number - 2]['start']
        gap_seconds = gap_end - gap_start
        if gap_seconds < min_pause_seconds:
            remove_existing_cell(row_element, f'{PAUSE_COLUMN}{row_number}')
            continue
        upsert_numeric_cell(row_element, f'{PAUSE_COLUMN}{row_number}', gap_seconds / 86400, style_id=gap_duration_style_id)
        offline_seconds, uncovered_gaps = split_gap(gap_start, gap_end, events)
        for column_letter_value, lower_bound, upper_bound in duration_bucket_columns:
            if offline_seconds >= lower_bound and (upper_bound is None or offline_seconds <= upper_bound):
                upsert_numeric_cell(row_element, f'{column_letter_value}{row_number}', offline_seconds / 86400, style_id=primary_delta_duration_style_id)
        missed_gaps = [(start, end) for start, end in uncovered_gaps if end - start >= min_pause_seconds]
        missed_seconds = sum(end - start for start, end in missed_gaps)
        missed_seconds_total += missed_seconds
        if missed_seconds:
            upsert_numeric_cell(row_element, f'{missed_gap_column}{row_number}', missed_seconds / 86400, style_id=primary_delta_duration_style_id)
            generated_idle_rows.extend((MISSED_IDLE_NAME, start, end) for start, end in missed_gaps)
        inaccuracy_gaps = [(start, end) for start, end in uncovered_gaps if end - start < min_pause_seconds]
        inaccuracy_seconds = sum(end - start for start, end in inaccuracy_gaps)
        generated_idle_rows.extend((INACCURACY_IDLE_NAME, start, end) for start, end in inaccuracy_gaps if end > start)
        inaccuracy_seconds_total += inaccuracy_seconds
        if inaccuracy_seconds:
            upsert_numeric_cell(row_element, f'{inaccuracy_column}{row_number}', inaccuracy_seconds / 86400, style_id=primary_delta_duration_style_id)

    if primary_row_count >= 2:
        total_row_number = primary_row_count + 1
        total_row_element = ensure_row(sheet_data, total_row_number)
        upsert_formula_cell(total_row_element, f'D{total_row_number}', f'SUM(D2:D{primary_row_count})', style_id=primary_column_d_total_style_id)
        upsert_formula_cell(total_row_element, f'H{total_row_number}', f'MAX(H2:H{primary_row_count})-MIN(G2:G{primary_row_count})', style_id=primary_time_total_style_id)
        if primary_row_count >= 3:
            upsert_formula_cell(total_row_element, f'{PAUSE_COLUMN}{total_row_number}', f'SUM({PAUSE_COLUMN}3:{PAUSE_COLUMN}{primary_row_count})', style_id=gap_total_style_id)
            for column_letter_value in [bucket[0] for bucket in duration_bucket_columns] + [missed_gap_column, inaccuracy_column]:
                upsert_formula_cell(
                    total_row_element,
                    f'{column_letter_value}{total_row_number}',
                    f'SUM({column_letter_value}3:{column_letter_value}{primary_row_count})',
                    style_id=primary_delta_total_style_id,
                )
            # Праворуч від підсумків — сума всіх кошиків L–R для звірки з «Офлайн час».
            upsert_formula_cell(total_row_element, f'S{total_row_number}', f'SUM(L{total_row_number}:{inaccuracy_column}{total_row_number})', style_id=idle_bucket_total_style_id)
            # Порожні клітинки L–R теж отримують заливку, щоб колонки були зафарбовані суцільно; «Офлайн час» — своя, темніша заливка.
            for row_number in range(2, total_row_number + 1):
                row_element = ensure_row(sheet_data, row_number)
                for column_offset in range(column_index(PAUSE_COLUMN), column_index(inaccuracy_column) + 1):
                    cell_reference = f'{column_letter(column_offset)}{row_number}'
                    if find_cell(row_element, cell_reference) is None:
                        empty_style_id = gap_duration_style_id if column_offset == column_index(PAUSE_COLUMN) else primary_delta_duration_style_id
                        upsert_inline_string(row_element, cell_reference, '', style_id=empty_style_id)

    # Найнижчий можливий рядок «Час разом»: порожні рядки таблиці тасок або всі таски
    # трекера + «Поза тасками», якщо їх більше. Офлайн-таблиця — через рядок під ним.
    task_total_row_bound = max(
        task_table_start_row_index + len(task_table_rows) + 1,
        task_table_start_row_index + 2 + len(trello_tasks) + 1,
    )
    # Розподіл рядків активності по тасках трекера.
    def assign_task_segments():
        tasks = []
        for task_data in trello_tasks:
            tasks.append({
                'name': str(task_data.get('name', '')),
                'comment': str(task_data.get('comment', '')),
                'start': trello_time_fraction(task_data.get('start'), report_date_iso, None),
                'due': trello_time_fraction(task_data.get('due'), report_date_iso, None),
                'duration': 0.0,
            })
        tasks.sort(key=lambda task: task['start'] if task['start'] is not None else (task['due'] if task['due'] is not None else 0.0))

        # Невідому межу добудовуємо із сусідньої таски: інакше таска без start або due
        # поглинула б увесь день. Спершу start (зліва направо), потім due.
        for index, task in enumerate(tasks):
            if task['start'] is not None:
                continue
            previous = tasks[index - 1] if index > 0 else None
            if previous is None:
                task['start'] = 0.0
            elif previous['due'] is not None:
                task['start'] = previous['due']
            else:
                task['start'] = previous['start']

        for index, task in enumerate(tasks):
            if task['due'] is None:
                following = tasks[index + 1] if index + 1 < len(tasks) else None
                task['due'] = following['start'] if following is not None else task['start']
            task['due'] = max(task['due'], task['start'])

        # Вікно таски — [start, due] плюс grace на хвіст роботи (due рідко ставлять
        # посекундно). Grace не залазить у наступну таску.
        for index, task in enumerate(tasks):
            following = tasks[index + 1] if index + 1 < len(tasks) else None
            next_start = following['start'] if following is not None else 1.0
            task['window_end'] = min(task['due'] + task_due_grace, max(next_start, task['due']))

        def row_owner_index(row_start, row_end):
            # Рядок активності належить тасці з найбільшим перекриттям; якщо він не
            # потрапляє в жодне вікно — це час поза тасками (-1).
            # Час у рядках — з точністю до хвилини, тож дія на кілька секунд має
            # start == end. Така точка на стику двох тасок (вікно попередньої
            # закінчується там, де починається наступна) потрапляє в обидва вікна —
            # віддаємо її пізнішій тасці: дія, що почалась у момент старту таски,
            # належить їй. Інакше після перерви ці рядки ставали окремим блоком
            # 00:00:00 попередньої таски, відірваним від блоку наступної.
            point_row = row_end <= row_start
            best_index = -1
            best_overlap = 0.0
            for index, task in enumerate(tasks):
                if not point_row:
                    overlap = min(row_end, task['window_end']) - max(row_start, task['start'])
                else:
                    overlap = 1.0 if task['start'] <= row_start <= task['window_end'] else 0.0
                if overlap > best_overlap or (point_row and overlap > 0 and overlap == best_overlap):
                    best_index = index
                    best_overlap = overlap
            return best_index

        rows_info = []
        for row_number in range(2, primary_row_count + 1):
            row_element = ensure_row(sheet_data, row_number)
            row_start = get_numeric_cell_value(row_element, f'G{row_number}')
            if row_start is None:
                continue
            row_end = get_numeric_cell_value(row_element, f'H{row_number}')
            if row_end is None or row_end < row_start:
                row_end = row_start
            rows_info.append((row_number, row_start, row_end, row_owner_index(row_start, row_end)))

        segments = []
        for row_number, row_start, row_end, task_index in rows_info:
            previous = segments[-1] if segments else None
            # Паузи всередині таски (обід, перерва) блок не розривають: їх віднімає
            # «Відміна», тож випадіння ще й з часу таски знімало б їх двічі.
            if previous is not None and previous['task_index'] == task_index:
                previous['last_row'] = row_number
                previous['end'] = max(previous['end'], row_end)
            else:
                segments.append({
                    'task_index': task_index,
                    'first_row': row_number,
                    'last_row': row_number,
                    'start': row_start,
                    'end': row_end,
                })

        # Додаткова перевірка залишку поза тасками: короткий блок (до
        # task_outside_merge) дописуємо до попередньої таски, інакше табличка
        # обростає хвилинними рядками «Поза тасками». Якщо попередньої таски ще
        # не було — беремо найближчу наступну; довгий блок лишається окремо.
        for segment in segments:
            segment['owner_index'] = segment['task_index']
            segment['absorbed'] = False

        for segment_index, segment in enumerate(segments):
            if segment['task_index'] >= 0:
                continue
            if segment['end'] - segment['start'] > task_outside_merge:
                continue
            owner_index = -1
            for previous in reversed(segments[:segment_index]):
                if previous['owner_index'] >= 0:
                    owner_index = previous['owner_index']
                    break
            if owner_index < 0:
                for following in segments[segment_index + 1:]:
                    if following['task_index'] >= 0:
                        owner_index = following['task_index']
                        break
            if owner_index >= 0:
                segment['owner_index'] = owner_index
                segment['absorbed'] = True

        # Сусідні блоки, що після поглинання коротких «Поза тасками» належать одній тасці, — один блок.
        merged_segments = []
        for segment in segments:
            previous = merged_segments[-1] if merged_segments else None
            if previous is not None and previous['owner_index'] == segment['owner_index']:
                previous['last_row'] = segment['last_row']
                previous['end'] = max(previous['end'], segment['end'])
            else:
                merged_segments.append(dict(segment))
        segments = merged_segments
        return tasks, segments

    task_assignment = assign_task_segments() if trello_tasks and primary_row_count >= 2 else None

    # Межі дня (перша і остання дія) у секундах — для підсумку загального часу з відміною.
    activity_starts = [value for value in (get_numeric_cell_value(ensure_row(sheet_data, row_number), f'G{row_number}') for row_number in range(2, primary_row_count + 1)) if value is not None]
    activity_ends = [value for value in (get_numeric_cell_value(ensure_row(sheet_data, row_number), f'H{row_number}') for row_number in range(2, primary_row_count + 1)) if value is not None]
    activity_bounds = (round(min(activity_starts) * 86400), round(max(activity_ends) * 86400)) if activity_starts and activity_ends else None
    offline_analysis = build_idle_table(
        secondary_rows,
        generated_idle_rows,
        primary_employee_name,
        primary_row_count + 1 if primary_row_count >= 3 else None,
        task_total_row_bound + 2,
        activity_bounds=activity_bounds,
    )

    # Звірка для сайту — ті самі величини, що формули під зведенням офлайну у файлі:
    # D — час за комп'ютером, H−G — загальна активність, «Час -» — паузи від 25 с.
    if offline_analysis is not None and primary_row_count >= 3:
      try:
        def sheet_seconds(column, row_number):
            value = get_numeric_cell_value(ensure_row(sheet_data, row_number), f'{column}{row_number}')
            return None if value is None else int(round(value * 86400))

        computer_seconds = sum(sheet_seconds('D', row_number) or 0 for row_number in range(2, primary_row_count + 1))
        starts = [value for value in (sheet_seconds('G', row_number) for row_number in range(2, primary_row_count + 1)) if value is not None]
        ends = [value for value in (sheet_seconds('H', row_number) for row_number in range(2, primary_row_count + 1)) if value is not None]
        pause_seconds = 0
        for row_number in range(3, primary_row_count + 1):
            gap_start = sheet_seconds('H', row_number - 1)
            gap_end = sheet_seconds('G', row_number)
            if gap_start is not None and gap_end is not None and gap_end - gap_start >= min_pause_seconds:
                pause_seconds += gap_end - gap_start
        activity_seconds = max(ends) - min(starts) if starts and ends else None
        offline_analysis['reconciliation'] = {
            'computer_seconds': computer_seconds,
            'activity_seconds': activity_seconds,
            'difference_seconds': abs(activity_seconds - computer_seconds) if activity_seconds is not None else None,
            'pause_seconds': pause_seconds,
            'detail_seconds': offline_analysis['overall']['total_seconds'],
            'missed_seconds': missed_seconds_total if activity_timeline is not None else None,
            'inaccuracy_seconds': inaccuracy_seconds_total if activity_timeline is not None else None,
            'task_seconds': None,
        }
      except Exception:
        # Звірка лише для сайту — без неї розбір усе одно корисний, файл не чіпаємо.
        offline_analysis.pop('reconciliation', None)

    # Клітинки з формулами, куди після розподілу тасок підставляється підсумок «Час разом».
    task_time_total_cells = []
    for row_number, row_values in enumerate(secondary_rows, start=1):
        row_element = ensure_row(sheet_data, row_number)
        for offset, cell_data in enumerate(row_values):
            cell_reference = f'{column_letter(start_column_index + offset)}{row_number}'
            if offset == 0 and 'rowIndexNumber' in cell_data and start_column_index > 0:
                upsert_numeric_cell(row_element, f'{column_letter(start_column_index - 1)}{row_number}', cell_data['rowIndexNumber'], style_id=summary_style('index', red=True))
            if 'seconds' in cell_data:
                upsert_numeric_cell(row_element, cell_reference, cell_data['seconds'] / 86400, style_id=idle_bucket_style_id)
                continue
            if 'durationSeconds' in cell_data:
                upsert_numeric_cell(row_element, cell_reference, cell_data['durationSeconds'] / 86400, style_id=idle_duration_style_id)
                continue
            if 'formula' in cell_data:
                upsert_formula_cell(row_element, cell_reference, cell_data['formula'], style_id=idle_bucket_total_style_id)
                continue
            if cell_data.get('isSpacerCell'):
                continue
            if 'summaryRole' in cell_data:
                role_style_id = summary_style(cell_data['summaryRole'], cell_data.get('bold'), cell_data.get('red'), cell_data.get('fill'))
                if 'plainNumber' in cell_data:
                    upsert_numeric_cell(row_element, cell_reference, cell_data['plainNumber'], style_id=role_style_id)
                elif 'plainSeconds' in cell_data:
                    upsert_numeric_cell(row_element, cell_reference, cell_data['plainSeconds'] / 86400, style_id=role_style_id)
                elif 'plainFormula' in cell_data:
                    if TASK_TIME_TOTAL_PLACEHOLDER in cell_data['plainFormula']:
                        task_time_total_cells.append((row_element, cell_reference, cell_data['plainFormula'], role_style_id))
                    else:
                        upsert_formula_cell(row_element, cell_reference, cell_data['plainFormula'], style_id=role_style_id)
                elif cell_data.get('value'):
                    upsert_inline_string(row_element, cell_reference, str(cell_data['value']), style_id=role_style_id)
                continue
            if cell_data.get('plain'):
                if cell_data.get('value'):
                    upsert_inline_string(row_element, cell_reference, str(cell_data['value']), style_id=idle_summary_bold_style_id if cell_data.get('bold') else None)
                continue
            if 'plainNumber' in cell_data:
                upsert_numeric_cell(row_element, cell_reference, cell_data['plainNumber'], style_id=idle_summary_bold_style_id if cell_data.get('bold') else None)
                continue
            if 'plainFormula' in cell_data:
                if cell_data.get('red'):
                    formula_style_id = idle_summary_red_style_id
                else:
                    formula_style_id = idle_summary_bold_duration_style_id if cell_data.get('bold') else idle_summary_duration_style_id
                if TASK_TIME_TOTAL_PLACEHOLDER in cell_data['plainFormula']:
                    task_time_total_cells.append((row_element, cell_reference, cell_data['plainFormula'], formula_style_id))
                    continue
                upsert_formula_cell(row_element, cell_reference, cell_data['plainFormula'], style_id=formula_style_id)
                continue
            if 'plainSeconds' in cell_data:
                upsert_numeric_cell(row_element, cell_reference, cell_data['plainSeconds'] / 86400, style_id=idle_summary_bold_duration_style_id if cell_data.get('bold') else idle_summary_duration_style_id)
                continue
            if 'idleStyle' in cell_data:
                upsert_inline_string(row_element, cell_reference, str(cell_data.get('value', '')), style_id=idle_bucket_header_style_id if cell_data['idleStyle'] == 'header' else idle_bucket_plain_style_id)
                continue
            cell_value = str(cell_data.get('value', ''))
            upsert_inline_string(row_element, cell_reference, cell_value)
            style_id = summary_border_style_id
            summary_total_cell_reference = f"{column_letter(start_column_index + len(secondary_rows[0]) - 1)}2" if secondary_rows and secondary_rows[0] else None
            if row_number == 1:
                # Заголовки зведення — червоні, з переносом, по центру, як у зразку.
                style_id = summary_header_red_style_id
            elif cell_reference == summary_total_cell_reference:
                style_id = summary_highlight_style_id
            elif cell_data.get('isSectionTitle'):
                style_id = summary_highlight_style_id
            for cell in row_element.findall(f'{{{MAIN_NS}}}c'):
                if cell.attrib.get('r') == cell_reference:
                    cell.attrib['s'] = str(style_id)
                    break

    if primary_employee_name:
        summary_employee_cell_reference = f'{column_letter(start_column_index + 1)}2'
        summary_row_element = ensure_row(sheet_data, 2)
        upsert_inline_string(summary_row_element, summary_employee_cell_reference, primary_employee_name, style_id=summary_border_style_id)

    for row_offset, row_values in enumerate(task_table_rows):
        row_number = task_table_start_row_index + row_offset + 1
        row_element = ensure_row(sheet_data, row_number)
        for offset, cell_data in enumerate(row_values):
            cell_value = str(cell_data.get('value', ''))
            cell_reference = f'{column_letter(task_table_start_column_index + offset)}{row_number}'
            is_to_fill = not cell_data.get('isTaskTableHeader') and offset == TASK_COMMENT_OFFSET and not cell_value
            upsert_inline_string(row_element, cell_reference, TASK_COMMENT_PLACEHOLDER if is_to_fill else cell_value)
            if cell_data.get('isTaskTableHeader'):
                style_id = task_table_header_style_id
            elif is_to_fill:
                style_id = task_table_to_fill_style_id
            elif offset == len(row_values) - 1:
                style_id = task_table_time_cell_style_id
            else:
                style_id = task_table_cell_style_id
            for cell in row_element.findall(f'{{{MAIN_NS}}}c'):
                if cell.attrib.get('r') == cell_reference:
                    cell.attrib['s'] = str(style_id)
                    break

    # Коментар до таски — довгий текст, тож його колонка вдвічі ширша за звичайну.
    comment_column_index = task_table_start_column_index + 2
    set_column_width(worksheet_root, comment_column_index, get_column_width(worksheet_root, comment_column_index) * 2)
    # Порожня колонка між основною таблицею і зведенням (T) — вузька, як відступ.
    if start_column_index >= 1:
        set_column_width(worksheet_root, start_column_index - 1, 5.5)

    # --- Розподіл шкали часу по тасках Trello (колонка I) + табличка тасок ---
    if trello_tasks and primary_row_count >= 2:
        tasks, segments = task_assignment

        # Блоки тасок: в I — назва (з переносом), у J — час блоку формулою
        # «перша дія наступного блоку − перша дія блоку» (в останнього — до його останньої
        # активності); без заливок, обидві колонки з'єднані на всю висоту блоку. Пауза між
        # тасками (обід) додається до попередньої таски, тож сума тасок дорівнює загальній
        # активності дня. Таблиця тасок і підсумок під I посилаються на ці клітинки.
        task_block_time_style_id = create_border_style(styles_root, num_fmt_code='hh:mm:ss', include_border=False)
        task_block_name_style_id = create_border_style(styles_root, include_border=False, wrap_text=True)

        outside_duration = 0.0
        # Без паузи після блоку: за цим числом бекенд блокує звіт, а обід — не робочий час.
        outside_active_duration = 0.0
        outside_blocks = []
        for task in tasks:
            task['blocks'] = []
        merge_references = []
        for segment_index, segment in enumerate(segments):
            first_row = segment['first_row']
            last_row = segment['last_row']
            block_start = get_numeric_cell_value(ensure_row(sheet_data, first_row), f'G{first_row}')
            active_end = get_numeric_cell_value(ensure_row(sheet_data, last_row), f'H{last_row}')
            if segment_index + 1 < len(segments):
                next_first_row = segments[segment_index + 1]['first_row']
                block_end = get_numeric_cell_value(ensure_row(sheet_data, next_first_row), f'G{next_first_row}')
                block_formula = f'G{next_first_row}-G{first_row}'
            else:
                block_end = active_end
                block_formula = f'H{last_row}-G{first_row}'
            block_duration = block_end - block_start if block_start is not None and block_end is not None else 0.0
            owner_index = segment['owner_index']
            if owner_index < 0:
                block_name = 'Поза тасками'
                outside_duration += block_duration
                if block_start is not None and active_end is not None:
                    outside_active_duration += active_end - block_start
                outside_blocks.append(first_row)
            else:
                task = tasks[owner_index]
                block_name = task['name']
                task['duration'] += block_duration
                task['blocks'].append(first_row)

            first_row_element = ensure_row(sheet_data, first_row)
            upsert_inline_string(first_row_element, f'I{first_row}', block_name, style_id=task_block_name_style_id)
            upsert_formula_cell(first_row_element, f'J{first_row}', block_formula, style_id=task_block_time_style_id)
            for row_number in range(first_row + 1, last_row + 1):
                row_element = ensure_row(sheet_data, row_number)
                upsert_styled_blank_cell(row_element, f'I{row_number}', task_block_name_style_id)
                upsert_styled_blank_cell(row_element, f'J{row_number}', task_block_time_style_id)
            if last_row > first_row:
                merge_references.append(f'I{first_row}:I{last_row}')
                merge_references.append(f'J{first_row}:J{last_row}')

        # Під колонкою I, у рядку підсумків основної таблиці, — сума часу всіх блоків із J.
        task_sum_row_number = primary_row_count + 1
        block_first_rows = [segment['first_row'] for segment in segments]
        upsert_formula_cell(
            ensure_row(sheet_data, task_sum_row_number),
            f'I{task_sum_row_number}',
            '+'.join(f'J{row_number}' for row_number in reversed(block_first_rows)) or '0',
            style_id=task_block_time_style_id,
        )

        if merge_references:
            merge_cells = worksheet_root.find(f'{{{MAIN_NS}}}mergeCells')
            if merge_cells is None:
                merge_cells = ET.Element(f'{{{MAIN_NS}}}mergeCells')
                worksheet_children = list(worksheet_root)
                worksheet_root.insert(worksheet_children.index(sheet_data) + 1, merge_cells)
            for reference in merge_references:
                ET.SubElement(merge_cells, f'{{{MAIN_NS}}}mergeCell', {'ref': reference})
            merge_cells.attrib['count'] = str(len(merge_cells))

        # Час, не покритий жодною таскою і завеликий, щоб приклеїтись до сусідньої,
        # показуємо окремим рядком — щоб підсумок тасок лишався рівним активному часу
        # дня, а не тихо дописувався останній тасці.
        # Менш як пів секунди — це похибка float від різниць часток доби, а не
        # робочий час: такий рядок показав би 00:00:00. Бекенду віддаємо час без
        # паузи після блоку, з тим самим порогом, щоб звіт не блокувався через похибку.
        outside_seconds_total = int(round(outside_active_duration * 86400)) if outside_active_duration >= 0.5 / 86400.0 else 0

        if outside_duration >= 0.5 / 86400.0:
            tasks.append({
                'name': 'Поза тасками',
                'comment': '',
                'duration': outside_duration,
                'blocks': outside_blocks,
            })

        # Табличка тасок: Назва таски / Коментар / Час; час — посилання на блоки таски в I.
        task_wrapped_text_style_id = create_border_style(styles_root, wrap_text=True)

        name_column = column_letter(task_table_start_column_index + 1)
        comment_column = column_letter(task_table_start_column_index + 2)
        time_column = column_letter(task_table_start_column_index + 3)
        first_task_row = task_table_start_row_index + 2
        # Підсумок — під усіма рядками таблиці тасок (і під тасками, якщо їх більше).
        total_row_number = max(task_table_start_row_index + len(task_table_rows) + 1, first_task_row + len(tasks))

        for offset, task in enumerate(tasks):
            row_number = first_task_row + offset
            row_element = ensure_row(sheet_data, row_number)
            upsert_inline_string(row_element, f'{name_column}{row_number}', task['name'], style_id=task_wrapped_text_style_id)
            if task['comment']:
                upsert_inline_string(row_element, f'{comment_column}{row_number}', task['comment'], style_id=task_wrapped_text_style_id)
            elif row_number > task_table_start_row_index + len(task_table_rows):
                # Рядок нижче заготовлених — «to fill» там ще немає.
                upsert_inline_string(row_element, f'{comment_column}{row_number}', TASK_COMMENT_PLACEHOLDER, style_id=task_table_to_fill_style_id)
            if task['blocks']:
                upsert_formula_cell(row_element, f'{time_column}{row_number}', '+'.join(f'J{block_row}' for block_row in task['blocks']), style_id=task_table_time_cell_style_id)
            else:
                upsert_numeric_cell(row_element, f'{time_column}{row_number}', 0, style_id=task_table_time_cell_style_id)

        upsert_formula_cell(
            ensure_row(sheet_data, total_row_number),
            f'{time_column}{total_row_number}',
            task_time_sum_formula(time_column, first_task_row, total_row_number - 1),
            style_id=task_table_time_total_style_id,
        )
        if offline_analysis is not None and offline_analysis.get('reconciliation'):
            try:
                offline_analysis['reconciliation']['task_seconds'] = int(round(sum(task['duration'] for task in tasks) * 86400))
            except Exception:
                pass
        for task_time_row_element, task_time_reference, task_time_formula, task_time_style_id in task_time_total_cells:
            upsert_formula_cell(task_time_row_element, task_time_reference, task_time_formula.replace(TASK_TIME_TOTAL_PLACEHOLDER, f'{time_column}{total_row_number}'), style_id=task_time_style_id)
    else:
        # Тасок з трекера немає — блоки в I/J розмічають вручну; під I — сума їхнього часу з J.
        if primary_row_count >= 2:
            manual_task_sum_row_number = primary_row_count + 1
            upsert_formula_cell(
                ensure_row(sheet_data, manual_task_sum_row_number),
                f'I{manual_task_sum_row_number}',
                f'SUM(J2:J{primary_row_count})',
                style_id=create_border_style(styles_root, num_fmt_code='hh:mm:ss', include_border=False),
            )
    if not (trello_tasks and primary_row_count >= 2) and task_table_rows and len(task_table_rows) > 1:
        # Тасок з трекера немає — таблицю заповнюють вручну, тож підсумок однаково рахується формулою.
        time_column = column_letter(task_table_start_column_index + 3)
        first_task_row = task_table_start_row_index + 2
        total_row_number = task_table_start_row_index + len(task_table_rows) + 1
        upsert_formula_cell(
            ensure_row(sheet_data, total_row_number),
            f'{time_column}{total_row_number}',
            task_time_sum_formula(time_column, first_task_row, total_row_number - 1),
            style_id=task_table_time_total_style_id,
        )
        for task_time_row_element, task_time_reference, task_time_formula, task_time_style_id in task_time_total_cells:
            upsert_formula_cell(task_time_row_element, task_time_reference, task_time_formula.replace(TASK_TIME_TOTAL_PLACEHOLDER, f'{time_column}{total_row_number}'), style_id=task_time_style_id)

    # Усі числові значення (числа, формули й текст із самих цифр, як-от «01:23:45») — по центру колонки.
    def is_numeric_text(text):
        text = (text or '').strip()
        return any(ch.isdigit() for ch in text) and all(ch.isdigit() or ch in ' :.,%+-' for ch in text)

    def cell_text(cell):
        cell_type = cell.attrib.get('t')
        if cell_type == 'inlineStr':
            return ''.join(t.text or '' for t in cell.iter(f'{{{MAIN_NS}}}t'))
        value_element = cell.find(f'{{{MAIN_NS}}}v')
        if cell_type == 's' and value_element is not None and value_element.text is not None:
            index = int(value_element.text)
            return shared_strings[index] if index < len(shared_strings) else ''
        return value_element.text if value_element is not None else ''

    def is_numeric_cell(cell):
        cell_type = cell.attrib.get('t')
        if cell.find(f'{{{MAIN_NS}}}f') is not None:
            return True
        if cell_type in (None, 'n'):
            return cell.find(f'{{{MAIN_NS}}}v') is not None
        if cell_type in ('inlineStr', 's', 'str'):
            return is_numeric_text(cell_text(cell))
        return False

    center_cell_xfs = ensure_default_cell_xfs(styles_root)
    centered_style_ids = {}

    def centered_style_id(style_id):
        if style_id not in centered_style_ids:
            source_xf = center_cell_xfs[style_id] if style_id < len(center_cell_xfs) else center_cell_xfs[0]
            source_alignment = source_xf.find(f'{{{MAIN_NS}}}alignment')
            if source_alignment is not None and source_alignment.attrib.get('horizontal') == 'center':
                centered_style_ids[style_id] = style_id
            else:
                xf = ET.SubElement(center_cell_xfs, source_xf.tag, dict(source_xf.attrib))
                alignment_attributes = dict(source_alignment.attrib) if source_alignment is not None else {}
                alignment_attributes['horizontal'] = 'center'
                ET.SubElement(xf, f'{{{MAIN_NS}}}alignment', alignment_attributes)
                for child in source_xf:
                    if child.tag != f'{{{MAIN_NS}}}alignment':
                        xf.append(copy.deepcopy(child))
                xf.attrib['applyAlignment'] = '1'
                centered_style_ids[style_id] = len(center_cell_xfs) - 1
                center_cell_xfs.attrib['count'] = str(len(center_cell_xfs))
        return centered_style_ids[style_id]

    for cell in sheet_data.iter(f'{{{MAIN_NS}}}c'):
        # Блоки тасок (I — назва, J — час) — без вирівнювання, як у зразку.
        if split_cell_reference(cell.attrib.get('r', 'A1'))[0] in ('I', 'J'):
            continue
        if is_numeric_cell(cell):
            cell.attrib['s'] = str(centered_style_id(int(cell.attrib.get('s', '0'))))

    dimension = worksheet_root.find(f'{{{MAIN_NS}}}dimension')
    if dimension is not None:
        current_ref = dimension.attrib.get('ref', 'A1')
        start_ref, _, end_ref = current_ref.partition(':')
        end_ref = end_ref or start_ref
        _, end_row = split_cell_reference(end_ref)
        end_column = column_index(split_cell_reference(end_ref)[0])
        widest_secondary_row = max((len(row) for row in secondary_rows), default=1)
        widest_task_table_row = max((len(row) for row in task_table_rows), default=1)
        final_end_column = max(end_column, start_column_index + widest_secondary_row - 1, task_table_start_column_index + widest_task_table_row - 1)
        final_end_row = max(end_row, len(secondary_rows), primary_row_count + 1 if primary_row_count >= 3 else primary_row_count, task_table_start_row_index + len(task_table_rows) + 1)
        dimension.attrib['ref'] = f'{start_ref}:{column_letter(final_end_column)}{final_end_row}'

    worksheet_tree.write(worksheet_path, encoding='utf-8', xml_declaration=True)
    styles_tree.write(styles_path, encoding='utf-8', xml_declaration=True)

    if os.path.exists(output_path):
        os.remove(output_path)

    with zipfile.ZipFile(output_path, 'w', zipfile.ZIP_DEFLATED) as target_archive:
        for root, _, files in os.walk(temp_directory):
            for file_name in files:
                absolute_path = os.path.join(root, file_name)
                archive_name = os.path.relpath(absolute_path, temp_directory).replace(os.sep, '/')
                target_archive.write(absolute_path, archive_name)

if task_coverage_path:
    with open(task_coverage_path, 'w', encoding='utf-8') as coverage_file:
        json.dump({'outside_seconds': outside_seconds_total, 'offline': offline_analysis}, coverage_file, ensure_ascii=False)
