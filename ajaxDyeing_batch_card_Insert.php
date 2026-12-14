<?php
session_start();
require_once 'config.php';
require_once 'dyeing_process_fields.php';

header('Content-Type: application/json');

if (!isset($_SESSION['username'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please login.']);
    exit;
}

function releaseDyeingBatchCardNumberLock($db, $lockName)
{
    $lockStmt = $db->prepare('SELECT RELEASE_LOCK(?) AS RELEASED');
    if (!$lockStmt) {
        error_log('Could not prepare release of batch card number lock: ' . $db->error);
        return;
    }

    $lockStmt->bind_param('s', $lockName);
    if (!$lockStmt->execute()) {
        error_log('Could not release batch card number lock: ' . $lockStmt->error);
    } else {
        $result = $lockStmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        if (!$row || (int)$row['RELEASED'] !== 1) {
            error_log('Batch card number lock was not released by this connection.');
        }
    }
    $lockStmt->close();
}

$batch = isset($_SESSION['dyeing_batch']) && is_array($_SESSION['dyeing_batch'])
    ? $_SESSION['dyeing_batch']
    : [];
$items = isset($batch['items']) && is_array($batch['items']) ? $batch['items'] : [];
$dyeingMcno = isset($batch['dymcno']) ? trim((string)$batch['dymcno']) : '';
$batchCategory = isset($batch['category']) ? trim((string)$batch['category']) : '';
$poNumber = isset($batch['po_number']) ? trim((string)$batch['po_number']) : '';
$color = isset($batch['color']) ? trim((string)$batch['color']) : '';
$selectedProcesses = isset($batch['processes']) && is_array($batch['processes'])
    ? $batch['processes']
    : [];
$processFields = dyeingBatchCardProcessFieldNames();
$allowedBatchCategories = [
    'In House (Bulk)',
    'In House (Sample)',
    'Subcontract (Bulk)',
    'Subcontract (Sample)'
];
$batchCategoryCodes = [
    'In House (Bulk)' => 'IB',
    'In House (Sample)' => 'IS',
    'Subcontract (Bulk)' => 'SB',
    'Subcontract (Sample)' => 'SS'
];

if (!$items || $poNumber === '' || $color === '' || $dyeingMcno === '' ||
    !in_array($batchCategory, $allowedBatchCategories, true) || !$selectedProcesses) {
    echo json_encode(['success' => false, 'message' => 'Select fabric quantities, PO Number, Color, Dyeing MC No, Category and process before creating the batch card.']);
    exit;
}

try {
    ensureDyeingBatchQuantityColumns($db);
    ensureDyeingBatchLineSchema($db);
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    ensureDyeingBatchCreatorColumns($db);
    $creator = dyeingBatchCardCreatorDetails(
        $db,
        isset($_SESSION['username']) ? $_SESSION['username'] : '',
        isset($_SESSION['user_type']) ? $_SESSION['user_type'] : ''
    );
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    exit;
}

$columns = [];
$columnResult = $db->query('SHOW COLUMNS FROM `dyeing_batch_card`');
if (!$columnResult) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not inspect dyeing batch columns: ' . $db->error]);
    exit;
}
while ($column = $columnResult->fetch_assoc()) {
    $columns[strtoupper($column['Field'])] = true;
}
$columnResult->free();

if (!isset($columns['DYMCNO']) && isset($columns['MCNO'])) {
    if (!$db->query("ALTER TABLE `dyeing_batch_card` CHANGE COLUMN `MCNO` `DYMCNO` VARCHAR(100) DEFAULT NULL")) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not migrate dyeing machine column: ' . $db->error]);
        exit;
    }
    $columns['DYMCNO'] = true;
} elseif (!isset($columns['DYMCNO'])) {
    if (!$db->query("ALTER TABLE `dyeing_batch_card` ADD COLUMN `DYMCNO` VARCHAR(100) DEFAULT NULL AFTER `COLOR`")) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not add dyeing machine column: ' . $db->error]);
        exit;
    }
}

foreach (['FT' => 'VARCHAR(100) DEFAULT NULL', 'YBRAND' => 'VARCHAR(100) DEFAULT NULL'] as $name => $definition) {
    if (isset($columns[$name])) {
        continue;
    }
    if (!$db->query('ALTER TABLE `dyeing_batch_card` ADD COLUMN `' . $name . '` ' . $definition)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not add batch card ' . $name . ' column: ' . $db->error]);
        exit;
    }
}

$batchDate = date('Y-m-d');
$yearCode = date('y', strtotime($batchDate));
$categoryCode = $batchCategoryCodes[$batchCategory];
$cardPrefix = $yearCode . '-' . $categoryCode . '-';
$lockName = 'dyeing_batch_card_number_' . $yearCode . '_' . $categoryCode;
$lockStmt = $db->prepare('SELECT GET_LOCK(?, 10) AS LOCKED');
if (!$lockStmt) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not prepare batch card number lock: ' . $db->error]);
    exit;
}
$lockStmt->bind_param('s', $lockName);
if (!$lockStmt->execute()) {
    $error = $lockStmt->error;
    $lockStmt->close();
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not acquire batch card number lock: ' . $error]);
    exit;
}
$lockResult = $lockStmt->get_result();
$lockRow = $lockResult ? $lockResult->fetch_assoc() : null;
$lockStmt->close();
if (!$lockRow || (int)$lockRow['LOCKED'] !== 1) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Another batch card is being created for this category. Please try again.']);
    exit;
}

$sequenceStmt = $db->prepare(
    "SELECT COALESCE(MAX(CAST(SUBSTRING(`BCARD`, 7) AS UNSIGNED)), 0) AS MAX_SEQUENCE
     FROM `dyeing_batch_card`
     WHERE LEFT(`BCARD`, 6) = ?
       AND `BCARD` REGEXP '^[0-9]{2}-[A-Z]{2}-[0-9]{10}$'"
);
if (!$sequenceStmt) {
    $error = $db->error;
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not prepare the batch card sequence: ' . $error]);
    exit;
}
$sequenceStmt->bind_param('s', $cardPrefix);
if (!$sequenceStmt->execute()) {
    $error = $sequenceStmt->error;
    $sequenceStmt->close();
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not read the batch card sequence: ' . $error]);
    exit;
}
$sequenceResult = $sequenceStmt->get_result();
$sequenceRow = $sequenceResult ? $sequenceResult->fetch_assoc() : null;
$sequenceStmt->close();
$sequence = $sequenceRow && isset($sequenceRow['MAX_SEQUENCE'])
    ? (int)$sequenceRow['MAX_SEQUENCE'] + 1
    : 0;
if ($sequence < 1 || $sequence > 9999999999) {
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not generate a valid 10-digit batch card sequence.']);
    exit;
}
$cardNo = $cardPrefix . str_pad((string)$sequence, 10, '0', STR_PAD_LEFT);
$processValues = [];
foreach ($processFields as $processField) {
    $processValues[$processField] = isset($selectedProcesses[$processField])
        ? (string)$selectedProcesses[$processField]
        : '';
}

$insertSql = "INSERT INTO `dyeing_batch_card`
    (BUDAT, BCARD, PO_NUMBER, KQTY, AQTY, RQTY, BODY_QTY, RIB_QTY, NECK_QTY,
     SONO, SHIFT, BUYER, STYLE, COLOR, DYMCNO, MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA,
     FEEDER_PLAN, LOT_NO, YTYPE, YCOUNT, YBRAND, FT, TPOINT, SILICON, NONSILICON,
     NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH, AOP, SOFTENER, NONSOFTENER, OTHERS,
     SHEARING, SINGEING, HEAT_SET, BATCH_CATEGORY, DID, DNAME)
    VALUES (" . implode(',', array_fill(0, 47, '?')) . ')';
$stmt = $db->prepare($insertSql);
if (!$stmt) {
    $error = $db->error;
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not prepare batch card insert: ' . $error]);
    exit;
}

if (!$db->begin_transaction()) {
    $error = $db->error;
    $stmt->close();
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not start batch card transaction: ' . $error]);
    exit;
}
$inserted = 0;
$allocatedByFabric = [];
$usedCategories = [];
try {
    foreach ($items as $item) {
        $category = isset($item['FT']) ? strtoupper(trim((string)$item['FT'])) : '';
        $fabricType = isset($item['FTYPE']) ? trim((string)$item['FTYPE']) : '';
        $fabricKey = strtoupper($fabricType);
        $categoryKey = $fabricKey . '|' . $category;
        $batchQty = isset($item['RQTY']) && is_numeric($item['RQTY']) ? round((float)$item['RQTY'], 3) : 0;
        $sourceQty = isset($item['TOTAL_QTY']) && is_numeric($item['TOTAL_QTY'])
            ? round((float)$item['TOTAL_QTY'], 3)
            : 0;
        $alreadyAllocated = isset($allocatedByFabric[$fabricKey]) ? $allocatedByFabric[$fabricKey] : 0;
        $remainingQty = max(0, round($sourceQty - $alreadyAllocated, 3));
        if (!in_array($category, ['BODY', 'RIB', 'NECK'], true) || $fabricType === '' ||
            $batchQty <= 0 || $sourceQty <= 0 || $batchQty - $remainingQty > 0.000001 ||
            isset($usedCategories[$categoryKey])) {
            throw new RuntimeException('Invalid F/T, Fabric Type or F/T quantity in the selected fabric data.');
        }

        $vPO = $poNumber;
        $vKqty = $sourceQty;
        $vAqty = max(0, round($remainingQty - $batchQty, 3));
        $vRqty = $batchQty;
        $vBodyQty = $category === 'BODY' ? $batchQty : 0;
        $vRibQty = $category === 'RIB' ? $batchQty : 0;
        $vNeckQty = $category === 'NECK' ? $batchQty : 0;
        $vSono = isset($item['SONO']) ? (string)$item['SONO'] : '';
        $vShift = '';
        $vBuyer = isset($item['BUYER']) ? (string)$item['BUYER'] : '';
        $vStyle = isset($item['STYLE']) ? (string)$item['STYLE'] : '';
        $vColor = $color;
        $vMcdia = isset($item['MCDIA']) ? (string)$item['MCDIA'] : '';
        $vCustomer = isset($item['CUSTOMER']) ? (string)$item['CUSTOMER'] : '';
        $vOt = isset($item['O_T']) ? (string)$item['O_T'] : '';
        $vSl = isset($item['SL']) ? (string)$item['SL'] : '';
        $vFtype = $fabricType;
        $vFgsm = isset($item['FGSM']) ? (string)$item['FGSM'] : '';
        $vFdia = isset($item['FDIA']) ? (string)$item['FDIA'] : '';
        $vFeederPlan = isset($item['FEEDER_PLAN']) ? (string)$item['FEEDER_PLAN'] : '';
        $vLotNo = isset($item['LOT_NO']) ? (string)$item['LOT_NO'] : '';
        $vYtype = isset($item['YTYPE']) ? (string)$item['YTYPE'] : '';
        $vYcount = isset($item['YCOUNT']) ? (string)$item['YCOUNT'] : '';
        $vYbrand = isset($item['YBRAND']) ? (string)$item['YBRAND'] : '';
        $vFt = $category;
        $vTpoint = isset($item['TPOINT']) ? (string)$item['TPOINT'] : '';

        $stmt->bind_param(
            str_repeat('s', 47),
            $batchDate,
            $cardNo,
            $vPO,
            $vKqty,
            $vAqty,
            $vRqty,
            $vBodyQty,
            $vRibQty,
            $vNeckQty,
            $vSono,
            $vShift,
            $vBuyer,
            $vStyle,
            $vColor,
            $dyeingMcno,
            $vMcdia,
            $vCustomer,
            $vOt,
            $vSl,
            $vFtype,
            $vFgsm,
            $vFdia,
            $vFeederPlan,
            $vLotNo,
            $vYtype,
            $vYcount,
            $vYbrand,
            $vFt,
            $vTpoint,
            $processValues['SILICON'],
            $processValues['NONSILICON'],
            $processValues['NWASH'],
            $processValues['EWASH'],
            $processValues['ENZYME'],
            $processValues['NONENZYME'],
            $processValues['PEACH'],
            $processValues['BRUSH'],
            $processValues['AOP'],
            $processValues['SOFTENER'],
            $processValues['NONSOFTENER'],
            $processValues['OTHERS'],
            $processValues['SHEARING'],
            $processValues['SINGEING'],
            $processValues['HEAT_SET'],
            $batchCategory,
            $creator['DID'],
            $creator['DNAME']
        );
        if (!$stmt->execute()) {
            throw new RuntimeException('Insert error for ' . $category . ' / ' . $fabricType . ': ' . $stmt->error);
        }
        $allocatedByFabric[$fabricKey] = round($alreadyAllocated + $batchQty, 3);
        $usedCategories[$categoryKey] = true;
        $inserted++;
    }

    if (!$db->commit()) {
        throw new RuntimeException('Database commit failed: ' . $db->error);
    }
} catch (Throwable $error) {
    $db->rollback();
    $stmt->close();
    releaseDyeingBatchCardNumberLock($db, $lockName);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    exit;
}

$stmt->close();
releaseDyeingBatchCardNumberLock($db, $lockName);
unset(
    $_SESSION['dyeing_batch']['items'],
    $_SESSION['dyeing_batch']['rolls'],
    $_SESSION['dyeing_batch']['target_qty'],
    $_SESSION['dyeing_batch']['dymcno'],
    $_SESSION['dyeing_batch']['processes'],
    $_SESSION['dyeing_batch']['po_number'],
    $_SESSION['dyeing_batch']['color']
);

echo json_encode([
    'success' => true,
    'card_no' => $cardNo,
    'count' => $inserted,
    'message' => 'Batch Card created with ' . $inserted . ' fabric line(s).'
]);
exit;
?>
