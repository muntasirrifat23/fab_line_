<?php
include 'config.php';

header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

if (isset($_POST['action']) && $_POST['action'] === 'update_program') {
    if (empty($_SESSION['username'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Login required.']);
        mysqli_close($db);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'POST request expected.']);
        mysqli_close($db);
        exit;
    }

    $programId = filter_var($_POST['kptid'] ?? null, FILTER_VALIDATE_INT);
    $submittedFields = $_POST['fields'] ?? null;
    if (!$programId || $programId < 1 || !is_array($submittedFields) || !$submittedFields) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'A valid program and at least one changed field are required.']);
        mysqli_close($db);
        exit;
    }

    $editableFields = [
        'O_T' => 's',
        'FGSM' => 's',
        'FDIA' => 's',
        'FTYPE' => 's',
        'YTYPE' => 's',
        'YCOUNT' => 's',
        'YBRAND' => 's',
        'SL' => 's',
        'MCDIA' => 's',
        'LOT' => 's'
    ];
    $updates = [];
    $types = '';
    $values = [];

    foreach ($submittedFields as $field => $value) {
        if (!isset($editableFields[$field]) || !is_scalar($value)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'An invalid program field was submitted.']);
            mysqli_close($db);
            exit;
        }

        $value = trim((string) $value);
        $updates[] = '`' . $field . '` = ?';
        $types .= $editableFields[$field];
        $values[] = $value;
    }

    $sql = 'UPDATE knitting_program SET ' . implode(', ', $updates) . ' WHERE KPTID = ?';
    $types .= 'i';
    $values[] = $programId;
    try {
        $stmt = mysqli_prepare($db, $sql);
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare knitting program report update: ' . mysqli_error($db));
        }

        $bindArguments = [$types];
        foreach ($values as &$value) {
            $bindArguments[] = &$value;
        }
        unset($value);
        if (!call_user_func_array([$stmt, 'bind_param'], $bindArguments) || !mysqli_stmt_execute($stmt)) {
            throw new RuntimeException('Unable to update knitting program report record ' . $programId . ': ' . mysqli_stmt_error($stmt));
        }

        $affectedRows = mysqli_stmt_affected_rows($stmt);
        mysqli_stmt_close($stmt);
    } catch (mysqli_sql_exception $error) {
        if (isset($stmt) && $stmt instanceof mysqli_stmt) {
            mysqli_stmt_close($stmt);
        }
        error_log('Unable to update knitting program report record ' . $programId . ': ' . $error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to save program changes. Check the values and try again.']);
        mysqli_close($db);
        exit;
    } catch (RuntimeException $error) {
        if (isset($stmt) && $stmt instanceof mysqli_stmt) {
            mysqli_stmt_close($stmt);
        }
        error_log($error->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to save program changes. Check the values and try again.']);
        mysqli_close($db);
        exit;
    }

    if ($affectedRows < 0) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to confirm the saved program changes.']);
        mysqli_close($db);
        exit;
    }
    if ($affectedRows === 0) {
        $existsStmt = mysqli_prepare($db, 'SELECT KPTID FROM knitting_program WHERE KPTID = ? LIMIT 1');
        if (!$existsStmt || !mysqli_stmt_bind_param($existsStmt, 'i', $programId) || !mysqli_stmt_execute($existsStmt)) {
            if ($existsStmt) mysqli_stmt_close($existsStmt);
            error_log('Unable to verify knitting program report record ' . $programId . ' after update.');
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Unable to confirm the saved program changes.']);
            mysqli_close($db);
            exit;
        }
        $existsResult = mysqli_stmt_get_result($existsStmt);
        $recordExists = $existsResult && mysqli_num_rows($existsResult) > 0;
        if ($existsResult) mysqli_free_result($existsResult);
        mysqli_stmt_close($existsStmt);
        if (!$recordExists) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'This knitting program no longer exists. Reload the report and try again.']);
            mysqli_close($db);
            exit;
        }
    }

    echo json_encode(['success' => true, 'message' => 'Program changes saved successfully.']);
    mysqli_close($db);
    exit;
}

$booking = isset($_GET['booking']) ? trim($_GET['booking']) : '';

$conditions = [];
if ($booking !== '') {
    $b = mysqli_real_escape_string($db, $booking);
    $conditions[] = "(PROGRAM_NO LIKE '%$b%' OR PO_NUMBER LIKE '%$b%')";
}
 
$where = '';
if (count($conditions) > 0) $where = 'WHERE ' . implode(' AND ', $conditions);

$query = "SELECT * FROM knitting_program $where ORDER BY KPTID DESC";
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

echo json_encode(['success' => true, 'count' => count($data), 'data' => $data]);

mysqli_close($db);

?>