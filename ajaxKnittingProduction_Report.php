<?php
include 'config.php';

header('Content-Type: application/json');

$search = isset($_GET['search']) ? trim($_GET['search']) : '';

$conditions = [];

if ($search !== '') {

    $s = mysqli_real_escape_string($db, $search);

    $conditions[] = "(
        ROLL LIKE '%$s%' 
        OR PO_NUMBER LIKE '%$s%'
        OR SONO LIKE '%$s%'
        OR MCNO LIKE '%$s%'
    )";
}

$where = '';

if (count($conditions) > 0) {
    $where = 'WHERE ' . implode(' AND ', $conditions);
}


$query = "SELECT p.*, 
                 COALESCE(
                     NULLIF(TRIM(p.YBRAND), ''),
                     (SELECT NULLIF(TRIM(k.YBRAND), '')
                        FROM knit_card k
                       WHERE TRIM(k.KNITCARD) = TRIM(p.KNITCARD)
                       LIMIT 1)
                 ) AS YBRAND,
                 COALESCE(
                     (SELECT NULLIF(TRIM(k.LOT), '')
                        FROM knit_card k
                       WHERE TRIM(k.KNITCARD) = TRIM(p.KNITCARD)
                       LIMIT 1),
                     NULLIF(TRIM(p.LOT_NO), '')
                 ) AS YARN_LOT,
                 (SELECT NULLIF(TRIM(k.SL), '')
                    FROM knit_card k
                   WHERE TRIM(k.KNITCARD) = TRIM(p.KNITCARD)
                   LIMIT 1) AS CARD_SL_VDQ
          FROM knitting_production p 
          $where 
          ORDER BY p.PID DESC";


$result = mysqli_query($db, $query);


if (!$result) {

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'error' => mysqli_error($db)
    ]);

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
    'data' => $data
]);


mysqli_close($db);

?>