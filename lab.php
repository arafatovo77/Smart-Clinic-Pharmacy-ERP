<?php
// ল্যাব রিপোর্ট — এক মেমোতে একটি টেস্ট (ডেমোর Lab Reports, ২৯ নভেম্বরের সিঙ্গেল-মেমো নিয়ম)
require_once 'auth.php';
require_page('lab_reports');
require_once 'config.php';

$message = '';
$error = '';

// ল্যাব টেস্ট তালিকা (নাম => স্ট্যান্ডার্ড প্রাইস)
$lab_tests = [
    'CBC with ESR' => 400,
    'RBS (Blood Sugar)' => 150,
    'Urine R/E' => 200,
    'S. Creatinine' => 300,
    'X-Ray Chest P/A' => 500,
    'ECG 12 Channel' => 300,
    'USG Whole Abdomen' => 800,
    'Lipid Profile (Fasting)' => 700,
    'TSH' => 600,
    'Dengue NS1' => 800,
    'Widal Test' => 400,
];

$patients = $pdo->query('SELECT id, full_name, phone, age FROM patients ORDER BY id DESC LIMIT 200')->fetchAll();

// নতুন ল্যাব রিপোর্ট (এক মেমোতে একটি টেস্ট)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $test = trim($_POST['test'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $status = $_POST['status'] ?? 'Pending';
    $result = trim($_POST['result'] ?? '');
    $test_date = $_POST['test_date'] ?? date('Y-m-d');
    if ($patient_id <= 0 || $test === '') {
        $error = '❌ রোগী ও টেস্ট — দুইটিই বেছে নিতে হবে।';
    } else {
        $memo = 'LAB-M-' . rand(1000, 9999);
        $stmt = $pdo->prepare('INSERT INTO lab_reports (memo_no, patient_id, test_name, amount, status, result, test_date) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$memo, $patient_id, $test, $amount, $status, $result, $test_date]);
        $message = '✅ ল্যাব রিপোর্ট তৈরি হয়েছে — মেমো: <strong>' . $memo . '</strong> | টেস্ট: ' . htmlspecialchars($test) . ' (' . number_format($amount, 0) . ' ৳)';
    }
}

// রিপোর্ট কমপ্লিট করুন
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'complete') {
    $id = (int)($_POST['report_id'] ?? 0);
    $result = trim($_POST['result'] ?? '');
    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE lab_reports SET status = 'Complete', result = ? WHERE id = ?");
        $stmt->execute([$result, $id]);
        $message = '✅ রিপোর্ট সম্পন্ন হয়েছে।';
    }
}

$reports = $pdo->query('SELECT l.*, p.full_name, p.phone FROM lab_reports l LEFT JOIN patients p ON l.patient_id = p.id ORDER BY l.id DESC LIMIT 20')->fetchAll();
$today_total = $pdo->query("SELECT COALESCE(SUM(amount), 0) FROM lab_reports WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$pending_count = $pdo->query("SELECT COUNT(*) FROM lab_reports WHERE status = 'Pending'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ল্যাব রিপোর্ট — স্মার্ট ক্লিনিক</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
    <script>
    function updatePrice() {
        const sel = document.getElementById('lab-test');
        const amt = document.getElementById('lab-amount');
        const customWrap = document.getElementById('custom-test-wrap');
        const customInput = document.getElementById('custom-test');
        if (sel.value === 'custom') {
            customWrap.style.display = 'block';
            customInput.required = true;
            if (amt.value === '') amt.value = 0;
        } else if (sel.value) {
            customWrap.style.display = 'none';
            customInput.required = false;
            amt.value = sel.options[sel.selectedIndex].dataset.price;
        }
    }
    function setTestName() {
        const sel = document.getElementById('lab-test');
        const customInput = document.getElementById('custom-test');
        const hidden = document.getElementById('lab-test-name');
        if (sel.value === 'custom') {
            hidden.value = customInput.value;
        } else {
            hidden.value = sel.value;
        }
    }
    </script>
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
                    <h4 class="mb-0 fw-bold text-dark">🔬 ল্যাব রিপোর্ট</h4>
                    <small class="text-muted">এক মেমোতে একটি টেস্ট — ল্যাব টেস্ট ও রিপোর্ট</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <div class="row">
                <div class="col-md-4 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">আজকের ল্যাব হিসাব</h6>
                        <div class="h4 fw-bold mb-1">৳<?= number_format($today_total, 0) ?></div>
                        <small class="text-muted">আজকের ল্যাব টেস্ট আয়</small>
                        <hr>
                        <div class="h4 fw-bold mb-1"><?= (int)$pending_count ?></div>
                        <small class="text-muted">রিপোর্ট অপেক্ষমান (Pending)</small>
                    </div>
                </div>
                <div class="col-md-8 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">🧪 নতুন ল্যাব রিপোর্ট তৈরি করুন</h6>
                        <form method="post" action="lab.php" onsubmit="setTestName()">
                            <input type="hidden" name="action" value="add">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">রোগী *</label>
                                    <select name="patient_id" class="form-select" required>
                                        <option value="">— রোগী বেছে নিন —</option>
                                        <?php foreach ($patients as $p): ?>
                                        <option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['full_name']) ?> — <?= htmlspecialchars($p['phone']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">তারিখ</label>
                                    <input type="date" name="test_date" class="form-control" value="<?= date('Y-m-d') ?>">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">টেস্ট *</label>
                                    <select id="lab-test" class="form-select" onchange="updatePrice()" required>
                                        <option value="">— টেস্ট বেছে নিন —</option>
                                        <?php foreach ($lab_tests as $t => $p): ?>
                                        <option value="<?= htmlspecialchars($t) ?>" data-price="<?= (int)$p ?>"><?= htmlspecialchars($t) ?> — ৳<?= (int)$p ?></option>
                                        <?php endforeach; ?>
                                        <option value="custom">অন্য টেস্ট (কাস্টম)</option>
                                    </select>
                                    <div id="custom-test-wrap" style="display:none;" class="mt-2">
                                        <input type="text" id="custom-test" class="form-control" placeholder="কাস্টম টেস্টের নাম লিখুন">
                                    </div>
                                    <input type="hidden" name="test" id="lab-test-name" value="">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">টাকা (৳)</label>
                                    <input type="number" name="amount" id="lab-amount" class="form-control fw-bold" value="0" min="0">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">স্ট্যাটাস</label>
                                    <select name="status" class="form-select">
                                        <option value="Pending">⏳ Pending (অপেক্ষমান)</option>
                                        <option value="Complete">✅ Complete (সম্পন্ন)</option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">রিপোর্ট ফলাফল (যদি থাকে)</label>
                                    <input type="text" name="result" class="form-control" placeholder="উদাঃ ফলাফল লিখুন">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary fw-bold">রিপোর্ট তৈরি করুন</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- ল্যাব রিপোর্ট তালিকা -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">ল্যাব রিপোর্ট তালিকা (সর্বশেষ ২০টি)</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>মেমো নং</th><th>রোগী</th><th>টেস্ট</th><th>টাকা</th><th>স্ট্যাটাস</th><th>ফলাফল</th><th>তারিখ</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reports as $r): ?>
                            <tr>
                                <td><small><?= htmlspecialchars($r['memo_no']) ?></small></td>
                                <td><strong><?= htmlspecialchars($r['full_name']) ?></strong></td>
                                <td><?= htmlspecialchars($r['test_name']) ?></td>
                                <td><?= number_format($r['amount'], 0) ?> ৳</td>
                                <td><?= $r['status'] === 'Complete' ? '<span class="badge bg-success">✅ সম্পন্ন</span>' : '<span class="badge bg-warning text-dark">⏳ অপেক্ষমান</span>' ?></td>
                                <td><small><?= htmlspecialchars($r['result'] ?? '') ?></small></td>
                                <td><?= htmlspecialchars($r['test_date']) ?></td>
                                <td>
                                    <?php if ($r['status'] === 'Pending'): ?>
                                    <form method="post" action="lab.php" style="display:inline;">
                                        <input type="hidden" name="action" value="complete">
                                        <input type="hidden" name="report_id" value="<?= (int)$r['id'] ?>">
                                        <input type="text" name="result" placeholder="ফলাফল" class="form-control form-control-sm d-inline-block" style="width: 120px;">
                                        <button type="submit" class="btn btn-success btn-sm">✓ সম্পন্ন</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$reports): ?>
                            <tr><td colspan="8" class="text-center text-muted">এখনো কোনো ল্যাব রিপোর্ট হয়নি।</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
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
