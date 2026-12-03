<?php
// ইউজার ও পাসওয়ার্ড ব্যবস্থাপনা — শুধুমাত্র অ্যাডমিন
require_once 'auth.php';
require_page('users');
require_once 'config.php';

$msg = '';
$err = '';
$role_options = ['admin', 'doctor', 'reception', 'pharmacy', 'lab'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // পাসওয়ার্ড রিসেট (ডিফল্ট পাসওয়ার্ডে ফেরত)
    if ($action === 'reset') {
        $id = (int)($_POST['user_id'] ?? 0);
        if ($id === (int)current_user()['id']) {
            $err = 'নিজের পাসওয়ার্ড এখান থেকে রিসেট করা যাবে না — উপরের 🔑 বাটন দিয়ে বদলান।';
        } else {
            $stmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $stmt->execute([password_hash('Clinic@2026#', PASSWORD_DEFAULT), $id]);
            if ($stmt->rowCount()) {
                $msg = '✅ পাসওয়ার্ড রিসেট হয়েছে — নতুন পাসওয়ার্ড: Clinic@2026#';
            } else {
                $err = '❌ ইউজার পাওয়া যায়নি।';
            }
        }
    }

    // নতুন ইউজার যোগ
    if ($action === 'add') {
        $full_name = trim($_POST['full_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $role = $_POST['role'] ?? '';
        if ($full_name === '' || $username === '') {
            $err = '❌ পুরো নাম ও ইউজারনেম — দুইটিই লিখতে হবে।';
        } elseif (!preg_match('/^[a-z0-9_]+$/', $username)) {
            $err = '❌ ইউজারনেমে শুধু ছোট হাতের ইংরেজি অক্ষর, সংখ্যা ও _ (আন্ডারস্কোর) চলবে — স্পেস বা বাংলা চলবে না।';
        } elseif (!in_array($role, $role_options, true)) {
            $err = '❌ সঠিক রোল সিলেক্ট করুন।';
        } else {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
            $stmt->execute([$username]);
            if ($stmt->fetchColumn() > 0) {
                $err = '❌ এই ইউজারনেমটি আগেই আছে — অন্য ইউজারনেম দিন।';
            } else {
                $stmt = $pdo->prepare('INSERT INTO users (username, full_name, role, password_hash) VALUES (?, ?, ?, ?)');
                $stmt->execute([$username, $full_name, $role, password_hash('Clinic@2026#', PASSWORD_DEFAULT)]);
                $msg = '✅ নতুন ইউজার তৈরি হয়েছে — ইউজারনেম: ' . $username . ', পাসওয়ার্ড: Clinic@2026# (প্রথম লগইনের পর বদলে নিতে বলুন)।';
            }
        }
    }
}

$users = $pdo->query('SELECT id, username, full_name, role, created_at FROM users ORDER BY id')->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ইউজার ও পাসওয়ার্ড — স্মার্ট ক্লিনিক ও ফার্মেসি ম্যানেজমেন্ট</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>

<div class="container-fluid">
    <div class="row">
        <!-- পিসি/ল্যাপটপ সাইডবার -->
        <div class="col-md-3 col-lg-2 sidebar p-3">
            <div class="text-center py-2 border-bottom border-secondary mb-2">
                <h5 class="text-white fw-bold mb-1">🏥 স্মার্ট ক্লিনিক ERP</h5>
                <small class="text-white-50">ক্লিনিক, ল্যাব ও ফার্মেসি</small>
            </div>
            <div class="nav flex-column">
                <div class="nav-group-label">ওভারভিউ</div>
                <?php if (can_view('index')): ?><a href="index.php" class="nav-link<?= $CURRENT_PAGE === 'index' ? ' active' : '' ?>">📊 ১. ড্যাশবোর্ড</a><?php endif; ?>
                <div class="nav-group-label">রোগী ও কেবিন</div>
                <?php if (can_view('opd_serial')): ?><a href="opd_serial.php" class="nav-link<?= $CURRENT_PAGE === 'opd_serial' ? ' active' : '' ?>">📋 ২. আউটডোর ও সিরিয়াল</a><?php endif; ?>
                <?php if (can_view('add_patient')): ?><a href="add_patient.php" class="nav-link<?= $CURRENT_PAGE === 'add_patient' ? ' active' : '' ?>">👤 ৩. নতুন রোগী ও বিলিং</a><?php endif; ?>
                <?php if (can_view('cabin_admit')): ?><a href="cabin_admit.php" class="nav-link<?= $CURRENT_PAGE === 'cabin_admit' ? ' active' : '' ?>">🛏️ ৪. কেবিন ভর্তি</a><?php endif; ?>
                <?php if (can_view('discharge')): ?><a href="discharge.php" class="nav-link<?= $CURRENT_PAGE === 'discharge' ? ' active' : '' ?>">💳 ৫. ডিসচার্জ ও বিল</a><?php endif; ?>
                <div class="nav-group-label">ডাক্তার ও ল্যাব</div>
                <?php if (can_view('doctor_ledger')): ?><a href="doctor_ledger.php" class="nav-link<?= $CURRENT_PAGE === 'doctor_ledger' ? ' active' : '' ?>">👨‍⚕️ ৬. ডাক্তার হিসাব</a><?php endif; ?>
                <?php if (can_view('prescription')): ?><a href="prescription.php" class="nav-link<?= $CURRENT_PAGE === 'prescription' ? ' active' : '' ?>">📝 ৭. ই-প্রেসক্রিপশন</a><?php endif; ?>
                <?php if (can_view('lab_reports')): ?><a href="lab.php" class="nav-link<?= $CURRENT_PAGE === 'lab_reports' ? ' active' : '' ?>">🔬 ৮. ল্যাব রিপোর্ট</a><?php endif; ?>
                <div class="nav-group-label">ফার্মেসি</div>
                <?php if (can_view('pharmacy_pos')): ?><a href="pharmacy_pos.php" class="nav-link<?= $CURRENT_PAGE === 'pharmacy_pos' ? ' active' : '' ?>">💊 ৯. ফার্মেসি পিওএস (POS)</a><?php endif; ?>
                <?php if (can_view('medicines')): ?><a href="medicines.php" class="nav-link<?= $CURRENT_PAGE === 'medicines' ? ' active' : '' ?>">📦 ১০. ঔষধ স্টক ইনভেন্টরি</a><?php endif; ?>
                <div class="nav-group-label">ম্যানেজমেন্ট</div>
                <?php if (can_view('expenses')): ?><a href="expenses.php" class="nav-link<?= $CURRENT_PAGE === 'expenses' ? ' active' : '' ?>">💸 ১১. ব্যয় ও স্টাফ বেতন</a><?php endif; ?>
                <?php if (can_view('reports')): ?><a href="reports.php" class="nav-link<?= $CURRENT_PAGE === 'reports' ? ' active' : '' ?>">📈 ১২. আয়-ব্যয় রিপোর্ট</a><?php endif; ?>
                <?php if (can_view('users')): ?><a href="users.php" class="nav-link<?= $CURRENT_PAGE === 'users' ? ' active' : '' ?>">🔐 ১৩. পাসওয়ার্ড ও রোল</a><?php endif; ?>
            </div>
            <div class="mt-3 pt-3 border-top border-secondary">
                <div class="text-white-50 small mb-2">👤 <?= htmlspecialchars(current_user()['full_name']) ?> (<?= htmlspecialchars(role_label(current_user()['role'])) ?>)</div>
                <a href="logout.php" class="nav-link">🚪 লগআউট</a>
            </div>
        </div>

        <!-- মূল কন্টেন্ট -->
        <div class="col-md-9 col-lg-10 p-3 p-md-4">
            <div class="top-header d-flex flex-wrap justify-content-between align-items-center p-3 mb-4">
                <div>
                    <h4 class="mb-0 fw-bold text-dark">👥 ইউজার ও পাসওয়ার্ড</h4>
                    <small class="text-muted">শুধুমাত্র অ্যাডমিন — ইউজার যোগ ও পাসওয়ার্ড রিসেট</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
            <?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

            <!-- ইউজার তালিকা -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">সব ইউজার</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>ইউজারনেম</th>
                                <th>পুরো নাম</th>
                                <th>রোল</th>
                                <th>তৈরির তারিখ</th>
                                <th>পাসওয়ার্ড রিসেট</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $u): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($u['username']) ?></strong></td>
                                <td><?= htmlspecialchars($u['full_name']) ?></td>
                                <td><?= htmlspecialchars(role_label($u['role'])) ?></td>
                                <td><?= htmlspecialchars($u['created_at']) ?></td>
                                <td>
                                    <?php if ((int)$u['id'] === (int)current_user()['id']): ?>
                                        <small class="text-muted">নিজের অ্যাকাউন্ট</small>
                                    <?php else: ?>
                                        <form method="post" action="users.php" onsubmit="return confirm('<?= htmlspecialchars($u['username']) ?>-এর পাসওয়ার্ড রিসেট করে ডিফল্ট পাসওয়ার্ড (Clinic@2026#) বসানো হবে। ঠিক আছে?');">
                                            <input type="hidden" name="action" value="reset">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <button type="submit" class="btn btn-outline-secondary btn-sm">🔑 রিসেট করুন</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- নতুন ইউজার যোগ -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">➕ নতুন ইউজার যোগ করুন</h6>
                <form method="post" action="users.php">
                    <input type="hidden" name="action" value="add">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">পুরো নাম *</label>
                            <input type="text" name="full_name" class="form-control" required>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">ইউজারনেম * <small class="text-muted">(ছোট হাতের ইংরেজি, সংখ্যা, _)</small></label>
                            <input type="text" name="username" class="form-control" required>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">রোল *</label>
                            <select name="role" class="form-select" required>
                                <option value="admin">অ্যাডমিন</option>
                                <option value="doctor">ডাক্তার</option>
                                <option value="reception">রিসেপশনিস্ট</option>
                                <option value="pharmacy">ফার্মেসি</option>
                                <option value="lab">ল্যাব</option>
                            </select>
                        </div>
                    </div>
                    <small class="text-muted d-block mb-2">নতুন ইউজারের পাসওয়ার্ড হবে: <strong>Clinic@2026#</strong> — প্রথম লগইনের পর বদলে নিতে বলুন।</small>
                    <button type="submit" class="btn btn-primary fw-bold">ইউজার যোগ করুন</button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- মোবাইল বটম নেভিগেশন -->
<div class="mobile-nav">
    <?php if (can_view('index')): ?><a href="index.php">📊<br>হোম</a><?php endif; ?>
    <?php if (can_view('add_patient')): ?><a href="add_patient.php">👤<br>রোগী এন্ট্রি</a><?php endif; ?>
    <?php if (can_view('pharmacy_pos')): ?><a href="pharmacy_pos.php">💊<br>ফার্মেসি</a><?php endif; ?>
    <?php if (can_view('medicines')): ?><a href="medicines.php">📦<br>স্টক</a><?php endif; ?>
    <?php if (can_view('reports')): ?><a href="reports.php">📑<br>রিপোর্ট</a><?php endif; ?>
</div>

<?php require_once 'password_modal.php'; ?>

</body>
</html>
