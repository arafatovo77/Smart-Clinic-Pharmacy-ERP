<?php
// আউটডোর ও সিরিয়াল — ডাক্তারভিত্তিক সিরিয়াল নম্বর (ডেমোর OPD & Serial)
require_once 'auth.php';
require_page('opd_serial');
require_once 'config.php';

$message = '';
$error = '';
$today = date('Y-m-d');

// ডাক্তার তালিকা (সিলেক্টের জন্য)
$doctors = $pdo->query('SELECT id, name, consultation_fee FROM doctors ORDER BY name')->fetchAll();

// নতুন সিরিয়াল যোগ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $age = (int)($_POST['age'] ?? 0);
    $gender = $_POST['gender'] ?? 'Male';
    $doctor_name = trim($_POST['doctor_name'] ?? '');
    $appt_date = $_POST['appointment_date'] ?? $today;
    if ($name === '' || $phone === '' || $doctor_name === '') {
        $error = '❌ রোগীর নাম, মোবাইল ও ডাক্তার — তিনটিই লিখতে হবে।';
    } else {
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
        // এই ডাক্তারের এই দিনের পরের সিরিয়াল নম্বর
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(serial_no), 0) + 1 FROM appointments WHERE doctor_name = ? AND appointment_date = ?');
        $stmt->execute([$doctor_name, $appt_date]);
        $serial = (int)$stmt->fetchColumn();
        $stmt = $pdo->prepare('INSERT INTO appointments (patient_id, doctor_name, serial_no, appointment_date, status) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$patient_id, $doctor_name, $serial, $appt_date, 'Pending']);
        $message = '✅ সিরিয়াল দেওয়া হয়েছে — <strong>' . htmlspecialchars($name) . '</strong> | ডাক্তার: ' . htmlspecialchars($doctor_name) . ' | সিরিয়াল নং: <strong>' . $serial . '</strong> | তারিখ: ' . htmlspecialchars($appt_date);
    }
}

// সিরিয়ালের অবস্থা বদলান (দেখা হয়েছে / বাতিল)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'status') {
    $id = (int)($_POST['appt_id'] ?? 0);
    $status = $_POST['status'] ?? '';
    if ($id > 0 && in_array($status, ['Visited', 'Cancelled'], true)) {
        $stmt = $pdo->prepare('UPDATE appointments SET status = ? WHERE id = ?');
        $stmt->execute([$status, $id]);
        $message = '✅ সিরিয়ালের অবস্থা বদলে গেছে।';
    }
}

// আজকের সিরিয়াল তালিকা
$stmt = $pdo->prepare('SELECT a.*, p.full_name, p.phone, p.age FROM appointments a LEFT JOIN patients p ON a.patient_id = p.id WHERE a.appointment_date = ? ORDER BY a.doctor_name, a.serial_no');
$stmt->execute([$today]);
$today_list = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <title>আউটডোর ও সিরিয়াল — স্মার্ট ক্লিনিক</title>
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
                    <h4 class="mb-0 fw-bold text-dark">📋 আউটডোর ও সিরিয়াল</h4>
                    <small class="text-muted">ডাক্তারভিত্তিক সিরিয়াল নম্বর দিন — একই মোবাইলের পুরনো রোগী হলে নতুন করে রোগী তৈরি হবে না</small>
                </div>
                <div class="d-flex gap-2 mt-2 mt-md-0">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <?php if ($message): ?><div class="alert alert-success"><?= $message ?></div><?php endif; ?>
            <?php if ($error): ?><div class="alert alert-danger"><?= $error ?></div><?php endif; ?>

            <!-- নতুন সিরিয়াল ফরম -->
            <div class="card stat-card p-4 mb-4">
                <h6 class="fw-bold mb-3">➕ নতুন সিরিয়াল দিন</h6>
                <form method="post" action="opd_serial.php">
                    <input type="hidden" name="action" value="add">
                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label small fw-bold">রোগীর নাম *</label>
                            <input type="text" name="name" class="form-control fw-bold" required placeholder="উদাঃ মোঃ রফিকুল ইসলাম">
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label small fw-bold">মোবাইল *</label>
                            <input type="text" name="phone" class="form-control" required placeholder="017xxxxxxxx">
                        </div>
                        <div class="col-md-2 mb-3">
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
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">ডাক্তার *</label>
                            <?php if ($doctors): ?>
                            <select name="doctor_name" class="form-select" required>
                                <option value="">— ডাক্তার বেছে নিন —</option>
                                <?php foreach ($doctors as $d): ?>
                                <option value="<?= htmlspecialchars($d['name']) ?>"><?= htmlspecialchars($d['name']) ?> (ফি <?= number_format($d['consultation_fee'], 0) ?> ৳)</option>
                                <?php endforeach; ?>
                            </select>
                            <?php else: ?>
                            <input type="text" name="doctor_name" class="form-control" required placeholder="ডাক্তারের নাম লিখুন (ডাক্তার হিসাব পেজে ডাক্তার যোগ করুন)">
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label small fw-bold">তারিখ</label>
                            <input type="date" name="appointment_date" class="form-control" value="<?= $today ?>">
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary fw-bold">সিরিয়াল দিন</button>
                </form>
            </div>

            <!-- আজকের সিরিয়াল তালিকা -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">📋 আজকের সিরিয়াল (<?= $today ?>) — মোট <?= count($today_list) ?> জন</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>সিরিয়াল</th>
                                <th>রোগী</th>
                                <th>মোবাইল</th>
                                <th>ডাক্তার</th>
                                <th>অবস্থা</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($today_list as $a): ?>
                            <tr>
                                <td><span class="badge bg-primary"><?= (int)$a['serial_no'] ?></span></td>
                                <td><strong><?= htmlspecialchars($a['full_name']) ?></strong> <small class="text-muted">(<?= (int)$a['age'] ?> বছর)</small></td>
                                <td><?= htmlspecialchars($a['phone']) ?></td>
                                <td><?= htmlspecialchars($a['doctor_name']) ?></td>
                                <td>
                                    <?php if ($a['status'] === 'Visited'): ?><span class="badge bg-success">দেখা হয়েছে</span>
                                    <?php elseif ($a['status'] === 'Cancelled'): ?><span class="badge bg-danger">বাতিল</span>
                                    <?php else: ?><span class="badge bg-secondary">অপেক্ষমাণ</span><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($a['status'] === 'Pending'): ?>
                                    <form method="post" action="opd_serial.php" class="d-inline">
                                        <input type="hidden" name="action" value="status">
                                        <input type="hidden" name="appt_id" value="<?= (int)$a['id'] ?>">
                                        <input type="hidden" name="status" value="Visited">
                                        <button type="submit" class="btn btn-outline-secondary btn-sm">✓ দেখা হয়েছে</button>
                                    </form>
                                    <form method="post" action="opd_serial.php" class="d-inline">
                                        <input type="hidden" name="action" value="status">
                                        <input type="hidden" name="appt_id" value="<?= (int)$a['id'] ?>">
                                        <input type="hidden" name="status" value="Cancelled">
                                        <button type="submit" class="btn btn-outline-secondary btn-sm">✕ বাতিল</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$today_list): ?>
                            <tr><td colspan="6" class="text-center text-muted">আজ এখনো কোনো সিরিয়াল দেওয়া হয়নি।</td></tr>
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
