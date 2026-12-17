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
        .page { width: 100%; max-width: 900px; margin: 0 auto; }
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
        table { width: 850px; border-collapse: collapse; min-width: 850px; table-layout: fixed; }
        th, td { padding: 10px 12px; border: 1px solid #dbe3ee; text-align: left; white-space: nowrap; }
        th { background: #243b53; color: #fff; font-weight: 800; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .print-btn {
            padding: 7px 12px;
            border: 0;
            border-radius: 7px;
            background: #0f766e;
            color: #fff;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
        }
        .print-btn:hover { background: #115e59; }
        .bulk-print-btn { margin: 0 0 12px; }
        .qr-print-area { display: none; }
        .qr-print-row {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8mm;
            margin-bottom: 8mm;
            break-inside: avoid;
        }
        .qr-label-card {
            min-width: 0;
            text-align: center;
            color: #000;
            font-family: Arial, sans-serif;
            break-inside: avoid;
        }
        .qr-print-text { font-size: 10pt; font-weight: 700; overflow-wrap: anywhere; }
        .qr-code { margin: 4px auto; width: 25mm; height: 25mm; }
        .qr-code img, .qr-code canvas { display: block; width: 25mm !important; height: 25mm !important; margin: 0 auto; }
        .table-actions { display: flex; justify-content: flex-start; }
        .select-column { width: 130px; min-width: 130px; }
        .notice { padding: 12px 14px; border-radius: 8px; font-weight: 700; }
        .notice.error { background: #fee2e2; color: #991b1b; }
        .empty, .no-results td { color: #64748b; text-align: center; }
        @media (max-width: 600px) {
            body { padding: 14px 10px; }
            .header {
                grid-template-columns: minmax(0, 1fr) auto;
                grid-template-rows: auto auto;
                gap: 8px;
                padding: 10px;
            }
            .header h1 { grid-column: 1 / -1; grid-row: 2; font-size: 1.05rem; }
            .button { min-height: 36px; padding: 7px 9px; font-size: .85rem; }
            .print-btn { padding: 7px 9px; font-size: .85rem; }
            .card { padding: 14px; }
            .qr-print-row { gap: 4mm; }
            .qr-print-text { font-size: 8pt; }
        }
        @page { size: A4; margin: 8mm; }
        @media print {
            body { margin: 0; padding: 0; background: #fff; }
            body > *:not(.qr-print-area) { display: none !important; }
            .qr-print-area { display: block !important; }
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
                <input class="search-input" id="machineSearch" type="search" placeholder="Search DMC/NO Date / DMC/NO No / DMC/NO Capacity (KG)" aria-label="Search dyeing machine records">
                <p class="summary" id="reportSummary"><?= count($rows) ?> machine record(s)</p>
                <?php if (!empty($rows)): ?>
                    <div class="table-actions">
                        <button class="print-btn bulk-print-btn" id="printSelectedMachines" type="button">Print Selected (4 per row)</button>
                    </div>
                <?php endif; ?>
                <div class="table-wrap">
                    <table id="machineReportTable">
                        <colgroup>
                            <col style="width: 130px">
                            <col style="width: 150px">
                            <col style="width: 190px">
                            <col style="width: 160px">
                            <col style="width: 220px">
                        </colgroup>
                        <thead>
                            <tr>
                                <th class="select-column"><label><input type="checkbox" id="selectAllMachines"> Select All</label></th>
                                <th>Print MC/NO</th>
                                <th>DMC/NO Date</th>
                                <th>DMC/NO No</th>
                                <th>DMC/NO Capacity (KG)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rows)): ?>
                                <tr><td class="empty" colspan="5">No dyeing machine records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($rows as $row): ?>
                                    <tr data-search="<?= dyeingMcnoEscape(strtoupper(
                                        (string)($row['BUDAT'] ?? '') . ' ' .
                                        (string)($row['DMCNO'] ?? '') . ' ' .
                                        (string)($row['DCAPACITY'] ?? '')
                                    )) ?>">
                                        <td><input type="checkbox" class="machine-select" aria-label="Select DMC/NO <?= dyeingMcnoEscape($row['DMCNO'] ?? '') ?>"></td>
                                        <td>
                                            <button
                                                class="print-btn"
                                                type="button"
                                                data-dmcno="<?= dyeingMcnoEscape($row['DMCNO'] ?? '') ?>"
                                                data-capacity="<?= dyeingMcnoEscape($row['DCAPACITY'] ?? '') ?>">
                                                Print MC/NO
                                            </button>
                                        </td>
                                        <td><?= dyeingMcnoEscape(formatDyeingMcnoDate($row['BUDAT'] ?? '', 'd-m-Y')) ?></td>
                                        <td><?= dyeingMcnoEscape($row['DMCNO'] ?? '') ?></td>
                                        <td><strong><?= dyeingMcnoEscape($row['DCAPACITY'] ?? '') ?><?= trim((string)($row['DCAPACITY'] ?? '')) !== '' ? ' KG' : '' ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr class="no-results" id="noSearchResults" hidden>
                                    <td colspan="5">No matching dyeing machine records found.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>
    <div class="qr-print-area" aria-hidden="true">
        <div id="qrPrintBox"></div>
    </div>
    <script src="js/qrcode.min.js"></script>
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
                updateSelectAllState();
            });
        }

        function updateSelectAllState() {
            var selectAll = document.getElementById('selectAllMachines');
            if (!selectAll) return;

            var visibleCheckboxes = Array.from(document.querySelectorAll('#machineReportTable tbody tr[data-search]:not([hidden]) .machine-select'));
            var selectedCount = visibleCheckboxes.filter(function (checkbox) { return checkbox.checked; }).length;
            selectAll.checked = visibleCheckboxes.length > 0 && selectedCount === visibleCheckboxes.length;
            selectAll.indeterminate = selectedCount > 0 && selectedCount < visibleCheckboxes.length;
        }

        var selectAllMachines = document.getElementById('selectAllMachines');
        if (selectAllMachines) {
            selectAllMachines.addEventListener('change', function () {
                document.querySelectorAll('#machineReportTable tbody tr[data-search]:not([hidden]) .machine-select').forEach(function (checkbox) {
                    checkbox.checked = selectAllMachines.checked;
                });
                updateSelectAllState();
            });
        }

        var machineReportTable = document.getElementById('machineReportTable');
        if (machineReportTable) {
            machineReportTable.addEventListener('change', function (event) {
                if (event.target.classList.contains('machine-select')) updateSelectAllState();
            });
            machineReportTable.addEventListener('click', function (event) {
                var button = event.target.closest('.print-btn');
                if (!button) return;

                printQrRecords([{
                    dmcno: button.dataset.dmcno || '',
                    capacity: button.dataset.capacity || ''
                }]);
            });
        }

        function printQrRecords(records) {
            if (!records.length) {
                alert('Please select at least one machine record to print.');
                return;
            }
            if (records.some(function (record) { return !record.dmcno.trim(); })) {
                alert('A DMC/NO number is missing; QR codes cannot be printed.');
                return;
            }
            if (typeof QRCode === 'undefined') {
                alert('QR code library failed to load. Please refresh and try again.');
                return;
            }

            var printBox = document.getElementById('qrPrintBox');
            printBox.innerHTML = '';
            records.forEach(function (record, index) {
                if (index % 4 === 0) {
                    var row = document.createElement('div');
                    row.className = 'qr-print-row';
                    printBox.appendChild(row);
                }

                var card = document.createElement('div');
                card.className = 'qr-label-card';
                var machineLabel = document.createElement('div');
                machineLabel.className = 'qr-print-text';
                machineLabel.textContent = 'DMC/NO: ' + record.dmcno;
                var qrHolder = document.createElement('div');
                qrHolder.className = 'qr-code';
                var capacityLabel = document.createElement('div');
                capacityLabel.className = 'qr-print-text';
                var capacity = String(record.capacity || '').trim();
                capacityLabel.textContent = 'Capacity: ' + capacity + (capacity ? ' KG' : '');
                card.appendChild(machineLabel);
                card.appendChild(qrHolder);
                card.appendChild(capacityLabel);
                printBox.lastElementChild.appendChild(card);

                new QRCode(qrHolder, {
                    text: record.dmcno,
                    width: 96,
                    height: 96,
                    colorDark: '#000000',
                    colorLight: '#ffffff',
                    correctLevel: QRCode.CorrectLevel.H
                });
            });

            window.setTimeout(function () {
                window.print();
            }, 200);
        }

        function getSelectedMachineRecords() {
            return Array.from(document.querySelectorAll('#machineReportTable tbody tr[data-search]'))
                .filter(function (row) { return row.querySelector('.machine-select').checked; })
                .map(function (row) {
                    var button = row.querySelector('.print-btn');
                    return {
                        dmcno: button.dataset.dmcno || '',
                        capacity: button.dataset.capacity || ''
                    };
                });
        }

        var printSelectedMachines = document.getElementById('printSelectedMachines');
        if (printSelectedMachines) {
            printSelectedMachines.addEventListener('click', function () {
                printQrRecords(getSelectedMachineRecords());
            });
        }
    </script>
</body>
</html>
