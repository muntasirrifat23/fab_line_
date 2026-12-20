<?php
session_start();
require_once 'config.php';
require_once 'quantity_precision.php';

if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit();
}
if (!can_access_knit_card_transfer($_SESSION)) {
    http_response_code(403);
    exit('You are not authorized to access Knit Card Transfer.');
}

$pageError = '';
$rows = [];
$machines = [];
$search = isset($_GET['search']) && is_scalar($_GET['search'])
    ? trim((string) $_GET['search'])
    : '';

if (empty($_SESSION['knit_card_transfer_csrf'])) {
    $_SESSION['knit_card_transfer_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['knit_card_transfer_csrf'];

try {
    ensure_knit_card_program_row_column($db);
    ensureThreeDecimalQuantity($db, 'knit_card');

    $kcProgramColumn = get_knit_card_program_col($db);
    $query = "SELECT kc.*,
                     kp.REMARKS AS prog_remarks,
                     kp.MCDIA AS prog_mcdia,
                     kp.CATEGORY AS prog_category,
                     COALESCE(prod.produced_qty, 0) AS PRODUCED_QTY,
                     GREATEST(COALESCE(kc.QTY, 0) - COALESCE(prod.produced_qty, 0), 0) AS REMAINING_QTY
              FROM knit_card kc
              LEFT JOIN knitting_program kp ON kp.KPTID = (
                  SELECT kp2.KPTID
                  FROM knitting_program kp2
                  WHERE kp2.PROGRAM_NO = kc.{$kcProgramColumn}
                     OR kp2.KPTID = kc.{$kcProgramColumn}
                  ORDER BY (kp2.PROGRAM_NO = kc.{$kcProgramColumn}) DESC, kp2.KPTID DESC
                  LIMIT 1
              )
              LEFT JOIN (
                  SELECT TRIM(KNITCARD) AS card_no, SUM(PQTY) AS produced_qty
                  FROM knitting_production
                  GROUP BY TRIM(KNITCARD)
              ) prod ON prod.card_no = TRIM(kc.KNITCARD)
              WHERE 1 = 1";
    $params = [];
    $types = '';

    if ($search !== '') {
        $query .= " AND (
            kc.PO_NUMBER LIKE ? OR kc.SONO LIKE ? OR kc.BUYER LIKE ? OR
            kc.STYLE LIKE ? OR kc.CUSTOMER LIKE ? OR kc.KNITCARD LIKE ? OR
            CAST(kc.{$kcProgramColumn} AS CHAR) LIKE ? OR kp.PROGRAM_NO LIKE ?
        )";
        $pattern = '%' . $search . '%';
        $params = array_fill(0, 8, $pattern);
        $types = 'ssssssss';
    }

    $query .= ' ORDER BY kc.KCTID DESC';
    $stmt = $db->prepare($query);
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare the Knit Card list query: ' . $db->error);
    }
    if ($params) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();

    $machineResult = $db->query(
        "SELECT machine_list.MCNO
         FROM (
             SELECT DISTINCT TRIM(MCNO) AS MCNO
             FROM knitting_mcno
             WHERE MCNO IS NOT NULL AND TRIM(MCNO) <> ''
         ) AS machine_list
         ORDER BY CAST(SUBSTRING_INDEX(machine_list.MCNO, '-', -1) AS UNSIGNED), machine_list.MCNO ASC"
    );
    if (!$machineResult) {
        throw new RuntimeException('Unable to load machine numbers: ' . $db->error);
    }
    while ($machineRow = $machineResult->fetch_assoc()) {
        $machines[] = $machineRow['MCNO'];
    }
    $machineResult->free();
} catch (Throwable $error) {
    error_log('Knit Card Transfer page error: ' . $error->getMessage());
    $pageError = 'Unable to load Knit Card transfer data. Please try again or contact an administrator.';
}

function knitCardTransferEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function knitCardTransferQuantity($value)
{
    return number_format((float) $value, 3, '.', '');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Knit Card Transfer | Purbani Fabrics</title>
    <link rel="stylesheet" href="css/bootstrap.min.css">
    <link rel="stylesheet" href="css/mycss.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <link rel="stylesheet" href="css/knitting-report-theme.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body.knit-card-transfer-page i { border: 0 !important; padding: 0 !important; }
        body { padding: clamp(8px, 2vw, 24px); background: #f4f7fb; color: #334155; }
        .report-container { width: 100%; max-width: none; padding: 0; }
        .report-page-header { position: sticky; top: 0; z-index: 1030; margin-bottom: 20px; }
        .report-page-header .header-spacer { width: 1px; }
        .knitting-page-header.production-page-header {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
            align-items: center;
            gap: 12px;
            min-height: 62px;
            padding: 12px 18px;
            border: 1px solid rgba(255, 255, 255, .08);
            border-radius: 10px;
            background: linear-gradient(135deg, #166534 0%, #15803d 50%, #16a34a 100%);
            box-shadow: 0 4px 12px rgba(15, 23, 42, .1);
            color: #fff;
        }
        .knitting-page-header h1 {
            grid-column: 2;
            grid-row: 1;
            margin: 0;
            color: #fff;
            text-align: center;
            font-size: clamp(1.2rem, 3vw, 1.5rem);
            font-weight: 800;
            white-space: nowrap;
        }
        .knitting-header-back {
            grid-column: 1;
            grid-row: 1;
            justify-self: start;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 9px 14px;
            border: 2px solid #000;
            border-radius: 8px;
            background: #000;
            color: #fff;
            text-decoration: none;
            font-size: 1rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .knitting-header-back:hover { background: #fff; color: #000; text-decoration: none; }
        .knit-card-report-sticky-controls { position: sticky; top: 62px; z-index: 1020; background: #f4f7fb; }
        .filter-panel, .content-panel { background: #fff; border: 1px solid #e4eaf1; border-radius: 14px; box-shadow: 0 4px 16px rgba(15, 23, 42, .05); }
        .filter-panel { margin-bottom: 18px; padding: 18px 20px; }
        .search-label { display: block; margin-bottom: 8px; color: #1e293b; font-size: 15px; font-weight: 700; }
        .search-controls { display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 9px; align-items: center; }
        .search-controls .form-control { min-width: 0; height: 44px; border-radius: 9px; }
        .search-submit, .search-clear { min-height: 44px; display: inline-flex; align-items: center; justify-content: center; gap: 7px; border-radius: 9px; padding: 0 18px; font-weight: 700; white-space: nowrap; }
        .search-submit { background: #2563eb; border-color: #2563eb; }
        .search-clear { border: 1px solid #cbd5e1; color: #475569; }
        .content-panel { padding: clamp(14px, 1.8vw, 22px); }
        .table-title-panel { padding-bottom: 0; margin-bottom: 0; border-radius: 14px 14px 0 0; }
        .table-data-panel { padding-top: 0; border-radius: 0 0 14px 14px; }
        .table-head { padding-bottom: 12px; }
        .table-title { color: #0f172a; font-size: 15px; font-weight: 700; }
        .table-data-panel .table-responsive {
            overflow-x: auto;
            overflow-y: auto;
            -webkit-overflow-scrolling: touch;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
        }
        .custom-table { min-width: 1940px; }
        .custom-table thead th { padding: 12px 14px; background: #0f172a; color: #f8fafc; white-space: nowrap; }
        .custom-table tbody td { padding: 10px 12px; vertical-align: middle; white-space: nowrap; }
        .cell-wrap {
            display: block;
            max-width: 560px;
            overflow-wrap: anywhere;
            white-space: normal !important;
        }
        .qty { font-variant-numeric: tabular-nums; font-weight: 650; }
        .remaining-positive { color: #047857; }
        .remaining-zero { color: #64748b; }
        .action-stack { min-width: 170px; }
        .action-stack .action-btn { width: auto; white-space: nowrap; }
        .modal-card-details { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
        .detail-box { padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; }
        .detail-box span { display: block; color: #64748b; font-size: .75rem; }
        .detail-box strong { display: block; margin-top: 3px; overflow-wrap: anywhere; }
        .transfer-feedback-fallback {
            position: fixed;
            top: 16px;
            right: 16px;
            z-index: 2000;
            display: none;
            max-width: min(440px, calc(100vw - 32px));
            padding: 14px 18px;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 8px 26px rgba(15, 23, 42, .2);
            font-weight: 650;
        }
        .transfer-feedback-fallback.is-visible { display: block; }
        .transfer-feedback-fallback.success { border-left: 5px solid #198754; color: #14532d; }
        .transfer-feedback-fallback.error { border-left: 5px solid #dc3545; color: #7f1d1d; }
        @media (max-width: 640px) {
            .report-page-header { margin-bottom: 16px; }
            .knitting-page-header.production-page-header { gap: 8px; padding: 10px; }
            .knitting-page-header h1 { font-size: clamp(.9rem, 3.4vw, 1.1rem); }
            .knitting-header-back { padding: 8px 10px; font-size: .85rem; }
            .filter-panel { padding: 14px; }
            .search-controls { grid-template-columns: minmax(0, 1fr) auto; }
            .search-controls .form-control { grid-column: 1 / -1; }
            .search-submit, .search-clear { width: 100%; padding: 0 10px; }
            .content-panel { padding: 12px; }
            .table-head { align-items: flex-start; }
            .modal-card-details { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 380px) { .search-controls { grid-template-columns: 1fr 1fr; } }
    </style>
</head>
<body class="knit-card-transfer-page">
<main class="container-fluid report-container">
    <header class="report-page-header knitting-page-header production-page-header">
        <a href="initialPage.php" class="knitting-header-back"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back</a>
        <h1>Knit Card Transfer</h1>
        <div class="header-spacer" aria-hidden="true"></div>
    </header>

    <?php if ($pageError !== ''): ?>
        <div class="alert alert-danger" role="alert"><?php echo knitCardTransferEscape($pageError); ?></div>
    <?php endif; ?>
    <?php if (!$machines && $pageError === ''): ?>
        <div class="alert alert-warning" role="alert">No machine numbers are available in the machine list.</div>
    <?php endif; ?>

    <div class="knit-card-report-sticky-controls">
        <div class="filter-panel search-panel">
            <form method="get" class="single-search-form">
                <label for="reportSearch" class="search-label">Search PO / SO / Buyer / Style</label>
                <div class="search-controls">
                    <input id="reportSearch" type="text" name="search" class="form-control"
                           placeholder="Enter PO No, SONO, Buyer, Style, Knit Card No..."
                           value="<?php echo knitCardTransferEscape($search); ?>">
                    <button type="submit" class="btn btn-primary search-submit">
                        <i class="fa-solid fa-magnifying-glass"></i> Search
                    </button>
                    <a href="knit_card_transfer.php" class="btn btn-light search-clear">
                        <i class="fa-solid fa-rotate-left"></i> Clear
                    </a>
                </div>
            </form>
        </div>

        <div class="content-panel table-title-panel">
            <div class="table-head">
                <div class="table-title"><i class="fa-solid fa-table-list"></i> Knit Card List</div>
            </div>
        </div>
    </div>

    <div class="content-panel table-data-panel">
        <div class="table-responsive">
            <table class="table custom-table align-middle mb-0">
                <thead>
                    <tr>
                        <th>Action</th>
                        <th>Card Date</th>
                        <th>Knit Card</th>
                        <th>PO No</th>
                        <th>Color</th>
                        <th>Card Qty (KG)</th>
                        <th>Produced (KG)</th>
                        <th>Remaining (KG)</th>
                        <th>M/C No</th>
                        <th>Change MCNO</th>
                        <th>SONO</th>
                        <th>Buyer</th>
                        <th>Customer</th>
                        <th>Style</th>
                        <th>Category</th>
                        <th>Shift</th>
                        <th>M/C Dia</th>
                        <th>Fabric Type</th>
                        <th>GSM</th>
                        <th>Finish Dia</th>
                        <th>Yarn Type</th>
                        <th>Yarn Count</th>
                        <th>Yarn Brand</th>
                        <th>Lot No</th>
                        <th>Remarks</th>
                        <th>Card Creation</th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($rows): ?>
                    <?php foreach ($rows as $row): ?>
                        <?php
                        $cardNumber = trim((string) ($row['KNITCARD'] ?? ''));
                        $remaining = (float) ($row['REMAINING_QTY'] ?? 0);
                        $createdDate = trim((string) ($row['CREATED_DATE'] ?? ''));
                        $createdTimestamp = $createdDate !== '' ? strtotime($createdDate) : false;
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center justify-content-center gap-1 action-stack">
                                <?php if ($machines): ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-primary action-btn js-machine-transfer"
                                        data-card-id="<?php echo (int) $row['KCTID']; ?>">
                                        <i class="fa-solid fa-right-left me-1"></i> Transfer
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary action-btn" disabled>Transfer</button>
                                <?php endif; ?>
                                <?php if ($remaining > 0): ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-outline-primary action-btn js-card-split"
                                        data-bs-toggle="modal"
                                        data-bs-target="#splitModal"
                                        data-card-id="<?php echo (int) $row['KCTID']; ?>"
                                        data-card-number="<?php echo knitCardTransferEscape($cardNumber !== '' ? $cardNumber : ('KC-' . $row['KCTID'])); ?>"
                                        data-po="<?php echo knitCardTransferEscape($row['PO_NUMBER'] ?? ''); ?>"
                                        data-machine="<?php echo knitCardTransferEscape($row['MCNO'] ?? ''); ?>"
                                        data-qty="<?php echo knitCardTransferQuantity($row['QTY'] ?? 0); ?>"
                                        data-produced="<?php echo knitCardTransferQuantity($row['PRODUCED_QTY'] ?? 0); ?>"
                                        data-remaining="<?php echo knitCardTransferQuantity($remaining); ?>">
                                        <i class="fa-solid fa-scissors me-1"></i> Split
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary action-btn" disabled>Split</button>
                                <?php endif; ?>
                                </div>
                            </td>
                            <td><?php echo knitCardTransferEscape($createdTimestamp !== false ? date('d-m-Y', $createdTimestamp) : $createdDate); ?></td>
                            <td class="fw-semibold"><?php echo knitCardTransferEscape($cardNumber !== '' ? $cardNumber : ('KC-' . $row['KCTID'])); ?></td>
                            <td class="fw-semibold"><?php echo knitCardTransferEscape($row['PO_NUMBER'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['COLOR'] ?? ''); ?></td>
                            <td class="qty"><?php echo knitCardTransferQuantity($row['QTY'] ?? 0); ?></td>
                            <td class="qty"><?php echo knitCardTransferQuantity($row['PRODUCED_QTY'] ?? 0); ?></td>
                            <td class="qty <?php echo $remaining > 0 ? 'remaining-positive' : 'remaining-zero'; ?>"><?php echo knitCardTransferQuantity($remaining); ?></td>
                            <td id="currentMachine-<?php echo (int) $row['KCTID']; ?>"><?php echo knitCardTransferEscape($row['MCNO'] ?? ''); ?></td>
                            <td>
                                <select
                                    class="form-select form-select-sm machine-change-select"
                                    id="targetMachine-<?php echo (int) $row['KCTID']; ?>"
                                    aria-label="Change MCNO for Knit Card <?php echo knitCardTransferEscape($cardNumber); ?>">
                                    <option value="">Select MCNO</option>
                                    <?php foreach ($machines as $machine): ?>
                                        <option value="<?php echo knitCardTransferEscape($machine); ?>"><?php echo knitCardTransferEscape($machine); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><?php echo knitCardTransferEscape($row['SONO'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['BUYER'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['CUSTOMER'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['STYLE'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape(!empty($row['CATEGORY']) ? $row['CATEGORY'] : ($row['prog_category'] ?? 'N/A')); ?></td>
                            <td><?php echo knitCardTransferEscape($row['SHIFT'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape(!empty($row['MCDIA']) ? $row['MCDIA'] : ($row['prog_mcdia'] ?? 'N/A')); ?></td>
                            <td><?php echo knitCardTransferEscape($row['FTYPE'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['FGSM'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['FDIA'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['YTYPE'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['YCOUNT'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['YBRAND'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape($row['LOT'] ?? ''); ?></td>
                            <td><?php echo knitCardTransferEscape(!empty($row['REMARKS']) ? $row['REMARKS'] : ($row['prog_remarks'] ?? '')); ?></td>
                            <td><?php echo knitCardTransferEscape(!empty($row['UNAME']) ? $row['UNAME'] : '-'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="26" class="py-5 text-center text-muted">No Knit Cards found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<div id="transferFeedbackFallback" class="transfer-feedback-fallback" role="status" aria-live="polite"></div>

<div class="modal fade" id="splitModal" tabindex="-1" aria-labelledby="splitModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="splitForm">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="splitModalLabel">Split Knit Card Quantity</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="modal-card-details">
                        <div class="detail-box"><span>Knit Card</span><strong id="splitDetailCard"></strong></div>
                        <div class="detail-box"><span>PO No</span><strong id="splitDetailPo"></strong></div>
                        <div class="detail-box"><span>M/C No</span><strong id="splitDetailMachine"></strong></div>
                        <div class="detail-box"><span>Current Qty</span><strong id="splitDetailQty"></strong></div>
                        <div class="detail-box"><span>Already Produced</span><strong id="splitDetailProduced"></strong></div>
                        <div class="detail-box"><span>Remaining Qty</span><strong id="splitDetailRemaining"></strong></div>
                    </div>
                    <input type="hidden" id="splitCardId" name="card_id">
                    <label class="form-label fw-semibold" for="splitQty">Qty to keep on this Knit Card (KG)</label>
                    <input class="form-control" type="number" id="splitQty" name="quantity" min="0.001" step="0.001" inputmode="decimal" required>
                    <div class="form-text mt-2">The entered quantity stays on this card number. The remainder is copied to the next suffix (for example, 200000011-A). The original quantity cannot be lower than already-produced quantity.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="submitSplitButton"><i class="fa-solid fa-scissors me-1"></i> Apply Split</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="js/bootstrap.bundle.min.js"></script>
<script>
    (function () {
        'use strict';
        var csrfToken = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        function postAction(payload) {
            return fetch('ajaxKnit_card_transfer.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok || !data.success) {
                        throw { message: data.message || 'Update failed.', remaining_qty: data.remaining_qty };
                    }
                    return data;
                });
            });
        }

        document.querySelectorAll('.js-machine-transfer').forEach(function (button) {
            button.addEventListener('click', function () {
                var cardId = button.getAttribute('data-card-id');
                var row = button.closest('tr');
                var machineSelect = document.getElementById('targetMachine-' + cardId);
                var machine = machineSelect.value;
                if (!machine) {
                    showTransferFeedback('error', 'Select a Change MCNO first.');
                    return;
                }

                button.disabled = true;
                button.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Saving';
                postAction({
                    action: 'change_mcno',
                    csrf_token: csrfToken,
                    card_id: cardId,
                    mcno: machine
                }).then(function (data) {
                    document.getElementById('currentMachine-' + cardId).textContent = machine;
                    machineSelect.value = '';
                    var splitButton = row.querySelector('.js-card-split');
                    if (splitButton) splitButton.setAttribute('data-machine', machine);
                    showTransferFeedback('success', data.message);
                }).catch(function (error) {
                    showTransferFeedback('error', error.message || 'Unable to contact the server. Please try again.');
                }).then(function () {
                    button.disabled = false;
                    button.innerHTML = '<i class="fa-solid fa-right-left me-1"></i> Transfer';
                });
            });
        });

        var splitModal = document.getElementById('splitModal');
        var splitForm = document.getElementById('splitForm');
        var splitSubmitButton = document.getElementById('submitSplitButton');
        var fallbackFeedback = document.getElementById('transferFeedbackFallback');
        var fallbackFeedbackTimer = null;

        function showTransferFeedback(icon, message) {
            if (window.Swal && typeof window.Swal.fire === 'function') {
                fallbackFeedback.classList.remove('is-visible');
                return window.Swal.fire({
                    icon: icon,
                    title: message,
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true
                });
            }

            fallbackFeedback.className = 'transfer-feedback-fallback ' + (icon === 'success' ? 'success' : 'error') + ' is-visible';
            fallbackFeedback.textContent = message;
            if (fallbackFeedbackTimer) window.clearTimeout(fallbackFeedbackTimer);
            return new Promise(function (resolve) {
                fallbackFeedbackTimer = window.setTimeout(function () {
                    fallbackFeedback.classList.remove('is-visible');
                    resolve();
                }, 2000);
            });
        }

        splitModal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            document.getElementById('splitCardId').value = button.getAttribute('data-card-id');
            document.getElementById('splitDetailCard').textContent = button.getAttribute('data-card-number');
            document.getElementById('splitDetailPo').textContent = button.getAttribute('data-po') || '-';
            document.getElementById('splitDetailMachine').textContent = button.getAttribute('data-machine') || '-';
            document.getElementById('splitDetailQty').textContent = button.getAttribute('data-qty') + ' KG';
            document.getElementById('splitDetailProduced').textContent = button.getAttribute('data-produced') + ' KG';
            document.getElementById('splitDetailRemaining').textContent = button.getAttribute('data-remaining') + ' KG';
            document.getElementById('splitQty').value = '';
            splitSubmitButton.disabled = false;
        });

        splitForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var splitQuantity = document.getElementById('splitQty');
            if (!splitForm.checkValidity()) {
                showTransferFeedback('error', 'Enter a valid split quantity with up to 3 decimal places.');
                splitQuantity.focus();
                return;
            }

            splitSubmitButton.disabled = true;
            splitSubmitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Splitting';
            postAction({
                action: 'split',
                csrf_token: csrfToken,
                card_id: document.getElementById('splitCardId').value,
                quantity: document.getElementById('splitQty').value.trim()
            }).then(function (data) {
                window.bootstrap.Modal.getOrCreateInstance(splitModal).hide();
                showTransferFeedback('success', data.message).then(function () {
                    window.location.reload();
                });
            }).catch(function (error) {
                var message = error.message || 'Unable to contact the server. Please try again.';
                if (typeof error.remaining_qty !== 'undefined' && error.remaining_qty !== null) {
                    message += ' Remaining quantity: ' + Number(error.remaining_qty).toFixed(3) + ' KG.';
                }
                showTransferFeedback('error', message);
                splitSubmitButton.disabled = false;
                splitSubmitButton.innerHTML = '<i class="fa-solid fa-scissors me-1"></i> Apply Split';
            });
        });

        var cellTextCanvas = document.createElement('canvas');
        var cellTextContext = cellTextCanvas.getContext('2d');
        document.querySelectorAll('.custom-table tbody td').forEach(function (cell) {
            if (cell.querySelector('button, a, select, input, textarea')) return;
            var value = cell.textContent.trim();
            if (value.length <= 28) return;

            var content = document.createElement('span');
            content.className = 'cell-wrap';
            content.title = value;
            var textWidth = value.length * 8;
            if (cellTextContext) {
                var textStyle = window.getComputedStyle(cell.querySelector('strong') || cell);
                cellTextContext.font = textStyle.font;
                textWidth = cellTextContext.measureText(value).width;
            }
            content.style.width = Math.max(220, Math.min(560, Math.ceil(textWidth / 2) + 32)) + 'px';
            while (cell.firstChild) content.appendChild(cell.firstChild);
            cell.appendChild(content);
        });
    })();
</script>
</body>
</html>
