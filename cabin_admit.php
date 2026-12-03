<?php
// কেবিন ভর্তি — সাধারণ কেবিন / OT রোগী ভর্তি (ডেমোর Cabin Admit + OT toggle)
require_once 'auth.php';
require_page('cabin_admit');
require_once 'config.php';

$message = '';
$error = '';

// খালি কেবিন তালিকা
$cabins_free = $pdo->query("SELECT * FROM cabins WHERE status = 'খালি' ORDER BY cabin_no")->fetchAll();
$cabins_all = $pdo->query('SELECT * FROM cabins ORDER BY cabin_no')->fetchAll();
$doctors = $pdo->query('SELECT id, name FROM doctors ORDER BY name')->fetchAll();

// নতুন ভর্তি
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admit') {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $age = (int)($_POST['age'] ?? 0);
    $gender = $_POST['gender'] ?? 'Male';
    $cabin_id = (int)($_POST['cabin_id'] ?? 0);
    $admit_type = ($_POST['admit_type'] ?? 'cabin') === 'ot' ? 'ot' : 'cabin';
    $doctor_name = trim($_POST['doctor_name'] ?? '');
    $rent_per_day = (float)($_POST['rent_per_day'] ?? 0);
    $advance = (float)($_POST['advance_amount'] ?? 0);
    $operation_name = trim($_POST['operation_name'] ?? '');
    $operation_date = $_POST['operation_date'] ?? null;
    $ot_room = $_POST['ot_room'] ?? null;
    $ot_charge = (float)($_POST['ot_charge'] ?? 0);

    if ($name === '' || $phone === '' || $cabin_id <= 0 || $doctor_name === '') {
        $error = '❌ রোগীর নাম, মোবাইল, কেবিন ও ডাক্তার — সব লিখতে হবে।';
    } elseif ($admit_type === 'ot' && $operation_name === '') {
        $error = '❌ OT ভর্তির জন্য অপারেশনের নাম লিখতে হবে।';
    } else {
        // কেবিনটা এখনো খালি আছে কি না যাচাই করুন
        $stmt = $pdo->prepare("SELECT * FROM cabins WHERE id = ? AND status = 'খালি'");
        $stmt->execute([$cabin_id]);
        $cabin = $stmt->fetch();
        if (!$cabin) {
            $error = '❌ এই কেবিনটি এখন খালি নেই — অন্য কেবিন বেছে নিন।';
        } else {
            if ($rent_per_day <= 0) $rent_per_day = (float)$cabin['rate_per_day'];
            if ($admit_type === 'cabin') { $operation_name = ''; $operation_date = null; $ot_room = null; $ot_charge = 0; }
            if ($operation_date === '') $operation_date = null;
            // মোবাইল দিয়ে পুরনো রোগী খুঁজুন, না পেলে নতুন রোগী তৈরি করুন
            $stmt = $pdo->prepare('SELECT id FROM patients WHERE phone = ? LIMIT 1');
            $stmt->execute([$phone]);
            $patient = $stmt->fetch();
            if ($patient) {
                $patient_id = $patient['id'];
            } else {
                $uid = 'P-' . rand(10000, 99999);
                $stmt = $pdo->prepare('INSERT INTO patients (patient_uid, full_name, phone, gender, age) VALUES (?, ?, ?, ?, ?)');
                $stmt->execute([$uid, $name, $phone, $gender, $age]);
                $patient_id = $pdo->lastInsertId();
            }
            $stmt = $pdo->prepare('INSERT INTO admissions (patient_id, cabin_id, admit_type, doctor_name, rent_per_day, advance_amount, operation_name, operation_date, ot_room, ot_charge, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$patient_id, $cabin_id, $admit_type, $doctor_name, $rent_per_day, $advance, $operation_name, $operation_date, $ot_room, $ot_charge, 'ভর্তি']);
            $pdo->prepare("UPDATE cabins SET status = 'ভর্তি' WHERE id = ?")->execute([$cabin_id]);
            $type_label = $admit_type === 'ot' ? 'OT রোগী ভর্তি' : 'সাধারণ কেবিন ভর্তি';
            $message = '✅ ' . $type_label . ' সম্পন্ন — <strong>' . htmlspecialchars($name) . '</strong> | ' . htmlspecialchars($cabin['cabin_no']) . ' | ডাক্তার: ' . htmlspecialchars($doctor_name);
            if ($admit_type === 'ot') $message .= ' | অপারেশন: ' . htmlspecialchars($operation_name);
            $cabins_free = $pdo->query("SELECT * FROM cabins WHERE status = 'খালি' ORDER BY cabin_no")->fetchAll();
            $cabins_all = $pdo->query('SELECT * FROM cabins ORDER BY cabin_no')->fetchAll();
        }
    }
}

// বর্তমানে ভর্তি রোগীর তালিকা
$admitted = $pdo->query("SELECT a.*, p.full_name, p.phone, p.age, c.cabin_no, c.type AS cabin_type FROM admissions a LEFT JOIN patients p ON a.patient_id = p.id LEFT JOIN cabins c ON a.cabin_id = c.id WHERE a.status = 'ভর্তি' ORDER BY a.id DESC")->fetchAll();
$free_count = 0;
foreach ($cabins_all as $c) { if ($c['status'] === 'খালি') $free_count++; }
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>কেবিন ভর্তি — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">🛏️ কেবিন ভর্তি</h4>
                    <small class="text-muted">সাধারণ কেবিন বা OT রোগী ভর্তি করুন — খালি কেবিন <?= $free_count ?>টি / মোট <?= count($cabins_all) ?>টি</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <!-- কেবিনের অবস্থা -->
            <div class="card stat-card p-3 mb-4">
                <h6 class="fw-bold mb-3">কেবিনের অবস্থা</h6>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($cabins_all as $c): ?>
                    <span class="badge <?= $c['status'] === 'খালি' ? 'bg-success' : 'bg-danger' ?> p-2"><?= htmlspecialchars($c['cabin_no']) ?> — <?= htmlspecialchars($c['type']) ?> (<?= number_format($c['rate_per_day'], 0) ?> ৳/দিন) — <?= $c['status'] ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- নতুন ভর্তি ফরম -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">🛏️ নতুন রোগী কেবিন ভর্তি</h6>
                <form method="post" action="cabin_admit.php">
                    <input type="hidden" name="action" value="admit">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">ভর্তির ধরন *</label><br>
                        <div class="btn-group" role="group">
                            <input type="radio" class="btn-check" name="admit_type" id="type-cabin" value="cabin" checked onchange="toggleOt(false)">
                            <label class="btn btn-outline-secondary" for="type-cabin">🛏️ সাধারণ কেবিন ভর্তি</label>
                            <input type="radio" class="btn-check" name="admit_type" id="type-ot" value="ot" onchange="toggleOt(true)">
                            <label class="btn btn-outline-secondary" for="type-ot">🔪 OT রোগী ভর্তি</label>
                        </div>
                    </div>
                    <!-- OT-র ঘর (শুধু OT ভর্তিতে দেখা যাবে) -->
                    <div id="ot-fields" class="row border rounded p-3 mb-3 bg-light" style="display:none">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">অপারেশনের নাম (OT Procedure) *</label>
                            <input type="text" name="operation_name" class="form-control" placeholder="উদাঃ Appendectomy">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">অপারেশনের তারিখ</label>
                            <input type="date" name="operation_date" class="form-control" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">OT রুম</label>
                            <select name="ot_room" id="ot-room" class="form-select" onchange="setOtCharge()">
                                <option value="OT-1">OT-1 — ৳৫০০০</option>
                                <option value="OT-2">OT-2 — ৳৮০০০</option>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">OT চার্জ / প্যাকেজ (৳)</label>
                            <input type="number" name="ot_charge" id="ot-charge" class="form-control fw-bold" value="5000">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">কেবিন *</label>
                            <select name="cabin_id" id="cabin-select" class="form-select" required onchange="setRent()">
                                <option value="">— খালি কেবিন বেছে নিন —</option>
                                <?php foreach ($cabins_free as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" data-rate="<?= (float)$c['rate_per_day'] ?>"><?= htmlspecialchars($c['cabin_no']) ?> — <?= htmlspecialchars($c['type']) ?> (<?= number_format($c['rate_per_day'], 0) ?> ৳/দিন)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">রোগীর নাম *</label>
                            <input type="text" name="name" class="form-control fw-bold" required placeholder="উদাঃ মোঃ রফিকুল ইসলাম">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">মোবাইল *</label>
                            <input type="text" name="phone" class="form-control" required placeholder="017xxxxxxxx">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">বয়স</label>
                            <input type="number" name="age" class="form-control" value="30">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">লিঙ্গ</label>
                            <select name="gender" class="form-select">
                                <option value="Male">পুরুষ</option>
                                <option value="Female">মহিলা</option>
                            </select>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">ডাক্তার / সার্জন *</label>
                            <?php if ($doctors): ?>
                            <select name="doctor_name" class="form-select" required>
                                <option value="">— বেছে নিন —</option>
                                <?php foreach ($doctors as $d): ?>
                                <option value="<?= htmlspecialchars($d['name']) ?>"><?= htmlspecialchars($d['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php else: ?>
                            <input type="text" name="doctor_name" class="form-control" required placeholder="ডাক্তারের নাম লিখুন">
                            <?php endif; ?>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">ভাড়া/দিন (৳)</label>
                            <input type="number" name="rent_per_day" id="rent-per-day" class="form-control" value="0">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">অগ্রিম (৳)</label>
                            <input type="number" name="advance_amount" class="form-control" value="0">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold">✓ কেবিন ভর্তি নিশ্চিত করুন</button>
                </form>
            </div>

            <!-- ভর্তি রোগীর তালিকা -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">ভর্তি রোগীর তালিকা — মোট <?= count($admitted) ?> জন</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>রোগী</th>
                                <th>কেবিন</th>
                                <th>ধরন</th>
                                <th>ডাক্তার</th>
                                <th>ভর্তির তারিখ</th>
                                <th>অগ্রিম</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($admitted as $a): ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($a['full_name']) ?></strong> <small class="text-muted">(<?= (int)$a['age'] ?> বছর, <?= htmlspecialchars($a['phone']) ?>)</small></td>
                                <td><?= htmlspecialchars($a['cabin_no']) ?> <small class="text-muted">(<?= htmlspecialchars($a['cabin_type']) ?>)</small></td>
                                <td>
                                    <?php if ($a['admit_type'] === 'ot'): ?>
                                        <span class="badge bg-danger">ওটি</span><br><small><?= htmlspecialchars($a['operation_name']) ?> (<?= htmlspecialchars($a['ot_room']) ?>)</small>
                                    <?php else: ?>
                                        <span class="badge bg-secondary">কেবিন</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($a['doctor_name']) ?></td>
                                <td><?= htmlspecialchars(date('d/m/Y', strtotime($a['admission_date']))) ?></td>
                                <td class="fw-bold"><?= number_format($a['advance_amount'], 0) ?> ৳</td>
                                <td><a href="discharge.php?id=<?= (int)$a['id'] ?>" class="btn btn-outline-secondary btn-sm">ডিসচার্জ করুন</a></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$admitted): ?>
                            <tr><td colspan="7" class="text-center text-muted">এখন কোনো রোগী ভর্তি নেই।</td></tr>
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

<script>
function toggleOt(show) {
    document.getElementById('ot-fields').style.display = show ? 'flex' : 'none';
}
function setOtCharge() {
    var room = document.getElementById('ot-room').value;
    document.getElementById('ot-charge').value = (room === 'OT-2') ? 8000 : 5000;
}
function setRent() {
    var sel = document.getElementById('cabin-select');
    var opt = sel.options[sel.selectedIndex];
    if (opt && opt.getAttribute('data-rate')) {
        document.getElementById('rent-per-day').value = opt.getAttribute('data-rate');
    }
}
</script>

<?php require_once 'password_modal.php'; ?>

</body>
</html>
