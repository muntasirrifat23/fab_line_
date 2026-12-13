<?php
session_start();
require_once 'config.php';
require_once 'dyeing_process_fields.php';
require_once 'quantity_precision.php';

header('Content-Type: application/json; charset=utf-8');

function respond($payload, $statusCode = 200)
{
    http_response_code($statusCode);
    echo json_encode($payload);
    exit;
}

function formatDeliveryQuantity($value)
{
    if (!is_numeric($value) || !is_finite((float)$value)) {
        throw new InvalidArgumentException('A delivery line has an invalid quantity.');
    }

    return number_format((float)$value, 3, '.', '');
}

function ensureDeliveryColumnAfter($db, &$columns, $name, $definition, $after)
{
    $name = strtoupper($name);
    $after = strtoupper($after);
    $columnIndex = array_search($name, $columns, true);
    $afterIndex = array_search($after, $columns, true);
    if ($afterIndex === false) {
        throw new RuntimeException('Cannot position ' . $name . ' after missing column ' . $after . '.');
    }

    if ($columnIndex === false) {
        if (!$db->query("ALTER TABLE knitting_batch_delivery ADD COLUMN {$name} {$definition} AFTER {$after}")) {
            throw new RuntimeException('Could not add ' . $name . ' to delivery records: ' . $db->error);
        }
        array_splice($columns, $afterIndex + 1, 0, [$name]);
        return;
    }

    if ($columnIndex === $afterIndex + 1) {
        return;
    }

    if (!$db->query("ALTER TABLE knitting_batch_delivery MODIFY COLUMN {$name} {$definition} AFTER {$after}")) {
        throw new RuntimeException('Could not position ' . $name . ' in delivery records: ' . $db->error);
    }
    array_splice($columns, $columnIndex, 1);
    $afterIndex = array_search($after, $columns, true);
    array_splice($columns, $afterIndex + 1, 0, [$name]);
}

class DeliveryRequestException extends RuntimeException
{
    public $statusCode;

    public function __construct($message, $statusCode)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
    }
}

if (!isset($_SESSION['username'])) {
    respond(['success' => false, 'message' => 'Unauthorized. Please login.'], 401);
}

try {
    ensureThreeDecimalQuantity($db, 'knitting_store');
    ensureDyeingBatchQuantityColumns($db);
    if (!$db->query(
        "CREATE TABLE IF NOT EXISTS knitting_batch_delivery (
            DBDTID INT(11) NOT NULL AUTO_INCREMENT,
            BUDAT DATE DEFAULT NULL,
            KCHALLAN VARCHAR(20) DEFAULT NULL,
            TO_NAME VARCHAR(255) DEFAULT NULL,
            BCARD VARCHAR(30) DEFAULT NULL,
            ROLL VARCHAR(50) DEFAULT NULL,
            BATCH_LINE_ID INT(11) DEFAULT NULL,
            PO_NUMBER VARCHAR(50) DEFAULT NULL,
            QTY VARCHAR(50) DEFAULT NULL,
            SONO VARCHAR(50) DEFAULT NULL,
            BUYER VARCHAR(100) DEFAULT NULL,
            STYLE VARCHAR(100) DEFAULT NULL,
            COLOR VARCHAR(100) DEFAULT NULL,
            DYMCNO VARCHAR(100) DEFAULT NULL,
            MCDIA VARCHAR(100) DEFAULT NULL,
            CUSTOMER VARCHAR(100) DEFAULT NULL,
            O_T VARCHAR(20) DEFAULT NULL,
            SL VARCHAR(100) DEFAULT NULL,
            FTYPE VARCHAR(50) DEFAULT NULL,
            FGSM VARCHAR(20) DEFAULT NULL,
            FDIA VARCHAR(20) DEFAULT NULL,
            FEEDER_PLAN VARCHAR(100) DEFAULT NULL,
            LOT_NO VARCHAR(100) DEFAULT NULL,
            YTYPE VARCHAR(50) DEFAULT NULL,
            YCOUNT VARCHAR(100) DEFAULT NULL,
            YBRAND VARCHAR(100) DEFAULT NULL,
            CATEGORY VARCHAR(100) DEFAULT NULL,
            FT VARCHAR(100) DEFAULT NULL,
            GATE_PASS_NO VARCHAR(100) DEFAULT NULL,
            VEHICLE_NO VARCHAR(100) DEFAULT NULL,
            DELIVERY_REMARKS VARCHAR(255) DEFAULT NULL,
            BATCH_CATEGORY VARCHAR(100) NULL DEFAULT NULL,
            DOP VARCHAR(100) DEFAULT NULL,
            DID VARCHAR(100) DEFAULT NULL,
            PRIMARY KEY (DBDTID),
            KEY idx_dyeing_delivery_line (BCARD, BATCH_LINE_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    )) {
        respond(['success' => false, 'message' => 'Could not initialize delivery records: ' . $db->error], 500);
    }
    ensureDyeingBatchLineSchema($db);
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    ensureDyeingBatchCreatorColumns($db);
    ensureDyeingProcessColumns($db, 'knitting_batch_delivery');

    $deliveryColumnsResult = $db->query("SHOW COLUMNS FROM knitting_batch_delivery");
    if (!$deliveryColumnsResult) {
        respond(['success' => false, 'message' => 'Could not inspect delivery table: ' . $db->error], 500);
    }
    $deliveryColumns = [];
    while ($column = $deliveryColumnsResult->fetch_assoc()) {
        $deliveryColumns[] = strtoupper($column['Field']);
    }
    if (in_array('MCNO', $deliveryColumns, true) && in_array('DYMCNO', $deliveryColumns, true)) {
        respond(['success' => false, 'message' => 'Both MCNO and DYMCNO columns exist in knitting_batch_delivery. Resolve the schema before continuing.'], 500);
    }
    if (in_array('MCNO', $deliveryColumns, true)) {
        if (!$db->query("ALTER TABLE knitting_batch_delivery CHANGE COLUMN MCNO DYMCNO VARCHAR(100) DEFAULT NULL")) {
            respond(['success' => false, 'message' => 'Could not rename MCNO to DYMCNO: ' . $db->error], 500);
        }
        $deliveryColumns[array_search('MCNO', $deliveryColumns, true)] = 'DYMCNO';
    } elseif (!in_array('DYMCNO', $deliveryColumns, true)) {
        if (!$db->query("ALTER TABLE knitting_batch_delivery ADD COLUMN DYMCNO VARCHAR(100) DEFAULT NULL AFTER COLOR")) {
            respond(['success' => false, 'message' => 'Could not add DYMCNO: ' . $db->error], 500);
        }
        $deliveryColumns[] = 'DYMCNO';
    }
    if (in_array('RACK', $deliveryColumns, true) && !$db->query("ALTER TABLE knitting_batch_delivery DROP COLUMN RACK")) {
        respond(['success' => false, 'message' => 'Could not remove RACK from knitting_batch_delivery: ' . $db->error], 500);
    }
    $rackIndex = array_search('RACK', $deliveryColumns, true);
    if ($rackIndex !== false) {
        unset($deliveryColumns[$rackIndex]);
        $deliveryColumns = array_values($deliveryColumns);
    }

    ensureDeliveryColumnAfter($db, $deliveryColumns, 'KCHALLAN', 'VARCHAR(20) DEFAULT NULL', 'BUDAT');
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'TO_NAME', 'VARCHAR(255) DEFAULT NULL', 'KCHALLAN');
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'GATE_PASS_NO', 'VARCHAR(100) DEFAULT NULL', 'CATEGORY');
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'VEHICLE_NO', 'VARCHAR(100) DEFAULT NULL', 'GATE_PASS_NO');
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'BATCH_CATEGORY', 'VARCHAR(100) NULL DEFAULT NULL', 'HEAT_SET');

    $requiredDeliveryColumns = [
        'DBDTID', 'BUDAT', 'KCHALLAN', 'TO_NAME', 'BCARD', 'ROLL', 'BATCH_LINE_ID', 'PO_NUMBER', 'QTY',
        'BODY_QTY', 'RIB_QTY', 'NECK_QTY', 'SONO',
        'BUYER', 'STYLE', 'COLOR', 'DYMCNO', 'MCDIA', 'CUSTOMER', 'O_T', 'SL',
        'FTYPE', 'FGSM', 'FDIA', 'FEEDER_PLAN', 'LOT_NO', 'YTYPE', 'YCOUNT',
        'YBRAND', 'CATEGORY', 'FT', 'GATE_PASS_NO', 'VEHICLE_NO', 'BATCH_CATEGORY', 'DOP', 'DID'
    ];
    $missingDeliveryColumns = array_diff($requiredDeliveryColumns, $deliveryColumns);
    if ($missingDeliveryColumns) {
        respond([
            'success' => false,
            'message' => 'Delivery table schema is missing required columns: ' . implode(', ', $missingDeliveryColumns)
        ], 500);
    }

    foreach (['DELIVERY_REMARKS' => 'VARCHAR(255) DEFAULT NULL'] as $columnName => $definition) {
        if (!in_array($columnName, $deliveryColumns, true)) {
            if (!$db->query("ALTER TABLE knitting_batch_delivery ADD COLUMN {$columnName} {$definition}")) {
                respond([
                    'success' => false,
                    'message' => 'Could not add ' . $columnName . ' to delivery details: ' . $db->error
                ], 500);
            }
            $deliveryColumns[] = $columnName;
        }
    }

    $nonOperatorColumns = array_values(array_diff($deliveryColumns, ['DOP', 'DID']));
    $lastNonOperatorColumn = end($nonOperatorColumns);
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'DOP', 'VARCHAR(100) DEFAULT NULL', $lastNonOperatorColumn);
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'DID', 'VARCHAR(100) DEFAULT NULL', 'DOP');

    $legacyTableResult = $db->query("SHOW TABLES LIKE 'knitting_delivery_challan'");
    if (!$legacyTableResult) {
        respond(['success' => false, 'message' => 'Could not check the old Knitting challan table: ' . $db->error], 500);
    }
    if ($legacyTableResult->num_rows > 0) {
        $headerSchema = $db->query("SHOW COLUMNS FROM knitting_delivery_challan");
        if (!$headerSchema) {
            respond(['success' => false, 'message' => 'Could not inspect the old Knitting challan table: ' . $db->error], 500);
        }
        $headerColumns = [];
        while ($column = $headerSchema->fetch_assoc()) {
            $headerColumns[] = strtoupper($column['Field']);
        }
        $headerSchema->free();

        if (!in_array('KNITTING_CHALLAN_ID', $deliveryColumns, true) ||
            !in_array('KDCID', $headerColumns, true)) {
            respond([
                'success' => false,
                'message' => 'Could not migrate old challan data because the legacy challan link is missing.'
            ], 500);
        }

        $legacyExpressions = [
            'KCHALLAN' => in_array('KCHALLAN', $headerColumns, true)
                ? "COALESCE(NULLIF(h.KCHALLAN, ''), CONCAT('C', LPAD(h.KDCID, 9, '0')))"
                : "CONCAT('C', LPAD(h.KDCID, 9, '0'))"
        ];
        foreach ([
            'TO_NAME' => 'TO_NAME',
            'GATE_PASS_NO' => 'GATE_PASS_NO',
            'VEHICLE_NO' => 'VEHICLE_NO'
        ] as $deliveryColumn => $headerColumn) {
            if (in_array($headerColumn, $headerColumns, true)) {
                $legacyExpressions[$deliveryColumn] = "h.{$headerColumn}";
            }
        }

        $legacyAssignments = [];
        $legacyEmptyChecks = [];
        foreach ($legacyExpressions as $deliveryColumn => $expression) {
            $legacyAssignments[] = "t.{$deliveryColumn} = COALESCE(NULLIF(t.{$deliveryColumn}, ''), {$expression})";
            $legacyEmptyChecks[] = "(t.{$deliveryColumn} IS NULL OR t.{$deliveryColumn} = '')";
        }
        if ($legacyAssignments) {
            $migrateSql = "UPDATE knitting_batch_delivery t
                INNER JOIN knitting_delivery_challan h ON h.KDCID = t.KNITTING_CHALLAN_ID
                SET " . implode(', ', $legacyAssignments) . "
                WHERE " . implode(' OR ', $legacyEmptyChecks);
            if (!$db->query($migrateSql)) {
                respond(['success' => false, 'message' => 'Could not migrate old challan data: ' . $db->error], 500);
            }
        }
    }
    ensureDeliveryColumnAfter($db, $deliveryColumns, 'BATCH_CATEGORY', 'VARCHAR(100) NULL DEFAULT NULL', 'DELIVERY_REMARKS');

    if (in_array('CHALLAN_NO', $deliveryColumns, true) &&
        !$db->query("ALTER TABLE knitting_batch_delivery DROP COLUMN CHALLAN_NO")) {
        respond(['success' => false, 'message' => 'Could not remove CHALLAN_NO from delivery records: ' . $db->error], 500);
    }
    $legacyLinkIndex = $db->query("SHOW INDEX FROM knitting_batch_delivery WHERE Key_name = 'idx_knitting_challan'");
    if (!$legacyLinkIndex) {
        respond(['success' => false, 'message' => 'Could not inspect the old challan index: ' . $db->error], 500);
    }
    if ($legacyLinkIndex->num_rows > 0 &&
        !$db->query("ALTER TABLE knitting_batch_delivery DROP INDEX idx_knitting_challan")) {
        respond(['success' => false, 'message' => 'Could not remove the old challan index: ' . $db->error], 500);
    }
    if (in_array('KNITTING_CHALLAN_ID', $deliveryColumns, true) &&
        !$db->query("ALTER TABLE knitting_batch_delivery DROP COLUMN KNITTING_CHALLAN_ID")) {
        respond(['success' => false, 'message' => 'Could not remove the old challan link: ' . $db->error], 500);
    }
    if ($legacyTableResult->num_rows > 0 && !$db->query("DROP TABLE knitting_delivery_challan")) {
        respond(['success' => false, 'message' => 'Could not remove the old Knitting challan table: ' . $db->error], 500);
    }
} catch (Throwable $error) {
    respond(['success' => false, 'message' => 'Could not initialize delivery records: ' . $error->getMessage()], 500);
}

function fetchDeliveryBatchRows($db, $cardNo)
{
    $targetQuantitySql = dyeingProcessQuantitySql('dbc');
    $deliveredQuantitySql = dyeingProcessQuantitySql('delivery');
    $sql = "SELECT dbc.DBCTID AS BATCH_LINE_ID,
                   MAX(TRIM(dbc.PO_NUMBER)) AS PO_NUMBER,
                   MAX(TRIM(dbc.COLOR)) AS COLOR,
                   MAX(TRIM(dbc.FTYPE)) AS FTYPE,
                   MAX(TRIM(dbc.FT)) AS FT,
                   MAX(CAST(" . $targetQuantitySql . " AS DECIMAL(12,3))) AS TARGET_QTY,
                   MAX(CAST(COALESCE(dbc.BODY_QTY, 0) AS DECIMAL(12,3))) AS TARGET_BODY_QTY,
                   MAX(CAST(COALESCE(dbc.RIB_QTY, 0) AS DECIMAL(12,3))) AS TARGET_RIB_QTY,
                   MAX(CAST(COALESCE(dbc.NECK_QTY, 0) AS DECIMAL(12,3))) AS TARGET_NECK_QTY,
                   COALESCE(MAX(delivered.DELIVERED_QTY), 0) AS FULFILLED_QTY,
                   COALESCE(MAX(delivered.DELIVERED_BODY_QTY), 0) AS FULFILLED_BODY_QTY,
                   COALESCE(MAX(delivered.DELIVERED_RIB_QTY), 0) AS FULFILLED_RIB_QTY,
                   COALESCE(MAX(delivered.DELIVERED_NECK_QTY), 0) AS FULFILLED_NECK_QTY,
                   GREATEST(
                       MAX(CAST(" . $targetQuantitySql . " AS DECIMAL(12,3))) -
                       COALESCE(MAX(delivered.DELIVERED_QTY), 0),
                       0
                   ) AS REMAINING_QTY,
                   GREATEST(
                       MAX(CAST(COALESCE(dbc.BODY_QTY, 0) AS DECIMAL(12,3))) -
                       COALESCE(MAX(delivered.DELIVERED_BODY_QTY), 0),
                       0
                   ) AS REMAINING_BODY_QTY,
                   GREATEST(
                       MAX(CAST(COALESCE(dbc.RIB_QTY, 0) AS DECIMAL(12,3))) -
                       COALESCE(MAX(delivered.DELIVERED_RIB_QTY), 0),
                       0
                   ) AS REMAINING_RIB_QTY,
                   GREATEST(
                       MAX(CAST(COALESCE(dbc.NECK_QTY, 0) AS DECIMAL(12,3))) -
                       COALESCE(MAX(delivered.DELIVERED_NECK_QTY), 0),
                       0
                   ) AS REMAINING_NECK_QTY,
                   MAX(dbc.DYMCNO) AS DYMCNO, MAX(dbc.SONO) AS SONO,
                   MAX(dbc.BUYER) AS BUYER, MAX(dbc.STYLE) AS STYLE,
                   MAX(dbc.MCDIA) AS MCDIA, MAX(dbc.CUSTOMER) AS CUSTOMER,
                   MAX(dbc.O_T) AS O_T, MAX(dbc.SL) AS SL,
                   MAX(dbc.FGSM) AS FGSM, MAX(dbc.FDIA) AS FDIA,
                   MAX(dbc.FEEDER_PLAN) AS FEEDER_PLAN, MAX(dbc.LOT_NO) AS LOT_NO,
                   MAX(dbc.YTYPE) AS YTYPE, MAX(dbc.YCOUNT) AS YCOUNT,
                   MAX(dbc.YBRAND) AS YBRAND,
                   MAX(dbc.BATCH_CATEGORY) AS BATCH_CATEGORY,
                   MAX(dbc.SILICON) AS SILICON, MAX(dbc.NONSILICON) AS NONSILICON,
                   MAX(dbc.NWASH) AS NWASH, MAX(dbc.EWASH) AS EWASH,
                   MAX(dbc.ENZYME) AS ENZYME, MAX(dbc.NONENZYME) AS NONENZYME,
                   MAX(dbc.PEACH) AS PEACH, MAX(dbc.BRUSH) AS BRUSH,
                   MAX(dbc.AOP) AS AOP, MAX(dbc.SOFTENER) AS SOFTENER,
                   MAX(dbc.NONSOFTENER) AS NONSOFTENER, MAX(dbc.OTHERS) AS OTHERS
            FROM dyeing_batch_card dbc
            LEFT JOIN (
                SELECT BATCH_LINE_ID,
                       SUM(CAST(" . $deliveredQuantitySql . " AS DECIMAL(12,3))) AS DELIVERED_QTY,
                       SUM(CAST(COALESCE(BODY_QTY, 0) AS DECIMAL(12,3))) AS DELIVERED_BODY_QTY,
                       SUM(CAST(COALESCE(RIB_QTY, 0) AS DECIMAL(12,3))) AS DELIVERED_RIB_QTY,
                       SUM(CAST(COALESCE(NECK_QTY, 0) AS DECIMAL(12,3))) AS DELIVERED_NECK_QTY
                FROM knitting_batch_delivery AS delivery
                WHERE TRIM(delivery.BCARD) = ?
                GROUP BY BATCH_LINE_ID
            ) delivered
                ON delivered.BATCH_LINE_ID = dbc.DBCTID
            WHERE TRIM(dbc.BCARD) = ?
            GROUP BY dbc.DBCTID
            ORDER BY PO_NUMBER, FTYPE, COLOR, BATCH_LINE_ID";

    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Database error: ' . $db->error);
    }
    $stmt->bind_param('ss', $cardNo, $cardNo);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Database error: ' . $error);
    }

    $result = $stmt->get_result();
    $groups = [];
    $totalQty = 0;
    $totalFulfilledQty = 0;
    $totalRemainingQty = 0;
    while ($row = $result->fetch_assoc()) {
        if (!is_numeric($row['BATCH_LINE_ID']) || (int)$row['BATCH_LINE_ID'] < 1 ||
            !is_numeric($row['TARGET_QTY']) || !is_finite((float)$row['TARGET_QTY']) ||
            (float)$row['TARGET_QTY'] <= 0 || trim((string)$row['FTYPE']) === '') {
            $stmt->close();
            throw new RuntimeException('This batch contains an invalid PO / Color / Fabric Type quantity.');
        }
        $row['TARGET_QTY'] = round((float)$row['TARGET_QTY'], 3);
        $row['FULFILLED_QTY'] = round((float)$row['FULFILLED_QTY'], 3);
        $row['REMAINING_QTY'] = round((float)$row['REMAINING_QTY'], 3);
        foreach (['BODY', 'RIB', 'NECK'] as $category) {
            $row['TARGET_' . $category . '_QTY'] = round((float)$row['TARGET_' . $category . '_QTY'], 3);
            $row['FULFILLED_' . $category . '_QTY'] = round((float)$row['FULFILLED_' . $category . '_QTY'], 3);
            $row['REMAINING_' . $category . '_QTY'] = round((float)$row['REMAINING_' . $category . '_QTY'], 3);
        }
        $row['GROUP_ID'] = deliveryGroupId(
            $row['PO_NUMBER'],
            $row['FTYPE'],
            $row['COLOR'],
            $row['BATCH_LINE_ID']
        );
        $totalQty += $row['TARGET_QTY'];
        $totalFulfilledQty += $row['FULFILLED_QTY'];
        $totalRemainingQty += $row['REMAINING_QTY'];
        $groups[] = $row;
    }
    $stmt->close();

    return [
        'groups' => $groups,
        'total_qty' => $totalQty,
        'fulfilled_qty' => $totalFulfilledQty,
        'remaining_qty' => $totalRemainingQty,
        'target_qty' => $totalQty
    ];
}

function deliveryGroupId($poNumber, $fabricType, $color, $batchLineId)
{
    $parts = array_map(function ($value) {
        return strtoupper(trim((string)$value));
    }, [$poNumber, $fabricType, $color, $batchLineId]);
    return hash('sha256', implode("\0", $parts));
}

function findDeliveryGroups($groups, $poNumber, $fabricType, $color)
{
    $matches = [];
    foreach ($groups as $group) {
        if (strcasecmp(trim((string)$group['PO_NUMBER']), trim((string)$poNumber)) === 0 &&
            strcasecmp(trim((string)$group['FTYPE']), trim((string)$fabricType)) === 0 &&
            strcasecmp(trim((string)$group['COLOR']), trim((string)$color)) === 0) {
            $matches[] = $group;
        }
    }
    return $matches;
}

function allocateDeliveryRoll($groups, $poNumber, $fabricType, $color, $rollQty, &$pendingQtyByGroup)
{
    $remainingQty = round((float)$rollQty, 3);
    $allocations = [];
    $updatedPendingQtyByGroup = $pendingQtyByGroup;

    foreach (findDeliveryGroups($groups, $poNumber, $fabricType, $color) as $group) {
        $groupId = (string)$group['GROUP_ID'];
        $pendingQty = isset($updatedPendingQtyByGroup[$groupId])
            ? (float)$updatedPendingQtyByGroup[$groupId]
            : 0;
        $availableQty = max(0, round((float)$group['REMAINING_QTY'] - $pendingQty, 3));
        if ($availableQty <= 0.0005) {
            continue;
        }

        $allocatedQty = min($remainingQty, $availableQty);
        $allocations[] = [
            'group' => $group,
            'qty' => round($allocatedQty, 3)
        ];
        $updatedPendingQtyByGroup[$groupId] = round($pendingQty + $allocatedQty, 3);
        $remainingQty = round($remainingQty - $allocatedQty, 3);
        if ($remainingQty <= 0.0005) {
            $pendingQtyByGroup = $updatedPendingQtyByGroup;
            return $allocations;
        }
    }

    return null;
}

function fetchKnittingRoll($db, $roll, $forUpdate = false)
{
    $sql = 'SELECT KSTID, TRIM(ROLL) AS ROLL, TRIM(PO_NUMBER) AS PO_NUMBER,
                   TRIM(COLOR) AS COLOR, TRIM(FTYPE) AS FTYPE, QTY, SONO, SHIFT,
                   BUYER, STYLE, MCNO, MCDIA, CUSTOMER, YTYPE, YCOUNT, YBRAND,
                   O_T, SL, FGSM, FDIA, FEEDER_PLAN, LOT_NO, TPOINT, CATEGORY
            FROM knitting_store
            WHERE TRIM(ROLL) = ?
            ORDER BY KSTID ASC
            LIMIT 2';
    if ($forUpdate) {
        $sql .= ' FOR UPDATE';
    }
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Could not prepare knitting roll lookup: ' . $db->error);
    }
    $stmt->bind_param('s', $roll);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not look up knitting roll ' . $roll . ': ' . $error);
    }
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    if (count($rows) > 1) {
        throw new DeliveryRequestException('Roll ' . $roll . ' is duplicated in knitting_store. Please correct the roll data.', 409);
    }
    if (!$rows) {
        throw new DeliveryRequestException('Knitting roll ' . $roll . ' was not found.', 404);
    }
    if (!is_numeric($rows[0]['QTY']) || !is_finite((float)$rows[0]['QTY']) || (float)$rows[0]['QTY'] <= 0) {
        throw new DeliveryRequestException('Knitting roll ' . $roll . ' has an invalid quantity.', 422);
    }
    return $rows[0];
}

function fetchDeliveryStatus($db, $cardNo)
{
    $stmt = $db->prepare(
        "SELECT BUDAT, DOP, DID
         FROM knitting_batch_delivery
         WHERE BCARD = ?
         ORDER BY DBDTID ASC"
    );
    if (!$stmt) {
        throw new RuntimeException('Database error: ' . $db->error);
    }
    $stmt->bind_param('s', $cardNo);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Database error: ' . $error);
    }

    $delivery = null;
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        if ($delivery === null) {
            $delivery = $row;
        }
    }
    $stmt->close();

    return ['delivery' => $delivery];
}

$action = isset($_GET['action']) ? trim($_GET['action']) : '';
$input = json_decode(file_get_contents('php://input'), true);
$inTransaction = false;
$hasChallanSequenceLock = false;

try {
    if ($action === 'load_batch') {
        $cardNo = isset($_GET['card_no']) ? trim((string)$_GET['card_no']) : '';
        if ($cardNo === '') {
            respond(['success' => false, 'message' => 'Enter a Batch Card number.'], 400);
        }

        $batch = fetchDeliveryBatchRows($db, $cardNo);
        if (!$batch['groups']) {
            respond(['success' => false, 'message' => 'Batch Card ' . $cardNo . ' was not found.'], 404);
        }

        $deliveryStatus = fetchDeliveryStatus($db, $cardNo);

        respond([
            'success' => true,
            'card_no' => $cardNo,
            'groups' => $batch['groups'],
            'group_count' => count($batch['groups']),
            'total_qty' => round($batch['total_qty'], 3),
            'fulfilled_qty' => round($batch['fulfilled_qty'], 3),
            'remaining_qty' => round($batch['remaining_qty'], 3),
            'target_qty' => round($batch['target_qty'], 3),
            'delivery' => $deliveryStatus['delivery']
        ]);
    }

    if ($action === 'identify_scan') {
        $code = isset($input['code']) && is_scalar($input['code'])
            ? trim((string)$input['code'])
            : '';
        if ($code === '') {
            respond(['success' => false, 'message' => 'Scan a Batch Card or knitting roll.'], 400);
        }
        $rollStmt = $db->prepare('SELECT KSTID FROM knitting_store WHERE TRIM(ROLL) = ? LIMIT 1');
        if (!$rollStmt) {
            throw new RuntimeException('Could not identify scanned code: ' . $db->error);
        }
        $rollStmt->bind_param('s', $code);
        if (!$rollStmt->execute()) {
            $error = $rollStmt->error;
            $rollStmt->close();
            throw new RuntimeException('Could not identify scanned code: ' . $error);
        }
        $isRoll = $rollStmt->get_result()->num_rows > 0;
        $rollStmt->close();
        if ($isRoll) {
            respond(['success' => true, 'kind' => 'roll']);
        }
        $batch = fetchDeliveryBatchRows($db, $code);
        if ($batch['groups']) {
            respond(['success' => true, 'kind' => 'batch']);
        }
        respond(['success' => false, 'message' => 'No Batch Card or knitting roll was found for ' . $code . '.'], 404);
    }

    if ($action === 'load_batch_by_roll') {
        $cardNos = isset($input['card_nos']) && is_array($input['card_nos'])
            ? $input['card_nos']
            : [];
        if (!$cardNos) {
            $cardNo = isset($input['card_no']) && is_scalar($input['card_no'])
                ? trim((string)$input['card_no'])
                : (isset($_GET['card_no']) ? trim((string)$_GET['card_no']) : '');
            if ($cardNo !== '') {
                $cardNos[] = $cardNo;
            }
        }
        $roll = isset($input['roll']) && is_scalar($input['roll'])
            ? trim((string)$input['roll'])
            : (isset($_GET['roll']) ? trim((string)$_GET['roll']) : '');
        if (!$cardNos || $roll === '' || count($cardNos) > 50) {
            respond(['success' => false, 'message' => 'Scan one or more Batch Cards first, then scan a knitting roll.'], 400);
        }
        $uniqueCardNos = [];
        foreach ($cardNos as $requestedCardNo) {
            if (!is_scalar($requestedCardNo) || trim((string)$requestedCardNo) === '') {
                respond(['success' => false, 'message' => 'One of the scanned Batch Card numbers is invalid.'], 400);
            }
            $requestedCardNo = trim((string)$requestedCardNo);
            if (!in_array($requestedCardNo, $uniqueCardNos, true)) {
                $uniqueCardNos[] = $requestedCardNo;
            }
        }
        $rollStmt = $db->prepare(
            'SELECT DBDTID FROM knitting_batch_delivery WHERE TRIM(ROLL) = ? LIMIT 1'
        );
        if (!$rollStmt) {
            throw new RuntimeException('Could not check whether roll ' . $roll . ' was already delivered: ' . $db->error);
        }
        $rollStmt->bind_param('s', $roll);
        if (!$rollStmt->execute()) {
            $error = $rollStmt->error;
            $rollStmt->close();
            throw new RuntimeException('Could not check delivery status for roll ' . $roll . ': ' . $error);
        }
        $alreadyDelivered = $rollStmt->get_result()->num_rows > 0;
        $rollStmt->close();
        if ($alreadyDelivered) {
            respond(['success' => false, 'message' => 'Roll ' . $roll . ' has already been delivered.'], 409);
        }

        $knittingRoll = fetchKnittingRoll($db, $roll);
        $rollQty = (float)formatDeliveryQuantity($knittingRoll['QTY']);
        $candidates = [];
        $overQuantityCandidates = [];
        foreach ($uniqueCardNos as $candidateCardNo) {
            $candidateBatch = fetchDeliveryBatchRows($db, $candidateCardNo);
            if (!$candidateBatch['groups']) {
                continue;
            }
            $matchingGroups = findDeliveryGroups(
                $candidateBatch['groups'],
                $knittingRoll['PO_NUMBER'],
                $knittingRoll['FTYPE'],
                $knittingRoll['COLOR']
            );
            if (!$matchingGroups) {
                continue;
            }

            $remainingQty = array_sum(array_map(function ($group) {
                return (float)$group['REMAINING_QTY'];
            }, $matchingGroups));
            $overQty = $rollQty - $remainingQty;
            if ($overQty > 0.0005) {
                $overQuantityCandidates[] = [
                    'card_no' => $candidateCardNo,
                    'remaining_qty' => $remainingQty,
                    'over_qty' => $overQty
                ];
                continue;
            }

            $rollRow = array_merge($matchingGroups[0], $knittingRoll);
            $rollRow['QTY'] = formatDeliveryQuantity($rollQty);
            $rollRow['card_no'] = $candidateCardNo;
            $candidates[] = [
                'card_no' => $candidateCardNo,
                'roll' => $rollRow,
                'group_ids' => array_column($matchingGroups, 'GROUP_ID')
            ];
        }

        if (!$candidates && $overQuantityCandidates) {
            usort($overQuantityCandidates, function ($left, $right) {
                return $left['over_qty'] <=> $right['over_qty'];
            });
            $overQuantity = $overQuantityCandidates[0];
            respond([
                'success' => false,
                'message' => 'OVER QUANTITY: Roll ' . $roll . ' has ' . formatDeliveryQuantity($rollQty) .
                    ' KG, exceeding the remaining ' . formatDeliveryQuantity($overQuantity['remaining_qty']) .
                    ' KG across its F/T lines in Batch Card ' . $overQuantity['card_no'] . ' by ' .
                    formatDeliveryQuantity($overQuantity['over_qty']) .
                    ' KG for this PO / Fabrics Type / Color. The roll was not added.'
            ], 409);
        }

        if (!$candidates) {
            respond([
                'success' => false,
                'message' => 'Roll ' . $roll . ' does not match any scanned Batch Card by PO Number, Fabrics Type and Color.'
            ], 422);
        }

        respond([
            'success' => true,
            'card_no' => $candidates[0]['card_no'],
            'roll' => $candidates[0]['roll'],
            'group_ids' => $candidates[0]['group_ids'],
            'candidates' => $candidates
        ]);
    }

    if ($action === 'confirm_delivery') {
        $batchesInput = isset($input['batches']) && is_array($input['batches']) ? $input['batches'] : [];
        $toName = isset($input['to_name']) && is_scalar($input['to_name'])
            ? trim((string)$input['to_name'])
            : '';
        $gatePassNo = isset($input['gate_pass_no']) && is_scalar($input['gate_pass_no'])
            ? trim((string)$input['gate_pass_no'])
            : '';
        $vehicleNo = isset($input['vehicle_no']) && is_scalar($input['vehicle_no'])
            ? trim((string)$input['vehicle_no'])
            : '';
        if ($toName === '' || $gatePassNo === '' || $vehicleNo === '') {
            respond([
                'success' => false,
                'message' => 'To, Gate Pass No., and Vehicle No. are required.'
            ], 400);
        }
        if (!$batchesInput || count($batchesInput) > 50 ||
            strlen($toName) > 255 || strlen($gatePassNo) > 100 || strlen($vehicleNo) > 100) {
            respond(['success' => false, 'message' => 'Provide a valid delivery challan and at least one batch.'], 400);
        }

        $seenCards = [];
        $seenRolls = [];
        $remarksByCard = [];
        $rollCount = 0;
        foreach ($batchesInput as $batchIndex => $batchInput) {
            if (!is_array($batchInput)) {
                respond(['success' => false, 'message' => 'Invalid batch data in the delivery challan.'], 400);
            }
            $cardNo = isset($batchInput['card_no']) && is_scalar($batchInput['card_no'])
                ? trim((string)$batchInput['card_no'])
                : '';
            $rolls = isset($batchInput['rolls']) && is_array($batchInput['rolls']) ? $batchInput['rolls'] : [];
            $loadedRollQty = isset($batchInput['total_qty']) && is_numeric($batchInput['total_qty'])
                ? (float)$batchInput['total_qty']
                : -1;
            if ($cardNo === '' || isset($seenCards[$cardNo]) || !$rolls ||
                !is_finite($loadedRollQty) || $loadedRollQty <= 0) {
                respond(['success' => false, 'message' => 'A batch is missing its card number, rolls, or quantity.'], 400);
            }
            $batchRemark = isset($batchInput['remarks']) && is_scalar($batchInput['remarks'])
                ? trim((string)$batchInput['remarks'])
                : '';
            if (strlen($batchRemark) > 255) {
                respond(['success' => false, 'message' => 'A batch remark must be 255 characters or fewer.'], 400);
            }
            if (count($rolls) > 500 || $rollCount + count($rolls) > 500) {
                respond(['success' => false, 'message' => 'This challan has too many rolls to deliver in one request.'], 400);
            }
            $seenCards[$cardNo] = true;
            $remarksByCard[$cardNo] = $batchRemark;
            foreach ($rolls as $roll) {
                $roll = is_scalar($roll) ? trim((string)$roll) : '';
                if ($roll === '' || isset($seenRolls[$roll])) {
                    respond(['success' => false, 'message' => 'A roll is missing or appears more than once in this challan.'], 400);
                }
                $seenRolls[$roll] = true;
                $rollCount++;
            }
            $batchesInput[$batchIndex]['validated_total_qty'] = $loadedRollQty;
        }
        $lockResult = $db->query("SELECT GET_LOCK('fabline_knitting_challan_sequence', 10) AS acquired");
        if (!$lockResult) {
            throw new RuntimeException('Could not reserve the next challan number: ' . $db->error);
        }
        $lockRow = $lockResult->fetch_assoc();
        $lockResult->free();
        if (!$lockRow || (int)$lockRow['acquired'] !== 1) {
            throw new DeliveryRequestException('Could not reserve a challan number. Please try again.', 503);
        }
        $hasChallanSequenceLock = true;

        $sequenceResult = $db->query(
            "SELECT MAX(CAST(SUBSTRING(KCHALLAN, 2) AS UNSIGNED)) AS last_number
             FROM knitting_batch_delivery
             WHERE KCHALLAN REGEXP '^C[0-9]+$'"
        );
        if (!$sequenceResult) {
            throw new RuntimeException('Could not read the last challan number: ' . $db->error);
        }
        $sequenceRow = $sequenceResult->fetch_assoc();
        $sequenceResult->free();
        $nextChallanNumber = (int)($sequenceRow['last_number'] ?? 0) + 1;
        $kChallan = 'C' . str_pad((string)$nextChallanNumber, 9, '0', STR_PAD_LEFT);

        $db->begin_transaction();
        $inTransaction = true;
        $validatedBatches = [];
        $totalQty = 0;
        foreach ($batchesInput as $batchInput) {
            $cardNo = trim((string)$batchInput['card_no']);
            $scannedRolls = array_map(function ($roll) {
                return trim((string)$roll);
            }, $batchInput['rolls']);
            $loadedRollQty = (float)$batchInput['validated_total_qty'];

            $lockBatch = $db->prepare('SELECT DBCTID FROM dyeing_batch_card WHERE TRIM(BCARD) = ? FOR UPDATE');
            if (!$lockBatch) {
                throw new RuntimeException('Could not lock Batch Card ' . $cardNo . ': ' . $db->error);
            }
            $lockBatch->bind_param('s', $cardNo);
            if (!$lockBatch->execute()) {
                $error = $lockBatch->error;
                $lockBatch->close();
                throw new RuntimeException('Could not lock Batch Card ' . $cardNo . ': ' . $error);
            }
            $lockedBatchRows = $lockBatch->get_result();
            $batchExists = $lockedBatchRows->num_rows > 0;
            $lockBatch->close();

            $batch = fetchDeliveryBatchRows($db, $cardNo);
            if (!$batchExists || !$batch['groups']) {
                throw new DeliveryRequestException('Batch Card ' . $cardNo . ' was not found.', 404);
            }

            $existingDelivery = $db->prepare(
                'SELECT DBDTID FROM knitting_batch_delivery WHERE TRIM(ROLL) = ? LIMIT 1 FOR UPDATE'
            );
            if (!$existingDelivery) {
                throw new RuntimeException('Could not prepare delivered-roll validation: ' . $db->error);
            }
            $rowsByRoll = [];
            $pendingQtyByGroup = [];
            $batchQty = 0.0;
            foreach ($scannedRolls as $roll) {
                $alreadyDeliveredStmt = $existingDelivery;
                $alreadyDeliveredStmt->bind_param('s', $roll);
                if (!$alreadyDeliveredStmt->execute()) {
                    $error = $alreadyDeliveredStmt->error;
                    $alreadyDeliveredStmt->close();
                    throw new RuntimeException('Could not validate roll ' . $roll . ': ' . $error);
                }
                $alreadyDelivered = $alreadyDeliveredStmt->get_result()->num_rows > 0;
                if ($alreadyDelivered) {
                    $alreadyDeliveredStmt->close();
                    throw new DeliveryRequestException('Roll ' . $roll . ' has already been delivered.', 409);
                }

                $knittingRoll = fetchKnittingRoll($db, $roll, true);
                $matchingGroups = findDeliveryGroups(
                    $batch['groups'],
                    $knittingRoll['PO_NUMBER'],
                    $knittingRoll['FTYPE'],
                    $knittingRoll['COLOR']
                );
                if (!$matchingGroups) {
                    $existingDelivery->close();
                    throw new DeliveryRequestException(
                        'Roll ' . $roll . ' does not match Batch Card ' . $cardNo .
                            ' by PO Number, Fabrics Type and Color.',
                        422
                    );
                }
                $rollQty = (float)formatDeliveryQuantity($knittingRoll['QTY']);
                $allocations = allocateDeliveryRoll(
                    $batch['groups'],
                    $knittingRoll['PO_NUMBER'],
                    $knittingRoll['FTYPE'],
                    $knittingRoll['COLOR'],
                    $rollQty,
                    $pendingQtyByGroup
                );
                if ($allocations === null) {
                    $existingDelivery->close();
                    $availableQty = 0;
                    foreach ($matchingGroups as $matchingGroup) {
                        $matchingGroupId = (string)$matchingGroup['GROUP_ID'];
                        $availableQty += max(
                            0,
                            (float)$matchingGroup['REMAINING_QTY'] -
                                (float)($pendingQtyByGroup[$matchingGroupId] ?? 0)
                        );
                    }
                    throw new DeliveryRequestException(
                        'Roll ' . $roll . ' has ' . formatDeliveryQuantity($rollQty) .
                            ' KG, exceeding the remaining ' . formatDeliveryQuantity($availableQty) .
                            ' KG across its F/T lines for this PO / Fabrics Type / Color.',
                        409
                    );
                }

                $rowsByRoll[$roll] = [];
                foreach ($allocations as $allocation) {
                    $row = array_merge($allocation['group'], $knittingRoll);
                    $row['GROUP_ID'] = $allocation['group']['GROUP_ID'];
                    $row['BATCH_LINE_ID'] = $allocation['group']['BATCH_LINE_ID'];
                    $row['FT'] = $allocation['group']['FT'];
                    $row['QTY'] = formatDeliveryQuantity($allocation['qty']);
                    $rowsByRoll[$roll][] = $row;
                }
                $batchQty += $rollQty;
            }
            $existingDelivery->close();
            if (abs($loadedRollQty - $batchQty) > 0.0005) {
                throw new DeliveryRequestException(
                    'Batch ' . $cardNo . ' scanned roll quantity changed. Reload the batch and try again.',
                    409
                );
            }
            if (count($validatedBatches) < count($batchesInput) - 1) {
                foreach ($batch['groups'] as $group) {
                    $groupId = (string)$group['GROUP_ID'];
                    $fulfilledQty = (float)($pendingQtyByGroup[$groupId] ?? 0);
                    if ($fulfilledQty + 0.0005 < (float)$group['REMAINING_QTY']) {
                        throw new DeliveryRequestException(
                            'Batch Card ' . $cardNo .
                                ' must be fully fulfilled before the next batch can be delivered.',
                            409
                        );
                    }
                }
            }
            $totalQty += $batchQty;
            $validatedBatches[] = [
                'card_no' => $cardNo,
                'rolls' => $scannedRolls,
                'rows_by_roll' => $rowsByRoll,
                'remarks' => $remarksByCard[$cardNo]
            ];
        }

        $dop = trim((string)($_SESSION['user_name'] ?? ''));
        if ($dop === '') {
            $dop = trim((string)($_SESSION['operator_name'] ?? ''));
        }
        if ($dop === '') {
            $dop = (string)$_SESSION['username'];
        }
        $did = (string)$_SESSION['username'];
        $deliveryDate = date('Y-m-d');
        $stmt = $db->prepare(
            "INSERT INTO knitting_batch_delivery
             (BUDAT, KCHALLAN, TO_NAME, BCARD, BATCH_LINE_ID, ROLL, PO_NUMBER, QTY,
              BODY_QTY, RIB_QTY, NECK_QTY, SONO,
              BUYER, STYLE, COLOR, DYMCNO, MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA,
              FEEDER_PLAN, LOT_NO, YTYPE, YCOUNT, YBRAND, CATEGORY, FT, GATE_PASS_NO, VEHICLE_NO,
              SILICON, NONSILICON, NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH, AOP,
              SOFTENER, NONSOFTENER, OTHERS, SHEARING, SINGEING, HEAT_SET,
              BATCH_CATEGORY, DELIVERY_REMARKS, DOP, DID)
             VALUES (" . implode(', ', array_fill(0, 51, '?')) . ")"
        );
        if (!$stmt) {
            throw new RuntimeException('Database error: ' . $db->error);
        }
        foreach ($validatedBatches as $validatedBatch) {
            foreach ($validatedBatch['rolls'] as $roll) {
                foreach ($validatedBatch['rows_by_roll'][$roll] as $row) {
                    $processValues = [];
                    foreach (dyeingProcessFieldNames() as $processField) {
                        $processValues[$processField] = isset($row[$processField]) ? $row[$processField] : '';
                    }
                    $allocationQuantity = formatDeliveryQuantity($row['QTY']);
                    $categoryQuantities = dyeingCategoryQuantityValues($row['FT'], $allocationQuantity);
                    $quantity = formatDeliveryQuantity(dyeingProcessQuantity(array_merge(
                        ['FT' => $row['FT']],
                        $categoryQuantities
                    )));
                    $deliveryValues = [
                    $deliveryDate,
                    $kChallan,
                    $toName,
                    $validatedBatch['card_no'],
                    $row['BATCH_LINE_ID'],
                    $row['ROLL'],
                    $row['PO_NUMBER'],
                    $quantity,
                    $categoryQuantities['BODY_QTY'],
                    $categoryQuantities['RIB_QTY'],
                    $categoryQuantities['NECK_QTY'],
                    $row['SONO'],
                    $row['BUYER'],
                    $row['STYLE'],
                    $row['COLOR'],
                    $row['DYMCNO'],
                    $row['MCDIA'],
                    $row['CUSTOMER'],
                    $row['O_T'],
                    $row['SL'],
                    $row['FTYPE'],
                    $row['FGSM'],
                    $row['FDIA'],
                    $row['FEEDER_PLAN'],
                    $row['LOT_NO'],
                    $row['YTYPE'],
                    $row['YCOUNT'],
                    $row['YBRAND'],
                    $row['CATEGORY'],
                    $row['FT'],
                    $gatePassNo,
                    $vehicleNo,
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
                    $row['BATCH_CATEGORY'],
                    $validatedBatch['remarks'],
                    $dop,
                    $did
                    ];
                    $bindValues = [str_repeat('s', count($deliveryValues))];
                    foreach ($deliveryValues as &$deliveryValue) {
                        $bindValues[] = &$deliveryValue;
                    }
                    $bound = call_user_func_array([$stmt, 'bind_param'], $bindValues);
                    unset($deliveryValue, $bindValues);
                    if (!$bound) {
                        throw new RuntimeException('Could not bind delivery values: ' . $stmt->error);
                    }
                    if (!$stmt->execute()) {
                        $error = $stmt->error;
                        $stmt->close();
                        throw new RuntimeException('Could not save delivery for roll ' . $roll . ': ' . $error);
                    }
                }
            }
        }
        $stmt->close();
        if (!$db->commit()) {
            throw new RuntimeException('Could not commit the delivery confirmation: ' . $db->error);
        }
        $inTransaction = false;
        if (!$db->query("SELECT RELEASE_LOCK('fabline_knitting_challan_sequence')")) {
            error_log('Could not release the Knitting challan sequence lock: ' . $db->error);
        } else {
            $hasChallanSequenceLock = false;
        }

        respond([
            'success' => true,
            'message' => $kChallan . ' delivery confirmed.',
            'challan_no' => $kChallan,
            'kchallan' => $kChallan,
            'delivery_date' => $deliveryDate,
            'to_name' => $toName,
            'gate_pass_no' => $gatePassNo,
            'vehicle_no' => $vehicleNo,
            'dop' => $dop,
            'roll_count' => $rollCount,
            'batch_count' => count($validatedBatches),
            'total_qty' => round($totalQty, 3)
        ]);
    }

    respond(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (DeliveryRequestException $error) {
    if ($inTransaction) {
        $db->rollback();
    }
    if ($hasChallanSequenceLock) {
        $db->query("SELECT RELEASE_LOCK('fabline_knitting_challan_sequence')");
    }
    respond(['success' => false, 'message' => $error->getMessage()], $error->statusCode);
} catch (Throwable $error) {
    if ($inTransaction) {
        $db->rollback();
    }
    if ($hasChallanSequenceLock) {
        $db->query("SELECT RELEASE_LOCK('fabline_knitting_challan_sequence')");
    }
    respond(['success' => false, 'message' => $error->getMessage()], 500);
}
