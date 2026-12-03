<?php
// ব্যয় ও স্টাফ বেতন — দৈনিক খরচ ও মাসিক বেতন (ডেমোর Expense & Salary)
require_once 'auth.php';
require_page('expenses');
require_once 'config.php';

$message = '';
$error = '';

// ব্যয় যোগ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_expense') {
    $category = trim($_POST['category'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $description = trim($_POST['description'] ?? '');
    $expense_date = $_POST['expense_date'] ?? date('Y-m-d');
    if ($category === '' || $amount <= 0) {
        $error = '❌ ব্যয়ের খাত ও সঠিক টাকা লিখুন।';
    } else {
        $stmt = $pdo->prepare('INSERT INTO expenses (category, amount, description, expense_date) VALUES (?, ?, ?, ?)');
        $stmt->execute([$category, $amount, $description, $expense_date]);
        $message = '✅ ব্যয় রেকর্ড হয়েছে — ' . htmlspecialchars($category) . ' ' . number_format($amount, 0) . ' ৳';
    }
}

// বেতন যোগ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_salary') {
    $staff_name = trim($_POST['staff_name'] ?? '');
    $role = trim($_POST['role'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $month = $_POST['month'] ?? date('Y-m');
    if ($staff_name === '' || $amount <= 0) {
        $error = '❌ স্টাফের নাম ও সঠিক টাকা লিখুন।';
    } else {
        $stmt = $pdo->prepare('INSERT INTO salaries (staff_name, role, amount, month, status) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$staff_name, $role, $amount, $month, 'Paid']);
        $message = '✅ বেতন রেকর্ড হয়েছে — <strong>' . htmlspecialchars($staff_name) . '</strong> ' . number_format($amount, 0) . ' ৳ (' . htmlspecialchars($month) . ')';
    }
}

$month = date('Y-m');
$this_month_exp = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE DATE_FORMAT(expense_date, '%Y-%m') = '$month'")->fetchColumn();
$this_month_sal = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM salaries WHERE month = '$month'")->fetchColumn();
$this_month_total = $this_month_exp + $this_month_sal;
$today_exp = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE expense_date = CURDATE()")->fetchColumn();

$expenses = $pdo->query('SELECT * FROM expenses ORDER BY expense_date DESC, id DESC LIMIT 15')->fetchAll();
$salaries = $pdo->query('SELECT * FROM salaries ORDER BY month DESC, id DESC LIMIT 15')->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ব্যয় ও স্টাফ বেতন — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">💸 ব্যয় ও স্টাফ বেতন</h4>
                    <small class="text-muted">দৈনিক খরচ ও মাসিক বেতন</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <!-- মাসিক সারাংশ -->
            <div class="row mb-4">
                <div class="col-md-4 mb-3">
                    <div class="card stat-card p-3">
                        <div class="stat-label">এই মাসের মোট ব্যয়</div>
                        <div class="stat-value text-danger">৳<?= number_format($this_month_total, 0) ?></div>
                        <small class="text-muted">ব্যয় <?= number_format($this_month_exp, 0) ?> ৳ + বেতন <?= number_format($this_month_sal, 0) ?> ৳</small>
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <div class="card stat-card p-3">
                        <div class="stat-label">এই মাসের খরচ (ব্যয়)</div>
                        <div class="stat-value">৳<?= number_format($this_month_exp, 0) ?></div>
                        <small class="text-muted">আজ: ৳<?= number_format($today_exp, 0) ?></small>
                    </div>
                </div>
                <div class="col-md-4 mb-3">
                    <div class="card stat-card p-3">
                        <div class="stat-label">এই মাসের বেতন</div>
                        <div class="stat-value">৳<?= number_format($this_month_sal, 0) ?></div>
                        <small class="text-muted"><?= date('F Y') ?></small>
                    </div>
                </div>
            </div>

            <div class="row">
                <!-- ব্যয় যোগ -->
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">➕ ব্যয় যোগ করুন</h6>
                        <form method="post" action="expenses.php">
                            <input type="hidden" name="action" value="add_expense">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">ব্যয়ের খাত *</label>
                                <select name="category" class="form-select" required>
                                    <option value="">— বেছে নিন —</option>
                                    <option value="বিদ্যুৎ বিল">বিদ্যুৎ বিল</option>
                                    <option value="গ্যাস বিল">গ্যাস বিল</option>
                                    <option value="পানি বিল">পানি বিল</option>
                                    <option value="ভাড়া">ভাড়া</option>
                                    <option value="ইন্টারনেট/মোবাইল">ইন্টারনেট/মোবাইল</option>
                                    <option value="ঔষধ ক্রয়">ঔষধ ক্রয়</option>
                                    <option value="পরিচ্ছন্নতা">পরিচ্ছন্নতা</option>
                                    <option value="অন্যান্য">অন্যান্য</option>
                                </select>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">টাকা (৳) *</label>
                                    <input type="number" name="amount" class="form-control fw-bold" required min="1">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">তারিখ</label>
                                    <input type="date" name="expense_date" class="form-control" value="<?= date('Y-m-d') ?>">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">বিবরণ</label>
                                <input type="text" name="description" class="form-control" placeholder="উদাঃ বিদ্যুৎ বিল অক্টোবর">
                            </div>
                            <button type="submit" class="btn btn-primary fw-bold">ব্যয় রেকর্ড করুন</button>
                        </form>
                    </div>
                </div>

                <!-- বেতন যোগ -->
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">💰 স্টাফ বেতন যোগ করুন</h6>
                        <form method="post" action="expenses.php">
                            <input type="hidden" name="action" value="add_salary">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">স্টাফের নাম *</label>
                                    <input type="text" name="staff_name" class="form-control fw-bold" required placeholder="উদাঃ করিম উদ্দিন">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">পদবী</label>
                                    <input type="text" name="role" class="form-control" placeholder="উদাঃ রিসেপশনিস্ট">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">টাকা (৳) *</label>
                                    <input type="number" name="amount" class="form-control fw-bold" required min="1">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">মাস</label>
                                    <input type="month" name="month" class="form-control" value="<?= date('Y-m') ?>">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary fw-bold">বেতন রেকর্ড করুন</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- তালিকা -->
            <div class="row">
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">ব্যয়ের তালিকা (সর্বশেষ ১৫টি)</h6>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>খাত</th><th>টাকা</th><th>তারিখ</th></tr></thead>
                                <tbody>
                                    <?php foreach ($expenses as $e): ?>
                                    <tr><td><?= htmlspecialchars($e['category']) ?><br><small class="text-muted"><?= htmlspecialchars($e['description']) ?></small></td><td class="fw-bold"><?= number_format($e['amount'], 0) ?> ৳</td><td><?= htmlspecialchars($e['expense_date']) ?></td></tr>
                                    <?php endforeach; ?>
                                    <?php if (!$expenses): ?>
                                    <tr><td colspan="3" class="text-center text-muted">এখনো কোনো ব্যয় রেকর্ড হয়নি।</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">বেতনের তালিকা (সর্বশেষ ১৫টি)</h6>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>স্টাফ</th><th>মাস</th><th>টাকা</th></tr></thead>
                                <tbody>
                                    <?php foreach ($salaries as $s): ?>
                                    <tr><td><?= htmlspecialchars($s['staff_name']) ?><br><small class="text-muted"><?= htmlspecialchars($s['role']) ?></small></td><td><?= htmlspecialchars($s['month']) ?></td><td class="fw-bold"><?= number_format($s['amount'], 0) ?> ৳</td></tr>
                                    <?php endforeach; ?>
                                    <?php if (!$salaries): ?>
                                    <tr><td colspan="3" class="text-center text-muted">এখনো কোনো বেতন রেকর্ড হয়নি।</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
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
