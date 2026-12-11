/**
 * A busy answer from scheduleEvaluation or queueReportsGeneration, or null.
 * The server answers with JSON when another job for the shipment is queued or
 * running, and with a plain number when it queued the request.
 */
function eptBusyAnswer(result) {
    var text = String(result === undefined || result === null ? '' : result).trim();
    if (text.charAt(0) !== '{') {
        return null;
    }
    try {
        var answer = JSON.parse(text);
        return answer && answer.busy ? answer : null;
    } catch (e) {
        return null;
    }
}

/**
 * Show a busy answer. When the other job can be replaced, the message is a
 * question, and a yes calls replace() to send the request again with replace=1.
 */
function eptHandleBusy(answer, replace) {
    if (answer.canReplace) {
        if (window.confirm(answer.message)) {
            replace();
        }
    } else {
        alert(answer.message);
    }
}

/**
 * Re-fetch the open shipments panel so the row shows its new status. Pages
 * without a panel reload.
 */
function eptRefreshShipmentRows() {
    if (typeof currentHighlighted !== 'undefined' && currentHighlighted) {
        if (typeof getShipments === 'function') {
            // forceRefresh = true: re-fetch without toggling the open row shut.
            getShipments(currentHighlighted, null, true);
            return;
        }
        if (typeof getShipmentInReports === 'function') {
            getShipmentInReports(currentHighlighted, true);
            return;
        }
    }
    location.reload();
}

/**
 * The Cancel or Stop button in a Shipment Status cell. The button carries the
 * question for its job and the job's kind, id, state and run, all written by the
 * server. The server refuses the cancel if the shipment's job changed.
 */
function cancelShipmentJob(btn) {
    var i18n = window.REPORTS_I18N || {};
    // Read when clicked: the live poller may have switched Cancel to Stop.
    if (!window.confirm(btn.getAttribute('data-confirm'))) {
        return;
    }
    $.blockUI();
    $.post('/admin/evaluate/cancel-shipment-job', {
        sid: btn.getAttribute('data-sid'),
        kind: btn.getAttribute('data-kind'),
        jobId: btn.getAttribute('data-job-id'),
        state: btn.getAttribute('data-state'),
        run: btn.getAttribute('data-run')
    })
        .done(function (result) {
            $.unblockUI();
            if (result && result.ok === false && result.message) {
                alert(result.message);
            }
            eptRefreshShipmentRows();
        })
        .fail(function () {
            $.unblockUI();
            alert(i18n.cancelFailed || 'ePT could not cancel the job. Try again.');
        });
}

/**
 * The question about manual overrides from scheduleEvaluation, or null. The
 * server asks it when the shipment has labs with a manual override, and sends
 * the dialog's title, body and button labels, already translated.
 */
function eptOverrideQuestion(result) {
    var text = String(result === undefined || result === null ? '' : result).trim();
    if (text.charAt(0) !== '{') {
        return null;
    }
    try {
        var answer = JSON.parse(text);
        return answer && answer.overrides ? answer : null;
    } catch (e) {
        return null;
    }
}

/**
 * Show the Re-Evaluate dialog that lists the overridden labs. Each lab is ticked,
 * so its override is kept. On confirm, onConfirm() gets the map ids of the
 * unticked labs, which are evaluated again from their responses.
 */
function eptAskAboutOverrides(question, onConfirm) {
    var dialog = bootbox.dialog({
        title: $('<div>').text(question.title || '').html(),
        message: question.html,
        className: 'keep-overrides-modal',
        buttons: {
            cancel: { label: $('<div>').text(question.cancel || 'Cancel').html(), className: 'btn-default' },
            confirm: {
                label: $('<div>').text(question.confirm || 'Re-evaluate').html(),
                className: 'btn-danger',
                callback: function () {
                    var clear = [];
                    dialog.find('.js-keep-override').each(function () {
                        if (!this.checked) {
                            clear.push(this.value);
                        }
                    });
                    onConfirm(clear);
                }
            }
        }
    });
    var sync = function () {
        var boxes = dialog.find('.js-keep-override');
        var kept = boxes.filter(':checked').length;
        boxes.each(function () {
            $(this).closest('tr').toggleClass('is-cleared', !this.checked);
        });
        var all = dialog.find('.js-keep-all');
        all.prop('checked', kept === boxes.length);
        all.prop('indeterminate', kept > 0 && kept < boxes.length);
    };
    dialog.on('change', '.js-keep-override', sync);
    dialog.on('change', '.js-keep-all', function () {
        dialog.find('.js-keep-override').prop('checked', this.checked);
        sync();
    });
    return dialog;
}

/**
 * Queue an evaluation. If another job for the shipment is queued or running,
 * the server's question decides whether to replace it. If the shipment has
 * manual overrides, the admin chooses which to keep first.
 */
function scheduleShipmentEvaluation(sId, onQueued) {
    var i18n = window.REPORTS_I18N || {};
    // The map ids to evaluate again, once the admin has answered the overrides dialog.
    var clearOverrides = null;
    var send = function (replace) {
        var data = { sid: sId, format: 'html', replace: replace ? 1 : 0 };
        if (clearOverrides !== null) {
            data.overridesReviewed = 1;
            data.clearOverrides = clearOverrides;
        }
        $.blockUI();
        $.post('/admin/evaluate/schedule-evaluation', data)
            .done(function (result) {
                $.unblockUI();
                var busy = eptBusyAnswer(result);
                if (busy) {
                    eptHandleBusy(busy, function () { send(true); });
                    return;
                }
                var question = eptOverrideQuestion(result);
                if (question) {
                    eptAskAboutOverrides(question, function (clear) {
                        clearOverrides = clear;
                        send(replace);
                    });
                    return;
                }
                alert(i18n.evaluationQueued || 'The shipment is queued for evaluation.');
                if (typeof onQueued === 'function') {
                    onQueued();
                } else {
                    eptRefreshShipmentRows();
                }
            })
            .fail(function (xhr) {
                $.unblockUI();
                // A refused request (for example a lab that is not in the shipment) says why.
                var refusal = eptBusyAnswer(xhr ? xhr.responseText : '');
                alert(refusal ? refusal.message : (i18n.evaluationFailed || 'ePT could not queue the evaluation. Try again.'));
            });
    };
    send(false);
}

// To generate participant individual reports
function generateReports(sId, checkReportDate, surveyDate, _type) {
    // Translated strings injected by the host page (window.REPORTS_I18N);
    // English fallbacks keep the alerts working if the page skips injection.
    var i18n = window.REPORTS_I18N || {};
    if (checkReportDate == 1 || checkReportDate == true) {
        // The finalize page offers an approval date and approver name. Both are optional,
        // and the pages that finalize straight from a grid have no such fields. The
        // service falls back to the finalizing admin and the current time either way.
        var payload = {
            sid: sId,
            type: _type
        };
        if (_type === 'finalized') {
            payload.resultsApprovedOn = $('#resultsApprovedOn').val() || '';
            payload.resultsApprovedBy = String($('#resultsApprovedBy').val() || '').trim();
        }

        var send = function (replace) {
            payload.replace = replace ? 1 : 0;
            $.blockUI();
            $.post("/reports/generate-reports/queue-reports-generation", payload)
                .done(function (result) {
                    $.unblockUI();
                    // Another job for this shipment is queued or running. Nothing was
                    // queued. The server's message says what, and may ask to replace it.
                    var busy = eptBusyAnswer(result);
                    if (busy) {
                        eptHandleBusy(busy, function () { send(true); });
                        return;
                    }
                    eptRefreshShipmentRows();
                })
                .fail(function () {
                    $.unblockUI();
                    alert(i18n.queueFailed || "ePT could not queue report generation. Try again.");
                });
        };
        send(false);
    } else {
        if (_type === 'finalized') {
            alert(i18n.cannotFinalize || "This shipment cannot be finalized yet.\n\nPlease generate the reports first, review them, and then finalize the shipment.");
        } else {
            alert(i18n.cannotGenerate || "Reports cannot be generated for this shipment yet.\n\nPlease evaluate the shipment first and then generate the reports.");
        }
    }
}

/**
 * Job Progress Tracker Module
 * Polls for report generation progress and updates the UI
 */
var JobProgressTracker = (function () {
    var pollInterval = null;
    var POLL_DELAY = 2000; // 2 seconds
    var currentShipmentId = null;

    function init(shipmentId) {
        currentShipmentId = shipmentId;
        checkProgress(shipmentId);
    }

    function checkProgress(shipmentId) {
        $.ajax({
            url: '/reports/generate-reports/get-job-progress',
            type: 'POST',
            data: { sid: shipmentId },
            dataType: 'json',
            success: function (data) {
                updateProgressUI(data);

                if (data.in_progress) {
                    showProgressTracker();
                    startPolling(shipmentId);
                } else {
                    stopPolling();
                    if (data.status === 'evaluated' || data.status === 'finalized') {
                        showCompletionMessage(data);
                    }
                }
            },
            error: function () {
                console.error('Failed to fetch job progress');
                // Retry after delay on error
                setTimeout(function () {
                    if (currentShipmentId) {
                        checkProgress(currentShipmentId);
                    }
                }, POLL_DELAY * 2);
            }
        });
    }

    function startPolling(shipmentId) {
        if (pollInterval) return; // Already polling

        pollInterval = setInterval(function () {
            checkProgress(shipmentId);
        }, POLL_DELAY);
    }

    function stopPolling() {
        if (pollInterval) {
            clearInterval(pollInterval);
            pollInterval = null;
        }
    }

    function updateProgressUI(data) {
        var $tracker = $('#job-progress-tracker');

        // Update status badge
        var statusText = formatStatus(data.status);
        var statusClass = getStatusClass(data.status);
        $tracker.find('.status-badge')
            .text(statusText)
            .css('background', statusClass === 'processing' ? 'rgba(255,255,255,0.3)' :
                statusClass === 'completed' ? '#5cb85c' : 'rgba(255,255,255,0.2)');

        // Update progress bar
        var percent = data.participant_reports ? data.participant_reports.percentage : 0;
        var completed = data.participant_reports ? data.participant_reports.completed : 0;
        var total = data.participant_reports ? data.participant_reports.total : 0;

        $tracker.find('.progress-bar')
            .css('width', percent + '%')
            .attr('aria-valuenow', percent)
            .text(Math.round(percent) + '%');

        // Update progress text
        $tracker.find('.progress-text').text(
            completed + ' of ' + total + ' participant reports generated'
        );

        // Update summary status
        var summaryStatus = 'Pending';
        if (data.summary_report) {
            if (data.summary_report.status === 'completed') {
                summaryStatus = '<span style="color: #5cb85c;"><i class="icon-ok"></i> Completed</span>';
            } else if (data.summary_report.status === 'not_started') {
                summaryStatus = 'Not Started';
            } else {
                summaryStatus = '<i class="icon-spinner icon-spin"></i> Generating...';
            }
        }
        $tracker.find('.summary-status').html(summaryStatus);

        // Update elapsed time
        if (data.started_at) {
            var elapsed = calculateElapsed(data.started_at);
            $tracker.find('.elapsed-time').text('Started: ' + elapsed + ' ago');
        }

        // Update progress bar color on completion
        if (!data.in_progress && (data.status === 'evaluated' || data.status === 'finalized')) {
            $tracker.find('.progress-bar')
                .removeClass('progress-bar-info progress-bar-striped active')
                .addClass('progress-bar-success');
        }
    }

    function showProgressTracker() {
        $('#job-progress-tracker').slideDown(300);
    }

    function showCompletionMessage(data) {
        var $tracker = $('#job-progress-tracker');

        // Update heading to show completion
        $tracker.find('.panel-heading strong').html('<i class="icon-ok"></i> Report Generation Complete');
        $tracker.find('.status-badge').text('Completed').css('background', '#5cb85c');

        // Reload page after short delay to show updated reports
        setTimeout(function () {
            location.reload();
        }, 1500);
    }

    function getStatusClass(status) {
        var statusMap = {
            'pending': 'pending',
            'generating': 'processing',
            'finalizing': 'processing',
            'evaluated': 'completed',
            'finalized': 'completed',
            'processing': 'processing',
            'completed': 'completed'
        };
        return statusMap[status] || 'pending';
    }

    function formatStatus(status) {
        var statusLabels = {
            'pending': 'Queued',
            'generating': 'Generating...',
            'finalizing': 'Finalizing...',
            'evaluated': 'Completed',
            'finalized': 'Finalized',
            'processing': 'Processing...',
            'completed': 'Completed'
        };
        return statusLabels[status] || status;
    }

    function calculateElapsed(startTime) {
        // Server DATETIMEs carry no zone; eptParseDbDate (date-range-presets.phtml) reads them right.
        var start = window.eptParseDbDate ? window.eptParseDbDate(startTime) : new Date(startTime.replace(' ', 'T'));
        if (!start) return '';
        var now = new Date();
        var diff = Math.floor((now - start) / 1000);

        if (diff < 0) diff = 0;

        var hours = Math.floor(diff / 3600);
        var minutes = Math.floor((diff % 3600) / 60);
        var seconds = diff % 60;

        if (hours > 0) {
            return hours + 'h ' + minutes + 'm';
        } else if (minutes > 0) {
            return minutes + 'm ' + seconds + 's';
        } else {
            return seconds + 's';
        }
    }

    // Public API
    return {
        init: init,
        stop: stopPolling
    };
})();

/**
 * Cancel a report generation job
 * @param {string} shipmentId - Base64 encoded shipment ID
 */
function cancelReportJob(shipmentId) {
    if (!confirm('Are you sure you want to cancel this report generation job?')) {
        return;
    }

    $.ajax({
        url: '/reports/generate-reports/cancel-job',
        type: 'POST',
        data: { sid: shipmentId },
        dataType: 'json',
        success: function (response) {
            if (response.success) {
                alert('Job cancelled successfully');
                // Stop polling and reload page
                if (typeof JobProgressTracker !== 'undefined') {
                    JobProgressTracker.stop();
                }
                location.reload();
            } else {
                alert('Failed to cancel job: ' + response.message);
            }
        },
        error: function () {
            alert('Error cancelling job. Please try again.');
        }
    });
}
