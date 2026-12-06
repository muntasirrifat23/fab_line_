<?php
// ajaxDyeing_batch_split.php - Split a dyeing batch card into Part A and Part B
session_start();
require_once 'config.php';
require_once 'dyeing_process_fields.php';

header('Content-Type: application/json');

if (!isset($_SESSION['username'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Please login.']);
    exit;
}

try {
    ensureDyeingBatchLineSchema($db);
    ensureDyeingBatchLineIdColumn($db, 'dyeing_batch_verification');
    ensureDyeingBatchQuantityColumns($db);
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    ensureDyeingProcessColumns($db, 'knitting_batch_delivery');
    ensureDyeingBatchCreatorColumns($db);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not initialize Batch Split process fields: ' . $error->getMessage()]);
    exit;
}

function insertSplitRow($db, $budat, $batchCard, $row, $quantity) {
    $vPO_NUMBER = isset($row['PO_NUMBER']) ? $row['PO_NUMBER'] : null;
    try {
        $originalQuantity = dyeingProcessQuantity($row);
    } catch (InvalidArgumentException $error) {
        return ['ok' => false, 'error' => $error->getMessage()];
    }
    $ratio = $originalQuantity > 0 ? $quantity / $originalQuantity : 0;
    $vKQTY = isset($row['KQTY']) && is_numeric($row['KQTY']) ? round((float)$row['KQTY'] * $ratio, 3) : null;
    $vAQTY = isset($row['AQTY']) && is_numeric($row['AQTY']) ? round((float)$row['AQTY'] * $ratio, 3) : null;
    $vRQTY = round($quantity, 3);
    $vSONO = isset($row['SONO']) ? $row['SONO'] : null;
    $vSHIFT = isset($row['SHIFT']) ? $row['SHIFT'] : null;
    $vBUYER = isset($row['BUYER']) ? $row['BUYER'] : null;
    $vSTYLE = isset($row['STYLE']) ? $row['STYLE'] : null;
    $vCOLOR = isset($row['COLOR']) ? $row['COLOR'] : null;
    $vDYMCNO = isset($row['DYMCNO']) ? $row['DYMCNO'] : null;
    $vMCDIA = isset($row['MCDIA']) ? $row['MCDIA'] : null;
    $vCUSTOMER = isset($row['CUSTOMER']) ? $row['CUSTOMER'] : null;
    $vYTYPE = isset($row['YTYPE']) ? $row['YTYPE'] : null;
    $vYCOUNT = isset($row['YCOUNT']) ? $row['YCOUNT'] : null;
    $vYBRAND = isset($row['YBRAND']) ? $row['YBRAND'] : null;
    $vFT = isset($row['FT']) ? $row['FT'] : null;
    $vO_T = isset($row['O_T']) ? $row['O_T'] : null;
    $vSL = isset($row['SL']) ? $row['SL'] : null;
    $vFTYPE = isset($row['FTYPE']) ? $row['FTYPE'] : null;
    $vFGSM = isset($row['FGSM']) ? $row['FGSM'] : null;
    $vFDIA = isset($row['FDIA']) ? $row['FDIA'] : null;
    $vFEEDER_PLAN = isset($row['FEEDER_PLAN']) ? $row['FEEDER_PLAN'] : null;
    $vLOT_NO = isset($row['LOT_NO']) ? $row['LOT_NO'] : null;
    $vTPOINT = isset($row['TPOINT']) ? $row['TPOINT'] : null;
    $vDID = isset($row['DID']) ? $row['DID'] : null;
    $vDNAME = isset($row['DNAME']) ? $row['DNAME'] : null;
    $categoryQuantities = dyeingCategoryQuantityValues($vFT, $vRQTY);
    $processValues = [];
    foreach (dyeingBatchCardProcessFieldNames() as $processField) {
        $processValues[$processField] = isset($row[$processField]) ? $row[$processField] : '';
    }

    $stmt = $db->prepare(
        "INSERT INTO dyeing_batch_card
         (BUDAT, BCARD, PO_NUMBER, KQTY, AQTY, RQTY, BODY_QTY, RIB_QTY, NECK_QTY,
          SONO, SHIFT, BUYER, STYLE, COLOR, DYMCNO, MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA,
          FEEDER_PLAN, LOT_NO,
          YTYPE, YCOUNT, YBRAND, FT, TPOINT, SILICON, NONSILICON,
          NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH, AOP, SOFTENER,
          NONSOFTENER, OTHERS, SHEARING, SINGEING, HEAT_SET, DID, DNAME)
         VALUES (" . implode(',', array_fill(0, 46, '?')) . ")"
    );

    if (!$stmt) {
        return ['ok' => false, 'error' => 'Database prepare error: ' . $db->error];
    }

    $stmt->bind_param(
        str_repeat('s', 46),
        $budat,
        $batchCard,
        $vPO_NUMBER,
        $vKQTY,
        $vAQTY,
        $vRQTY,
        $categoryQuantities['BODY_QTY'],
        $categoryQuantities['RIB_QTY'],
        $categoryQuantities['NECK_QTY'],
        $vSONO,
        $vSHIFT,
        $vBUYER,
        $vSTYLE,
        $vCOLOR,
        $vDYMCNO,
        $vMCDIA,
        $vCUSTOMER,
        $vO_T,
        $vSL,
        $vFTYPE,
        $vFGSM,
        $vFDIA,
        $vFEEDER_PLAN,
        $vLOT_NO,
        $vYTYPE,
        $vYCOUNT,
        $vYBRAND,
        $vFT,
        $vTPOINT,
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
        $vDID,
        $vDNAME
    );

    if (!$stmt->execute()) {
        $err = $stmt->error;
        $stmt->close();
        return ['ok' => false, 'error' => 'Insert error for batch line ' . $row['DBCTID'] . ': ' . $err];
    }
    $lineId = (int)$stmt->insert_id;
    $stmt->close();
    return ['ok' => true, 'line_id' => $lineId];
}

function splitFinalVerificationCondition($alias) {
    $passCount = "(COALESCE({$alias}.SINCHARGE = 'PASS', 0) +
                   COALESCE({$alias}.SUPERVISOR = 'PASS', 0) +
                   COALESCE({$alias}.BINCHARGE = 'PASS', 0) +
                   COALESCE({$alias}.BMANAGER = 'PASS', 0))";
    $failCount = "(COALESCE({$alias}.SINCHARGE = 'FAIL', 0) +
                   COALESCE({$alias}.SUPERVISOR = 'FAIL', 0) +
                   COALESCE({$alias}.BINCHARGE = 'FAIL', 0) +
                   COALESCE({$alias}.BMANAGER = 'FAIL', 0))";

    return "({$passCount} > 0 OR {$failCount} > 0)";
}

$finalVerificationCondition = splitFinalVerificationCondition('v');

function splitHasFinalVerification($db, $card, $lock = false) {
    global $finalVerificationCondition;

    $sql = "SELECT 1
            FROM dyeing_batch_verification v
            WHERE v.BCARD = ?
              AND {$finalVerificationCondition}
            LIMIT 1";
    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Could not checkBatch Approval status: ' . $db->error);
    }
    $stmt->bind_param('s', $card);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException('Could not checkBatch Approval status: ' . $error);
    }
    $result = $stmt->get_result();
    $verified = $result->num_rows > 0;
    $stmt->close();
    return $verified;
}

$action = isset($_GET['action']) ? trim($_GET['action']) : '';
$deliveryQuantitySql = dyeingProcessQuantitySql('d');

switch ($action) {

    // List all non-split batch cards
    case 'list_cards':
        $result = mysqli_query($db,
            "SELECT d.BCARD, COUNT(DISTINCT d.ROLL) AS roll_count,
                    ROUND(SUM(CAST(" . $deliveryQuantitySql . " AS DECIMAL(12,2))), 2) AS total_qty
             FROM knitting_batch_delivery d
             WHERE d.BCARD NOT LIKE '%-%'
               AND NOT EXISTS (
                   SELECT 1
                   FROM dyeing_batch_verification v
                   WHERE v.BCARD = d.BCARD
                     AND {$finalVerificationCondition}
               )
             GROUP BY d.BCARD
             ORDER BY CAST(d.BCARD AS UNSIGNED) DESC");
        if (!$result) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . mysqli_error($db)]);
            exit;
        }
        $cards = [];
        while ($x = mysqli_fetch_assoc($result)) {
            $cards[] = $x;
        }
        echo json_encode(['success' => true, 'cards' => $cards]);
        exit;

    // Get one card's rolls
    case 'get_card':
        $card = isset($_GET['card']) ? trim($_GET['card']) : '';
        if ($card === '') {
            echo json_encode(['success' => false, 'message' => 'Card number is required']);
            exit;
        }
        try {
            if (splitHasFinalVerification($db, $card)) {
                http_response_code(404);
                echo json_encode([
                    'success' => false,
                    'message' => 'Batch card not found or already passed/failed inBatch Approval.'
                ]);
                exit;
            }
        } catch (RuntimeException $error) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }
        $stmt = $db->prepare(
            "SELECT ROLL, MAX(PO_NUMBER) AS PO_NUMBER,
                    SUM(BODY_QTY) AS BODY_QTY, SUM(RIB_QTY) AS RIB_QTY, SUM(NECK_QTY) AS NECK_QTY,
                    SUM(" . dyeingProcessQuantitySql() . ") AS EFFECTIVE_QTY, MAX(COLOR) AS COLOR,
                    MAX(SONO) AS SONO, MAX(BUYER) AS BUYER, MAX(STYLE) AS STYLE,
                    MAX(MCDIA) AS MCDIA, MAX(CUSTOMER) AS CUSTOMER, MAX(O_T) AS O_T,
                    MAX(SL) AS SL, MAX(FTYPE) AS FTYPE,
                    GROUP_CONCAT(DISTINCT FT ORDER BY FT SEPARATOR ', ') AS FT,
                    MAX(FGSM) AS FGSM, MAX(FDIA) AS FDIA, MAX(YTYPE) AS YTYPE,
                    MAX(YCOUNT) AS YCOUNT, MAX(YBRAND) AS YBRAND, MAX(SILICON) AS SILICON,
                    MAX(NONSILICON) AS NONSILICON, MAX(NWASH) AS NWASH, MAX(EWASH) AS EWASH,
                    MAX(ENZYME) AS ENZYME, MAX(NONENZYME) AS NONENZYME, MAX(PEACH) AS PEACH,
                    MAX(BRUSH) AS BRUSH, MAX(AOP) AS AOP, MAX(SOFTENER) AS SOFTENER,
                    MAX(NONSOFTENER) AS NONSOFTENER, MAX(OTHERS) AS OTHERS
             FROM knitting_batch_delivery
             WHERE BCARD = ?
             GROUP BY ROLL
             ORDER BY ROLL ASC"
        );
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $db->error]);
            exit;
        }
        $stmt->bind_param('s', $card);
        $stmt->execute();
        $result = $stmt->get_result();
        $rolls = [];
        $total = 0;
        while ($row = $result->fetch_assoc()) {
            $rolls[] = $row;
            $total += floatval($row['EFFECTIVE_QTY']);
        }
        echo json_encode([
            'success' => true,
            'card' => $card,
            'rolls' => $rolls,
            'total' => round($total, 2)
        ]);
        exit;

    // Perform the split
    case 'split':
        $splitTransactionStarted = false;
        try {
        $input = json_decode(file_get_contents('php://input'), true);
        $card = isset($input['card']) ? trim($input['card']) : '';
        $sel = isset($input['rolls_sel']) && is_array($input['rolls_sel']) ? $input['rolls_sel'] : [];

        if ($card === '' || count($sel) === 0) {
            echo json_encode(['success' => false, 'message' => 'Select a batch card and choose rolls to split']);
            exit;
        }

        try {
            if (splitHasFinalVerification($db, $card)) {
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Batch card not found or already passed/failed inBatch Approval.'
                ]);
                exit;
            }
        } catch (RuntimeException $error) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }

        $lineStmt = $db->prepare('SELECT * FROM dyeing_batch_card WHERE BCARD = ? ORDER BY DBCTID ASC');
        if (!$lineStmt) {
            echo json_encode(['success' => false, 'message' => 'Could not load batch fabric lines: ' . $db->error]);
            exit;
        }
        $lineStmt->bind_param('s', $card);
        if (!$lineStmt->execute()) {
            $error = $lineStmt->error;
            $lineStmt->close();
            echo json_encode(['success' => false, 'message' => 'Could not load batch fabric lines: ' . $error]);
            exit;
        }
        $lineResult = $lineStmt->get_result();
        $lineRows = [];
        $linesById = [];
        while ($row = $lineResult->fetch_assoc()) {
            $lineId = (int)$row['DBCTID'];
            $lineRows[] = $row;
            $linesById[$lineId] = $row;
        }
        $lineStmt->close();

        if (!$lineRows) {
            echo json_encode(['success' => false, 'message' => 'Batch card not found']);
            exit;
        }

        $selSet = [];
        foreach ($sel as $selectedRoll) {
            if (!is_string($selectedRoll) && !is_numeric($selectedRoll)) {
                echo json_encode(['success' => false, 'message' => 'Invalid roll number in split request.']);
                exit;
            }
            $selectedRoll = trim((string)$selectedRoll);
            if ($selectedRoll !== '') $selSet[$selectedRoll] = true;
        }

        $deliveryStmt = $db->prepare(
            'SELECT DBDTID, ROLL, BATCH_LINE_ID, FT, BODY_QTY, RIB_QTY, NECK_QTY
             FROM knitting_batch_delivery
             WHERE BCARD = ?
             ORDER BY DBDTID ASC'
        );
        if (!$deliveryStmt) {
            echo json_encode(['success' => false, 'message' => 'Could not load delivery roll lines: ' . $db->error]);
            exit;
        }
        $deliveryStmt->bind_param('s', $card);
        if (!$deliveryStmt->execute()) {
            $error = $deliveryStmt->error;
            $deliveryStmt->close();
            echo json_encode(['success' => false, 'message' => 'Could not load delivery roll lines: ' . $error]);
            exit;
        }
        $deliveryResult = $deliveryStmt->get_result();
        $deliveryRows = [];
        $allRolls = [];
        $selectedRolls = [];
        $remainingRolls = [];
        $selectedQtyByLine = [];
        $selSum = 0;
        $remSum = 0;
        $deliveryError = '';
        while ($row = $deliveryResult->fetch_assoc()) {
            $roll = trim((string)$row['ROLL']);
            $lineId = (int)$row['BATCH_LINE_ID'];
            if ($roll === '' || $lineId <= 0 || !isset($linesById[$lineId])) {
                $deliveryError = 'A delivery roll is missing its matching F/T batch line.';
                break;
            }
            try {
                $row['EFFECTIVE_QTY'] = dyeingProcessQuantity($row);
            } catch (InvalidArgumentException $error) {
                $deliveryError = $error->getMessage();
                break;
            }
            $row['ROLL'] = $roll;
            $row['BATCH_LINE_ID'] = $lineId;
            $deliveryRows[] = $row;
            $allRolls[$roll] = true;
            if (isset($selSet[$roll])) {
                $selectedRolls[$roll] = true;
                $selectedQtyByLine[$lineId] = ($selectedQtyByLine[$lineId] ?? 0) + $row['EFFECTIVE_QTY'];
                $selSum += $row['EFFECTIVE_QTY'];
            } else {
                $remainingRolls[$roll] = true;
                $remSum += $row['EFFECTIVE_QTY'];
            }
        }
        $deliveryStmt->close();
        if ($deliveryError !== '') {
            echo json_encode(['success' => false, 'message' => $deliveryError]);
            exit;
        }
        if (!$deliveryRows) {
            echo json_encode(['success' => false, 'message' => 'No delivery rolls were found for this batch card.']);
            exit;
        }
        if (count(array_diff_key($selSet, $allRolls)) > 0) {
            echo json_encode(['success' => false, 'message' => 'One or more selected rolls do not belong to this card.']);
            exit;
        }
        if (!$selectedRolls) {
            echo json_encode(['success' => false, 'message' => 'No selected roll matched this card']);
            exit;
        }
        if (!$remainingRolls) {
            echo json_encode(['success' => false, 'message' => 'Cannot split: all rolls of the card are selected. Keep at least one roll for part B.']);
            exit;
        }
        $selSum = round($selSum, 2);
        $remSum = round($remSum, 2);

        $cardA = $card . '-A';
        $cardB = $card . '-B';

        // Refuse if this card was already split
        $chk = mysqli_query($db, "SELECT COUNT(*) AS c FROM dyeing_batch_card WHERE BCARD IN ('" . mysqli_real_escape_string($db, $cardA) . "', '" . mysqli_real_escape_string($db, $cardB) . "')");
        if ($chk) {
            $crow = mysqli_fetch_assoc($chk);
            if ((int)$crow['c'] > 0) {
                echo json_encode(['success' => false, 'message' => 'This card was already split (' . $cardA . ' / ' . $cardB . ').']);
                exit;
            }
        }
        $deliveryCheck = $db->prepare("SELECT COUNT(*) AS c FROM knitting_batch_delivery WHERE BCARD IN (?, ?)");
        if (!$deliveryCheck) {
            echo json_encode(['success' => false, 'message' => 'Could not verify delivery cards: ' . $db->error]);
            exit;
        }
        $deliveryCheck->bind_param('ss', $cardA, $cardB);
        if (!$deliveryCheck->execute()) {
            $error = $deliveryCheck->error;
            $deliveryCheck->close();
            echo json_encode(['success' => false, 'message' => 'Could not verify delivery cards: ' . $error]);
            exit;
        }
        $deliveryCheckResult = $deliveryCheck->get_result();
        $deliveryCheckRow = $deliveryCheckResult->fetch_assoc();
        $deliveryCheck->close();
        if ((int)$deliveryCheckRow['c'] > 0) {
            echo json_encode(['success' => false, 'message' => 'This card was already split (' . $cardA . ' / ' . $cardB . ').']);
            exit;
        }

        $budat = date('Y-m-d');

        $db->autocommit(false);
        $splitTransactionStarted = true;
        $ok = true;
        $errorMsg = '';

        try {
            if (splitHasFinalVerification($db, $card, true)) {
                $db->rollback();
                $db->autocommit(true);
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'message' => 'Batch card not found or already passed/failed inBatch Approval.'
                ]);
                exit;
            }
        } catch (RuntimeException $error) {
            $db->rollback();
            $db->autocommit(true);
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            exit;
        }

        $lineIdsA = [];
        $lineIdsB = [];
        foreach ($lineRows as $lineRow) {
            $originalLineId = (int)$lineRow['DBCTID'];
            try {
                $originalQty = dyeingProcessQuantity($lineRow);
            } catch (InvalidArgumentException $error) {
                $ok = false;
                $errorMsg = $error->getMessage();
                break;
            }
            $partAQty = round((float)($selectedQtyByLine[$originalLineId] ?? 0), 3);
            if ($partAQty > $originalQty + 0.001) {
                $ok = false;
                $errorMsg = 'Delivered quantity exceeds the batch target for an F/T line.';
                break;
            }
            $partBQty = round(max(0, $originalQty - $partAQty), 3);

            if ($partAQty > 0) {
                $insertedLine = insertSplitRow($db, $budat, $cardA, $lineRow, $partAQty);
                if (!$insertedLine['ok']) {
                    $ok = false;
                    $errorMsg = $insertedLine['error'];
                    break;
                }
                $lineIdsA[$originalLineId] = $insertedLine['line_id'];
            }
            if ($partBQty > 0) {
                $insertedLine = insertSplitRow($db, $budat, $cardB, $lineRow, $partBQty);
                if (!$insertedLine['ok']) {
                    $ok = false;
                    $errorMsg = $insertedLine['error'];
                    break;
                }
                $lineIdsB[$originalLineId] = $insertedLine['line_id'];
            }
        }

        if ($ok && (!$lineIdsA || !$lineIdsB)) {
            $ok = false;
            $errorMsg = 'The selected rolls do not leave valid F/T lines in both split batches.';
        }

        // Remove the original card
        if ($ok) {
            $dl = $db->prepare("DELETE FROM dyeing_batch_card WHERE BCARD = ?");
            $dl->bind_param('s', $card);
            if (!$dl->execute()) {
                $ok = false;
                $errorMsg = 'Delete original card error: ' . $dl->error;
            }
            $dl->close();
        }

        // Copy delivery rows to the split cards before removing the original rows.
        if ($ok) {
            $deliveryCopyQuantitySql = dyeingProcessQuantitySql('delivery');
            $deliveryInsert = $db->prepare(
                "INSERT INTO knitting_batch_delivery
                 (BUDAT, BCARD, BATCH_LINE_ID, ROLL, PO_NUMBER, QTY, BODY_QTY, RIB_QTY, NECK_QTY,
                  SONO, BUYER, STYLE, COLOR, DYMCNO,
                  MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA, FEEDER_PLAN, LOT_NO,
                  YTYPE, YCOUNT, YBRAND, CATEGORY, FT, DOP, DID, SILICON, NONSILICON,
                  NWASH, EWASH, ENZYME, NONENZYME, PEACH, BRUSH, AOP, SOFTENER,
                  NONSOFTENER, OTHERS, SHEARING, SINGEING, HEAT_SET)
                 SELECT delivery.BUDAT, ?, ?, delivery.ROLL, delivery.PO_NUMBER, " . $deliveryCopyQuantitySql . ",
                        delivery.BODY_QTY, delivery.RIB_QTY, delivery.NECK_QTY,
                        SONO, BUYER, STYLE, COLOR,
                        DYMCNO, MCDIA, CUSTOMER, O_T, SL, FTYPE, FGSM, FDIA,
                        FEEDER_PLAN, LOT_NO, YTYPE, YCOUNT, YBRAND, CATEGORY, FT, DOP,
                        DID, SILICON, NONSILICON, NWASH, EWASH, ENZYME, NONENZYME,
                        PEACH, BRUSH, AOP, SOFTENER, NONSOFTENER, OTHERS,
                        SHEARING, SINGEING, HEAT_SET
                 FROM knitting_batch_delivery AS delivery
                 WHERE delivery.DBDTID = ?"
            );
            if (!$deliveryInsert) {
                $ok = false;
                $errorMsg = 'Delivery row insert prepare error: ' . $db->error;
            } else {
                $deliveryCard = '';
                $deliveryLineId = 0;
                $deliveryId = 0;
                $deliveryInsert->bind_param('sii', $deliveryCard, $deliveryLineId, $deliveryId);
                $expectedDeliveryRows = count($deliveryRows);
                $insertedDeliveryRows = 0;
                foreach ($deliveryRows as $deliveryRow) {
                    $originalLineId = (int)$deliveryRow['BATCH_LINE_ID'];
                    if (isset($selectedRolls[$deliveryRow['ROLL']])) {
                        $deliveryCard = $cardA;
                        $deliveryLineId = isset($lineIdsA[$originalLineId]) ? $lineIdsA[$originalLineId] : 0;
                    } else {
                        $deliveryCard = $cardB;
                        $deliveryLineId = isset($lineIdsB[$originalLineId]) ? $lineIdsB[$originalLineId] : 0;
                    }
                    $deliveryId = (int)$deliveryRow['DBDTID'];
                    if ($deliveryLineId <= 0) {
                        $ok = false;
                        $errorMsg = 'Could not map delivery roll ' . $deliveryRow['ROLL'] . ' to its split F/T line.';
                        break;
                    }
                    if (!$deliveryInsert->execute()) {
                        $ok = false;
                        $errorMsg = 'Delivery row insert error for roll ' . $deliveryRow['ROLL'] . ': ' . $deliveryInsert->error;
                        break;
                    }
                    if ($deliveryInsert->affected_rows !== 1) {
                        $ok = false;
                        $errorMsg = 'Delivery row was not found for original batch ' . $card . ', roll ' . $deliveryRow['ROLL'] . '.';
                        break;
                    }
                    $insertedDeliveryRows += $deliveryInsert->affected_rows;
                }
                $deliveryInsert->close();

                if ($ok && $insertedDeliveryRows !== $expectedDeliveryRows) {
                    $ok = false;
                    $errorMsg = 'Not all split delivery rows were inserted.';
                }

                if ($ok) {
                    $deliveryDelete = $db->prepare("DELETE FROM knitting_batch_delivery WHERE BCARD = ?");
                    if (!$deliveryDelete) {
                        $ok = false;
                        $errorMsg = 'Original delivery row delete prepare error: ' . $db->error;
                    } else {
                        $deliveryDelete->bind_param('s', $card);
                        if (!$deliveryDelete->execute()) {
                            $ok = false;
                            $errorMsg = 'Original delivery row delete error: ' . $deliveryDelete->error;
                        } elseif ($deliveryDelete->affected_rows !== $expectedDeliveryRows) {
                            $ok = false;
                            $errorMsg = 'Original delivery rows changed during split; no changes were saved.';
                        }
                        $deliveryDelete->close();
                    }
                }
            }
        }

        if ($ok) {
            if (!$db->commit()) {
                $ok = false;
                $errorMsg = 'Could not commit the batch split: ' . $db->error;
            } else {
                echo json_encode([
                    'success' => true,
                    'message' => 'Batch card ' . $card . ' split into ' . $cardA . ' (' . count($selectedRolls) . ' roll(s), F/T quantity ' . number_format($selSum, 2) . ') and ' . $cardB . ' (' . count($remainingRolls) . ' roll(s), F/T quantity ' . number_format($remSum, 2) . ').'
                ]);
            }
        }

        if (!$ok) {
            $db->rollback();
            echo json_encode(['success' => false, 'message' => $errorMsg !== '' ? $errorMsg : 'Database error during split']);
        }
        $db->autocommit(true);
        $splitTransactionStarted = false;
        } catch (Throwable $error) {
            if ($splitTransactionStarted) {
                $db->rollback();
                $db->autocommit(true);
            }
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'message' => 'Batch split failed: ' . $error->getMessage()
            ]);
        }
        exit;

    default:
        echo json_encode(['success' => false, 'message' => 'Unknown action: ' . htmlspecialchars($action)]);
        exit;
}
?>