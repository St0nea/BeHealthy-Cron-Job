<?php
$pdo    = require __DIR__ . '/db.php';
$config = require __DIR__ . '/config.php';
header('Content-Type: application/json');
session_start();

$timeout = (int)$config['cart_timeout_sec'];
$action  = $_GET['action'] ?? '';

if ($action === 'add' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id  = (int)($_POST['id'] ?? 0);
    $qty = (int)($_POST['qty'] ?? 0);

    if ($id > 0 && $qty > 0) {
        try {
            $pdo->beginTransaction();

            // Atomic stock check + decrement
            $stmt = $pdo->prepare(
                'UPDATE articles
                 SET standard_qty = standard_qty - :q1, cart_qty = cart_qty + :q2
                 WHERE id = :id AND standard_qty >= :q3'
            );
            $stmt->execute([':q1' => $qty, ':q2' => $qty, ':q3' => $qty, ':id' => $id]);

            if ($stmt->rowCount() === 0) {
                $pdo->rollBack();
                http_response_code(400);
                echo json_encode(['error' => 'Not enough stock']);
                exit;
            }

            $pdo->prepare(
                "INSERT INTO reservations (article_id, session_id, qty, expires_at)
                 VALUES (?, ?, ?, NOW() + INTERVAL $timeout SECOND)"
            )->execute([$id, session_id(), $qty]);

            $pdo->prepare("INSERT INTO stock_log (article_id, event, qty, source) VALUES (?, 'reserve', ?, 'api')")
                ->execute([$id, $qty]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            http_response_code(500);
            echo json_encode(['error' => 'Server error']);
            exit;
        }
    }
}

$articles = $pdo->query(
    "SELECT a.id, a.name, a.standard_qty, a.cart_qty,
            (SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), MIN(r.expires_at)))
               FROM reservations r
              WHERE r.article_id = a.id AND r.status = 'active') AS seconds_left
     FROM articles a ORDER BY a.id"
)->fetchAll();

echo json_encode([
    'cart_total' => array_sum(array_column($articles, 'cart_qty')),
    'articles'   => $articles,
]);