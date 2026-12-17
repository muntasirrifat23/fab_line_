<?php
session_start();
require_once 'config.php';

if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit();
}

$rows = array();
$reportError = '';
if (!$db) {
    $reportError = 'Database connection failed. Please try again or contact the administrator.';
} else {
    try {
        $columnCheck = $db->query("SHOW COLUMNS FROM dyeing_mcno LIKE 'CREATEDMCNO'");
        if (!$columnCheck) {
            throw new RuntimeException($db->error);
        }
        $createdColumnMissing = $columnCheck->num_rows === 0;
        $columnCheck->free();

        if ($createdColumnMissing &&
            !$db->query('ALTER TABLE dyeing_mcno ADD COLUMN CREATEDMCNO DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER BUDAT')) {
            throw new RuntimeException($db->error);
        }

        $result = $db->query(
            'SELECT BUDAT, DMCNO, DCAPACITY
             FROM dyeing_mcno
             ORDER BY BUDAT DESC, DYID DESC'
        );
        if (!$result) {
            throw new RuntimeException($db->error);
        }
        while ($row = $result->fetch_assoc()) {
            $rows[] = $row;
        }
        $result->free();
    } catch (Throwable $error) {
        error_log('Dyeing MC/NO report load failed: ' . $error->getMessage());
        $reportError = 'Unable to load dyeing machine records. Please contact the administrator.';
    }
}

function dyeingMcnoEscape($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function formatDyeingMcnoDate($value, $format)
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
    <title>Dyeing MC/NO Report</title>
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
            border-radius: 10px;
            background: linear-gradient(135deg, #9f1239 0%, #e11d48 100%);
            box-shadow: 0 4px 12px rgba(15, 23, 42, .14);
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
        .header-actions { grid-column: 1; grid-row: 1; justify-self: start; }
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
            font: inherit;
        }
        .table-wrap { width: 100%; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 700px; }
        th, td { padding: 10px 12px; border: 1px solid #dbe3ee; text-align: left; white-space: nowrap; }
        th { background: #243b53; color: #fff; font-weight: 800; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .notice { padding: 12px 14px; border-radius: 8px; font-weight: 700; }
        .notice.error { background: #fee2e2; color: #991b1b; }
        .empty, .no-results td { color: #64748b; text-align: center; }
        @media (max-width: 600px) {
            body { padding: 14px 10px; }
            .header { gap: 8px; padding: 10px; }
            .header h1 { font-size: 1.05rem; }
            .button { min-height: 36px; padding: 7px 9px; font-size: .85rem; }
            .card { padding: 14px; }
        }
        @media print {
            body { padding: 0; background: #fff; }
            .header { background: #fff; border: 1px solid #333; box-shadow: none; }
            .header h1 { color: #000; }
            .header-actions, .search-input { display: none; }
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
            <h1>Dyeing MC/NO Report</h1>
        </div>

        <section class="card">
            <?php if ($reportError !== ''): ?>
                <div class="notice error"><?= dyeingMcnoEscape($reportError) ?></div>
            <?php else: ?>
                <input class="search-input" id="machineSearch" type="search" placeholder="Search DMC/NO Date / DMC/NO No / DMC/NO Capacity" aria-label="Search dyeing machine records">
                <p class="summary" id="reportSummary"><?= count($rows) ?> machine record(s)</p>
                <div class="table-wrap">
                    <table id="machineReportTable">
                        <thead>
                            <tr>
                                <th>DMC/NO Date</th>
                                <th>DMC/NO No</th>
                                <th>DMC/NO Capacity</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rows)): ?>
                                <tr><td class="empty" colspan="3">No dyeing machine records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($rows as $row): ?>
                                    <tr data-search="<?= dyeingMcnoEscape(strtoupper(
                                        (string)($row['BUDAT'] ?? '') . ' ' .
                                        (string)($row['DMCNO'] ?? '') . ' ' .
                                        (string)($row['DCAPACITY'] ?? '')
                                    )) ?>">
                                        <td><?= dyeingMcnoEscape(formatDyeingMcnoDate($row['BUDAT'] ?? '', 'd-m-Y')) ?></td>
                                        <td><?= dyeingMcnoEscape($row['DMCNO'] ?? '') ?></td>
                                        <td><?= dyeingMcnoEscape($row['DCAPACITY'] ?? '') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="no-results" id="noSearchResults" hidden>
                                    <td colspan="3">No matching dyeing machine records found.</td>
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
