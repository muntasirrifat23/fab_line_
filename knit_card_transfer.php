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
$actionFilter = isset($_GET['action_filter']) && is_scalar($_GET['action_filter'])
    ? (string) $_GET['action_filter']
    : 'all';
if (!in_array($actionFilter, ['all', 'transfer', 'split'], true)) {
    $actionFilter = 'all';
}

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

    if ($actionFilter !== 'all') {
        $rows = array_values(array_filter($rows, function ($row) use ($actionFilter, $machines) {
            $producedQty = (float) ($row['PRODUCED_QTY'] ?? 0);
            $remainingQty = (float) ($row['REMAINING_QTY'] ?? 0);

            if ($actionFilter === 'transfer') {
                return !empty($machines) && $producedQty === 0.0;
            }

            return $remainingQty > 0;
        }));
    }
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
        .knit-card-report-sticky-controls { position: sticky; top: var(--knit-card-transfer-header-height, 62px); z-index: 1020; background: #f4f7fb; }
        .filter-panel, .content-panel { background: #fff; border: 1px solid #e4eaf1; border-radius: 14px; box-shadow: 0 4px 16px rgba(15, 23, 42, .05); }
        .filter-panel { margin-bottom: 18px; padding: 18px 20px; }
        .search-label { display: block; margin-bottom: 8px; color: #1e293b; font-size: 15px; font-weight: 700; }
        .search-controls { display: grid; grid-template-columns: minmax(0, 1fr) auto auto 170px; gap: 9px; align-items: center; }
        .search-controls .form-control { min-width: 0; height: 44px; border-radius: 9px; }
        .action-filter-select { min-width: 0; height: 44px; border-radius: 9px; border-color: #cbd5e1; color: #334155; font-weight: 650; text-align: center; text-align-last: center; }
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
            max-height: max(120px, calc(100vh - var(--knit-card-transfer-sticky-height, 300px) - 24px));
            -webkit-overflow-scrolling: touch;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
        }
        .custom-table { min-width: 1940px; border-collapse: separate; border-spacing: 0; }
        .custom-table thead th { position: sticky; top: 0; z-index: 20; padding: 12px 14px; background: #0f172a; background-clip: padding-box; color: #f8fafc; white-space: nowrap; }
        .custom-table tbody td { padding: 10px 12px; vertical-align: middle; white-space: nowrap; }
        .machine-change-select {
            min-width: 132px;
            height: 34px;
            padding: 5px 30px 5px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            background-color: #f8fafc;
            color: #334155;
            font-weight: 600;
            box-shadow: 0 1px 3px rgba(15, 23, 42, .08);
            transition: border-color .15s ease, box-shadow .15s ease, background-color .15s ease;
        }
        .machine-change-select:not(:disabled):hover { border-color: #2563eb; background-color: #fff; }
        .machine-change-select:focus { border-color: #2563eb; outline: 0; box-shadow: 0 0 0 3px rgba(37, 99, 235, .16); }
        .machine-change-select:disabled { border-color: #b8c0cc; background-color: #c0c0c0; color: #000; opacity: 1; cursor: not-allowed; }
        .action-unavailable { border-color: #c0c0c0 !important; background: #c0c0c0 !important; color: #000 !important; opacity: 1 !important; cursor: not-allowed; }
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
        .action-stack .js-card-split { background: #7c3aed; border-color: #7c3aed; color: #fff; }
        .action-stack .js-card-split:hover { background: #6d28d9; border-color: #6d28d9; color: #fff; }
        .split-editor-row > td { padding: 14px !important; background: #f8fafc; white-space: normal !important; }
        .split-editor-card { width: 100%; max-width: calc(100vw - 80px); padding: 14px; border: 1px solid #cbd5e1; border-radius: 12px; background: #fff; box-shadow: 0 4px 14px rgba(15, 23, 42, .08); }
        .split-editor-form { display: flex; align-items: flex-end; gap: 12px; flex-wrap: wrap; }
        .split-qty-field { flex: 0 1 300px; min-width: 0; max-width: 300px; }
        .split-editor-actions { display: flex; gap: 8px; }
        .split-editor-actions .js-submit-split { background: #198754; border-color: #198754; color: #fff; }
        .split-editor-actions .js-cancel-split { background: #dc3545; border-color: #dc3545; color: #fff; }
        .split-success-popup .swal2-title { font-weight: 650; }
        .split-success-popup .split-success-copy { margin: 0; font-size: 1.2rem; font-weight: 600; line-height: 1.5; }
        .detail-box { padding: 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; }
        .detail-box span { display: block; color: #64748b; font-size: .75rem; }
        .detail-box strong { display: block; margin-top: 3px; overflow-wrap: anywhere; }
        .transfer-feedback-fallback {
            position: fixed;
            top: 16px;
            right: 16px;
            z-index: 2000;
            display: none;
            max-width: min(560px, calc(100vw - 32px));
            padding: 14px 18px;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 8px 26px rgba(15, 23, 42, .2);
            font-weight: 650;
            white-space: pre-line;
        }
        .transfer-feedback-fallback.is-visible { display: block; }
        .transfer-feedback-fallback.success { max-width: min(500px, calc(100vw - 32px)); border-left: 5px solid #198754; color: #14532d; }
        .transfer-feedback-fallback.error { border-left: 5px solid #dc3545; color: #7f1d1d; }
        @media (max-width: 640px) {
            .report-page-header { margin-bottom: 16px; }
            .knitting-page-header.production-page-header { gap: 8px; padding: 10px; }
            .knitting-page-header h1 { font-size: clamp(.9rem, 3.4vw, 1.1rem); }
            .knitting-header-back { padding: 8px 10px; font-size: .85rem; }
            .filter-panel { padding: 14px; }
            .search-controls { grid-template-columns: minmax(0, 1fr) auto; }
            .search-controls .form-control, .action-filter-select { grid-column: 1 / -1; }
            .search-submit, .search-clear { width: 100%; padding: 0 10px; }
            .content-panel { padding: 12px; }
            .table-head { align-items: flex-start; }
            .split-editor-form { gap: 8px; }
            .split-editor-actions { gap: 5px; }
            .split-editor-actions .btn { padding-right: 8px; padding-left: 8px; white-space: nowrap; }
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
                    <select class="form-select action-filter-select" name="action_filter" aria-label="Filter cards by available action" onchange="this.form.submit()">
                        <option value="all" <?php echo $actionFilter === 'all' ? 'selected' : ''; ?>>All Cards</option>
                        <option value="transfer" <?php echo $actionFilter === 'transfer' ? 'selected' : ''; ?>>Transfer Only</option>
                        <option value="split" <?php echo $actionFilter === 'split' ? 'selected' : ''; ?>>Split Only</option>
                    </select>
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
                        $produced = (float) ($row['PRODUCED_QTY'] ?? 0);
                        $canChangeMachine = $produced === 0.0;
                        $remaining = (float) ($row['REMAINING_QTY'] ?? 0);
                        $createdDate = trim((string) ($row['CREATED_DATE'] ?? ''));
                        $createdTimestamp = $createdDate !== '' ? strtotime($createdDate) : false;
                        ?>
                        <tr>
                            <td>
                                <div class="d-flex align-items-center justify-content-center gap-1 action-stack">
                                <?php if ($actionFilter !== 'split'): ?>
                                <?php if ($machines && $canChangeMachine): ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm btn-primary action-btn js-machine-transfer"
                                        data-card-id="<?php echo (int) $row['KCTID']; ?>">
                                        <i class="fa-solid fa-right-left me-1"></i> Transfer
                                    </button>
                                <?php else: ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm action-btn action-unavailable"
                                        title="<?php echo $canChangeMachine ? 'No machine numbers are available.' : 'M/C No can only be changed before production.'; ?>"
                                        disabled><i class="fa-solid fa-right-left me-1" aria-hidden="true"></i> Transfer</button>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($actionFilter !== 'transfer'): ?>
                                <?php if ($remaining > 0): ?>
                                    <button
                                        type="button"
                                        class="btn btn-sm action-btn js-card-split"
                                        aria-expanded="false"
                                        data-card-id="<?php echo (int) $row['KCTID']; ?>"
                                        data-remaining="<?php echo knitCardTransferQuantity($remaining); ?>">
                                        <i class="fa-solid fa-scissors me-1"></i> Split
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm action-btn action-unavailable" title="No remaining quantity to split." disabled>
                                        <i class="fa-solid fa-scissors me-1" aria-hidden="true"></i> Split
                                    </button>
                                <?php endif; ?>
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
                                    aria-label="Change MCNO for Knit Card <?php echo knitCardTransferEscape($cardNumber); ?>"
                                    title="<?php echo $canChangeMachine ? 'Select a new machine number.' : 'M/C No can only be changed before production.'; ?>"
                                    <?php echo $canChangeMachine ? '' : 'disabled'; ?>>
                                    <option value=""><?php echo $canChangeMachine ? 'Select MCNO' : 'Locked after production'; ?></option>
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

<template id="splitEditorTemplate">
    <tr class="split-editor-row">
        <td colspan="26">
            <section class="split-editor-card" aria-label="Split Knit Card quantity">
                <form class="js-split-form">
                    <input type="hidden" class="js-split-card-id" name="card_id">
                    <div class="split-editor-form">
                        <div class="split-qty-field">
                            <label class="form-label fw-semibold" for="splitQtyInput">Split Qty from Remaining (KG)</label>
                            <input class="form-control js-split-qty" id="splitQtyInput" type="number" name="quantity" min="0.001" step="0.001" inputmode="decimal" required>
                        </div>
                        <div class="split-editor-actions">
                            <button type="submit" class="btn btn-success js-submit-split">Apply Split</button>
                            <button type="button" class="btn btn-danger js-cancel-split">Cancel</button>
                        </div>
                    </div>
                </form>
            </section>
        </td>
    </tr>
</template>

<script src="js/bootstrap.bundle.min.js"></script>
<script>
    (function () {
        'use strict';
        var csrfToken = <?php echo json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        var stickyHeader = document.querySelector('.report-page-header');
        var stickyControls = document.querySelector('.knit-card-report-sticky-controls');

        function updateTransferTableHeight() {
            if (!stickyHeader || !stickyControls) return;
            var headerHeight = stickyHeader.getBoundingClientRect().height;
            var stickyHeight = headerHeight + stickyControls.getBoundingClientRect().height;
            document.documentElement.style.setProperty('--knit-card-transfer-header-height', headerHeight + 'px');
            document.documentElement.style.setProperty('--knit-card-transfer-sticky-height', stickyHeight + 'px');
        }

        updateTransferTableHeight();
        window.addEventListener('resize', updateTransferTableHeight);
        if (typeof ResizeObserver !== 'undefined' && stickyHeader && stickyControls) {
            var stickyObserver = new ResizeObserver(updateTransferTableHeight);
            stickyObserver.observe(stickyHeader);
            stickyObserver.observe(stickyControls);
        }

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
                    showTransferFeedback('success', data.message);
                }).catch(function (error) {
                    showTransferFeedback('error', error.message || 'Unable to contact the server. Please try again.');
                }).then(function () {
                    button.disabled = false;
                    button.innerHTML = '<i class="fa-solid fa-right-left me-1"></i> Transfer';
                });
            });
        });

        var splitEditorTemplate = document.getElementById('splitEditorTemplate');
        var openSplitRow = null;
        var openSplitButton = null;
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

        function escapeHtml(value) {
            var element = document.createElement('span');
            element.textContent = String(value);
            return element.innerHTML;
        }

        function showSplitSuccess(data) {
            var splitMessage = escapeHtml(data.split_qty) + ' KG moved to Knit Card ' +
                escapeHtml(data.new_card_number) + '.';

            if (window.Swal && typeof window.Swal.fire === 'function') {
                fallbackFeedback.classList.remove('is-visible');
                return window.Swal.fire({
                    icon: 'success',
                    title: 'Split Successful',
                    html: '<div class="split-success-copy">' + splitMessage + '</div>',
                    width: 'min(500px, calc(100vw - 32px))',
                    showConfirmButton: false,
                    timer: 2000,
                    timerProgressBar: true,
                    customClass: { popup: 'split-success-popup' }
                });
            }

            return showTransferFeedback('success', 'Split Successful\n' + splitMessage);
        }

        function closeSplitEditor() {
            if (!openSplitRow) return;
            openSplitRow.remove();
            if (openSplitButton) {
                openSplitButton.setAttribute('aria-expanded', 'false');
                openSplitButton.removeAttribute('aria-controls');
            }
            openSplitRow = null;
            openSplitButton = null;
        }

        document.querySelectorAll('.js-card-split').forEach(function (button) {
            button.addEventListener('click', function () {
                if (openSplitButton === button) {
                    closeSplitEditor();
                    return;
                }
                closeSplitEditor();

                var editorFragment = splitEditorTemplate.content.cloneNode(true);
                var editorRow = editorFragment.querySelector('.split-editor-row');
                var cardId = button.getAttribute('data-card-id');
                editorRow.id = 'split-editor-' + cardId;
                editorRow.querySelector('.js-split-card-id').value = cardId;

                var splitForm = editorRow.querySelector('.js-split-form');
                var splitQuantity = editorRow.querySelector('.js-split-qty');
                var submitButton = editorRow.querySelector('.js-submit-split');
                splitQuantity.max = button.getAttribute('data-remaining');
                splitForm.addEventListener('submit', function (event) {
                    event.preventDefault();
                    if (!splitForm.checkValidity()) {
                        showTransferFeedback('error', 'Enter a valid split quantity no greater than the remaining quantity.');
                        splitQuantity.focus();
                        return;
                    }

                    submitButton.disabled = true;
                    submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Splitting';
                    postAction({
                        action: 'split',
                        csrf_token: csrfToken,
                        card_id: cardId,
                        quantity: splitQuantity.value.trim()
                    }).then(function (data) {
                        closeSplitEditor();
                        showSplitSuccess(data).then(function () {
                            window.location.reload();
                        });
                    }).catch(function (error) {
                        var message = error.message || 'Unable to contact the server. Please try again.';
                        if (typeof error.remaining_qty !== 'undefined' && error.remaining_qty !== null) {
                            message += ' Remaining quantity: ' + Number(error.remaining_qty).toFixed(3) + ' KG.';
                        }
                        showTransferFeedback('error', message);
                        submitButton.disabled = false;
                        submitButton.textContent = 'Apply Split';
                    });
                });
                editorRow.querySelector('.js-cancel-split').addEventListener('click', closeSplitEditor);

                button.setAttribute('aria-expanded', 'true');
                button.setAttribute('aria-controls', editorRow.id);
                button.closest('tr').parentNode.insertBefore(editorFragment, button.closest('tr').nextSibling);
                openSplitRow = editorRow;
                openSplitButton = button;
                splitQuantity.focus();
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
