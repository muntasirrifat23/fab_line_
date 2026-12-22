<?php
session_start();
include 'config.php';

if (!isset($_SESSION['username'])) {
    echo "<script>alert('You must be logged in'); window.location.href='login.php';</script>";
    exit();
}

$uname = $_SESSION['username'];
$userId = strtolower(trim((string) $uname));
$userType = isset($_SESSION['user_type']) ? strtolower(trim((string) $_SESSION['user_type'])) : '';
$userOperatorDept = strtolower(trim((string) ($_SESSION['user_operator_dept'] ?? '')));
$dyeingOperatorDept = strtolower(trim((string) ($_SESSION['dyeing_user_operator_dept'] ?? '')));
$isK01Equivalent = $userType === 'knitting_operator_user'
    && in_array($userId, array('2581', '3057'), true);
$isDyeingBatchUser = $userType === 'dyeing_operator_user' && $dyeingOperatorDept === 'batch';
$isPpqOperator = $userType === 'knitting_operator_user' && $userOperatorDept === 'ppq';
$isSubContractDepartmentUser = $userType === 'knitting_operator_user' && $userOperatorDept === 'sub-contract';
$departmentMenus = array(
    'programmer' => array('knitting_program', 'report', 'uploadCSV'),
    'r&d' => array('knitting_program', 'report', 'uploadCSV'),
    'sub-contract' => array('knitting_program', 'report', 'uploadCSV'),
    'production/knitting card' => array('knit_card', 'knit_card_transfer', 'report'),
    'ppq' => array('knit_card_transfer'),
    'store' => array('knitting_store_zone', 'knitting_store', 'knitting_data_transfer', 'knitting_roll_split', 'knitting_batch_delivery', 'report')
);
$isDepartmentRestrictedUser = $userType === 'knitting_operator_user'
    && isset($departmentMenus[$userOperatorDept])
    && !$isK01Equivalent;
$allowedDepartmentActions = $isDepartmentRestrictedUser ? $departmentMenus[$userOperatorDept] : array();
$isKnittingMcnoAdmin = in_array($userId, array('k01', 'admin', 'ppq30', 'ppq34'), true) || $isPpqOperator || $isK01Equivalent;
$isKnittingOperator = $userType === 'operator';
$isKnittingQc = $userType === 'qc' || $userType === 'user' && $userId === 'kqc';
$isKnittingUser = $userId === 'k01' || $isPpqOperator || $isK01Equivalent || $isKnittingOperator || $isKnittingQc;
$isDyeingUser = in_array($userId, array('d01', 'd02', 'd03', 'd04'), true)
    || in_array($userType, array('dyeing_operator', 'dyeing_operator_user'), true);
$isFinishingUser = $userId === 'f01' || $userType === 'finishing_operator';
$userRole = strtolower(trim((string) ($_SESSION['user_role'] ?? '')));
$isAdminUser = $userType === 'user'
    && (in_array($userId, array('admin', 'ppq30', 'ppq34'), true) || $userRole === 'admin');
$canAccessFinishing = $isFinishingUser || $isAdminUser;
$restrictedMenusByUserId = array(
    'kin' => array('subcontract_input'),
    'kpg' => array('knitting_program'),
    'kcard' => array('knit_card', 'knit_card_transfer'),
    'kpro' => array('knitting_production'),
    'kqc' => array('knitting_inspection', 'report'),
    'kstore' => array('knitting_store_zone', 'report'),
    'kbd' => array('knitting_batch_delivery')
);
$moduleButtons = array(
    'subcontract_input' => array('Subcontract Input', 'fa-solid fa-clipboard-list'),
    'knitting_program' => array('Knitting Program', 'fas fa-industry'),
    'knit_card' => array('Knit Card', 'fas fa-tag'),
    'knit_card_transfer' => array('Knit Card Transfer', 'fas fa-right-left'),
    'knitting_production' => array('Knitting Production', 'fas fa-industry'),
    'knitting_inspection' => array('Knitting Inspection', 'fas fa-clipboard-check'),
    'knitting_store_zone' => array('Store Common Zone', 'fas fa-boxes-stacked'),
    'knitting_store' => array('Knitting Store', 'fas fa-boxes-stacked'),
    'knitting_data_transfer' => array('Knitting Data Transfer', 'fas fa-right-left'),
    'knitting_roll_split' => array('Knitting Roll Split', 'fas fa-scissors'),
    'knitting_batch_delivery' => array('Batch Delivery', 'fas fa-truck'),
    'report' => array('All Reports', 'fas fa-chart-bar'),
    'uploadCSV' => array('Upload CSV', 'fas fa-upload')
);
$isModuleRestrictedUser = isset($restrictedMenusByUserId[$userId]);
$isDashboardRestrictedUser = $isModuleRestrictedUser || $isDepartmentRestrictedUser || $isKnittingQc || $isDyeingBatchUser;
$allowedModuleActions = $isModuleRestrictedUser ? $restrictedMenusByUserId[$userId] : array();
if ($isSubContractDepartmentUser) {
    $allowedModuleActions = array_values(array_diff($allowedModuleActions, array('subcontract_input')));
}

if ($isKnittingQc && count($_POST) > 0) {
    $requestedActions = array_keys($_POST);
    if (count($requestedActions) !== 1 || !in_array($requestedActions[0], array('knitting_inspection', 'report'), true)) {
        http_response_code(403);
        exit('You are not authorized to access this action.');
    }
}

if ($isDyeingBatchUser && count($_POST) > 0) {
    $requestedActions = array_keys($_POST);
    if (count($requestedActions) !== 1 || !in_array($requestedActions[0], array('dyeing_batch_card', 'report'), true)) {
        http_response_code(403);
        exit('You are not authorized to access this action.');
    }
}

if ($isDepartmentRestrictedUser && count($_POST) > 0) {
    $requestedActions = array_keys($_POST);
    if (count($requestedActions) !== 1 || !in_array($requestedActions[0], $allowedDepartmentActions, true)) {
        http_response_code(403);
        exit('You are not authorized to access this action.');
    }
}

if ($isSubContractDepartmentUser && isset($_POST['subcontract_input'])) {
    http_response_code(403);
    exit('You are not authorized to access this action.');
}

if ($isKnittingOperator && count($_POST) > 0) {
    $requestedActions = array_keys($_POST);
    if (count($requestedActions) !== 1 || !in_array($requestedActions[0], array('knitting_production', 'report'), true)) {
        http_response_code(403);
        exit('You are not authorized to access this action.');
    }
}

if (!$isKnittingOperator && $isModuleRestrictedUser && count($_POST) > 0) {
    $requestedActions = array_keys($_POST);
    if (count($requestedActions) !== 1 || !in_array($requestedActions[0], $allowedModuleActions, true)) {
        http_response_code(403);
        exit('You are not authorized to access this action.');
    }
}

if ($isFinishingUser) {
    foreach (array_keys($_POST) as $action) {
        if (!in_array($action, array('finished_production', 'report'), true)) {
            http_response_code(403);
            exit('You are not authorized to access this action.');
        }
    }
}

if ($isKnittingUser) {
    $restrictedActions = array(
        'dyeing_batch_card',
        'dyeing_batch_split',
        'dyeing_batch_transfer',
        'batch_verification',
        'roll_verification',
        'dyeing_load',
        'dyeing_unload',
        'dyeing_redye',
        'finished_production',
        'user_management',
        'users',
        'users_update'
    );
    foreach ($restrictedActions as $action) {
        if (isset($_POST[$action])) {
            http_response_code(403);
            exit('You are not authorized to access this action.');
        }
    }
}
if (isset($_POST['knitting_mcno']) && !$isKnittingMcnoAdmin) {
    http_response_code(403);
    exit('You are not authorized to access this action.');
}
if ($isDyeingUser) {
    $restrictedActions = array(
        'sew',
        'knitting_input',
        'subcontract_input',
        'knitting_program',
        'knitting_production',
        'knit_card',
        'knit_card_transfer',
        'knitting_inspection',
        'knitting_store',
        'knitting_data_transfer',
        'knitting_roll_split',
        'knitting_batch_delivery',
        'user_management',
        'users',
        'users_update'
    );
    foreach ($restrictedActions as $action) {
        if (isset($_POST[$action])) {
            http_response_code(403);
            exit('You are not authorized to access this action.');
        }
    }
}

$options = "";
$lineNumbers = array();

$date = date('d-m-Y');

// Handle POST actions
if (isset($_POST['sew'])) {
    $_SESSION['USERIDNEW'] = $uname;
    $_SESSION['lineNo'] = $_POST['option'];
    $_SESSION['prdty'] = 'SEWING';
    header('location:lineIn.php');
    exit();
}
if (isset($_POST['knitting_input'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_input.php');
    exit();
}
if (isset($_POST['subcontract_input'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:subcontract_input.php');
    exit();
}
if (isset($_POST['knitting_program'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_program.php');
    exit();
}
if (isset($_POST['knitting_production'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_production.php');
    exit();
}
if (isset($_POST['knit_card'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knit_card.php');
    exit();
}
if (isset($_POST['knit_card_transfer'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knit_card_transfer.php');
    exit();
}
if (isset($_POST['knitting_inspection'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_inspection.php');
    exit();
}
if (isset($_POST['knitting_store'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_store.php');
    exit();
}
if (isset($_POST['knitting_store_zone'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_store_zone.php');
    exit();
}
if (isset($_POST['knitting_data_transfer'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_data_transfer.php');
    exit();
}
if (isset($_POST['knitting_roll_split'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_roll_split.php');
    exit();
}
if (isset($_POST['dyeing_batch_card'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:dyeing_batch_card.php');
    exit();
}
if (isset($_POST['knitting_batch_delivery'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:knitting_batch_delivery.php');
    exit();
}
if (isset($_POST['dyeing_batch_split'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:dyeing_batch_split.php');
    exit();
}
if (isset($_POST['dyeing_batch_transfer'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:dyeing_batch_transfer.php');
    exit();
}
if (isset($_POST['batch_verification'])) {
    header('Location: dyeing_batch_verification.php');
    exit();
}
if (isset($_POST['roll_verification'])) {
    header('Location: dyeing_roll_verification.php');
    exit();
}
if (isset($_POST['dyeing_load'])) {
    header('Location: dyeing_load.php');
    exit();
}
if (isset($_POST['dyeing_unload'])) {
    header('Location: dyeing_unload.php');
    exit();
}
if (isset($_POST['dyeing_redye'])) {
    header('Location: dyeing_redye.php');
    exit();
}
if (isset($_POST['finished_production'])) {
    header('Location: dyeing_finished_production.php');
    exit();
}
if (isset($_POST['user_management'])) {
    $_SESSION['lineNo'] = $_POST['option'];
    header('location:user_management.php');
    exit();
}
if (isset($_POST['report'])) {
    if (!$isFinishingUser) {
        $_SESSION['lineNo'] = $_POST['option'];
    }
    header('location:report.php');
    exit();
}
if (isset($_POST['knitting_mcno'])) {
    header('Location: knitting_mcno.php');
    exit();
}
if (isset($_POST['users'])) {
    header('location:users.php');
    exit();
}
if (isset($_POST['users_update'])) {
    header('location:users_update.php');
    exit();
}
if (isset($_POST['uploadCSV'])) {
    header('location:upload.php');
    exit();
}
if (isset($_POST['saveChanges'])) {
    if (isset($_POST['selectedLines']) && !empty($_POST['selectedLines'])) {
        $_SESSION['selectedLines'] = $_POST['selectedLines'];
        $_SESSION['lineNo'] = $_POST['selectedLines'][0];
        echo "<script>window.location.href = 'viewKpiTv.php';</script>";
        exit();
    } else {
        echo "<script>alert('Please select at least one line'); window.location.href='initialpage.php';</script>";
        exit();
    }
}
if (isset($_GET['LOGOUT'])) {
    session_destroy();
    header("location: login.php");
    exit();
}

mysqli_close($db);
?>
<!DOCTYPE html>
<html>

<head>
    <title>Initial Page</title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" type="text/css" href="css/w3.css">
    <link rel="stylesheet" type="text/css" href="css/mycss.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary-1: #1e3a8a;
            --primary-2: #2563eb;
            --primary-3: #3b82f6;
            --primary-gradient: linear-gradient(135deg, #1e3a8a, #2563eb, #60a5fa);
            --accent: #f59e0b;
            --accent-gradient: linear-gradient(135deg, #d97706, #f59e0b);
            --muted: #f8fafc;
            --card-bg: rgba(255, 255, 255, .97);
            --shadow-sm: 0 4px 10px rgba(30, 58, 138, .08);
            --shadow: 0 8px 24px rgba(30, 58, 138, .12);
            --shadow-lg: 0 14px 36px rgba(30, 58, 138, .16);
            --glass-border: 1px solid rgba(37, 99, 235, .15);
        }

        * {
            transition: all 0.2s ease;
        }

        body {
            background: linear-gradient(135deg, #f8fafc, #eef4ff, #f5f9ff);
            font-family: 'Poppins', 'Segoe UI', system-ui, 'Inter', -apple-system, BlinkMacSystemFont, 'Roboto', sans-serif;
            position: relative;
            min-height: 100vh;
        }

        body::before {
            content: "";
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-image: radial-gradient(rgba(25, 60, 90, 0.03) 1.5px, transparent 1.5px);
            background-size: 28px 28px;
            pointer-events: none;
            z-index: 0;
        }


        button i,
        .w3-button i,
        i.fas,
        i.far,
        i.fab,
        i {
            border: none !important;
            outline: none !important;
            box-shadow: none !important;
        }

        .container-centered {
            max-width: 1300px;
            margin: 20px auto;
            padding: 0 20px;
        }

        .page-header {
            background: linear-gradient(135deg, #1e3a8a, #2563eb, #3b82f6);
            color: white;
            padding: 20px 24px;
            border-radius: 32px;
            text-align: center;
            box-shadow: var(--shadow);
            margin-bottom: 28px;
            position: relative;
            overflow: hidden;
        }

        .page-header::after {
            content: "";
            position: absolute;
            top: -50%;
            left: -60%;
            width: 200%;
            height: 200%;
            background: linear-gradient(115deg, rgba(255, 255, 255, 0) 10%, rgba(255, 255, 255, 0.2) 50%, rgba(255, 255, 255, 0) 90%);
            transform: rotate(25deg);
            animation: shine 8s infinite;
        }

        @keyframes shine {
            0% {
                transform: translateX(-100%) rotate(25deg);
            }

            20% {
                transform: translateX(100%) rotate(25deg);
            }

            100% {
                transform: translateX(200%) rotate(25deg);
            }
        }

        .page-header p {
            margin: 0;
            font-weight: 700;
            font-size: 1.6rem;
            letter-spacing: 1px;
        }

        .glass-panel {
            background: #ffffff;
            border: 1px solid #dbeafe;
            backdrop-filter: blur(2px);
            border-radius: 36px;
            padding: 24px 28px;
            box-shadow: var(--shadow-lg);
            border: var(--glass-border);
            margin-bottom: 30px;
        }

        .selection-row {
            display: flex;
            gap: 20px;
            align-items: center;
            margin-bottom: 32px;
            flex-wrap: wrap;
        }

        .select-box {
            flex: 1;
            min-width: 220px;
            position: relative;
        }

        .select-box i {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: #2563eb;
            z-index: 1;
            pointer-events: none;
        }

        select.w3-select {
            width: 100%;
            padding: 14px 18px 14px 42px;
            border-radius: 20px;
            border: 1px solid #cfd8dc;
            background: white;
            font-weight: 500;
            box-shadow: var(--shadow-sm);
            cursor: pointer;
            font-size: 1rem;
            appearance: none;
        }

        select.w3-select:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, .15);
            outline: none;
        }

        .btn-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 12px;
            margin: 24px 0;
        }

        .btn-grid .w3-button {
            padding: 14px 10px;
            border-radius: 20px;
            font-weight: 700;
            font-size: clamp(0.72rem, 1.15vw, 1.05rem);
            font-family: 'Poppins', 'Segoe UI', system-ui, -apple-system, 'Roboto', Arial, sans-serif;
            letter-spacing: 0.2px;
            border: none;
            cursor: pointer;
            box-shadow: var(--shadow-sm);
            transition: transform 0.2s, box-shadow 0.2s;
            background-size: 200% auto;
            background-position: left center;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            flex-wrap: wrap;
            min-height: 64px;
            line-height: 1.3;
            text-align: center;
            overflow: hidden;
            min-width: 0;
            overflow-wrap: anywhere;
        }

        .btn-grid .w3-button .fa-solid,
        .btn-grid .w3-button .fa,
        .btn-grid .w3-button i {
            display: inline-flex;
            width: 36px;
            height: 36px;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            border: 1px solid rgba(255, 255, 255, .28);
            border-radius: 50%;
            background: rgba(255, 255, 255, .18);
            box-shadow: 0 3px 8px rgba(15, 23, 42, .16);
            line-height: 1;
            font-size: .95rem;
        }

        .btn-grid .w3-button {
            text-transform: none;
        }

        .btn-grid .w3-button:hover {
            transform: translateY(-4px) scale(1.02);
            box-shadow: var(--shadow);
            background-position: right center;
        }

        .w3-teal {
            background: linear-gradient(135deg, #2563eb, #3b82f6);
            color: white;
        }

        .w3-teal:hover {
            background: linear-gradient(135deg, #1d4ed8, #2563eb);
        }

        .btn-grid .w3-button[name="subcontract_input"],
        .btn-grid .w3-button[name="knitting_program"],
        .btn-grid .w3-button[name="knit_card"],
        .btn-grid .w3-button[name="knit_card_transfer"],
        .btn-grid .w3-button[name="knitting_production"],
        .btn-grid .w3-button[name="knitting_inspection"],
        .btn-grid .w3-button[name="knitting_store_zone"],
        .btn-grid .w3-button[name="knitting_store"],
        .btn-grid .w3-button[name="knitting_data_transfer"],
        .btn-grid .w3-button[name="knitting_roll_split"],
        .btn-grid .w3-button[name="knitting_batch_delivery"],
        .btn-grid .w3-button[name="knitting_mcno"] {
            background: linear-gradient(135deg, #1e3a8a, #2563eb);
            color: #fff;
        }

        .btn-grid .w3-button[name="subcontract_input"]:hover,
        .btn-grid .w3-button[name="knitting_program"]:hover,
        .btn-grid .w3-button[name="knit_card"]:hover,
        .btn-grid .w3-button[name="knit_card_transfer"]:hover,
        .btn-grid .w3-button[name="knitting_production"]:hover,
        .btn-grid .w3-button[name="knitting_inspection"]:hover,
        .btn-grid .w3-button[name="knitting_store_zone"]:hover,
        .btn-grid .w3-button[name="knitting_store"]:hover,
        .btn-grid .w3-button[name="knitting_data_transfer"]:hover,
        .btn-grid .w3-button[name="knitting_roll_split"]:hover,
        .btn-grid .w3-button[name="knitting_batch_delivery"]:hover,
        .btn-grid .w3-button[name="knitting_mcno"]:hover {
            background: linear-gradient(135deg, #172554, #1d4ed8);
        }

        .btn-grid .w3-button[name="dyeing_batch_card"],
        .btn-grid .w3-button[name="dyeing_batch_split"],
        .btn-grid .w3-button[name="batch_verification"],
        .btn-grid .w3-button[name="roll_verification"],
        .btn-grid .w3-button[name="dyeing_batch_transfer"],
        .btn-grid .w3-button[name="dyeing_load"],
        .btn-grid .w3-button[name="dyeing_unload"],
        .btn-grid .w3-button[name="dyeing_redye"] {
            background: linear-gradient(135deg, #0f766e, #14b8a6);
            color: #fff;
        }

        .btn-grid .w3-button[name="dyeing_batch_card"]:hover,
        .btn-grid .w3-button[name="dyeing_batch_split"]:hover,
        .btn-grid .w3-button[name="batch_verification"]:hover,
        .btn-grid .w3-button[name="roll_verification"]:hover,
        .btn-grid .w3-button[name="dyeing_batch_transfer"]:hover,
        .btn-grid .w3-button[name="dyeing_load"]:hover,
        .btn-grid .w3-button[name="dyeing_unload"]:hover,
        .btn-grid .w3-button[name="dyeing_redye"]:hover {
            background: linear-gradient(135deg, #115e59, #0f766e);
        }

        .btn-grid .w3-button[name="finished_production"] {
            background: linear-gradient(135deg, #6d28d9, #a855f7);
            color: #fff;
        }

        .btn-grid .w3-button[name="finished_production"]:hover {
            background: linear-gradient(135deg, #581c87, #7c3aed);
        }

        .w3-black {
            background: linear-gradient(135deg, #374151, #111827);
            color: #fff;
            border: 2px solid transparent;
            transition: all 0.3s ease;
        }

        .w3-black:hover {
            background: #ffffff !important;
            color: #000000 !important;
            border: 2px solid #000000 !important;
            transform: translateY(-4px) scale(1.02);
            box-shadow: 0 8px 20px rgba(0, 0, 0, .15);
        }

        .w3-black:hover i {
            color: #000000 !important;
        }

        .btn-grid .w3-button:hover {
            background: #111827 !important;
            border-color: #111827 !important;
            color: #fff !important;
        }

        .btn-grid .w3-button:hover i {
            color: #fff !important;
        }

        .w3-modal .w3-modal-content {
            border-radius: 20px;
            background: rgba(255, 255, 255, 0.97);
            backdrop-filter: blur(8px);
            box-shadow: var(--shadow-lg);
            border: 1px solid rgba(37, 99, 235, 0.3);
        }

        #lineSelectionModal input[type="checkbox"] {
            transform: scale(1.1);
            margin-right: 10px;
            accent-color: #2563eb;
        }

        #pageFooter {
            position: fixed;
            left: 0;
            right: 0;
            bottom: 0;
            background: linear-gradient(135deg, #1e293b, #334155);
            color: #fff;
            padding: 12px 0;
            backdrop-filter: blur(6px);
            border-top: 1px solid rgba(255, 255, 255, 0.2);
            z-index: 100;
        }

        #pageFooter a {
            color: #ffecb3;
            text-decoration: none;
        }

        #pageFooter a:hover {
            text-decoration: underline;
        }

        @media (max-width: 1100px) {
            .btn-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 12px;
            }
        }

        @media (min-width: 1101px) {
            .btn-grid .w3-button {
                font-size: clamp(0.72rem, 1.25vw, 1.12rem);
            }
        }

        @media (max-width: 768px) {
            .btn-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
            }

            .btn-grid .w3-button {
                font-size: 1rem;
                padding: 12px 8px;
                min-height: 56px;
            }

            .selection-row {
                flex-direction: column;
            }

            .glass-panel {
                padding: 20px;
            }

            .page-header p {
                font-size: 1.3rem;
            }

            #uploadCSV {
                display: none !important;
            }
        }

        @media (max-width: 480px) {
            .btn-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
            }

            .btn-grid .w3-button {
                display: grid;
                grid-template-columns: 1fr;
                grid-template-rows: auto 1fr;
                align-items: center;
                justify-items: center;
                font-size: 0.88rem;
                padding: 10px 4px;
                min-height: 68px;
                letter-spacing: 0;
                gap: 4px;
                line-height: 1.2;
                white-space: normal;
                overflow-wrap: anywhere;
            }

            .btn-grid .w3-button i {
                align-self: end;
                width: 34px;
                height: 34px;
            }
        }

        .btn-grid #uploadCSV {
            display: flex !important;
        }

        .btn-grid .w3-button {
            text-transform: none !important;
        }

    </style>
</head>

<body>

    <div class="container-centered">
        <div class="page-header">
            <p><i class="fas fa-chalkboard-user"></i> Welcome To FabLine</p>
        </div>
        <div class="glass-panel">
            <form action="initialPage.php" method="post">

                <?php if ($isKnittingOperator): ?>
                    <div class="btn-grid">
                        <button class="w3-button w3-teal" name="knitting_production" id="knitting_production">
                            <i class="fas fa-industry"></i> Knitting Production
                        </button>
                        <button class="w3-button w3-teal" name="report" id="report">
                            <i class="fas fa-chart-bar"></i> All Reports
                        </button>
                    </div>
                <?php elseif ($isKnittingQc): ?>
                    <div class="btn-grid">
                        <button class="w3-button w3-teal" name="knitting_inspection" id="knitting_inspection">
                            <i class="fas fa-clipboard-check"></i> Knitting Inspection
                        </button>
                        <button class="w3-button w3-teal" name="report" id="report">
                            <i class="fas fa-chart-bar"></i> All Reports
                        </button>
                    </div>
                <?php elseif ($isDyeingBatchUser): ?>
                    <div class="btn-grid">
                        <button class="w3-button w3-teal" name="dyeing_batch_card" id="dyeing_batch_card">
                            <i class="fas fa-id-card"></i> Create Batch Card
                        </button>
                        <button class="w3-button w3-teal" name="report" id="report">
                            <i class="fas fa-chart-bar"></i> All Reports
                        </button>
                    </div>
                <?php elseif ($isModuleRestrictedUser): ?>
                    <div class="btn-grid">
                        <?php foreach ($allowedModuleActions as $action): ?>
                            <button class="w3-button w3-teal" name="<?php echo htmlspecialchars($action, ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($action, ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="<?php echo htmlspecialchars($moduleButtons[$action][1], ENT_QUOTES, 'UTF-8'); ?>"></i>
                                <?php echo htmlspecialchars($moduleButtons[$action][0], ENT_QUOTES, 'UTF-8'); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($isDepartmentRestrictedUser): ?>
                    <div class="btn-grid">
                        <?php foreach ($allowedDepartmentActions as $action): ?>
                            <?php if ($action === 'uploadCSV') continue; ?>
                            <button class="w3-button w3-teal" name="<?php echo htmlspecialchars($action, ENT_QUOTES, 'UTF-8'); ?>" id="<?php echo htmlspecialchars($action, ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="<?php echo htmlspecialchars($moduleButtons[$action][1], ENT_QUOTES, 'UTF-8'); ?>"></i>
                                <?php echo htmlspecialchars($moduleButtons[$action][0], ENT_QUOTES, 'UTF-8'); ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <?php if (in_array('uploadCSV', $allowedDepartmentActions, true)): ?>
                        <div class="btn-grid">
                            <button class="w3-button w3-black" name="uploadCSV" id="uploadCSV">
                                <i class="fas fa-upload"></i> Upload CSV
                            </button>
                        </div>
                    <?php endif; ?>
                <?php elseif ($isFinishingUser): ?>
                    <div class="btn-grid">
                        <button class="w3-button w3-teal" name="finished_production" id="finished_production">
                            <i class="fas fa-circle-check"></i> Finished Production
                        </button>
                        <button class="w3-button w3-teal" name="report" id="report">
                            <i class="fas fa-chart-bar"></i> All Reports
                        </button>
                    </div>
                <?php else: ?>
                <div class="btn-grid">
                    <?php if (!$isDyeingUser): ?>
                        <?php if (!$isSubContractDepartmentUser): ?>
                            <button class="w3-button w3-teal" name="subcontract_input" id="subcontract_input">
                                <i class="fa-solid fa-clipboard-list"></i> Subcontract Input
                            </button>
                        <?php endif; ?>

                        <!-- Knitting Buttons -->
                        <button class="w3-button w3-teal" name="knitting_program" id="knitting_program">
                            <i class="fas fa-industry"></i> Knitting Program
                        </button>

                        <button class="w3-button w3-teal" name="knit_card" id="knit_card">
                            <i class="fas fa-tag"></i> Knit Card
                        </button>

                        <button class="w3-button w3-teal" name="knit_card_transfer" id="knit_card_transfer">
                            <i class="fas fa-right-left"></i> Knit Card Transfer
                        </button>

                        <button class="w3-button w3-teal" name="knitting_production" id="knitting_production">
                            <i class="fas fa-industry"></i> Knitting Production
                        </button>

                        <button class="w3-button w3-teal" name="knitting_inspection" id="knitting_inspection">
                            <i class="fas fa-clipboard-check"></i> Knitting Inspection
                        </button>

                        <button class="w3-button w3-teal" name="knitting_store_zone" id="knitting_store_zone">
                            <i class="fas fa-boxes-stacked"></i> Store Common Zone
                        </button>

                        <button class="w3-button w3-teal" name="knitting_store" id="knitting_store">
                            <i class="fas fa-boxes-stacked"></i> Knitting Store
                        </button>

                        <button class="w3-button w3-teal" name="knitting_data_transfer" id="knitting_data_transfer">
                            <i class="fas fa-right-left"></i> Knitting Data Transfer
                        </button>

                        <?php if (!$isFinishingUser): ?>
                            <button class="w3-button w3-teal" name="knitting_roll_split" id="knitting_roll_split">
                                <i class="fas fa-scissors"></i> Knitting Roll Split
                            </button>
                            <button class="w3-button w3-teal" name="knitting_batch_delivery" id="knitting_batch_delivery">
                                <i class="fas fa-truck"></i> Batch Delivery
                            </button>
                            <?php if ($isKnittingMcnoAdmin): ?>
                                <button class="w3-button w3-teal" name="knitting_mcno" id="knitting_mcno">
                                    <i class="fas fa-cogs"></i> Knitting MC/NO Add
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- Dyeing Buttons -->
                    <?php if (!$isKnittingUser): ?>
                        <button class="w3-button w3-teal" name="dyeing_batch_card" id="dyeing_batch_card">
                            <i class="fas fa-id-card"></i> Create Batch Card
                        </button>

                        <button class="w3-button w3-teal" name="dyeing_batch_split" id="dyeing_batch_split">
                            <i class="fas fa-scissors"></i> Batch Split
                        </button>

                        <button class="w3-button w3-teal" name="batch_verification" id="batch_verification">
                            <i class="fas fa-clipboard-check"></i>Batch Approval
                        </button>

                        <button class="w3-button w3-teal" name="roll_verification" id="roll_verification">
                            <i class="fas fa-qrcode"></i> Roll Verification
                        </button>

                        <button class="w3-button w3-teal" name="dyeing_batch_transfer" id="dyeing_batch_transfer">
                            <i class="fas fa-right-left"></i> Batch Transfer
                        </button>

                        <button class="w3-button w3-teal" name="dyeing_load" id="dyeing_load">
                            <i class="fas fa-dolly"></i> Dyeing Load
                        </button>

                        <button class="w3-button w3-teal" name="dyeing_unload" id="dyeing_unload">
                            <i class="fas fa-box-open"></i> Dyeing Unload
                        </button>

                        <button class="w3-button w3-teal" name="dyeing_redye" id="dyeing_redye">
                            <i class="fas fa-rotate"></i> Dyeing Rreprocess
                        </button>

                    <?php endif; ?>
                    <?php if ($canAccessFinishing): ?>
                        <button class="w3-button w3-teal" name="finished_production" id="finished_production">
                            <i class="fas fa-circle-check"></i> Finished Production
                        </button>
                    <?php endif; ?>
                    <?php if (!$isKnittingUser && !$isDyeingUser): ?>
                        <button class="w3-button w3-teal" name="user_management" id="user_management">
                            <i class="fas fa-users-cog"></i> User Management
                        </button>
                    <?php endif; ?>

                    <button class="w3-button w3-teal" name="report" id="report">
                        <i class="fas fa-chart-bar"></i> All Reports
                    </button>
                </div>

                <div class="btn-grid">
                    <button class="w3-button w3-black" name="uploadCSV" id="uploadCSV"><i class="fas fa-upload"></i> Upload CSV</button>
                </div>
                <?php endif; ?>

            </form>
        </div>
    </div>

    <?php if (!$isDashboardRestrictedUser): ?>
    <!-- Line Selection Modal (for DASHBOARD TV) -->
    <div id="lineSelectionModal" class="w3-modal">
        <div class="w3-modal-content w3-card-4 w3-animate-zoom" style="max-width:600px">
            <div class="w3-container">
                <span onclick="hideLineSelectionModal()" class="w3-button w3-display-topright">&times;</span>
                <h2 class="w3-center w3-margin-top"><i class="fas fa-list-check"></i> Select Line Numbers</h2>
                <form action="initialPage.php" method="post">
                    <?php
                    $lineNumbersCount = count($lineNumbers);
                    $columns = 4;
                    $linesPerColumn = ceil($lineNumbersCount / $columns);
                    for ($i = 0; $i < $columns; $i++) {
                        echo '<div class="w3-col s3">';
                        for ($j = $i * $linesPerColumn; $j < min(($i + 1) * $linesPerColumn, $lineNumbersCount); $j++) {
                            $lineNumber = $lineNumbers[(int)$j];
                            // $lineNumber = $lineNumbers[$j];
                            echo '<input type="checkbox" name="selectedLines[]" value="' . htmlspecialchars($lineNumber) . '" id="' . htmlspecialchars($lineNumber) . '">';
                            echo '<label for="' . htmlspecialchars($lineNumber) . '">' . htmlspecialchars($lineNumber) . '</label><br>';
                        }
                        echo '</div>';
                    }
                    ?>
                    <br>
                    <div class="w3-center">
                        <button class="w3-button w3-teal" name="saveChanges"><i class="fas fa-save"></i> Save Changes</button>
                    </div>
                </form>
            </div><br>
        </div>
    </div>

    <!-- Import Excel Modal (for IMPORT MP) -->
    <div id="importExcel" class="w3-modal" style="display:none;">
        <div class="w3-modal-content w3-card-4 w3-animate-zoom" style="max-width:500px">
            <div class="w3-container">
                <span onclick="hideImportModal()" class="w3-button w3-display-topright">&times;</span>
                <h2 class="w3-center w3-margin-top"><i class="fas fa-file-excel"></i> Excel Upload</h2>
                <form action="uploadMP.php" method="post" enctype="multipart/form-data" id="uploadForm">
                    <input type="file" name="excelFile" class="w3-input w3-border" id="inputGroupFile02" accept=".xlsx, .xls, .csv">
                    <button type="button" class="w3-button w3-teal w3-margin-top" onclick="submitForm()"><i class="fas fa-cloud-upload-alt"></i> Upload</button>
                </form>
            </div><br>
        </div>
    </div>
    <?php endif; ?>

    <!-- Footer -->
    <div id="pageFooter" class="w3-container">
        <div class="w3-col s3 w3-center w3-border-right">
            <p><a href="?LOGOUT=1"><i class="fas fa-sign-out-alt"></i> LOGOUT</a></p>
        </div>
        <div class="w3-col s6 w3-center w3-border-right">
            <p><i class="fas fa-user-circle"></i> USERID: <span id="idUSR"><?php echo htmlspecialchars($uname); ?></span></p>
        </div>
        <div class="w3-col s3 w3-center">
            <p><i class="fas fa-calendar-alt"></i> <?php echo htmlspecialchars($date); ?></p>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script>
        // Helper functions for modals
        function showImportModal() {
            document.getElementById('importExcel').style.display = 'block';
            return false;
        }

        function hideImportModal() {
            document.getElementById('importExcel').style.display = 'none';
            return false;
        }

        function submitForm() {
            var fileInput = document.getElementById('inputGroupFile02');
            if (fileInput.value.match(/\.(xls|xlsx|csv)$/i)) {
                document.getElementById('uploadForm').submit();
            } else {
                alert('Please choose a valid file with extension .xls, .xlsx, or .csv.');
            }
        }

        function showLineSelectionModal() {
            document.getElementById('lineSelectionModal').style.display = 'block';
            return false;
        }

        function hideLineSelectionModal() {
            document.getElementById('lineSelectionModal').style.display = 'none';
        }

        $(function() {
            var urTYP = document.getElementById('idUSR').innerText.trim().toLowerCase();
            var idFLR = document.getElementById('sidFLOOR');
            var idLNE = document.getElementById('sidLINE');
            var isDyeingOperator = <?php echo $isDyeingUser ? 'true' : 'false'; ?>;

            // Button visibility based on user type
            $("#uploadCSV").hide();
            $("#user_management").hide();

            if (isDyeingOperator) {
                $("#uploadCSV").show();
            }

            if (urTYP === "admin" || urTYP === "siam" || urTYP === "abuhena" || urTYP === "test" || urTYP === "ppq30" || urTYP === "ppq34" || urTYP === "ppq70") {
                // No direct action   just placeholder
            }

            if (urTYP === "ppq70") {
                $("#idAdjust").hide();
            }

            if (urTYP === "qms01") {
                $("#idBTS, #idBTF, #idBTP, #idChange, #idAdjust, #idExcel, #uploadCSV, #ztarget").hide();
                idFLR.style.display = "none";
            }

            if (!isNaN(urTYP) && Number(urTYP) >= 1 && Number(urTYP) <= 52) {
                $("#idBTF, #idBTP, #idChange, #idAdjust, #idExcel, #uploadCSV, #user_management").hide();
                idFLR.style.display = "none";
            }

            if (!isNaN(urTYP) && Number(urTYP) >= 101 && Number(urTYP) <= 999) {
                $("#idBTS, #idBTP, #idChange, #idAdjust, #idExcel, #uploadCSV").hide();
                idFLR.style.display = "none";
            }

            if ((!isNaN(urTYP) && Number(urTYP) >= 1001) || urTYP === "f1" || urTYP === "f2" || urTYP === "f3" || urTYP === "f4") {
                $("#idBTS, #idBTF, #idChange, #idAdjust, #idExcel, #uploadCSV").hide();
                idLNE.style.display = "none";
            }

            if (urTYP === "ppq29" || urTYP === "ppl04" || urTYP === "ppq28") {
                $("#idBTF, #idBTS, #idBTP, #idChange, #idAdjust, #idExcel, #uploadCSV").hide();
                idFLR.style.display = "none";
            }

            if (urTYP === "ppq71") {
                $("#idBTF, #idBTS, #idChange, #idAdjust, #idExcel, #uploadCSV").hide();
                $("#idBTP").show();
                $("#sidFLOOR").show();
                $("#sidLINE").hide();
            }

            if (urTYP === "ppq30" || urTYP === "ppq34" || urTYP === "ppq70" || urTYP === "ppq57" || urTYP === "ppl04" || urTYP === "admin" || urTYP === "siam" || urTYP === "abuhena" || urTYP === "test") {
                $("#idExcel, #uploadCSV, #user_management, #usersBtn, #updateUserBtn, #report").show();
            } else {
                $("#usersBtn, #updateUserBtn").hide();
            }

            if (urTYP === "tv") {
                $("button").hide();
                $("#sidFLOOR, #sidLINE").hide();
                $("#idDash").show();
                $("button[name='saveChanges']").show();
                $("#lineSelectionModal").show();
            }
        });
    </script>
</body>

</html>