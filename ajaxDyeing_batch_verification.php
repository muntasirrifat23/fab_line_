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

function dyeingBatchHasRollVerification($db, $batchId, $dcount)
{
    $stmt = $db->prepare(
        'SELECT 1
         FROM dyeing_roll_verification
         WHERE BCARD = ? AND DCOUNT = ?
         LIMIT 1'
    );
    if (!$stmt) {
        throw new RuntimeException('Could not check whether Roll Verification is complete: ' . $db->error);
    }
    if (!$stmt->bind_param('si', $batchId, $dcount) || !$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not check whether Roll Verification is complete: ' . $error);
    }
    $result = $stmt->get_result();
    $verified = $result && $result->num_rows > 0;
    if ($result) {
        $result->free();
    }
    $stmt->close();
    return $verified;
}

if (!isset($_SESSION['username'])) {
    respond(['success' => false, 'message' => 'Unauthorized. Please login.'], 401);
}

$approvalColumnsByUser = [
    'd01' => 'SINCHARGE',
    'd02' => 'SUPERVISOR',
    'd03' => 'BINCHARGE',
    'd04' => 'BMANAGER'
];
$approvalUserId = strtolower(trim((string)$_SESSION['username']));
$isApprovalAdmin = $approvalUserId === 'admin';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'message' => 'Use POST to saveBatch Approval.'], 405);
}

try {
    ensureDyeingBatchLineSchema($db);
    ensureDyeingBatchLineIdColumn($db, 'dyeing_batch_verification');
    ensureDyeingBatchLineIdColumn($db, 'dyeing_load');
    ensureDyeingBatchLineIdColumn($db, 'dyeing_unload');
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    ensureDyeingProcessColumns($db, 'knitting_batch_delivery');
    ensureDyeingProcessColumns($db, 'dyeing_batch_verification');
    ensureDyeingCountColumn($db, 'dyeing_batch_verification');
    ensureDyeingCountColumn($db, 'dyeing_unload');
} catch (Throwable $error) {
    respond(['success' => false, 'message' => 'Could not initialize verification process fields: ' . $error->getMessage()], 500);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    respond(['success' => false, 'message' => 'Invalid verification request.'], 400);
}

$action = isset($input['action']) && is_string($input['action']) ? $input['action'] : '';
$deliveryQuantitySql = dyeingProcessQuantitySql('d');
if ($action === 'update_decisions') {
    $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';
    $batchId = isset($input['batch_id']) && is_scalar($input['batch_id'])
        ? trim((string)$input['batch_id'])
        : '';
    $dcount = isset($input['dcount']) ? filter_var($input['dcount'], FILTER_VALIDATE_INT) : false;
    $decisions = isset($input['decisions']) && is_array($input['decisions'])
        ? $input['decisions']
        : [];
    $roleColumns = ['SINCHARGE', 'SUPERVISOR', 'BINCHARGE', 'BMANAGER'];

    if (!$isApprovalAdmin) {
        respond(['success' => false, 'message' => 'Only admin can edit all approval roles.'], 403);
    }
    if (!hash_equals('1122', $password)) {
        respond(['success' => false, 'message' => 'Incorrect verification password.'], 403);
    }
    if ($batchId === '' || strlen($batchId) > 30) {
        respond(['success' => false, 'message' => 'Invalid Batch Card.'], 400);
    }
    if ($dcount === false || $dcount < 1) {
        respond(['success' => false, 'message' => 'Invalid dyeing count. Refresh and try again.'], 400);
    }

    $failCount = 0;
    foreach ($roleColumns as $column) {
        if (!isset($decisions[$column]) || !in_array($decisions[$column], ['pass', 'fail'], true)) {
            respond(['success' => false, 'message' => 'Choose PASS or FAIL for all four roles.'], 400);
        }
        if ($decisions[$column] === 'fail') {
            $failCount++;
        }
    }
    $inEditTransaction = false;
    try {
        if (!$db->begin_transaction()) {
            throw new RuntimeException('Could not start role-decision transaction: ' . $db->error);
        }
        $inEditTransaction = true;
        $deliveryStmt = $db->prepare(
            'SELECT COUNT(DISTINCT ROLL) AS ROLL_COUNT
             FROM knitting_batch_delivery
             WHERE BCARD = ?'
        );
        if (!$deliveryStmt) {
            throw new RuntimeException('Could not prepare delivery roll count: ' . $db->error);
        }
        if (!$deliveryStmt->bind_param('s', $batchId) || !$deliveryStmt->execute()) {
            throw new RuntimeException('Could not count batch delivery rolls: ' . $deliveryStmt->error);
        }
        $deliveryCount = (int)$deliveryStmt->get_result()->fetch_assoc()['ROLL_COUNT'];
        $deliveryStmt->close();
        if ($deliveryCount === 0) {
            throw new RuntimeException('No delivery rolls were found for this Batch Card.');
        }

        $roleStmt = $db->prepare(
            "SELECT SINCHARGE, SUPERVISOR, BINCHARGE, BMANAGER
             FROM dyeing_batch_verification
             WHERE BCARD = ? AND DCOUNT = ?
             FOR UPDATE"
        );
        if (!$roleStmt) {
            throw new RuntimeException('Could not prepare verification lookup: ' . $db->error);
        }
        if (!$roleStmt->bind_param('si', $batchId, $dcount) || !$roleStmt->execute()) {
            throw new RuntimeException('Could not loadBatch Approval: ' . $roleStmt->error);
        }
        $verificationResult = $roleStmt->get_result();
        $verificationCount = 0;
        $hasVerifiedRoll = false;
        $editableDecisions = null;
        while ($verification = $verificationResult->fetch_assoc()) {
            $verificationCount++;
            foreach ($roleColumns as $column) {
                if (in_array($verification[$column], ['PASS', 'FAIL'], true)) {
                    $hasVerifiedRoll = true;
                }
            }
        }
        $roleStmt->close();
        if ($verificationCount === 0) {
            throw new RuntimeException('Verification records were not found for this Batch Card.');
        }
        if (!$hasVerifiedRoll) {
            throw new RuntimeException('At least one PASS or FAIL roll is required to edit this Batch Card.');
        }
        if (dyeingBatchHasRollVerification($db, $batchId, $dcount)) {
            throw new DomainException('Approval decisions are locked after Roll Verification has started.');
        }

        $roleValues = [];
        foreach ($roleColumns as $column) {
            $roleValues[] = strtoupper($decisions[$column]);
        }
        $previousCount = $dcount - 1;
        $insertMissingStmt = $db->prepare(
            "INSERT INTO dyeing_batch_verification (
                BUDAT, BCARD, BATCH_LINE_ID, ROLL, DCOUNT, PO_NUMBER, QTY, BODY_QTY, RIB_QTY, NECK_QTY,
                SONO, BUYER, STYLE, COLOR, DYMCNO,
                MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO,
                YTYPE, YCOUNT, YBRAND, CATEGORY, FT, SINCHARGE, SUPERVISOR, BINCHARGE,
                BMANAGER, DOP, DID, SILICON, NONSILICON, NWASH, EWASH, ENZYME,
                NONENZYME, PEACH, BRUSH, AOP, SOFTENER, NONSOFTENER, OTHERS,
                SHEARING, SINGEING, HEAT_SET
            )
            SELECT d.BUDAT, d.BCARD, d.BATCH_LINE_ID, d.ROLL, ?, d.PO_NUMBER, " . $deliveryQuantitySql . ",
                   d.BODY_QTY, d.RIB_QTY, d.NECK_QTY, d.SONO, d.BUYER,
                   d.STYLE, d.COLOR, d.DYMCNO, d.MCDIA, d.CUSTOMER, d.O_T, d.SL,
                   d.FTYPE, d.FGSM, d.FDIA, d.FEEDER_PLAN, d.LOT_NO, d.YTYPE,
                   d.YCOUNT, d.YBRAND, d.CATEGORY, d.FT, ?, ?, ?, ?, d.DOP, d.DID,
                   d.SILICON, d.NONSILICON, d.NWASH, d.EWASH, d.ENZYME,
                   d.NONENZYME, d.PEACH, d.BRUSH, d.AOP, d.SOFTENER,
                   d.NONSOFTENER, d.OTHERS, d.SHEARING, d.SINGEING, d.HEAT_SET
            FROM knitting_batch_delivery d
            LEFT JOIN dyeing_batch_verification v
                ON v.BCARD = d.BCARD AND v.BATCH_LINE_ID = d.BATCH_LINE_ID AND v.DCOUNT = ?
            WHERE d.BCARD = ? AND v.DBVTID IS NULL
              AND (
                  ? = 1 OR EXISTS (
                      SELECT 1
                      FROM dyeing_unload unloaded
                      WHERE unloaded.BCARD = d.BCARD
                        AND unloaded.BATCH_LINE_ID = d.BATCH_LINE_ID
                        AND unloaded.DCOUNT = ?
                  )
              )"
        );
        if (!$insertMissingStmt) {
            throw new RuntimeException('Could not prepare missing roll verification insert: ' . $db->error);
        }
        if (!$insertMissingStmt->bind_param(
            'issssisii',
            $dcount,
            $roleValues[0],
            $roleValues[1],
            $roleValues[2],
            $roleValues[3],
            $dcount,
            $batchId,
            $dcount,
            $previousCount
        ) || !$insertMissingStmt->execute()) {
            $error = $insertMissingStmt->error;
            $insertMissingStmt->close();
            throw new RuntimeException('Could not add missing roll verification: ' . $error);
        }
        $insertMissingStmt->close();

        $updateStmt = $db->prepare(
            'UPDATE dyeing_batch_verification
             SET SINCHARGE = COALESCE(?, SINCHARGE),
                 SUPERVISOR = COALESCE(?, SUPERVISOR),
                 BINCHARGE = COALESCE(?, BINCHARGE),
                 BMANAGER = COALESCE(?, BMANAGER)
             WHERE BCARD = ? AND DCOUNT = ?'
        );
        if (!$updateStmt) {
            throw new RuntimeException('Could not prepare role-decision update: ' . $db->error);
        }
        if (!$updateStmt->bind_param(
            'sssssi',
            $roleValues[0],
            $roleValues[1],
            $roleValues[2],
            $roleValues[3],
            $batchId,
            $dcount
        ) || !$updateStmt->execute()) {
            $error = $updateStmt->error;
            $updateStmt->close();
            throw new RuntimeException('Could not update role decisions: ' . $error);
        }
        $updateStmt->close();
        if (!$db->commit()) {
            throw new RuntimeException('Could not complete the role-decision update: ' . $db->error);
        }
        $inEditTransaction = false;
        respond([
            'success' => true,
            'message' => 'Role decisions saved for every roll in the Batch Card.',
            'roll_count' => $deliveryCount,
            'status' => count($roleColumns) - $failCount > $failCount ? 'pass' : 'fail'
        ]);
    } catch (DomainException $error) {
        if ($inEditTransaction) {
            $db->rollback();
        }
        respond(['success' => false, 'message' => $error->getMessage()], 409);
    } catch (Throwable $error) {
        if ($inEditTransaction) {
            $db->rollback();
        }
        respond(['success' => false, 'message' => $error->getMessage()], 500);
    }
}

if ($action === 'authorize_edit') {
    $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';
    $batchId = isset($input['batch_id']) && is_scalar($input['batch_id'])
        ? trim((string)$input['batch_id'])
        : '';
    $dcount = isset($input['dcount']) ? filter_var($input['dcount'], FILTER_VALIDATE_INT) : false;

    if (!$isApprovalAdmin) {
        respond(['success' => false, 'message' => 'Only admin can edit all approval roles.'], 403);
    }
    if (!hash_equals('1122', $password)) {
        respond(['success' => false, 'message' => 'Incorrect verification password.'], 403);
    }
    if ($batchId === '' || strlen($batchId) > 30) {
        respond(['success' => false, 'message' => 'Invalid Batch Card.'], 400);
    }
    if ($dcount === false || $dcount < 1) {
        respond(['success' => false, 'message' => 'Invalid dyeing count. Refresh and try again.'], 400);
    }

    try {
        $roleStmt = $db->prepare(
            "SELECT SINCHARGE, SUPERVISOR, BINCHARGE, BMANAGER
             FROM dyeing_batch_verification
             WHERE BCARD = ? AND DCOUNT = ?"
        );
        if (!$roleStmt) {
            throw new RuntimeException('Could not prepare verification lookup: ' . $db->error);
        }
        if (!$roleStmt->bind_param('si', $batchId, $dcount) || !$roleStmt->execute()) {
            throw new RuntimeException('Could not loadBatch Approval: ' . $roleStmt->error);
        }
        $verificationResult = $roleStmt->get_result();
        $verificationCount = 0;
        $hasVerifiedRoll = false;
        $roleColumns = ['SINCHARGE', 'SUPERVISOR', 'BINCHARGE', 'BMANAGER'];
        $editableDecisions = null;
        while ($verification = $verificationResult->fetch_assoc()) {
            $verificationCount++;
            $rowHasDecision = false;
            foreach (['SINCHARGE', 'SUPERVISOR', 'BINCHARGE', 'BMANAGER'] as $roleColumn) {
                if (in_array($verification[$roleColumn], ['PASS', 'FAIL'], true)) {
                    $hasVerifiedRoll = true;
                    $rowHasDecision = true;
                }
            }
            if ($rowHasDecision && $editableDecisions === null) {
                $editableDecisions = [];
                foreach ($roleColumns as $column) {
                    $editableDecisions[$column] = strtolower((string) $verification[$column]);
                }
            }
        }
        $roleStmt->close();
        if ($verificationCount === 0) {
            respond(['success' => false, 'message' => 'Verification records were not found for this Batch Card.'], 404);
        }
        if (!$hasVerifiedRoll) {
            respond(['success' => false, 'message' => 'At least one PASS or FAIL roll is required to edit this Batch Card.'], 409);
        }
        if (dyeingBatchHasRollVerification($db, $batchId, $dcount)) {
            respond(['success' => false, 'message' => 'Approval decisions are locked after Roll Verification has started.'], 409);
        }
        respond([
            'success' => true,
            'message' => 'Edit authorized for every roll in the Batch Card.',
            'decisions' => $editableDecisions
        ]);
    } catch (Throwable $error) {
        respond(['success' => false, 'message' => $error->getMessage()], 500);
    }
}

$batchIds = isset($input['batch_ids']) && is_array($input['batch_ids'])
    ? array_values(array_unique(array_filter(array_map(function ($batchId) {
        return is_string($batchId) || is_numeric($batchId) ? trim((string)$batchId) : '';
    }, $input['batch_ids']), function ($batchId) {
        return $batchId !== '';
    })))
    : [];
$decisions = isset($input['decisions']) && is_array($input['decisions'])
    ? $input['decisions']
    : [];

if (!$batchIds || count($batchIds) > 500) {
    respond(['success' => false, 'message' => 'No valid batch cards were provided.'], 400);
}
foreach ($batchIds as $batchId) {
    if (strlen($batchId) > 30) {
        respond(['success' => false, 'message' => 'A Batch Card number is too long.'], 400);
    }
}

$roleColumns = ['SINCHARGE', 'SUPERVISOR', 'BINCHARGE', 'BMANAGER'];
$validDecisions = ['pass', 'fail'];
foreach (array_keys($decisions) as $column) {
    if (!in_array($column, $roleColumns, true)) {
        respond(['success' => false, 'message' => 'An invalid approval role was provided.'], 400);
    }
}
if (!$isApprovalAdmin) {
    $currentApprovalColumn = $approvalColumnsByUser[$approvalUserId] ?? null;
    if ($currentApprovalColumn === null) {
        respond(['success' => false, 'message' => 'This account is not authorized to approve batches.'], 403);
    }
    if (count($decisions) !== 1 || !array_key_exists($currentApprovalColumn, $decisions)) {
        respond(['success' => false, 'message' => 'You can only submit the approval assigned to your account.'], 403);
    }
}
if (!$decisions) {
    respond(['success' => false, 'message' => 'Select at least one PASS or FAIL decision.'], 400);
}
foreach ($roleColumns as $column) {
    if (!array_key_exists($column, $decisions)) {
        continue;
    }
    if (!in_array($decisions[$column], $validDecisions, true)) {
        respond(['success' => false, 'message' => 'Role decisions must be PASS or FAIL.'], 400);
    }
}

$inTransaction = false;
try {
    $insertSql = "INSERT INTO dyeing_batch_verification (
        BUDAT, BCARD, BATCH_LINE_ID, ROLL, DCOUNT, PO_NUMBER, QTY, BODY_QTY, RIB_QTY, NECK_QTY,
        SONO, BUYER, STYLE, COLOR, DYMCNO,
        MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO,
        YTYPE, YCOUNT, YBRAND, CATEGORY, FT, SINCHARGE, SUPERVISOR, BINCHARGE,
        BMANAGER, DOP, DID, SILICON, NONSILICON, NWASH, EWASH, ENZYME,
        NONENZYME, PEACH, BRUSH, AOP, SOFTENER, NONSOFTENER, OTHERS,
        SHEARING, SINGEING, HEAT_SET
    )
    SELECT d.BUDAT, d.BCARD, d.BATCH_LINE_ID, d.ROLL, ?, d.PO_NUMBER, " . $deliveryQuantitySql . ",
           d.BODY_QTY, d.RIB_QTY, d.NECK_QTY, d.SONO, d.BUYER,
           d.STYLE, d.COLOR, d.DYMCNO, d.MCDIA, d.CUSTOMER, d.O_T, d.SL,
           d.FTYPE, d.FGSM, d.FDIA, d.FEEDER_PLAN, d.LOT_NO, d.YTYPE,
           d.YCOUNT, d.YBRAND, d.CATEGORY, d.FT, ?, ?, ?, ?, d.DOP, d.DID,
           d.SILICON, d.NONSILICON, d.NWASH, d.EWASH, d.ENZYME,
           d.NONENZYME, d.PEACH, d.BRUSH, d.AOP, d.SOFTENER,
           d.NONSOFTENER, d.OTHERS, d.SHEARING, d.SINGEING, d.HEAT_SET
    FROM knitting_batch_delivery d
    WHERE d.BCARD = ?
      AND NOT EXISTS (
          SELECT 1
          FROM dyeing_batch_verification v
          WHERE v.BCARD = d.BCARD AND v.BATCH_LINE_ID = d.BATCH_LINE_ID AND v.DCOUNT = ?
      )
      AND (
          ? = 1 OR EXISTS (
              SELECT 1
              FROM dyeing_unload unloaded
              WHERE unloaded.BCARD = d.BCARD
                AND unloaded.BATCH_LINE_ID = d.BATCH_LINE_ID
                AND unloaded.DCOUNT = ?
          )
      )";
    $insertStmt = $db->prepare($insertSql);
    if (!$insertStmt) {
        throw new RuntimeException('Could not prepare verification insert: ' . $db->error);
    }
    $currentCountStmt = $db->prepare(
        'SELECT COALESCE(MAX(DCOUNT), 0) AS DCOUNT
         FROM dyeing_batch_verification WHERE BCARD = ?'
    );
    $updateStmt = $db->prepare(
        'UPDATE dyeing_batch_verification
         SET SINCHARGE = COALESCE(?, SINCHARGE),
             SUPERVISOR = COALESCE(?, SUPERVISOR),
             BINCHARGE = COALESCE(?, BINCHARGE),
             BMANAGER = COALESCE(?, BMANAGER)
         WHERE BCARD = ? AND DCOUNT = ?'
    );
    $recordCountStmt = $db->prepare(
        'SELECT COUNT(*) AS ROW_COUNT
         FROM dyeing_batch_verification WHERE BCARD = ? AND DCOUNT = ?'
    );
    $statusStmt = $db->prepare(
        "SELECT COUNT(*) AS ROW_COUNT,
                SUM(CASE WHEN (
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'FAIL', 0)
                ) >= (
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'PASS', 0)
                ) AND (
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'PASS', 0)
                ) > 0 THEN 1 ELSE 0 END) AS FAILED_ROWS,
                SUM(CASE WHEN (
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'PASS', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'PASS', 0)
                ) > (
                    COALESCE(UPPER(TRIM(SINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(SUPERVISOR)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BINCHARGE)) = 'FAIL', 0) +
                    COALESCE(UPPER(TRIM(BMANAGER)) = 'FAIL', 0)
                ) THEN 1 ELSE 0 END) AS PASSED_ROWS
         FROM dyeing_batch_verification
         WHERE BCARD = ? AND DCOUNT = ?"
    );
    if (!$currentCountStmt || !$updateStmt || !$recordCountStmt || !$statusStmt) {
        $error = $db->error;
        if ($currentCountStmt) $currentCountStmt->close();
        if ($updateStmt) $updateStmt->close();
        if ($recordCountStmt) $recordCountStmt->close();
        if ($statusStmt) $statusStmt->close();
        $insertStmt->close();
        throw new RuntimeException('Could not prepare verification cycle statements: ' . $error);
    }

    if (!$db->begin_transaction()) {
        throw new RuntimeException('Could not start verification transaction: ' . $db->error);
    }
    $inTransaction = true;
    $savedCards = [];
    $batchStatuses = [];
    foreach ($batchIds as $batchId) {
        if (!$currentCountStmt->bind_param('s', $batchId) || !$currentCountStmt->execute()) {
            throw new RuntimeException('Could not determine dyeing count for ' . $batchId . ': ' . $currentCountStmt->error);
        }
        $currentCountRow = $currentCountStmt->get_result()->fetch_assoc();
        $dcount = max(1, (int) $currentCountRow['DCOUNT']);
        if (dyeingBatchHasRollVerification($db, $batchId, $dcount)) {
            throw new DomainException(
                'Batch ' . $batchId . ' cannot be changed because Roll Verification has already started.'
            );
        }

        $shiftIncharge = isset($decisions['SINCHARGE']) ? strtoupper($decisions['SINCHARGE']) : null;
        $supervisor = isset($decisions['SUPERVISOR']) ? strtoupper($decisions['SUPERVISOR']) : null;
        $batchIncharge = isset($decisions['BINCHARGE']) ? strtoupper($decisions['BINCHARGE']) : null;
        $batchManager = isset($decisions['BMANAGER']) ? strtoupper($decisions['BMANAGER']) : null;
        $previousCount = $dcount - 1;
        $insertStmt->bind_param(
            'issssisii',
            $dcount,
            $shiftIncharge,
            $supervisor,
            $batchIncharge,
            $batchManager,
            $batchId,
            $dcount,
            $dcount,
            $previousCount
        );
        if (!$insertStmt->execute()) {
            throw new RuntimeException('Could not save verification for ' . $batchId . ': ' . $insertStmt->error);
        }
        if (!$recordCountStmt->bind_param('si', $batchId, $dcount) || !$recordCountStmt->execute()) {
            throw new RuntimeException('Could not verify the current cycle for ' . $batchId . ': ' . $recordCountStmt->error);
        }
        $recordCount = (int) $recordCountStmt->get_result()->fetch_assoc()['ROW_COUNT'];
        if ($recordCount < 1) {
            throw new RuntimeException('No verification or delivery rows were found for Batch Card ' . $batchId . '.');
        }
        if (!$updateStmt->bind_param(
            'sssssi',
            $shiftIncharge,
            $supervisor,
            $batchIncharge,
            $batchManager,
            $batchId,
            $dcount
        ) || !$updateStmt->execute()) {
            throw new RuntimeException('Could not apply verification decisions for ' . $batchId . ': ' . $updateStmt->error);
        }
        if (!$statusStmt->bind_param('si', $batchId, $dcount) || !$statusStmt->execute()) {
            throw new RuntimeException('Could not determine approval status for ' . $batchId . ': ' . $statusStmt->error);
        }
        $statusRow = $statusStmt->get_result()->fetch_assoc();
        $passedRows = (int)($statusRow['PASSED_ROWS'] ?? 0);
        $failedRows = (int)($statusRow['FAILED_ROWS'] ?? 0);
        $batchStatuses[$batchId] = $failedRows > 0
            ? 'fail'
            : ($passedRows === $recordCount ? 'pass' : 'pending');
        $savedCards[] = $batchId;
    }

    $insertStmt->close();
    $currentCountStmt->close();
    $updateStmt->close();
    $recordCountStmt->close();
    $statusStmt->close();
    if (!$db->commit()) {
        throw new RuntimeException('Could not completeBatch Approval save: ' . $db->error);
    }
    $inTransaction = false;
    respond([
        'success' => true,
        'message' => 'Batch verification saved successfully.',
        'batch_ids' => $savedCards,
        'statuses' => $batchStatuses,
        'status' => $batchStatuses[$savedCards[0]] ?? 'pending'
    ]);
} catch (DomainException $error) {
    if ($inTransaction) {
        $db->rollback();
    }
    respond(['success' => false, 'message' => $error->getMessage()], 409);
} catch (Throwable $error) {
    if ($inTransaction) {
        $db->rollback();
    }
    respond(['success' => false, 'message' => $error->getMessage()], 500);
}
