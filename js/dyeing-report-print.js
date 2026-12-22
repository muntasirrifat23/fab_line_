(function(global) {
    'use strict';

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatQty(value) {
        if (value === null || value === undefined || String(value).trim() === '') return '';
        var quantity = Number(value);
        return Number.isFinite(quantity)
            ? quantity.toFixed(3).replace(/\.?0+$/, '')
            : escapeHtml(value);
    }

    function categoryForRow(row) {
        var category = String(row.FT || '').trim().toUpperCase();
        if (['BODY', 'RIB', 'NECK'].indexOf(category) !== -1) return category;
        if (Number(row.BODY_QTY) > 0) return 'BODY';
        if (Number(row.RIB_QTY) > 0) return 'RIB';
        if (Number(row.NECK_QTY) > 0) return 'NECK';
        return '';
    }

    function quantityForRow(row) {
        var directQuantity = Number(row.QTY);
        if (row.QTY !== undefined && row.QTY !== null && String(row.QTY).trim() !== '' &&
            Number.isFinite(directQuantity)) {
            return directQuantity;
        }
        var field = {BODY: 'BODY_QTY', RIB: 'RIB_QTY', NECK: 'NECK_QTY'}[categoryForRow(row)];
        var quantity = field ? Number(row[field]) : 0;
        return Number.isFinite(quantity) ? quantity : 0;
    }

    function uniqueValue(values, value) {
        var text = String(value || '').trim();
        if (text && values.indexOf(text) === -1) values.push(text);
    }

    function renderDeliveryPages(rows) {
        var recordsByRoll = new Map();
        rows.forEach(function(row, index) {
            var roll = String(row.ROLL || '').trim();
            var key = roll || '__empty_roll_' + index;
            var quantity = quantityForRow(row);
            if (recordsByRoll.has(key)) {
                recordsByRoll.get(key).QTY += quantity;
                return;
            }
            recordsByRoll.set(key, {ROLL: roll, QTY: quantity});
        });
        var records = Array.from(recordsByRoll.values());
        var pairsPerRow = 4;
        var maxRowsPerPage = 34;
        var recordsPerPage = pairsPerRow * maxRowsPerPage;
        var pageCount = Math.max(1, Math.ceil(records.length / recordsPerPage));
        var categoryTotals = {BODY: 0, RIB: 0, NECK: 0};

        rows.forEach(function(row) {
            var category = categoryForRow(row);
            if (Object.prototype.hasOwnProperty.call(categoryTotals, category)) {
                categoryTotals[category] += quantityForRow(row);
            }
        });

        var footer = '<table class="delivery-print-footer"><colgroup><col span="10" style="width:10%"></colgroup><tbody>' +
            '<tr><td>Shrinkage</td><td class="delivery-footer-value"></td><td>Length%</td><td class="delivery-footer-value"></td>' +
            '<td>Width%</td><td class="delivery-footer-value"></td><td>Spirality%</td><td class="delivery-footer-value"></td>' +
            '<td>Remarks</td><td class="delivery-footer-value"></td></tr></tbody></table>' +
            '<table class="delivery-print-footer"><colgroup><col span="10" style="width:10%"></colgroup><tbody>' +
            '<tr><td colspan="4">Total Grey Weight (Body) Kg</td><td colspan="2"></td><td rowspan="2">Process Lose%</td>' +
            '<td colspan="2" rowspan="2"></td><td class="delivery-sign" rowspan="6">Sign</td></tr>' +
            '<tr><td colspan="4">Total Finish Weight (Body) Kg</td><td colspan="2" class="delivery-footer-value">' +
            formatQty(categoryTotals.BODY) + '</td></tr>' +
            '<tr><td colspan="4">Total Grey Weight (RIB) Kg</td><td colspan="2"></td><td rowspan="2">Process Lose%</td>' +
            '<td colspan="2" rowspan="2"></td></tr>' +
            '<tr><td colspan="4">Total Finish Weight (RIB) Kg</td><td colspan="2" class="delivery-footer-value">' +
            formatQty(categoryTotals.RIB) + '</td></tr>' +
            '<tr><td colspan="4">Total Grey Weight (Neck) Kg</td><td colspan="2"></td><td rowspan="2">Process Lose%</td>' +
            '<td colspan="2" rowspan="2"></td></tr>' +
            '<tr><td colspan="4">Total Finish Weight (Neck) Kg</td><td colspan="2" class="delivery-footer-value">' +
            formatQty(categoryTotals.NECK) + '</td></tr></tbody></table>';

        var pages = '';
        for (var pageIndex = 0; pageIndex < pageCount; pageIndex++) {
            var pageRows = records.slice(pageIndex * recordsPerPage, (pageIndex + 1) * recordsPerPage);
            var pairs = Math.max(1, Math.min(pairsPerRow, Math.ceil(pageRows.length / maxRowsPerPage)));
            var columns = '';
            var headers = '';
            var tableRows = '';
            for (var pairIndex = 0; pairIndex < pairs; pairIndex++) {
                var pairWidth = 100 / pairs;
                columns += '<col style="width:' + (pairWidth * 0.6) + '%"><col style="width:' + (pairWidth * 0.4) + '%">';
                headers += '<th>Roll</th><th>QTY</th>';
            }
            var rowCount = Math.min(maxRowsPerPage, pageRows.length);
            for (var rowIndex = 0; rowIndex < rowCount; rowIndex++) {
                tableRows += '<tr>';
                for (var columnIndex = 0; columnIndex < pairs; columnIndex++) {
                    var record = pageRows[columnIndex * maxRowsPerPage + rowIndex];
                    tableRows += '<td>' + (record ? escapeHtml(record.ROLL) : '') + '</td>' +
                        '<td>' + (record ? formatQty(record.QTY) : '') + '</td>';
                }
                tableRows += '</tr>';
            }
            pages += '<article class="print-page delivery-print-page">' +
                '<table class="delivery-measure-table" style="width:' + (pairs * 25) + '%"><colgroup>' + columns +
                '</colgroup><thead><tr>' + headers + '</tr></thead><tbody>' + tableRows + '</tbody></table>' +
                (pageIndex === pageCount - 1 ? footer : '') + '</article>';
        }
        return pages;
    }

    function renderPrintReport(batch, rows) {
        if (!Array.isArray(rows) || !rows.length) {
            throw new Error('No database records were found for batch card ' + batch + '.');
        }
        if (typeof global.QRCode !== 'function') {
            throw new Error('QR-code library could not be loaded. Check the internet connection and retry printing.');
        }

        var first = rows[0];
        var categories = {BODY: 'Body', RIB: 'RIB', NECK: 'Neck'};
        var fabricationGroups = {};
        var processLabels = {
            SILICON: 'Silicon', NONSILICON: 'Non-Silicon', NWASH: 'Normal Wash (YD)',
            EWASH: 'Enzyme Wash (YD)', ENZYME: 'Enzyme', NONENZYME: 'Non-Enzyme',
            PEACH: 'Peach', BRUSH: 'Brush', AOP: 'AOP', SOFTENER: 'Softener',
            NONSOFTENER: 'Non-Softener', OTHERS: 'Others', SHEARING: 'Shearing',
            SINGEING: 'Singeing', HEAT_SET: 'Heat Set'
        };
        var processOptions = [
            'SILICON', 'PEACH', 'NONSILICON', 'BRUSH', 'NWASH', 'AOP',
            'EWASH', 'ENZYME', 'NONENZYME', 'SOFTENER', 'OTHERS',
            'NONSOFTENER', 'SINGEING', 'SHEARING', 'HEAT_SET'
        ];
        var processFields = Object.keys(processLabels);
        var totalQty = 0;

        rows.forEach(function(row) {
            var category = categoryForRow(row);
            var fabrication = String(row.FTYPE || '').trim();
            var quantity = quantityForRow(row);
            totalQty += quantity;
            if (!fabrication) return;
            var key = fabrication.toLocaleUpperCase();
            if (!fabricationGroups[key]) {
                fabricationGroups[key] = {
                    fabrication: fabrication,
                    categories: {BODY: 0, RIB: 0, NECK: 0},
                    machineGauge: [],
                    finishDia: [],
                    gsm: []
                };
            }
            var group = fabricationGroups[key];
            if (Object.prototype.hasOwnProperty.call(group.categories, category)) {
                group.categories[category] += quantity;
            }
            uniqueValue(group.machineGauge, row.MCDIA);
            uniqueValue(group.finishDia, row.FDIA);
            uniqueValue(group.gsm, row.FGSM);
        });

        var fabricRows = '';
        Object.keys(fabricationGroups).forEach(function(key) {
            var group = fabricationGroups[key];
            var present = ['BODY', 'RIB', 'NECK'].filter(function(category) {
                return group.categories[category] > 0;
            });
            if (!present.length) present = ['BODY'];
            present.forEach(function(category, index) {
                fabricRows += '<tr><td>' + categories[category] + '</td>';
                if (index === 0) {
                    fabricRows += '<td rowspan="' + present.length + '">' + escapeHtml(group.fabrication) + '</td>';
                }
                fabricRows += '<td>' + escapeHtml(group.machineGauge.join(', ')) + '</td>' +
                    '<td>' + escapeHtml(group.finishDia.join(', ')) + '</td>' +
                    '<td>' + escapeHtml(group.gsm.join(', ')) + '</td>' +
                    '<td>' + formatQty(group.categories[category]) + '</td><td></td><td></td></tr>';
            });
        });

        var selectedProcess = processOptions.filter(function(field) {
            return rows.some(function(row) {
                return String(row[field] || '').trim() !== '';
            });
        });
        var processRows = '';
        for (var index = 0; index < selectedProcess.length; index += 2) {
            var pair = selectedProcess.slice(index, index + 2).map(function(field) {
                var row = rows.find(function(item) {
                    return String(item[field] || '').trim() !== '';
                });
                var label = field === 'OTHERS' && row ? row[field] : processLabels[field];
                return '<td class="process-option">&#9745; ' + escapeHtml(label) + '</td>';
            }).join('');
            if (index + 1 >= selectedProcess.length) pair += '<td class="process-option"></td>';
            processRows += '<tr>' + pair + '</tr>';
        }
        var processHtml = '<table class="print-process-options"><colgroup><col style="width:50%"><col style="width:50%">' +
            '</colgroup><thead><tr><th colspan="2">Process</th></tr></thead><tbody>' + processRows + '</tbody></table>';

        var rawDate = String(first.BUDAT || first.DYSTART || '').trim();
        var dateMatch = rawDate.match(/^(\d{4})-(\d{2})-(\d{2})/);
        var printDate = dateMatch ? dateMatch[3] + '-' + dateMatch[2] + '-' + dateMatch[1] : rawDate;
        var preparedBy = first.DNAME || first.OPERATOR || first.DOP || '';
        var reprocessFields = [
            ['DR_OWASH', 'Only Wash'],
            ['DR_EBP', 'Enzyme/ Bio-Polish Treatment'],
            ['DR_FT', 'Fixer Treatment'],
            ['DR_LW', 'Levelling Wash'],
            ['DR_RD', 'Re-Dyeing'],
            ['DR_OTHERS', 'Others RD']
        ];
        var reprocessSummary = reprocessFields
            .map(function(item) {
                var field = item[0];
                var rawValue = first[field];
                var value = rawValue === null || rawValue === undefined ? '' : String(rawValue).trim();
                return value ? item[1] + ': ' + value : '';
            })
            .filter(Boolean)
            .join(' | ');
        var routeCommentLabel = reprocessSummary ? 'Reprocess:' : 'Comments:';
        var routeCommentClass = reprocessSummary
            ? 'print-comment print-reprocess-summary'
            : 'print-comment';
        var pageOne = '<article class="print-page">' +
            '<table class="print-header"><colgroup><col style="width:26mm"><col style="width:28mm">' +
            '<col style="width:114mm"><col style="width:26mm"></colgroup><tr>' +
            '<td class="print-header-qr"><div class="batch-qr" data-batch="' + escapeHtml(batch) + '"></div></td>' +
            '<td class="print-brand">PURBANI</td><td class="print-title">PURBANI FABRICS LTD.<br><span>Process Route Card</span>' +
            '<div class="print-batch-details"><strong>Batch No:</strong> ' + escapeHtml(batch) + '<br><strong>Date:</strong> ' +
            escapeHtml(printDate) + '</div></td><td class="print-header-qr"><div class="batch-qr" data-batch="' +
            escapeHtml(batch) + '"></div></td></tr></table>' +
            '<table class="print-meta"><colgroup><col style="width:10%"><col style="width:15%"><col style="width:10%">' +
            '<col style="width:15%"><col style="width:10%"><col style="width:15%"><col style="width:10%">' +
            '<col style="width:15%"></colgroup><tr><td class="meta-label">Batch No.</td><td>' + escapeHtml(batch) +
            '</td><td class="meta-label">Style No.</td><td>' + escapeHtml(first.STYLE) +
            '</td><td class="meta-label">M/C No.</td><td>' + escapeHtml(first.MCNO) +
            '</td><td class="meta-label">PO Number</td><td>' + escapeHtml(first.PO_NUMBER) + '</td></tr>' +
            '<tr><td class="meta-label">Buyer</td><td>' + escapeHtml(first.BUYER) +
            '</td><td class="meta-label">Grey GSM</td><td>' + escapeHtml(first.SL) +
            '</td><td class="meta-label">Order</td><td>' + escapeHtml(first.SONO) +
            '</td><td class="meta-label">Yarn Count</td><td>' + escapeHtml(first.YCOUNT) + '</td></tr>' +
            '<tr><td class="meta-label">Color</td><td>' + escapeHtml(first.COLOR) +
            '</td><td class="meta-label">Finish GSM</td><td>' + escapeHtml(first.FGSM) +
            '</td><td class="meta-label">SO Number</td><td>' + escapeHtml(first.SONO) +
            '</td><td class="meta-label">Yarn Lot</td><td>' + escapeHtml(first.LOT_NO) + '</td></tr></table>' +
            '<table class="print-batch-layout"><colgroup><col><col></colgroup><tr>' +
            '<td class="print-section-title" rowspan="2">Batch</td><td><table class="print-batch-top"><colgroup><col><col>' +
            '</colgroup><tr><td><table class="print-batch-inner print-fabric-table"><thead><tr><th>F/T</th>' +
            '<th>Fabrication</th><th>M/C DIA X Gauge</th><th>F/DIA</th><th>GSM</th><th>F/T Qty (kg)</th>' +
            '<th>Roll</th><th>Remark</th></tr></thead><tbody>' + fabricRows +
            '<tr><td colspan="5" class="print-grand-total">Total Wt (kg) / Total Roll</td><td>' +
            formatQty(totalQty) + '</td><td>' + rows.length + '</td><td></td></tr></tbody></table></td>' +
            '<td class="print-process-cell">' + processHtml + '</td></tr></table></td></tr><tr><td>' +
            '<table class="print-collar-cuff"><colgroup><col style="width:7%"><col span="6" style="width:6%">' +
            '<col span="6" style="width:6%"><col style="width:21%"></colgroup>' +
            '<tr><td rowspan="2">Size</td><td colspan="6">Collar</td><td colspan="6">Cuff</td>' +
            '<td rowspan="2" class="grand-total-label">Grand<br>Total (kg)</td></tr>' +
            '<tr><td></td><td></td><td></td><td></td><td></td><td>Wt (kg)</td><td></td><td></td><td></td><td></td><td></td><td>Wt (kg)</td></tr>' +
            '<tr><td>Pcs</td>' + new Array(12).fill('<td></td>').join('') + '<td></td></tr></table></td></tr>' +
            '<tr><td class="print-section-title">' + routeCommentLabel + '</td><td class="' +
            routeCommentClass + '">' + escapeHtml(reprocessSummary) + '</td></tr></table>' +
            '<table class="print-dyeing"><colgroup><col style="width:8%"><col style="width:7%"><col style="width:3%">' +
            '<col style="width:5%"><col span="5" style="width:6%"><col style="width:15%"><col style="width:3%">' +
            '<col style="width:19%"><col style="width:3%"><col style="width:7%"></colgroup>' +
            '<tr><td class="print-section-title" rowspan="3">Dyeing</td><td>Shade</td><td></td><td rowspan="3">Sign</td>' +
            '<td colspan="5" class="print-subtitle">Proposed Parameter (Stenter)</td><td colspan="4" class="print-subtitle">Color Fastness</td><td rowspan="3">Sign</td></tr>' +
            '<tr><td>OK</td><td>□</td><td>Speed</td><td>Temp.</td><td>Softener</td><td>P/P</td><td>pH</td><td>Wash</td><td>□</td><td>Water</td><td>□</td></tr>' +
            '<tr><td>Not OK</td><td>□</td><td></td><td></td><td></td><td></td><td></td><td>Rubbing</td><td>□</td><td>Perspiration</td><td>□</td></tr>' +
            '<tr><td class="print-section-title">Comments:</td><td colspan="13" class="print-comment dyeing-comments"></td></tr></table>' +
            '<table class="print-heat-set"><tr><td class="print-section-title" rowspan="2">Heat Set<br>Parameter</td>' +
            '<td>R. Dia</td><td>Set Dia</td><td>A. Dia</td><td>R. GSM</td><td>A. GSM</td><td>Speed</td><td>Temp.</td><td>Over Feed%</td><td>Blower</td><td>Remark</td><td>Sign</td></tr>' +
            '<tr>' + new Array(11).fill('<td></td>').join('') + '</tr></table>' +
            '<table class="print-finishing"><colgroup><col style="width:8%"><col span="15" style="width:6.1333%"></colgroup>' +
            '<tr><td class="print-section-title" rowspan="6">Finishing</td><td>Shade</td><td>Sign</td><td colspan="6" class="print-subtitle">Shade Roll Parameter (Stenter)</td><td colspan="6" class="print-subtitle">Shade Roll Parameter (Compactor)</td><td>Sign</td></tr>' +
            '<tr><td>OK</td><td>□</td><td>Speed</td><td>Temp.</td><td>Softener</td><td>P/P</td><td>pH</td><td>Over Feed%</td><td>Speed</td><td>Temp.</td><td>B/P</td><td>Set Dia</td><td>Act. Dia</td><td>Comp.%</td><td></td></tr>' +
            '<tr><td>Not OK</td><td>□</td>' + new Array(13).fill('<td></td>').join('') + '</tr>' +
            '<tr><td colspan="8" class="print-subtitle">Bulk Parameter (Stenter)</td><td colspan="6" class="print-subtitle">Bulk Parameter (Compactor)</td><td class="print-subtitle">Sign</td></tr>' +
            '<tr><td>DIA</td><td>GSM</td><td>Speed</td><td>Temp.</td><td>Softener</td><td>P/P</td><td>pH</td><td>Over Feed%</td><td>Speed</td><td>Temp.</td><td>B/P</td><td>Set Dia</td><td>Act. Dia</td><td>Comp.%</td><td></td></tr>' +
            '<tr>' + new Array(15).fill('<td></td>').join('') + '</tr><tr><td class="print-section-title">Comments:</td><td colspan="14" class="print-comment"></td></tr></table>' +
            '<table class="print-quality"><colgroup><col style="width:8%"><col style="width:6%"><col style="width:4%"><col span="5" style="width:7.5%"><col style="width:7.5%"><col style="width:26%"><col style="width:11%"></colgroup>' +
            '<tr><td class="print-section-title" rowspan="8">Quality</td><td>Shade</td><td>Sign</td><td colspan="5" class="print-subtitle">Online Check (Stenter)</td><td colspan="2" class="print-subtitle">Decision</td><td class="print-subtitle">Sign</td></tr>' +
            '<tr><td></td><td></td><td>Shade</td><td>Dia</td><td>GSM</td><td>Surface</td><td>Uneven</td><td></td><td></td><td></td></tr>' +
            '<tr><td>OK</td><td>□</td><td></td><td></td><td></td><td></td><td></td><td>□ OK</td><td>Go for Compacting</td><td></td></tr>' +
            '<tr><td>Not OK</td><td>□</td><td></td><td></td><td></td><td></td><td></td><td>□ Not OK</td><td>Return to Dyeing/Finishing</td><td></td></tr>' +
            '<tr><td>Shade</td><td>Sign</td><td colspan="5" class="print-subtitle">Online Check (Compacting)</td><td colspan="2" class="print-subtitle">Decision</td><td class="print-subtitle">Sign</td></tr>' +
            '<tr><td></td><td></td><td>Shade</td><td>Dia</td><td>GSM</td><td>Surface</td><td>Uneven</td><td></td><td></td><td></td></tr>' +
            '<tr><td>OK</td><td>□</td><td></td><td></td><td></td><td></td><td></td><td>□ OK</td><td>Keep in Rack</td><td></td></tr>' +
            '<tr><td>Not OK</td><td>□</td><td></td><td></td><td></td><td></td><td></td><td>□ Not OK</td><td>Return to Dyeing/Finishing</td><td></td></tr>' +
            '<tr><td class="print-section-title">Comments:</td><td colspan="10" class="print-comment"></td></tr></table>' +
            '<table class="print-store"><tr><td class="print-section-title" rowspan="2">Finish<br>Fabrics<br>Store</td><td>Rack No.</td><td>Other Position</td><td>Position after R/P</td><td>Remark</td><td>Sign</td></tr>' +
            '<tr><td></td><td></td><td></td><td></td><td></td></tr></table>' +
            '<table class="print-signatures"><tr><td><div class="prepared-by-name">' + escapeHtml(preparedBy) +
            '</div><div class="print-sign-line"></div>Prepared By</td><td><div class="print-sign-line"></div>Batch Shift Incharge</td>' +
            '<td><div class="print-sign-line"></div>Batch Supervisor</td><td><div class="print-sign-line"></div>Batch Incharge</td>' +
            '<td><div class="print-sign-line"></div>Batch Manager</td></tr></table></article>';

        var report = document.getElementById('dyeingPrintReport');
        if (!report) throw new Error('Print template container is missing.');
        report.innerHTML = pageOne + renderDeliveryPages(rows);
        report.setAttribute('aria-hidden', 'false');
        report.querySelectorAll('.batch-qr').forEach(function(container) {
            new global.QRCode(container, {
                text: String(batch),
                width: 96,
                height: 96,
                correctLevel: global.QRCode.CorrectLevel.M
            });
        });
        global.print();
    }

    function printReport(batch, rows) {
        try {
            renderPrintReport(batch, rows);
        } catch (error) {
            global.alert('Could not generate the print report: ' + error.message);
        }
    }

    function clearPrintReport() {
        var report = document.getElementById('dyeingPrintReport');
        if (!report) return;
        report.replaceChildren();
        report.setAttribute('aria-hidden', 'true');
    }

    global.DyeingReportPrint = {
        print: printReport,
        clear: clearPrintReport
    };
    global.addEventListener('afterprint', clearPrintReport);
})(window);
