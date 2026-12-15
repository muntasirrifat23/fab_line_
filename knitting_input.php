<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once 'config.php';

$initial_booking = trim($_REQUEST['booking'] ?? $_REQUEST['po_number'] ?? $_REQUEST['po'] ?? $_REQUEST['sono'] ?? $_POST['PO_NUMBER'] ?? $_POST['booking'] ?? '');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Report | Input Details</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
    <link rel="stylesheet" href="css/bootstrap.min.css">
    <link rel="stylesheet" href="css/mycss.css">

    <style>
        body {
            padding: 18px;
            background: #f5f7fa;
        }

        .panel {
            background: #fff;
            padding: 18px;
            border-radius: 8px;
            box-shadow: 0 6px 18px rgba(20, 30, 50, 0.06);
        }

        .controls .form-label {
            font-size: 12px;
            color: #6b7280;
        }

        .controls .btn {
            min-width: 120px;
        }

        h1.title {
            font-weight: 700;
            color: #1f2937;
            margin-bottom: 18px;
        }

        .table-container {
            margin-top: 12px;
            background: transparent;
        }

        .table thead th {
            vertical-align: middle;
        }

        .knitting-input-table th:first-child,
        .knitting-input-table td:first-child {
            width: 92px !important;
            min-width: 92px !important;
            white-space: nowrap !important;
        }

        .pagination-controls {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 12px;
            margin: 18px auto;
            padding: 12px;
        }

        .page-nav-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-width: 116px;
            padding: 9px 16px;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            background: #fff;
            color: #1d4ed8;
            font-weight: 600;
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.1);
            transition: background-color 0.2s ease, color 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease;
        }

        .page-nav-btn i {
            display: inline;
            padding: 0 !important;
            border: 0 !important;
        }

        .page-nav-btn:focus-visible {
            outline: 3px solid rgba(37, 99, 235, 0.28);
            outline-offset: 2px;
        }

        .page-nav-btn:hover:not(:disabled) {
            border-color: #2563eb;
            background: #2563eb;
            color: #fff;
            box-shadow: 0 5px 12px rgba(37, 99, 235, 0.22);
            transform: translateY(-1px);
        }

        .page-nav-btn:disabled {
            cursor: not-allowed;
            border-color: #e2e8f0;
            background: #f8fafc;
            color: #94a3b8;
            box-shadow: none;
        }

        .page-info {
            min-width: 150px;
            padding: 9px 14px;
            border: 1px solid #c7d2fe;
            border-radius: 8px;
            background: #eef2ff;
            color: #1e3a8a;
            font-weight: 600;
            text-align: center;
        }

        .page-select {
            min-width: 220px;
            padding: 9px 32px 9px 12px;
            border: 1px solid #bfdbfe;
            border-radius: 8px;
            background: #fff;
            color: #1e3a8a;
            font-weight: 600;
            box-shadow: 0 2px 8px rgba(37, 99, 235, 0.1);
        }

        .page-select:focus-visible {
            outline: 3px solid rgba(37, 99, 235, 0.28);
            outline-offset: 2px;
        }

        @media (max-width: 480px) {
            .pagination-controls {
                gap: 6px;
                padding: 8px 0;
            }

            .page-nav-btn {
                min-width: 0;
                padding: 8px 10px;
            }

            .page-info {
                min-width: 110px;
                padding: 8px;
            }

            .page-select {
                min-width: 150px;
                max-width: 42vw;
                padding: 8px;
            }
        }

        .small-muted {
            font-size: 12px;
            color: #6b7280;
        }

        .po-link {
            color: #2563eb;
            font-weight: 600;
            text-decoration: underline;
            cursor: pointer;
        }

        .po-link:hover {
            color: #1e40af;
        }

        .back-btn, #backBtn {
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

        .back-btn:hover, #backBtn:hover {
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
        <div class="d-flex justify-content-between align-items-center mb-3 knitting-report-header">
            <button class="back-btn" id="backBtn">
                <i class="fa-solid fa-arrow-left" style="margin-right:6px;background:none;border:none;box-shadow:none;transform:none;"></i>
                Back to Report
            </button>
            <h1 class="title">Input Details</h1>
            <div></div>
        </div>

        <div class="panel mb-3">
            <div class="row g-3 align-items-end controls">
                <div class="col-md-8">
                    <label class="form-label fw-semibold" style="font-size: larger; color: black;">
                        Search SONO or Document NO
                    </label>

                    <div class="input-group input-group-sm d-flex align-items-center gap-2">
                        <input type="text" id="searchInput" class="form-control" placeholder="Enter PO Number or SONO" value="<?php echo htmlspecialchars($initial_booking); ?>">
                        <button class="btn px-4" id="searchBtn" style="margin-top:8px; background:#2563eb; border:1px solid #2563eb; color:#fff; border-radius:8px;">
                            <i class="fa-solid fa-magnifying-glass me-1" style="margin-right:6px;background:none;border:none;box-shadow:none;transform:none;"></i>
                            Search
                        </button>

                        <button class="btn px-4" id="clearBtn" style="margin-top:8px; margin-left:8px; background:#6b7280; border:1px solid #6b7280; color:#fff; border-radius:8px;">
                            <i class="fa-solid fa-rotate-left me-1" style="margin-right:6px;background:none;border:none;box-shadow:none;transform:none;"></i>
                            Clear
                        </button>
                    </div>

                </div>
                <div class="col-md-4 text-end">
                    <!-- reserved -->
                </div>
            </div>
        </div>


        <div class="table-container">
            <div class="panel">
                <table class="table table-bordered table-striped table-hover table-sm knitting-input-table">
                    <colgroup>
                        <col style="width: 92px;">
                    </colgroup>
                    <thead class="table-dark">
                        <tr>
                            <th>BUDAT</th>
                            <th>PO NUMBER</th>
                            <th>SONO</th>
                            <th>BUYER</th>
                            <th>STYLE</th>
                            <th>COLOR</th>
                            <th>CUSTOMER</th>
                            <th>QTY</th>
                            <th>FINISH GSM</th>
                            <th>FINISH DIA</th>
                            <th>OPEN TUBE</th>
                            <th>FABRICS TYPE</th>
                            <th>YARN TYPE</th>
                            <th>MATERIAL CODE</th>
                            <th>MATERIAL DESCRIPTION</th>
                        </tr>
                    </thead>
                    <tbody id="tableBody">
                        <tr>
                            <td colspan="15" class="text-center small-muted">Loading data...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="pagination-controls" id="paginationControls">
            <button type="button" class="page-nav-btn" id="prevPageBtn" disabled>
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Previous
            </button>
            <select class="page-select" id="pageSelect" aria-label="Select page" disabled>
                <option value="1">Loading pages...</option>
            </select>
            <span class="page-info" id="pageInfo" aria-live="polite">Showing rows...</span>
            <button type="button" class="page-nav-btn" id="nextPageBtn" disabled>
                Next <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>

    </div>

    <script src="jquery.min.js"></script>

    <script>
        function renderTableRows(data) {
            var tbody = $('#tableBody');
            tbody.empty();

            if (!data || data.length === 0) {
                tbody.append('<tr><td colspan="15" class="text-center">No Data Found</td></tr>');
                return;
            }

            var fragment = document.createDocumentFragment();
            $.each(data, function(_, row) {
                var poVal = row.PO_NUMBER || row.BOOKING || row.po_number || row.po || '';
                var values = [
                    row.SONO, row.BUYER, row.STYLE, row.COLOR, row.CUSTOMER, row.QTY,
                    row.FINISH_GSM, row.FINISH_DIA, row.OPEN_TUBE,
                    row.FABRICS_TYPE, row.YARN_TYPE, row.KNIT_MATERIAL_CODE, row.KNIT_M_DESCRIPTION
                ];
                var tr = document.createElement('tr');
                var dateCell = document.createElement('td');
                dateCell.textContent = row.BUDAT == null ? '' : row.BUDAT;
                tr.appendChild(dateCell);

                var poCell = document.createElement('td');
                var poLink = document.createElement('a');
                poLink.href = 'knitting_program.php?booking=' + encodeURIComponent(poVal);
                poLink.className = 'po-link';
                poLink.textContent = poVal;
                poCell.appendChild(poLink);
                tr.appendChild(poCell);

                $.each(values, function(_, value) {
                    var cell = document.createElement('td');
                    cell.textContent = value == null ? '' : value;
                    tr.appendChild(cell);
                });
                fragment.appendChild(tr);
            });
            tbody.empty().append(fragment);
        }

        var currentPage = 1;
        var totalRowCount = 0;
        var totalPages = 0;
        var currentPageSize = 500;
        var requestInProgress = false;

        function renderPageOptions() {
            var pageSelect = $('#pageSelect');
            pageSelect.empty();

            if (totalPages === 0) {
                pageSelect.append($('<option>', {
                    value: '1',
                    text: 'No pages'
                }));
                pageSelect.prop('disabled', true);
                return;
            }

            for (var page = 1; page <= totalPages; page++) {
                var startRow = (page - 1) * currentPageSize + 1;
                var endRow = Math.min(page * currentPageSize, totalRowCount);
                pageSelect.append($('<option>', {
                    value: page,
                    text: 'Page ' + page + ' (' + startRow + '-' + endRow + ')'
                }));
            }

            pageSelect.val(String(currentPage));
            pageSelect.prop('disabled', requestInProgress || totalPages <= 1);
        }

        function updatePagination() {
            $('#prevPageBtn').prop('disabled', requestInProgress || currentPage <= 1);
            $('#nextPageBtn').prop('disabled', requestInProgress || currentPage >= totalPages);

            if (totalRowCount === 0) {
                $('#pageInfo').text('Showing 0 rows');
            } else {
                var startRow = (currentPage - 1) * currentPageSize + 1;
                var endRow = Math.min(currentPage * currentPageSize, totalRowCount);
                $('#pageInfo').text('Showing ' + startRow + '-' + endRow + ' of ' + totalRowCount + ' rows');
            }

            renderPageOptions();
        }

        function fetchPage(page) {
            if (requestInProgress) return;

            var keyword = $('#searchInput').val().trim();
            requestInProgress = true;
            $('#tableBody').html('<tr><td colspan="15" class="text-center small-muted">Loading data...</td></tr>');
            $('#searchBtn').prop('disabled', true).text('Loading...');
            updatePagination();

            $.ajax({
                url: 'ajaxKnittingInput.php',
                method: 'GET',
                dataType: 'json',
                data: {
                    booking: keyword,
                    page: page
                }
            }).done(function(resp) {
                if (resp && resp.success) {
                    currentPage = resp.page;
                    currentPageSize = resp.page_size;
                    totalRowCount = resp.total_count;
                    totalPages = resp.total_pages;
                    renderTableRows(resp.data);
                } else {
                    totalRowCount = 0;
                    totalPages = 0;
                    $('#tableBody').html('<tr><td colspan="15" class="text-center small-muted">No data returned</td></tr>');
                }
            }).fail(function() {
                totalRowCount = 0;
                totalPages = 0;
                $('#tableBody').html('<tr><td colspan="15" class="text-center text-danger">Error loading data</td></tr>');
            }).always(function() {
                requestInProgress = false;
                $('#searchBtn').prop('disabled', false).text('Search');
                updatePagination();
            });
        }

        function searchBooking() {
            if ($('#searchInput').val().trim() === '') {
                alert('Please enter PO Number or SONO');
                return;
            }
            fetchPage(1);
        }

        function loadAll() {
            fetchPage(1);
        }

        $(function() {
            $('#backBtn').on('click', function() {
                history.back();
            });
            $('#searchBtn').on('click', searchBooking);
            $('#searchInput').on('keydown', function(event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    searchBooking();
                }
            });
            $('#clearBtn').on('click', function() {
                $('#searchInput').val('');
                loadAll();
            });
            $('#pageSelect').on('change', function() {
                var selectedPage = parseInt($(this).val(), 10);
                if (selectedPage >= 1) fetchPage(selectedPage);
            });
            $('#prevPageBtn').on('click', function() {
                if (currentPage > 1) fetchPage(currentPage - 1);
            });
            $('#nextPageBtn').on('click', function() {
                if (currentPage < totalPages) fetchPage(currentPage + 1);
            });

            var initialBooking = <?php echo json_encode($initial_booking); ?>;
            var urlParams = new URLSearchParams(window.location.search);
            var bookingParam = urlParams.get('booking') || urlParams.get('po_number') || urlParams.get('po') || urlParams.get('sono') || initialBooking;
            if (bookingParam) {
                $('#searchInput').val(bookingParam);
                searchBooking();
            } else {
                loadAll();
            }
        });
    </script>

</body>
</html>