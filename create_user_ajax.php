<?php
include 'config.php';

header('Content-Type: application/json');

if (isset($_POST['submit'])) {

    $userType = isset($_POST['user_type']) ? trim($_POST['user_type']) : 'users';
    $autoPassword = '123';

    // ====== USERS TABLE ======
    if ($userType === 'users') {

        $username = trim(mysqli_real_escape_string($db, $_POST['username']));
        $email = trim(mysqli_real_escape_string($db, $_POST['email']));
        // For auto-created accounts we only require username (email optional).
        if (empty($email)) {
            $email = "default@mail.com";
        }

        // required check (only username)
        if (empty($username)) {
            echo json_encode(["status" => "error", "message" => "User ID is required"]);
            exit;
        }

        // username length
        if (strlen($username) > 10) {
            echo json_encode(["status" => "error", "message" => "Username max 10 characters"]);
            exit;
        }

        // CHECK USER ID EXISTS
        $checkUser = mysqli_query($db, "SELECT id FROM users WHERE USER_ID='$username'");
        if (mysqli_num_rows($checkUser) > 0) {
            echo json_encode(["status" => "error", "message" => "User ID already exists"]);
            exit;
        }

        // CHECK EMAIL EXISTS
        $checkEmail = mysqli_query($db, "SELECT id FROM users WHERE email='$email'");
        if (mysqli_num_rows($checkEmail) > 0) {
            echo json_encode(["status" => "error", "message" => "Email already exists"]);
            exit;
        }

        // insert with auto password '123'
        $hashedPassword = md5(trim($autoPassword));

        $sql = "INSERT INTO users (USER_ID, USER_NAME, email, password) 
                VALUES ('$username', '$username', '$email', '$hashedPassword')";

        if (mysqli_query($db, $sql)) {
            echo json_encode(["status" => "success", "message" => "User Created Successfully (Password: 123)"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Database Error: " . mysqli_error($db)]);
        }

        exit;
    }

    // ====== KNITTING OPERATOR TABLE ======
    if ($userType === 'operator') {

        $operatorId = trim(mysqli_real_escape_string($db, isset($_POST['operator_id']) ? $_POST['operator_id'] : ''));
        $operatorName = trim(mysqli_real_escape_string($db, isset($_POST['operator_name']) ? $_POST['operator_name'] : ''));
        $operatorDesignation = trim(mysqli_real_escape_string($db, isset($_POST['operator_designation']) ? $_POST['operator_designation'] : ''));

        if (empty($operatorId)) {
            echo json_encode(["status" => "error", "message" => "Operator ID is required"]);
            exit;
        }
        if (empty($operatorName)) {
            echo json_encode(["status" => "error", "message" => "Operator Name is required"]);
            exit;
        }
        if (empty($operatorDesignation)) {
            echo json_encode(["status" => "error", "message" => "Operator Designation is required"]);
            exit;
        }

        if (strlen($operatorId) > 20) {
            echo json_encode(["status" => "error", "message" => "Operator ID max 20 characters"]);
            exit;
        }
        if (strlen($operatorName) > 100 || strlen($operatorDesignation) > 100) {
            echo json_encode(["status" => "error", "message" => "Operator Name and Designation max 100 characters"]);
            exit;
        }

        // CHECK OPERATOR_ID EXISTS
        $checkId = mysqli_query($db, "SELECT KOTID FROM knitting_operator WHERE OPERATOR_ID='$operatorId'");
        if (mysqli_num_rows($checkId) > 0) {
            echo json_encode(["status" => "error", "message" => "Operator ID already exists ($operatorId)"]);
            exit;
        }

        $hashedPassword = md5(trim($autoPassword));

        $sql = "INSERT INTO knitting_operator (OPERATOR_ID, OPERATOR_NAME, OPERATOR_DESIGNATION, OPERATOR_PASSWORD, CREATED)
                VALUES ('$operatorId', '$operatorName', '$operatorDesignation', '$hashedPassword', NOW())";

        if (mysqli_query($db, $sql)) {
            echo json_encode(["status" => "success", "message" => "Operator Created Successfully (ID: $operatorId, Password: 123)"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Database Error: " . mysqli_error($db)]);
        }

        exit;
    }

    echo json_encode(["status" => "error", "message" => "Invalid user type"]);
    exit;
}
?>
