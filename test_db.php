<?php
try {
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=farmer_to_fridge', 'root', '');
    echo "Database connection successful\n";
    echo "MySQL version: " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n";
} catch (Exception $e) {
    echo "Database connection failed: " . $e->getMessage() . "\n";
}
?>