<?php
// ডাটাবেস কানেকশন।
// ডাটাবেসের তথ্য db_settings.php ফাইলে থাকে — সাইট প্রথমবার খুললে একটা ফর্ম আসবে,
// সেখানে তথ্য দিলেই ফাইলটা নিজে থেকে তৈরি হয়ে যাবে। (GitHub-এ পাসওয়ার্ড রাখতে হয় না)

$pdo = null;
$db_error = null;
$needs_setup = false;
$settings_file = __DIR__ . '/db_settings.php';

if (!file_exists($settings_file)) {
    $needs_setup = true;
} else {
    $host = 'localhost';
    $dbname = $username = $password = '';
    include $settings_file;
    try {
        $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        // সব ডেটা এই টেবিলে থাকে — না থাকলে নিজে থেকেই তৈরি হয়
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_state (
            state_key VARCHAR(100) NOT NULL PRIMARY KEY,
            state_value LONGTEXT NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (PDOException $e) {
        $pdo = null;
        $db_error = $e->getMessage();
    }
}
