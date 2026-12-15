<?php
session_start();
require_once 'config.php';

$userId = strtolower(trim((string)($_SESSION['username'] ?? '')));
$isK01Equivalent = strtolower(trim((string) ($_SESSION['user_type'] ?? ''))) === 'knitting_operator_user'
    && in_array($userId, array('2581', '3057'), true);
if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit();
}
if (!in_array($userId, array('k01', 'admin'), true) && !$isK01Equivalent) {
    http_response_code(403);
    exit('You are not authorized to access this report.');
}

$rows = array();
$reportError = '';
if (!$db) {
    $reportError = 'Database connection failed. Please try again or contact the administrator.';
} else {
    try {
        $floorColumnCheck = $db->query("SHOW COLUMNS FROM knitting_mcno LIKE 'MCNOFLOOR'");
        if (!$floorColumnCheck) {
            throw new RuntimeException($db->error);
        }
        if ($floorColumnCheck->num_rows === 0 &&
            !$db->query("ALTER TABLE knitting_mcno ADD COLUMN MCNOFLOOR VARCHAR(20) NOT NULL DEFAULT '' AFTER MCNOOT")) {
            throw new RuntimeException($db->error);
        }
        $floorColumnCheck->free();

        $machineColumns = array(
            'MCNOMODEL' => "VARCHAR(100) NOT NULL DEFAULT '' AFTER MCNOBRAND",
            'MCNOCAPACITY' => "VARCHAR(100) NOT NULL DEFAULT '' AFTER MCNOFLOOR",
            'MCNOORIGIN' => "VARCHAR(100) NOT NULL DEFAULT '' AFTER MCNOCAPACITY",
            'MCNOSUPPLIER' => "VARCHAR(150) NOT NULL DEFAULT '' AFTER MCNOORIGIN",
        );
        foreach ($machineColumns as $columnName => $columnDefinition) {
            $columnCheck = $db->query("SHOW COLUMNS FROM knitting_mcno LIKE '{$columnName}'");
            if (!$columnCheck) {
                throw new RuntimeException($db->error);
            }
            $columnMissing = $columnCheck->num_rows === 0;
            $columnCheck->free();
            if ($columnMissing &&
                !$db->query("ALTER TABLE knitting_mcno ADD COLUMN {$columnName} {$columnDefinition}")) {
                throw new RuntimeException($db->error);
            }
        }

        $result = $db->query(
            'SELECT MCNOTID, PDATE, MCNO, MCNODIA, MCNOBRAND, MCNOMODEL, MNTYPE, MCNOOT, MCNOFLOOR, MCNOCAPACITY, MCNOORIGIN, MCNOSUPPLIER, CREATEDMCNO
             FROM knitting_mcno
             ORDER BY PDATE DESC, MCNOTID DESC'
        );
        if (!$result) {
            throw new RuntimeException($db->error);
        }
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
    } catch (Throwable $error) {
        error_log('Knitting MC/NO report load failed: ' . $error->getMessage());
        $reportError = 'Unable to load knitting machine records. Please contact the administrator.';
    }
}

function h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function formatMachineReportDate($value, $format)
{
    $timestamp = strtotime((string)$value);
    return $timestamp === false ? '' : date($format, $timestamp);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Knitting MC/NO Report</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 22px 16px;
            min-height: 100vh;
            background: #f1f5f9;
            color: #172033;
            font-family: "Segoe UI", Arial, sans-serif;
        }
        .page { width: 100%; margin: 0; }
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
        .header-actions {
            grid-column: 1;
            grid-row: 1;
            justify-self: start;
            display: flex;
            gap: 8px;
        }
        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 8px 13px;
            border: 0;
            border-radius: 8px;
            background: #000;
            color: #fff;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }
        .card {
            padding: 20px;
            border: 1px solid #dbe3ee;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 10px 28px rgba(15, 23, 42, .08);
        }
        .summary { margin: 0 0 14px; color: #475569; font-weight: 700; }
        .search-input {
            width: 100%;
            min-height: 46px;
            margin-bottom: 14px;
            padding: 10px 13px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background: #fff;
            color: #172033;
            font: inherit;
        }
        .search-input:focus { outline: 2px solid #93c5fd; border-color: #2563eb; }
        .table-wrap { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 900px; }
        th, td { padding: 10px 12px; border: 1px solid #dbe3ee; text-align: left; white-space: nowrap; }
        th { background: #243b53; color: #fff; font-weight: 800; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .notice { padding: 12px 14px; border-radius: 8px; font-weight: 700; }
        .notice.error { background: #fee2e2; color: #991b1b; }
        .empty { color: #64748b; text-align: center; }
        .no-results td { color: #64748b; text-align: center; }
        @media (max-width: 600px) {
            body { padding: 14px 10px; }
            .header { gap: 8px; padding: 10px; }
            .header h1 { font-size: 1.05rem; }
            .header-actions { gap: 5px; }
            .button { min-height: 36px; padding: 7px 9px; font-size: .85rem; }
            .card { padding: 14px; }
        }
        @media print {
            body { padding: 0; background: #fff; }
            .header { background: #fff; border: 1px solid #333; box-shadow: none; }
            .header h1 { color: #000; }
            .header-actions { display: none; }
            .card { padding: 0; border: 0; box-shadow: none; }
        }
    </style>
</head>
<body>
    <main class="page">
        <div class="header">
            <div class="header-actions">
                <a class="button" href="report.php">&larr; Back to Report</a>
            </div>
            <h1>Knitting MC/NO Report</h1>
        </div>

        <section class="card">
            <?php if ($reportError !== ''): ?>
                <div class="notice error"><?= h($reportError) ?></div>
            <?php else: ?>
                <input
                    class="search-input"
                    id="machineSearch"
                    type="search"
                    placeholder="Search MCNO / Dia / Brand / Model / Supplier"
                    aria-label="Search by machine number, dia, brand, model, or supplier">
                <p class="summary" id="reportSummary"><?= count($rows) ?> machine record(s)</p>
                <div class="table-wrap">
                    <table id="machineReportTable">
                        <thead>
                            <tr>
                                <th>Purchase Date</th>
                                <th>Machine NO</th>
                                <th>Machine Dia</th>
                                <th>Machine Brand</th>
                                <th>Machine Model</th>
                                <th>Machine Type</th>
                                <th>Machine O/T</th>
                                <th>Machine Floor No</th>
                                <th>Machine Capacity</th>
                                <th>Machine Origin</th>
                                <th>Machine Supplier</th>
                                <th>MCNO Adding Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rows)): ?>
                                <tr><td class="empty" colspan="12">No knitting machine records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($rows as $row): ?>
                                    <tr data-search="<?= h(strtoupper(
                                        (string)($row['MCNO'] ?? '') . ' ' .
                                        (string)($row['MCNODIA'] ?? '') . ' ' .
                                        (string)($row['MCNOBRAND'] ?? '') . ' ' .
                                        (string)($row['MCNOMODEL'] ?? '') . ' ' .
                                        (string)($row['MCNOSUPPLIER'] ?? '')
                                    )) ?>">
                                        <td><?= h(formatMachineReportDate($row['PDATE'] ?? '', 'd-m-Y')) ?></td>
                                        <td><?= h($row['MCNO'] ?? '') ?></td>
                                        <td><?= h($row['MCNODIA'] ?? '') ?></td>
                                        <td><?= h($row['MCNOBRAND'] ?? '') ?></td>
                                        <td><?= h($row['MCNOMODEL'] ?? '') ?></td>
                                        <td><?= h($row['MNTYPE'] ?? '') ?></td>
                                        <td><?= h($row['MCNOOT'] ?? '') ?></td>
                                        <td><?= h($row['MCNOFLOOR'] ?? '') ?></td>
                                        <td><?= h($row['MCNOCAPACITY'] ?? '') ?></td>
                                        <td><?= h($row['MCNOORIGIN'] ?? '') ?></td>
                                        <td><?= h($row['MCNOSUPPLIER'] ?? '') ?></td>
                                        <td><?= h(formatMachineReportDate($row['CREATEDMCNO'] ?? '', 'd-m-Y h:i:s A')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="no-results" id="noSearchResults" hidden>
                                    <td colspan="12">No matching machine records found.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
    <script>
        var machineSearch = document.getElementById('machineSearch');
        if (machineSearch) {
            var machineRows = Array.from(document.querySelectorAll('#machineReportTable tbody tr[data-search]'));
            var noSearchResults = document.getElementById('noSearchResults');
            var reportSummary = document.getElementById('reportSummary');

            machineSearch.addEventListener('input', function () {
                var searchTerm = machineSearch.value.trim().toUpperCase();
                var visibleCount = 0;
                machineRows.forEach(function (row) {
                    var isVisible = row.dataset.search.indexOf(searchTerm) !== -1;
                    row.hidden = !isVisible;
                    if (isVisible) visibleCount += 1;
                });
                if (noSearchResults) noSearchResults.hidden = visibleCount !== 0;
                reportSummary.textContent = visibleCount + ' machine record(s)';
            });
        }
    </script>
</body>
</html>
