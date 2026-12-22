<?php
session_start();
require_once 'config.php';
require_once 'dyeing_process_fields.php';
header('Content-Type: application/json; charset=utf-8');

function respond($payload, $statusCode = 200)
{
    http_response_code($statusCode);
    echo json_encode($payload);
    exit;
}

if (!isset($_SESSION['username'])) {
    respond(['success' => false, 'message' => 'Unauthorized. Please login.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Use POST to start a redyeing cycle.'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    respond(['success' => false, 'message' => 'Invalid redyeing request.'], 400);
}

$csrfToken = isset($input['csrf_token']) ? (string) $input['csrf_token'] : '';
if (
    empty($_SESSION['dyeing_redye_csrf']) ||
    !hash_equals((string) $_SESSION['dyeing_redye_csrf'], $csrfToken)
) {
    respond(['success' => false, 'message' => 'Your session token is invalid. Refresh the page and try again.'], 403);
}

$card = isset($input['card_no']) && is_scalar($input['card_no'])
    ? trim((string) $input['card_no'])
    : '';
if ($card === '' || strlen($card) > 30) {
    respond(['success' => false, 'message' => 'Enter a valid Batch Card number.'], 400);
}

$allowedMethods = [
    'DR_OWASH',
    'DR_EBP',
    'DR_FT',
    'DR_LW',
    'DR_RD',
    'DR_OTHERS'
];
$methods = isset($input['methods']) && is_array($input['methods']) ? $input['methods'] : [];
$selectedMethods = [];
foreach ($methods as $method) {
    if (!is_string($method) || !in_array($method, $allowedMethods, true)) {
        respond(['success' => false, 'message' => 'Choose valid dyeing reprocess methods.'], 400);
    }
    $selectedMethods[$method] = true;
}
if (!$selectedMethods) {
    respond(['success' => false, 'message' => 'Select at least one dyeing reprocess method.'], 400);
}
if (isset($input['others_text']) && !is_string($input['others_text'])) {
    respond(['success' => false, 'message' => 'Enter valid text for the Others method.'], 400);
}
$othersText = isset($input['others_text']) ? trim($input['others_text']) : '';
if (isset($selectedMethods['DR_OTHERS']) && $othersText === '') {
    respond(['success' => false, 'message' => 'Enter the Others method before confirming.'], 400);
}
if (
    strlen($othersText) > 2000 ||
    preg_match_all('/./su', $othersText, $otherTextCharacters) === false ||
    count($otherTextCharacters[0]) > 500
) {
    respond(['success' => false, 'message' => 'The Others method must be 500 characters or fewer.'], 400);
}
$reprocessValues = [];
foreach ($allowedMethods as $method) {
    $reprocessValues[$method] = '';
    if ($method !== 'DR_OTHERS' && isset($selectedMethods[$method])) {
        $reprocessValues[$method] = '1';
    }
}
if (isset($selectedMethods['DR_OTHERS'])) {
    $reprocessValues['DR_OTHERS'] = $othersText;
}

try {
    ensureDyeingProcessColumns($db, 'dyeing_batch_verification');
    ensureDyeingProcessColumns($db, 'dyeing_unload');
    ensureDyeingReprocessColumns($db, 'dyeing_batch_verification');
    ensureDyeingReprocessColumns($db, 'dyeing_unload');
    ensureDyeingCountColumn($db, 'dyeing_batch_verification');
    ensureDyeingCountColumn($db, 'dyeing_unload');
    ensureDyeingUnloadStatusColumns($db);
} catch (Throwable $error) {
    respond(['success' => false, 'message' => 'Could not initialize redyeing data: ' . $error->getMessage()], 500);
}

if (!$db->begin_transaction()) {
    respond(['success' => false, 'message' => 'Could not start the redyeing transaction: ' . $db->error], 500);
}

$unloadStmt = $db->prepare(
    'SELECT DULTID, DCOUNT, REDYEING, FSTART
     FROM dyeing_unload
     WHERE TRIM(BCARD) = ?
     ORDER BY DCOUNT DESC, DULTID ASC
     FOR UPDATE'
);
if (!$unloadStmt) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not prepare unloaded batch lookup: ' . $db->error], 500);
}
$unloadStmt->bind_param('s', $card);
if (!$unloadStmt->execute()) {
    $error = $unloadStmt->error;
    $unloadStmt->close();
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not read unloaded batch: ' . $error], 500);
}
$unloadResult = $unloadStmt->get_result();
$latestUnloadCount = 0;
$redyeUnavailable = false;
while ($unloadRow = $unloadResult->fetch_assoc()) {
    $rowCount = (int) $unloadRow['DCOUNT'];
    if ($rowCount > $latestUnloadCount) {
        $latestUnloadCount = $rowCount;
        $redyeUnavailable = (int) $unloadRow['REDYEING'] === 1 || (int) $unloadRow['FSTART'] === 1;
    } elseif (
        $rowCount === $latestUnloadCount &&
        ((int) $unloadRow['REDYEING'] === 1 || (int) $unloadRow['FSTART'] === 1)
    ) {
        $redyeUnavailable = true;
    }
}
$unloadStmt->close();
if ($latestUnloadCount < 1) {
    $db->rollback();
    respond(['success' => false, 'message' => 'No unloaded batch data was found for Batch ' . $card . '.'], 404);
}
if ($redyeUnavailable) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Redyeing or finishing has already started for Batch ' . $card . '.'], 409);
}

$verificationStmt = $db->prepare(
    'SELECT COALESCE(MAX(DCOUNT), 0) AS DCOUNT
     FROM dyeing_batch_verification
     WHERE TRIM(BCARD) = ?'
);
if (!$verificationStmt) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not prepareBatch Approval cycle lookup: ' . $db->error], 500);
}
$verificationStmt->bind_param('s', $card);
if (!$verificationStmt->execute()) {
    $error = $verificationStmt->error;
    $verificationStmt->close();
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not check the current verification cycle: ' . $error], 500);
}
$verificationCount = (int) $verificationStmt->get_result()->fetch_assoc()['DCOUNT'];
$verificationStmt->close();
if ($verificationCount > $latestUnloadCount) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Redyeing has already been sent toBatch Approval for this unload cycle.'], 409);
}
if ($verificationCount !== $latestUnloadCount) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Batch Verification and Dyeing Unload cycles do not match. Contact the administrator.'], 409);
}

$nextCount = $latestUnloadCount + 1;
$drOwash = $reprocessValues['DR_OWASH'];
$drEbp = $reprocessValues['DR_EBP'];
$drFt = $reprocessValues['DR_FT'];
$drLw = $reprocessValues['DR_LW'];
$drRd = $reprocessValues['DR_RD'];
$drOthers = $reprocessValues['DR_OTHERS'];
$updateUnloadStmt = $db->prepare(
    'UPDATE dyeing_unload
     SET DR_OWASH = ?, DR_EBP = ?, DR_FT = ?, DR_LW = ?, DR_RD = ?, DR_OTHERS = ?, REDYEING = 1
     WHERE TRIM(BCARD) = ? AND DCOUNT = ?'
);
if (!$updateUnloadStmt) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not prepare unload reprocess update: ' . $db->error], 500);
}
if (
    !$updateUnloadStmt->bind_param(
        'sssssssi',
        $drOwash,
        $drEbp,
        $drFt,
        $drLw,
        $drRd,
        $drOthers,
        $card,
        $latestUnloadCount
    ) || !$updateUnloadStmt->execute()
) {
    $error = $updateUnloadStmt->error;
    $updateUnloadStmt->close();
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not save reprocess methods to dyeing_unload: ' . $error], 500);
}
$updateUnloadStmt->close();

$unloadQuantitySql = dyeingProcessQuantitySql();
$insertStmt = $db->prepare(
    'INSERT INTO dyeing_batch_verification
     (BUDAT, BCARD, ROLL, DCOUNT, BATCH_LINE_ID, PO_NUMBER, QTY, BODY_QTY, RIB_QTY, NECK_QTY,
      SONO, BUYER, STYLE, COLOR, DYMCNO,
      MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO, YTYPE,
      YCOUNT, YBRAND, CATEGORY, FT, SINCHARGE, SUPERVISOR, BINCHARGE, BMANAGER, DOP, DID,
      SILICON, NONSILICON, NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH, AOP,
      SOFTENER, NONSOFTENER, OTHERS, SHEARING, SINGEING, HEAT_SET,
      DR_OWASH, DR_EBP, DR_FT, DR_LW, DR_RD, DR_OTHERS)
     SELECT BUDAT, BCARD, ROLL, ?, BATCH_LINE_ID, PO_NUMBER, " . $unloadQuantitySql . ", BODY_QTY, RIB_QTY, NECK_QTY,
            SONO, BUYER, STYLE, COLOR, MCNO,
            MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO, YTYPE,
            YCOUNT, YBRAND, CATEGORY, FT, NULL, NULL, NULL, NULL, DOP, DID,
            SILICON, NONSILICON, NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH,
            AOP, SOFTENER, NONSOFTENER, OTHERS, SHEARING, SINGEING, HEAT_SET,
            ?, ?, ?, ?, ?, ?
     FROM dyeing_unload
     WHERE TRIM(BCARD) = ? AND DCOUNT = ?'
);
if (!$insertStmt) {
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not prepare redyeing verification rows: ' . $db->error], 500);
}
if (
    !$insertStmt->bind_param(
        'isssssssi',
        $nextCount,
        $drOwash,
        $drEbp,
        $drFt,
        $drLw,
        $drRd,
        $drOthers,
        $card,
        $latestUnloadCount
    ) || !$insertStmt->execute()
) {
    $error = $insertStmt->error;
    $insertStmt->close();
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not send batch back to verification: ' . $error], 500);
}
$insertedRows = $insertStmt->affected_rows;
$insertStmt->close();
if ($insertedRows < 1) {
    $db->rollback();
    respond(['success' => false, 'message' => 'No rolls were copied into the newBatch Approval cycle.'], 500);
}
if (!$db->commit()) {
    $error = $db->error;
    $db->rollback();
    respond(['success' => false, 'message' => 'Could not commit redyeing cycle: ' . $error], 500);
}

respond([
    'success' => true,
    'card_no' => $card,
    'dcount' => $nextCount,
    'roll_count' => $insertedRows
]);
