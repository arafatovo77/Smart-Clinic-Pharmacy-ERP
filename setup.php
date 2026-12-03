<?php
// প্রথমবার সেটআপ: ডাটাবেসের তথ্য নিয়ে db_settings.php তৈরি করে।
// db_settings.php একবার তৈরি হয়ে গেলে এই পেজ আর কাজ করে না (নিরাপত্তার জন্য)।
$settings_file = __DIR__ . '/db_settings.php';
if (file_exists($settings_file)) { header('Location: index.php'); exit; }

$msg = '';
$v = ['host' => 'localhost', 'dbname' => '', 'username' => '', 'password' => ''];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($v as $k => $_) $v[$k] = trim($_POST[$k] ?? '');
    try {
        new PDO("mysql:host={$v['host']};dbname={$v['dbname']};charset=utf8mb4", $v['username'], $v['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $php = "<?php\n// ডাটাবেসের তথ্য (সেটআপ ফর্ম থেকে তৈরি) — এই ফাইল GitHub-এ যাবে না\n"
             . '$host = ' . var_export($v['host'], true) . ";\n"
             . '$dbname = ' . var_export($v['dbname'], true) . ";\n"
             . '$username = ' . var_export($v['username'], true) . ";\n"
             . '$password = ' . var_export($v['password'], true) . ";\n";
        if (file_put_contents($settings_file, $php) === false) {
            $msg = 'ফাইল লিখতে পারেনি — ফোল্ডারের permission চেক করুন।';
        } else {
            header('Location: index.php'); exit;
        }
    } catch (PDOException $e) {
        $msg = 'ডাটাবেস কানেক্ট হয়নি — নাম/ইউজার/পাসওয়ার্ড আবার চেক করুন। (' . $e->getMessage() . ')';
    }
}
$h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>প্রথমবার সেটআপ — স্মার্ট ক্লিনিক ERP</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&display=swap" rel="stylesheet">
<style>body{background:#f4f7fb;font-family:'Hind Siliguri',sans-serif}.card{border-radius:16px;border:1px solid #e2e8f0}</style>
</head>
<body>
<div class="container py-5" style="max-width:520px">
  <div class="card p-4 shadow-sm">
    <h4 class="fw-bold mb-1">🏥 স্মার্ট ক্লিনিক ERP — প্রথমবার সেটআপ</h4>
    <p class="text-muted small mb-3">Hostinger hPanel → <b>Databases → MySQL Databases</b> থেকে যে ডাটাবেস বানিয়েছেন, তার তথ্য দিন। শুধু একবারই লাগবে।</p>
    <?php if ($msg): ?><div class="alert alert-danger small"><?= $h($msg) ?></div><?php endif; ?>
    <form method="post">
      <label class="small fw-bold">ডাটাবেসের নাম</label>
      <input name="dbname" class="form-control mb-2" placeholder="u123456789_clinic" value="<?= $h($v['dbname']) ?>" required>
      <label class="small fw-bold">ডাটাবেস ইউজারনেম</label>
      <input name="username" class="form-control mb-2" placeholder="u123456789_clinic" value="<?= $h($v['username']) ?>" required>
      <label class="small fw-bold">ডাটাবেস পাসওয়ার্ড</label>
      <input name="password" type="password" class="form-control mb-2" value="<?= $h($v['password']) ?>">
      <label class="small fw-bold">হোস্ট</label>
      <input name="host" class="form-control mb-3" value="<?= $h($v['host']) ?>">
      <button class="btn btn-primary w-100 fw-bold">সেভ করে সফটওয়্যার চালু করুন</button>
    </form>
  </div>
</div>
</body>
</html>
