<?php 
session_start();
include('config.php');

$username = "";
$errors = array(); 

// LOGIN USER
if (isset($_POST['login_user'])) {
    $username = isset($_POST['username']) && is_string($_POST['username']) ? trim($_POST['username']) : '';
    $password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';
    
    if (empty($username)) {
        echo "Username is required";
        exit();
    }
    if (empty($password)) {
        echo "Password is required";
        exit();
    }

    // Finishing operators are a separate login role, even when the ID also exists in users.
    $finishingQuery = $db->prepare(
        'SELECT FN_OP_ID
         FROM finishing_operator
         WHERE FN_OP_ID = ? AND FN_OP_PASSWORD = ?
         LIMIT 1'
    );
    if (!$finishingQuery) {
        error_log('Could not prepare finishing operator login query: ' . $db->error);
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $finishingPassword = md5($password);
    $finishingQuery->bind_param('ss', $username, $finishingPassword);
    if (!$finishingQuery->execute()) {
        error_log('Could not execute finishing operator login query: ' . $finishingQuery->error);
        $finishingQuery->close();
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $finishingResults = $finishingQuery->get_result();
    if ($finishingResults && $finishingResults->num_rows === 1) {
        $finishingData = $finishingResults->fetch_assoc();
        $_SESSION['username'] = $finishingData['FN_OP_ID'];
        $_SESSION['user_name'] = $finishingData['FN_OP_ID'];
        $_SESSION['user_id'] = $finishingData['FN_OP_ID'];
        $_SESSION['user_type'] = 'finishing_operator';
        $_SESSION['finishing_operator_id'] = $finishingData['FN_OP_ID'];
        $_SESSION['success'] = 'You are now logged in as finishing operator';
        $_SESSION['expire_time'] = time() + 60000;
        $finishingQuery->close();
        echo 'OK';
        exit();
    }
    $finishingQuery->close();

    // Knitting department users use their own account table.
    $knittingUserQuery = $db->prepare(
        'SELECT USER_OPERATOR_ID, USER_OPERATOR_DEPT
         FROM knitting_operator_users
         WHERE USER_OPERATOR_ID = ? AND USER_OPERATOR_PASSWORD = ?
         LIMIT 1'
    );
    if (!$knittingUserQuery) {
        error_log('Could not prepare knitting operator user login query: ' . $db->error);
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $knittingUserPassword = md5($password);
    $knittingUserQuery->bind_param('ss', $username, $knittingUserPassword);
    if (!$knittingUserQuery->execute()) {
        error_log('Could not execute knitting operator user login query: ' . $knittingUserQuery->error);
        $knittingUserQuery->close();
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $knittingUserResults = $knittingUserQuery->get_result();
    if ($knittingUserResults && $knittingUserResults->num_rows === 1) {
        $knittingUserData = $knittingUserResults->fetch_assoc();
        $_SESSION['username'] = $knittingUserData['USER_OPERATOR_ID'];
        $_SESSION['user_name'] = $knittingUserData['USER_OPERATOR_ID'];
        $_SESSION['user_id'] = $knittingUserData['USER_OPERATOR_ID'];
        $_SESSION['user_type'] = 'knitting_operator_user';
        $_SESSION['user_operator_id'] = $knittingUserData['USER_OPERATOR_ID'];
        $_SESSION['user_operator_dept'] = $knittingUserData['USER_OPERATOR_DEPT'];
        $_SESSION['success'] = 'You are now logged in as knitting department user';
        $_SESSION['expire_time'] = time() + 60000;
        $knittingUserQuery->close();
        echo 'OK';
        exit();
    }
    $knittingUserQuery->close();

    // Dyeing department users may be managed in a separate account table.
    $dyeingUserTableResult = $db->query("SHOW TABLES LIKE 'dyeing_operator_users'");
    if (!$dyeingUserTableResult) {
        error_log('Could not inspect dyeing operator user table: ' . $db->error);
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $hasDyeingUserTable = $dyeingUserTableResult->num_rows > 0;
    $dyeingUserTableResult->free();
    if ($hasDyeingUserTable) {
        $dyeingUserQuery = $db->prepare(
            'SELECT DUSER_OPERATOR_ID, DUSER_OPERATOR_DEPT
             FROM dyeing_operator_users
             WHERE DUSER_OPERATOR_ID = ? AND DUSER_OPERATOR_PASSWORD = ?
             LIMIT 1'
        );
        if (!$dyeingUserQuery) {
            error_log('Could not prepare dyeing operator user login query: ' . $db->error);
            http_response_code(500);
            echo 'SERVER_ERROR';
            exit();
        }

        $dyeingUserPassword = md5($password);
        $dyeingUserQuery->bind_param('ss', $username, $dyeingUserPassword);
        if (!$dyeingUserQuery->execute()) {
            error_log('Could not execute dyeing operator user login query: ' . $dyeingUserQuery->error);
            $dyeingUserQuery->close();
            http_response_code(500);
            echo 'SERVER_ERROR';
            exit();
        }

        $dyeingUserResults = $dyeingUserQuery->get_result();
        if ($dyeingUserResults && $dyeingUserResults->num_rows === 1) {
            $dyeingUserData = $dyeingUserResults->fetch_assoc();
            $_SESSION['username'] = $dyeingUserData['DUSER_OPERATOR_ID'];
            $_SESSION['user_name'] = $dyeingUserData['DUSER_OPERATOR_ID'];
            $_SESSION['user_type'] = 'dyeing_operator_user';
            $_SESSION['dyeing_user_operator_id'] = $dyeingUserData['DUSER_OPERATOR_ID'];
            $_SESSION['dyeing_user_operator_dept'] = $dyeingUserData['DUSER_OPERATOR_DEPT'];
            $_SESSION['success'] = 'You are now logged in as dyeing department user';
            $_SESSION['expire_time'] = time() + 60000;
            $dyeingUserQuery->close();
            echo 'OK';
            exit();
        }
        $dyeingUserQuery->close();
    }

    // Dedicated QC accounts must retain their QC role even if the ID also exists in users.
    $qcQuery = $db->prepare(
        'SELECT KNITTING_QC_ID, KNITTING_QC_NAME
         FROM knitting_operator_qc
         WHERE KNITTING_QC_ID = ? AND KNITTING_QC_PASSWORD = ?
         LIMIT 1'
    );
    if (!$qcQuery) {
        error_log('Could not prepare knitting QC login query: ' . $db->error);
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $qcPassword = md5($password);
    $qcQuery->bind_param('ss', $username, $qcPassword);
    if (!$qcQuery->execute()) {
        error_log('Could not execute knitting QC login query: ' . $qcQuery->error);
        $qcQuery->close();
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $qcResults = $qcQuery->get_result();
    if ($qcResults && $qcResults->num_rows === 1) {
        $qcData = $qcResults->fetch_assoc();
        $_SESSION['username'] = $qcData['KNITTING_QC_ID'];
        $_SESSION['user_name'] = $qcData['KNITTING_QC_NAME'];
        $_SESSION['user_type'] = 'qc';
        $_SESSION['knitting_qc_id'] = $qcData['KNITTING_QC_ID'];
        $_SESSION['operator_name'] = $qcData['KNITTING_QC_NAME'];
        $_SESSION['success'] = 'You are now logged in as knitting QC';
        $_SESSION['expire_time'] = time() + 60000;
        $qcQuery->close();
        echo 'OK';
        exit();
    }
    $qcQuery->close();
    
    // First, check in users table (regular users) – login by USER_ID
    $escapedUsername = mysqli_real_escape_string($db, $username);
    $password_md5 = md5($password);
    $query = "SELECT * FROM users WHERE USER_ID='$escapedUsername' AND password='$password_md5'";
    $results = mysqli_query($db, $query);
    
    if (mysqli_num_rows($results) == 1) {
        $user_data = mysqli_fetch_assoc($results);
        $_SESSION['username'] = $user_data['USER_ID'];
        $_SESSION['user_name'] = $user_data['USER_NAME'] ?? $user_data['USER_ID'];
        $_SESSION['user_id'] = $user_data['USER_ID'];
        $_SESSION['user_type'] = 'user';
        $_SESSION['user_role'] = $user_data['role'] ?? 'user';
        $_SESSION['success'] = "You are now logged in";
        $_SESSION['expire_time'] = time() + 60000;
        echo 'OK';
        exit();
    }
    
   // Login using only OPERATOR_ID
$query_operator = "SELECT * FROM knitting_operator WHERE OPERATOR_ID='$escapedUsername' AND OPERATOR_PASSWORD='$password_md5'";
$results_operator = mysqli_query($db, $query_operator);

if (mysqli_num_rows($results_operator) == 1) {
    $operator_data = mysqli_fetch_assoc($results_operator);

    $_SESSION['username'] = $operator_data['OPERATOR_ID'];
    $_SESSION['user_type'] = 'operator';
    $_SESSION['operator_id'] = $operator_data['OPERATOR_ID'];
    $_SESSION['operator_name'] = $operator_data['OPERATOR_NAME'] ?? '';
    $_SESSION['line_no'] = $operator_data['LINE_NO'] ?? '';
    $_SESSION['shift'] = $operator_data['SHIFT'] ?? '';
    $_SESSION['success'] = "You are now logged in as operator";
    $_SESSION['expire_time'] = time() + 60000;

    echo "OK";
    exit();
}

    // Login using DY_OP_ID from the dyeing_operator table.
    $dyeingQuery = $db->prepare(
        'SELECT DY_OP_ID, DY_OP_NAME
         FROM dyeing_operator
         WHERE DY_OP_ID = ? AND DY_OP_PASSWORD = ?
         LIMIT 1'
    );
    if (!$dyeingQuery) {
        error_log('Could not prepare dyeing operator login query: ' . $db->error);
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $dyeingPassword = md5($password);
    $dyeingQuery->bind_param('ss', $username, $dyeingPassword);
    if (!$dyeingQuery->execute()) {
        error_log('Could not execute dyeing operator login query: ' . $dyeingQuery->error);
        $dyeingQuery->close();
        http_response_code(500);
        echo 'SERVER_ERROR';
        exit();
    }

    $dyeingResults = $dyeingQuery->get_result();
    if ($dyeingResults && $dyeingResults->num_rows === 1) {
        $dyeingData = $dyeingResults->fetch_assoc();
        $_SESSION['username'] = $dyeingData['DY_OP_ID'];
        $_SESSION['user_name'] = $dyeingData['DY_OP_NAME'] ?? $dyeingData['DY_OP_ID'];
        $_SESSION['user_type'] = 'dyeing_operator';
        $_SESSION['dyeing_operator_id'] = $dyeingData['DY_OP_ID'];
        $_SESSION['success'] = 'You are now logged in as dyeing operator';
        $_SESSION['expire_time'] = time() + 60000;
        $dyeingQuery->close();
        echo 'OK';
        exit();
    }
    $dyeingQuery->close();

    // If no match found in either table
    echo 'NOTOK';
    exit();
}

// If user is already logged in
if (isset($_SESSION['username'])) {
    echo 'OK';
    exit();
}

mysqli_close($db);
?>