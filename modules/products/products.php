<?php
/**
 * modules/products/products.php
 * ----------------------------------
 * Admin-only CRUD for products (stock items).
 * Handles: add, edit, delete, list with category names and low-stock badges.
 * Supports: single product add/edit, bulk import from Excel files.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireAdmin();

$pdo = getDB();

// ---------- Fetch categories for dropdown ----------
$categories = $pdo->query("SELECT id, name FROM categories ORDER BY name")->fetchAll();

function xlsxCellColumnIndex(string $cellRef): int
{
    $letters = preg_replace('/\d/', '', $cellRef);
    $index = 0;
    foreach (str_split($letters) as $char) {
        $index = $index * 26 + (ord($char) - 64);
    }
    return $index - 1;
}

function parseXlsxFile(string $file): array
{
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new Exception('Unable to open XLSX file.');
    }

    $sharedStrings = [];
    if (($idx = $zip->locateName('xl/sharedStrings.xml')) !== false) {
        $sharedXml = simplexml_load_string($zip->getFromIndex($idx));
        if ($sharedXml !== false) {
            foreach ($sharedXml->si as $si) {
                if (isset($si->t)) {
                    $sharedStrings[] = (string)$si->t;
                } elseif (isset($si->r)) {
                    $value = '';
                    foreach ($si->r as $r) {
                        $value .= (string)$r->t;
                    }
                    $sharedStrings[] = $value;
                } else {
                    $sharedStrings[] = '';
                }
            }
        }
    }

    $sheetName = 'xl/worksheets/sheet1.xml';
    if (($idx = $zip->locateName($sheetName)) === false) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, 'xl/worksheets/') === 0 && substr($name, -4) === '.xml') {
                $sheetName = $name;
                break;
            }
        }
        if (($idx = $zip->locateName($sheetName)) === false) {
            throw new Exception('No worksheet found in XLSX file.');
        }
    }

    $sheetXml = simplexml_load_string($zip->getFromIndex($idx));
    if ($sheetXml === false) {
        throw new Exception('Unable to read worksheet XML.');
    }

    $rows = [];
    foreach ($sheetXml->sheetData->row as $rowNode) {
        $row = [];
        foreach ($rowNode->c as $cell) {
            $cellRef = (string)$cell['r'];
            $colIndex = xlsxCellColumnIndex($cellRef);
            while (count($row) < $colIndex) {
                $row[] = '';
            }

            $value = '';
            $type = (string)$cell['t'];
            if ($type === 's' && isset($cell->v)) {
                $stringIndex = (int)$cell->v;
                $value = $sharedStrings[$stringIndex] ?? '';
            } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                $value = (string)$cell->is->t;
            } elseif (isset($cell->v)) {
                $value = (string)$cell->v;
            }
            $row[$colIndex] = $value;
        }
        $rows[] = $row;
    }

    $zip->close();
    return $rows;
}

function readXlsUnicodeString(string $data, int &$pos): string
{
    if ($pos + 3 > strlen($data)) {
        return '';
    }
    $len = unpack('v', substr($data, $pos, 2))[1];
    $pos += 2;
    $option = ord($data[$pos]);
    $pos += 1;
    $hasRich = ($option & 0x08) !== 0;
    $hasExt = ($option & 0x04) !== 0;
    $is16 = ($option & 0x01) !== 0;
    $cRun = 0;
    $cbExtRst = 0;

    if ($hasRich) {
        $cRun = unpack('v', substr($data, $pos, 2))[1];
        $pos += 2;
    }
    if ($hasExt) {
        $cbExtRst = unpack('V', substr($data, $pos, 4))[1];
        $pos += 4;
    }

    $bytes = $is16 ? $len * 2 : $len;
    $string = substr($data, $pos, $bytes);
    $pos += $bytes;

    if ($is16) {
        $string = mb_convert_encoding($string, 'UTF-8', 'UTF-16LE');
    }

    if ($hasRich) {
        $pos += 4 * $cRun;
    }
    if ($hasExt) {
        $pos += $cbExtRst;
    }

    return $string;
}

function parseXlsFile(string $file): array
{
    $data = file_get_contents($file);
    if ($data === false) {
        throw new Exception('Unable to open XLS file.');
    }

    if (substr($data, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
        throw new Exception('XLS file is not a valid OLE document.');
    }

    $sectorSize = 1 << unpack('v', substr($data, 0x1E, 2))[1];
    $shortSectorSize = 1 << unpack('v', substr($data, 0x20, 2))[1];
    $numFAT = unpack('V', substr($data, 0x2C, 4))[1];
    $firstDirSector = unpack('V', substr($data, 0x30, 4))[1];
    $miniStreamCutoff = unpack('V', substr($data, 0x38, 4))[1];
    $firstMiniFATSector = unpack('V', substr($data, 0x3C, 4))[1];
    $numMiniFATSectors = unpack('V', substr($data, 0x40, 4))[1];
    $firstDifSector = unpack('V', substr($data, 0x44, 4))[1];
    $numDifSectors = unpack('V', substr($data, 0x48, 4))[1];

    $difat = [];
    for ($i = 0; $i < 109; $i++) {
        $entry = unpack('V', substr($data, 0x4C + $i * 4, 4))[1];
        if ($entry === 0xFFFFFFFF) {
            break;
        }
        $difat[] = $entry;
    }

    $nextDifSector = $firstDifSector;
    for ($i = 0; $i < $numDifSectors && $nextDifSector !== 0xFFFFFFFF; $i++) {
        $sectorData = substr($data, 512 + $nextDifSector * $sectorSize, $sectorSize);
        for ($j = 0; $j < $sectorSize / 4 - 1; $j++) {
            $entry = unpack('V', substr($sectorData, $j * 4, 4))[1];
            if ($entry === 0xFFFFFFFF) {
                break;
            }
            $difat[] = $entry;
        }
        $nextDifSector = unpack('V', substr($sectorData, $sectorSize - 4, 4))[1];
    }

    $fat = [];
    foreach ($difat as $fatSector) {
        if ($fatSector === 0xFFFFFFFF) {
            continue;
        }
        $sectorData = substr($data, 512 + $fatSector * $sectorSize, $sectorSize);
        for ($j = 0; $j < $sectorSize / 4; $j++) {
            $fat[] = unpack('V', substr($sectorData, $j * 4, 4))[1];
        }
    }

    $directoryData = readOleSectorChain($data, $firstDirSector, $sectorSize, $fat);
    if ($directoryData === '') {
        throw new Exception('Unable to read XLS directory stream.');
    }

    $workbookEntry = findOleWorkbookEntry($directoryData);
    if ($workbookEntry === null) {
        throw new Exception('Workbook stream not found in XLS file.');
    }

    $workbookData = readOleSectorChain($data, $workbookEntry['startSector'], $sectorSize, $fat);
    if ($workbookData === '') {
        throw new Exception('Unable to read XLS workbook stream.');
    }

    $rows = parseXlsWorkbookStream($workbookData);

    if (empty($rows)) {
        throw new Exception('XLS file contains no usable data.');
    }

    return $rows;
}

function readOleSectorChain(string $data, int $startSector, int $sectorSize, array $fat): string
{
    if ($startSector === 0xFFFFFFFF) {
        return '';
    }

    $result = '';
    $sector = $startSector;
    while ($sector !== 0xFFFFFFFE && isset($fat[$sector])) {
        $result .= substr($data, 512 + $sector * $sectorSize, $sectorSize);
        $sector = $fat[$sector];
    }

    return $result;
}

function findOleWorkbookEntry(string $directoryData): ?array
{
    $count = strlen($directoryData) / 128;
    for ($i = 0; $i < $count; $i++) {
        $entry = substr($directoryData, $i * 128, 128);
        $nameLen = unpack('v', substr($entry, 0x40, 2))[1];
        $name = mb_convert_encoding(substr($entry, 0, max(0, $nameLen - 2)), 'UTF-8', 'UTF-16LE');
        $startSector = unpack('V', substr($entry, 0x74, 4))[1];
        $streamSizeData = substr($entry, 0x78, 8);
        $sizeInfo = unpack('Vlow/Vhigh', $streamSizeData);
        $streamSize = $sizeInfo['low'] + ($sizeInfo['high'] << 32);

        if (in_array($name, ['Workbook', 'Book', 'WORKBOOK', 'BOOK'], true)) {
            return ['name' => $name, 'startSector' => $startSector, 'size' => $streamSize];
        }
    }

    return null;
}

function parseXlsWorkbookStream(string $data): array
{
    $pos = 0;
    $pendingFormula = null;
    $sharedStrings = [];
    $rows = [];

    while ($pos + 4 <= strlen($data)) {
        $recordHeader = substr($data, $pos, 4);
        $pos += 4;
        $record = unpack('vrecType/vrecLen', $recordHeader);
        $recType = $record['recType'];
        $recLen = $record['recLen'];
        $payload = substr($data, $pos, $recLen);
        $pos += $recLen;

        if ($recType === 0x00FC) {
            $payload = parseXlsContinueRecordsFromBuffer($data, $pos, $payload);
            $strPos = 0;
            $total = unpack('V', substr($payload, $strPos, 4))[1];
            $strPos += 4;
            $unique = unpack('V', substr($payload, $strPos, 4))[1];
            $strPos += 4;
            for ($i = 0; $i < $unique; $i++) {
                $sharedStrings[] = readXlsUnicodeString($payload, $strPos);
            }
            continue;
        }

        if ($recType === 0x003C) {
            continue;
        }

        if ($recType === 0x00FD) {
            $cell = unpack('vrow/vcol/vxf/VsstIndex', $payload);
            $rows[$cell['row']][$cell['col']] = $sharedStrings[$cell['sstIndex']] ?? '';
            continue;
        }

        if ($recType === 0x0203) {
            $cell = unpack('vrow/vcol/vxf/dvalue', $payload);
            $rows[$cell['row']][$cell['col']] = $cell['value'];
            continue;
        }

        if ($recType === 0x0204) {
            $cell = unpack('vrow/vcol/vxf', substr($payload, 0, 6));
            $posStr = 6;
            $string = readXlsUnicodeString($payload, $posStr);
            $rows[$cell['row']][$cell['col']] = $string;
            continue;
        }

        if ($recType === 0x0205) {
            $cell = unpack('vrow/vcol/vxf/Cboolerr', substr($payload, 0, 7));
            $rows[$cell['row']][$cell['col']] = $cell['boolerr'];
            continue;
        }

        if ($recType === 0x027E) {
            $cell = unpack('vrow/vcol/vxf/Vrk', $payload);
            $rows[$cell['row']][$cell['col']] = xlsRkValue($cell['rk']);
            continue;
        }

        if ($recType === 0x0006) {
            $cell = unpack('vrow/vcol/vxf', substr($payload, 0, 6));
            $result = substr($payload, 6, 8);
            $isString = ord($result[6]) === 0xFF && ord($result[7]) === 0xFF;
            if ($isString) {
                $pendingFormula = ['row' => $cell['row'], 'col' => $cell['col']];
            } else {
                $value = unpack('d', $result)[1];
                $rows[$cell['row']][$cell['col']] = $value;
            }
            continue;
        }

        if ($recType === 0x0207 && $pendingFormula !== null) {
            $strPos = 0;
            $string = readXlsUnicodeString($payload, $strPos);
            $rows[$pendingFormula['row']][$pendingFormula['col']] = $string;
            $pendingFormula = null;
            continue;
        }
    }

    ksort($rows);
    $result = [];
    foreach ($rows as $row) {
        $maxCol = max(array_keys($row));
        $line = [];
        for ($col = 0; $col <= $maxCol; $col++) {
            $line[] = $row[$col] ?? '';
        }
        $result[] = $line;
    }

    return $result;
}

function parseXlsContinueRecordsFromBuffer(string $data, int &$pos, string $payload): string
{
    while ($pos + 4 <= strlen($data)) {
        $header = substr($data, $pos, 4);
        $record = unpack('vrecType/vrecLen', $header);
        if ($record['recType'] !== 0x003C) {
            break;
        }
        $pos += 4;
        $payload .= substr($data, $pos, $record['recLen']);
        $pos += $record['recLen'];
    }
    return $payload;
}

function parseXlsContinueRecords($handle, string $payload): string
{
    while (!feof($handle)) {
        $pos = ftell($handle);
        $header = fread($handle, 4);
        if (strlen($header) < 4) {
            break;
        }
        $record = unpack('vrecType/vrecLen', $header);
        if ($record['recType'] !== 0x003C) {
            fseek($handle, $pos);
            break;
        }
        $payload .= fread($handle, $record['recLen']);
    }
    return $payload;
}

function xlsRkValue(int $rk)
{
    $isInteger = ($rk & 0x02) === 0;
    $value = $rk >> 2;
    if ($isInteger) {
        return $value;
    }
    $isMultiplied = ($rk & 0x01) !== 0;
    $packed = pack('V', $value) . "\x00\x00";
    $double = unpack('d', $packed)[1];
    return $isMultiplied ? $double / 100 : $double;
}

// ---------- IMPORT PRODUCTS FROM EXCEL ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'import') {
    if (!isset($_FILES['excel_file']) || $_FILES['excel_file']['error'] !== UPLOAD_ERR_OK) {
        redirect('products.php', 'No file uploaded or upload error occurred.', 'danger');
    }

    $file = $_FILES['excel_file']['tmp_name'];
    $filename = $_FILES['excel_file']['name'];
    $allowed_extensions = ['xlsx', 'xls', 'csv'];
    $file_ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    if (!in_array($file_ext, $allowed_extensions)) {
        redirect('products.php', 'Invalid file format. Please upload an Excel (.xlsx, .xls) or CSV file.', 'danger');
    }

    try {
        $rows_imported = 0;
        $rows_skipped = 0;
        $errors = [];

        if ($file_ext === 'csv') {
            $handle = fopen($file, 'r');
            $header_row = fgetcsv($handle);
            
            if ($header_row === false) {
                throw new Exception('CSV file is empty or unreadable.');
            }

            $header_lower = array_map('strtolower', $header_row);
            $name_idx = array_search('name', $header_lower);
            $price_idx = array_search('price', $header_lower);
            $quantity_idx = array_search('quantity', $header_lower);
            $category_idx = array_search('category', $header_lower);
            $threshold_idx = array_search('low_stock_threshold', $header_lower);

            if ($name_idx === false || $price_idx === false || $quantity_idx === false) {
                throw new Exception('CSV must have columns: name, price, quantity (category and low_stock_threshold are optional).');
            }

            $row_num = 2;
            while (($row = fgetcsv($handle)) !== false) {
                $name = isset($row[$name_idx]) ? trim($row[$name_idx]) : '';
                $price = isset($row[$price_idx]) ? (float)$row[$price_idx] : 0;
                $quantity = isset($row[$quantity_idx]) ? (int)$row[$quantity_idx] : 0;
                $category = isset($row[$category_idx]) ? trim($row[$category_idx]) : '';
                $threshold = isset($row[$threshold_idx]) ? (int)$row[$threshold_idx] : 5;

                if ($name === '') {
                    $errors[] = "Row $row_num: Name is required.";
                    $rows_skipped++;
                    $row_num++;
                    continue;
                }

                if ($price < 0 || $quantity < 0 || $threshold < 0) {
                    $errors[] = "Row $row_num: Negative values not allowed.";
                    $rows_skipped++;
                    $row_num++;
                    continue;
                }

                $cat_id = null;
                if ($category !== '') {
                    $cat_result = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(:name)");
                    $cat_result->execute([':name' => $category]);
                    $cat_row = $cat_result->fetch();
                    $cat_id = $cat_row ? $cat_row['id'] : null;
                }

                try {
                    $stmt = $pdo->prepare(
                        "INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
                         VALUES (:cat, :name, :price, :qty, :threshold)"
                    );
                    $stmt->execute([
                        ':cat' => $cat_id,
                        ':name' => $name,
                        ':price' => $price,
                        ':qty' => $quantity,
                        ':threshold' => $threshold,
                    ]);
                    $rows_imported++;
                } catch (PDOException $e) {
                    $errors[] = "Row $row_num: Database error - " . $e->getMessage();
                    $rows_skipped++;
                }

                $row_num++;
            }
            fclose($handle);
        } else {
            if ($file_ext === 'xlsx') {
                $rows = parseXlsxFile($file);
            } else {
                $rows = parseXlsFile($file);
            }

            if (empty($rows)) {
                throw new Exception('Excel file is empty.');
            }

            $header_row = array_shift($rows);
            $header_lower = array_map('strtolower', $header_row);
            
            $name_idx = array_search('name', $header_lower);
            $price_idx = array_search('price', $header_lower);
            $quantity_idx = array_search('quantity', $header_lower);
            $category_idx = array_search('category', $header_lower);
            $threshold_idx = array_search('low_stock_threshold', $header_lower);

            if ($name_idx === false || $price_idx === false || $quantity_idx === false) {
                throw new Exception('Excel must have columns: name, price, quantity (category and low_stock_threshold are optional).');
            }

            $row_num = 2;
            foreach ($rows as $row) {
                $name = isset($row[$name_idx]) ? trim((string)$row[$name_idx]) : '';
                $price = isset($row[$price_idx]) ? (float)$row[$price_idx] : 0;
                $quantity = isset($row[$quantity_idx]) ? (int)$row[$quantity_idx] : 0;
                $category = isset($row[$category_idx]) ? trim((string)$row[$category_idx]) : '';
                $threshold = isset($row[$threshold_idx]) ? (int)$row[$threshold_idx] : 5;

                if ($name === '' || $name === null) {
                    $errors[] = "Row $row_num: Name is required.";
                    $rows_skipped++;
                    $row_num++;
                    continue;
                }

                if ($price < 0 || $quantity < 0 || $threshold < 0) {
                    $errors[] = "Row $row_num: Negative values not allowed.";
                    $rows_skipped++;
                    $row_num++;
                    continue;
                }

                $cat_id = null;
                if ($category !== '' && $category !== null) {
                    $cat_result = $pdo->prepare("SELECT id FROM categories WHERE LOWER(name) = LOWER(:name)");
                    $cat_result->execute([':name' => $category]);
                    $cat_row = $cat_result->fetch();
                    $cat_id = $cat_row ? $cat_row['id'] : null;
                }

                try {
                    $stmt = $pdo->prepare(
                        "INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
                         VALUES (:cat, :name, :price, :qty, :threshold)"
                    );
                    $stmt->execute([
                        ':cat' => $cat_id,
                        ':name' => $name,
                        ':price' => $price,
                        ':qty' => $quantity,
                        ':threshold' => $threshold,
                    ]);
                    $rows_imported++;
                } catch (PDOException $e) {
                    $errors[] = "Row $row_num: Database error - " . $e->getMessage();
                    $rows_skipped++;
                }

                $row_num++;
            }
        }

        $message = "Import complete: $rows_imported products added";
        if ($rows_skipped > 0) {
            $message .= ", $rows_skipped skipped";
            if (!empty($errors)) {
                $message .= ". Details: " . implode(" | ", array_slice($errors, 0, 5));
                if (count($errors) > 5) {
                    $message .= " ... and " . (count($errors) - 5) . " more errors.";
                }
            }
            redirect('products.php', $message, 'warning');
        } else {
            redirect('products.php', $message, 'success');
        }
    } catch (Exception $e) {
        redirect('products.php', 'Import failed: ' . $e->getMessage(), 'danger');
    }
}

// ---------- ADD PRODUCT ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
    $name      = trim($_POST['name'] ?? '');
    $price     = (float)($_POST['price'] ?? 0);
    $quantity  = (int)($_POST['quantity'] ?? 0);
    $threshold = (int)($_POST['low_stock_threshold'] ?? 5);
    $catId     = $_POST['category_id'] !== '' ? (int)$_POST['category_id'] : null;

    if ($name === '' || $price < 0 || $quantity < 0 || $threshold < 0) {
        redirect('products.php', 'Invalid product data. All quantities and prices must be non-negative.', 'danger');
    }

    $stmt = $pdo->prepare(
        "INSERT INTO products (category_id, name, price, quantity, low_stock_threshold)
         VALUES (:cat, :name, :price, :qty, :threshold)"
    );
    $stmt->execute([
        ':cat' => $catId,
        ':name' => $name,
        ':price' => $price,
        ':qty' => $quantity,
        ':threshold' => $threshold,
    ]);

    redirect('products.php', 'Product added successfully.');
}

// ---------- EDIT PRODUCT ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
    $id        = (int)($_POST['id'] ?? 0);
    $name      = trim($_POST['name'] ?? '');
    $price     = (float)($_POST['price'] ?? 0);
    $quantity  = (int)($_POST['quantity'] ?? 0);
    $threshold = (int)($_POST['low_stock_threshold'] ?? 5);
    $catId     = $_POST['category_id'] !== '' ? (int)$_POST['category_id'] : null;

    $stmt = $pdo->prepare(
        "UPDATE products
         SET category_id = :cat, name = :name, price = :price,
             quantity = :qty, low_stock_threshold = :threshold
         WHERE id = :id"
    );
    $stmt->execute([
        ':cat' => $catId,
        ':name' => $name,
        ':price' => $price,
        ':qty' => $quantity,
        ':threshold' => $threshold,
        ':id' => $id,
    ]);

    redirect('products.php', 'Product updated successfully.');
}

// ---------- DELETE PRODUCT ----------
if (isset($_GET['delete'])) {
    $id = (int)$_GET['delete'];
    $stmt = $pdo->prepare("DELETE FROM products WHERE id = :id");
    $stmt->execute([':id' => $id]);
    redirect('products.php', 'Product deleted.');
}

// ---------- LIST PRODUCTS ----------
$products = $pdo->query(
    "SELECT p.*, c.name AS category_name
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     ORDER BY p.name ASC"
)->fetchAll();

$pageTitle  = 'Products & Stock';
$activePage = 'products';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h3 class="mb-0">Products &amp; Stock</h3>
    <div class="btn-group" role="group">
        <button class="btn btn-accent" data-bs-toggle="modal" data-bs-target="#addProductModal">
            <i class="bi bi-plus-circle"></i> Add Product
        </button>
        <button type="button" class="btn btn-info" id="importProductsBtn">
            <i class="bi bi-file-earmark-spreadsheet"></i> Import from Excel
        </button>
    </div>
</div>
<form id="importProductsForm" method="POST" action="products.php" enctype="multipart/form-data" style="display:none;">
    <input type="hidden" name="action" value="import">
    <input type="file" name="excel_file" id="importProductsFile" accept=".xlsx,.xls,.csv">
</form>

<div class="card">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th>#</th>
                    <th>Name</th>
                    <th>Category</th>
                    <th>Price</th>
                    <th>Stock Qty</th>
                    <th>Low Stock Limit</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php if (empty($products)): ?>
                    <tr><td colspan="8" class="text-center text-muted">No products found.</td></tr>
                <?php endif; ?>
                <?php foreach ($products as $p): ?>
                    <tr>
                        <td><?= (int)$p['id'] ?></td>
                        <td><?= e($p['name']) ?></td>
                        <td><?= e($p['category_name'] ?? '-') ?></td>
                        <td><?= formatMoney($p['price']) ?></td>
                        <td><?= (int)$p['quantity'] ?></td>
                        <td><?= (int)$p['low_stock_threshold'] ?></td>
                        <td>
                            <?php if ($p['quantity'] < $p['low_stock_threshold']): ?>
                                <span class="badge badge-low-stock">Low Stock</span>
                            <?php else: ?>
                                <span class="badge bg-success">OK</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-primary"
                                    data-bs-toggle="modal"
                                    data-bs-target="#editProductModal"
                                    data-id="<?= (int)$p['id'] ?>"
                                    data-name="<?= e($p['name']) ?>"
                                    data-price="<?= e((string)$p['price']) ?>"
                                    data-quantity="<?= (int)$p['quantity'] ?>"
                                    data-threshold="<?= (int)$p['low_stock_threshold'] ?>"
                                    data-category="<?= (int)$p['category_id'] ?>">
                                <i class="bi bi-pencil"></i>
                            </button>
                            <a href="?delete=<?= (int)$p['id'] ?>"
                               class="btn btn-sm btn-danger"
                               onclick="return confirm('Delete this product?');">
                                <i class="bi bi-trash"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ================= ADD PRODUCT MODAL ================= -->
<div class="modal fade" id="addProductModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="products.php" class="modal-content">
            <input type="hidden" name="action" value="add">
            <div class="modal-header">
                <h5 class="modal-title">Add Product</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Product Name</label>
                    <input type="text" name="name" class="form-control" placeholder="e.g. Primus Beer (50cl)" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Category</label>
                    <select name="category_id" class="form-select">
                        <option value="">-- None --</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Price (RWF)</label>
                    <input type="number" step="0.01" min="0" name="price" class="form-control" placeholder="0.00" required>
                </div>
                <div class="col-6 mb-3">
                    <label class="form-label">Initial Quantity</label>
                    <input type="number" min="0" name="quantity" class="form-control" placeholder="0" value="0" required>
                <div class="mb-3">
                    <label class="form-label">Low Stock Threshold</label>
                    <input type="number" min="0" name="low_stock_threshold" class="form-control" value="5">
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-accent">Save Product</button>
            </div>
        </form>
    </div>
</div>

<!-- ================= EDIT PRODUCT MODAL ================= -->
<div class="modal fade" id="editProductModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="products.php" class="modal-content">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="modal-header">
                <h5 class="modal-title">Edit Product</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Product Name</label>
                    <input type="text" name="name" id="edit_name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Category</label>
                    <select name="category_id" id="edit_category" class="form-select">
                        <option value="">-- None --</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row">
                    <div class="col-6 mb-3">
                        <label class="form-label">Price (RWF)</label>
                        <input type="number" step="0.01" min="0" name="price" id="edit_price" class="form-control" placeholder="0.00" required>
                    </div>
                    <div class="col-6 mb-3">
                        <label class="form-label">Stock Quantity</label>
                        <input type="number" min="0" name="quantity" id="edit_quantity" class="form-control" placeholder="0" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Low Stock Threshold</label>
                    <input type="number" min="0" name="low_stock_threshold" id="edit_threshold" class="form-control">
                </div>
            </div>
            <div class="modal-footer">
                <button type="submit" class="btn btn-accent">Update Product</button>
            </div>
        </form>
    </div>
</div>

<script>
    // Populate edit modal fields from data attributes when "Edit" is clicked
    const editModal = document.getElementById('editProductModal');
    editModal.addEventListener('show.bs.modal', function (event) {
        const btn = event.relatedTarget;
        document.getElementById('edit_id').value = btn.getAttribute('data-id');
        document.getElementById('edit_name').value = btn.getAttribute('data-name');
        document.getElementById('edit_price').value = btn.getAttribute('data-price');
        document.getElementById('edit_quantity').value = btn.getAttribute('data-quantity');
        document.getElementById('edit_threshold').value = btn.getAttribute('data-threshold');
        document.getElementById('edit_category').value = btn.getAttribute('data-category');
    });

    const importProductsBtn = document.getElementById('importProductsBtn');
    const importProductsFile = document.getElementById('importProductsFile');
    const importProductsForm = document.getElementById('importProductsForm');

    importProductsBtn.addEventListener('click', function () {
        importProductsFile.click();
    });

    importProductsFile.addEventListener('change', function () {
        if (importProductsFile.files.length > 0) {
            importProductsForm.submit();
        }
    });
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
