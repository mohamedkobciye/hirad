<?php
declare(strict_types=1);

/*
 |--------------------------------------------------------------------------
 | Import products & stock from Excel (.xlsx) or CSV
 |--------------------------------------------------------------------------
 | Every sheet that has a header row with "Product" and "Quantity" is one
 | supplier invoice. Above the header: Supplier, Invoice No, Date, Paid by,
 | Amount paid. A sheet called "Categories" (Category | Department) sets up
 | the category list. Each invoice is saved as a normal purchase, so stock,
 | weighted-average cost, supplier history and payments are all correct.
 |
 | .xlsx files are read without any extra PHP extension (ZipArchive is used
 | when it is available, otherwise a small built-in zip reader).
 */

const IMPORT_MAX_LINES = 2000;

/* =========================================================================
 |  Reading files
 * ========================================================================= */

/** Read all entries of a zip file: [name => contents]. Only the files we need are inflated. */
function import_zip_read(string $path, callable $want): array
{
    $out = [];
    if (class_exists('ZipArchive')) {
        $z = new ZipArchive();
        if ($z->open($path) === true) {
            for ($i = 0; $i < $z->numFiles; $i++) {
                $name = (string)$z->getNameIndex($i);
                if ($want($name)) {
                    $out[$name] = (string)$z->getFromIndex($i);
                }
            }
            $z->close();
            return $out;
        }
    }
    // Built-in reader (central directory → local headers → deflate)
    $data = (string)@file_get_contents($path);
    $eocd = strrpos($data, "\x50\x4b\x05\x06");
    if ($eocd === false) {
        throw new RuntimeException('This file is not a valid Excel (.xlsx) file.');
    }
    $e = unpack('vdisk/vcdisk/ventries_disk/ventries/Vsize/Voffset', substr($data, $eocd + 4, 16));
    $p = (int)$e['offset'];
    for ($n = 0; $n < (int)$e['entries']; $n++) {
        if (substr($data, $p, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $c = unpack('vmade/vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/vint/Vext/Vlocal', substr($data, $p + 4, 42));
        $name = substr($data, $p + 46, $c['nlen']);
        $p += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
        if (!$want($name)) {
            continue;
        }
        $l = unpack('vneed/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen', substr($data, $c['local'] + 4, 26));
        $raw = substr($data, $c['local'] + 30 + $l['nlen'] + $l['elen'], $c['csize']);
        if ((int)$c['method'] === 8) {
            $raw = @gzinflate($raw);
            if ($raw === false) {
                throw new RuntimeException('Could not read part of the Excel file (' . $name . ').');
            }
        } elseif ((int)$c['method'] !== 0) {
            throw new RuntimeException('This Excel file uses a compression the importer cannot read. Save it again in Excel, or save each sheet as CSV.');
        }
        $out[$name] = $raw;
    }
    return $out;
}

function import_xml(string $xml): SimpleXMLElement
{
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT);
    libxml_use_internal_errors($prev);
    if ($x === false) {
        throw new RuntimeException('The Excel file could not be read (damaged XML).');
    }
    return $x;
}

/** Column letters → 0-based index (A = 0, AA = 26). */
function import_col(string $ref): int
{
    $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref));
    $n = 0;
    foreach (str_split($letters) as $ch) {
        $n = $n * 26 + (ord($ch) - 64);
    }
    return max(0, $n - 1);
}

/** All sheets of an .xlsx file: [sheet name => [[cell, cell, ...], ...]] (values: string|float|null). */
function import_read_xlsx(string $path): array
{
    $files = import_zip_read($path, fn(string $n) => $n === 'xl/workbook.xml' || $n === 'xl/_rels/workbook.xml.rels'
        || $n === 'xl/sharedStrings.xml' || str_starts_with($n, 'xl/worksheets/sheet'));
    if (!isset($files['xl/workbook.xml'])) {
        throw new RuntimeException('This file is not an Excel workbook (.xlsx).');
    }
    $strings = [];
    if (isset($files['xl/sharedStrings.xml'])) {
        foreach (import_xml($files['xl/sharedStrings.xml'])->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string)$si->t;
            } else {
                $t = '';
                foreach ($si->r as $r) {
                    $t .= (string)$r->t;
                }
                $strings[] = $t;
            }
        }
    }
    $rels = [];
    if (isset($files['xl/_rels/workbook.xml.rels'])) {
        foreach (import_xml($files['xl/_rels/workbook.xml.rels'])->Relationship as $r) {
            $target = ltrim((string)$r['Target'], '/');
            $rels[(string)$r['Id']] = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
        }
    }
    $wb = import_xml($files['xl/workbook.xml']);
    $sheets = [];
    $i = 0;
    foreach ($wb->sheets->sheet as $s) {
        $i++;
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $file = $rels[$rid] ?? 'xl/worksheets/sheet' . $i . '.xml';
        if (!isset($files[$file])) {
            continue;
        }
        $rows = [];
        $x = import_xml($files[$file]);
        foreach ($x->sheetData->row as $row) {
            $r = (int)$row['r'] - 1;
            $cells = [];
            foreach ($row->c as $c) {
                $col = import_col((string)$c['r']);
                $t = (string)$c['t'];
                if ($t === 's') {
                    $v = $strings[(int)$c->v] ?? '';
                } elseif ($t === 'inlineStr') {
                    $v = (string)$c->is->t;
                } elseif ($t === 'str' || $t === 'e') {
                    $v = (string)$c->v;
                } elseif ($t === 'b') {
                    $v = (string)$c->v === '1' ? 'TRUE' : 'FALSE';
                } else {
                    $v = isset($c->v) && (string)$c->v !== '' ? (float)$c->v : null;
                }
                $cells[$col] = is_string($v) ? trim($v) : $v;
            }
            if ($cells) {
                $max = max(array_keys($cells));
                $line = array_fill(0, $max + 1, null);
                foreach ($cells as $k => $v) {
                    $line[$k] = $v;
                }
                $rows[$r] = $line;
            }
        }
        ksort($rows);
        $sheets[(string)$s['name']] = array_values($rows);
    }
    return $sheets;
}

/** A CSV file as one sheet (comma, semicolon or tab separated; UTF-8 or Excel ANSI). */
function import_read_csv(string $path, string $name): array
{
    $text = (string)@file_get_contents($path);
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    $first = strtok($text, "\n") ?: '';
    $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    $rows = [];
    $fh = fopen('php://memory', 'r+');
    fwrite($fh, $text);
    rewind($fh);
    while (($r = fgetcsv($fh, 0, $sep, '"', '\\')) !== false) {
        $rows[] = array_map(fn($v) => $v === null ? null : trim((string)$v), $r);
    }
    fclose($fh);
    return [pathinfo($name, PATHINFO_FILENAME) => $rows];
}

/* =========================================================================
 |  Understanding the sheets
 * ========================================================================= */

function import_norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = str_replace(['–', '—', '‐'], '-', $s);
    return preg_replace('/\s+/u', ' ', $s);
}

/** Number from a cell ("$1,200.50", "1 200", 3.5). null when empty / not a number. */
function import_num(mixed $v): ?float
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_float($v) || is_int($v)) {
        return (float)$v;
    }
    $s = str_replace([',', '$', ' ', "\u{00a0}"], '', (string)$v);
    return is_numeric($s) ? (float)$s : null;
}

/** Date from a cell: Excel serial number, 2026-10-26, 26/10/2026 or 26-10-2026. */
function import_date(mixed $v): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (is_float($v) || (is_string($v) && is_numeric($v) && (float)$v > 20000 && (float)$v < 80000)) {
        return gmdate('Y-m-d', (int)round(((float)$v - 25569) * 86400));
    }
    $s = trim((string)$v);
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})/', $s, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    return null;
}

/** Unit word → product unit code. */
function import_unit(?string $u): ?string
{
    $u = import_norm((string)$u);
    if ($u === '') {
        return 'pcs';
    }
    $map = [
        'pcs' => ['piece', 'pieces', 'pc', 'pcs', 'each', 'item', 'xabo'],
        'box' => ['box', 'boxes', 'bx'],
        'pack' => ['pack', 'packs'],
        'packet' => ['packet', 'packets', 'pkt'],
        'dozen' => ['dozen', 'doz', 'dz'],
        'ream' => ['ream', 'reams', 'rim'],
        'set' => ['set', 'sets'],
        'copy' => ['copy', 'copies'],
        'roll' => ['roll', 'rolls'],
        'bottle' => ['bottle', 'bottles'],
        'metre' => ['metre', 'metres', 'meter', 'meters', 'm', 'mtr'],
        'sheet' => ['sheet', 'sheets'],
        'carton' => ['carton', 'cartons', 'ctn'],
        'bundle' => ['bundle', 'bundles'],
    ];
    foreach ($map as $code => $words) {
        if (in_array($u, $words, true) || $u === $code) {
            return $code;
        }
    }
    return null;
}

/** Department label → category kind. */
function import_department(?string $d): ?string
{
    $d = import_norm((string)$d);
    if ($d === '') {
        return null;
    }
    foreach (['stationery' => 'stationery', 'printing' => 'printing', 'accessor' => 'accessory', 'device' => 'device', 'book' => 'book', 'other' => 'other'] as $needle => $kind) {
        if (str_contains($d, $needle)) {
            return $kind;
        }
    }
    return null;
}

/** Find the header row (containing all $need words) → [row index, [field => column]]. */
function import_header(array $rows, array $fields, array $need): ?array
{
    foreach (array_slice($rows, 0, 40, true) as $ri => $row) {
        $heads = [];
        foreach ($row as $ci => $cell) {
            $h = import_norm((string)$cell);
            if ($h !== '') {
                $heads[$ci] = $h;
            }
        }
        // Names are listed most specific first: "how much each one" wins over "qty"
        $map = [];
        $used = [];
        foreach ($fields as $field => $names) {
            foreach ($names as $name) {
                $ci = array_search($name, $heads, true);
                if ($ci !== false && !isset($used[$ci])) {
                    $map[$field] = $ci;
                    $used[$ci] = true;
                    break;
                }
            }
        }
        if (count(array_intersect($need, array_keys($map))) === count($need)) {
            return [$ri, $map];
        }
    }
    return null;
}

/**
 * Turn the sheets into categories + invoices.
 * Returns ['categories' => [name => kind], 'invoices' => [...], 'errors' => [...], 'skipped_sheets' => [...]].
 */
function import_parse(array $sheets): array
{
    $result = ['categories' => [], 'invoices' => [], 'errors' => [], 'skipped_sheets' => []];
    $lineFields = [
        'product' => ['product', 'product name', 'description', 'item', 'name', 'magaca'],
        'sku' => ['sku', 'code', 'barcode', 'sku / barcode'],
        'category' => ['category', 'qaybta'],
        'department' => ['department'],
        'unit' => ['unit', 'sold per'],
        'qty' => ['quantity received', 'how much each one', 'pieces', 'quantity', 'qty'],
        'total' => ['total cost', 'amount (usd)', 'amount', 'line total', 'total'],
        'unit_cost' => ['cost per unit', 'unit cost', 'cost (usd)', 'cost'],
        'sell' => ['selling price', 'sell price', 'sale price', 'price'],
        'alert' => ['alert', 'alert when stock', 'reorder level'],
        'pack_size' => ['pieces per box', 'pieces in one box', 'pcs per box', 'pcs in one box', 'per box', 'pieces per pack', 'pieces per dozen', 'pack size', 'box size'],
    ];
    $total = 0;
    foreach ($sheets as $sheetName => $rows) {
        $sn = import_norm((string)$sheetName);
        if ($sn === 'read me' || $sn === 'readme' || $sn === 'how to use') {
            continue;
        }
        // Categories sheet
        $ch = import_header($rows, ['name' => ['category', 'category name'], 'dept' => ['department'], 'note' => ['what goes here', 'description', 'notes']], ['name', 'dept']);
        if ($ch && !import_header($rows, $lineFields, ['product', 'qty'])) {
            [$hr, $map] = $ch;
            foreach (array_slice($rows, $hr + 1) as $row) {
                $name = trim((string)($row[$map['name']] ?? ''));
                if ($name === '') {
                    continue;
                }
                $kind = import_department((string)($row[$map['dept']] ?? ''));
                if (!$kind) {
                    $result['errors'][] = 'Categories: "' . $name . '" has no valid department (use Stationery, Printing supplies, Electronic accessories, Electronic devices, Books or Other).';
                    continue;
                }
                $result['categories'][mb_substr($name, 0, 100)] = $kind;
            }
            continue;
        }
        // Invoice sheet
        $hdr = import_header($rows, $lineFields, ['product', 'qty']);
        if (!$hdr) {
            $result['skipped_sheets'][] = (string)$sheetName;
            continue;
        }
        [$hr, $map] = $hdr;
        $meta = ['supplier' => '', 'invoice' => '', 'date' => null, 'method' => '', 'paid' => null];
        foreach (array_slice($rows, 0, $hr) as $row) {
            foreach ($row as $ci => $cell) {
                $k = rtrim(import_norm((string)$cell), ' :.');
                $v = $row[$ci + 1] ?? null;
                if ($k === 'supplier' || $k === 'from' || $k === 'supplier name') {
                    $meta['supplier'] = trim((string)$v);
                } elseif (in_array($k, ['invoice no', 'invoice number', 'invoice', 'receipt no', 'invoice no.'], true)) {
                    $meta['invoice'] = is_float($v) ? (string)(int)$v : trim((string)$v);
                } elseif ($k === 'date' || $k === 'invoice date') {
                    $meta['date'] = import_date($v);
                    $meta['date_raw'] = $v;
                } elseif (in_array($k, ['paid by', 'payment', 'payment method', 'method'], true)) {
                    $meta['method'] = trim((string)$v);
                } elseif (in_array($k, ['amount paid', 'paid'], true)) {
                    $meta['paid'] = import_num($v);
                }
            }
        }
        $inv = ['sheet' => (string)$sheetName, 'supplier' => mb_substr($meta['supplier'], 0, 150), 'invoice' => mb_substr($meta['invoice'], 0, 40),
            'date' => $meta['date'], 'method' => $meta['method'], 'paid' => $meta['paid'], 'lines' => [], 'errors' => [], 'warnings' => []];
        if ($inv['date'] === null) {
            $inv['errors'][] = 'The date is missing or not valid (use YYYY-MM-DD, e.g. 2026-10-26).';
        } elseif ($inv['date'] > date('Y-m-d')) {
            $inv['errors'][] = 'The date ' . $inv['date'] . ' is in the future.';
        }
        if ($inv['supplier'] === '') {
            $inv['warnings'][] = 'No supplier name — the purchase will be saved without a supplier.';
        }
        $blank = 0;
        foreach (array_slice($rows, $hr + 1, null, true) as $ri => $row) {
            $name = trim((string)($row[$map['product']] ?? ''));
            if ($name === '') {
                if (++$blank >= 5) {
                    break;
                }
                continue;
            }
            $blank = 0;
            if (preg_match('/^total\b/i', $name)) {
                break;
            }
            $excelRow = $ri + 1;
            $qtyRaw = import_num($row[$map['qty']] ?? null);
            $totalCost = isset($map['total']) ? import_num($row[$map['total']] ?? null) : null;
            $unitCost = isset($map['unit_cost']) ? import_num($row[$map['unit_cost']] ?? null) : null;
            $sellRaw = isset($map['sell']) ? ($row[$map['sell']] ?? null) : null;
            $sell = import_num($sellRaw);
            $unitRaw = isset($map['unit']) ? (string)($row[$map['unit']] ?? '') : '';
            $unit = import_unit($unitRaw);
            $line = [
                'row' => $excelRow, 'name' => mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 150),
                'sku' => isset($map['sku']) ? mb_substr(trim((string)($row[$map['sku']] ?? '')), 0, 64) : '',
                'category' => isset($map['category']) ? mb_substr(trim((string)($row[$map['category']] ?? '')), 0, 100) : '',
                'department' => isset($map['department']) ? import_department((string)($row[$map['department']] ?? '')) : null,
                'unit' => $unit ?? 'pcs', 'qty' => 0, 'cost' => 0.0, 'total' => 0.0, 'sell' => $sell,
                'alert' => isset($map['alert']) ? import_num($row[$map['alert']] ?? null) : null,
                'pack_unit' => null, 'pack_size' => 1, 'packs' => 0, 'note' => '',
                'errors' => [], 'warnings' => [],
            ];
            $packN = isset($map['pack_size']) ? import_num($row[$map['pack_size']] ?? null) : null;
            if ($unit === null) {
                $line['warnings'][] = 'Unit "' . $unitRaw . '" not known — saved as piece.';
            }
            if ($qtyRaw === null || $qtyRaw <= 0) {
                $line['errors'][] = 'Quantity is missing.';
            } elseif (abs($qtyRaw - round($qtyRaw)) > 0.0001) {
                $line['errors'][] = 'Quantity must be a whole number (' . $qtyRaw . ').';
            } else {
                $line['qty'] = (int)round($qtyRaw);
            }
            if ($totalCost === null && $unitCost !== null && $line['qty'] > 0) {
                $totalCost = $unitCost * $line['qty'];
            }
            // Bought in boxes / dozens: "5 box, 20 pieces per box" → 100 pieces, sold per piece
            if ($line['qty'] > 0 && $line['unit'] !== 'pcs' && array_key_exists($line['unit'], pack_units())) {
                $n = ($packN !== null && $packN >= 2 && abs($packN - round($packN)) < 0.0001) ? (int)round($packN) : pack_default_size($line['unit'] === 'dozen' ? 'dozen' : '');
                if ($n >= 2) {
                    import_line_to_pieces($line, $line['unit'], $n);
                } else {
                    $line['warnings'][] = 'Counted in whole ' . $line['unit'] . ' units — HIRAD sells single pieces: add a “Pieces per box” column (how many inside one ' . $line['unit'] . '), or fix it later in Products → Edit.';
                }
            }
            if ($totalCost === null || $totalCost < 0) {
                $line['errors'][] = 'Total cost is missing.';
            } else {
                $line['total'] = round($totalCost, 2);
                $line['cost'] = $line['qty'] > 0 ? round($totalCost / $line['qty'], 4) : 0.0;
            }
            if ($sell === null) {
                $line['warnings'][] = ($sellRaw !== null && $sellRaw !== '' ? 'Selling price "' . $sellRaw . '" is not a number' : 'No selling price') . ' — set it later in Products.';
            } elseif ($sell < 0) {
                $line['errors'][] = 'Selling price cannot be negative.';
            } else {
                import_price_warnings($line);
            }
            $inv['lines'][] = $line;
            if (++$total > IMPORT_MAX_LINES) {
                $result['errors'][] = 'Too many lines (more than ' . IMPORT_MAX_LINES . '). Split the file.';
                break 2;
            }
        }
        if (!$inv['lines']) {
            $inv['errors'][] = 'No product lines found under the header row.';
        }
        $inv['total'] = round(array_sum(array_column($inv['lines'], 'total')), 2);
        if ($inv['paid'] !== null && $inv['paid'] > $inv['total'] + 0.005) {
            $inv['errors'][] = 'Amount paid (' . number_format($inv['paid'], 2) . ') is more than the invoice total (' . number_format($inv['total'], 2) . ').';
        }
        $result['invoices'][] = $inv;
    }
    if (!$result['invoices'] && !$result['categories']) {
        $result['errors'][] = 'No invoice sheet found. A sheet needs a header row with at least "Product" and "Quantity" (see the template).';
    }
    return $result;
}

/* =========================================================================
 |  Preview against the database
 * ========================================================================= */

/** Find an existing product: by SKU first, then by name (ignoring case and extra spaces). */
function import_find_product(string $sku, string $name): ?array
{
    if ($sku !== '') {
        $p = q_row('SELECT id, sku, name, unit, pack_unit, pack_size, quantity, cost_price, sell_price, category_id, active FROM products WHERE sku = ?', [$sku]);
        if ($p) {
            return $p;
        }
    }
    $new = $GLOBALS['__import_new'][import_norm($name)] ?? null;
    if ($new) {
        return q_row('SELECT id, sku, name, unit, pack_unit, pack_size, quantity, cost_price, sell_price, category_id, active FROM products WHERE id = ?', [$new]);
    }
    static $byName = null;
    if ($byName === null) {
        $byName = [];
        foreach (q_all('SELECT id, sku, name, unit, pack_unit, pack_size, quantity, cost_price, sell_price, category_id, active FROM products ORDER BY active DESC, id') as $p) {
            $byName[import_norm($p['name'])] ??= $p;
        }
    }
    return $byName[import_norm($name)] ?? null;
}

function import_category_id(string $name): ?int
{
    $id = q_val('SELECT id FROM categories WHERE name = ?', [$name]);
    return $id ? (int)$id : null;
}

function import_supplier_id(string $name): ?int
{
    if ($name === '') {
        return null;
    }
    $id = q_val('SELECT id FROM suppliers WHERE LOWER(TRIM(name)) = ? ORDER BY id LIMIT 1', [import_norm($name)]);
    return $id ? (int)$id : null;
}

/** The purchase this supplier invoice was imported as before (or null). */
function import_duplicate_row(array $inv): ?array
{
    if ($inv['invoice'] === '') {
        return null;
    }
    $sid = import_supplier_id($inv['supplier']);
    return q_row(
        'SELECT id, ref_no, total, paid, payment_method, purchased_at, notes FROM purchases WHERE notes LIKE ? AND ' . ($sid ? 'supplier_id = ?' : 'supplier_id IS NULL') . ' ORDER BY id LIMIT 1',
        $sid ? ['%Supplier invoice ' . $inv['invoice'] . ' %', $sid] : ['%Supplier invoice ' . $inv['invoice'] . ' %']
    );
}

/** Was this supplier invoice imported (or entered) before? Returns the purchase ref or null. */
function import_duplicate(array $inv): ?string
{
    $row = import_duplicate_row($inv);
    return $row ? (string)$row['ref_no'] : null;
}

/**
 * Compare a sheet with the purchase it was imported as before.
 * Returns ['changes' => [...], 'header' => [...]] — empty lists when nothing changed.
 *   change: same product, different quantity / cost per unit / selling price
 *   add:    a line that is not on the earlier purchase
 *   remove: a product on the earlier purchase that is not on the sheet any more
 */
function import_diff(array $inv, array $purchase): array
{
    $items = [];
    foreach (q_all('SELECT pi.product_id, SUM(pi.qty) qty, SUM(pi.qty * pi.unit_cost) val, p.name, p.sku, p.sell_price, p.unit
                    FROM purchase_items pi JOIN products p ON p.id = pi.product_id WHERE pi.purchase_id = ? GROUP BY pi.product_id, p.name, p.sku, p.sell_price, p.unit', [(int)$purchase['id']]) as $it) {
        $items[(int)$it['product_id']] = $it;
    }
    // Add up sheet lines per product (the same product can be on two lines)
    $lines = [];
    foreach ($inv['lines'] as $l) {
        $p = import_find_product($l['sku'], $l['name']);
        $key = $p ? 'p' . $p['id'] : 'n' . import_norm($l['name']);
        if (!isset($lines[$key])) {
            $lines[$key] = $l + ['p' => $p];
        } else {
            $lines[$key]['qty'] += $l['qty'];
            $lines[$key]['total'] += $l['total'];
            $lines[$key]['sell'] = $l['sell'] ?? $lines[$key]['sell'];
        }
    }
    $changes = [];
    $seen = [];
    foreach ($lines as $l) {
        $newCost = $l['qty'] > 0 ? round($l['total'] / $l['qty'], 4) : 0.0;
        $p = $l['p'];
        if ($p && isset($items[(int)$p['id']])) {
            $it = $items[(int)$p['id']];
            $seen[(int)$p['id']] = true;
            $oldQty = (int)$it['qty'];
            $oldCost = $oldQty > 0 ? round((float)$it['val'] / $oldQty, 4) : 0.0;
            $sellChanged = $l['sell'] !== null && abs((float)$l['sell'] - (float)$p['sell_price']) > 0.0001;
            if ($oldQty !== $l['qty'] || abs($oldCost - $newCost) > 0.00005 || $sellChanged) {
                $changes[] = ['type' => 'change', 'product_id' => (int)$p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'unit' => $p['unit'],
                    'old_qty' => $oldQty, 'new_qty' => $l['qty'], 'old_cost' => $oldCost, 'new_cost' => $newCost,
                    'old_sell' => (float)$p['sell_price'], 'new_sell' => $sellChanged ? (float)$l['sell'] : null, 'line' => $l];
            }
        } else {
            $changes[] = ['type' => 'add', 'product_id' => $p ? (int)$p['id'] : null, 'name' => $l['name'], 'sku' => $p['sku'] ?? '', 'unit' => $p['unit'] ?? $l['unit'],
                'old_qty' => 0, 'new_qty' => $l['qty'], 'old_cost' => null, 'new_cost' => $newCost, 'old_sell' => $p ? (float)$p['sell_price'] : null, 'new_sell' => $l['sell'], 'line' => $l];
        }
    }
    foreach ($items as $pid => $it) {
        if (!isset($seen[$pid])) {
            $q = (int)$it['qty'];
            $changes[] = ['type' => 'remove', 'product_id' => $pid, 'name' => $it['name'], 'sku' => $it['sku'], 'unit' => $it['unit'],
                'old_qty' => $q, 'new_qty' => 0, 'old_cost' => $q > 0 ? round((float)$it['val'] / $q, 4) : 0.0, 'new_cost' => null, 'old_sell' => (float)$it['sell_price'], 'new_sell' => null];
        }
    }
    $header = [];
    $total = round(array_sum(array_column($inv['lines'], 'total')), 2);
    if (abs($total - (float)$purchase['total']) > 0.004) {
        $header[] = 'Total ' . money($purchase['total']) . ' → ' . money($total);
    }
    if ($inv['date'] && $inv['date'] !== (string)$purchase['purchased_at']) {
        $header[] = 'Date ' . fmt_date($purchase['purchased_at']) . ' → ' . fmt_date($inv['date']);
    }
    if ($inv['method'] !== '' && import_norm($inv['method']) !== import_norm((string)$purchase['payment_method'])) {
        $header[] = 'Paid by ' . $purchase['payment_method'] . ' → ' . $inv['method'];
    }
    $newPaid = $inv['paid'] === null ? $total : min($total, max(0, round($inv['paid'], 2)));
    if (abs($newPaid - (float)$purchase['paid']) > 0.004) {
        $header[] = 'Paid ' . money($purchase['paid']) . ' → ' . money($newPaid);
    }
    return ['changes' => $changes, 'header' => $header];
}

/** Add database facts to the parsed file: new / existing products, categories, duplicates. */
function import_preview(array $parsed): array
{
    $knownCats = [];
    foreach (q_all('SELECT name, kind FROM categories') as $c) {
        $knownCats[$c['name']] = $c['kind'];
    }
    $parsed['new_categories'] = [];
    foreach ($parsed['categories'] as $name => $kind) {
        if (!isset($knownCats[$name])) {
            $parsed['new_categories'][$name] = $kind;
        }
    }
    $stats = ['lines' => 0, 'new_products' => 0, 'existing' => 0, 'units' => 0, 'total' => 0.0, 'invoices' => 0, 'duplicates' => 0, 'updates' => 0, 'warnings' => 0, 'errors' => count($parsed['errors'])];
    $seenNew = [];
    foreach ($parsed['invoices'] as &$inv) {
        $dup = import_duplicate_row($inv);
        $inv['duplicate'] = $dup ? (string)$dup['ref_no'] : null;
        $inv['duplicate_id'] = $dup ? (int)$dup['id'] : null;
        $inv['diff'] = $dup && !$inv['errors'] && !array_filter($inv['lines'], fn($l) => $l['errors']) ? import_diff($inv, $dup) : ['changes' => [], 'header' => []];
        $inv['supplier_exists'] = import_supplier_id($inv['supplier']) !== null;
        $stats['invoices']++;
        if ($inv['duplicate']) {
            $stats['duplicates']++;
            if ($inv['diff']['changes'] || $inv['diff']['header']) {
                $stats['updates'] = ($stats['updates'] ?? 0) + 1;
            }
        }
        $stats['errors'] += count($inv['errors']);
        $stats['warnings'] += count($inv['warnings']);
        foreach ($inv['lines'] as &$l) {
            $p = import_find_product($l['sku'], $l['name']);
            $key = import_norm($l['name']);
            $l['product_id'] = $p ? (int)$p['id'] : null;
            $l['existing'] = $p ? ['sku' => $p['sku'], 'qty' => (int)$p['quantity'], 'unit' => $p['unit']] : null;
            if ($l['category'] !== '' && !isset($knownCats[$l['category']]) && !isset($parsed['categories'][$l['category']]) && !isset($parsed['new_categories'][$l['category']])) {
                $parsed['new_categories'][$l['category']] = $l['department'] ?? 'other';
                if (!$l['department']) {
                    $l['warnings'][] = 'New category "' . $l['category'] . '" is not on the Categories sheet — it goes under Other.';
                }
            }
            if ($p) {
                import_line_pack_match($l, $p);
            }
            if ($p && $p['unit'] !== $l['unit']) {
                $l['warnings'][] = 'Existing product is sold per ' . unit_label($p['unit']) . ', the file says ' . unit_label($l['unit']) . ' — the stock is added in ' . unit_label($p['unit']) . '.';
            }
            if (!$inv['duplicate'] && !$l['errors']) {
                $stats['lines']++;
                $stats['units'] += $l['qty'];
                $stats['total'] += $l['total'];
                if ($p) {
                    $stats['existing']++;
                } elseif (!isset($seenNew[$key])) {
                    $seenNew[$key] = true;
                    $stats['new_products']++;
                }
            }
            $stats['errors'] += count($l['errors']);
            $stats['warnings'] += count($l['warnings']);
        }
        unset($l);
    }
    unset($inv);
    $stats['total'] = round($stats['total'], 2);
    $parsed['stats'] = $stats;
    return $parsed;
}

/* =========================================================================
 |  Import
 * ========================================================================= */

function import_next_sku(): string
{
    $next = (int)q_val('SELECT COALESCE(MAX(id), 0) + 1 FROM products');
    do {
        $sku = 'HR-' . str_pad((string)$next, 5, '0', STR_PAD_LEFT);
        $next++;
    } while (q_val('SELECT id FROM products WHERE sku = ?', [$sku]));
    return $sku;
}

/** Alert level for a new product, from the quantity bought. */
function import_alert_level(int $qty): int
{
    return $qty >= 10 ? 3 : ($qty >= 3 ? 1 : 0);
}

/**
 * Save everything. Returns a summary. Throws on error (nothing is saved then).
 * $removeUnused: delete categories that are not in the file and have no products.
 */
function import_run(PDO $pdo, array $parsed, string $fileName, bool $removeUnused, array $updateSheets = []): array
{
    $sum = ['categories' => 0, 'products' => 0, 'restocked' => 0, 'purchases' => [], 'skipped' => [], 'updated' => [], 'removed_categories' => 0, 'suppliers' => 0, 'total' => 0.0];
    $methods = payment_methods();
    $pdo->beginTransaction();
    try {
        // 1) Categories from the Categories sheet and from the lines
        $cats = $parsed['categories'];
        foreach ($parsed['invoices'] as $inv) {
            foreach ($inv['lines'] as $l) {
                if ($l['category'] !== '' && !isset($cats[$l['category']])) {
                    $cats[$l['category']] = $l['department'] ?? 'other';
                }
            }
        }
        foreach ($cats as $name => $kind) {
            $id = import_category_id($name);
            if ($id) {
                if (isset($parsed['categories'][$name])) {
                    q('UPDATE categories SET kind = ? WHERE id = ?', [$kind, $id]);
                }
            } else {
                q('INSERT INTO categories (name, kind) VALUES (?, ?)', [$name, $kind]);
                $sum['categories']++;
            }
        }

        // 2) Invoices → purchases
        foreach ($parsed['invoices'] as $inv) {
            if ($inv['errors'] || array_filter($inv['lines'], fn($l) => $l['errors'])) {
                throw new RuntimeException('Sheet "' . $inv['sheet'] . '" still has errors. Correct the file and upload it again.');
            }
            $dup = import_duplicate_row($inv);
            if ($dup) {
                if (in_array($inv['sheet'], $updateSheets, true)) {
                    $diff = import_diff($inv, $dup);
                    if ($diff['changes'] || $diff['header']) {
                        $sum['updated'][] = import_update($pdo, $inv, $dup, $diff, $fileName) + ['sheet' => $inv['sheet']];
                        continue;
                    }
                }
                $sum['skipped'][] = $inv['sheet'];
                continue;
            }
            $supplierId = import_supplier_id($inv['supplier']);
            if (!$supplierId && $inv['supplier'] !== '') {
                q('INSERT INTO suppliers (name, notes) VALUES (?, ?)', [$inv['supplier'], 'Added by Excel import']);
                $supplierId = (int)$pdo->lastInsertId();
                $sum['suppliers']++;
            }
            $method = 'Cash';
            foreach ($methods as $m) {
                if ($inv['method'] !== '' && import_norm($m) === import_norm($inv['method'])) {
                    $method = $m;
                }
            }
            $total = round(array_sum(array_column($inv['lines'], 'total')), 2);
            $paid = $inv['paid'] === null ? $total : min($total, max(0, round($inv['paid'], 2)));
            $notes = mb_substr('Supplier invoice ' . ($inv['invoice'] !== '' ? $inv['invoice'] : '—') . ' · imported from ' . $fileName . ' (' . $inv['sheet'] . ')', 0, 255);
            q('INSERT INTO purchases (source, supplier_id, total, paid, payment_method, purchased_at, notes, user_id) VALUES (\'supplier\', ?, ?, ?, ?, ?, ?, ?)',
                [$supplierId, $total, $paid, $method, $inv['date'], $notes, user_id()]);
            $pid = (int)$pdo->lastInsertId();
            $ref = 'PUR-' . str_pad((string)$pid, 6, '0', STR_PAD_LEFT);
            q('UPDATE purchases SET ref_no = ? WHERE id = ?', [$ref, $pid]);

            foreach ($inv['lines'] as $l) {
                $catId = $l['category'] !== '' ? import_category_id($l['category']) : null;
                $prod = import_find_product($l['sku'], $l['name']);
                if ($prod) {
                    $prod = q_row('SELECT id, unit, pack_unit, pack_size, quantity, cost_price FROM products WHERE id = ? FOR UPDATE', [$prod['id']]) ?: null;
                }
                if ($prod) {
                    import_line_pack_match($l, $prod);
                    // First time this product comes in boxes: remember the box size
                    if ($l['pack_unit'] && !product_pack($prod) && $prod['unit'] === $l['unit']) {
                        q('UPDATE products SET pack_unit = ?, pack_size = ? WHERE id = ?', [$l['pack_unit'], $l['pack_size'], $prod['id']]);
                    }
                }
                if (!$prod) {
                    $prod = ['id' => import_create_product($pdo, $l, $catId, $supplierId), 'quantity' => 0, 'cost_price' => 0];
                    $sum['products']++;
                } else {
                    $sum['restocked']++;
                }
                q('INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost) VALUES (?, ?, ?, ?)', [$pid, $prod['id'], $l['qty'], $l['cost']]);
                $oldQty = max(0, (int)$prod['quantity']);
                $newQty = $oldQty + $l['qty'];
                $avg = $newQty > 0 ? round(($oldQty * (float)$prod['cost_price'] + $l['qty'] * $l['cost']) / $newQty, 4) : $l['cost'];
                q('UPDATE products SET quantity = quantity + ?, cost_price = ?, active = 1' . ($l['sell'] !== null ? ', sell_price = ?' : '') . ($catId ? ', category_id = COALESCE(category_id, ?)' : '') . ' WHERE id = ?',
                    array_merge([$l['qty'], $avg], $l['sell'] !== null ? [$l['sell']] : [], $catId ? [$catId] : [], [$prod['id']]));
            }
            if ($paid > 0) {
                // Paid on the invoice date, so today's Daily Sheet is not changed
                q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('purchase', ?, ?, ?, ?, ?, ?)",
                    [$pid, $paid, $method, 'Paid at purchase (imported)', $inv['date'] . ' 12:00:00', user_id()]);
            }
            $sum['purchases'][] = ['ref' => $ref, 'id' => $pid, 'invoice' => $inv['invoice'], 'total' => $total, 'lines' => count($inv['lines'])];
            $sum['total'] += $total;
        }

        // 3) Tidy the category list
        if ($removeUnused) {
            $keep = array_keys($cats);
            $unused = q_all('SELECT id, name FROM categories c WHERE NOT EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.id)');
            foreach ($unused as $c) {
                if (!in_array($c['name'], $keep, true)) {
                    q('DELETE FROM categories WHERE id = ?', [$c['id']]);
                    $sum['removed_categories']++;
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $sum['total'] = round($sum['total'], 2);
    return $sum;
}

/** Create a product from a sheet line (stock 0; the purchase line adds the stock). Returns its id. */
function import_create_product(PDO $pdo, array $l, ?int $catId, ?int $supplierId): int
{
    $sku = $l['sku'] !== '' && !q_val('SELECT id FROM products WHERE sku = ?', [$l['sku']]) ? $l['sku'] : import_next_sku();
    q('INSERT INTO products (sku, name, category_id, item_condition, unit, pack_unit, pack_size, cost_price, sell_price, quantity, reorder_level, supplier_id) VALUES (?, ?, ?, \'new\', ?, ?, ?, 0, ?, 0, ?, ?)',
        [$sku, $l['name'], $catId, $l['unit'], $l['pack_unit'] ?? null, max(1, (int)($l['pack_size'] ?? 1)), $l['sell'] ?? 0, $l['alert'] !== null ? max(0, (int)$l['alert']) : import_alert_level($l['qty']), $supplierId]);
    $id = (int)$pdo->lastInsertId();
    import_find_product_cache_add($l['name'], $id); // later lines with the same name find it
    return $id;
}

/**
 * Correct a purchase that was imported before, so it matches the (corrected) sheet.
 * Stock moves by the difference in quantity; the product's cost becomes the average
 * of all its purchase lines; selling prices are updated. Runs inside import_run's transaction.
 */
function import_update(PDO $pdo, array $inv, array $purchase, array $diff, string $fileName): array
{
    $pid = (int)$purchase['id'];
    $touched = [];
    $supplierId = import_supplier_id($inv['supplier']);
    foreach ($diff['changes'] as $c) {
        if ($c['type'] === 'change') {
            $id = $c['product_id'];
            q('DELETE FROM purchase_items WHERE purchase_id = ? AND product_id = ?', [$pid, $id]);
            q('INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost) VALUES (?, ?, ?, ?)', [$pid, $id, $c['new_qty'], $c['new_cost']]);
            q('UPDATE products SET quantity = GREATEST(0, quantity + ?)' . ($c['new_sell'] !== null ? ', sell_price = ?' : '') . ' WHERE id = ?',
                array_merge([$c['new_qty'] - $c['old_qty']], $c['new_sell'] !== null ? [$c['new_sell']] : [], [$id]));
            $touched[$id] = true;
        } elseif ($c['type'] === 'add') {
            $l = $c['line'];
            $catId = $l['category'] !== '' ? import_category_id($l['category']) : null;
            $id = $c['product_id'] ?: import_create_product($pdo, $l, $catId, $supplierId);
            q('INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost) VALUES (?, ?, ?, ?)', [$pid, $id, $c['new_qty'], $c['new_cost']]);
            q('UPDATE products SET quantity = quantity + ?, active = 1' . ($c['new_sell'] !== null ? ', sell_price = ?' : '') . ' WHERE id = ?',
                array_merge([$c['new_qty']], $c['new_sell'] !== null ? [$c['new_sell']] : [], [$id]));
            $touched[$id] = true;
        } else { // remove
            $id = $c['product_id'];
            q('DELETE FROM purchase_items WHERE purchase_id = ? AND product_id = ?', [$pid, $id]);
            q('UPDATE products SET quantity = GREATEST(0, quantity - ?) WHERE id = ?', [$c['old_qty'], $id]);
            $touched[$id] = true;
        }
    }
    // Cost = average of everything bought for that product
    foreach (array_keys($touched) as $id) {
        $avg = q_row('SELECT SUM(qty * unit_cost) v, SUM(qty) q FROM purchase_items WHERE product_id = ?', [$id]);
        if ((int)$avg['q'] > 0) {
            q('UPDATE products SET cost_price = ? WHERE id = ?', [round((float)$avg['v'] / (int)$avg['q'], 4), $id]);
        }
    }
    // Invoice header and payment
    $total = round(array_sum(array_column($inv['lines'], 'total')), 2);
    $method = (string)$purchase['payment_method'];
    foreach (payment_methods() as $m) {
        if ($inv['method'] !== '' && import_norm($m) === import_norm($inv['method'])) {
            $method = $m;
        }
    }
    $date = $inv['date'] ?: (string)$purchase['purchased_at'];
    $newPaid = $inv['paid'] === null ? $total : min($total, max(0, round($inv['paid'], 2)));
    $other = (float)q_val("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE ref_type = 'purchase' AND ref_id = ? AND note <> 'Paid at purchase (imported)'", [$pid]);
    q("DELETE FROM payments WHERE ref_type = 'purchase' AND ref_id = ? AND note = 'Paid at purchase (imported)'", [$pid]);
    $atPurchase = round(max(0, $newPaid - $other), 2);
    if ($atPurchase > 0) {
        q("INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES ('purchase', ?, ?, ?, 'Paid at purchase (imported)', ?, ?)",
            [$pid, $atPurchase, $method, $date . ' 12:00:00', user_id()]);
    }
    $paid = round($atPurchase + $other, 2);
    $notes = mb_substr(preg_replace('/ · updated .*$/u', '', (string)$purchase['notes']) . ' · updated ' . date('d M Y') . ' from ' . $fileName, 0, 255);
    q('UPDATE purchases SET total = ?, paid = ?, payment_method = ?, purchased_at = ?, notes = ? WHERE id = ?', [$total, $paid, $method, $date, $notes, $pid]);

    $words = [];
    foreach ($diff['changes'] as $c) {
        $bits = [];
        if ($c['type'] === 'add') {
            $bits[] = 'added ' . $c['new_qty'];
        } elseif ($c['type'] === 'remove') {
            $bits[] = 'removed';
        } else {
            if ($c['old_qty'] !== $c['new_qty']) {
                $bits[] = 'qty ' . $c['old_qty'] . '→' . $c['new_qty'];
            }
            if (abs($c['old_cost'] - $c['new_cost']) > 0.00005) {
                $bits[] = 'cost ' . round($c['old_cost'], 4) . '→' . round($c['new_cost'], 4);
            }
            if ($c['new_sell'] !== null) {
                $bits[] = 'price ' . number_format($c['old_sell'], 2) . '→' . number_format($c['new_sell'], 2);
            }
        }
        $words[] = $c['name'] . ' (' . implode(', ', $bits) . ')';
    }
    log_activity('import.update', $purchase['ref_no'] . ' corrected from ' . $fileName . ': ' . mb_substr(implode('; ', array_merge($words, $diff['header'])), 0, 900));
    return ['ref' => (string)$purchase['ref_no'], 'id' => $pid, 'invoice' => $inv['invoice'], 'changes' => count($diff['changes']), 'header' => count($diff['header']), 'total' => $total];
}

/** Remember products created during this import, so a later line with the same name adds to it. */
function import_find_product_cache_add(string $name, int $id): void
{
    $GLOBALS['__import_new'][import_norm($name)] = $id;
}

/** Warn when the selling price is below / equal to the cost of one unit. */
function import_price_warnings(array &$l): void
{
    $l['warnings'] = array_values(array_filter($l['warnings'], fn($w) => !str_starts_with($w, 'Sells below cost') && !str_starts_with($w, 'Selling price equals cost')));
    $sell = $l['sell'];
    if ($sell === null || $sell < 0 || $l['cost'] <= 0) {
        return;
    }
    if ($sell < $l['cost'] - 0.00001) {
        $l['warnings'][] = 'Sells below cost (cost ' . number_format($l['cost'], $l['cost'] < 0.1 ? 4 : 2) . ', price ' . number_format($sell, 2) . ' per ' . unit_label($l['unit']) . ').';
    } elseif (abs($sell - $l['cost']) < 0.00001) {
        $l['warnings'][] = 'Selling price equals cost (no profit).';
    }
}

/** A line bought in boxes → pieces: quantity × pieces per box, cost of one piece. */
function import_line_to_pieces(array &$l, string $pack, int $n): void
{
    $l['pack_unit'] = $pack;
    $l['pack_size'] = $n;
    $l['packs'] = $l['qty'];
    $l['qty'] = $l['qty'] * $n;
    $l['unit'] = pack_default_inner($pack);
    if ($l['total'] > 0 || $l['cost'] > 0) {
        $l['cost'] = round($l['total'] / $l['qty'], 4);
    }
    $l['note'] = $l['packs'] . ' ' . $pack . ' × ' . $n . ' = ' . $l['qty'] . ' ' . unit_label($l['unit'], $l['qty']);
}

/**
 * Match a line with the product already in the shop:
 *  - product is sold per piece in boxes of N and the file says "box" → turn the boxes into pieces;
 *  - product is still sold per box (old way) and the file gave pieces per box → keep it in boxes.
 */
function import_line_pack_match(array &$l, array $p): void
{
    $pk = product_pack($p);
    if (!$l['pack_unit'] && $pk && $l['unit'] === $pk[0] && $p['unit'] !== $l['unit']) {
        import_line_to_pieces($l, $pk[0], $pk[1]);
        $l['unit'] = $p['unit'];
        $l['cost'] = $l['qty'] > 0 ? round($l['total'] / $l['qty'], 4) : 0.0;
        import_price_warnings($l);
        return;
    }
    if ($l['pack_unit'] && $p['unit'] === $l['pack_unit']) {
        $l['warnings'][] = '“' . $p['name'] . '” is still sold per ' . $l['pack_unit'] . ' — stock added as ' . $l['packs'] . ' ' . $l['pack_unit']
            . '. To sell per piece: Products → Edit → Bought in: ' . $l['pack_unit'] . ' of ' . $l['pack_size'] . ', Sold per: Piece.';
        $l['qty'] = $l['packs'];
        $l['unit'] = $l['pack_unit'];
        $l['cost'] = $l['qty'] > 0 ? round($l['total'] / $l['qty'], 4) : 0.0;
        $l['pack_unit'] = null;
        $l['pack_size'] = 1;
        $l['note'] = '';
        import_price_warnings($l);
    }
}
