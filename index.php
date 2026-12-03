<?php
require_once 'auth.php';
require_page('index');
require_once 'config.php';

// লাইভ কাউন্টার কুয়েরি
$total_patients = $pdo->query("SELECT COUNT(*) FROM patients")->fetchColumn();
$today_clinic_income = $pdo->query("SELECT COALESCE(SUM(paid_amount), 0) FROM billings WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$today_pharmacy_income = $pdo->query("SELECT COALESCE(SUM(paid_amount), 0) FROM pharmacy_sales WHERE DATE(created_at) = CURDATE()")->fetchColumn();
$low_stock_count = $pdo->query("SELECT COUNT(*) FROM medicines WHERE stock_quantity < 10")->fetchColumn();

// সাম্প্রতিক ৫ জন রোগী
$recent_patients = $pdo->query("SELECT * FROM patients ORDER BY id DESC LIMIT 5")->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2563eb">
    <link rel="manifest" href="manifest.json">
    <title>স্মার্ট ক্লিনিক ও ফার্মেসি ম্যানেজমেন্ট</title>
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
                    <h4 class="mb-0 fw-bold text-dark">ক্লিনিক ও ফার্মেসি ড্যাশবোর্ড</h4>
                    <small class="text-muted">পিসি ও অ্যান্ড্রয়েড মোবাইল লাইভ সিঙ্ক</small>
                </div>
                <a href="add_patient.php" class="btn btn-primary btn-sm mt-2 mt-md-0">+ নতুন রোগী</a> <button type="button" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
            </div>

            <?php if (isset($_GET['denied'])): ?><div class="alert alert-warning">⚠️ এই পেজটি আপনার রোলের জন্য নয়।</div><?php endif; ?>

            <!-- ৪টি মূল সামারি কার্ড -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card stat-card p-3">
                        <small class="text-muted fw-semibold">মোট নিবন্ধিত রোগী</small>
                        <h3 class="fw-bold mb-0 mt-1"><?= $total_patients ?></h3>
                        <small class="text-muted">OPD + IPD Cabin</small>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card stat-card p-3">
                        <small class="text-muted fw-semibold">আজকের ক্লিনিক আয়</small>
                        <h3 class="fw-bold mb-0 mt-1"><?= number_format($today_clinic_income, 0) ?> ৳</h3>
                        <small class="text-muted">ভিজিট + টেস্ট</small>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card stat-card p-3">
                        <small class="text-muted fw-semibold">আজকের ফার্মেসি বিক্রি</small>
                        <h3 class="fw-bold mb-0 mt-1"><?= number_format($today_pharmacy_income, 0) ?> ৳</h3>
                        <small class="text-muted">ওষুধ বিক্রয় ক্যাশ মেমো</small>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card stat-card p-3">
                        <small class="text-muted fw-semibold">স্বল্প স্টক এলার্ট</small>
                        <h3 class="fw-bold text-danger mb-0 mt-1"><?= $low_stock_count ?> টি</h3>
                        <small class="text-muted">১০টির কম মজুদ</small>
                    </div>
                </div>
            </div>

            <!-- কুইক অ্যাকশন বাটন -->
            <div class="card stat-card p-3 mb-4">
                <h6 class="fw-bold mb-3">দ্রুত মডিউল অ্যাক্সেস</h6>
                <div class="row g-2">
                    <div class="col-12 col-md-3">
                        <a href="add_patient.php" class="btn btn-outline-secondary w-100 py-3 fw-semibold">👤 রোগী ভর্তি ও ইনভয়েস</a>
                    </div>
                    <div class="col-12 col-md-3">
                        <a href="pharmacy_pos.php" class="btn btn-outline-secondary w-100 py-3 fw-semibold">💊 ফার্মেসি ঔষধ বিক্রি</a>
                    </div>
                    <div class="col-12 col-md-3">
                        <a href="medicines.php" class="btn btn-outline-secondary w-100 py-3 fw-semibold">📦 নতুন ঔষধ স্টক যুক্ত</a>
                    </div>
                    <div class="col-12 col-md-3">
                        <a href="reports.php" class="btn btn-outline-secondary w-100 py-3 fw-semibold">📊 আজকের ক্যাশ রিপোর্ট</a>
                    </div>
                </div>
            </div>

            <!-- সাম্প্রতিক রোগী তালিকা -->
            <div class="card stat-card p-4">
                <h6 class="fw-bold mb-3">📋 সাম্প্রতিক নিবন্ধিত রোগী</h6>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>আইডি (UID)</th>
                                <th>নাম</th>
                                <th>মোবাইল</th>
                                <th>বয়স ও লিঙ্গ</th>
                                <th>রক্তের গ্রুপ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recent_patients as $p): ?>
                            <tr>
                                <td><span class="badge bg-secondary"><?= htmlspecialchars($p['patient_uid']) ?></span></td>
                                <td><strong><?= htmlspecialchars($p['full_name']) ?></strong></td>
                                <td><?= htmlspecialchars($p['phone']) ?></td>
                                <td><?= $p['age'] ?> বছর (<?= $p['gender'] ?>)</td>
                                <td><span class="badge bg-secondary"><?= htmlspecialchars($p['blood_group']) ?></span></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- অ্যান্ড্রয়েড মোবাইলের বটম নেভিগেশন বার -->
<div class="mobile-nav">
    <?php if (can_view('index')): ?><a href="index.php" class="active">📊<br>হোম</a><?php endif; ?>
    <?php if (can_view('add_patient')): ?><a href="add_patient.php">👤<br>রোগী এন্ট্রি</a><?php endif; ?>
    <?php if (can_view('pharmacy_pos')): ?><a href="pharmacy_pos.php">💊<br>ফার্মেসি</a><?php endif; ?>
    <?php if (can_view('medicines')): ?><a href="medicines.php">📦<br>স্টক</a><?php endif; ?>
    <?php if (can_view('reports')): ?><a href="reports.php">📑<br>রিপোর্ট</a><?php endif; ?>
</div>

<?php require_once 'password_modal.php'; ?>

</body>
</html>
