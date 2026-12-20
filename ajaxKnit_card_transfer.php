<?php
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once 'config.php';
require_once 'quantity_precision.php';

function knitCardTransferRespond(array $payload, $status = 200)
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload);
    exit();
}

function ensureKnitCardNumberSupportsSuffixes(mysqli $db)
{
    $result = $db->query("SHOW COLUMNS FROM knit_card LIKE 'KNITCARD'");
    if (!$result) {
        throw new RuntimeException('Unable to inspect the Knit Card number column.');
    }
    $column = $result->fetch_assoc();
    $result->free();
    if (!$column) {
        throw new RuntimeException('The Knit Card number column was not found.');
    }

    $type = strtolower((string) ($column['Type'] ?? ''));
    if (!preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)\b/', $type)) {
        return;
    }

    $nullable = strtoupper((string) ($column['Null'] ?? 'NO')) === 'YES';
    $nullClause = $nullable ? ' NULL' : ' NOT NULL';
    $defaultClause = '';
    if (($column['Default'] ?? null) !== null) {
        $defaultClause = " DEFAULT '" . $db->real_escape_string((string) $column['Default']) . "'";
    } elseif ($nullable) {
        $defaultClause = ' DEFAULT NULL';
    }

    if (!$db->query('ALTER TABLE knit_card MODIFY COLUMN KNITCARD VARCHAR(100)' . $nullClause . $defaultClause)) {
        throw new RuntimeException('Unable to enable suffixed Knit Card numbers: ' . $db->error);
    }
}

function nextKnitCardSuffix(mysqli $db, $cardNumber)
{
    if (!preg_match('/^(\d+)(?:-([A-Z]+))?$/i', (string) $cardNumber, $matches)) {
        throw new InvalidArgumentException('This Knit Card number cannot be split into a suffixed card.');
    }
    $root = $matches[1];

    $lockResult = $db->query('SELECT KCTID FROM knit_card ORDER BY KCTID DESC LIMIT 1 FOR UPDATE');
    if ($lockResult) {
        $lockResult->fetch_assoc();
        $lockResult->free();
    }

    $stmt = $db->prepare('SELECT KNITCARD FROM knit_card WHERE KNITCARD LIKE ? FOR UPDATE');
    $pattern = $root . '-%';
    $stmt->bind_param('s', $pattern);
    $stmt->execute();
    $result = $stmt->get_result();
    $usedSuffixes = [];
    $suffixPattern = '/^' . preg_quote($root, '/') . '-([A-Z]+)$/i';
    while ($row = $result->fetch_assoc()) {
        if (preg_match($suffixPattern, (string) $row['KNITCARD'], $suffixMatch)) {
            $usedSuffixes[strtoupper($suffixMatch[1])] = true;
        }
    }
    $stmt->close();

    for ($index = 1; $index <= 100000; $index++) {
        $number = $index;
        $suffix = '';
        while ($number > 0) {
            $number--;
            $suffix = chr(65 + $number % 26) . $suffix;
            $number = intdiv($number, 26);
        }
        if (!isset($usedSuffixes[$suffix])) {
            return $root . '-' . $suffix;
        }
    }

    throw new RuntimeException('Unable to allocate a unique Knit Card suffix.');
}

function knitCardTransferActor(mysqli $db, array $session)
{
    $loginId = trim((string) ($session['username'] ?? ''));
    $userType = strtolower(trim((string) ($session['user_type'] ?? '')));
    $operatorId = trim((string) ($session['user_id'] ?? ''));
    if ($operatorId === '') {
        $operatorId = trim((string) ($session['operator_id'] ?? ''));
    }
    if ($operatorId === '') {
        $operatorId = trim((string) ($session['knitting_qc_id'] ?? $loginId));
    }
    $operatorName = trim((string) ($session['user_name'] ?? ''));
    if ($operatorName === '') {
        $operatorName = trim((string) ($session['operator_name'] ?? $loginId));
    }

    if (in_array($userType, ['knitting_operator_user', 'user'], true)) {
        if ($loginId === '') {
            throw new RuntimeException('Unable to determine the logged-in user.');
        }

        $identitySql = $userType === 'knitting_operator_user'
            ? 'SELECT USER_OPERATOR_ID AS UID, USER_OPERATOR_NAME AS UNAME
               FROM knitting_operator_users
               WHERE USER_OPERATOR_ID = ?
               LIMIT 1'
            : 'SELECT USER_ID AS UID, USER_NAME AS UNAME
               FROM users
               WHERE USER_ID = ?
               LIMIT 1';
        $identityStmt = $db->prepare($identitySql);
        $identityStmt->bind_param('s', $loginId);
        $identityStmt->execute();
        $identity = $identityStmt->get_result()->fetch_assoc();
        $identityStmt->close();
        if (!$identity) {
            throw new RuntimeException('The logged-in account could not be verified.');
        }

        $operatorId = trim((string) ($identity['UID'] ?? ''));
        $operatorName = trim((string) ($identity['UNAME'] ?? ''));
    }

    if ($operatorId === '') {
        throw new RuntimeException('Unable to determine the logged-in user ID.');
    }
    if ($operatorName === '') {
        $operatorName = $operatorId;
    }

    return [$operatorName, $operatorId];
}

if (!isset($_SESSION['username'])) {
    knitCardTransferRespond(['success' => false, 'message' => 'Unauthorized. Please log in again.'], 401);
}
if (!can_access_knit_card_transfer($_SESSION)) {
    knitCardTransferRespond(['success' => false, 'message' => 'You are not authorized to transfer Knit Cards.'], 403);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    knitCardTransferRespond(['success' => false, 'message' => 'POST is required.'], 405);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    knitCardTransferRespond(['success' => false, 'message' => 'Invalid request.'], 400);
}
if (
    empty($_SESSION['knit_card_transfer_csrf']) ||
    !isset($input['csrf_token']) ||
    !hash_equals((string) $_SESSION['knit_card_transfer_csrf'], (string) $input['csrf_token'])
) {
    knitCardTransferRespond(['success' => false, 'message' => 'Your session token is invalid. Refresh the page and try again.'], 403);
}

$action = isset($input['action']) && is_scalar($input['action']) ? (string) $input['action'] : '';
if (!in_array($action, ['change_mcno', 'split'], true)) {
    knitCardTransferRespond(['success' => false, 'message' => 'Unsupported Knit Card action.'], 400);
}

$cardId = filter_var($input['card_id'] ?? null, FILTER_VALIDATE_INT);
$machine = isset($input['mcno']) && is_scalar($input['mcno']) ? trim((string) $input['mcno']) : '';
$quantityRaw = isset($input['quantity']) && is_scalar($input['quantity'])
    ? trim((string) $input['quantity'])
    : '';

if (!$cardId || $cardId < 1) {
    knitCardTransferRespond(['success' => false, 'message' => 'Select a valid Knit Card.'], 400);
}
if ($action === 'change_mcno' && $machine === '') {
    knitCardTransferRespond(['success' => false, 'message' => 'Select a destination machine number.'], 400);
}
if ($action === 'split' && !preg_match('/^(?:\d+(?:\.\d{1,3})?|\.\d{1,3})$/', $quantityRaw)) {
    knitCardTransferRespond(['success' => false, 'message' => 'Split quantity must be a positive number with up to 3 decimal places.'], 400);
}

$transactionStarted = false;
$remainingQty = null;
try {
    ensure_knit_card_program_row_column($db);
    ensureThreeDecimalQuantity($db, 'knit_card');
    if ($action === 'split') {
        ensureKnitCardNumberSupportsSuffixes($db);
    }

    $uidResult = $db->query("SHOW COLUMNS FROM knit_card LIKE 'UID'");
    if (!$uidResult) {
        throw new RuntimeException('Unable to inspect the Knit Card UID column.');
    }
    $hasUid = $uidResult->num_rows > 0;
    $uidResult->free();
    if (!$hasUid && !$db->query('ALTER TABLE knit_card ADD COLUMN UID varchar(100) DEFAULT NULL AFTER UNAME')) {
        throw new RuntimeException('Unable to add the Knit Card UID column.');
    }

    $remarksResult = $db->query("SHOW COLUMNS FROM knit_card LIKE 'REMARKS'");
    if (!$remarksResult) {
        throw new RuntimeException('Unable to inspect the Knit Card remarks column.');
    }
    $hasRemarks = $remarksResult->num_rows > 0;
    $remarksResult->free();
    if (!$hasRemarks && !$db->query('ALTER TABLE knit_card ADD COLUMN REMARKS text DEFAULT NULL AFTER CATEGORY')) {
        throw new RuntimeException('Unable to add the Knit Card remarks column.');
    }

    if (!$db->begin_transaction()) {
        throw new RuntimeException('Unable to start the Knit Card update transaction.');
    }
    $transactionStarted = true;

    $cardStmt = $db->prepare('SELECT * FROM knit_card WHERE KCTID = ? FOR UPDATE');
    $cardStmt->bind_param('i', $cardId);
    $cardStmt->execute();
    $card = $cardStmt->get_result()->fetch_assoc();
    $cardStmt->close();
    if (!$card) {
        throw new InvalidArgumentException('Knit Card not found.');
    }

    $cardNumber = trim((string) ($card['KNITCARD'] ?? ''));
    $cardQty = round((float) ($card['QTY'] ?? 0), 3);
    if ($cardNumber === '' || $cardQty <= 0) {
        throw new InvalidArgumentException('This Knit Card has no available quantity.');
    }

    if ($action === 'change_mcno') {
        $productionStmt = $db->prepare(
            'SELECT COALESCE(SUM(PQTY), 0) AS produced_qty
             FROM knitting_production
             WHERE TRIM(KNITCARD) = ?'
        );
        $productionStmt->bind_param('s', $cardNumber);
        $productionStmt->execute();
        $productionRow = $productionStmt->get_result()->fetch_assoc();
        $productionStmt->close();
        $producedQty = (float) ($productionRow['produced_qty'] ?? 0);
        if ($producedQty !== 0.0) {
            throw new InvalidArgumentException('M/C No can only be changed before production starts.');
        }

        $machineStmt = $db->prepare(
            "SELECT 1 FROM knitting_mcno
             WHERE MCNO IS NOT NULL AND TRIM(MCNO) = ?
             LIMIT 1"
        );
        $machineStmt->bind_param('s', $machine);
        $machineStmt->execute();
        $machineExists = $machineStmt->get_result()->num_rows > 0;
        $machineStmt->close();
        if (!$machineExists) {
            throw new InvalidArgumentException('Select a machine number from the current machine list.');
        }
        if (trim((string) ($card['MCNO'] ?? '')) === $machine) {
            throw new InvalidArgumentException('The selected machine is already assigned to this Knit Card.');
        }

        $updateStmt = $db->prepare('UPDATE knit_card SET MCNO = ? WHERE KCTID = ?');
        $updateStmt->bind_param('si', $machine, $cardId);
        $updateStmt->execute();
        $updateStmt->close();
        if (!$db->commit()) {
            throw new RuntimeException('Unable to save the machine-number change.');
        }
        $transactionStarted = false;
        knitCardTransferRespond([
            'success' => true,
            'message' => 'M/C No changed successfully to ' . $machine . '.',
            'card_number' => $cardNumber
        ]);
    }

    $productionStmt = $db->prepare(
        'SELECT COALESCE(SUM(PQTY), 0) AS produced_qty
         FROM knitting_production
         WHERE TRIM(KNITCARD) = ?'
    );
    $productionStmt->bind_param('s', $cardNumber);
    $productionStmt->execute();
    $productionRow = $productionStmt->get_result()->fetch_assoc();
    $productionStmt->close();

    $producedQty = round((float) ($productionRow['produced_qty'] ?? 0), 3);
    $remainingQty = round($cardQty - $producedQty, 3);
    if ($producedQty < 0 || $producedQty > $cardQty) {
        throw new InvalidArgumentException('Produced quantity exceeds the Knit Card quantity. No split was made.');
    }
    if ($remainingQty <= 0) {
        throw new InvalidArgumentException('No unproduced quantity is available to split.');
    }

    $splitQty = round((float) $quantityRaw, 3);
    if ($splitQty <= 0 || $splitQty > $remainingQty) {
        throw new InvalidArgumentException(
            'Split quantity must be greater than zero and no greater than the remaining quantity (' .
            number_format($remainingQty, 3) . ' KG).'
        );
    }

    $originalQty = round($cardQty - $splitQty, 3);
    if ($originalQty < $producedQty) {
        throw new InvalidArgumentException(
            'The original card quantity cannot be less than produced quantity (' .
            number_format($producedQty, 3) . ' KG).'
        );
    }

    $newCardNumber = nextKnitCardSuffix($db, $cardNumber);
    $originalRemainingQty = round(max($originalQty - $producedQty, 0), 3);
    list($operatorName, $operatorId) = knitCardTransferActor($db, $_SESSION);

    $originalQtySql = number_format($originalQty, 3, '.', '');
    $updateStmt = $db->prepare('UPDATE knit_card SET QTY = ?, UNAME = ?, UID = ? WHERE KCTID = ?');
    $updateStmt->bind_param('sssi', $originalQtySql, $operatorName, $operatorId, $cardId);
    $updateStmt->execute();
    if ($updateStmt->affected_rows !== 1) {
        $updateStmt->close();
        throw new RuntimeException('Unable to update the original Knit Card quantity.');
    }
    $updateStmt->close();

    $programColumn = get_knit_card_program_col($db);
    $insertStmt = $db->prepare(
        "INSERT INTO knit_card (
            {$programColumn}, PROGRAM_ROW_ID, KNITCARD, MCNO, QTY, PO_NUMBER, SONO, BUYER, STYLE, COLOR,
            FGSM, FDIA, O_T, FTYPE, YTYPE, CUSTOMER, YCOUNT, SL, MCDIA,
            FEEDER_PLAN, LOT, SHIFT, KNIT_MATERIAL_CODE, KNIT_M_DESCRIPTION, UNAME,
            UID, YBRAND, CATEGORY, REMARKS
        )
        SELECT
            {$programColumn}, PROGRAM_ROW_ID, ?, MCNO, ?, PO_NUMBER, SONO, BUYER, STYLE, COLOR,
            FGSM, FDIA, O_T, FTYPE, YTYPE, CUSTOMER, YCOUNT, SL, MCDIA,
            FEEDER_PLAN, LOT, SHIFT, KNIT_MATERIAL_CODE, KNIT_M_DESCRIPTION, ?,
            ?, YBRAND, CATEGORY, REMARKS
        FROM knit_card
        WHERE KCTID = ?"
    );
    $splitQtySql = number_format($splitQty, 3, '.', '');
    $insertStmt->bind_param('ssssi', $newCardNumber, $splitQtySql, $operatorName, $operatorId, $cardId);
    $insertStmt->execute();
    if ($insertStmt->affected_rows !== 1) {
        $insertStmt->close();
        throw new RuntimeException('Unable to create the remainder Knit Card.');
    }
    $insertStmt->close();

    if (!$db->commit()) {
        throw new RuntimeException('Unable to complete the Knit Card split.');
    }
    $transactionStarted = false;

    knitCardTransferRespond([
        'success' => true,
        'message' => 'Split successful. ' . number_format($splitQty, 3) . ' KG was moved to Knit Card ' .
            $newCardNumber . '. ' . number_format($originalQty, 3) . ' KG remains on Knit Card ' .
            $cardNumber . '; remaining after production: ' . number_format($originalRemainingQty, 3) . ' KG.',
        'card_number' => $cardNumber,
        'new_card_number' => $newCardNumber,
        'split_qty' => number_format($splitQty, 3, '.', ''),
        'original_qty' => number_format($originalQty, 3, '.', ''),
        'new_card_qty' => number_format($splitQty, 3, '.', ''),
        'produced_qty' => number_format($producedQty, 3, '.', ''),
        'remaining_qty' => number_format($originalRemainingQty, 3, '.', '')
    ]);
} catch (InvalidArgumentException $error) {
    if ($transactionStarted) {
        $db->rollback();
    }
    knitCardTransferRespond([
        'success' => false,
        'message' => $error->getMessage(),
        'remaining_qty' => $remainingQty === null ? null : number_format(max($remainingQty, 0), 3, '.', '')
    ], 422);
} catch (Throwable $error) {
    if ($transactionStarted) {
        $db->rollback();
    }
    error_log('Knit Card Transfer error: ' . $error->getMessage());
    knitCardTransferRespond([
        'success' => false,
        'message' => 'The Knit Card update could not be completed. No changes were saved.',
        'remaining_qty' => $remainingQty === null ? null : number_format(max($remainingQty, 0), 3, '.', '')
    ], 500);
}
