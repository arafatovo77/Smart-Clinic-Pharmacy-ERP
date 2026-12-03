<?php
// ডেটা সেভ/লোড API — index.php পেজ এটি ব্যবহার করে MySQL-এ ডেটা রাখে।
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store");
require_once 'config.php';

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$pdo) {
    respond(["status" => "error", "message" => "ডাটাবেস কানেক্ট হয়নি — config.php চেক করুন"], 500);
}

$action = $_GET['action'] ?? 'load';

if ($action === 'load') {
    $rows = $pdo->query("SELECT state_key, state_value FROM app_state")->fetchAll();
    $state = [];
    foreach ($rows as $r) $state[$r['state_key']] = $r['state_value'];
    respond(["status" => "success", "state" => $state]);
}

if ($action === 'save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 10 * 1024 * 1024) respond(["status" => "error", "message" => "ডাটা অনেক বড়"], 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) respond(["status" => "error", "message" => "Invalid JSON"], 400);

    // রিসেট প্রজন্ম (generation) যাচাই: সার্ভারে gen থাকলে শুধু সেই gen-এর সেভই চলবে।
    // পুরনো ট্যাব/ডিভাইসের বাসি সেভ (পুরনো gen বা gen ছাড়া) ফিরিয়ে দেওয়া হয়,
    // যাতে রিসেট করা ডেটা আর ফিরে না আসে।
    $storedGen = null;
    $grow = $pdo->query("SELECT state_value FROM app_state WHERE state_key = 'erp_reset_gen'")->fetch();
    if ($grow) $storedGen = (string)$grow['state_value'];
    $clientGen = isset($body['erp_reset_gen']) ? (string)$body['erp_reset_gen'] : null;
    unset($body['erp_reset_gen']);
    if ($storedGen !== null && $storedGen !== '' && ($clientGen === null || !hash_equals($storedGen, $clientGen))) {
        respond(["status" => "error", "message" => "stale", "code" => "stale_gen"], 409);
    }

    $stmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $saved = 0;
    foreach ($body as $key => $value) {
        // শুধু সফটওয়্যারের নিজের key (erp_...) সেভ হবে
        if (!is_string($key) || !preg_match('/^erp_[A-Za-z0-9_]{1,90}$/', $key)) continue;
        if (!is_string($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        if (strlen($value) > 5 * 1024 * 1024) continue; // একটা key-তে 5MB-এর বেশি নয়
        $stmt->execute([$key, $value]);
        $saved++;
    }
    respond(["status" => "success", "saved" => $saved]);
}

if ($action === 'reset') {
    // সব ডেটা মুছে ডেমো অবস্থায় ফেরত যেতে: api.php?action=reset (POST) + অ্যাডমিন PIN লাগবে
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $pin = is_array($body) ? (string)($body['pin'] ?? '') : '';
    if ($pin === '') respond(["status" => "error", "message" => "অ্যাডমিন পাসওয়ার্ড দিন"], 403);
    $stored = null;
    $row = $pdo->query("SELECT state_value FROM app_state WHERE state_key = 'erp_v16_role_passwords'")->fetch();
    if ($row) {
        $pwds = json_decode($row['state_value'], true);
        if (is_array($pwds)) $stored = (string)($pwds['admin'] ?? '');
    }
    if ($stored === '' || $stored === null) respond(["status" => "error", "message" => "অ্যাডমিন পাসওয়ার্ড সেট করা হয়নি"], 403);
    $ok = false;
    if (preg_match('/^[0-9a-f]{64}$/', $stored)) {
        $ok = hash_equals($stored, hash('sha256', $pin));
    } else {
        $ok = hash_equals($stored, $pin); // পুরনো প্লেইন PIN (মাইগ্রেশনের আগ পর্যন্ত)
    }
    if (!$ok) respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 403);
    // পাসওয়ার্ডের key টা রেখে বাকি সব ডাটা মোছা
    $pdo->exec("DELETE FROM app_state WHERE state_key <> 'erp_v16_role_passwords'");
    // নতুন প্রজন্ম: এরপর থেকে শুধু এই gen-এর সেভই চলবে; পুরনো ট্যাবের বাসি সেভ ফিরিয়ে দেওয়া হবে।
    $gen = bin2hex(random_bytes(8));
    $gstmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES ('erp_reset_gen', ?)
                            ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $gstmt->execute([$gen]);
    respond(["status" => "success", "gen" => $gen]);
}

respond(["status" => "error", "message" => "Unknown action"], 400);
