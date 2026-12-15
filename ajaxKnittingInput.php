<?php
include 'config.php';

header('Content-Type: application/json');

$booking = trim($_GET['booking'] ?? $_GET['po_number'] ?? $_GET['po'] ?? $_GET['sono'] ?? $_GET['search'] ?? $_POST['booking'] ?? $_POST['po_number'] ?? $_POST['po'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$pageSize = 500;

$conditions = [];
if ($booking !== '') {
    $b = mysqli_real_escape_string($db, $booking);
    $conditions[] = "(PO_NUMBER LIKE '%$b%' OR SONO LIKE '%$b%' OR BUYER LIKE '%$b%' OR STYLE LIKE '%$b%')";
}

$where = '';
if (count($conditions) > 0) {
    $where = 'WHERE ' . implode(' AND ', $conditions);
}

$countResult = mysqli_query($db, "SELECT COUNT(*) AS total_count FROM knitting_input $where");
if (!$countResult) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => mysqli_error($db)]);
    mysqli_close($db);
    exit;
}

$countRow = mysqli_fetch_assoc($countResult);
$totalCount = (int)$countRow['total_count'];
$totalPages = (int)ceil($totalCount / $pageSize);
$page = $totalPages > 0 ? min($page, $totalPages) : 1;
$offset = ($page - 1) * $pageSize;

$query = "SELECT BUDAT, PO_NUMBER, SONO, BUYER, STYLE, COLOR, CUSTOMER, QTY,
                 FINISH_GSM, FINISH_DIA, OPEN_TUBE, FABRICS_TYPE, YARN_TYPE,
                 KNIT_MATERIAL_CODE, KNIT_M_DESCRIPTION
          FROM knitting_input $where
          ORDER BY KITID DESC
          LIMIT $pageSize OFFSET $offset";
$result = mysqli_query($db, $query);

if (!$result) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => mysqli_error($db)]);
    mysqli_close($db);
    exit;
}

$data = [];
while ($row = mysqli_fetch_assoc($result)) {
    $data[] = $row;
}

echo json_encode([
    'success' => true,
    'count' => count($data),
    'page' => $page,
    'page_size' => $pageSize,
    'total_count' => $totalCount,
    'total_pages' => $totalPages,
    'has_more' => $page < $totalPages,
    'data' => $data
]);

mysqli_close($db);
?>