<?php
include 'config.php';

if (isset($_POST['submit'])) {

    $username = trim(mysqli_real_escape_string($db, $_POST['username']));
    $email = trim(mysqli_real_escape_string($db, $_POST['email']));
    // Auto password for created users
    $autoPassword = '123';
    $password = $autoPassword;
    $confirmPassword = $autoPassword;

    // default email (if empty)
    if (empty($email)) {
        $email = "default@mail.com";
    }

    $checkEmail = mysqli_query($db, "SELECT id FROM users WHERE email='$email'");
    if (mysqli_num_rows($checkEmail) > 0) {
        echo "<script>alert('Email already used');</script>";
    } else {
        // validation: only username required (email is optional / defaulted)
        if (empty($username)) {
            echo "<script>alert('User ID is required');</script>";
        }

        // username length check (varchar 10)
        else if (strlen($username) > 10) {
            echo "<script>alert('Username max 10 characters');</script>";
        }
        // duplicate check
        $check = mysqli_query($db, "SELECT id FROM users WHERE USER_ID='$username'");
        if (mysqli_num_rows($check) > 0) {
            echo "<script>alert('User already exists');</script>";
        } else {

            // ✅ MD5 (same as your system) - use auto password '123'
            $hashedPassword = md5(trim($password));

            // insert
            $sql = "INSERT INTO users (USER_ID, USER_NAME, email, password) 
                    VALUES ('$username', '$username', '$email', '$hashedPassword')";

            if (mysqli_query($db, $sql)) {
                echo "<script>alert('New ID Created Successfully (Password: 123)'); window.location.href='initialPage.php';</script>";
            } else {
                echo "<script>alert('Database Error');</script>";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>ID Restore/ Create</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.2/dist/css/bootstrap.min.css" rel="stylesheet">

</head>

<body>

    <div class="container page-shell d-flex justify-content-center align-items-center">
        <div class="card p-4 account-card">
            <h3 class="text-center mb-3">Password Reset/ Create</h3>

            <!-- Tabs -->
            <div class="row text-center mb-3" id="tabMenu">
                <div class="col-6">
                    <a class="nav-link active d-block" href="#" data-target="#restoreForm">
                        Password Reset
                    </a>
                </div>

                <div class="col-6">
                    <a class="nav-link d-block" href="#" data-target="#userForm">
                        Create New ID
                    </a>
                </div>
            </div>

            <!-- Forms -->
            <div id="msgBox" class="mb-3"></div>
            <form id="restoreForm" autocomplete="off">
                <div class="mb-3">
                    <label class="form-label fw-bold">User ID</label>
                    <input type="text" name="username" class="form-control" placeholder="Enter User ID to Reset Password" autocomplete="off">
                </div>
                <button type="submit" class="btn btn-warning w-100">Password Reset</button>
                <button type="button" class="btn back-btn w-100" onclick="window.location.href='user_management.php'">
                    <i class="bi bi-arrow-left-circle"></i> Back to User Management
                </button>
            </form>

            <form id="userForm" style="display:none;" autocomplete="off">
                <!-- Account type selection -->
                <div class="row row-cols-3 g-2 text-center mb-3" id="typeMenu">
                    <div class="col">
                        <button type="button" class="type-btn w-100 active" data-type="users">Users</button>
                    </div>
                    <div class="col">
                        <button type="button" class="type-btn w-100" data-type="operator">Knitting Operator</button>
                    </div>
                    <div class="col">
                        <button type="button" class="type-btn w-100" data-type="inspection">Knitting Inspection</button>
                    </div>
                </div>

                <input type="hidden" name="user_type" id="userType" value="users">

                <!-- Users fields -->
                <div id="fieldsUsers">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Username</label>
                        <input type="text" name="username" class="form-control"
                            placeholder="Enter New Username" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">User Email</label>
                        <input type="email" name="email" class="form-control"
                            placeholder="Enter New Email" autocomplete="off">
                    </div>
                </div>

                <!-- Knitting Operator fields -->
                <div id="fieldsOperator" style="display:none;">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Operator ID</label>
                        <input type="text" name="operator_id" class="form-control"
                            placeholder="Enter Operator ID" maxlength="20" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Operator Name</label>
                        <input type="text" name="operator_name" class="form-control"
                            placeholder="Enter Operator Name" maxlength="100" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Operator Designation</label>
                        <input type="text" name="operator_designation" class="form-control"
                            placeholder="Enter Operator Designation" maxlength="100" autocomplete="off">
                    </div>
                </div>

                <!-- Knitting Inspection QC fields -->
                <div id="fieldsInspection" style="display:none;">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Knitting QC ID</label>
                        <input type="text" name="qc_id" class="form-control"
                            placeholder="Enter Knitting QC ID" maxlength="20" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Knitting QC Name</label>
                        <input type="text" name="qc_name" class="form-control"
                            placeholder="Enter Knitting QC Name" maxlength="100" autocomplete="off">
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Knitting QC Designation</label>
                        <input type="text" name="qc_designation" class="form-control"
                            placeholder="Enter Knitting QC Designation" maxlength="100" autocomplete="off">
                    </div>
                </div>

                <!-- Passwords are auto-generated (123) -->
                <button type="submit" class="btn btn-primary w-100">Create</button>
                <button type="button" class="btn back-btn-create w-100" onclick="window.location.href='user_management.php'">
                    <i class="bi bi-arrow-left-circle"></i> Back to User Management
                </button>

            </form>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script>
        $(document).ready(function() {
            $("#restoreForm").show();
            $("#userForm").hide();
            $("#tabMenu .nav-link").removeClass("active");
            $("#tabMenu .nav-link[data-target='#restoreForm']").addClass("active");
        });

        // Password visibility toggle removed (passwords are auto-generated)

        // Tab toggle
        $("#tabMenu .nav-link").click(function(e) {
            e.preventDefault();

            $("#tabMenu .nav-link").removeClass("active");
            $(this).addClass("active");

            let target = $(this).data("target");

            $("#userForm, #restoreForm").hide();
            $(target).show();

            $("#msgBox").html("");
        });

        // Create User
        $("#userForm").on("submit", function(e) {
            e.preventDefault();
            $.ajax({
                url: "create_user_ajax.php",
                type: "POST",
                data: $(this).serialize() + "&submit=1",
                dataType: "json",
                success: function(res) {
                    if (res.status === "success") {
                        $("#msgBox").html("<div class='alert alert-success'>" + res.message + "</div>");
                        $("#userForm")[0].reset();
                    } else {
                        $("#msgBox").html("<div class='alert alert-danger'>" + res.message + "</div>");
                    }
                },
                error: function() {
                    $("#msgBox").html("<div class='alert alert-danger'>Server Error</div>");
                }
            });
        });

        // Account type toggle
        $("#typeMenu .type-btn").click(function(e) {
            e.preventDefault();

            $("#typeMenu .type-btn").removeClass("active");
            $(this).addClass("active");

            let type = $(this).data("type");
            $("#userType").val(type);

            $("#fieldsUsers, #fieldsOperator, #fieldsInspection").hide();
            if (type === "operator") $("#fieldsOperator").show();
            else if (type === "inspection") $("#fieldsInspection").show();
            else $("#fieldsUsers").show();

            $("#msgBox").html("");
        });

        // Restore ID
        $("#restoreForm").on("submit", function(e) {
            e.preventDefault();
            $.ajax({
                url: "restore_user_ajax.php",
                type: "POST",
                data: $(this).serialize() + "&submit=1",
                dataType: "json",
                success: function(res) {
                    if (res.status === "success") {
                        $("#msgBox").html("<div class='alert alert-success'>" + res.message + "</div>");
                        $("#restoreForm")[0].reset();
                    } else {
                        $("#msgBox").html("<div class='alert alert-danger'>" + res.message + "</div>");
                    }
                },
                error: function() {
                    $("#msgBox").html("<div class='alert alert-danger'>Server Error</div>");
                }
            });
        });
    </script>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            position: relative;
            min-height: 100vh;
            margin: 0;
            overflow-x: hidden;
            color: #f8fafc;
            background:
                radial-gradient(ellipse at 18% 12%, rgba(34, 211, 238, 0.17), transparent 34%),
                radial-gradient(ellipse at 85% 88%, rgba(99, 102, 241, 0.2), transparent 36%),
                linear-gradient(135deg, #071522 0%, #102d3a 48%, #172554 100%);
            font-family: 'Segoe UI', sans-serif;
        }

        body::before,
        body::after {
            position: fixed;
            z-index: 0;
            width: 380px;
            height: 380px;
            border-radius: 50%;
            content: "";
            pointer-events: none;
            filter: blur(2px);
            animation: ambientFloat 14s ease-in-out infinite alternate;
        }

        body::before {
            top: -170px;
            left: -120px;
            background: radial-gradient(circle, rgba(34, 211, 238, 0.3), rgba(34, 211, 238, 0) 70%);
        }

        body::after {
            right: -140px;
            bottom: -180px;
            background: radial-gradient(circle, rgba(129, 140, 248, 0.32), rgba(129, 140, 248, 0) 70%);
            animation-delay: -7s;
        }

        @keyframes ambientFloat {
            from {
                transform: translate3d(0, 0, 0) scale(0.92);
            }

            to {
                transform: translate3d(32px, 24px, 0) scale(1.08);
            }
        }

        .page-shell {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: none;
            min-height: 100vh;
            padding: 48px 24px;
        }

        .back-btn {
            background: linear-gradient(135deg, #111827, #0b1725);
            color: #ffffff;
            font-weight: bold;
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 10px;
            padding: 8px;
            transition: 0.3s;
            margin-top: 10px;
        }

        .back-btn i {
            margin-right: 6px;
            font-size: 18px;
        }

        .back-btn:hover {
            background: linear-gradient(135deg, #164e63, #1e3a8a);
            border-color: rgba(103, 232, 249, 0.65);
            color: #ffffff;
            transform: translateY(-2px);
            box-shadow: 0 10px 24px rgba(8, 145, 178, 0.2);
        }

        .account-card {
            width: 760px;
            max-width: calc(100vw - 48px);
            padding: 40px;
            border: 1px solid rgba(186, 230, 253, 0.2);
            border-radius: 24px;
            background: linear-gradient(145deg, rgba(23, 48, 65, 0.94), rgba(17, 38, 57, 0.9));
            box-shadow: 0 28px 80px rgba(2, 8, 23, 0.48), inset 0 1px 0 rgba(255, 255, 255, 0.08);
            color: #f8fafc;
            backdrop-filter: blur(22px);
            -webkit-backdrop-filter: blur(22px);
        }

        h3 {
            margin-bottom: 1.5rem !important;
            font-weight: 700;
            letter-spacing: 0.4px;
            color: #f8fafc;
        }

        .form-control {
            min-height: 46px;
            background: rgba(5, 18, 32, 0.48);
            border: 1px solid rgba(186, 230, 253, 0.16);
            color: #f8fafc;
            border-radius: 10px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        }

        .form-control:focus {
            background: rgba(5, 18, 32, 0.68);
            color: #ffffff;
            border-color: #22d3ee;
            box-shadow: 0 0 0 3px rgba(34, 211, 238, 0.16);
        }

        .form-control::placeholder {
            color: rgba(226, 232, 240, 0.58);
        }

        .btn-primary {
            min-height: 46px;
            background: linear-gradient(115deg, #06b6d4, #2563eb);
            border: none;
            font-weight: bold;
            border-radius: 10px;
            box-shadow: 0 8px 20px rgba(37, 99, 235, 0.2);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 26px rgba(6, 182, 212, 0.28);
        }

        .btn-warning {
            min-height: 46px;
            background: linear-gradient(115deg, #f59e0b, #ea580c);
            border: none;
            font-weight: bold;
            border-radius: 10px;
            color: #ffffff;
        }

        .back-btn-create {
            background: linear-gradient(135deg, #111827, #0b1725);
            color: #ffffff;
            font-weight: bold;
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 10px;
            padding: 10px;
            transition: 0.3s;
            margin-top: 10px;
        }

        .back-btn-create i {
            margin-right: 6px;
            font-size: 18px;
        }

        .back-btn-create:hover {
            background: linear-gradient(135deg, #164e63, #1e3a8a);
            border-color: rgba(103, 232, 249, 0.65);
            color: #ffffff;
            transform: translateY(-2px);
            box-shadow: 0 10px 24px rgba(8, 145, 178, 0.2);
        }

        #tabMenu .nav-link {
            min-height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.06);
            padding: 12px;
            border-radius: 12px;
            font-weight: bold;
            color: #dbeafe;
            transition: 0.2s ease;
            border: 1px solid rgba(186, 230, 253, 0.14);
        }

        #tabMenu .nav-link:hover {
            background: rgba(34, 211, 238, 0.12);
            border-color: rgba(103, 232, 249, 0.4);
        }

        #tabMenu .nav-link.active {
            background: linear-gradient(115deg, #0891b2, #2563eb);
            color: #ffffff;
            border-color: transparent;
            box-shadow: 0 8px 22px rgba(37, 99, 235, 0.24);
        }

        #typeMenu .type-btn {
            min-height: 58px;
            background: rgba(255, 255, 255, 0.06);
            padding: 12px;
            border-radius: 12px;
            font-weight: bold;
            color: #dbeafe;
            border: 1px solid rgba(186, 230, 253, 0.14);
            cursor: pointer;
            transition: transform 0.2s ease, background 0.2s ease, box-shadow 0.2s ease;
        }

        #typeMenu .type-btn:hover {
            background: rgba(34, 211, 238, 0.12);
            transform: translateY(-2px);
        }

        #typeMenu .type-btn.active {
            background: linear-gradient(115deg, #0891b2, #2563eb);
            color: #ffffff;
            border-color: transparent;
            box-shadow: 0 8px 22px rgba(37, 99, 235, 0.24);
        }

        .alert {
            border-radius: 10px;
            font-weight: bold;
        }

        @media (max-width: 575.98px) {
            .page-shell {
                padding: 20px 14px;
            }

            .account-card {
                max-width: 100%;
                padding: 24px !important;
                border-radius: 18px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                scroll-behavior: auto !important;
                transition-duration: 0.01ms !important;
            }
        }
    </style>
</body>

</html>