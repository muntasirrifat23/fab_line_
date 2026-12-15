<?php
include 'config.php';

// ================= AJAX: GET STATUS DATA =================
if (isset($_GET['action']) && $_GET['action'] === 'get_status') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $search = isset($_GET['search']) ? trim($_GET['search']) : '';
    $conditions = [];

    if ($search !== '') {
        $s = mysqli_real_escape_string($db, $search);
        $conditions[] = "(p.PO_NUMBER LIKE '%$s%' OR p.SONO LIKE '%$s%' OR p.BUYER LIKE '%$s%' OR p.STYLE LIKE '%$s%' OR p.COLOR LIKE '%$s%')";
    }

    $where = count($conditions) > 0 ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $q = "SELECT p.KPTID, p.PROGRAM_NO, p.CREATED_DATE AS BUDAT, p.PO_NUMBER, p.SONO, p.BUYER, p.STYLE, p.COLOR, p.CATEGORY,
                 p.KNIT_M_DESCRIPTION,
                 p.FGSM, p.FDIA, p.O_T, p.FTYPE, p.YTYPE, p.CUSTOMER, p.YCOUNT, p.YBRAND, p.SL,
                 p.MCDIA, p.FEEDER_PLAN, p.LOT, p.SHIFT,
                 CAST(p.QTY AS DECIMAL(12,3)) AS QTY,
                 (SELECT COALESCE(SUM(CAST(i.QTY AS DECIMAL(12,3))), 0)
                    FROM knitting_input i
                   WHERE TRIM(COALESCE(i.PO_NUMBER, '')) = TRIM(COALESCE(p.PO_NUMBER, ''))
                     AND UPPER(TRIM(COALESCE(i.KNIT_M_DESCRIPTION, ''))) = UPPER(TRIM(COALESCE(p.KNIT_M_DESCRIPTION, '')))
                     AND UPPER(TRIM(COALESCE(i.COLOR, ''))) = UPPER(TRIM(COALESCE(p.COLOR, '')))) AS INPUT_QTY,
                 (SELECT COALESCE(SUM(CAST(i.QTY AS DECIMAL(12,3))), 0)
                    FROM knitting_input i
                   WHERE TRIM(COALESCE(i.PO_NUMBER, '')) = TRIM(COALESCE(p.PO_NUMBER, ''))
                     AND UPPER(TRIM(COALESCE(i.KNIT_M_DESCRIPTION, ''))) = UPPER(TRIM(COALESCE(p.KNIT_M_DESCRIPTION, '')))
                     AND UPPER(TRIM(COALESCE(i.COLOR, ''))) = UPPER(TRIM(COALESCE(p.COLOR, ''))))
                 - (SELECT COALESCE(SUM(CAST(p2.QTY AS DECIMAL(12,3))), 0)
                      FROM knitting_program p2
                     WHERE TRIM(COALESCE(p2.PO_NUMBER, '')) = TRIM(COALESCE(p.PO_NUMBER, ''))
                       AND UPPER(TRIM(COALESCE(p2.KNIT_M_DESCRIPTION, ''))) = UPPER(TRIM(COALESCE(p.KNIT_M_DESCRIPTION, '')))
                       AND UPPER(TRIM(COALESCE(p2.COLOR, ''))) = UPPER(TRIM(COALESCE(p.COLOR, '')))) AS REMAINING_QTY
           FROM knitting_program p
           $where
           ORDER BY p.KPTID DESC";

    $res = mysqli_query($db, $q);

    if (!$res) {
        echo json_encode(['success' => false, 'error' => mysqli_error($db)]);
        exit();
    }

    $data = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $row['REMAINING_QTY'] = round(max(floatval($row['REMAINING_QTY']), 0), 3);
        $row['INPUT_QTY'] = round(floatval($row['INPUT_QTY']), 3);
        $row['QTY'] = round(floatval($row['QTY']), 3);
        $data[] = $row;
    }

    echo json_encode(['success' => true, 'data' => $data]);
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Program Status | Report</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <link rel="stylesheet" href="css/bootstrap.min.css">
    <link rel="stylesheet" href="css/mycss.css">
    <style>
        body { padding: 18px; background: #f5f7fa; }
        .panel { background: #fff; padding: 18px; border-radius: 8px; box-shadow: 0 6px 18px rgba(20,30,50,0.06); }
        h1.title { font-weight: 700; color: #1f2937; margin-bottom: 18px; }
        .small-muted { font-size: 12px; color: #6b7280; }
        .stat-cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; margin-bottom: 18px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 16px 18px; border: 1px solid #e2e8f0; box-shadow: 0 4px 12px rgba(0,0,0,0.03); }
        .stat-card .stat-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #64748b; margin-bottom: 6px; }
        .stat-card .stat-value { font-size: clamp(18px, 2vw, 26px); font-weight: 800; line-height: 1.15; overflow-wrap: anywhere; }
        .stat-card.blue  .stat-value { color: #2563eb; }
        .stat-card.green .stat-value { color: #16a34a; }
        .stat-card.red   .stat-value { color: #dc2626; }
        .stat-card.gray  .stat-value { color: #475569; }
        .status-summary-layout { display: grid; grid-template-columns: minmax(280px, 0.9fr) minmax(0, 2fr); grid-template-areas: "search stats"; align-items: start; gap: 12px; margin-bottom: 18px; }
        .status-summary-layout .stat-cards { grid-area: stats; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin: 0; }
        .status-search-panel { grid-area: search; height: 100%; margin: 0; }
        .status-search-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .status-search-row .form-control { flex: 1 1 100%; min-width: 0; }
        .status-search-row .btn { margin: 0 !important; }
        .program-status-table th,
        .program-status-table td {
            white-space: nowrap;
            vertical-align: middle;
        }
        .program-status-table .program-no-cell {
            white-space: nowrap;
            min-width: 130px;
        }
        .program-status-header i,
        .status-search-row i { border: 0 !important; border-width: 0 !important; padding: 0 !important; box-shadow: none !important; }
        @media (max-width: 1100px) {
            .status-summary-layout { grid-template-columns: minmax(0, 1fr); grid-template-areas: "stats" "search"; }
            .status-summary-layout .stat-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .status-summary-layout .stat-card { min-width: 0; padding: 12px; }
            .status-summary-layout .stat-card .stat-value { font-size: clamp(17px, 5vw, 22px); }
            .program-status-header { display: grid !important; grid-template-columns: auto minmax(0, 1fr); gap: 12px !important; }
            .program-status-header h1.title { position: static !important; width: auto; margin: 0 !important; padding: 0; transform: none !important; text-align: left !important; font-size: clamp(.85rem, 3.4vw, 1.1rem) !important; }
            .program-status-header #backBtn { max-width: 100%; padding: 7px 9px !important; font-size: .75rem !important; }
        }
        #backBtn, .back-btn {
            background: #000000 !important;
            color: #ffffff !important;
            border: 2px solid #000000 !important;
            border-radius: 8px;
            padding: 10px 18px;
            font-weight: 600;
            transition: all 0.2s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            cursor: pointer;
        }
        #backBtn:hover, .back-btn:hover {
            background: #ffffff !important;
            border-color: #000000 !important;
            color: #000000 !important;
            text-decoration: none;
        }
    </style>
    <link rel="stylesheet" href="css/knitting-report-theme.css">
</head>
<body>
    <div class="container-fluid">
        <div class="d-flex justify-content-between align-items-center mb-3 knitting-report-header program-status-header">
            <button class="back-btn" id="backBtn">
                <i class="fa-solid fa-arrow-left" style="margin-right:6px;"></i> Back to Initial Page
            </button>
            <h1 class="title">Knitting Program Status</h1>
            <div></div>
        </div>

        <div class="status-summary-layout">
            <div class="stat-cards" id="statCards"></div>
            <div class="panel status-search-panel">
                <label class="form-label fw-semibold" style="font-size:larger;color:black;">Search PO / SO / Buyer / Style</label>
                <div class="status-search-row">
                    <input type="text" id="searchInput" class="form-control" placeholder="Enter PO Number, SO, Buyer..." autocomplete="off">
                    <button class="btn px-4" id="searchBtn" style="background:#2563eb;border:1px solid #2563eb;color:#fff;border-radius:8px;">
                        <i class="fa-solid fa-magnifying-glass me-1" style="margin-right:6px;"></i> Search
                    </button>
                    <button class="btn px-4" id="clearBtn" style="background:#6b7280;border:1px solid #6b7280;color:#fff;border-radius:8px;">
                        <i class="fa-solid fa-rotate-left me-1" style="margin-right:6px;"></i> Clear
                    </button>
                </div>
            </div>
        </div>

        <div class="panel">
            <div style="overflow-x:auto;">
                <table class="table table-bordered table-striped table-hover table-sm program-status-table">
                    <thead class="table-dark">
                        <tr>
                            <th>Date</th>
                            <th class="program-no-cell">Program No</th>
                            <th>PO Number</th>
                            <th>Color</th>
                            <th>Qty (Input)</th>
                            <th>Qty (Program)</th>
                            <th>Qty (Remaining)</th>
                            <th>Sono</th>
                            <th>Buyer</th>
                            <th>Style</th>
                            <th>Finish GSM</th>
                            <th>Finish Dia</th>
                            <th>O/T</th>
                            <th>Finish Type</th>
                            <th>Yarn Type</th>
                            <th>Customer</th>
                            <th>Yarn Count</th>
                            <th>Yarn Brand</th>
                            <th>SL</th>
                            <th>MC Dia</th>
                            
                            <th>Feeder Plan</th>
                            <th>Lot</th>
                            <th>Shift</th>
                            <th>Category</th>
                            <th>Material Description</th>
                        </tr>
                    </thead>
                    <tbody id="tableBody">
                        <tr><td colspan="25" class="text-center small-muted">Loading...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script src="jquery.min.js"></script>
    <script>
        function loadData(search) {
            var url = 'knitting_program_status.php?action=get_status';
            if (search) url += '&search=' + encodeURIComponent(search);

            $.get(url, function(resp) {
                if (!resp || !resp.success || !resp.data || resp.data.length === 0) {
                    $('#tableBody').html('<tr><td colspan="25" class="text-center small-muted">No data found</td></tr>');
                    renderStats(0, 0, 0, 0);
                    return;
                }

                var rows = resp.data;
                var tInput = 0, tProg = 0, tRemaining = 0;
                var inputAdded = {};
                var poNumbers = {};

                var tbody = '';
                rows.forEach(function(r) {
                    var qty = r.QTY || 0;
                    var input = r.INPUT_QTY || 0;
                    var rem = r.REMAINING_QTY || 0;
                    var poKey = normalizeKey(r.PO_NUMBER);
                    var targetKey = JSON.stringify([
                        poKey,
                        normalizeKey(r.KNIT_M_DESCRIPTION),
                        normalizeKey(r.COLOR)
                    ]);

                    tProg += qty;
                    if (poKey) poNumbers[poKey] = true;
                    if (!inputAdded[targetKey]) {
                        inputAdded[targetKey] = true;
                        tInput += input;
                        tRemaining += rem;
                    }

                    tbody += '<tr>' +
                        '<td>' + esc(formatDate(r.BUDAT)) + '</td>' +
                        '<td class="program-no-cell">' + esc(r.PROGRAM_NO) + '</td>' +
                        '<td class="fw-bold">' + esc(r.PO_NUMBER) + '</td>' +
                        '<td>' + esc(r.COLOR) + '</td>' +
                        '<td class="text-center text-dark">' + Number(input).toFixed(3) + '</td>' +
                        '<td class="text-center fw-bold text-dark">' + Number(qty).toFixed(3) + '</td>' +
                        '<td class="text-center text-danger fw-bold">' + Number(rem).toFixed(3) + '</td>' +
                        '<td>' + esc(r.SONO) + '</td>' +
                        '<td>' + esc(r.BUYER) + '</td>' +
                        '<td>' + esc(r.STYLE) + '</td>' +
                        '<td>' + esc(r.FGSM) + '</td>' +
                        '<td>' + esc(r.FDIA) + '</td>' +
                        '<td>' + esc(r.O_T) + '</td>' +
                        '<td>' + esc(r.FTYPE) + '</td>' +
                        '<td>' + esc(r.YTYPE) + '</td>' +
                        '<td>' + esc(r.CUSTOMER) + '</td>' +
                        '<td>' + esc(r.YCOUNT) + '</td>' +
                        '<td>' + esc(r.YBRAND) + '</td>' +
                        '<td>' + esc(r.SL) + '</td>' +
                        '<td>' + esc(r.MCDIA) + '</td>' +
                        '<td>' + esc(r.FEEDER_PLAN) + '</td>' +
                        '<td>' + esc(r.LOT) + '</td>' +
                        '<td>' + esc(r.SHIFT) + '</td>' +
                        '<td><span class="badge text-white" style="background-color:#111827;">' + esc(r.CATEGORY || 'N/A') + '</span></td>' +
                        '<td>' + esc(r.KNIT_M_DESCRIPTION) + '</td>' +
                        '</tr>';
                });

                renderStats(Object.keys(poNumbers).length, tInput, tProg, tRemaining);
                $('#tableBody').html(tbody);
            }, 'json').fail(function() {
                    $('#tableBody').html('<tr><td colspan="25" class="text-center text-danger small-muted">Error loading data</td></tr>');
            });
        }

        function renderStats(totalPO, totalInput, totalProg, totalRem) {
            $('#statCards').html(
                '<div class="stat-card blue"><div class="stat-label">Total PO</div><div class="stat-value">' + totalPO + '</div></div>' +
                '<div class="stat-card gray"><div class="stat-label">Total Input QTY</div><div class="stat-value">' + totalInput.toFixed(3) + '</div></div>' +
                '<div class="stat-card green"><div class="stat-label">Total Program QTY</div><div class="stat-value">' + totalProg.toFixed(3) + '</div></div>' +
                '<div class="stat-card red"><div class="stat-label">Total Remaining</div><div class="stat-value">' + totalRem.toFixed(3) + '</div></div>'
            );
        }

        function normalizeKey(value) {
            return String(value == null ? '' : value).trim().toUpperCase();
        }

        function formatDate(value) {
            var datePart = String(value == null ? '' : value).trim().slice(0, 10);
            var match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(datePart);
            return match ? match[3] + '-' + match[2] + '-' + match[1] : datePart;
        }

        function esc(v) { return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }

        $(function() {
            loadData();
            $('#searchBtn').on('click', function() { loadData($('#searchInput').val().trim()); });
            $('#clearBtn').on('click', function() { $('#searchInput').val(''); loadData(); });
            $('#searchInput').on('keyup', function(e) { if (e.key === 'Enter') loadData($(this).val().trim()); });
            $('#backBtn').on('click', function() { history.back(); });
        });
    </script>
</body>
</html>
