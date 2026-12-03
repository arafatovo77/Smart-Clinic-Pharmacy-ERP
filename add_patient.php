<?php
require_once 'auth.php';
require_page('add_patient');
require_once 'config.php';

$message = "";
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $uid = "P-" . rand(10000, 99999);
    $name = $_POST['name'];
    $phone = $_POST['phone'];
    $age = (int)$_POST['age'];
    $gender = $_POST['gender'];
    $blood_group = $_POST['blood_group'];
    $doctor_fee = (float)$_POST['doctor_fee'];
    $test_fee = (float)$_POST['test_fee'];
    $discount = (float)$_POST['discount'];
    $payment_method = $_POST['payment_method'];

    $total = ($doctor_fee + $test_fee) - $discount;

    $stmt = $pdo->prepare("INSERT INTO patients (patient_uid, full_name, phone, gender, age, blood_group) VALUES (?, ?, ?, ?, ?, ?)");
    if ($stmt->execute([$uid, $name, $phone, $gender, $age, $blood_group])) {
        $patient_id = $pdo->lastInsertId();

        $invoice = "INV-" . date("Ymd") . "-" . rand(100, 999);
        $stmt_bill = $pdo->prepare("INSERT INTO billings (invoice_no, patient_id, doctor_fee, test_fee, discount, total_amount, paid_amount, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt_bill->execute([$invoice, $patient_id, $doctor_fee, $test_fee, $discount, $total, $total, $payment_method]);

        $message = "রোগী সফলভাবে নিবন্ধিত হয়েছে! পেশেন্ট আইডি: <strong>$uid</strong> | ইনভয়েস: <strong>$invoice</strong> | পরিশোধিত: <strong>$total ৳ ($payment_method)</strong>";
    }
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>নতুন রোগী ও বিলিং - স্মার্ট ক্লিনিক</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>

<div class="container-fluid">
    <div class="row">
        <!-- পিসি/ল্যাপটপ সাইডবার (ডেমো ডিজাইন) -->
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
            <!-- টপ হেডার বার (ডেমো ডিজাইন) -->
            <div class="top-header d-flex flex-wrap justify-content-between align-items-center p-3 mb-4">
                <div>
                    <h4 class="mb-0 fw-bold text-dark">👤 নতুন রোগী নিবন্ধন ও রিসেপশন বিলিং</h4>
                    <small class="text-muted">রোগীর তথ্য ও ভিজিট ফি একসাথে সংরক্ষণ করুন</small>
                </div>
                <a href="index.php" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">← ড্যাশবোর্ডে ফিরুন</a> <button type="button" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
            </div>

            <div class="row justify-content-center">
                <div class="col-md-8">
                    <div class="card stat-card">
                        <div class="card-body p-4">
                            <?php if ($message): ?>
                                <div class="alert alert-success"><?= $message ?></div>
                            <?php endif; ?>
                            <form method="POST">
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">রোগীর পুরো নাম *</label>
                                    <input type="text" name="name" class="form-control fw-bold" required placeholder="উদাঃ মোঃ রফিকুল ইসলাম">
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label fw-semibold">মোবাইল নম্বর *</label>
                                        <input type="text" name="phone" class="form-control" required placeholder="017xxxxxxxx">
                                    </div>
                                    <div class="col-md-3 mb-3">
                                        <label class="form-label fw-semibold">বয়স</label>
                                        <input type="number" name="age" class="form-control" value="30">
                                    </div>
                                    <div class="col-md-3 mb-3">
                                        <label class="form-label fw-semibold">লিঙ্গ</label>
                                        <select name="gender" class="form-select">
                                            <option value="Male">পুরুষ</option>
                                            <option value="Female">মহিলা</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-4 mb-3">
                                        <label class="form-label fw-semibold">রক্তের গ্রুপ</label>
                                        <select name="blood_group" class="form-select">
                                            <option value="A+">A+</option>
                                            <option value="B+">B+</option>
                                            <option value="O+">O+</option>
                                            <option value="AB+">AB+</option>
                                            <option value="A-">A-</option>
                                            <option value="B-">B-</option>
                                            <option value="O-">O-</option>
                                            <option value="AB-">AB-</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label class="form-label fw-semibold">ডাক্তার ভিজিট ফি (৳) *</label>
                                        <input type="number" name="doctor_fee" class="form-control fw-bold" value="500" required>
                                    </div>
                                    <div class="col-md-4 mb-3">
                                        <label class="form-label fw-semibold">প্যাথলজি / টেস্ট ফি (৳)</label>
                                        <input type="number" name="test_fee" class="form-control" value="0">
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label fw-semibold">ডিসকাউন্ট (৳)</label>
                                        <input type="number" name="discount" class="form-control" value="0">
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label fw-semibold">পেমেন্ট মেথড</label>
                                        <select name="payment_method" class="form-select">
                                            <option value="Cash">ক্যাশ (Cash)</option>
                                            <option value="bKash">বিকাশ (bKash)</option>
                                            <option value="Nagad">নগদ (Nagad)</option>
                                            <option value="Card">কার্ড (Card)</option>
                                        </select>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">সংরক্ষণ করুন ও রসিদ তৈরি করুন</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- অ্যান্ড্রয়েড মোবাইলের বটম নেভিগেশন বার -->
<div class="mobile-nav">
    <?php if (can_view('index')): ?><a href="index.php">📊<br>হোম</a><?php endif; ?>
    <?php if (can_view('add_patient')): ?><a href="add_patient.php" class="active">👤<br>রোগী এন্ট্রি</a><?php endif; ?>
    <?php if (can_view('pharmacy_pos')): ?><a href="pharmacy_pos.php">💊<br>ফার্মেসি</a><?php endif; ?>
    <?php if (can_view('medicines')): ?><a href="medicines.php">📦<br>স্টক</a><?php endif; ?>
    <?php if (can_view('reports')): ?><a href="reports.php">📑<br>রিপোর্ট</a><?php endif; ?>
</div>

<?php require_once 'password_modal.php'; ?>

</body>
</html>
