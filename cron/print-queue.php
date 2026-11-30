<?php
/**
 * Automatic print queue.
 *
 * Run this from cPanel cron (CLI only):
 *
 *   /usr/local/bin/php /home/snapprin/public_html/cron/print-queue.php \
 *     >> /home/snapprin/print-queue.log 2>&1
 *
 * It sends accepted orders to Epson in small batches, then refreshes the
 * status of jobs already printing. A database lock prevents overlapping runs.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/config.php';

date_default_timezone_set(APP_TIMEZONE);
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/epson.php';

@set_time_limit(PRINT_SEQUENTIAL_SECONDS + STATUS_BATCH_SECONDS + (3 * EPSON_TIMEOUT) + 20);

$lock = db_val("SELECT GET_LOCK('printfree_print_queue', 0)");
if ((int) $lock !== 1) {
    // The previous run is still working. The next cron tick will pick up.
    exit(0);
}

// Record liveness after winning the worker lock, so a series of skipped cron
// ticks cannot hide a hung worker that still holds the lock.
set_setting('print_queue_last_run', now());
// Publish how long this run may legitimately last, so the dashboard and the
// watchdog can tell a long slice from a dead worker.
set_setting('print_queue_slice_deadline', date('Y-m-d H:i:s', time() + PRINT_SLICE_BUDGET_SECONDS));
print_worker_alive(true);

$exitCode = 0;
$messages = [];
$errors   = [];

// Set when a status check could not reach Epson and cleared by the next call
// that gets through, so one blip does not label the whole run as unreachable.
$transportNote = null;

try {
    $epson = EpsonClient::fromSettings();

    // While an upload or status call is in flight, keep proving the run is alive.
    $epson->onActivity = static function (): void {
        print_worker_alive();
    };

    // Automatic approval picks up uploads that never sent their last batch
    // (failed batch, closed tab). Idle time is measured from the order's last
    // change, so a slow multi-batch upload is left alone until it settles.
    if (auto_approve_orders()) {
        $idlePending = db_all(
            "SELECT o.id
             FROM orders o
             WHERE o.status = 'pending'
               AND o.updated_at <= ?
               AND EXISTS (SELECT 1 FROM order_photos p WHERE p.order_id = o.id)",
            [date('Y-m-d H:i:s', time() - (ORDER_AUTO_APPROVE_GRACE_MINUTES * 60))]
        );

        foreach ($idlePending as $pendingOrder) {
            accept_order_for_printing((int) $pendingOrder['id'], AUTO_APPROVER_ACTOR);
        }

        if ($idlePending !== []) {
            $messages[] = count($idlePending) . ' order' . (count($idlePending) === 1 ? '' : 's')
                . ' approved automatically.';
        }
    }

    $queuedOrders = (int) db_val(
        "SELECT COUNT(*) FROM orders o
         WHERE o.status = 'accepted'
           AND EXISTS (SELECT 1 FROM order_photos p WHERE p.order_id = o.id AND p.status = 'pending')"
    );

    if (!$epson->isConnected()) {
        if ($queuedOrders > 0) {
            $messages[] = $queuedOrders . ' accepted order' . ($queuedOrders === 1 ? '' : 's')
                . ' waiting; the printer is not linked.';
        }
    } else {
        // A paused queue still tracks the sheet already on the printer, but it
        // sends nothing new until an administrator resumes printing.
        $sendDeadline = printing_paused() ? 0.0 : microtime(true) + PRINT_SEQUENTIAL_SECONDS;

        if (printing_paused()) {
            $pauseNote  = (string) setting('print_queue_paused_note', '');
            $messages[] = 'Printing is paused' . ($pauseNote !== '' ? ' (' . $pauseNote . ')' : '') . '; no photos were sent.';
        }

        // Strictly one order, one sheet at a time. The worker only sends a
        // photo when nothing is already on the printer, then waits for that
        // job to finish before sending the next photo of the same order. A
        // second order is not touched until the first has no photos left, so
        // prints can no longer arrive from different orders mixed together.
        $sentTotal         = 0;
        $failedTotal       = 0;
        $skippedTotal      = 0;
        $transportFailures = 0;
        $frontRef     = '';
        $frontId      = 0;

        // The next photo is created and uploaded while the current sheet is
        // still printing, so the printer only waits for a start command.
        $prepared  = null;

        // An unresolved paper or ink stop holds the queue: a job sent now would
        // only fail, so nothing new is handed over until the printer is ready.
        $supplyHold = printer_supply_block();

        $prepareNext = static function (array $order) use ($epson, &$messages, &$errors): ?array {
            $next = db_one(
                'SELECT ' . order_photo_columns() . '
                 FROM order_photos
                 WHERE order_id = ? AND status = \'pending\'
                 ORDER BY position ASC, id ASC
                 LIMIT 1',
                [(int) $order['id']]
            );

            if ($next === null) {
                return null;
            }

            $ready = prepare_photo_for_printer($epson, $order, $next, ['pending']);

            if ($ready['ok']) {
                return ['order_id' => (int) $order['id'], 'photo' => $next, 'job' => $ready['job']];
            }

            if (!empty($ready['transient'])) {
                $messages[] = (string) $order['reference'] . ': ' . $ready['error'];
            } elseif (empty($ready['skipped'])) {
                $errors[] = (string) $order['reference'] . ': ' . $ready['error'];
            }

            return null;
        };

        // Wait in short slices so the run keeps proving it is alive.
        $waitFor = static function (float $seconds): void {
            $remaining = $seconds;

            while ($remaining > 0) {
                $slice = min(1.0, $remaining);
                usleep((int) round($slice * 1000000));
                $remaining -= $slice;
                print_worker_alive();
            }
        };

        // A connection that never opened is retried inside this same run, so
        // printing restarts the moment Epson answers instead of waiting for the
        // next cron tick. Only transport failures are retried; a rejected
        // request is a real error and is reported as one.
        $retryTransport = static function (callable $attempt, string $reference) use (&$messages, $sendDeadline): array {
            $result = $attempt();
            $tries  = 0;

            while (!empty($result['transient'])
                && empty($result['skipped'])
                && $tries < PRINT_TRANSPORT_RETRIES
                && microtime(true) < $sendDeadline) {
                $tries++;
                $pause = min(20, 5 * $tries);
                $messages[] = $reference . ': Epson did not answer; retrying in ' . $pause . 's.';
                sleep($pause);
                $result = $attempt();
            }

            return $result;
        };

        // Queue position is the time the order was accepted, not its id, so an
        // order submitted later but accepted first prints first. Orders
        // accepted before the column existed fall back to their submit time.
        $queueOrder = accepted_at_column_ready()
            ? 'COALESCE(o.accepted_at, o.created_at) ASC, o.id ASC'
            : 'o.created_at ASC, o.id ASC';

        while (microtime(true) < $sendDeadline) {
            print_worker_alive();

            // Set when this pass is the paper/ink hold's automatic retry, so the
            // sheet it sends is recorded for the Maintenance page.
            $retrying = false;

            // Maintenance mode can be switched on while this run is mid-slice.
            // The deadline above was decided when the run started, so read the
            // switch on every pass too: a pause must stop the next sheet, not
            // wait for the slice (up to PRINT_SEQUENTIAL_SECONDS) to run out
            // while the printer keeps working through the queue. The sheet
            // already on the printer is tracked by the status check below.
            if (printing_paused()) {
                $messages[] = 'Printing was paused during this run; no more photos were sent.';
                break;
            }

            $frontOrder = db_one(
                "SELECT o.*
                 FROM orders o
                 WHERE o.status IN ('accepted', 'printing')
                   AND EXISTS (
                       SELECT 1 FROM order_photos p
                       WHERE p.order_id = o.id AND p.status IN ('pending', 'printing')
                   )
                 ORDER BY " . $queueOrder . "
                 LIMIT 1"
            );

            if ($frontOrder === null) {
                break;
            }

            $frontId  = (int) $frontOrder['id'];
            $frontRef = (string) $frontOrder['reference'];

            // Give this order its details sheet before its last photo is sent,
            // so the sheet comes out after the photos. Orders accepted before
            // the option existed get one here too; turning the option off drops
            // any sheet that is still only queued.
            if (order_details_sheet_enabled()) {
                ensure_order_details_sheet($frontId);
            } else {
                order_details_sheet_discard_pending($frontId);
            }

            if ($prepared !== null && $prepared['order_id'] !== $frontId) {
                // The front order changed: the uploaded job is not needed.
                $prepared = null;
            }

            $printing = db_one(
                "SELECT p.id, p.order_id, p.status, p.epson_job_id"
                . (print_started_column_ready() ? ', p.print_started_at' : '')
                . (order_photo_kind_column_ready() ? ', p.kind' : '') . "
                 FROM order_photos p
                 JOIN orders o ON o.id = p.order_id
                 WHERE p.status = 'printing'
                   AND p.epson_job_id IS NOT NULL
                   AND p.epson_job_id <> ''
                   AND o.status <> 'cancelled'
                 ORDER BY p.id ASC
                 LIMIT 1"
            );

            if ($printing !== null) {
                // Something is on the printer. Only the front order may use it;
                // a photo from another order (a manual send) must finish first.
                if ((int) $printing['order_id'] !== $frontId) {
                    break;
                }

                $checkedAt = microtime(true);
                $lastCheck = print_last_check_at();

                try {
                    $jobPayload = $epson->jobStatus((string) $printing['epson_job_id']);
                    $jobState   = $epson->jobState($jobPayload);
                    $result     = $epson->interpretJobStatus($jobPayload);
                } catch (EpsonException $e) {
                    if (!$e->transport) {
                        $errors[] = $e->getMessage();
                        break;
                    }

                    // A dropped connection is not a print failure: the sheet is
                    // still printing, so keep the run alive and try again, but
                    // back off so a throttling Epson endpoint is not hammered.
                    $transportFailures++;
                    $transportNote = 'Epson did not answer a status check; retrying.';
                    $waitFor((float) min(30, PRINT_POLL_SECONDS << min(3, $transportFailures)));
                    continue;
                }

                $transportFailures = 0;
                $transportNote     = null;
                print_note_status_check();

                $photoStatus  = $result['status'];
                $isDetailsRow = ($printing['kind'] ?? 'photo') === 'details';

                // Out of paper (or ink) fails the job before the sheet prints.
                // That is not a print failure: the row goes back in the queue and
                // the printer is held below, so topping it up prints the photo
                // instead of leaving a reprint for the operator.
                $stopReason = (string) ($jobState['reason'] ?? '');
                $heldReason = (string) ($supplyHold['reason'] ?? '');

                // Epson accepted the job but the printer has not started it:
                // the printer is refusing work, not failing the print, so the
                // sheet goes back in the queue and the queue is held below.
                if (printer_job_unstarted($jobState, $printing['print_started_at'] ?? null)) {
                    $stopReason = 'printer_not_starting';
                }

                $supplyWait = $stopReason === 'printer_not_starting'
                    || ($photoStatus === 'failed'
                        && (printer_stop_is_waitable($stopReason) || printer_stop_is_waitable($heldReason)));

                if ($supplyWait) {
                    // An unstarted job is still queued at Epson: cancel it, or it
                    // could start later and print a second copy of the requeued
                    // sheet. A failed job needs no cancel.
                    if ($stopReason === 'printer_not_starting') {
                        try {
                            $epson->cancelJob((string) $printing['epson_job_id']);
                        } catch (Throwable) {
                            // Epson also expires jobs that are never started.
                        }
                    }

                    printer_supply_note_try_result((int) $printing['id'], 'failed');
                    printer_requeue_unprinted_photo($printing, printer_stop_is_waitable($stopReason) ? $stopReason : $heldReason);

                    // The next photo is already uploaded; it would fail the same
                    // way, so drop that job rather than feeding the printer.
                    if ($prepared !== null) {
                        try {
                            $epson->cancelJob((string) ($prepared['job']['jobId'] ?? ''));
                        } catch (Throwable) {
                            // Epson also expires jobs that are never started.
                        }

                        $prepared = null;
                    }
                } elseif ($photoStatus === 'failed' && $isDetailsRow) {
                    // The sheet is an extra, not the customer's photo: drop it
                    // instead of failing the order or asking for a reprint.
                    $photoStatus = 'cancelled';
                    log_order_event(
                        (int) $printing['order_id'],
                        'printing',
                        'The order details sheet could not be printed; the photos are unaffected.',
                        'Cron'
                    );
                }

                if (!$supplyWait && $photoStatus !== 'printing') {
                    db_update('order_photos', [
                        'status'        => $photoStatus,
                        'printed_at'    => $photoStatus === 'completed'
                            ? print_finished_at($lastCheck, $printing['print_started_at'] ?? null)
                            : null,
                        'error_message' => $photoStatus === 'failed' ? $result['detail'] : null,
                    ], 'id = ?', [$printing['id']]);

                    if ($photoStatus === 'completed'
                        && printer_supply_note_try_result((int) $printing['id'], 'printed')) {
                        // The retry went through: paper is back, so the hold is done.
                        printer_supply_clear();
                        $supplyHold = printer_supply_block();
                        $messages[] = 'The retried sheet printed; the paper/ink hold was cleared.';
                    }

                    if ($photoStatus === 'failed') {
                        $failedTotal++;
                    }

                    sync_order_status((int) $printing['order_id'], 'Cron');

                    // The printer is free now: start the photo that was uploaded
                    // while this sheet printed, then upload the next one.
                    if ($prepared !== null && $result['status'] !== 'printing') {
                        $nextPhoto = $prepared['photo'];
                        $nextJob   = $prepared['job'];
                        $prepared  = null;

                        $started = $retryTransport(
                            static fn (): array => start_prepared_photo($epson, $frontOrder, $nextPhoto, $nextJob),
                            $frontRef
                        );

                        if ($started['ok']) {
                            $sentTotal++;
                            sync_order_status($frontId, 'Cron');
                            $prepared = $prepareNext($frontOrder);
                        } elseif (!empty($started['skipped'])) {
                            $skippedTotal++;
                        } elseif (!empty($started['transient'])) {
                            $messages[] = $frontRef . ': ' . $started['error'];
                        } else {
                            $failedTotal++;
                            $errors[] = $frontRef . ': ' . $started['error'];
                        }
                    }
                }

                // A stopped job is paper, ink or a jam: hold the queue and tell
                // the operator now, rather than feeding it the next photo. A
                // finished job can still carry Epson's last reason, and that is
                // not a new stop: re-holding on it would keep the queue dead
                // long after the sheet printed.
                if (!in_array($photoStatus, ['completed', 'cancelled'], true)
                    && in_array($stopReason, ['media_empty', 'media_jam', 'marker_supply_empty', 'printer_not_starting'], true)) {
                    $supplyAction = printer_supply_note_stop($stopReason);

                    if ($supplyAction === 'alert') {
                        $messages[] = 'Printer stopped: ' . printer_supply_label($stopReason)
                            . '. The queue is held and the operator was emailed.';
                    } elseif ($supplyAction === 'reminder') {
                        $messages[] = 'Printer still stopped: ' . printer_supply_label($stopReason) . '.';
                    }

                    // Only a job Epson stopped can prove the printer is moving
                    // again when it resumes; the unstarted job is requeued.
                    if ($stopReason !== 'printer_not_starting') {
                        set_setting('printer_supply_stopped_job', (string) $printing['epson_job_id']);
                    }

                    $supplyHold = printer_supply_block();
                } elseif ($supplyHold['active']
                    && $result['status'] === 'printing'
                    && (string) setting('printer_supply_stopped_job', '') === (string) $printing['epson_job_id']) {
                    // Only the job Epson actually stopped proves the printer is
                    // moving again when it resumes. A freshly sent retry stays
                    // under the hold until it completes.
                    printer_supply_clear();
                    $supplyHold = printer_supply_block();
                    $messages[] = 'The printer is moving again; the paper/ink hold was cleared.';
                }

                // The failed job is gone and the printer is held: end the run
                // rather than waiting out a poll interval on nothing.
                if ($supplyWait) {
                    $messages[] = $stopReason === 'printer_not_starting'
                        ? 'The printer did not start the sheet; it is back in the queue and printing is held.'
                        : 'The sheet is back in the queue; printing waits until the printer is topped up and the hold is cleared.';
                    break;
                }

                // Poll quickly at the start of a sheet so a short job is noticed
                // at once, keep the long middle light, then watch closely again
                // as the sheet nears its usual finish time. That keeps the gap
                // between sheets short without multiplying connections through
                // a route to Epson that is still dropping some.
                $pollSeconds = PRINT_POLL_SECONDS;
                $startedAt   = !empty($printing['print_started_at'])
                    ? strtotime((string) $printing['print_started_at'])
                    : false;

                if ($startedAt !== false) {
                    $elapsed = time() - $startedAt;

                    if ($elapsed >= PRINT_POLL_TAIL_START_SECONDS && $elapsed <= PRINT_POLL_TAIL_END_SECONDS) {
                        $pollSeconds = PRINT_POLL_TAIL_SECONDS;
                    } elseif ($elapsed > PRINT_POLL_FAST_SECONDS) {
                        $pollSeconds = PRINT_POLL_SLOW_SECONDS;
                    }
                }

                if ($supplyHold['active']) {
                    $pollSeconds = 60; // stopped: no point asking every few seconds
                }

                // The status call itself takes seconds, so only wait what is left
                // of the poll interval and start the next sheet sooner.
                $wait = $pollSeconds - (microtime(true) - $checkedAt);

                if ($wait > 0) {
                    $waitFor((float) $wait);
                }

                continue;
            }

            // Nothing may be sent while a paper or ink stop is unresolved —
            // except the timed retry that finds out whether paper is back. If
            // the tray is still empty the sheet fails again and the hold stays;
            // if it prints, the status check above clears the hold by itself.
            if ($supplyHold['active'] && !printer_supply_retry_due()) {
                $messages[] = 'Holding the queue: ' . $supplyHold['label']
                    . ($supplyHold['since'] !== '' ? ' (since ' . format_date($supplyHold['since']) . ')' : '') . '.';
                break;
            }

            if ($supplyHold['active']) {
                $retrying = true;
                printer_supply_retry_arm();
                $messages[] = 'Trying the printer again (' . printer_supply_label((string) $supplyHold['reason'])
                    . '); the hold clears by itself if the sheet prints.';
            }

            // The printer is free: start the photo uploaded for it, if any.
            if ($prepared !== null) {
                $nextPhoto = $prepared['photo'];
                $nextJob   = $prepared['job'];
                $prepared  = null;

                $started = $retryTransport(
                    static fn (): array => start_prepared_photo($epson, $frontOrder, $nextPhoto, $nextJob),
                    $frontRef
                );

                if ($started['ok']) {
                    $sentTotal++;
                    sync_order_status($frontId, 'Cron');
                    $prepared = $prepareNext($frontOrder);
                    continue;
                }

                if (!empty($started['skipped'])) {
                    $skippedTotal++;
                    continue;
                }

                if (!empty($started['transient'])) {
                    $messages[] = $frontRef . ': ' . $started['error'];
                    break;
                }

                $failedTotal++;
                $errors[] = $frontRef . ': ' . $started['error'];
                break;
            }

            // Nothing is uploaded yet: send the next photo of the front order.
            $pending = db_one(
                'SELECT ' . order_photo_columns() . '
                 FROM order_photos
                 WHERE order_id = ? AND status = \'pending\'
                 ORDER BY position ASC, id ASC
                 LIMIT 1',
                [$frontId]
            );

            if ($pending === null) {
                // Only failed photos left in front; the next run moves on.
                break;
            }

            $result = $retryTransport(
                static fn (): array => send_photo_to_printer($epson, $frontOrder, $pending, ['pending']),
                (string) $frontOrder['reference']
            );

            if (!empty($result['skipped'])) {
                $skippedTotal++;
                usleep(500000);
                continue;
            }

            if (!$result['ok']) {
                if (!empty($result['transient'])) {
                    // Nothing reached the printer: try again on the next run
                    // rather than reporting a failure or a failed photo.
                    $messages[] = $frontOrder['reference'] . ': ' . $result['error'];
                    break;
                }

                $failedTotal++;
                $errors[] = $frontOrder['reference'] . ': ' . $result['error'];
                break;
            }

            $sentTotal++;

            if ($retrying) {
                printer_supply_note_try((int) ($pending['id'] ?? 0));
            }

            // Mark the order as printing straight away (not only when a photo
            // finishes) so the dashboard reflects the active order.
            sync_order_status($frontId, 'Cron');

            // Upload the following photo now, while this sheet prints, so the
            // printer starts it as soon as Epson reports this one finished.
            $prepared = $prepareNext($frontOrder);
        }

        // A job uploaded for the next photo that never got started (the slice
        // ended while this sheet was still printing) is dropped, so unstarted
        // jobs do not build up in the Epson account.
        if ($prepared !== null) {
            try {
                $epson->cancelJob((string) ($prepared['job']['jobId'] ?? ''));
            } catch (Throwable) {
                // Epson also expires jobs that are never started.
            }

            $prepared = null;
        }

        if ($sentTotal > 0) {
            $messages[] = $frontRef . ': ' . $sentTotal . ' photo'
                . ($sentTotal === 1 ? '' : 's') . ' sent one at a time.';
        }

        if ($skippedTotal > 0) {
            $messages[] = $skippedTotal . ' photo' . ($skippedTotal === 1 ? '' : 's')
                . ' skipped because another process was already sending it.';
        }

        if ($failedTotal > 0) {
            $messages[] = $failedTotal . ' photo' . ($failedTotal === 1 ? '' : 's') . ' failed.';
            $exitCode = 1;
        }

        $jobs = db_all(
            'SELECT p.id, p.order_id, p.status, p.epson_job_id'
            . (print_started_column_ready() ? ', p.print_started_at' : '')
            . (order_photo_kind_column_ready() ? ', p.kind' : '') . '
             FROM order_photos p
             JOIN orders o ON o.id = p.order_id
             WHERE p.status = \'printing\'
               AND p.epson_job_id IS NOT NULL
               AND p.epson_job_id <> \'\'
               AND o.status <> \'cancelled\'
             ORDER BY p.id ASC
             LIMIT ' . STATUS_BATCH_MAX
        );

        $statusDeadline = microtime(true) + STATUS_BATCH_SECONDS;
        $checked        = 0;
        $touchedOrders  = [];
        // A stop seen before the job failed, used when Epson omits the reason
        // from the failed status itself.
        $heldReason = (string) (printer_supply_block()['reason'] ?? '');

        foreach ($jobs as $index => $photo) {
            if ($index > 0 && microtime(true) >= $statusDeadline) {
                break;
            }

            $lastCheck = print_last_check_at();

            try {
                $payload = $epson->jobStatus((string) $photo['epson_job_id']);
                $result  = $epson->interpretJobStatus($payload);
                $state   = $epson->jobState($payload);
                $checked++;
                $transportNote = null;
                print_note_status_check();
                $touchedOrders[(int) $photo['order_id']] = true;

                if (printer_job_unstarted($state, $photo['print_started_at'] ?? null)) {
                    // Accepted by Epson but never started: the printer is
                    // refusing work. Put the sheet back and hold the queue.
                    // Cancel the unstarted job so it cannot print a second copy
                    // when the printer comes back.
                    try {
                        $epson->cancelJob((string) $photo['epson_job_id']);
                    } catch (Throwable) {
                        // Epson also expires jobs that are never started.
                    }

                    printer_supply_note_try_result((int) $photo['id'], 'failed');
                    printer_requeue_unprinted_photo($photo, 'printer_not_starting');
                    printer_supply_note_stop('printer_not_starting');
                    $messages[] = 'The printer did not start an accepted sheet; it is back in the queue and printing is held.';

                    continue;
                }

                if ($result['status'] !== $photo['status']) {
                    $nextStatus = $result['status'];
                    $stopReason = (string) ($state['reason'] ?? '');

                    if ($nextStatus === 'failed'
                        && (printer_stop_is_waitable($stopReason) || printer_stop_is_waitable($heldReason))) {
                        // The printer never fed the sheet: queue it again and
                        // hold the printer instead of marking a print failure.
                        $supplyReason = printer_stop_is_waitable($stopReason) ? $stopReason : $heldReason;
                        printer_supply_note_try_result((int) $photo['id'], 'failed');
                        printer_requeue_unprinted_photo($photo, $supplyReason);
                        printer_supply_note_stop($supplyReason);
                        $messages[] = 'The printer had ' . strtolower(printer_supply_label($supplyReason))
                            . '; the sheet is back in the queue.';

                        continue;
                    }

                    if ($nextStatus === 'failed' && ($photo['kind'] ?? 'photo') === 'details') {
                        $nextStatus = 'cancelled';
                        log_order_event(
                            (int) $photo['order_id'],
                            'printing',
                            'The order details sheet could not be printed; the photos are unaffected.',
                            'Cron'
                        );
                    }

                    db_update('order_photos', [
                        'status'        => $nextStatus,
                        'printed_at'    => $nextStatus === 'completed'
                            ? print_finished_at($lastCheck, $photo['print_started_at'] ?? null)
                            : null,
                        'error_message' => $nextStatus === 'failed' ? $result['detail'] : null,
                    ], 'id = ?', [$photo['id']]);

                    if ($nextStatus === 'completed'
                        && printer_supply_note_try_result((int) $photo['id'], 'printed')) {
                        printer_supply_clear();
                        $messages[] = 'The retried sheet printed; the paper/ink hold was cleared.';
                    }
                }
            } catch (EpsonException $e) {
                if ($e->transport) {
                    $transportNote = 'Epson did not answer a status check; retrying.';
                } else {
                    $errors[] = $e->getMessage();
                }
            }
        }

        if ($transportNote !== null) {
            $messages[] = $transportNote;
        }

        foreach (array_keys($touchedOrders) as $orderId) {
            sync_order_status((int) $orderId, 'Cron');
        }

        // Final completion sweep: even if no job was checked in this run, an
        // order whose photos are all completed must not stay stuck as
        // "printing". sync_order_status records the completion event.
        // A details sheet that was dropped (failed or cancelled) is not the
        // customer's photo, so it must not keep the order from completing.
        $sheetSweep = order_photo_kind_column_ready()
            ? " AND (p.kind <> 'details' OR p.status IN ('pending', 'printing'))"
            : '';

        $finishedOrders = db_all(
            "SELECT o.id
             FROM orders o
             WHERE o.status IN ('accepted', 'printing', 'failed')
               AND EXISTS (SELECT 1 FROM order_photos p WHERE p.order_id = o.id)
               AND NOT EXISTS (
                   SELECT 1 FROM order_photos p
                   WHERE p.order_id = o.id AND p.status <> 'completed'" . $sheetSweep . "
               )"
        );
        $completedOrders = 0;

        foreach ($finishedOrders as $finishedOrder) {
            if (sync_order_status((int) $finishedOrder['id'], 'Cron') === 'completed') {
                $completedOrders++;
            }
        }

        if ($completedOrders > 0) {
            $messages[] = $completedOrders . ' order' . ($completedOrders === 1 ? '' : 's') . ' marked completed.';
        }

        if ($checked > 0) {
            $messages[] = $checked . ' Epson job' . ($checked === 1 ? '' : 's') . ' checked.';
        }
    }

    // Make the outage visible in the worker log, not just in the settings the
    // dashboard reads.
    $outage = epson_outage_state();

    if ($outage['active']) {
        $messages[] = epson_outage_summary($outage) . '; printing resumes automatically when it answers.';
    }

    $recoveredAt = strtotime((string) $outage['recovered_at']) ?: false;

    if (!$outage['active'] && $recoveredAt !== false && (time() - $recoveredAt) < 300) {
        $minutes = max(1, (int) floor(((int) ($outage['last_duration'] ?? 0)) / 60));
        $messages[] = 'Epson answered again after ' . $minutes . ' min; the queue carried on by itself.';
    }

    // Photos the printer never reports back on are released here, whether or
    // not the printer is currently linked, so an order cannot sit in
    // "printing" for ever.
    $stuck = release_stuck_photos('Cron');

    if ($stuck !== []) {
        $messages[] = count($stuck) . ' stuck photo' . (count($stuck) === 1 ? ' was' : 's were')
            . ' released after ' . PRINT_JOB_STUCK_MINUTES . ' minutes for a retry.';
    }

    // An order accepted with no photos can never print. Close it instead of
    // leaving an empty job in the queue for ever.
    $emptyOrders = db_all(
        "SELECT o.id
         FROM orders o
         WHERE o.status IN ('accepted', 'printing')
           AND NOT EXISTS (SELECT 1 FROM order_photos p WHERE p.order_id = o.id)"
    );

    foreach ($emptyOrders as $emptyOrder) {
        update_order_status(
            (int) $emptyOrder['id'],
            'cancelled',
            'Cancelled automatically: the order has no photos to print.',
            'Cron'
        );
    }

    if ($emptyOrders !== []) {
        $messages[] = count($emptyOrders) . ' empty order' . (count($emptyOrders) === 1 ? '' : 's') . ' closed.';
    }
} catch (Throwable $e) {
    $exitCode = 1;
    $errors[] = $e->getMessage();
} finally {
    try {
        set_setting('print_queue_slice_deadline', '');
        set_setting('print_queue_liveness', '');
        db_val("SELECT RELEASE_LOCK('printfree_print_queue')");
    } catch (Throwable) {
        // The connection closing also releases the lock.
    }
}

// Outage emailing happens after the worker lock is released, so a slow mailer
// cannot block the next cron tick.
try {
    $outageAction = epson_outage_alert_if_needed();

    if ($outageAction === 'alert') {
        $messages[] = 'Epson outage alert emailed.';
    } elseif ($outageAction === 'reminder') {
        $messages[] = 'Epson outage reminder emailed.';
    } elseif ($outageAction === 'recovery') {
        $messages[] = 'Epson recovery email sent.';
    }
} catch (Throwable $e) {
    $errors[] = 'Epson outage alert failed: ' . $e->getMessage();
}

if ($messages !== []) {
    echo date('Y-m-d H:i:s') . ' ' . implode(' ', $messages) . PHP_EOL;
}

foreach (array_slice(array_values(array_unique($errors)), 0, 5) as $error) {
    fwrite(STDERR, date('Y-m-d H:i:s') . ' ' . $error . PHP_EOL);
}

if ($errors !== []) {
    $exitCode = 1;
}

// A connection that never opened is not a failed run: nothing was lost and
// the worker is retrying, so report it as a warning the dashboard can show.
$transportTrouble = $transportNote !== null;
$lastError        = implode(' ', array_unique($errors));

if ($lastError === '' && $transportTrouble) {
    $lastError = 'Epson did not answer a status check; the worker is retrying. No photos were lost.';
}

set_setting('print_queue_last_finished', now());
set_setting(
    'print_queue_last_status',
    $exitCode === 0 ? ($transportTrouble ? 'warning' : 'ok') : 'error'
);
set_setting('print_queue_last_error', mb_substr($lastError, 0, 1000));

if ($exitCode === 0) {
    set_setting('print_queue_last_success', now());
}

exit($exitCode);
