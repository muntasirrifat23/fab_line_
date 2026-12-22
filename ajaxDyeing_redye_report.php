<?php
session_start();
require_once 'config.php';
require_once 'dyeing_process_fields.php';

header('Content-Type: application/json; charset=utf-8');

function respondDyeingRedyeReport($payload, $statusCode = 200)
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isset($_SESSION['username'])) {
    respondDyeingRedyeReport(['success' => false, 'message' => 'Unauthorized. Please login.'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respondDyeingRedyeReport(['success' => false, 'message' => 'Use GET to load the reprocess report.'], 405);
}

try {
    ensureDyeingCountColumn($db, 'dyeing_unload');
    ensureDyeingUnloadStatusColumns($db);
    ensureDyeingProcessColumns($db, 'dyeing_unload');
    ensureDyeingReprocessColumns($db, 'dyeing_unload');

    $selectFields = [
        't.BUDAT',
        't.BCARD',
        't.ROLL',
        't.FT',
        't.DCOUNT',
        't.PO_NUMBER',
        't.COLOR',
        't.BODY_QTY',
        't.RIB_QTY',
        't.NECK_QTY',
        "COALESCE(t.MCNO, '') AS MCNO",
        't.SONO',
        't.BUYER',
        't.STYLE',
        't.MCDIA',
        't.CUSTOMER',
        't.O_T',
        't.SL',
        't.FTYPE',
        't.FGSM',
        't.FDIA',
        't.YTYPE',
        't.YCOUNT',
        't.YBRAND',
        't.LOT_NO',
        "COALESCE(t.SHIFT, '') AS SHIFT",
        't.DYSTART AS START_TIME',
        't.DYEND AS END_TIME',
        "COALESCE(t.DOP, '') AS OPERATOR",
        "COALESCE(t.DID, '') AS OP_ID",
        't.REDYEING',
        't.FSTART',
        't.DR_OWASH',
        't.DR_EBP',
        't.DR_FT',
        't.DR_LW',
        't.DR_RD',
        't.DR_OTHERS'
    ];

    foreach (dyeingProcessFieldNames() as $field) {
        $selectFields[] = "COALESCE(t.`{$field}`, '') AS `{$field}`";
    }

    $sql = 'SELECT ' . implode(",\n       ", $selectFields) . '
            FROM `dyeing_unload` AS `t`
            WHERE COALESCE(t.REDYEING, 0) = 1
            ORDER BY t.BCARD, t.DCOUNT, t.DULTID';
    $result = $db->query($sql);
    if (!$result) {
        throw new RuntimeException('Could not query redye report data: ' . $db->error);
    }

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();

    respondDyeingRedyeReport([
        'success' => true,
        'count' => count($rows),
        'data' => $rows
    ]);
} catch (Throwable $error) {
    error_log('Could not load Dyeing Reprocess Report: ' . $error->getMessage());
    respondDyeingRedyeReport([
        'success' => false,
        'message' => 'Could not load reprocess data. Please try again or contact the administrator.'
    ], 500);
}
