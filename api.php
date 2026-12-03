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
    respond(["status" => "error", "message" => "ডাটাবেস কানেক্ট হয়নি — config.php চেক করুন", "detail" => $db_error], 500);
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
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) respond(["status" => "error", "message" => "Invalid JSON"], 400);

    $stmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $saved = 0;
    foreach ($body as $key => $value) {
        // শুধু সফটওয়্যারের নিজের key (erp_...) সেভ হবে
        if (!is_string($key) || !preg_match('/^erp_[A-Za-z0-9_]{1,90}$/', $key)) continue;
        if (!is_string($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        $stmt->execute([$key, $value]);
        $saved++;
    }
    respond(["status" => "success", "saved" => $saved]);
}

if ($action === 'reset') {
    // সব ডেটা মুছে ডেমো অবস্থায় ফেরত যেতে: api.php?action=reset (POST)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $pdo->exec("DELETE FROM app_state");
    respond(["status" => "success"]);
}

respond(["status" => "error", "message" => "Unknown action"], 400);
