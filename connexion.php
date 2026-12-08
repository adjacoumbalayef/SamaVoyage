<?php

// Fuseau horaire du Sénégal
date_default_timezone_set('Africa/Dakar');

// Informations de connexion à MySQL
$host = 'localhost';
$base = 'samavoyage1';
$user = 'root';
$password = '';

try {
    $pdo = new PDO(
        "mysql:host=$host;dbname=$base;charset=utf8mb4",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    error_log($e->getMessage());

    exit(
        "Connexion impossible. Vérifie que MySQL est démarré "
        . "et que la base samavoyage existe."
    );
}