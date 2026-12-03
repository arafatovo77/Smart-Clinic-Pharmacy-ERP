<?php
// ই-প্রেসক্রিপশন — ডিজিটাল প্রেসক্রিপশন লিখুন ও প্রিন্ট করুন (ডেমোর E-Prescription)
require_once 'auth.php';
require_page('prescription');
require_once 'config.php';

$message = '';
$error = '';
$view_rx = null;

$patients = $pdo->query('SELECT id, full_name, phone, age FROM patients ORDER BY id DESC LIMIT 200')->fetchAll();
$doctors = $pdo->query('SELECT id, name, specialization FROM doctors ORDER BY name')->fetchAll();
$medicines = $pdo->query('SELECT name FROM medicines ORDER BY name')->fetchAll();

// নতুন প্রেসক্রিপশন সংরক্ষণ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $doctor_name = trim($_POST['doctor_name'] ?? '');
    $advice = trim($_POST['advice'] ?? '');
    $tests = trim($_POST['tests'] ?? '');
    if ($patient_id <= 0 || $doctor_name === '') {
        $error = '❌ রোগী ও ডাক্তার — দুইটিই বেছে নিতে হবে।';
    } else {
        $memo = 'RX-' . date('Ymd') . '-' . rand(100, 999);
        $stmt = $pdo->prepare('INSERT INTO prescriptions (memo_no, patient_id, doctor_name, advice, tests) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$memo, $patient_id, $doctor_name, $advice, $tests]);
        $rx_id = $pdo->lastInsertId();
        $added = 0;
        for ($i = 1; $i <= 5; $i++) {
            $med = trim($_POST['med_name_' . $i] ?? '');
            if ($med === '') continue;
            $dosage = trim($_POST['med_dosage_' . $i] ?? '');
            $days = trim($_POST['med_days_' . $i] ?? '');
            $stmt = $pdo->prepare('INSERT INTO prescription_items (prescription_id, medicine_name, dosage, days) VALUES (?, ?, ?, ?)');
            $stmt->execute([$rx_id, $med, $dosage, $days]);
            $added++;
        }
        $message = '✅ প্রেসক্রিপশন সংরক্ষণ হয়েছে — মেমো: <strong>' . $memo . '</strong> | ওষুধ: ' . $added . 'টি';
        $_GET['view'] = $rx_id;
    }
}

// প্রেসক্রিপশন দেখুন (প্রিন্টসহ)
if (isset($_GET['view'])) {
    $stmt = $pdo->prepare('SELECT r.*, p.full_name, p.phone, p.age, p.gender FROM prescriptions r LEFT JOIN patients p ON r.patient_id = p.id WHERE r.id = ?');
    $stmt->execute([(int)$_GET['view']]);
    $view_rx = $stmt->fetch();
    if ($view_rx) {
        $stmt = $pdo->prepare('SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id');
        $stmt->execute([(int)$view_rx['id']]);
        $view_rx['items'] = $stmt->fetchAll();
    }
}

// সাম্প্রতিক প্রেসক্রিপশন
$recent = $pdo->query('SELECT r.*, p.full_name FROM prescriptions r LEFT JOIN patients p ON r.patient_id = p.id ORDER BY r.id DESC LIMIT 15')->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ই-প্রেসক্রিপশন — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">📝 ডিজিটাল ই-প্রেসক্রিপশন</h4>
                    <small class="text-muted">প্রেসক্রিপশন লিখুন, সংরক্ষণ করুন ও প্রিন্ট করুন</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <?php if ($view_rx): ?>
            <!-- প্রেসক্রিপশন প্রিন্ট ভিউ -->
            <div class="card stat-card p-4 mb-4">
                <div class="d-flex justify-content-between border-bottom pb-2 mb-3">
                    <div>
                        <h5 class="fw-bold mb-0">🏥 স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</h5>
                        <small class="text-muted">মেমো: <?= htmlspecialchars($view_rx['memo_no']) ?> | তারিখ: <?= htmlspecialchars(date('d/m/Y', strtotime($view_rx['created_at']))) ?></small>
                    </div>
                    <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">🖨️ প্রিন্ট প্রেসক্রিপশন</button>
                </div>
                <p class="mb-1"><strong>রোগী:</strong> <?= htmlspecialchars($view_rx['full_name']) ?> (<?= (int)$view_rx['age'] ?> বছর, <?= htmlspecialchars($view_rx['gender']) ?>) | মোবাইল: <?= htmlspecialchars($view_rx['phone']) ?></p>
                <p class="mb-3"><strong>ডাক্তার:</strong> <?= htmlspecialchars($view_rx['doctor_name']) ?></p>
                <h6 class="fw-bold">💊 ওষুধ</h6>
                <table class="table table-sm table-bordered mb-3">
                    <thead><tr><th>#</th><th>ওষুধ</th><th>মাত্রা</th><th>দিন</th></tr></thead>
                    <tbody>
                        <?php $n = 1; foreach ($view_rx['items'] as $it): ?>
                        <tr><td><?= $n++ ?></td><td><?= htmlspecialchars($it['medicine_name']) ?></td><td><?= htmlspecialchars($it['dosage']) ?></td><td><?= htmlspecialchars($it['days']) ?></td></tr>
                        <?php endforeach; ?>
                        <?php if (empty($view_rx['items'])): ?>
                        <tr><td colspan="4" class="text-muted">কোনো ওষুধ লেখা হয়নি।</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php if ($view_rx['tests']): ?><p><strong>পরামর্শকৃত টেস্ট:</strong> <?= htmlspecialchars($view_rx['tests']) ?></p><?php endif; ?>
                <?php if ($view_rx['advice']): ?><p><strong>পরামর্শ:</strong> <?= htmlspecialchars($view_rx['advice']) ?></p><?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- প্রেসক্রিপশন এন্ট্রি -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">প্রেসক্রিপশন এন্ট্রি</h6>
                <form method="post" action="prescription.php">
                    <input type="hidden" name="action" value="save">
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
                            <label class="form-label small fw-bold">ডাক্তার *</label>
                            <?php if ($doctors): ?>
                            <select name="doctor_name" class="form-select" required>
                                <option value="">— ডাক্তার বেছে নিন —</option>
                                <?php foreach ($doctors as $d): ?>
                                <option value="<?= htmlspecialchars($d['name']) ?>"><?= htmlspecialchars($d['name']) ?><?= $d['specialization'] ? ' (' . htmlspecialchars($d['specialization']) . ')' : '' ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php else: ?>
                            <input type="text" name="doctor_name" class="form-control" required placeholder="ডাক্তারের নাম লিখুন">
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">💊 ওষুধ যোগ করুন (সর্বোচ্চ ৫টি)</label>
                        <datalist id="med-list">
                            <?php foreach ($medicines as $m): ?>
                            <option value="<?= htmlspecialchars($m['name']) ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                        <div class="row mb-2">
                            <div class="col-6"><input type="text" name="med_name_<?= $i ?>" list="med-list" class="form-control form-control-sm" placeholder="ওষুধের নাম"></div>
                            <div class="col-3"><input type="text" name="med_dosage_<?= $i ?>" class="form-control form-control-sm" placeholder="মাত্রা (যেমন: ১+০+১)"></div>
                            <div class="col-3"><input type="text" name="med_days_<?= $i ?>" class="form-control form-control-sm" placeholder="দিন (যেমন: ৭ দিন)"></div>
                        </div>
                        <?php endfor; ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">পরামর্শকৃত টেস্ট (Investigations)</label>
                        <input type="text" name="tests" class="form-control form-control-sm fw-semibold" placeholder="উদাঃ CBC with ESR, RBS, Urine R/E">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">পরামর্শ / উপদেশ</label>
                        <textarea name="advice" class="form-control" rows="2" placeholder="উদাঃ পর্যাপ্ত পানি পান করুন, ৭ দিন পর আবার আসবেন"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold">✓ প্রেসক্রিপশন সংরক্ষণ করুন</button>
                </form>
            </div>

            <!-- সাম্প্রতিক প্রেসক্রিপশন -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">সাম্প্রতিক প্রেসক্রিপশন (সর্বশেষ ১৫টি)</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>মেমো নং</th><th>রোগী</th><th>ডাক্তার</th><th>তারিখ</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent as $r): ?>
                            <tr>
                                <td><small><?= htmlspecialchars($r['memo_no']) ?></small></td>
                                <td><strong><?= htmlspecialchars($r['full_name']) ?></strong></td>
                                <td><?= htmlspecialchars($r['doctor_name']) ?></td>
                                <td><?= htmlspecialchars(date('d/m/Y', strtotime($r['created_at']))) ?></td>
                                <td><a href="prescription.php?view=<?= (int)$r['id'] ?>" class="btn btn-outline-secondary btn-sm">দেখুন / প্রিন্ট</a></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$recent): ?>
                            <tr><td colspan="5" class="text-center text-muted">এখনো কোনো প্রেসক্রিপশন লেখা হয়নি।</td></tr>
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
