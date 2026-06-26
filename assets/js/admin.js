(function ($) {
    'use strict';

    function getOverrun(key) {
        return (limitChecker.overrun && limitChecker.overrun[key]) || 1024;
    }

    function getTestSize(key) {
        var limit = limitChecker.limits[key] || 0;
        return limit + getOverrun(key);
    }

    function setStatus(message, isError) {
        var $status = $('#limit-checker-test-status');
        $status.text(message);
        $status.css('color', isError ? '#b32d2e' : '#1d2327');
    }

    function reloadLog(delayMs) {
        setTimeout(function () {
            window.location.reload();
        }, delayMs || 0);
    }

    function runServerTest(limit, extraData, ajaxOptions) {
        var data = $.extend({
            action: 'limit_check_run_test',
            nonce: limitChecker.nonce,
            test_limit: limit
        }, extraData || {});

        return $.ajax($.extend({
            url: limitChecker.ajaxUrl,
            method: 'POST',
            data: data
        }, ajaxOptions || {}));
    }

    function createSizeBlob(size) {
        var chunkSize = 65536;
        var chunk = new Uint8Array(chunkSize);
        var parts = [];
        var remaining = size;

        while (remaining > 0) {
            var current = Math.min(chunkSize, remaining);
            parts.push(chunk.subarray(0, current));
            remaining -= current;
        }

        return new Blob(parts, { type: 'application/octet-stream' });
    }

    function shouldUseServerSide(testSize) {
        var maxClient = limitChecker.maxClientPayload || (12 * 1024 * 1024);
        return testSize > maxClient;
    }

    function testMaxInputVars() {
        var maxVars = limitChecker.limits.max_input_vars || 1000;
        var count = maxVars + getOverrun('max_input_vars');
        var payload = {
            action: 'limit_check_run_test',
            nonce: limitChecker.nonce,
            test_limit: 'max_input_vars',
            expected_count: count
        };

        for (var i = 0; i < count; i++) {
            payload['var_' + i] = 'value_' + i;
        }

        return $.post(limitChecker.ajaxUrl, payload);
    }

    function testPostMaxSize() {
        var limit = limitChecker.limits.post_max_size;
        if (!limit) {
            return $.Deferred().reject({ responseJSON: { data: { message: 'post_max_size is unlimited.' } } });
        }

        var size = getTestSize('post_max_size');

        if (shouldUseServerSide(size)) {
            return runServerTest('post_max_size', { server_side: 1 }, { timeout: 300000 });
        }

        var formData = new FormData();
        formData.append('action', 'limit_check_run_test');
        formData.append('nonce', limitChecker.nonce);
        formData.append('test_limit', 'post_max_size');
        formData.append('expected_bytes', String(size));
        formData.append('payload', createSizeBlob(size), 'payload.bin');

        return $.ajax({
            url: limitChecker.ajaxUrl,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            timeout: 300000
        });
    }

    function testUploadMaxFilesize() {
        var uploadLimit = limitChecker.limits.upload_max_filesize;
        if (!uploadLimit) {
            return $.Deferred().reject({ responseJSON: { data: { message: 'upload_max_filesize is unlimited.' } } });
        }

        var targetSize = getTestSize('upload_max_filesize');

        if (shouldUseServerSide(targetSize)) {
            return runServerTest('upload_max_filesize', { server_side: 1 }, { timeout: 300000 });
        }

        var formData = new FormData();
        formData.append('action', 'limit_check_run_test');
        formData.append('nonce', limitChecker.nonce);
        formData.append('test_limit', 'upload_max_filesize');
        formData.append('expected_bytes', String(targetSize));
        formData.append('limit_check_file', createSizeBlob(targetSize), 'limit-check-test.bin');

        return $.ajax({
            url: limitChecker.ajaxUrl,
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            timeout: 300000
        });
    }

    function testMaxExecutionTime() {
        var maxTime = limitChecker.limits.max_execution_time || 30;
        var overrun = getOverrun('max_execution_time');
        var timeoutMs = (maxTime + overrun + 20) * 1000;

        return runServerTest('max_execution_time', {}, {
            timeout: timeoutMs
        });
    }

    function handleTestResult(request, limit) {
        request
            .always(function () {
                $('#limit-checker-tests .limit-checker-test').prop('disabled', false);
            })
            .done(function () {
                setStatus('Test finished. Reloading log…');
                reloadLog(800);
            })
            .fail(function () {
                setStatus('Test ended. Reloading log…', limit === 'max_execution_time');
                reloadLog(1500);
            });
    }

    $(document).on('click', '.limit-checker-test', function () {
        var limit = $(this).data('limit');
        var request;

        $('#limit-checker-tests .limit-checker-test').prop('disabled', true);
        setStatus('Running test for ' + limit + '…');

        switch (limit) {
            case 'max_input_vars':
                request = testMaxInputVars();
                break;
            case 'post_max_size':
                request = testPostMaxSize();
                break;
            case 'upload_max_filesize':
                request = testUploadMaxFilesize();
                break;
            case 'max_execution_time':
                request = testMaxExecutionTime();
                break;
            default:
                request = runServerTest(limit);
                break;
        }

        handleTestResult(request, limit);
    });
})(jQuery);
