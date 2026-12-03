<?php
// ডাক্তার হিসাব — ডাক্তারভিত্তিক রোগী, কমিশন ও পেমেন্ট (ডেমোর Doctor Ledger)
require_once 'auth.php';
require_page('doctor_ledger');
require_once 'config.php';

$message = '';
$error = '';

// নতুন ডাক্তার যোগ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_doctor') {
    $name = trim($_POST['name'] ?? '');
    $specialization = trim($_POST['specialization'] ?? '');
    $fee = (float)($_POST['consultation_fee'] ?? 500);
    $room_no = trim($_POST['room_no'] ?? '');
    $days = trim($_POST['available_days'] ?? '');
    if ($name === '') {
        $error = '❌ ডাক্তারের নাম লিখতে হবে।';
    } else {
        $stmt = $pdo->prepare('INSERT INTO doctors (name, specialization, consultation_fee, room_no, available_days) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$name, $specialization, $fee, $room_no, $days]);
        $message = '✅ ডাক্তার যোগ হয়েছে — <strong>' . htmlspecialchars($name) . '</strong>';
    }
}

// ডাক্তারকে পেমেন্ট দিন
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    $doctor_id = (int)($_POST['doctor_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $pay_date = $_POST['payment_date'] ?? date('Y-m-d');
    $note = trim($_POST['note'] ?? '');
    if ($doctor_id <= 0 || $amount <= 0) {
        $error = '❌ ডাক্তার বেছে নিয়ে সঠিক টাকা লিখুন।';
    } else {
        $stmt = $pdo->prepare('INSERT INTO doctor_payments (doctor_id, amount, payment_date, note) VALUES (?, ?, ?, ?)');
        $stmt->execute([$doctor_id, $amount, $pay_date, $note]);
        $message = '✅ পেমেন্ট রেকর্ড হয়েছে — ' . number_format($amount, 0) . ' ৳';
    }
}

$doctors = $pdo->query('SELECT * FROM doctors ORDER BY name')->fetchAll();

// প্রত্যেক ডাক্তারের হিসাব: মোট রোগী (সিরিয়াল), প্রাপ্য (রোগী × ফি), পরিশোধিত, বকেয়া
$ledger = [];
foreach ($doctors as $d) {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM appointments WHERE doctor_name = ?');
    $stmt->execute([$d['name']]);
    $visits = (int)$stmt->fetchColumn();
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM doctor_payments WHERE doctor_id = ?');
    $stmt->execute([$d['id']]);
    $paid = (float)$stmt->fetchColumn();
    $expected = $visits * (float)$d['consultation_fee'];
    $ledger[] = [
        'id' => $d['id'], 'name' => $d['name'], 'specialization' => $d['specialization'],
        'fee' => (float)$d['consultation_fee'], 'room_no' => $d['room_no'], 'days' => $d['available_days'],
        'visits' => $visits, 'expected' => $expected, 'paid' => $paid, 'due' => $expected - $paid,
    ];
}

// সাম্প্রতিক সিরিয়াল (ডাক্তারভিত্তিক রোগী তালিকা)
$recent_appts = $pdo->query('SELECT a.*, p.full_name FROM appointments a LEFT JOIN patients p ON a.patient_id = p.id ORDER BY a.id DESC LIMIT 15')->fetchAll();
// সাম্প্রতিক পেমেন্ট
$recent_pays = $pdo->query('SELECT dp.*, d.name AS doctor_name FROM doctor_payments dp LEFT JOIN doctors d ON dp.doctor_id = d.id ORDER BY dp.id DESC LIMIT 10')->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ডাক্তার হিসাব — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">👨‍⚕️ ডাক্তার হিসাব</h4>
                    <small class="text-muted">ডাক্তারভিত্তিক রোগী সংখ্যা, প্রাপ্য কমিশন ও পেমেন্ট</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <!-- ডাক্তারভিত্তিক হিসাব -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">ডাক্তারভিত্তিক হিসাব</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>ডাক্তার</th><th>বিশেষজ্ঞ</th><th>ভিজিট ফি</th><th>মোট রোগী</th><th>প্রাপ্য</th><th>পরিশোধিত</th><th>বকেয়া</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ledger as $l): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($l['name']) ?></strong><br><small class="text-muted"><?= htmlspecialchars($l['room_no']) ?> <?= $l['days'] ? '• ' . htmlspecialchars($l['days']) : '' ?></small></td>
                                <td><?= htmlspecialchars($l['specialization']) ?></td>
                                <td><?= number_format($l['fee'], 0) ?> ৳</td>
                                <td><?= (int)$l['visits'] ?> জন</td>
                                <td class="fw-bold"><?= number_format($l['expected'], 0) ?> ৳</td>
                                <td><?= number_format($l['paid'], 0) ?> ৳</td>
                                <td><?= $l['due'] > 0 ? '<span class="text-danger fw-bold">' . number_format($l['due'], 0) . ' ৳</span>' : '০ ৳' ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$ledger): ?>
                            <tr><td colspan="7" class="text-center text-muted">এখনো কোনো ডাক্তার যোগ করা হয়নি।</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="row">
                <!-- নতুন ডাক্তার -->
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">➕ নতুন ডাক্তার যুক্ত করুন</h6>
                        <form method="post" action="doctor_ledger.php">
                            <input type="hidden" name="action" value="add_doctor">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">ডাক্তারের নাম *</label>
                                <input type="text" name="name" class="form-control fw-bold" required placeholder="উদাঃ ডাঃ মাহমুদুল হাসান">
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">বিশেষজ্ঞ (বিভাগ)</label>
                                    <input type="text" name="specialization" class="form-control" placeholder="উদাঃ মেডিসিন">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">ভিজিট ফি (৳)</label>
                                    <input type="number" name="consultation_fee" class="form-control" value="500">
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">রুম নং</label>
                                    <input type="text" name="room_no" class="form-control" placeholder="উদাঃ ২০১">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">কোন দিন বসেন</label>
                                    <input type="text" name="available_days" class="form-control" placeholder="উদাঃ শনি–বৃহস্পতি">
                                </div>
                            </div>
                            <button type="submit" class="btn btn-primary fw-bold">ডাক্তার যোগ করুন</button>
                        </form>
                    </div>
                </div>

                <!-- ডাক্তারকে পেমেন্ট -->
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">💰 ডাক্তারকে পেমেন্ট দিন</h6>
                        <form method="post" action="doctor_ledger.php">
                            <input type="hidden" name="action" value="pay">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">ডাক্তার *</label>
                                <select name="doctor_id" class="form-select" required>
                                    <option value="">— বেছে নিন —</option>
                                    <?php foreach ($doctors as $d): ?>
                                    <option value="<?= (int)$d['id'] ?>"><?= htmlspecialchars($d['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">টাকা (৳) *</label>
                                    <input type="number" name="amount" class="form-control fw-bold" required min="1">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label small fw-bold">তারিখ</label>
                                    <input type="date" name="payment_date" class="form-control" value="<?= date('Y-m-d') ?>">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">মন্তব্য</label>
                                <input type="text" name="note" class="form-control" placeholder="উদাঃ সপ্তাহের কমিশন">
                            </div>
                            <button type="submit" class="btn btn-primary fw-bold">পেমেন্ট রেকর্ড করুন</button>
                        </form>
                    </div>
                </div>
            </div>

            <!-- সাম্প্রতিক পেমেন্ট + সিরিয়াল -->
            <div class="row">
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">সাম্প্রতিক পেমেন্ট (সর্বশেষ ১০টি)</h6>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>ডাক্তার</th><th>টাকা</th><th>তারিখ</th></tr></thead>
                                <tbody>
                                    <?php foreach ($recent_pays as $rp): ?>
                                    <tr><td><?= htmlspecialchars($rp['doctor_name']) ?></td><td class="fw-bold"><?= number_format($rp['amount'], 0) ?> ৳</td><td><?= htmlspecialchars($rp['payment_date']) ?></td></tr>
                                    <?php endforeach; ?>
                                    <?php if (!$recent_pays): ?>
                                    <tr><td colspan="3" class="text-center text-muted">এখনো কোনো পেমেন্ট হয়নি।</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6 mb-4">
                    <div class="card stat-card p-4">
                        <h6 class="fw-bold mb-3">ডাক্তারভিত্তিক সাম্প্রতিক রোগী (সর্বশেষ ১৫টি)</h6>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>সিরিয়াল</th><th>রোগী</th><th>ডাক্তার</th><th>তারিখ</th></tr></thead>
                                <tbody>
                                    <?php foreach ($recent_appts as $ra): ?>
                                    <tr><td><span class="badge bg-primary"><?= (int)$ra['serial_no'] ?></span></td><td><?= htmlspecialchars($ra['full_name']) ?></td><td><?= htmlspecialchars($ra['doctor_name']) ?></td><td><?= htmlspecialchars($ra['appointment_date']) ?></td></tr>
                                    <?php endforeach; ?>
                                    <?php if (!$recent_appts): ?>
                                    <tr><td colspan="4" class="text-center text-muted">এখনো কোনো সিরিয়াল হয়নি।</td></tr>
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
