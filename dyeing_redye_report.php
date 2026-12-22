<?php
session_start();
require_once 'config.php';

if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dyeing Reprocess Report</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <link rel="stylesheet" href="css/dyeing-report-print.css?v=3">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 16px; background: #f1f5f9; color: #1e293b; font-family: 'Segoe UI', Roboto, system-ui, sans-serif; }
        .report-header { display: flex; align-items: center; gap: 16px; min-height: 58px; margin-bottom: 16px; padding: 10px 14px; border: 1px solid #fb7185; border-radius: 12px; background: linear-gradient(115deg, #9f1239, #e11d48); box-shadow: 0 8px 20px rgba(15,23,42,.18); color: #fff; }
        .report-header h1 { flex: 1; margin: 0; color: #fff; text-align: center; font-size: 1.55rem; font-weight: 800; }
        .record-count { min-width: 90px; margin: 0; color: #fff; text-align: right; font-size: .88rem; font-weight: 700; }
        .search-panel, .table-card { margin-bottom: 16px; overflow: hidden; border: 1px solid #dbe3ee; border-radius: 10px; background: #fff; box-shadow: 0 4px 12px rgba(15,23,42,.04); }
        .search-panel { padding: 12px; }
        .search-row { display: flex; gap: 8px; }
        .search-row input { flex: 1; min-width: 180px; padding: 10px 13px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 1rem; outline: none; }
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; padding: 9px 14px; border: 0; border-radius: 8px; color: #fff; font-weight: 700; cursor: pointer; text-decoration: none; white-space: nowrap; }
        .btn-back { background: #111827; }
        .btn-search { background: #2563eb; }
        .btn-clear { background: #64748b; }
        .btn-print { padding: 6px 10px; background: #16a34a; }
        .btn-print:disabled { opacity: .6; cursor: wait; }
        .table-scroll { overflow: auto; max-height: calc(100vh - 190px); }
        .report-table { width: 100%; min-width: 2350px; border-collapse: separate; border-spacing: 0; font-size: .88rem; }
        .report-table thead th { position: sticky; top: 0; z-index: 3; padding: 10px 8px; border-bottom: 3px solid #e11d48; background: #334155; color: #fff; text-align: left; white-space: nowrap; }
        .report-table tbody td { padding: 8px; border-bottom: 1px solid #e5e7eb; white-space: nowrap; vertical-align: middle; }
        .report-table tbody tr:nth-child(even) { background: #f8fafc; }
        .report-table tbody tr:hover { background: #eff6ff; }
        .process-list { display: flex; flex-wrap: wrap; gap: 4px; }
        .process-chip { padding: 3px 7px; border: 1px solid #99d5c9; border-radius: 6px; background: #e6f8f3; color: #075e54; font-size: .78rem; font-weight: 700; }
        .empty-row td, .error-row td { padding: 28px; color: #64748b; text-align: center; font-weight: 700; }
        .error-row td { color: #b91c1c; }
        @media (max-width: 700px) {
            body { padding: 10px; }
            .report-header { flex-wrap: wrap; gap: 8px; }
            .report-header h1 { order: -1; flex-basis: 100%; font-size: 1.3rem; }
            .record-count { flex: 1; }
            .search-row { flex-wrap: wrap; }
            .search-row input { flex-basis: 100%; }
        }
    </style>
</head>
<body>
    <main>
        <header class="report-header no-print">
            <a class="btn btn-back" href="report.php"><i class="fa-solid fa-arrow-left"></i> Back to Report</a>
            <h1>Dyeing Reprocess Report</h1>
            <p class="record-count" id="recordCount">Loading...</p>
        </header>
        <div class="search-panel no-print">
            <div class="search-row">
                <input type="search" id="reportSearch" placeholder="Search Batch / Roll / PO Number / Reprocess">
                <button class="btn btn-search" id="searchBtn" type="button"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
                <button class="btn btn-clear" id="clearBtn" type="button"><i class="fa-solid fa-rotate-left"></i> Clear</button>
            </div>
        </div>
        <div class="table-card">
            <div class="table-scroll">
                <table class="report-table">
                    <thead><tr id="reportHeader"></tr></thead>
                    <tbody id="reportBody"></tbody>
                </table>
            </div>
        </div>
    </main>
    <section class="dyeing-print-report" id="dyeingPrintReport" aria-hidden="true"></section>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="js/dyeing-report-print.js?v=2"></script>
    <script>
        var reportRows = [];
        var processFields = [
            'SILICON', 'NONSILICON', 'NWASH', 'EWASH', 'ENZYME', 'NONENZYME',
            'PEACH', 'BRUSH', 'AOP', 'SOFTENER', 'NONSOFTENER', 'OTHERS',
            'SHEARING', 'SINGEING', 'HEAT_SET'
        ];
        var reportColumns = [
            ['ACTION', 'ACTION'],
            ['BCARD', 'Batch'],
            ['ROLL', 'Roll'],
            ['FT', 'F/T'],
            ['PO_NUMBER', 'PO Number'],
            ['COLOR', 'Color'],
            ['BODY_QTY', 'Body Qty'],
            ['RIB_QTY', 'Rib Qty'],
            ['NECK_QTY', 'Neck Qty'],
            ['MCNO', 'MCNO'],
            ['DCOUNT', 'Load Count'],
            ['REDYEING', 'REDYEING'],
            ['FSTART', 'FSTART'],
            ['DR_OWASH', 'DR_OWASH'],
            ['DR_EBP', 'DR_EBP'],
            ['DR_FT', 'DR_FT'],
            ['DR_LW', 'DR_LW'],
            ['DR_RD', 'DR_RD'],
            ['DR_OTHERS', 'DR_OTHERS'],
            ['SONO', 'SONO'],
            ['BUYER', 'Buyer'],
            ['STYLE', 'Style'],
            ['MCDIA', 'MC Dia'],
            ['CUSTOMER', 'Customer'],
            ['O_T', 'O / T'],
            ['SL', 'SL/VQ'],
            ['FTYPE', 'Fabrics Type'],
            ['FGSM', 'Finish GSM'],
            ['FDIA', 'Finish Dia'],
            ['YTYPE', 'Yarn Type'],
            ['YCOUNT', 'Yarn Count'],
            ['YBRAND', 'Yarn Brand'],
            ['PROCESS', 'Process'],
            ['SHIFT', 'Shift'],
            ['START_TIME', 'Start Time'],
            ['END_TIME', 'End Time'],
            ['OPERATOR', 'Operator'],
            ['OP_ID', 'OP Id']
        ];

        function setHeaders() {
            var header = document.getElementById('reportHeader');
            reportColumns.forEach(function(column) {
                var cell = document.createElement('th');
                cell.textContent = column[1];
                if (column[0] === 'ACTION') cell.className = 'action-column';
                header.appendChild(cell);
            });
        }

        function processChips(row) {
            var activeFields = processFields.filter(function(field) {
                return String(row[field] || '').trim() !== '';
            });
            if (!activeFields.length) return document.createTextNode('-');

            var list = document.createElement('div');
            list.className = 'process-list';
            activeFields.forEach(function(field) {
                var chip = document.createElement('span');
                chip.className = 'process-chip';
                chip.textContent = row[field];
                list.appendChild(chip);
            });
            return list;
        }

        function printBatch(groupKey) {
            var batchRows = reportRows.filter(function(row) {
                return JSON.stringify([String(row.BCARD || ''), String(row.DCOUNT || '1')]) === groupKey;
            });
            DyeingReportPrint.print(batchRows.length ? batchRows[0].BCARD : '', batchRows);
        }

        function renderReport(rows, errorMessage) {
            var body = document.getElementById('reportBody');
            body.replaceChildren();
            document.getElementById('recordCount').textContent = rows.length + ' roll(s)';
            if (errorMessage) {
                var errorRow = body.insertRow();
                errorRow.className = 'error-row';
                var errorCell = errorRow.insertCell();
                errorCell.colSpan = reportColumns.length;
                errorCell.textContent = errorMessage;
                return;
            }
            if (!rows.length) {
                var emptyRow = body.insertRow();
                emptyRow.className = 'empty-row';
                var emptyCell = emptyRow.insertCell();
                emptyCell.colSpan = reportColumns.length;
                emptyCell.textContent = 'No reprocess data found.';
                return;
            }

            var groups = new Map();
            rows.forEach(function(row) {
                var key = JSON.stringify([String(row.BCARD || ''), String(row.DCOUNT || '1')]);
                if (!groups.has(key)) groups.set(key, []);
                groups.get(key).push(row);
            });

            groups.forEach(function(group, groupKey) {
                group.forEach(function(row, index) {
                    var tableRow = body.insertRow();
                    if (index === 0) {
                        var actionCell = tableRow.insertCell();
                        actionCell.rowSpan = group.length;
                        actionCell.className = 'action-column';
                        var button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'btn btn-print no-print';
                        button.innerHTML = '<i class="fa-solid fa-print"></i> Print';
                        button.addEventListener('click', function() {
                            printBatch(groupKey);
                        });
                        actionCell.appendChild(button);

                        var batchCell = tableRow.insertCell();
                        batchCell.rowSpan = group.length;
                        batchCell.textContent = String(group[0].BCARD || '');
                    }

                    reportColumns.slice(2).forEach(function(column) {
                        var cell = tableRow.insertCell();
                        if (column[0] === 'PROCESS') {
                            if (index === 0) {
                                cell.rowSpan = group.length;
                                cell.appendChild(processChips(group[0]));
                            } else {
                                tableRow.deleteCell(tableRow.cells.length - 1);
                            }
                            return;
                        }
                        var value = row[column[0]];
                        cell.textContent = value === null || value === undefined ? '' : String(value);
                    });
                });
            });
        }

        function applySearch() {
            var query = document.getElementById('reportSearch').value.trim().toLowerCase();
            var rows = query ? reportRows.filter(function(row) {
                return Object.keys(row).some(function(key) {
                    return String(row[key] === null || row[key] === undefined ? '' : row[key])
                        .toLowerCase().indexOf(query) !== -1;
                });
            }) : reportRows;
            renderReport(rows);
        }

        function loadReport() {
            fetch('ajaxDyeing_redye_report.php', {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function(response) {
                    return response.json().then(function(data) {
                        if (!response.ok || !data.success) {
                            throw new Error(data.message || 'Could not load reprocess data.');
                        }
                        return data;
                    });
                })
                .then(function(data) {
                    if (!Array.isArray(data.data)) {
                        throw new Error('The reprocess report returned invalid data.');
                    }
                    reportRows = data.data;
                    applySearch();
                })
                .catch(function(error) {
                    renderReport([], error.message || 'Could not load reprocess data.');
                });
        }

        document.getElementById('searchBtn').addEventListener('click', applySearch);
        document.getElementById('clearBtn').addEventListener('click', function() {
            document.getElementById('reportSearch').value = '';
            applySearch();
        });
        document.getElementById('reportSearch').addEventListener('keydown', function(event) {
            if (event.key === 'Enter') applySearch();
        });

        setHeaders();
        loadReport();
    </script>
</body>
</html>
