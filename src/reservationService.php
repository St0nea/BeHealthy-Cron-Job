<?php
declare(strict_types=1);

final class ReservationService
{
    private const RETRYABLE = [1205, 1213]; // lock wait timeout, deadlock

    public function __construct(private PDO $pdo, private Closure $log) {}

    /** Expire all overdue reservations and return units to stock, in batches. */
    public function releaseExpired(int $batchSize = 500, bool $dryRun = false): array
    {
        $stats = ['reservations' => 0, 'units' => 0, 'per_article' => []];

        do {
            $count = $this->withRetry(
                fn() => $this->releaseBatch($batchSize, $dryRun, $stats)
            );
        } while ($count === $batchSize && !$dryRun);

        return $stats;
    }

    private function releaseBatch(int $batchSize, bool $dryRun, array &$stats): int
    {
        $this->pdo->beginTransaction();

        // Lock the overdue rows; ordered by article to keep lock order consistent
        $stmt = $this->pdo->query(
            "SELECT id, article_id, qty FROM reservations
             WHERE status = 'active' AND expires_at <= NOW()
             ORDER BY article_id, id
             LIMIT " . (int)$batchSize . " FOR UPDATE"
        );
        $rows = $stmt->fetchAll();

        if (!$rows) {
            $this->pdo->rollBack();
            return 0;
        }

        $perArticle = [];
        foreach ($rows as $r) {
            $perArticle[$r['article_id']] = ($perArticle[$r['article_id']] ?? 0) + (int)$r['qty'];
        }

        if (!$dryRun) {
            $ids = array_column($rows, 'id');
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $this->pdo->prepare(
                "UPDATE reservations SET status = 'expired', closed_at = NOW() WHERE id IN ($in)"
            )->execute($ids);

            $upd = $this->pdo->prepare(
                'UPDATE articles
                 SET standard_qty = standard_qty + :q1, cart_qty = cart_qty - :q2
                 WHERE id = :id'
            );
            $logIns = $this->pdo->prepare(
                "INSERT INTO stock_log (article_id, event, qty, source) VALUES (?, 'expire', ?, 'cron')"
            );
            foreach ($perArticle as $articleId => $qty) {
                $upd->execute([':q1' => $qty, ':q2' => $qty, ':id' => $articleId]);
                $logIns->execute([$articleId, $qty]);
            }
            $this->pdo->commit();
        } else {
            $this->pdo->rollBack();
        }

        foreach ($perArticle as $articleId => $qty) {
            $stats['per_article'][$articleId] = ($stats['per_article'][$articleId] ?? 0) + $qty;
        }
        $stats['reservations'] += count($rows);
        $stats['units']        += array_sum($perArticle);

        return count($rows);
    }

    /** Find articles whose counters disagree with the reservations table. */
    public function reconcile(): array
    {
        return $this->pdo->query(
            "SELECT a.id, a.name, a.total_qty, a.standard_qty, a.cart_qty,
                    COALESCE(SUM(r.qty), 0) AS reserved
             FROM articles a
             LEFT JOIN reservations r ON r.article_id = a.id AND r.status = 'active'
             GROUP BY a.id, a.name, a.total_qty, a.standard_qty, a.cart_qty
             HAVING a.cart_qty <> reserved
                 OR a.standard_qty + a.cart_qty <> a.total_qty
                 OR a.standard_qty < 0"
        )->fetchAll();
    }

    /** Delete old history rows. */
    public function housekeeping(array $retentionDays): array
    {
        $deleted = [];
        $targets = [
            'reservations' => "DELETE FROM reservations WHERE status <> 'active' AND closed_at < NOW() - INTERVAL %d DAY",
            'stock_log'    => "DELETE FROM stock_log WHERE created_at < NOW() - INTERVAL %d DAY",
            'cron_runs'    => "DELETE FROM cron_runs WHERE started_at < NOW() - INTERVAL %d DAY",
        ];
        foreach ($targets as $table => $sql) {
            $deleted[$table] = $this->pdo->exec(sprintf($sql, (int)$retentionDays[$table]));
        }
        return $deleted;
    }

    /** Retry a transaction a few times on deadlock / lock timeout. */
    private function withRetry(callable $fn, int $attempts = 3): mixed
    {
        for ($i = 1; ; $i++) {
            try {
                return $fn();
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $code = (int)($e->errorInfo[1] ?? 0);
                if ($i >= $attempts || !in_array($code, self::RETRYABLE, true)) {
                    throw $e;
                }
                ($this->log)('WARN', "DB error $code, retry $i/$attempts");
                usleep(200_000 * $i); // backoff
            }
        }
    }
}