<?php
// config.php - Database configuration with better error handling
require_once __DIR__ . '/quantity_precision.php';

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Check session expiry (exempt 'tv' user)
if (isset($_SESSION['expire_time'])) {
    if (!(isset($_SESSION['username']) && strcasecmp($_SESSION['username'], 'tv') === 0)) {
        if (time() > $_SESSION['expire_time']) {
            session_unset();
            session_destroy();
            if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('HTTP/1.1 401 Unauthorized');
                echo 'SESSION_EXPIRED';
                exit();
            } else {
                header('Location: login.php');
                exit();
            }
        }
    }
}

// Inject auto logout script into HTML pages for non-AJAX requests
// Detect AJAX request
$isAjax = (
    !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
);

// Auto logout script শুধুমাত্র HTML page-এর জন্য
if (
    !$isAjax &&
    isset($_SERVER['SCRIPT_NAME']) &&
    stripos(basename($_SERVER['SCRIPT_NAME']), 'ajax') === false
) {

    $inject_script = '<script src="auto_logout.js"></script>';

    if (!headers_sent()) {
        ob_start(function ($buffer) use ($inject_script) {

            // শুধুমাত্র HTML response হলে inject করবে
            if (stripos($buffer, '<html') === false) {
                return $buffer;
            }

            $pos = stripos($buffer, '</body>');

            if ($pos !== false) {
                return substr_replace(
                    $buffer,
                    $inject_script . '</body>',
                    $pos,
                    7
                );
            }

            return $buffer;
        });
    }
}

// Database connection
$hostname = "localhost";
$username = "root";
$password = "pgadmin";
$databaseName = "fablinedb";

// Connect to mysql database with error handling
$db = mysqli_connect($hostname, $username, $password, $databaseName);

// Check connection
if (!$db) {
    $error = mysqli_connect_error();
    // Log error (you can add error logging here)
    error_log("Database connection failed: " . $error);
    
    // For AJAX requests, return JSON error
    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Database connection failed']);
        exit();
    }
    
    // For regular requests, show a user-friendly message
    die("Server Error: Unable to connect to database. Please try again later.");
}

// Set charset
mysqli_set_charset($db, 'utf8mb4');

if (!function_exists('ensureKnittingDataTransferTable')) {
    function ensureKnittingDataTransferTable(mysqli $db): void
    {
        $result = $db->query("
            SELECT TABLE_NAME
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('knitting_data_transfer', 'knitting_rack_transfer')
        ");
        if (!$result) {
            throw new RuntimeException('Unable to inspect Knitting Data Transfer tables: ' . $db->error);
        }

        $existingTables = [];
        while ($row = $result->fetch_assoc()) {
            $existingTables[] = $row['TABLE_NAME'];
        }
        $result->free();

        $hasNewTable = in_array('knitting_data_transfer', $existingTables, true);
        $hasLegacyTable = in_array('knitting_rack_transfer', $existingTables, true);
        if ($hasNewTable && $hasLegacyTable) {
            throw new RuntimeException(
                'Both knitting_data_transfer and knitting_rack_transfer exist; reconcile them before continuing.'
            );
        }

        if ($hasLegacyTable) {
            if (!$db->query('RENAME TABLE knitting_rack_transfer TO knitting_data_transfer')) {
                throw new RuntimeException('Unable to rename the legacy transfer table: ' . $db->error);
            }
        } elseif (!$hasNewTable) {
            $sql = "
                    CREATE TABLE knitting_data_transfer (
                        BUDAT DATE NULL,
                        KRTID INT(11) NOT NULL AUTO_INCREMENT,
                        KSTID INT(11) NOT NULL,
                        ROLLNO VARCHAR(100) NOT NULL,
                        FROM_PO_NO VARCHAR(100) NULL,
                        TO_PO_NO VARCHAR(100) NULL,
                        FRACK VARCHAR(50) NULL,
                        TORACK VARCHAR(50) NULL,
                        TBUDATE DATETIME NULL,
                        PRIMARY KEY (KRTID),
                        KEY idx_knitting_data_transfer_kstid (KSTID),
                        KEY idx_knitting_data_transfer_budat (BUDAT)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ";

            if (!$db->query($sql)) {
                throw new RuntimeException('Unable to create Knitting Data Transfer table: ' . $db->error);
            }
        }

        foreach ([
            'FROM_PO_NO' => 'VARCHAR(100) NULL AFTER ROLLNO',
            'TO_PO_NO' => 'VARCHAR(100) NULL AFTER FROM_PO_NO'
        ] as $columnName => $columnDefinition) {
            $columnResult = $db->query("
                SELECT COLUMN_NAME
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'knitting_data_transfer'
                  AND COLUMN_NAME = '" . $db->real_escape_string($columnName) . "'
            ");
            if (!$columnResult) {
                throw new RuntimeException('Unable to inspect Knitting Data Transfer PO columns: ' . $db->error);
            }

            $hasColumn = $columnResult->num_rows > 0;
            $columnResult->free();

            if (!$hasColumn && !$db->query(
                'ALTER TABLE knitting_data_transfer ADD COLUMN ' . $columnName . ' ' . $columnDefinition
            )) {
                throw new RuntimeException('Unable to add Knitting Data Transfer PO column ' . $columnName . ': ' . $db->error);
            }
        }

        $columnResult = $db->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'knitting_data_transfer'
              AND COLUMN_NAME = 'TBUDATE'
        ");
        if (!$columnResult) {
            throw new RuntimeException('Unable to inspect transfer datetime column: ' . $db->error);
        }

        $hasTransferDateTime = $columnResult->num_rows > 0;
        $columnResult->free();

        if (!$hasTransferDateTime && !$db->query(
            'ALTER TABLE knitting_data_transfer ADD COLUMN TBUDATE DATETIME NULL AFTER TORACK'
        )) {
            throw new RuntimeException('Unable to add Knitting Data Transfer datetime column: ' . $db->error);
        }
    }
}

if (!defined('APP_BASE_URL')) {
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $scriptDir = isset($_SERVER['SCRIPT_NAME']) ? rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') : '/Knitting Project';
    define('APP_BASE_URL', "http://" . $host . $scriptDir);
}

if (!function_exists('get_knit_card_program_col')) {
    /**
     * Dynamically resolves the Knitting Program ID column in knit_card table.
     * Supports KNITTING_PROGRAM_ID, `Knitting Program ID`, knitting_program_id, or KPTID.
     */
    function get_knit_card_program_col($database_conn = null) {
        static $resolved_col = null;
        if ($resolved_col !== null) {
            return $resolved_col;
        }

        global $db;
        $conn = $database_conn ?: $db;
        if (!$conn) {
            return 'KNITTING_PROGRAM_ID';
        }

        $res = @mysqli_query($conn, "SHOW COLUMNS FROM knit_card");
        if ($res) {
            $fields = [];
            while ($r = mysqli_fetch_assoc($res)) {
                $fields[] = $r['Field'];
            }
            if (in_array('Knitting Program ID', $fields)) {
                $resolved_col = '`Knitting Program ID`';
                return $resolved_col;
            }
            if (in_array('KNITTING_PROGRAM_ID', $fields)) {
                $resolved_col = '`KNITTING_PROGRAM_ID`';
                return $resolved_col;
            }
            if (in_array('knitting_program_id', $fields)) {
                $resolved_col = '`knitting_program_id`';
                return $resolved_col;
            }
            if (in_array('KPTID', $fields)) {
                $resolved_col = '`KPTID`';
                return $resolved_col;
            }
        }

        $resolved_col = 'KNITTING_PROGRAM_ID';
        return $resolved_col;
    }
}

if (!function_exists('ensure_knit_card_program_row_column')) {
    function ensure_knit_card_program_row_column($database_conn = null) {
        global $db;
        $conn = $database_conn ?: $db;
        if (!$conn) {
            throw new RuntimeException('Database connection is unavailable.');
        }

        $columnResult = mysqli_query($conn, "SHOW COLUMNS FROM knit_card LIKE 'PROGRAM_ROW_ID'");
        if (!$columnResult) {
            throw new RuntimeException('Could not inspect Knit Card row reference: ' . mysqli_error($conn));
        }
        $columnExists = mysqli_num_rows($columnResult) > 0;
        mysqli_free_result($columnResult);
        if (!$columnExists && !mysqli_query(
            $conn,
            'ALTER TABLE knit_card ADD COLUMN PROGRAM_ROW_ID INT(11) DEFAULT NULL AFTER ' . get_knit_card_program_col($conn)
        )) {
            throw new RuntimeException('Could not add Knit Card row reference: ' . mysqli_error($conn));
        }

        $indexResult = mysqli_query($conn, 'SHOW INDEX FROM knit_card WHERE Key_name = \'idx_knit_card_program_row_id\'');
        if (!$indexResult) {
            throw new RuntimeException('Could not inspect Knit Card row-reference index: ' . mysqli_error($conn));
        }
        $indexExists = mysqli_num_rows($indexResult) > 0;
        mysqli_free_result($indexResult);
        if (!$indexExists && !mysqli_query(
            $conn,
            'ALTER TABLE knit_card ADD INDEX idx_knit_card_program_row_id (PROGRAM_ROW_ID)'
        )) {
            throw new RuntimeException('Could not index Knit Card row references: ' . mysqli_error($conn));
        }
    }
}

if (!function_exists('ensure_knit_card_remarks_columns')) {
    function ensure_knit_card_remarks_columns($database_conn = null) {
        global $db;
        $conn = $database_conn ?: $db;
        if (!$conn) {
            throw new RuntimeException('Database connection is unavailable.');
        }

        $remarksResult = mysqli_query($conn, "SHOW COLUMNS FROM knit_card LIKE 'REMARKS'");
        if (!$remarksResult) {
            throw new RuntimeException('Could not inspect Knit Card program remarks: ' . mysqli_error($conn));
        }
        $hasRemarks = mysqli_num_rows($remarksResult) > 0;
        mysqli_free_result($remarksResult);
        if (!$hasRemarks && !mysqli_query(
            $conn,
            'ALTER TABLE knit_card ADD COLUMN REMARKS text DEFAULT NULL AFTER CATEGORY'
        )) {
            throw new RuntimeException('Could not add Knit Card program remarks: ' . mysqli_error($conn));
        }

        $kcRemarksResult = mysqli_query($conn, "SHOW COLUMNS FROM knit_card LIKE 'KCREMARKS'");
        if (!$kcRemarksResult) {
            throw new RuntimeException('Could not inspect Knit Card remarks: ' . mysqli_error($conn));
        }
        $hasKcRemarks = mysqli_num_rows($kcRemarksResult) > 0;
        mysqli_free_result($kcRemarksResult);
        if (!$hasKcRemarks && !mysqli_query(
            $conn,
            'ALTER TABLE knit_card ADD COLUMN KCREMARKS text DEFAULT NULL AFTER REMARKS'
        )) {
            throw new RuntimeException('Could not add KCREMARKS to knit_card: ' . mysqli_error($conn));
        }
    }
}

if (!function_exists('can_access_knit_card_transfer')) {
    function can_access_knit_card_transfer($session = null) {
        $session = is_array($session) ? $session : (isset($_SESSION) ? $_SESSION : []);
        $userId = strtolower(trim((string)($session['username'] ?? '')));
        $userType = strtolower(trim((string)($session['user_type'] ?? '')));
        $operatorDept = strtolower(trim((string)($session['user_operator_dept'] ?? '')));
        $isK01Equivalent = $userType === 'knitting_operator_user'
            && in_array($userId, ['2581', '3057'], true);

        if (
            $userType === 'knitting_operator_user'
            && !$isK01Equivalent
            && in_array($operatorDept, ['programmer', 'r&d', 'sub-contract', 'production/knitting card', 'ppq', 'store'], true)
        ) {
            return in_array($operatorDept, ['production/knitting card', 'ppq'], true);
        }
        if ($userType === 'operator' || $userType === 'qc' || $userType === 'user' && $userId === 'kqc') {
            return false;
        }
        if (
            in_array($userId, ['d01', 'd02', 'd03', 'd04', 'f01', 'kin', 'kpg', 'kpro', 'kqc', 'kstore', 'kbd'], true)
            || in_array($userType, ['dyeing_operator', 'dyeing_operator_user', 'finishing_operator'], true)
        ) {
            return false;
        }

        return true;
    }
}

// Return database connection for use in other files
?>