<?php
$pdo = new PDO(
    'mysql:host=localhost;dbname=shop_proto;charset=utf8mb4',
    'root',   // change for your setup
    '',       // XAMPP default is an empty password
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
     PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);