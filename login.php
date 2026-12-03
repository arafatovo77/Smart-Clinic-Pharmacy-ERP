<?php
// লগইন পেজ (স্কিল ম্যাট্রিক্সের মতো — ইউজারনেম + পাসওয়ার্ড, নামে ক্লিক করলে ইউজারনেম বসে)
require_once 'auth.php';
if (current_user()) {
    header('Location: index.php');
    exit;
}
require_once 'config.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $stmt = $pdo->prepare('SELECT id, username, full_name, role, password_hash FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $u = $stmt->fetch();
    if ($u && password_verify($password, $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role']];
        header('Location: index.php');
        exit;
    }
    $error = 'ভুল ইউজারনেম বা পাসওয়ার্ড। আবার চেষ্টা করুন।';
}

// অ্যাকাউন্ট তালিকা (ডাটাবেস থেকে, না পেলে ৫টি সিড অ্যাকাউন্ট)
try {
    $accounts = $pdo->query('SELECT username, full_name, role FROM users ORDER BY id')->fetchAll();
} catch (Exception $e) {
    $accounts = [];
}
if (!$accounts) {
    $accounts = [
        ['username' => 'admin', 'full_name' => 'অ্যাডমিন', 'role' => 'admin'],
        ['username' => 'doctor', 'full_name' => 'ডাক্তার', 'role' => 'doctor'],
        ['username' => 'reception', 'full_name' => 'রিসেপশনিস্ট', 'role' => 'reception'],
        ['username' => 'pharmacy', 'full_name' => 'ফার্মেসি', 'role' => 'pharmacy'],
        ['username' => 'lab', 'full_name' => 'ল্যাব', 'role' => 'lab'],
    ];
}
$role_icons = ['admin' => '👑', 'doctor' => '👨‍⚕️', 'reception' => '👤', 'pharmacy' => '💊', 'lab' => '🔬'];
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>লগইন — স্মার্ট ক্লিনিক ও ফার্মেসি ম্যানেজমেন্ট</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
    <style>
        .login-wrap { max-width: 440px; margin: 8vh auto 0; }
        .account-btn { text-align: left; }
    </style>
</head>
<body>
<div class="container login-wrap p-3">
    <div class="text-center mb-4">
        <h4 class="fw-bold">🏥 স্মার্ট ক্লিনিক ERP</h4>
        <small class="text-muted">ক্লিনিক, ল্যাব ও ফার্মেসি ম্যানেজমেন্ট</small>
    </div>

    <div class="card stat-card p-4">
        <h5 class="fw-bold mb-3">🔐 লগইন করুন</h5>
        <?php if ($error): ?>
            <div class="alert alert-danger py-2">❌ <?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <form method="post" action="login.php">
            <div class="mb-3">
                <label class="form-label small fw-bold">ইউজারনেম</label>
                <input type="text" name="username" id="login-username" class="form-control fw-bold" required autofocus>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">পাসওয়ার্ড</label>
                <input type="password" name="password" id="login-password" class="form-control" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">লগইন</button>
        </form>
    </div>

    <div class="card stat-card p-3 mt-3">
        <small class="fw-bold text-muted d-block mb-2">নিচের নামে ক্লিক করলে ইউজারনেম বসে যাবে:</small>
        <?php foreach ($accounts as $a): ?>
            <button type="button" class="btn btn-outline-secondary btn-sm w-100 mb-2 account-btn"
                onclick="document.getElementById('login-username').value='<?= htmlspecialchars($a['username']) ?>';document.getElementById('login-password').focus();">
                <?= $role_icons[$a['role']] ?? '👤' ?> <?= htmlspecialchars($a['full_name']) ?>
                <span class="text-muted">(<?= htmlspecialchars($a['username']) ?>)</span>
            </button>
        <?php endforeach; ?>
    </div>
</div>
</body>
</html>
