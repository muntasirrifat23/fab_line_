<?php
session_start();
require_once 'config.php';

$userId = strtolower(trim((string)($_SESSION['username'] ?? '')));
if (!in_array($userId, array('k01', 'admin'), true)) {
    if (!isset($_SESSION['username'])) {
        header('Location: login.php');
        exit();
    }
    http_response_code(403);
    exit('You are not authorized to access this page.');
}

$errors = array();
$successMessage = $_SESSION['knitting_mcno_success'] ?? '';
unset($_SESSION['knitting_mcno_success']);
$purchaseDate = date('Y-m-d');
$machineNo = '';
$machineDia = '';
$machineBrand = '';
$machineType = '';
$machineOt = '';
$machineFloor = '';
$databaseError = '';

if (empty($_SESSION['knitting_mcno_csrf'])) {
    $_SESSION['knitting_mcno_csrf'] = bin2hex(random_bytes(32));
}

if (!$db) {
    $databaseError = 'Database connection failed. Please try again or contact the administrator.';
} else {
    try {
        $createTableSql = "
            CREATE TABLE IF NOT EXISTS knitting_mcno (
                MCNOTID INT UNSIGNED NOT NULL AUTO_INCREMENT,
                PDATE DATE NOT NULL,
                MCNO VARCHAR(100) NOT NULL,
                MCNODIA VARCHAR(50) NOT NULL,
                MCNOBRAND VARCHAR(100) NOT NULL,
                MNTYPE VARCHAR(100) NOT NULL,
                MCNOOT VARCHAR(20) NOT NULL,
                MCNOFLOOR VARCHAR(20) NOT NULL DEFAULT '',
                CREATEDMCNO DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (MCNOTID)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ";
        if (!$db->query($createTableSql)) {
            throw new RuntimeException($db->error);
        }
        $floorColumnCheck = $db->query("SHOW COLUMNS FROM knitting_mcno LIKE 'MCNOFLOOR'");
        if (!$floorColumnCheck) {
            throw new RuntimeException($db->error);
        }
        if ($floorColumnCheck->num_rows === 0 &&
            !$db->query("ALTER TABLE knitting_mcno ADD COLUMN MCNOFLOOR VARCHAR(20) NOT NULL DEFAULT '' AFTER MCNOOT")) {
            throw new RuntimeException($db->error);
        }
        $floorColumnCheck->free();
    } catch (Throwable $error) {
        error_log('Knitting MC/NO table initialization failed: ' . $error->getMessage());
        $databaseError = 'Unable to initialize the knitting machine database table.';
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $databaseError === '') {
    $purchaseDate = trim((string)($_POST['PDATE'] ?? ''));
    $machineNo = strtoupper(trim((string)($_POST['MCNO'] ?? '')));
    $machineDia = strtoupper(trim((string)($_POST['MCNODIA'] ?? '')));
    $machineBrand = strtoupper(trim((string)($_POST['MCNOBRAND'] ?? '')));
    $machineType = strtoupper(trim((string)($_POST['MNTYPE'] ?? '')));
    $machineOt = strtoupper(trim((string)($_POST['MCNOOT'] ?? '')));
    $machineFloor = strtoupper(trim((string)($_POST['MCNOFLOOR'] ?? '')));
    $csrfToken = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($_SESSION['knitting_mcno_csrf'], $csrfToken)) {
        $errors[] = 'Your form session expired. Please reload the page and try again.';
    }

    $parsedDate = DateTime::createFromFormat('!Y-m-d', $purchaseDate);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $purchaseDate) {
        $errors[] = 'Enter a valid purchase date.';
    } elseif ($purchaseDate > date('Y-m-d')) {
        $errors[] = 'Purchase Date cannot be in the future.';
    }
    if ($machineNo === '' || strlen($machineNo) > 100) {
        $errors[] = 'Machine NO is required and must be 100 characters or fewer.';
    }
    if ($machineDia === '' || strlen($machineDia) > 50) {
        $errors[] = 'Machine Dia is required and must be 50 characters or fewer.';
    }
    if ($machineBrand === '' || strlen($machineBrand) > 100) {
        $errors[] = 'Machine Brand is required and must be 100 characters or fewer.';
    }
    if ($machineType === '' || strlen($machineType) > 100) {
        $errors[] = 'Machine Type is required and must be 100 characters or fewer.';
    }
    if (!in_array($machineOt, array('OPEN', 'TUBE'), true)) {
        $errors[] = 'Choose OPEN or TUBE for Machine O/T.';
    }
    if (!in_array($machineFloor, array('FLOOR-01', 'FLOOR-02', 'FLOOR-03'), true)) {
        $errors[] = 'Choose Floor-01, Floor-02, or Floor-03.';
    }

    if (empty($errors)) {
        try {
            $stmt = $db->prepare(
                'INSERT INTO knitting_mcno (PDATE, MCNO, MCNODIA, MCNOBRAND, MNTYPE, MCNOOT, MCNOFLOOR, CREATEDMCNO)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            if (!$stmt) {
                throw new RuntimeException($db->error);
            }
            if (!$stmt->bind_param('sssssss', $purchaseDate, $machineNo, $machineDia, $machineBrand, $machineType, $machineOt, $machineFloor)) {
                throw new RuntimeException($stmt->error);
            }
            if (!$stmt->execute()) {
                throw new RuntimeException($stmt->error);
            }
            $newMachineId = $stmt->insert_id;
            $stmt->close();

            unset($_SESSION['knitting_mcno_csrf']);
            $_SESSION['knitting_mcno_success'] = 'Machine details saved successfully. Record ID: ' . $newMachineId;
            header('Location: knitting_mcno.php');
            exit();
        } catch (Throwable $error) {
            if (isset($stmt) && $stmt instanceof mysqli_stmt) {
                $stmt->close();
            }
            error_log('Knitting MC/NO insert failed: ' . $error->getMessage());
            $errors[] = 'Unable to save the machine details. Please try again or contact the administrator.';
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Knitting MC/NO Add</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 28px 16px;
            min-height: 100vh;
            background: #f1f5f9;
            color: #172033;
            font-family: Arial, sans-serif;
        }
        .page { width: min(760px, 100%); margin: 0 auto; }
        .header {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
            align-items: center;
            gap: 12px;
            margin-bottom: 14px;
            padding: 12px 18px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 10px;
            background: linear-gradient(135deg, #312e81 0%, #4f46e5 50%, #6366f1 100%);
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.14);
            font-family: "Segoe UI", Arial, sans-serif;
        }
        .header h1 {
            grid-column: 2;
            grid-row: 1;
            margin: 0;
            color: #fff;
            text-align: center;
            font-size: clamp(1.2rem, 3vw, 1.5rem);
            font-weight: 800;
            white-space: nowrap;
        }
        .header-back {
            grid-column: 1;
            grid-row: 1;
            justify-self: start;
            display: inline-flex;
            align-items: center;
            padding: 9px 14px;
            border: 2px solid #000;
            border-radius: 8px;
            background: #000;
            color: #fff;
            font-size: 1rem;
            font-weight: 700;
            text-decoration: none;
            white-space: nowrap;
        }
        .header-back:hover {
            background: #fff;
            color: #000;
            text-decoration: none;
        }
        .card {
            padding: 26px;
            border: 1px solid #dbe3ee;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 10px 28px rgba(15, 23, 42, .08);
        }
        .grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
        label { display: block; margin-bottom: 7px; font-weight: 700; }
        input, select {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid #bac7d8;
            border-radius: 8px;
            background: #fff;
            color: #172033;
            font: inherit;
        }
        .uppercase-field { text-transform: uppercase; }
        input[readonly] { background: #eef2f7; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 24px; }
        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 44px;
            padding: 10px 18px;
            border: 0;
            border-radius: 8px;
            background: #2563eb;
            color: #fff;
            font: inherit;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }
        .button:disabled {
            background: #94a3b8;
            color: #f8fafc;
            cursor: not-allowed;
            opacity: .8;
        }
        .button:disabled:hover { filter: none; }
        .button.reset { background: #b91c1c; color: #fff; }
        .button.reset:hover { background: #991b1b; }
        .notice { margin-bottom: 18px; padding: 12px 14px; border-radius: 8px; }
        .notice.success {
            position: fixed;
            top: 18px;
            right: 18px;
            z-index: 1000;
            max-width: min(520px, calc(100vw - 36px));
            border: 1px solid #86efac;
            background: #dcfce7;
            color: #166534;
            box-shadow: 0 10px 24px rgba(15, 23, 42, .18);
        }
        .notice.error { background: #fee2e2; color: #991b1b; }
        .notice ul { margin: 0; padding-left: 20px; }
        @media (max-width: 600px) {
            body { padding: 18px 12px; }
            .card { padding: 18px; }
            .grid { grid-template-columns: 1fr; gap: 14px; }
            .header { gap: 8px; padding: 10px; }
            .header h1 { font-size: 1.1rem; }
            .header-back { padding: 8px 10px; }
        }
    </style>
</head>
<body>
    <main class="page">
        <div class="header">
            <a class="header-back" href="initialPage.php">← Back</a>
            <h1>Knitting MC/NO Add</h1>
        </div>

        <section class="card">
            <?php if ($successMessage !== ''): ?>
                <div class="notice success" id="successToast" role="status" aria-live="polite">
                    <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>

            <?php if ($databaseError !== ''): ?>
                <div class="notice error"><?= htmlspecialchars($databaseError, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="notice error">
                    <ul>
                        <?php foreach ($errors as $error): ?>
                            <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form id="machineForm" method="post" action="knitting_mcno.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['knitting_mcno_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <div class="grid">
                    <div>
                        <label for="PDATE">Purchase Date</label>
                        <input type="date" id="PDATE" name="PDATE" value="<?= htmlspecialchars($purchaseDate, ENT_QUOTES, 'UTF-8') ?>" max="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div>
                        <label for="MCNO">Machine NO</label>
                        <input class="uppercase-field" type="text" id="MCNO" name="MCNO" maxlength="100" autocapitalize="characters" value="<?= htmlspecialchars($machineNo, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div>
                        <label for="MCNODIA">Machine Dia</label>
                        <input class="uppercase-field" type="text" id="MCNODIA" name="MCNODIA" maxlength="50" autocapitalize="characters" value="<?= htmlspecialchars($machineDia, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div>
                        <label for="MCNOBRAND">Machine Brand</label>
                        <input class="uppercase-field" type="text" id="MCNOBRAND" name="MCNOBRAND" maxlength="100" autocapitalize="characters" value="<?= htmlspecialchars($machineBrand, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div>
                        <label for="MNTYPE">Machine Type</label>
                        <input class="uppercase-field" type="text" id="MNTYPE" name="MNTYPE" maxlength="100" autocapitalize="characters" value="<?= htmlspecialchars($machineType, ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div>
                        <label for="MCNOOT">Machine O/T</label>
                        <select id="MCNOOT" name="MCNOOT" required>
                            <option value="">Select Open / Tube</option>
                            <option value="OPEN" <?= $machineOt === 'OPEN' ? 'selected' : '' ?>>OPEN</option>
                            <option value="TUBE" <?= $machineOt === 'TUBE' ? 'selected' : '' ?>>TUBE</option>
                        </select>
                    </div>
                    <div>
                        <label for="MCNOFLOOR">Machine Floor No</label>
                        <select id="MCNOFLOOR" name="MCNOFLOOR" required>
                            <option value="">Select Floor</option>
                            <option value="FLOOR-01" <?= $machineFloor === 'FLOOR-01' ? 'selected' : '' ?>>Floor-01</option>
                            <option value="FLOOR-02" <?= $machineFloor === 'FLOOR-02' ? 'selected' : '' ?>>Floor-02</option>
                            <option value="FLOOR-03" <?= $machineFloor === 'FLOOR-03' ? 'selected' : '' ?>>Floor-03</option>
                        </select>
                    </div>
                </div>
                <div class="actions">
                    <button class="button" id="addMachineButton" type="submit" disabled>Add Machine</button>
                    <button class="button reset" type="button" onclick="window.location.href='knitting_mcno.php'">Reset</button>
                </div>
            </form>
        </section>
    </main>
    <script>
        var machineForm = document.getElementById('machineForm');
        var addMachineButton = document.getElementById('addMachineButton');
        var requiredFields = Array.from(machineForm.querySelectorAll('[required]'));

        function updateAddMachineButton() {
            addMachineButton.disabled = requiredFields.some(function (field) {
                return field.value.trim() === '' || !field.checkValidity();
            }) || <?= $databaseError !== '' ? 'true' : 'false' ?>;
        }

        document.querySelectorAll('.uppercase-field').forEach(function (field) {
            field.addEventListener('input', function () {
                var start = field.selectionStart;
                var end = field.selectionEnd;
                field.value = field.value.toUpperCase();
                field.setSelectionRange(start, end);
            });
        });

        machineForm.addEventListener('input', updateAddMachineButton);
        machineForm.addEventListener('change', updateAddMachineButton);
        updateAddMachineButton();

        var successToast = document.getElementById('successToast');
        if (successToast) {
            window.setTimeout(function () {
                successToast.remove();
            }, 3000);
        }
    </script>
</body>
</html>
