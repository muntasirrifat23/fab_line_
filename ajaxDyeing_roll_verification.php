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

function dyeingBatchVerificationState($db, $card, $dcount)
{
    $passVotes = "(COALESCE(UPPER(TRIM(verification.SINCHARGE)) = 'PASS', 0) +
        COALESCE(UPPER(TRIM(verification.SUPERVISOR)) = 'PASS', 0) +
        COALESCE(UPPER(TRIM(verification.BINCHARGE)) = 'PASS', 0) +
        COALESCE(UPPER(TRIM(verification.BMANAGER)) = 'PASS', 0))";
    $failVotes = "(COALESCE(UPPER(TRIM(verification.SINCHARGE)) = 'FAIL', 0) +
        COALESCE(UPPER(TRIM(verification.SUPERVISOR)) = 'FAIL', 0) +
        COALESCE(UPPER(TRIM(verification.BINCHARGE)) = 'FAIL', 0) +
        COALESCE(UPPER(TRIM(verification.BMANAGER)) = 'FAIL', 0))";
    $stmt = $db->prepare(
        'SELECT COUNT(*) AS RECORD_COUNT,
                SUM(CASE WHEN ' . $passVotes . ' > ' . $failVotes . ' THEN 1 ELSE 0 END) AS PASSED_ROWS,
                SUM(CASE WHEN ' . $failVotes . ' >= ' . $passVotes . ' AND
                    (' . $passVotes . ' + ' . $failVotes . ') > 0
                    THEN 1 ELSE 0 END) AS FAILED_ROWS
         FROM dyeing_batch_verification verification
         WHERE TRIM(verification.BCARD) = ? AND verification.DCOUNT = ?'
    );
    if (!$stmt) {
        throw new RuntimeException('Could not prepareBatch Approval status lookup: ' . $db->error);
    }
    $stmt->bind_param('si', $card, $dcount);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not checkBatch Approval status: ' . $error);
    }
    $result = $stmt->get_result();
    $status = $result ? $result->fetch_assoc() : null;
    if ($result) {
        $result->free();
    }
    $stmt->close();

    $recordCount = $status ? (int)$status['RECORD_COUNT'] : 0;
    if ($recordCount > 0 && (int)$status['FAILED_ROWS'] > 0) {
        return 'fail';
    }
    if ($recordCount > 0 && (int)$status['PASSED_ROWS'] === $recordCount) {
        return 'pass';
    }
    return 'pending';
}

function requirePassedBatchVerification($db, $card, $dcount)
{
    try {
        $state = dyeingBatchVerificationState($db, $card, $dcount);
    } catch (Throwable $error) {
        respond(['success' => false, 'message' => $error->getMessage()], 500);
    }

    if ($state === 'pass') {
        return;
    }
    if ($state === 'fail') {
        respond([
            'success' => false,
            'message' => 'Batch ' . $card . ' failedBatch Approval and cannot proceed to Roll Verification.'
        ], 409);
    }
    respond([
        'success' => false,
        'message' => 'CompleteBatch Approval with PASS for Batch ' . $card . ' before Roll Verification.'
    ], 409);
}

if (!isset($_SESSION['username'])) {
    respond(['success' => false, 'message' => 'Unauthorized. Please login.'], 401);
}

try {
    ensureDyeingProcessColumns($db, 'knitting_batch_delivery');
    ensureDyeingProcessColumns($db, 'dyeing_batch_verification');
    ensureDyeingBatchLineIdColumn($db, 'dyeing_batch_verification');
    ensureDyeingCountColumn($db, 'dyeing_batch_verification');
    ensureDyeingCountColumn($db, 'dyeing_roll_verification');
    ensureDyeingProcessColumns($db, 'dyeing_roll_verification');
    ensureDyeingBatchLineIdColumn($db, 'dyeing_roll_verification');
} catch (Throwable $error) {
    respond(['success' => false, 'message' => 'Could not initialize Roll Verification process fields: ' . $error->getMessage()], 500);
}

$requestData = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $requestData = json_decode(file_get_contents('php://input'), true);
    if (!is_array($requestData)) {
        respond(['success' => false, 'message' => 'Invalid request data.'], 400);
    }
}

$action = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (isset($requestData['action']) ? trim((string) $requestData['action']) : '')
    : (isset($_GET['action']) ? trim((string) $_GET['action']) : '');

if ($action === 'authorize_manual_entry') {
    $password = isset($requestData['password']) ? (string) $requestData['password'] : '';
    $lockUntil = isset($_SESSION['roll_manual_entry_lock_until'])
        ? (int) $_SESSION['roll_manual_entry_lock_until']
        : 0;
    if ($lockUntil > time()) {
        respond(['success' => false, 'message' => 'Too many attempts. Please wait one minute and try again.'], 429);
    }

    $passwordHash = '$2y$10$76SxpOic/qcxrHeK5L8VqOpTCCBOwIgXDaXj6aAix0pNzci/dZGUS';
    if (!password_verify($password, $passwordHash)) {
        $attempts = isset($_SESSION['roll_manual_entry_attempts'])
            ? (int) $_SESSION['roll_manual_entry_attempts'] + 1
            : 1;
        if ($attempts >= 5) {
            $_SESSION['roll_manual_entry_attempts'] = 0;
            $_SESSION['roll_manual_entry_lock_until'] = time() + 60;
            respond(['success' => false, 'message' => 'Too many attempts. Please wait one minute and try again.'], 429);
        }
        $_SESSION['roll_manual_entry_attempts'] = $attempts;
        respond(['success' => false, 'message' => 'Incorrect password. Manual roll entry remains locked.'], 403);
    }

    unset($_SESSION['roll_manual_entry_attempts'], $_SESSION['roll_manual_entry_lock_until']);
    $manualEntryScopes = [
        'knitting_batch_delivery' => 'knitting_delivery_manual_entry_authorized',
        'knitting_production' => 'knitting_production_manual_entry_authorized',
        'knitting_inspection' => 'knitting_inspection_manual_entry_authorized',
        'knitting_store' => 'knitting_store_manual_entry_authorized',
        'knitting_roll_split' => 'knitting_roll_split_manual_entry_authorized'
    ];
    $scope = isset($requestData['scope']) ? (string) $requestData['scope'] : '';
    $sessionKey = isset($manualEntryScopes[$scope])
        ? $manualEntryScopes[$scope]
        : 'roll_manual_entry_authorized';
    $_SESSION[$sessionKey] = true;
    respond(['success' => true, 'message' => 'Manual roll entry unlocked.']);
}

if ($action === 'save_verified_rolls') {
    $card = isset($requestData['card_no']) ? trim((string) $requestData['card_no']) : '';
    $requestedRolls = isset($requestData['rolls']) && is_array($requestData['rolls'])
        ? $requestData['rolls']
        : [];
    $rolls = [];
    foreach ($requestedRolls as $requestedRoll) {
        if (!is_string($requestedRoll) && !is_numeric($requestedRoll)) {
            respond(['success' => false, 'message' => 'Invalid roll number in save request.'], 400);
        }
        $requestedRoll = trim((string) $requestedRoll);
        if ($requestedRoll === '' || strlen($requestedRoll) > 50) {
            respond(['success' => false, 'message' => 'Invalid roll number in save request.'], 400);
        }
        $rolls[] = $requestedRoll;
    }
    $rolls = array_values(array_unique($rolls));
    if ($card === '' || strlen($card) > 30 || !$rolls) {
        respond(['success' => false, 'message' => 'Select a batch with verified rolls to save.'], 400);
    }

    $countStmt = $db->prepare(
        'SELECT COALESCE(MAX(DCOUNT), 0) AS DCOUNT
         FROM dyeing_batch_verification WHERE BCARD = ?'
    );
    if (!$countStmt) {
        respond(['success' => false, 'message' => 'Could not prepare the batch dyeing count lookup: ' . $db->error], 500);
    }
    $countStmt->bind_param('s', $card);
    if (!$countStmt->execute()) {
        $error = $countStmt->error;
        $countStmt->close();
        respond(['success' => false, 'message' => 'Could not determine the current batch cycle: ' . $error], 500);
    }
    $dcount = (int) $countStmt->get_result()->fetch_assoc()['DCOUNT'];
    $countStmt->close();
    if ($dcount < 1) {
        respond(['success' => false, 'message' => 'Batch ' . $card . ' has not completedBatch Approval.'], 409);
    }
    requirePassedBatchVerification($db, $card, $dcount);

    $sourceStmt = $db->prepare(
        'SELECT COUNT(*) AS ROW_COUNT
         FROM dyeing_batch_verification
         WHERE BCARD = ? AND TRIM(ROLL) = ? AND DCOUNT = ?'
    );
    if (!$sourceStmt) {
        respond(['success' => false, 'message' => 'Could not prepare verified roll lookup: ' . $db->error], 500);
    }
    $insertStmt = $db->prepare(
        'INSERT INTO dyeing_roll_verification
         (BUDAT, BCARD, ROLL, DCOUNT, BATCH_LINE_ID, PO_NUMBER, QTY, BODY_QTY, RIB_QTY, NECK_QTY,
          SONO, BUYER, STYLE, COLOR, MCNO,
          MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO, YTYPE,
          YCOUNT, YBRAND, CATEGORY, FT, ' . implode(', ', dyeingProcessFieldNames()) . ', DOP, DID)
         SELECT ?, verified.BCARD, verified.ROLL, verified.DCOUNT, verified.BATCH_LINE_ID,
                verified.PO_NUMBER, ' . dyeingProcessQuantitySql('verified') . ', verified.BODY_QTY, verified.RIB_QTY,
                verified.NECK_QTY, verified.SONO, verified.BUYER, verified.STYLE, verified.COLOR,
                verified.DYMCNO, verified.MCDIA, verified.CUSTOMER, verified.O_T, verified.SL,
                verified.FTYPE, verified.FGSM, verified.FDIA, verified.FEEDER_PLAN, verified.LOT_NO,
                verified.YTYPE, verified.YCOUNT, verified.YBRAND, verified.CATEGORY, verified.FT,
                ' . implode(', ', array_map(function ($field) {
                    return 'verified.`' . $field . '`';
                }, dyeingProcessFieldNames())) . ', verified.DOP, verified.DID
         FROM dyeing_batch_verification verified
         WHERE verified.BCARD = ? AND TRIM(verified.ROLL) = ? AND verified.DCOUNT = ?
           AND NOT EXISTS (
               SELECT 1
               FROM dyeing_roll_verification saved
               WHERE saved.BCARD = verified.BCARD
                 AND saved.ROLL = verified.ROLL
                 AND saved.DCOUNT = verified.DCOUNT
                 AND saved.BATCH_LINE_ID <=> verified.BATCH_LINE_ID
           )
         ORDER BY verified.BATCH_LINE_ID ASC'
    );
    if (!$insertStmt) {
        $sourceStmt->close();
        respond(['success' => false, 'message' => 'Could not prepare verified roll save: ' . $db->error], 500);
    }

    if (!$db->begin_transaction()) {
        $sourceStmt->close();
        $insertStmt->close();
        respond(['success' => false, 'message' => 'Could not start save transaction: ' . $db->error], 500);
    }

    $insertedRolls = [];
    $alreadySavedRolls = [];
    $saveError = '';
    $budat = date('Y-m-d');

    foreach ($rolls as $roll) {
        $sourceStmt->bind_param('ssi', $card, $roll, $dcount);
        if (!$sourceStmt->execute()) {
            $saveError = 'Could not verify roll ' . $roll . ': ' . $sourceStmt->error;
            break;
        }
        $sourceResult = $sourceStmt->get_result();
        $source = $sourceResult ? $sourceResult->fetch_assoc() : null;
        if ($sourceResult) {
            $sourceResult->free();
        }
        if (!$source || (int)$source['ROW_COUNT'] < 1) {
            $saveError = 'Roll ' . $roll . ' is not part of Batch ' . $card . '.';
            break;
        }

        if (!$insertStmt->bind_param('sssi', $budat, $card, $roll, $dcount) || !$insertStmt->execute()) {
            $saveError = 'Could not save roll ' . $roll . ': ' . $insertStmt->error;
            break;
        }
        if ($insertStmt->affected_rows > 0) {
            $insertedRolls[] = $roll;
        } else {
            $alreadySavedRolls[] = $roll;
        }
    }

    $sourceStmt->close();
    $insertStmt->close();
    if ($saveError !== '') {
        $db->rollback();
        respond(['success' => false, 'message' => $saveError], 500);
    }
    if (!$db->commit()) {
        $error = $db->error;
        $db->rollback();
        respond(['success' => false, 'message' => 'Could not commit verified rolls: ' . $error], 500);
    }

    respond([
        'success' => true,
        'message' => $insertedRolls
            ? 'Verified rolls saved.'
            : 'These rolls were already saved. No duplicate records were inserted.',
        'inserted_rolls' => $insertedRolls,
        'already_saved_rolls' => $alreadySavedRolls
    ]);
}

if (
    !in_array($action, ['load_batch_by_card', 'load_batch_by_roll'], true) ||
    $_SERVER['REQUEST_METHOD'] !== 'GET'
) {
    respond(['success' => false, 'message' => 'Unsupported Roll Verification request.'], 400);
}

if (
    isset($_GET['manual']) &&
    $_GET['manual'] === '1' &&
    empty($_SESSION['roll_manual_entry_authorized'])
) {
    respond(['success' => false, 'message' => 'Verify the manual-entry password before entering a BCARD or roll.'], 403);
}

$card = '';
$dcount = 0;
if ($action === 'load_batch_by_card') {
    $card = isset($_GET['card_no']) ? trim((string) $_GET['card_no']) : '';
    if ($card === '' || strlen($card) > 30) {
        respond(['success' => false, 'message' => 'Scan or enter a valid BCARD number.'], 400);
    }

    $batchStmt = $db->prepare(
        'SELECT BCARD, DCOUNT
         FROM dyeing_batch_verification
         WHERE TRIM(BCARD) = ? AND BCARD IS NOT NULL AND TRIM(BCARD) <> \'\'
         ORDER BY DCOUNT DESC, DBVTID DESC
         LIMIT 1'
    );
    if (!$batchStmt) {
        respond(['success' => false, 'message' => 'Could not prepare BCARD lookup: ' . $db->error], 500);
    }
    $batchStmt->bind_param('s', $card);
    if (!$batchStmt->execute()) {
        $error = $batchStmt->error;
        $batchStmt->close();
        respond(['success' => false, 'message' => 'Could not look up BCARD: ' . $error], 500);
    }
    $batchResult = $batchStmt->get_result();
    $batchRow = $batchResult ? $batchResult->fetch_assoc() : null;
    if ($batchResult) {
        $batchResult->free();
    }
    $batchStmt->close();
    $card = $batchRow ? trim((string) $batchRow['BCARD']) : '';
    $dcount = $batchRow ? (int) $batchRow['DCOUNT'] : 0;
    if ($card === '') {
        respond(['success' => false, 'message' => 'BCARD ' . trim((string) $_GET['card_no']) . ' was not found inBatch Approval.'], 404);
    }
} else {
    $roll = isset($_GET['roll']) ? trim((string) $_GET['roll']) : '';
    if ($roll === '' || strlen($roll) > 50) {
        respond(['success' => false, 'message' => 'Enter a valid roll number.'], 400);
    }
    $currentCard = isset($_GET['current_batch']) ? trim((string) $_GET['current_batch']) : '';

    $batchStmt = $db->prepare(
        'SELECT v.BCARD, v.DCOUNT
         FROM dyeing_batch_verification v
         WHERE TRIM(v.ROLL) = ? AND v.BCARD IS NOT NULL AND TRIM(v.BCARD) <> \'\'
           AND v.DCOUNT = (
               SELECT MAX(v2.DCOUNT)
               FROM dyeing_batch_verification v2
               WHERE v2.BCARD = v.BCARD
           )
         ORDER BY (v.BCARD = ?) DESC, v.DBVTID DESC
         LIMIT 1'
    );
    if (!$batchStmt) {
        respond(['success' => false, 'message' => 'Could not prepare roll lookup: ' . $db->error], 500);
    }
    $batchStmt->bind_param('ss', $roll, $currentCard);
    if (!$batchStmt->execute()) {
        $error = $batchStmt->error;
        $batchStmt->close();
        respond(['success' => false, 'message' => 'Could not look up the roll: ' . $error], 500);
    }
    $batchResult = $batchStmt->get_result();
    $batchRow = $batchResult ? $batchResult->fetch_assoc() : null;
    if ($batchResult) {
        $batchResult->free();
    }
    $batchStmt->close();
    $card = $batchRow ? trim((string) $batchRow['BCARD']) : '';
    $dcount = $batchRow ? (int) $batchRow['DCOUNT'] : 0;
    if ($card === '') {
        respond(['success' => false, 'message' => 'Roll ' . $roll . ' was not found in the currentBatch Approval cycle.'], 404);
    }
}

requirePassedBatchVerification($db, $card, $dcount);

$rowsStmt = $db->prepare(
    'SELECT source.DBVTID, source.BCARD, source.ROLL, source.DCOUNT, source.PO_NUMBER, source.COLOR,
            source.BODY_QTY, source.RIB_QTY, source.NECK_QTY, source.DYMCNO, source.SONO, source.BUYER, source.STYLE,
            EXISTS (
                SELECT 1
                FROM dyeing_roll_verification saved
                WHERE saved.BCARD = source.BCARD
                  AND saved.ROLL = source.ROLL
                  AND saved.DCOUNT = source.DCOUNT
                  AND saved.BATCH_LINE_ID <=> source.BATCH_LINE_ID
            ) AS ALREADY_SAVED,
            source.BATCH_LINE_ID, source.FT, source.MCDIA, source.CUSTOMER, source.O_T, source.SL,
            source.FTYPE, source.FGSM, source.FDIA, source.YTYPE, source.YCOUNT, source.YBRAND,
            source.SILICON, source.NONSILICON, source.NWASH, source.EWASH, source.ENZYME,
            source.NONENZYME, source.PEACH, source.BRUSH, source.AOP, source.SOFTENER,
            source.NONSOFTENER, source.OTHERS, source.SHEARING, source.SINGEING, source.HEAT_SET,
            source.DOP, source.DID
     FROM dyeing_batch_verification AS source
     WHERE source.BCARD = ? AND source.DCOUNT = ?
     ORDER BY source.DBVTID ASC'
);
if (!$rowsStmt) {
    respond(['success' => false, 'message' => 'Could not prepare batch roll lookup: ' . $db->error], 500);
}
$rowsStmt->bind_param('si', $card, $dcount);
if (!$rowsStmt->execute()) {
    $error = $rowsStmt->error;
    $rowsStmt->close();
    respond(['success' => false, 'message' => 'Could not load batch rolls: ' . $error], 500);
}

$result = $rowsStmt->get_result();
$rows = [];
$seenRolls = [];
while ($row = $result->fetch_assoc()) {
    $rowRoll = trim((string) $row['ROLL']);
    if ($rowRoll === '') {
        $rowsStmt->close();
        respond(['success' => false, 'message' => 'Batch ' . $card . ' contains a blank roll number.'], 500);
    }
    $seenRolls[$rowRoll] = true;
    $row['ROLL'] = $rowRoll;
    $rows[] = $row;
}
$rowsStmt->close();

if (!$rows) {
    respond(['success' => false, 'message' => 'No delivery rolls were found for Batch ' . $card . '.'], 404);
}

respond([
    'success' => true,
    'card_no' => $card,
    'dcount' => (int) ($rows[0]['DCOUNT'] ?? 1),
    'roll_count' => count($seenRolls),
    'rows' => $rows
]);
