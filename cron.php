#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit('CLI only'); }

$config = require __DIR__ . '/config.php';
require __DIR__ . '/src/ReservationService.php';

$opts = getopt('v', ['dry-run', 'housekeeping', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php cron.php [-v] [--dry-run] [--housekeeping]\n"
       . "  -v             print log lines to the console\n"
       . "  --dry-run      report what would be released, change nothing\n"
       . "  --housekeeping also purge old history rows\n";
    exit(0);
}
$verbose = isset($opts['v']);
$dryRun  = isset($opts['dry-run']);

// ---- logger -------------------------------------------------------------
$log = function (string $level, string $msg) use ($config, $verbose): void {
    $line = sprintf("[%s] [%s] %s\n", date('Y-m-d H:i:s'), $level, $msg);
    @mkdir(dirname($config['log_file']), 0775, true);
    file_put_contents($config['log_file'], $line, FILE_APPEND | LOCK_EX);
    if ($verbose || $level === 'ERROR') {
        fwrite($level === 'ERROR' ? STDERR : STDOUT, $line);
    }
};

// ---- prevent overlapping runs -------------------------------------------
$lock = fopen($config['lock_file'], 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $log('WARN', 'Previous run still active, skipping');
    exit(2);
}

// ---- run ----------------------------------------------------------------
$started = microtime(true);
$status  = 'ok';
$message = '';
$stats   = ['reservations' => 0, 'units' => 0, 'per_article' => []];
$issues  = [];
$runId   = 0;

try {
    $pdo = require __DIR__ . '/db.php';

    $pdo->prepare('INSERT INTO cron_runs (started_at, dry_run, status) VALUES (NOW(), ?, "running")')
        ->execute([(int)$dryRun]);
    $runId = (int)$pdo->lastInsertId();

    $svc = new ReservationService($pdo, $log);

    // 1) Release expired reservations
    $stats = $svc->releaseExpired($config['batch_size'], $dryRun);
    $prefix = $dryRun ? '[dry-run] would release' : 'Released';
    $log('INFO', "$prefix {$stats['reservations']} reservation(s), {$stats['units']} unit(s)");
    foreach ($stats['per_article'] as $articleId => $qty) {
        $log('INFO', "  article #$articleId: +$qty back in stock");
    }

    // 2) Consistency check
    $issues = $svc->reconcile();
    foreach ($issues as $i) {
        $log('WARN', sprintf(
            'Mismatch on article #%d (%s): total=%d standard=%d cart=%d reserved=%d',
            $i['id'], $i['name'], $i['total_qty'], $i['standard_qty'], $i['cart_qty'], $i['reserved']
        ));
    }
    if ($issues) { $status = 'warning'; }

    // 3) Optional cleanup (run hourly via separate cron line)
    if (isset($opts['housekeeping']) && !$dryRun) {
        $deleted = $svc->housekeeping($config['retention_days']);
        $log('INFO', 'Housekeeping deleted: ' . json_encode($deleted));
        $message = 'housekeeping: ' . json_encode($deleted);
    }
} catch (Throwable $e) {
    $status  = 'error';
    $message = $e->getMessage();
    $log('ERROR', get_class($e) . ': ' . $e->getMessage());
}

// ---- record the run -----------------------------------------------------
$durationMs = (int)round((microtime(true) - $started) * 1000);
if ($runId && isset($pdo)) {
    try {
        $pdo->prepare(
            'UPDATE cron_runs SET finished_at = NOW(), duration_ms = ?, status = ?,
                    reservations_released = ?, units_released = ?, issues_found = ?, message = ?
             WHERE id = ?'
        )->execute([$durationMs, $status, $stats['reservations'], $stats['units'],
                    count($issues), $message ?: null, $runId]);
    } catch (Throwable $e) {
        $log('ERROR', 'Could not save run record: ' . $e->getMessage());
    }
}
$log('INFO', "Run finished: status=$status, {$durationMs} ms");

flock($lock, LOCK_UN);
exit($status === 'error' ? 1 : 0);