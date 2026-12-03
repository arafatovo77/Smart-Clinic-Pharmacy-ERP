<?php
// নিজের পাসওয়ার্ড বদলানো (🔑 বাটনের মডাল থেকে fetch POST আসে)
// জবাব সবসময় JSON: { ok: true/false, msg: '...' }
require_once 'auth.php';
require_once 'config.php';
header('Content-Type: application/json; charset=utf-8');

function pw_json($ok, $msg) {
    echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
if (!$user) pw_json(false, '❌ লগইন করা নেই। আবার লগইন করুন।');

$current = $_POST['current'] ?? '';
$new = $_POST['new_password'] ?? '';
$confirm = $_POST['confirm'] ?? '';

if ($current === '' || $new === '' || $confirm === '') {
    pw_json(false, '❌ তিনটি ঘরই পূরণ করুন।');
}
if ($new !== $confirm) {
    pw_json(false, '❌ নতুন পাসওয়ার্ড দুইবার এক হয়নি।');
}
if (strlen($new) < 4) {
    pw_json(false, '❌ নতুন পাসওয়ার্ড কমপক্ষে ৪ অক্ষরের হতে হবে।');
}

$stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
$stmt->execute([$user['id']]);
$row = $stmt->fetch();
if (!$row || !password_verify($current, $row['password_hash'])) {
    pw_json(false, '❌ বর্তমান পাসওয়ার্ড ভুল।');
}

$stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
$stmt->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
pw_json(true, '✅ পাসওয়ার্ড বদলে গেছে।');
