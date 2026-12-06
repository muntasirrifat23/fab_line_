<?php
include 'config.php';
require_once 'dyeing_process_fields.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized. Please login.'], JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    ensureDyeingBatchLineSchema($db);
    ensureDyeingBatchQuantityColumns($db);
    ensureDyeingFTColumn($db, 'dyeing_batch_card');
    ensureDyeingProcessColumns($db, 'dyeing_batch_card');
    ensureDyeingBatchCreatorColumns($db);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    mysqli_close($db);
    exit;
}

$batchCard = isset($_GET['batch']) ? trim($_GET['batch']) : '';

if ($batchCard === '') {
    http_response_code(400);
    echo json_encode(
        ['success' => false, 'error' => 'A Batch Card number is required for printing.'],
        JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$selectFields = [
    '`BUDAT`', '`PO_NUMBER`', '`SONO`', '`BUYER`', '`STYLE`', '`COLOR`',
    '`FT`', '`BODY_QTY`', '`RIB_QTY`', '`NECK_QTY`', '`DYMCNO` AS `MCNO`',
    '`MCDIA`', '`SL`', '`FTYPE`', '`FGSM`', '`FDIA`', '`YCOUNT`', '`LOT_NO`'
];
foreach (dyeingProcessFieldNames() as $field) {
    $selectFields[] = '`' . $field . '`';
}

try {
    $query = 'SELECT ' . implode(', ', $selectFields) . '
              FROM `dyeing_batch_card`
              WHERE TRIM(`BCARD`) = ?
              ORDER BY `DBCTID` ASC';
    $stmt = $db->prepare($query);
    if (!$stmt) {
        throw new RuntimeException('Could not prepare batch card details: ' . $db->error);
    }
    if (!$stmt->bind_param('s', $batchCard) || !$stmt->execute()) {
        throw new RuntimeException('Could not load batch card details: ' . $stmt->error);
    }
    $result = $stmt->get_result();
    if (!$result) {
        throw new RuntimeException('Could not read batch card details: ' . $stmt->error);
    }

    $data = [];
    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
    }
    $result->free();
    $stmt->close();
    echo json_encode([
        'success' => true,
        'count' => count($data),
        'data' => $data
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    if (isset($stmt) && $stmt instanceof mysqli_stmt) {
        $stmt->close();
    }
    error_log('Could not load dyeing batch card for printing: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Could not load batch card details for printing: ' . $error->getMessage()
    ], JSON_INVALID_UTF8_SUBSTITUTE);
}

$db->close();
?>