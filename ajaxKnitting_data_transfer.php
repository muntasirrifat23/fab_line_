<?php
// ajaxKnitting_data_transfer.php
session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once 'config.php';
require_once 'quantity_precision.php';

if (!$db) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed.']);
    exit();
}

$action = trim($_REQUEST['action'] ?? '');

try {
    ensureThreeDecimalQuantity($db, 'knitting_store');
    ensureKnittingDataTransferTable($db);
} catch (Throwable $e) {
    error_log('Store Rack Transfer schema setup failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to prepare Knitting Data Transfer logging.']);
    exit();
}

// -------------------------------------------------------------
// 1. GET INVENTORY & STATS
// -------------------------------------------------------------
if ($action === 'get_inventory') {
    $search = trim($_GET['search'] ?? '');
    $rackFilter = trim($_GET['rack_filter'] ?? '');

    $where = [];
    $params = [];
    $types = '';

    if ($search !== '') {
        $escaped = '%' . $search . '%';
        $where[] = "(BUDAT LIKE ? OR ROLL LIKE ? OR PO_NUMBER LIKE ? OR SONO LIKE ? OR BUYER LIKE ? OR STYLE LIKE ? OR COLOR LIKE ? OR MCNO LIKE ? OR LOT_NO LIKE ? OR FTYPE LIKE ? OR CONCAT(COALESCE(RACKNO, ''), ' ', COALESCE(RACKLOCATION, '')) LIKE ?)";
        for ($i = 0; $i < 11; $i++) {
            $params[] = $escaped;
            $types .= 's';
        }
    }

    if ($rackFilter !== '' && $rackFilter !== 'ALL') {
        $normalizedRackFilter = normalizeKnittingTransferRackNo($rackFilter);
        if ($normalizedRackFilter === false) {
            echo json_encode(['success' => false, 'message' => 'Select a valid rack filter.']);
            exit();
        }
        $unpaddedRackFilter = preg_replace('/^0([1-9])/', '$1', $normalizedRackFilter);
        $where[] = "UPPER(TRIM(RACKNO)) IN (?, ?)";
        $params[] = $normalizedRackFilter;
        $params[] = $unpaddedRackFilter;
        $types .= 'ss';
    }

    $whereSql = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
    $sql = "SELECT KSTID, BUDAT, RACKNO, RACKLOCATION, ROLL, PO_NUMBER, 
                   CAST(QTY AS DECIMAL(12,3)) AS QTY, SONO, SHIFT, BUYER, STYLE,
                   COLOR, MCNO, MCDIA, FTYPE, FGSM, FDIA, LOT_NO, CREATED_DATE, UNAME 
            FROM knitting_store 
            $whereSql 
            ORDER BY KSTID DESC";

    $stmt = $db->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $rolls = [];
    while ($row = $res->fetch_assoc()) {
        $rackNo = trim((string)($row['RACKNO'] ?? ''));
        $normalizedRackNo = $rackNo !== '' ? normalizeKnittingTransferRackNo($rackNo) : '';
        $displayRackNo = $normalizedRackNo !== false && $normalizedRackNo !== ''
            ? $normalizedRackNo
            : ($rackNo !== '' ? str_pad($rackNo, 2, '0', STR_PAD_LEFT) : '');
        $row['RACKNO'] = $displayRackNo;
        $row['FULL_RACK'] = $displayRackNo . ($row['RACKLOCATION'] ?? '');
        $rolls[] = $row;
    }
    $stmt->close();

    echo json_encode([
        'success' => true,
        'count' => count($rolls),
        'data' => $rolls
    ]);
    exit();
}

// -------------------------------------------------------------
// 2. GET SINGLE ROLL DETAILS & TRANSFER HISTORY
// -------------------------------------------------------------
if ($action === 'get_roll_info') {
    $roll = trim($_GET['roll'] ?? '');
    if ($roll === '') {
        echo json_encode(['success' => false, 'message' => 'Roll number is required.']);
        exit();
    }

    $stmt = $db->prepare("SELECT * FROM knitting_store WHERE TRIM(ROLL) = ? LIMIT 1");
    $stmt->bind_param('s', $roll);
    $stmt->execute();
    $res = $stmt->get_result();
    $rollData = $res->fetch_assoc();
    $stmt->close();

    if (!$rollData) {
        echo json_encode(['success' => false, 'message' => "Roll '$roll' was not found in the knitting store."]);
        exit();
    }

    $currentRackNo = trim((string)($rollData['RACKNO'] ?? ''));
    $normalizedCurrentRack = $currentRackNo !== '' ? normalizeKnittingTransferRackNo($currentRackNo) : '';
    $rollData['RACKNO_PAD'] = $normalizedCurrentRack !== false && $normalizedCurrentRack !== ''
        ? $normalizedCurrentRack
        : ($currentRackNo !== '' ? str_pad($currentRackNo, 2, '0', STR_PAD_LEFT) : '');
    $rollData['FULL_RACK'] = $rollData['RACKNO_PAD'] . ($rollData['RACKLOCATION'] ?? '');

    // Fetch previous transfer logs for this store record
    $historyStmt = $db->prepare("
        SELECT KRTID AS id, BUDAT, KSTID, ROLLNO AS roll,
               FROM_PO_NO AS from_po, TO_PO_NO AS to_po,
               FRACK AS from_rack, TORACK AS to_rack
        FROM knitting_data_transfer
        WHERE KSTID = ?
        ORDER BY KRTID DESC
        LIMIT 10
    ");
    $historyStmt->bind_param('i', $rollData['KSTID']);
    $historyStmt->execute();
    $histRes = $historyStmt->get_result();
    $history = [];
    while ($h = $histRes->fetch_assoc()) {
        $history[] = $h;
    }
    $historyStmt->close();

    echo json_encode([
        'success' => true,
        'data' => $rollData,
        'history' => $history
    ]);
    exit();
}

// -------------------------------------------------------------
// HELPER: GET RACK OCCUPANCY & FIXED SHELF AVAILABILITY
// -------------------------------------------------------------
function knittingDataTransferShelfCodes() {
    $shelves = [];
    foreach (range('A', 'H') as $section) {
        foreach (range(1, 3) as $level) {
            $shelves[] = $section . $level;
        }
    }
    return $shelves;
}

function normalizeKnittingTransferRackNo($rackNo) {
    $rackNo = strtoupper(trim((string) $rackNo));
    if (preg_match('/^(0?[1-9]|1[0-9]|20)(\(GAP\))?$/', $rackNo, $matches)) {
        return str_pad((string) ((int) $matches[1]), 2, '0', STR_PAD_LEFT) . ($matches[2] ?? '');
    }

    $floors = ['1ST FLOOR', '2ND FLOOR', '3RD FLOOR', '4TH FLOOR', '5TH FLOOR'];
    return in_array($rackNo, $floors, true) ? $rackNo : false;
}

function isKnittingTransferFloorRack($rackNo) {
    return preg_match('/^(?:1ST|2ND|3RD|4TH|5TH) FLOOR$/', (string) $rackNo) === 1;
}

function knittingDataTransferRackNumbers() {
    $rackNumbers = [];
    foreach (range(1, 20) as $number) {
        $rackNumbers[] = str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    }
    foreach (range(1, 20) as $number) {
        $rackNumbers[] = str_pad((string) $number, 2, '0', STR_PAD_LEFT) . '(GAP)';
    }
    return array_merge($rackNumbers, ['1ST FLOOR', '2ND FLOOR', '3RD FLOOR', '4TH FLOOR', '5TH FLOOR']);
}

function getRackOccupancy($db, $rackNoPad, $excludeRoll = '') {
    $fixedShelves = knittingDataTransferShelfCodes();

    $normalizedRackNo = normalizeKnittingTransferRackNo($rackNoPad);
    if ($normalizedRackNo === false || isKnittingTransferFloorRack($normalizedRackNo)) {
        return [
            'rack_no' => $rackNoPad,
            'total_slots' => 0,
            'occupied_count' => 0,
            'available_count' => 0,
            'available_shelves' => [],
            'first_available' => null,
            'is_full' => true,
            'slots' => []
        ];
    }
    $unpaddedRackNo = preg_replace('/^0([1-9])/', '$1', $normalizedRackNo);

    $sql = "SELECT TRIM(ROLL) AS ROLL, UPPER(TRIM(RACKLOCATION)) AS LOC, BUYER, STYLE, QTY, PO_NUMBER
            FROM knitting_store 
            WHERE UPPER(TRIM(RACKNO)) IN (?, ?) AND RACKLOCATION IS NOT NULL AND TRIM(RACKLOCATION) != ''";
    if ($excludeRoll !== '') {
        $sql .= " AND TRIM(ROLL) != ?";
        $stmt = $db->prepare($sql);
        $stmt->bind_param('sss', $normalizedRackNo, $unpaddedRackNo, $excludeRoll);
    } else {
        $stmt = $db->prepare($sql);
        $stmt->bind_param('ss', $normalizedRackNo, $unpaddedRackNo);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $occupied = [];
    while ($row = $res->fetch_assoc()) {
        if (in_array($row['LOC'], $fixedShelves, true)) {
            $occupied[$row['LOC']] = $row;
        }
    }
    $stmt->close();

    $available = [];
    $slotList = [];
    foreach ($fixedShelves as $sh) {
        if (isset($occupied[$sh])) {
            $slotList[] = [
                'shelf' => $sh,
                'is_occupied' => true,
                'roll' => $occupied[$sh]['ROLL'],
                'buyer' => $occupied[$sh]['BUYER'],
                'style' => $occupied[$sh]['STYLE'],
                'qty' => $occupied[$sh]['QTY'],
                'po' => $occupied[$sh]['PO_NUMBER']
            ];
        } else {
            $available[] = $sh;
            $slotList[] = [
                'shelf' => $sh,
                'is_occupied' => false,
                'roll' => null
            ];
        }
    }

    return [
        'rack_no' => $rackNoPad,
        'total_slots' => count($fixedShelves),
        'occupied_count' => count($occupied),
        'available_count' => count($available),
        'available_shelves' => $available,
        'first_available' => count($available) > 0 ? $available[0] : null,
        'is_full' => count($available) === 0,
        'slots' => $slotList
    ];
}

// -------------------------------------------------------------
// 2b. GET RACK SHELF AVAILABILITY API
// -------------------------------------------------------------
if ($action === 'get_rack_availability') {
    $rackNo = trim($_GET['rack_no'] ?? '');
    $roll = trim($_GET['roll'] ?? '');
    $normalizedRackNo = normalizeKnittingTransferRackNo($rackNo);

    if ($normalizedRackNo === false) {
        echo json_encode(['success' => false, 'message' => 'Select a valid rack number or floor.']);
        exit();
    }

    $occupancy = getRackOccupancy($db, $normalizedRackNo, $roll);

    echo json_encode(array_merge(['success' => true], $occupancy));
    exit();
}

// -------------------------------------------------------------
// 2c. GET FIXED RACK LIST WITH STORE OCCUPANCY
// -------------------------------------------------------------
if ($action === 'get_racks') {
    $storedByRack = [];
    $res = $db->query("
        SELECT TRIM(RACKNO) AS rack_no,
               COUNT(DISTINCT KSTID) AS rolls_stored,
               COUNT(DISTINCT CASE
                   WHEN UPPER(TRIM(RACKLOCATION)) REGEXP '^[A-H][1-3]$'
                   THEN UPPER(TRIM(RACKLOCATION))
               END) AS occupied_shelves
        FROM knitting_store
        WHERE RACKNO IS NOT NULL AND TRIM(RACKNO) <> ''
        GROUP BY TRIM(RACKNO)
    ");
    if (!$res) {
        echo json_encode(['success' => false, 'message' => 'Unable to load rack occupancy.']);
        exit();
    }

    while ($row = $res->fetch_assoc()) {
        $rackKey = normalizeKnittingTransferRackNo($row['rack_no']);
        if ($rackKey === false) {
            continue;
        }
        if (!isset($storedByRack[$rackKey])) {
            $storedByRack[$rackKey] = ['rolls_stored' => 0, 'occupied_shelves' => 0];
        }
        $storedByRack[$rackKey]['rolls_stored'] += (int)$row['rolls_stored'];
        $storedByRack[$rackKey]['occupied_shelves'] += (int)$row['occupied_shelves'];
    }

    $racks = [];
    foreach (knittingDataTransferRackNumbers() as $rackNo) {
        $rackStats = $storedByRack[$rackNo] ?? ['rolls_stored' => 0, 'occupied_shelves' => 0];
        $isFloorRack = isKnittingTransferFloorRack($rackNo);
        $totalShelves = $isFloorRack ? 0 : count(knittingDataTransferShelfCodes());
        $racks[] = [
            'rack_no' => $rackNo,
            'rack_label' => $rackNo,
            'total_shelves' => $totalShelves,
            'rolls_stored' => $rackStats['rolls_stored'],
            'available_shelves' => max(0, $totalShelves - $rackStats['occupied_shelves'])
        ];
    }

    echo json_encode([
        'success' => true,
        'count' => count($racks),
        'data' => $racks
    ]);
    exit();
}

// -------------------------------------------------------------
// 2c. GET AVAILABLE PURCHASE ORDERS
// -------------------------------------------------------------
if ($action === 'get_po_numbers') {
    $result = $db->query("
        SELECT DISTINCT TRIM(PO_NUMBER) AS PO_NUMBER
        FROM knitting_store
        WHERE PO_NUMBER IS NOT NULL AND TRIM(PO_NUMBER) <> ''
        ORDER BY TRIM(PO_NUMBER)
    ");
    if (!$result) {
        error_log('Unable to load Store Rack Transfer PO numbers: ' . $db->error);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to load available PO numbers.']);
        exit();
    }

    $poNumbers = [];
    while ($row = $result->fetch_assoc()) {
        $poNumbers[] = $row['PO_NUMBER'];
    }
    $result->free();

    echo json_encode(['success' => true, 'data' => $poNumbers]);
    exit();
}

// -------------------------------------------------------------
// 2d. GET FIXED SHELVES FOR A SPECIFIC RACK
// -------------------------------------------------------------
if ($action === 'get_shelves') {
    $rackNo = trim($_GET['rack_no'] ?? '');
    $roll = trim($_GET['roll'] ?? '');
    $normalizedRackNo = normalizeKnittingTransferRackNo($rackNo);

    if ($normalizedRackNo === false || isKnittingTransferFloorRack($normalizedRackNo)) {
        echo json_encode(['success' => false, 'message' => 'Select a numbered or GAP rack to choose a shelf.']);
        exit();
    }

    $rackNoPad = $normalizedRackNo;
    $unpaddedRackNo = preg_replace('/^0([1-9])/', '$1', $rackNoPad);

    $shelfCodes = knittingDataTransferShelfCodes();
    $sql = "SELECT UPPER(TRIM(RACKLOCATION)) AS shelf, ROLL AS roll, BUYER, STYLE, QTY, PO_NUMBER
            FROM knitting_store
            WHERE UPPER(TRIM(RACKNO)) IN (?, ?)
              AND RACKLOCATION IS NOT NULL
              AND TRIM(RACKLOCATION) <> ''";
    if ($roll !== '') {
        $sql .= " AND TRIM(ROLL) <> ?";
    }
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Unable to load rack shelves.']);
        exit();
    }
    if ($roll !== '') {
        $stmt->bind_param('sss', $rackNoPad, $unpaddedRackNo, $roll);
    } else {
        $stmt->bind_param('ss', $rackNoPad, $unpaddedRackNo);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    $occupiedShelves = [];
    while ($row = $res->fetch_assoc()) {
        if (in_array($row['shelf'], $shelfCodes, true)) {
            $occupiedShelves[$row['shelf']] = $row;
        }
    }
    $stmt->close();

    $shelves = [];
    $occupiedCount = 0;
    foreach ($shelfCodes as $shelf) {
        $row = $occupiedShelves[$shelf] ?? [];
        $isOcc = !empty($row['roll']);
        if ($isOcc) $occupiedCount++;

        $shelves[] = [
            'shelf' => $shelf,
            'section' => 'Section ' . substr($shelf, 0, 1),
            'label' => "Shelf " . $shelf,
            'is_occupied' => $isOcc,
            'roll' => $row['roll'] ?? null,
            'buyer' => $row['BUYER'] ?? null,
            'style' => $row['STYLE'] ?? null,
            'qty' => isset($row['QTY']) ? floatval($row['QTY']) : null,
            'po' => $row['PO_NUMBER'] ?? null
        ];
    }

    echo json_encode([
        'success' => true,
        'rack_no' => $rackNoPad,
        'total_shelves' => count($shelves),
        'occupied_count' => $occupiedCount,
        'available_count' => count($shelves) - $occupiedCount,
        'data' => $shelves
    ]);
    exit();
}

// -------------------------------------------------------------
// 3. EXECUTE Store Rack Transfer (USER-SELECTED RACK & SHELF)
// -------------------------------------------------------------
if ($action === 'transfer_rack') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['success' => false, 'message' => 'POST request expected.']);
        exit();
    }

    $roll = trim($_POST['roll'] ?? '');
    $toRackNo = trim($_POST['to_rackno'] ?? '');
    $toRackLocation = strtoupper(trim($_POST['to_racklocation'] ?? ''));
    $toPoNumber = trim($_POST['to_po_number'] ?? '');
    $rackRequested = $toRackNo !== '' || $toRackLocation !== '';

    if ($roll === '') {
        echo json_encode(['success' => false, 'message' => 'Roll number is required.']);
        exit();
    }

    $normalizedTargetRack = $rackRequested ? normalizeKnittingTransferRackNo($toRackNo) : '';
    if ($rackRequested) {
        if ($normalizedTargetRack === false) {
            echo json_encode(['success' => false, 'message' => 'Please select a valid destination rack or floor.']);
            exit();
        }

        if (isKnittingTransferFloorRack($normalizedTargetRack) && $toRackLocation !== '') {
            echo json_encode(['success' => false, 'message' => 'Floor destinations do not use a shelf location.']);
            exit();
        }

        if (!isKnittingTransferFloorRack($normalizedTargetRack) && !preg_match('/^[A-H][1-3]$/', $toRackLocation)) {
            echo json_encode(['success' => false, 'message' => 'Invalid Shelf/Location. Select a location from A1 to H3.']);
            exit();
        }
    }

    // Check existing roll in knitting_store
    $chkStmt = $db->prepare("SELECT KSTID, ROLL, BUDAT, RACKNO, RACKLOCATION, QTY, PO_NUMBER, BUYER, STYLE, COLOR, FTYPE FROM knitting_store WHERE TRIM(ROLL) = ? LIMIT 1");
    $chkStmt->bind_param('s', $roll);
    $chkStmt->execute();
    $res = $chkStmt->get_result();
    $curr = $res->fetch_assoc();
    $chkStmt->close();

    if (!$curr) {
        echo json_encode(['success' => false, 'message' => "Roll '$roll' is not currently in the knitting store."]);
        exit();
    }

    $currentPoNumber = trim((string)($curr['PO_NUMBER'] ?? ''));
    if (strcasecmp($toPoNumber, $currentPoNumber) === 0) {
        $toPoNumber = $currentPoNumber;
    }
    $poChanged = $toPoNumber !== $currentPoNumber;
    if ($poChanged) {
        if ($toPoNumber === '') {
            echo json_encode(['success' => false, 'message' => 'Select an available Transfer PO No.']);
            exit();
        }
        $poStmt = $db->prepare("SELECT 1 FROM knitting_store WHERE TRIM(PO_NUMBER) = ? LIMIT 1");
        $poStmt->bind_param('s', $toPoNumber);
        $poStmt->execute();
        $poExists = $poStmt->get_result()->num_rows > 0;
        $poStmt->close();
        if (!$poExists) {
            echo json_encode(['success' => false, 'message' => 'Transfer PO No must be selected from the available PO list.']);
            exit();
        }
    }

    $currRackValue = trim((string)($curr['RACKNO'] ?? ''));
    $normalizedCurrentRack = $currRackValue !== '' ? normalizeKnittingTransferRackNo($currRackValue) : '';
    $currRackNoPad = $normalizedCurrentRack !== false && $normalizedCurrentRack !== ''
        ? $normalizedCurrentRack
        : ($currRackValue !== '' ? str_pad($currRackValue, 2, '0', STR_PAD_LEFT) : '');
    $currLoc = strtoupper(trim($curr['RACKLOCATION'] ?? ''));
    $currFullRack = $currRackNoPad . $currLoc;
    $fromRackRecord = $currFullRack ?: ($currRackNoPad ?: 'NONE');
    $toRackNoPad = $rackRequested ? $normalizedTargetRack : $currRackNoPad;
    $toRackLocation = $rackRequested
        ? (isKnittingTransferFloorRack($normalizedTargetRack) ? '' : $toRackLocation)
        : $currLoc;
    $newFullRack = $toRackNoPad . $toRackLocation;
    $rackChanged = $rackRequested
        && ($currRackNoPad !== $toRackNoPad || $currLoc !== $toRackLocation);

    if (!$poChanged && !$rackChanged) {
        echo json_encode([
            'success' => false,
            'message' => 'No changes to transfer. Select a different PO or destination rack and shelf.'
        ]);
        exit();
    }

    $db->begin_transaction();
    try {
        if ($rackChanged && $poChanged) {
            $updateStmt = $db->prepare("UPDATE knitting_store SET RACKNO = ?, RACKLOCATION = ?, PO_NUMBER = ? WHERE KSTID = ?");
            $updateStmt->bind_param('sssi', $toRackNoPad, $toRackLocation, $toPoNumber, $curr['KSTID']);
        } elseif ($rackChanged) {
            $updateStmt = $db->prepare("UPDATE knitting_store SET RACKNO = ?, RACKLOCATION = ? WHERE KSTID = ?");
            $updateStmt->bind_param('ssi', $toRackNoPad, $toRackLocation, $curr['KSTID']);
        } else {
            $updateStmt = $db->prepare("UPDATE knitting_store SET PO_NUMBER = ? WHERE KSTID = ?");
            $updateStmt->bind_param('si', $toPoNumber, $curr['KSTID']);
        }
        if (!$updateStmt->execute()) {
            throw new Exception("Store update failed: " . $updateStmt->error);
        }
        $updateStmt->close();

        $toRackRecord = $rackChanged ? $newFullRack : $fromRackRecord;
        $logStmt = $db->prepare("
            INSERT INTO knitting_data_transfer (BUDAT, KSTID, ROLLNO, FROM_PO_NO, TO_PO_NO, FRACK, TORACK, TBUDATE)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $logStmt->bind_param(
            'sisssss',
            $curr['BUDAT'],
            $curr['KSTID'],
            $curr['ROLL'],
            $currentPoNumber,
            $toPoNumber,
            $fromRackRecord,
            $toRackRecord
        );
        if (!$logStmt->execute()) {
            throw new Exception("Audit log insert failed: " . $logStmt->error);
        }
        $logStmt->close();

        $db->commit();

        $changeType = $poChanged && $rackChanged
            ? 'po_and_rack'
            : ($poChanged ? 'po_only' : 'rack_only');
        $changeParts = [];
        if ($poChanged) {
            $changeParts[] = 'PO changed to ' . $toPoNumber;
        }
        if ($rackChanged) {
            $changeParts[] = isKnittingTransferFloorRack($toRackNoPad)
                ? 'moved to ' . $toRackNoPad
                : 'moved to Rack ' . $toRackNoPad . ' (Shelf ' . $toRackLocation . ')';
        }

        echo json_encode([
            'success' => true,
            'message' => "Roll '$roll' updated: " . implode(' and ', $changeParts) . '.',
            'roll' => $roll,
            'from_po_number' => $currentPoNumber,
            'to_po_number' => $toPoNumber,
            'from_rack' => $fromRackRecord,
            'to_rack' => $toRackRecord,
            'to_rackno' => $toRackNoPad,
            'to_racklocation' => $toRackLocation,
            'po_changed' => $poChanged,
            'rack_changed' => $rackChanged,
            'change_type' => $changeType
        ]);
        exit();

    } catch (Exception $e) {
        $db->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit();
    }
}

// -------------------------------------------------------------
// 3b. EXECUTE BATCH Store Rack Transfer (USER-SELECTED RACK & SHELF)
// -------------------------------------------------------------
if ($action === 'batch_transfer') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        echo json_encode(['success' => false, 'message' => 'POST request expected.']);
        exit();
    }

    $rawRolls = $_POST['rolls'] ?? [];
    if (is_string($rawRolls)) {
        $rawRolls = json_decode($rawRolls, true) ?: explode(',', $rawRolls);
    }
    $rolls = array_values(array_filter(array_map('trim', (array)$rawRolls)));
    $transferPoNumbers = isset($_POST['transfer_pos']) && is_array($_POST['transfer_pos'])
        ? $_POST['transfer_pos']
        : [];

    $toRackNo = trim($_POST['to_rackno'] ?? '');
    $toRackLocation = strtoupper(trim($_POST['to_racklocation'] ?? ''));
    $rackRequested = $toRackNo !== '' || $toRackLocation !== '';

    if (empty($rolls)) {
        echo json_encode(['success' => false, 'message' => 'No rolls selected for transfer.']);
        exit();
    }

    $normalizedTargetRack = $rackRequested ? normalizeKnittingTransferRackNo($toRackNo) : '';
    if ($rackRequested) {
        if ($normalizedTargetRack === false) {
            echo json_encode(['success' => false, 'message' => 'Please select a valid destination rack or floor.']);
            exit();
        }

        if (isKnittingTransferFloorRack($normalizedTargetRack) && $toRackLocation !== '') {
            echo json_encode(['success' => false, 'message' => 'Floor destinations do not use a shelf location.']);
            exit();
        }

        if (!isKnittingTransferFloorRack($normalizedTargetRack) && !preg_match('/^[A-H][1-3]$/', $toRackLocation)) {
            echo json_encode(['success' => false, 'message' => 'Invalid Shelf/Location. Select a location from A1 to H3.']);
            exit();
        }
    }

    $toRackNoPad = $rackRequested ? $normalizedTargetRack : '';

    $db->begin_transaction();
    try {
        $transferredCount = 0;
        $allocations = [];
        $changeCounts = ['po_only' => 0, 'rack_only' => 0, 'po_and_rack' => 0];
        $unchangedCount = 0;

        foreach ($rolls as $roll) {
            $chkStmt = $db->prepare("SELECT KSTID, ROLL, BUDAT, RACKNO, RACKLOCATION, PO_NUMBER FROM knitting_store WHERE TRIM(ROLL) = ? LIMIT 1");
            $chkStmt->bind_param('s', $roll);
            $chkStmt->execute();
            $curr = $chkStmt->get_result()->fetch_assoc();
            $chkStmt->close();

            if (!$curr) continue;

            $currentPoNumber = trim((string)($curr['PO_NUMBER'] ?? ''));
            $toPoNumber = trim((string)($transferPoNumbers[$roll] ?? $currentPoNumber));
            if (strcasecmp($toPoNumber, $currentPoNumber) === 0) {
                $toPoNumber = $currentPoNumber;
            }
            $poChanged = $toPoNumber !== $currentPoNumber;
            if ($poChanged) {
                if ($toPoNumber === '') {
                    throw new Exception("Select an available Transfer PO No for roll '$roll'.");
                }
                $poStmt = $db->prepare("SELECT 1 FROM knitting_store WHERE TRIM(PO_NUMBER) = ? LIMIT 1");
                $poStmt->bind_param('s', $toPoNumber);
                if (!$poStmt->execute()) {
                    throw new Exception("Unable to validate Transfer PO No for roll '$roll': " . $poStmt->error);
                }
                $poExists = $poStmt->get_result()->num_rows > 0;
                $poStmt->close();
                if (!$poExists) {
                    throw new Exception("Transfer PO No for roll '$roll' must be selected from the available PO list.");
                }
            }

            $currRackValue = trim((string)($curr['RACKNO'] ?? ''));
            $normalizedCurrentRack = $currRackValue !== '' ? normalizeKnittingTransferRackNo($currRackValue) : '';
            $currRackNoPad = $normalizedCurrentRack !== false && $normalizedCurrentRack !== ''
                ? $normalizedCurrentRack
                : ($currRackValue !== '' ? str_pad($currRackValue, 2, '0', STR_PAD_LEFT) : '');
            $currLoc = strtoupper(trim($curr['RACKLOCATION'] ?? ''));
            $fromRecord = ($currRackNoPad . $currLoc) ?: 'NONE';
            $targetRackNoPad = $rackRequested ? $toRackNoPad : $currRackNoPad;
            $targetLocation = $rackRequested
                ? (isKnittingTransferFloorRack($normalizedTargetRack) ? '' : $toRackLocation)
                : $currLoc;
            $rackChanged = $rackRequested
                && ($currRackNoPad !== $targetRackNoPad || $currLoc !== $targetLocation);

            if (!$poChanged && !$rackChanged) {
                $unchangedCount++;
                continue;
            }

            if ($rackChanged && $poChanged) {
                $uStmt = $db->prepare("UPDATE knitting_store SET RACKNO = ?, RACKLOCATION = ?, PO_NUMBER = ? WHERE KSTID = ?");
                $uStmt->bind_param('sssi', $targetRackNoPad, $targetLocation, $toPoNumber, $curr['KSTID']);
            } elseif ($rackChanged) {
                $uStmt = $db->prepare("UPDATE knitting_store SET RACKNO = ?, RACKLOCATION = ? WHERE KSTID = ?");
                $uStmt->bind_param('ssi', $targetRackNoPad, $targetLocation, $curr['KSTID']);
            } else {
                $uStmt = $db->prepare("UPDATE knitting_store SET PO_NUMBER = ? WHERE KSTID = ?");
                $uStmt->bind_param('si', $toPoNumber, $curr['KSTID']);
            }
            if (!$uStmt->execute()) {
                throw new Exception("Store update failed for roll '$roll': " . $uStmt->error);
            }
            $uStmt->close();

            $toRecord = $rackChanged ? $targetRackNoPad . $targetLocation : $fromRecord;
            $lStmt = $db->prepare("
                INSERT INTO knitting_data_transfer (BUDAT, KSTID, ROLLNO, FROM_PO_NO, TO_PO_NO, FRACK, TORACK, TBUDATE)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $lStmt->bind_param(
                'sisssss',
                $curr['BUDAT'],
                $curr['KSTID'],
                $curr['ROLL'],
                $currentPoNumber,
                $toPoNumber,
                $fromRecord,
                $toRecord
            );
            if (!$lStmt->execute()) {
                throw new Exception("Transfer log insert failed for roll '$roll': " . $lStmt->error);
            }
            $lStmt->close();

            $transferredCount++;
            $changeType = $poChanged && $rackChanged
                ? 'po_and_rack'
                : ($poChanged ? 'po_only' : 'rack_only');
            $changeCounts[$changeType]++;
            $allocations[] = [
                'roll' => $roll,
                'from_po_number' => $currentPoNumber,
                'to_po_number' => $toPoNumber,
                'from_rack' => $fromRecord,
                'to_rack' => $toRecord,
                'change_type' => $changeType
            ];
        }

        if ($transferredCount === 0) {
            throw new Exception('No selected rolls have any PO or rack changes.');
        }

        $db->commit();
        $summaryParts = [];
        foreach ([
            'po_only' => 'PO only',
            'rack_only' => 'rack only',
            'po_and_rack' => 'PO and rack'
        ] as $type => $label) {
            if ($changeCounts[$type] > 0) {
                $summaryParts[] = $changeCounts[$type] . ' ' . $label;
            }
        }
        $message = "Updated $transferredCount roll(s): " . implode(', ', $summaryParts) . '.';
        if ($unchangedCount > 0) {
            $message .= " $unchangedCount unchanged roll(s) skipped.";
        }

        echo json_encode([
            'success' => true,
            'message' => $message,
            'count' => $transferredCount,
            'change_counts' => $changeCounts,
            'allocations' => $allocations
        ]);
        exit();
    } catch (Exception $e) {
        $db->rollback();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit();
    }
}

// -------------------------------------------------------------
// 4. GET TRANSFER AUDIT LOGS
// -------------------------------------------------------------
if ($action === 'get_logs') {
    $limit = isset($_GET['limit']) ? intval($_GET['limit']) : 50;
    if ($limit <= 0 || $limit > 200) $limit = 50;

    $sql = "SELECT l.KRTID AS id, l.KSTID, l.BUDAT, l.TBUDATE,
                   s.ROLL AS roll,
                   l.FRACK AS from_rack, l.TORACK AS to_rack,
           l.FROM_PO_NO AS from_po_number, l.TO_PO_NO AS to_po_number,
           s.BUYER, s.STYLE, s.COLOR, CAST(s.QTY AS DECIMAL(12,3)) AS QTY, s.PO_NUMBER
            FROM knitting_data_transfer l
            INNER JOIN knitting_store s ON s.KSTID = l.KSTID
            ORDER BY l.KRTID DESC
            LIMIT $limit";

    $res = $db->query($sql);
    $logs = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $logs[] = $row;
        }
    }

    echo json_encode([
        'success' => true,
        'count' => count($logs),
        'data' => $logs
    ]);
    exit();
}

// -------------------------------------------------------------
// 5. GET DASHBOARD METRICS / SUMMARY
// -------------------------------------------------------------
if ($action === 'get_stats') {
    // Total rolls & weight in store
    $stRow = mysqli_fetch_assoc(mysqli_query($db, "SELECT COUNT(*) as total_rolls, COALESCE(SUM(CAST(QTY AS DECIMAL(12,3))),0) as total_qty, COUNT(DISTINCT RACKNO) as active_racks FROM knitting_store"));
    
    // Transfers today
    $trRow = mysqli_fetch_assoc(mysqli_query($db, "SELECT COUNT(*) as transfers_today FROM knitting_data_transfer WHERE DATE(TBUDATE) = CURDATE()"));

    // Distinct rack numbers in use
    $rackListRes = mysqli_query($db, "SELECT DISTINCT RACKNO FROM knitting_store WHERE RACKNO IS NOT NULL AND TRIM(RACKNO) <> '' ORDER BY CAST(RACKNO AS UNSIGNED)");
    $racks = [];
    while ($r = mysqli_fetch_assoc($rackListRes)) {
        $racks[] = str_pad($r['RACKNO'], 2, '0', STR_PAD_LEFT);
    }

    echo json_encode([
        'success' => true,
        'total_rolls' => intval($stRow['total_rolls'] ?? 0),
        'total_qty' => round(floatval($stRow['total_qty'] ?? 0), 3),
        'active_racks' => intval($stRow['active_racks'] ?? 0),
        'transfers_today' => intval($trRow['transfers_today'] ?? 0),
        'racks_in_use' => $racks
    ]);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid or missing action.']);
exit();
