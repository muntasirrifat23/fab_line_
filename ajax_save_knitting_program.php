<?php
date_default_timezone_set('Asia/Dhaka');

error_reporting(E_ALL);
ini_set('display_errors', 1);

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$response = ['success' => false, 'message' => 'Failed to save program.'];

$hostname = 'localhost';
$username = 'root';
$password = 'pgadmin';
$databaseName = 'fablinedb';

$db = mysqli_connect($hostname, $username, $password, $databaseName);

if (!$db) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed: ' . mysqli_connect_error()]);
    exit();
}

mysqli_set_charset($db, 'utf8mb4');

$loginId = trim((string) ($_SESSION['username'] ?? ''));
$userType = strtolower(trim((string) ($_SESSION['user_type'] ?? '')));
if ($loginId === '') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required.']);
    mysqli_close($db);
    exit();
}

if ($userType === 'knitting_operator_user') {
    $identitySql = 'SELECT USER_OPERATOR_ID AS UID, USER_OPERATOR_NAME AS UNAME
                    FROM knitting_operator_users
                    WHERE USER_OPERATOR_ID = ?
                    LIMIT 1';
} elseif ($userType === 'user') {
    $identitySql = 'SELECT USER_ID AS UID, USER_NAME AS UNAME
                    FROM users
                    WHERE USER_ID = ?
                    LIMIT 1';
} else {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'This account type cannot create a knitting program.']);
    mysqli_close($db);
    exit();
}

$identityStmt = mysqli_prepare($db, $identitySql);
if (!$identityStmt) {
    error_log('Unable to prepare knitting program identity lookup: ' . mysqli_error($db));
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to verify the logged-in user.']);
    mysqli_close($db);
    exit();
}

if (!mysqli_stmt_bind_param($identityStmt, 's', $loginId) || !mysqli_stmt_execute($identityStmt)) {
    error_log('Unable to execute knitting program identity lookup: ' . mysqli_stmt_error($identityStmt));
    mysqli_stmt_close($identityStmt);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to verify the logged-in user.']);
    mysqli_close($db);
    exit();
}

$identityResult = mysqli_stmt_get_result($identityStmt);
if (!$identityResult) {
    error_log('Unable to read knitting program identity: ' . mysqli_stmt_error($identityStmt));
    mysqli_stmt_close($identityStmt);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to verify the logged-in user.']);
    mysqli_close($db);
    exit();
}

$identity = mysqli_fetch_assoc($identityResult);
mysqli_stmt_close($identityStmt);
if (!$identity) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'The logged-in account could not be found. Please sign in again.']);
    mysqli_close($db);
    exit();
}

$uid = trim((string) $identity['UID']);
$uname = trim((string) $identity['UNAME']);
if ($uname === '') {
    $uname = $uid;
}

// Keep UID available for old and imported knitting_program schemas.
$uidColumnResult = mysqli_query($db, "SHOW COLUMNS FROM knitting_program LIKE 'UID'");
if (!$uidColumnResult) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to inspect knitting_program UID column: ' . mysqli_error($db)]);
    mysqli_close($db);
    exit();
}
$uidColumn = mysqli_fetch_assoc($uidColumnResult);
mysqli_free_result($uidColumnResult);
if (!$uidColumn && !mysqli_query($db, 'ALTER TABLE knitting_program ADD COLUMN UID VARCHAR(100) DEFAULT NULL AFTER UNAME')) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to add UID to knitting_program: ' . mysqli_error($db)]);
    mysqli_close($db);
    exit();
}

try {
    require_once __DIR__ . '/quantity_precision.php';
    ensureThreeDecimalQuantity($db, 'knitting_program');
} catch (RuntimeException $error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    mysqli_close($db);
    exit();
}

// Decode JSON request body if needed
$rawInput = file_get_contents('php://input');
if ($rawInput !== false && strlen(trim($rawInput)) > 0) {
    $contentType = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
    if (stripos($contentType, 'application/json') !== false || empty($_POST)) {
        $decoded = json_decode($rawInput, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            $_POST = $decoded;
        }
    }
}

// If mcno_qty is sent as a JSON string in a form payload, decode it
if (isset($_POST['mcno_qty']) && is_string($_POST['mcno_qty'])) {
    $decodedMcnoQty = json_decode($_POST['mcno_qty'], true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decodedMcnoQty)) {
        $_POST['mcno_qty'] = $decodedMcnoQty;
    }
}

function uppercaseProgramValues($value)
{
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            $value[$key] = $key === 'yarn_count' && is_string($item)
                ? trim($item)
                : uppercaseProgramValues($item);
        }
        return $value;
    }

    return is_string($value) ? strtoupper($value) : $value;
}

function ensureProgramNoColumnSupportsCategoryCode($db)
{
    $columnResult = mysqli_query($db, "SHOW COLUMNS FROM knitting_program LIKE 'PROGRAM_NO'");
    if (!$columnResult) {
        throw new RuntimeException('Unable to inspect PROGRAM_NO column: ' . mysqli_error($db));
    }

    $column = mysqli_fetch_assoc($columnResult);
    mysqli_free_result($columnResult);
    if (!$column) {
        throw new RuntimeException('PROGRAM_NO column was not found.');
    }

    $columnType = strtolower((string)$column['Type']);
    $isLongEnoughVarchar = preg_match('/^varchar\((\d+)\)$/', $columnType, $lengthMatch)
        && (int)$lengthMatch[1] >= 16;
    if (!$isLongEnoughVarchar) {
        if (!mysqli_query($db, "ALTER TABLE knitting_program MODIFY COLUMN PROGRAM_NO VARCHAR(20) NOT NULL")) {
            throw new RuntimeException('Unable to update PROGRAM_NO column: ' . mysqli_error($db));
        }
    }
}

$submittedCategory = isset($_POST['category']) && is_string($_POST['category'])
    ? trim($_POST['category'])
    : '';
$_POST = uppercaseProgramValues($_POST);

// Get POST data
$categoryOptions = [
    'In House (Sample)',
    'In House (Bulk)',
    'Knitting (Service)',
    'Knitting (Outside)'
];
$category = $submittedCategory;
$booking = isset($_POST['booking']) ? trim($_POST['booking']) : '';
$sono = isset($_POST['sono']) ? trim($_POST['sono']) : null;
$style = isset($_POST['style']) ? trim($_POST['style']) : null;
$buyer = isset($_POST['buyer']) ? trim($_POST['buyer']) : null;
$customer = isset($_POST['customer']) ? trim($_POST['customer']) : null;
$knitDescription = isset($_POST['knit_m_description']) ? trim($_POST['knit_m_description']) : null;
$yarnType = isset($_POST['yarn_type']) ? trim($_POST['yarn_type']) : null;
$yarnCount = isset($_POST['yarn_count']) ? trim($_POST['yarn_count']) : null;
$fabricsType = isset($_POST['fabrics_type']) ? trim($_POST['fabrics_type']) : null;
$mcDia = isset($_POST['mc_dia']) ? trim($_POST['mc_dia']) : null;
$finishGsm = isset($_POST['finish_gsm']) ? trim($_POST['finish_gsm']) : null;
$finishDia = isset($_POST['finish_dia']) ? trim($_POST['finish_dia']) : null;
$openTube = isset($_POST['open_tube']) ? trim($_POST['open_tube']) : null;
$lotNo = isset($_POST['lot_no']) ? trim($_POST['lot_no']) : null;
$yarnBrand = null;
$knitMaterialCode = isset($_POST['knit_material_code']) ? trim($_POST['knit_material_code']) : null;
$color = isset($_POST['color']) ? trim($_POST['color']) : null;
$slVdq = isset($_POST['sl_vdq']) ? trim($_POST['sl_vdq']) : null;
$feederPlan = isset($_POST['feeder_plan']) ? trim($_POST['feeder_plan']) : null;
$remarks = isset($_POST['remarks']) ? trim($_POST['remarks']) : '';
if ($remarks === '') {
    $remarks = null;
}
$mcnoQtyData = isset($_POST['mcno_qty']) ? $_POST['mcno_qty'] : [];

// Auto-detect SHIFT based on Bangladesh time
date_default_timezone_set('Asia/Dhaka');

$bdHour = (int)date('G');
if ($bdHour >= 6 && $bdHour < 14) {
    $shift = 'A';
} elseif ($bdHour >= 14 && $bdHour < 22) {
    $shift = 'B';
} else {
    $shift = 'C';
}

// Validate required fields
if ($booking === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Booking number is required.']);
    mysqli_close($db);
    exit();
}

if (!in_array($category, $categoryOptions, true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'A valid category is required.']);
    mysqli_close($db);
    exit();
}
$isServiceCategory = $category === 'Knitting (Service)';
$isMaterialQuantityCategory = $category === 'In House (Sample)';

$categoryCodeMap = [
    'In House (Bulk)' => 'IB',
    'In House (Sample)' => 'IS',
    'Knitting (Service)' => 'KS',
    'Knitting (Outside)' => 'KO'
];
$categoryCode = $categoryCodeMap[$category];

if (!is_array($mcnoQtyData) || empty($mcnoQtyData)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'At least one quantity row is required.']);
    mysqli_close($db);
    exit();
}

$requestedQtyByDescriptionColor = [];
foreach ($mcnoQtyData as $row) {
    if (!is_array($row)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid color quantity row.']);
        mysqli_close($db);
        exit();
    }
    $rowDescription = isset($row['material_description'])
        ? trim((string)$row['material_description'])
        : trim((string)$knitDescription);
    $rowDescriptionKey = strtoupper($rowDescription);
    $rowColor = isset($row['color']) ? strtoupper(trim((string)$row['color'])) : '';
    $qty = isset($row['qty']) && is_numeric($row['qty']) ? (float)$row['qty'] : 0;
    if (!$isServiceCategory && $rowDescription === '' ||
        $rowColor === '' || !is_finite($qty) || $qty <= 0) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => $isServiceCategory
                ? 'Each quantity row needs a color and valid positive QTY.'
                : 'Each quantity row needs a Material Description, color and valid positive QTY.'
        ]);
        mysqli_close($db);
        exit();
    }
    if ($isServiceCategory) {
        $rowDescription = 'Knitting (Service)';
        $rowDescriptionKey = '__SERVICE_COLOR__';
    }
    if (!isset($requestedQtyByDescriptionColor[$rowDescriptionKey])) {
        $requestedQtyByDescriptionColor[$rowDescriptionKey] = [
            'description' => $rowDescription,
            'total_qty' => 0,
            'colors' => []
        ];
    }
    $requestedQtyByDescriptionColor[$rowDescriptionKey]['total_qty'] += $qty;
    $requestedQtyByDescriptionColor[$rowDescriptionKey]['colors'][$rowColor] =
        ($requestedQtyByDescriptionColor[$rowDescriptionKey]['colors'][$rowColor] ?? 0) + $qty;
}

try {
    ensureProgramNoColumnSupportsCategoryCode($db);
} catch (RuntimeException $error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $error->getMessage()]);
    mysqli_close($db);
    exit();
}

// Start transaction
if (!mysqli_begin_transaction($db)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to start database transaction.']);
    mysqli_close($db);
    exit();
}

$programYear = date('y');
$programPrefix = $programYear . '-' . $categoryCode . '-';
$legacyProgramPrefix = $programYear . $categoryCode;
$lockName = 'fabline_knitting_program_' . $programPrefix;
$lockStmt = mysqli_prepare($db, "SELECT GET_LOCK(?, 10) AS lock_acquired");
if (!$lockStmt ||
    !mysqli_stmt_bind_param($lockStmt, 's', $lockName) ||
    !mysqli_stmt_execute($lockStmt)) {
    $error = $lockStmt ? mysqli_stmt_error($lockStmt) : mysqli_error($db);
    if ($lockStmt) mysqli_stmt_close($lockStmt);
    mysqli_rollback($db);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to lock PROGRAM_NO sequence: ' . $error]);
    mysqli_close($db);
    exit();
}
$lockResult = mysqli_stmt_get_result($lockStmt);
$lockRow = $lockResult ? mysqli_fetch_assoc($lockResult) : null;
if ($lockResult) mysqli_free_result($lockResult);
mysqli_stmt_close($lockStmt);
if (!$lockRow || (int)$lockRow['lock_acquired'] !== 1) {
    mysqli_rollback($db);
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Could not obtain PROGRAM_NO sequence lock. Please try again.']);
    mysqli_close($db);
    exit();
}

$sequenceStmt = mysqli_prepare(
    $db,
    "SELECT COALESCE(MAX(
                CASE
                    WHEN LEFT(PROGRAM_NO, 6) = ?
                     AND PROGRAM_NO REGEXP '^[0-9]{2}-[A-Z]{2}-[0-9]{10}$'
                    THEN CAST(SUBSTRING(PROGRAM_NO, 7, 10) AS UNSIGNED)
                    WHEN LEFT(PROGRAM_NO, 4) = ?
                     AND PROGRAM_NO REGEXP '^[0-9]{2}[A-Z]{2}[0-9]{6}$'
                    THEN CAST(SUBSTRING(PROGRAM_NO, 5, 6) AS UNSIGNED)
                    ELSE 0
                END
            ), 0) AS max_sequence
     FROM knitting_program
     WHERE LEFT(PROGRAM_NO, 6) = ? OR LEFT(PROGRAM_NO, 4) = ?"
);
if (!$sequenceStmt ||
    !mysqli_stmt_bind_param($sequenceStmt, 'ssss', $programPrefix, $legacyProgramPrefix, $programPrefix, $legacyProgramPrefix) ||
    !mysqli_stmt_execute($sequenceStmt)) {
    $error = $sequenceStmt ? mysqli_stmt_error($sequenceStmt) : mysqli_error($db);
    if ($sequenceStmt) mysqli_stmt_close($sequenceStmt);
    mysqli_rollback($db);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to determine PROGRAM_NO: ' . $error]);
    mysqli_close($db);
    exit();
}
$sequenceResult = mysqli_stmt_get_result($sequenceStmt);
$sequenceRow = $sequenceResult ? mysqli_fetch_assoc($sequenceResult) : null;
if ($sequenceResult) mysqli_free_result($sequenceResult);
mysqli_stmt_close($sequenceStmt);

$nextSequence = (int)($sequenceRow['max_sequence'] ?? 0) + 1;
if ($nextSequence > 9999999999) {
    mysqli_rollback($db);
    http_response_code(409);
    echo json_encode(['success' => false, 'message' => 'PROGRAM_NO sequence has reached its maximum for ' . $programPrefix . '.']);
    mysqli_close($db);
    exit();
}
$programNo = $programPrefix . str_pad((string)$nextSequence, 10, '0', STR_PAD_LEFT);

$targetSql = $isServiceCategory
    ? "SELECT COALESCE(SUM(GREATEST(
                source.TARGET_QTY - COALESCE(allocated.ALLOCATED_QTY, 0),
                0
            )), 0) AS TARGET_QTY
       FROM (
           SELECT UPPER(TRIM(COALESCE(COLOR, ''))) AS COLOR_KEY,
                  UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, ''))) AS DESCRIPTION_KEY,
                  SUM(CAST(REPLACE(TRIM(COALESCE(QTY, '0')), ',', '') AS DECIMAL(20, 3))) AS TARGET_QTY
           FROM knitting_input
           WHERE PO_NUMBER = ?
           GROUP BY UPPER(TRIM(COALESCE(COLOR, ''))),
                    UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, '')))
       ) AS source
       LEFT JOIN (
           SELECT UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, ''))) AS DESCRIPTION_KEY,
                  SUM(CAST(REPLACE(TRIM(COALESCE(QTY, '0')), ',', '') AS DECIMAL(20, 3))) AS ALLOCATED_QTY
           FROM knitting_program
           WHERE PO_NUMBER = ?
           GROUP BY UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, '')))
       ) AS allocated
         ON allocated.DESCRIPTION_KEY = source.DESCRIPTION_KEY
       WHERE source.COLOR_KEY = UPPER(TRIM(?))"
    : "SELECT COALESCE(SUM(CAST(REPLACE(TRIM(COALESCE(QTY, '0')), ',', '') AS DECIMAL(20, 3))), 0) AS TARGET_QTY
     FROM knitting_input
     WHERE PO_NUMBER = ?
       AND UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, ''))) = UPPER(TRIM(?))
       AND (? = '' OR UPPER(TRIM(COALESCE(COLOR, ''))) = ?)";
$allocatedSql = $isServiceCategory
    ? "SELECT 0 AS ALLOCATED_QTY"
    : "SELECT COALESCE(SUM(CAST(REPLACE(TRIM(COALESCE(QTY, '0')), ',', '') AS DECIMAL(20, 3))), 0) AS ALLOCATED_QTY
     FROM knitting_program
     WHERE PO_NUMBER = ?
       AND UPPER(TRIM(COALESCE(KNIT_M_DESCRIPTION, ''))) = UPPER(TRIM(?))
       AND (? = '' OR UPPER(TRIM(COALESCE(COLOR, ''))) = ?)";
$targetStmt = mysqli_prepare($db, $targetSql);
$allocatedStmt = mysqli_prepare($db, $allocatedSql);
if (!$targetStmt || !$allocatedStmt) {
    $error = mysqli_error($db);
    if ($targetStmt) mysqli_stmt_close($targetStmt);
    if ($allocatedStmt) mysqli_stmt_close($allocatedStmt);
    mysqli_rollback($db);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not validate knitting quantities: ' . $error]);
    mysqli_close($db);
    exit();
}

foreach ($requestedQtyByDescriptionColor as $descriptionData) {
    $rowDescription = $descriptionData['description'];
    if ($isServiceCategory) {
        $allocationChecks = [];
        foreach ($descriptionData['colors'] as $rowColor => $requestedQty) {
            $allocationChecks[] = [
                'color' => $rowColor,
                'qty' => (float)$requestedQty
            ];
        }
    } elseif ($isMaterialQuantityCategory) {
        $allocationChecks = [[
            'color' => '',
            'qty' => (float)$descriptionData['total_qty']
        ]];
    } else {
        $allocationChecks = [];
        foreach ($descriptionData['colors'] as $rowColor => $requestedQty) {
            $allocationChecks[] = [
                'color' => $rowColor,
                'qty' => (float)$requestedQty
            ];
        }
    }

    foreach ($allocationChecks as $allocationCheck) {
        $rowColor = $allocationCheck['color'];
        $requestedQty = $allocationCheck['qty'];
        $targetBound = $isServiceCategory
            ? mysqli_stmt_bind_param($targetStmt, 'sss', $booking, $booking, $rowColor)
            : mysqli_stmt_bind_param($targetStmt, 'ssss', $booking, $rowDescription, $rowColor, $rowColor);
        if (!$targetBound ||
            !mysqli_stmt_execute($targetStmt)) {
            $error = mysqli_stmt_error($targetStmt);
            mysqli_stmt_close($targetStmt);
            mysqli_stmt_close($allocatedStmt);
            mysqli_rollback($db);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Could not check the target for ' . $rowDescription . ': ' . $error]);
            mysqli_close($db);
            exit();
        }
        $targetResult = mysqli_stmt_get_result($targetStmt);
        $targetRow = $targetResult ? mysqli_fetch_assoc($targetResult) : null;
        if ($targetResult) mysqli_free_result($targetResult);

        $allocatedBound = $isServiceCategory
            ? true
            : mysqli_stmt_bind_param($allocatedStmt, 'ssss', $booking, $rowDescription, $rowColor, $rowColor);
        if (!$allocatedBound ||
            !mysqli_stmt_execute($allocatedStmt)) {
            $error = mysqli_stmt_error($allocatedStmt);
            mysqli_stmt_close($targetStmt);
            mysqli_stmt_close($allocatedStmt);
            mysqli_rollback($db);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Could not check existing allocation for ' . $rowDescription . ': ' . $error]);
            mysqli_close($db);
            exit();
        }
        $allocatedResult = mysqli_stmt_get_result($allocatedStmt);
        $allocatedRow = $allocatedResult ? mysqli_fetch_assoc($allocatedResult) : null;
        if ($allocatedResult) mysqli_free_result($allocatedResult);

        $availableQty = (float)($targetRow['TARGET_QTY'] ?? 0) - (float)($allocatedRow['ALLOCATED_QTY'] ?? 0);
        if ($requestedQty - $availableQty > 0.000001) {
            mysqli_stmt_close($targetStmt);
            mysqli_stmt_close($allocatedStmt);
            mysqli_rollback($db);
            http_response_code(409);
            $quantityScope = $isMaterialQuantityCategory
                ? 'remaining material quantity of '
                : 'remaining color-wise target of ';
            echo json_encode([
                'success' => false,
                'message' => 'QTY for ' .
                    ($isServiceCategory ? 'color ' . $rowColor :
                        $rowDescription . ($isMaterialQuantityCategory ? '' : ' / ' . $rowColor)) .
                    ' exceeds its ' . $quantityScope . number_format(max(0, $availableQty), 3) . '.'
            ]);
            mysqli_close($db);
            exit();
        }
    }
}
mysqli_stmt_close($targetStmt);
mysqli_stmt_close($allocatedStmt);

// Prepare insert statement
$insertSql = "INSERT INTO knitting_program (
    PROGRAM_NO,
    PO_NUMBER,
    SONO,
    STYLE,
    BUYER,
    COLOR,
    QTY,
    FGSM,
    FDIA,
    O_T,
    FTYPE,
    YTYPE,
    CUSTOMER,
    YCOUNT,
    SL,
    MCDIA,
    FEEDER_PLAN,
    LOT,
    YBRAND,
    SHIFT,
    KNIT_MATERIAL_CODE,
    KNIT_M_DESCRIPTION,
    REMARKS,
    UNAME,
    UID,
    `CATEGORY`
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

$stmt = mysqli_prepare($db, $insertSql);

if (!$stmt) {
    mysqli_rollback($db);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Prepare failed: ' . mysqli_error($db)]);
    mysqli_close($db);
    exit();
}

$serviceMaterialStmt = null;
if ($isServiceCategory) {
    $serviceMaterialStmt = mysqli_prepare(
        $db,
        "SELECT KNIT_MATERIAL_CODE, KNIT_M_DESCRIPTION
         FROM knitting_input
         WHERE PO_NUMBER = ?
           AND UPPER(TRIM(COALESCE(COLOR, ''))) = UPPER(TRIM(?))
           AND TRIM(COALESCE(KNIT_M_DESCRIPTION, '')) <> ''
         ORDER BY KITID ASC
         LIMIT 1"
    );
    if (!$serviceMaterialStmt) {
        mysqli_rollback($db);
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not select a Material Description for Knitting (Service): ' . mysqli_error($db)]);
        mysqli_stmt_close($stmt);
        mysqli_close($db);
        exit();
    }
}

$insertedCount = 0;
$insertTypes = str_repeat('s', 6) . 'd' . str_repeat('s', 19);

foreach ($mcnoQtyData as $row) {
    $qty = isset($row['qty']) ? (float)$row['qty'] : 0;
    $rowYarnCount = isset($row['yarn_count']) ? trim($row['yarn_count']) : null;
    $rowYarnBrand = isset($row['yarn_brand']) ? trim($row['yarn_brand']) : null;
    $rowColor = isset($row['color']) ? trim($row['color']) : $color;
    $rowLotNo = isset($row['lot_no']) ? trim($row['lot_no']) : null;
    $rowKnitDescription = isset($row['material_description'])
        ? trim((string)$row['material_description'])
        : $knitDescription;
    $rowKnitMaterialCode = isset($row['knit_material_code'])
        ? trim((string)$row['knit_material_code'])
        : $knitMaterialCode;

    if ($isServiceCategory) {
        if (!mysqli_stmt_bind_param($serviceMaterialStmt, 'ss', $booking, $rowColor) ||
            !mysqli_stmt_execute($serviceMaterialStmt)) {
            $error = mysqli_stmt_error($serviceMaterialStmt);
            mysqli_rollback($db);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Could not select a Material Description for color ' . $rowColor . ': ' . $error]);
            mysqli_stmt_close($serviceMaterialStmt);
            mysqli_stmt_close($stmt);
            mysqli_close($db);
            exit();
        }
        $materialResult = mysqli_stmt_get_result($serviceMaterialStmt);
        $materialRow = $materialResult ? mysqli_fetch_assoc($materialResult) : null;
        if ($materialResult) mysqli_free_result($materialResult);
        if (!$materialRow) {
            mysqli_rollback($db);
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => 'No Material Description is available in the database for color ' . $rowColor . '.']);
            mysqli_stmt_close($serviceMaterialStmt);
            mysqli_stmt_close($stmt);
            mysqli_close($db);
            exit();
        }
        $rowKnitMaterialCode = trim((string)($materialRow['KNIT_MATERIAL_CODE'] ?? ''));
        $rowKnitDescription = trim((string)$materialRow['KNIT_M_DESCRIPTION']);
    }

    if ($qty <= 0 || empty($rowYarnCount) || empty($rowYarnBrand) || empty($rowLotNo) ||
        !$isServiceCategory && $rowKnitDescription === '') {
        mysqli_rollback($db);
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Each row needs Yarn Count, Yarn Brand, Lot No and valid quantity.']);
        mysqli_stmt_close($stmt);
        if ($serviceMaterialStmt) mysqli_stmt_close($serviceMaterialStmt);
        mysqli_close($db);
        exit();
    }

    mysqli_stmt_bind_param(
        $stmt,
        $insertTypes,
        $programNo,
        $booking,
        $sono,
        $style,
        $buyer,
        $rowColor,
        $qty,
        $finishGsm,
        $finishDia,
        $openTube,
        $fabricsType,
        $yarnType,
        $customer,
        $rowYarnCount,
        $slVdq,
        $mcDia,
        $feederPlan,
        $rowLotNo,
        $rowYarnBrand,
        $shift,
        $rowKnitMaterialCode,
        $rowKnitDescription,
        $remarks,
        $uname,
        $uid,
        $category
    );

    if (!mysqli_stmt_execute($stmt)) {
        mysqli_rollback($db);
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'message' => 'Insert failed for QTY ' . $qty . ': ' . mysqli_stmt_error($stmt)
        ]);
        mysqli_stmt_close($stmt);
        if ($serviceMaterialStmt) mysqli_stmt_close($serviceMaterialStmt);
        mysqli_close($db);
        exit();
    }

    $insertedCount++;
}

mysqli_stmt_close($stmt);
if ($serviceMaterialStmt) mysqli_stmt_close($serviceMaterialStmt);

// Commit transaction
if (!mysqli_commit($db)) {
    mysqli_rollback($db);
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to commit save transaction.']);
    mysqli_close($db);
    exit();
}

$response = [
    'success' => true,
    'message' => 'Program saved successfully. record(s) inserted. Program No: ' . $programNo ,
    'inserted_count' => $insertedCount,
    'program_no' => $programNo,
    'shift' => $shift
];

echo json_encode($response);
mysqli_close($db);
