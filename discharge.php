<?php
// ডিসচার্জ ও বিল — ফাইনাল বিল ও কেবিন ডিসচার্জ (ডেমোর Discharge & Bill)
require_once 'auth.php';
require_page('discharge');
require_once 'config.php';

$message = '';
$error = '';
$admission = null;

// ডিসচার্জ সম্পন্ন করুন
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'discharge') {
    $admission_id = (int)($_POST['admission_id'] ?? 0);
    $days = max(1, (int)($_POST['days'] ?? 1));
    $medicine_due = (float)($_POST['medicine_due'] ?? 0);
    $lab_due = (float)($_POST['lab_due'] ?? 0);
    $discount = (float)($_POST['discount'] ?? 0);
    $paid_now = (float)($_POST['paid_now'] ?? 0);
    $payment_method = $_POST['payment_method'] ?? 'Cash';

    $stmt = $pdo->prepare("SELECT a.*, p.full_name FROM admissions a LEFT JOIN patients p ON a.patient_id = p.id WHERE a.id = ? AND a.status = 'ভর্তি'");
    $stmt->execute([$admission_id]);
    $adm = $stmt->fetch();
    if (!$adm) {
        $error = '❌ এই ভর্তিটি পাওয়া যায়নি বা আগেই ডিসচার্জ হয়েছে।';
    } else {
        $rent_total = $days * (float)$adm['rent_per_day'];
        $ot_charge = (float)$adm['ot_charge'];
        $total = $rent_total + $ot_charge + $medicine_due + $lab_due - $discount;
        if ($total < 0) $total = 0;
        $advance = (float)$adm['advance_amount'];
        $paid_total = $advance + $paid_now;
        $due = $total - $paid_total;
        if ($due < 0) $due = 0;
        $payment_status = $due <= 0 ? 'Paid' : ($paid_total > 0 ? 'Partial' : 'Due');

        $stmt = $pdo->prepare('INSERT INTO discharges (admission_id, patient_id, days, cabin_rent_total, ot_charge, medicine_due, lab_due, discount, total_amount, paid_amount, due_amount, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$admission_id, $adm['patient_id'], $days, $rent_total, $ot_charge, $medicine_due, $lab_due, $discount, $total, $paid_total, $due, $payment_method]);

        $pdo->prepare("UPDATE admissions SET status = 'ডিসচার্জ', discharged_at = NOW() WHERE id = ?")->execute([$admission_id]);
        $pdo->prepare("UPDATE cabins SET status = 'খালি' WHERE id = ?")->execute([$adm['cabin_id']]);

        $invoice = 'DIS-' . date('Ymd') . '-' . rand(100, 999);
        $stmt = $pdo->prepare('INSERT INTO billings (invoice_no, patient_id, doctor_fee, test_fee, discount, total_amount, paid_amount, due_amount, payment_method, payment_status) VALUES (?, ?, 0, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$invoice, $adm['patient_id'], $lab_due, $discount, $total, $paid_total, $due, $payment_method, $payment_status]);

        $message = '✅ ডিসচার্জ সম্পন্ন — <strong>' . htmlspecialchars($adm['full_name']) . '</strong> | মোট বিল: <strong>' . number_format($total, 0) . ' ৳</strong> | পরিশোধিত: ' . number_format($paid_total, 0) . ' ৳ | বকেয়া: ' . number_format($due, 0) . ' ৳ | ইনভয়েস: ' . $invoice;
    }
}

// ডিসচার্জ করার ভর্তি (GET id)
if (isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT a.*, p.full_name, p.phone, p.age, c.cabin_no, c.type AS cabin_type FROM admissions a LEFT JOIN patients p ON a.patient_id = p.id LEFT JOIN cabins c ON a.cabin_id = c.id WHERE a.id = ? AND a.status = 'ভর্তি'");
    $stmt->execute([(int)$_GET['id']]);
    $admission = $stmt->fetch();
    if (!$admission) $error = '❌ এই ভর্তিটি পাওয়া যায়নি বা আগেই ডিসচার্জ হয়েছে।';
}

// এখনো ভর্তি রোগীর তালিকা
$admitted = $pdo->query("SELECT a.*, p.full_name, p.phone, c.cabin_no FROM admissions a LEFT JOIN patients p ON a.patient_id = p.id LEFT JOIN cabins c ON a.cabin_id = c.id WHERE a.status = 'ভর্তি' ORDER BY a.id DESC")->fetchAll();
// সাম্প্রতিক ডিসচার্জ
$recent = $pdo->query('SELECT d.*, p.full_name FROM discharges d LEFT JOIN patients p ON d.patient_id = p.id ORDER BY d.id DESC LIMIT 15')->fetchAll();

// ভর্তির দিন সংখ্যা (আজ পর্যন্ত)
$days_default = 1;
if ($admission) {
    $d1 = new DateTime(date('Y-m-d', strtotime($admission['admission_date'])));
    $d2 = new DateTime(date('Y-m-d'));
    $days_default = max(1, $d1->diff($d2)->days + 1);
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>ডিসচার্জ ও বিল — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">💳 ডিসচার্জ ও বিল</h4>
                    <small class="text-muted">ফাইনাল বিল হিসাব করে কেবিন খালি করুন</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <?php if ($admission): ?>
            <!-- ফাইনাল বিল ফরম -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">💳 ফাইনাল বিল ও কেবিন ডিসচার্জ — <?= htmlspecialchars($admission['full_name']) ?> (<?= htmlspecialchars($admission['cabin_no']) ?>, <?= htmlspecialchars($admission['cabin_type']) ?>)</h6>
                <div class="mb-3">
                    <span class="badge bg-secondary">ভর্তি: <?= htmlspecialchars(date('d/m/Y', strtotime($admission['admission_date']))) ?></span>
                    <span class="badge bg-secondary">ডাক্তার: <?= htmlspecialchars($admission['doctor_name']) ?></span>
                    <?php if ($admission['admit_type'] === 'ot'): ?>
                    <span class="badge bg-danger">ওটি — <?= htmlspecialchars($admission['operation_name']) ?> (<?= htmlspecialchars($admission['ot_room']) ?>, <?= number_format($admission['ot_charge'], 0) ?> ৳)</span>
                    <?php endif; ?>
                    <span class="badge bg-secondary">অগ্রিম দেওয়া: <?= number_format($admission['advance_amount'], 0) ?> ৳</span>
                </div>
                <form method="post" action="discharge.php" onsubmit="return confirm('ডিসচার্জ নিশ্চিত করছেন তো? কেবিনটি খালি হয়ে যাবে।');">
                    <input type="hidden" name="action" value="discharge">
                    <input type="hidden" name="admission_id" value="<?= (int)$admission['id'] ?>">
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">থাকার দিন *</label>
                            <input type="number" name="days" class="form-control" value="<?= $days_default ?>" min="1" required>
                            <small class="text-muted">ভাড়া/দিন: <?= number_format($admission['rent_per_day'], 0) ?> ৳</small>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">ওষুধ বকেয়া (৳)</label>
                            <input type="number" name="medicine_due" class="form-control" value="0" min="0">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">ল্যাব বকেয়া (৳)</label>
                            <input type="number" name="lab_due" class="form-control" value="0" min="0">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">ডিসকাউন্ট (৳)</label>
                            <input type="number" name="discount" class="form-control" value="0" min="0">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">এখন পরিশোধ (৳) <small class="text-muted">(অগ্রিমের বাইরে)</small></label>
                            <input type="number" name="paid_now" class="form-control" value="0" min="0">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">পেমেন্ট মেথড</label>
                            <select name="payment_method" class="form-select">
                                <option value="Cash">ক্যাশ (Cash)</option>
                                <option value="bKash">বিকাশ (bKash)</option>
                                <option value="Nagad">নগদ (Nagad)</option>
                                <option value="Card">কার্ড (Card)</option>
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold">✓ ডিসচার্জ সম্পন্ন করুন</button>
                </form>
            </div>
            <?php endif; ?>

            <!-- এখনো ভর্তি রোগী -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">ভর্তি রোগী — ডিসচার্জ করুন (<?= count($admitted) ?> জন)</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>রোগী</th><th>কেবিন</th><th>ধরন</th><th>ভর্তির তারিখ</th><th>অগ্রিম</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($admitted as $a): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($a['full_name']) ?></strong></td>
                                <td><?= htmlspecialchars($a['cabin_no']) ?></td>
                                <td><?php if ($a['admit_type'] === 'ot'): ?><span class="badge bg-danger">ওটি</span> <small><?= htmlspecialchars($a['operation_name']) ?></small><?php else: ?><span class="badge bg-secondary">কেবিন</span><?php endif; ?></td>
                                <td><?= htmlspecialchars(date('d/m/Y', strtotime($a['admission_date']))) ?></td>
                                <td><?= number_format($a['advance_amount'], 0) ?> ৳</td>
                                <td><a href="discharge.php?id=<?= (int)$a['id'] ?>" class="btn btn-outline-secondary btn-sm">ডিসচার্জ করুন</a></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$admitted): ?>
                            <tr><td colspan="6" class="text-center text-muted">এখন কোনো রোগী ভর্তি নেই।</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- সাম্প্রতিক ডিসচার্জ -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">সাম্প্রতিক ডিসচার্জ (সর্বশেষ ১৫টি)</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr><th>রোগী</th><th>দিন</th><th>কেবিন ভাড়া</th><th>OT চার্জ</th><th>মোট বিল</th><th>পরিশোধিত</th><th>বকেয়া</th><th>তারিখ</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent as $r): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($r['full_name']) ?></strong></td>
                                <td><?= (int)$r['days'] ?> দিন</td>
                                <td><?= number_format($r['cabin_rent_total'], 0) ?> ৳</td>
                                <td><?= number_format($r['ot_charge'], 0) ?> ৳</td>
                                <td class="fw-bold"><?= number_format($r['total_amount'], 0) ?> ৳</td>
                                <td><?= number_format($r['paid_amount'], 0) ?> ৳</td>
                                <td><?= $r['due_amount'] > 0 ? '<span class="text-danger fw-bold">' . number_format($r['due_amount'], 0) . ' ৳</span>' : '০ ৳' ?></td>
                                <td><?= htmlspecialchars(date('d/m/Y', strtotime($r['created_at']))) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$recent): ?>
                            <tr><td colspan="8" class="text-center text-muted">এখনো কোনো ডিসচার্জ হয়নি।</td></tr>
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
