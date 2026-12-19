(function() {
    var scanBuffer = '';
    var lastKeyTime = 0;
    var scanTimer = null;
    var lastTarget = null;
    var fastSequence = true;
    // Some Bluetooth/keyboard-wedge scanners emit characters with longer gaps.
    // Keep this generous enough to avoid splitting a single scan into chunks.
    var maxInterKeyDelay = 800;
    var minimumScanLength = 3;
    var statusIndicator = null;

    function minimumLengthForTarget(target) {
        if (target instanceof HTMLInputElement) {
            var configuredLength = Number(target.getAttribute('data-min-scan-length'));
            if (Number.isInteger(configuredLength) && configuredLength > 0) return configuredLength;
        }
        return minimumScanLength;
    }

    function setScannerStatus(message) {
        if (!statusIndicator) {
            if (!document.body) return;
            statusIndicator = document.createElement('div');
            statusIndicator.id = 'fabline-scanner-status';
            statusIndicator.setAttribute('role', 'status');
            statusIndicator.setAttribute('aria-live', 'polite');
            statusIndicator.title = 'The page confirms scanner input after a scan; it cannot read Bluetooth pairing status.';
            statusIndicator.style.cssText = [
                'position:fixed',
                'right:12px',
                'bottom:12px',
                'z-index:9999',
                'padding:8px 12px',
                'border-radius:8px',
                'font:600 13px/1.3 Arial,sans-serif',
                'box-shadow:0 2px 10px rgba(0,0,0,.18)',
                'pointer-events:none',
                'max-width:calc(100vw - 24px)'
            ].join(';');
            document.body.appendChild(statusIndicator);
        }
        statusIndicator.textContent = message;
        statusIndicator.style.backgroundColor = '#dcfce7';
        statusIndicator.style.color = '#166534';
    }

    function normalizeScan(value) {
        return String(value || '')
            .replace(/[\u0000-\u001f\u007f]/g, '')
            .replace(/^\](?:A0|B0|C0|C1|d2|E0|E4|E5|I0|Q[1-4])/i, '')
            .trim();
    }

    function resetBuffer() {
        if (scanTimer !== null) {
            clearTimeout(scanTimer);
            scanTimer = null;
        }
        scanBuffer = '';
        lastKeyTime = 0;
        lastTarget = null;
        fastSequence = true;
    }

    function dispatchScan(value, target) {
        value = normalizeScan(value);
        if (value.length < minimumLengthForTarget(target)) return;
        setScannerStatus('Scan input received at ' + new Date().toLocaleTimeString());
        document.dispatchEvent(new CustomEvent('fabline:barcode', {
            detail: {text: value}
        }));
    }

    function isRestrictedTarget(target) {
        return target instanceof Element &&
            (target.closest('input[type="password"], textarea, [contenteditable="true"]') !== null);
    }

    function isEditableInput(target) {
        return target instanceof HTMLInputElement && !target.disabled && !target.readOnly;
    }

    document.addEventListener('keydown', function(event) {
        if (event.ctrlKey || event.altKey || event.metaKey || event.repeat || isRestrictedTarget(event.target)) {
            resetBuffer();
            return;
        }

        if (event.key === 'Enter' || event.key === 'Tab') {
            var value = scanBuffer.trim();
            var isBarcode = value.length >= minimumLengthForTarget(event.target) && fastSequence;
            var shouldDispatch = isBarcode && !isEditableInput(event.target);
            resetBuffer();
            if (!shouldDispatch) return;

            event.preventDefault();
            event.stopPropagation();
            dispatchScan(value, event.target);
            return;
        }

        if (event.key.length !== 1) {
            if (event.key === 'Backspace') resetBuffer();
            return;
        }

        var now = Date.now();
        if (lastKeyTime && now - lastKeyTime > maxInterKeyDelay) {
            scanBuffer = '';
            fastSequence = true;
        }
        scanBuffer += event.key;
        lastKeyTime = now;
        lastTarget = event.target;

        if (event.target instanceof HTMLInputElement && event.target.readOnly) {
            event.preventDefault();
        }
        if (scanTimer !== null) clearTimeout(scanTimer);
        scanTimer = setTimeout(function() {
            var value = scanBuffer.trim();
            var target = lastTarget;
            var shouldDispatch = value.length >= minimumLengthForTarget(target) &&
                fastSequence && !isEditableInput(target);
            resetBuffer();
            if (shouldDispatch) dispatchScan(value, target);
        }, maxInterKeyDelay);
    }, true);

    document.addEventListener('paste', function(event) {
        if (isRestrictedTarget(event.target) || isEditableInput(event.target)) return;
        var clipboard = event.clipboardData || window.clipboardData;
        var value = normalizeScan(clipboard && clipboard.getData('text'));
        if (value.length < minimumLengthForTarget(event.target)) return;

        event.preventDefault();
        event.stopPropagation();
        resetBuffer();
        dispatchScan(value, event.target);
    }, true);

})();
