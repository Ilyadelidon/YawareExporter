# Читає рядки xlsx-звіту офлайн-активностей Yaware і друкує їх JSON-масивом.
# Запускається воркером export-yaware-xls.mjs; параметри — через змінні середовища.
import json, os, xml.etree.ElementTree as ET, zipfile

MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships'
OFF_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
source_path = os.environ['IDLE_XLS_PATH']

def load_shared_strings(archive):
    try:
        with archive.open('xl/sharedStrings.xml') as f:
            root = ET.parse(f).getroot()
        result = []
        for si in root.findall(f'{{{MAIN_NS}}}si'):
            parts = []
            t = si.find(f'{{{MAIN_NS}}}t')
            if t is not None and t.text:
                parts.append(t.text)
            for rt in si.findall(f'.//{{{MAIN_NS}}}r/{{{MAIN_NS}}}t'):
                if rt.text:
                    parts.append(rt.text)
            result.append(''.join(parts))
        return result
    except Exception:
        return []

def get_cell_text(cell, shared):
    t = cell.attrib.get('t', '')
    v = cell.find(f'{{{MAIN_NS}}}v')
    if t == 's':
        idx = int(v.text) if v is not None and v.text else 0
        return shared[idx] if 0 <= idx < len(shared) else ''
    if t == 'inlineStr':
        node = cell.find(f'{{{MAIN_NS}}}is/{{{MAIN_NS}}}t')
        return (node.text or '') if node is not None else ''
    return (v.text or '') if v is not None else ''

def col_idx(ref):
    letters = ''.join(c for c in ref if c.isalpha())
    n = 0
    for c in letters:
        n = n * 26 + (ord(c.upper()) - 64)
    return n - 1

with zipfile.ZipFile(source_path) as archive:
    shared = load_shared_strings(archive)
    with archive.open('xl/workbook.xml') as f:
        wb_root = ET.parse(f).getroot()
    first_sheet = wb_root.find(f'{{{MAIN_NS}}}sheets/{{{MAIN_NS}}}sheet')
    r_id = first_sheet.attrib.get(f'{{{OFF_REL_NS}}}id')
    with archive.open('xl/_rels/workbook.xml.rels') as f:
        rels_root = ET.parse(f).getroot()
    ws_target = next(
        (r.attrib['Target'] for r in rels_root.findall(f'{{{REL_NS}}}Relationship') if r.attrib.get('Id') == r_id),
        None
    )
    ws_path = ws_target if ws_target and ws_target.startswith('xl/') else f'xl/{ws_target}'
    with archive.open(ws_path) as f:
        ws_root = ET.parse(f).getroot()
    sheet_data = ws_root.find(f'{{{MAIN_NS}}}sheetData')
    rows = []
    for row_el in sheet_data.findall(f'{{{MAIN_NS}}}row'):
        cells = {}
        for cell in row_el.findall(f'{{{MAIN_NS}}}c'):
            ref = cell.attrib.get('r', '')
            if ref:
                cells[col_idx(ref)] = get_cell_text(cell, shared)
        if cells:
            max_col = max(cells)
            rows.append([cells.get(i, '') for i in range(max_col + 1)])
    print(json.dumps(rows, ensure_ascii=False))
