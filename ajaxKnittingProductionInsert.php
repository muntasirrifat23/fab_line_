<?php
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

header('Content-Type: application/json; charset=utf-8');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

set_exception_handler(function ($e) {
    error_log('Knitting production insert error: ' . $e->getMessage());
    if (ob_get_length()) {
        ob_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'success' => false,
        'message' => 'Server error while saving production.'
    ]);
    exit;
});

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once "config.php";
require_once "quantity_precision.php";

if (!$db) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed."
    ]);
    exit;
}

if (!isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized. Please login."
    ]);
    exit;
}

try {
    ensureThreeDecimalQuantity($db, 'knitting_production', 'PQTY');
    ensureStringValueColumn($db, 'knitting_production', 'SL_VDQ');
} catch (Throwable $error) {
    error_log('Unable to prepare knitting production storage: ' . $error->getMessage());
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Unable to prepare production storage."
    ]);
    exit;
}

mysqli_set_charset($db, "utf8");
$raw=file_get_contents("php://input");
$data=json_decode($raw,true);

if(!is_array($data)){
    $data=$_POST;
}

$data=array_change_key_case((array)$data,CASE_LOWER);
$isScaleSource = isset($data['scale_source']) &&
    ($data['scale_source'] === true || $data['scale_source'] === 1 ||
        $data['scale_source'] === '1' || $data['scale_source'] === 'true');

if (empty($_SESSION['knitting_production_manual_entry_authorized']) && !$isScaleSource) {
    http_response_code(403);
    echo json_encode([
        "success" => false,
        "message" => "Unlock manual entry before saving production."
    ]);
    exit;
}

function val($name){
    global $data;
    return trim((string)($data[$name] ?? ""));
}

$lot_no = val("lot_no");
$yarn_brand = val("yarn_brand");
$knitcard = val("knitcard");

$booking      = val("booking");
$sono         = val("sono");
$mcno         = val("mcno");
$mc_dia       = val("mc_dia");
$buyer        = val("buyer");
$style        = val("style");
$yarn_type    = val("yarn_type");
$yarn_count   = val("yarn_count");
$fabrics_type = val("fabrics_type");
$finish_gsm   = val("finish_gsm");
$finish_dia   = val("finish_dia");
$open_tube    = val("open_tube");
$color        = val("color");
$sl_vdq       = val("sl_vdq");
$customer     = val("customer");
$feeder_plan  = val("feeder_plan");
$category     = val("category");
$knit_material_code = val("knit_material_code");
$knit_m_des   = val("knit_m_desc") ? val("knit_m_desc") : val("knit_m_description");
$pqtyRaw      = val("pqty");
$pqty         = is_numeric($pqtyRaw) ? (float) $pqtyRaw : 0.0;

// Normalize numeric fields for strict SQL modes
$sl_vdq = ($sl_vdq !== '' && is_numeric($sl_vdq)) ? number_format((float)$sl_vdq, 2, '.', '') : '0.00';

if ($pqty <= 0 || !is_finite($pqty) || !preg_match('/^(?:\d+(?:\.\d{1,3})?|\.\d{1,3})$/', $pqtyRaw)) {
    echo json_encode([
        "success" => false,
        "message" => "Production Qty must be a positive number with up to 3 decimal places."
    ]);
    exit;
}
$pqtyForInsert = number_format($pqty, 3, '.', '');

$rollRes = mysqli_query($db, "SELECT COALESCE(MAX(CAST(ROLL AS UNSIGNED)), 3000000000) AS max_roll FROM knitting_production");
$rollRow = mysqli_fetch_assoc($rollRes);
$roll = intval($rollRow['max_roll']) + 1;

if ($roll < 3000000001) {
    $roll = 3000000001;
}

//========================
// QTY AVAILABILITY CHECK (remaining = card QTY - produced)
//========================

if ($knitcard !== '') {

    $cardStmt = mysqli_prepare($db, "SELECT IFNULL(QTY,0) AS q FROM knit_card WHERE TRIM(KNITCARD) = ? LIMIT 1");
    mysqli_stmt_bind_param($cardStmt, "s", $knitcard);
    mysqli_stmt_execute($cardStmt);
    $cardRes = mysqli_stmt_get_result($cardStmt);
    $cardRow = mysqli_fetch_assoc($cardRes);
    mysqli_stmt_close($cardStmt);

    if ($cardRow) {

        $origQty = floatval($cardRow['q']);

        $prodStmt = mysqli_prepare($db, "SELECT COALESCE(SUM(PQTY),0) AS produced FROM knitting_production WHERE TRIM(KNITCARD) = ?");
        mysqli_stmt_bind_param($prodStmt, "s", $knitcard);
        mysqli_stmt_execute($prodStmt);
        $prodRes = mysqli_stmt_get_result($prodStmt);
        $prodRow = mysqli_fetch_assoc($prodRes);
        mysqli_stmt_close($prodStmt);

        $remaining = round($origQty - (float) $prodRow['produced'], 3);

        if ($remaining <= 0) {
            echo json_encode([
                "success" => false,
                "message" => "QTY not available! Remaining qty is 0 for this Knit Card.",
                "qty_not_available" => true
            ]);
            exit;
        }

        if ($pqty > $remaining) {
            echo json_encode([
                "success" => false,
                "message" => "Scale QTY (" . number_format($pqty, 3, '.', '') . ") exceeds remaining QTY (" . number_format($remaining, 3, '.', '') . ").",
                "exceeds_remaining" => true
            ]);
            exit;
        }
    }
}

date_default_timezone_set('Asia/Dhaka');

$uid   = val("uid");
$uname = val("uname");

if ($uid === '') {
    $uid = isset($_SESSION['operator_id']) ? trim($_SESSION['operator_id']) : (isset($_SESSION['username']) ? trim($_SESSION['username']) : '');
}

if ($uname === '') {
    $uname = isset($_SESSION['operator_name']) ? trim($_SESSION['operator_name']) : (isset($_SESSION['username']) ? trim($_SESSION['username']) : '');
}

$bdHour = (int)date('G');
if ($bdHour >= 6 && $bdHour < 14) {
    $shift = 'A';
} elseif ($bdHour >= 14 && $bdHour < 22) {
    $shift = 'B';
} else {
    $shift = 'C';
}

$budat = date('Y-m-d');
$sql = "SELECT PID FROM knitting_production WHERE ROLL=?";
$stmt = mysqli_prepare($db, $sql);

mysqli_stmt_bind_param($stmt, "s", $roll);
mysqli_stmt_execute($stmt);
$result = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($result) > 0) {
    mysqli_stmt_close($stmt);

    echo json_encode([
        "success" => false,
        "message" => "Already production done. Scan another roll.",
        "duplicate" => true
    ]);
    exit;
}

mysqli_stmt_close($stmt);

 $sql = "INSERT INTO knitting_production
(
BUDAT,
ROLL,
KNITCARD,
PO_NUMBER,
PQTY,
SONO,
BUYER,
STYLE,
COLOR,
MCNO,
MC_DIA,
CUSTOMER,
SHIFT,
YARN_TYPE,
YARN_COUNT,
FABRICS_TYPE,
FINISH_GSM,
FINISH_DIA,
OPEN_TUBE,
SL_VDQ,
FEEDER_PLAN,
LOT_NO,
YBRAND,
`CATEGORY`,
KNIT_MATERIAL_CODE,
KNIT_M_DES,
UNAME,
UID
)
VALUES
(
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?,
    ?
)";

$stmt = mysqli_prepare($db,$sql);
if(!$stmt){
    echo json_encode([
        "success"=>false,
        "message"=>mysqli_error($db)
    ]);
    exit;
}

mysqli_stmt_bind_param(
    $stmt,
    "ssssssssssssssssssssssssssss",

    $budat,
    $roll,
    $knitcard,
    $booking,
    $pqtyForInsert,
    $sono,
    $buyer,
    $style,
    $color,
    $mcno,
    $mc_dia,
    $customer,
    $shift,
    $yarn_type,
    $yarn_count,
    $fabrics_type,
    $finish_gsm,
    $finish_dia,
    $open_tube,
    $sl_vdq,
    $feeder_plan,
    $lot_no,
    $yarn_brand,
    $category,
    $knit_material_code,
    $knit_m_des,
    $uname,
    $uid
);

if(!mysqli_stmt_execute($stmt)){
    echo json_encode([
        "success"=>false,
        "message"=>"Insert Failed : ".mysqli_stmt_error($stmt)
    ]);
    mysqli_stmt_close($stmt);
    exit;
}

$newPID = mysqli_insert_id($db);
mysqli_stmt_close($stmt);
ob_clean();

echo json_encode([
    "success" => true,
    "message" => "Production Saved Successfully.",
    "pid" => $newPID,
    "roll" => $roll,
    "booking" => $booking,
    "pqty" => $pqty
]);

exit;
