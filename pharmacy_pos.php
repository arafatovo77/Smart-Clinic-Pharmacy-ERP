<?php
require_once 'auth.php';
require_page('pharmacy_pos');
require_once 'config.php';

$msg = "";
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['sell_medicine'])) {
    $med_id = $_POST['medicine_id'];
    $qty = (int)$_POST['quantity'];
    $customer = $_POST['customer_name'] ?: 'সাধারণ গ্রাহক';
    $payment_method = $_POST['payment_method'] ?? 'Cash';

    $stmt = $pdo->prepare("SELECT * FROM medicines WHERE id = ?");
    $stmt->execute([$med_id]);
    $med = $stmt->fetch();

    if ($med && $med['stock_quantity'] >= $qty) {
        $subtotal = $med['sale_price'] * $qty;
        $bill_no = "PHARM-" . date("Ymd") . "-" . rand(100, 999);

        $stmt_sale = $pdo->prepare("INSERT INTO pharmacy_sales (bill_no, customer_name, payment_method, total_amount, paid_amount) VALUES (?, ?, ?, ?, ?)");
        $stmt_sale->execute([$bill_no, $customer, $payment_method, $subtotal, $subtotal]);
        $sale_id = $pdo->lastInsertId();

        $stmt_item = $pdo->prepare("INSERT INTO pharmacy_sale_items (sale_id, medicine_id, quantity, unit_price, subtotal) VALUES (?, ?, ?, ?, ?)");
        $stmt_item->execute([$sale_id, $med_id, $qty, $med['sale_price'], $subtotal]);

        $stmt_update = $pdo->prepare("UPDATE medicines SET stock_quantity = stock_quantity - ? WHERE id = ?");
        $stmt_update->execute([$qty, $med_id]);

        $msg = "বিক্রি সফল! মেমো নং: <strong>$bill_no</strong> | মোট বিল: <strong>$subtotal ৳ ($payment_method)</strong>";
    } else {
        $msg = "ত্রুটি: পর্যাপ্ত স্টক নেই!";
    }
}

$medicines = $pdo->query("SELECT * FROM medicines ORDER BY name ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ফার্মেসি পিওএস ও সেলস কাউন্টার</title>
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
                    <h4 class="mb-0 fw-bold text-dark">💊 ফার্মেসি পিওএস (POS) ও ঔষধ বিক্রয়</h4>
                    <small class="text-muted">ঔষধ বিক্রি করলেই স্টক থেকে অটোমেটিক কমে যাবে</small>
                </div>
                <a href="index.php" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">← ড্যাশবোর্ডে ফিরুন</a> <button type="button" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0" onclick="openPwModal()">🔑 পাসওয়ার্ড</button>
            </div>

            <div class="row">
                <div class="col-md-5 mb-4">
                    <div class="card stat-card">
                        <div class="card-header border-bottom">
                            <h5 class="mb-0">ঔষধ বিক্রয় কাউন্টার</h5>
                        </div>
                        <div class="card-body p-4">
                            <?php if ($msg): ?>
                                <div class="alert alert-info"><?= $msg ?></div>
                            <?php endif; ?>
                            <form method="POST">
                                <input type="hidden" name="sell_medicine" value="1">
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">গ্রাহক / রোগীর নাম</label>
                                    <input type="text" name="customer_name" class="form-control" placeholder="সাধারণ গ্রাহক">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">ঔষধ নির্বাচন করুন *</label>
                                    <select name="medicine_id" class="form-select fw-bold" required>
                                        <option value="">-- ঔষধ পছন্দ করুন --</option>
                                        <?php foreach ($medicines as $m): ?>
                                            <option value="<?= $m['id'] ?>">
                                                <?= htmlspecialchars($m['name']) ?> (মজুদ: <?= $m['stock_quantity'] ?> | দাম: <?= $m['sale_price'] ?>৳)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="row">
                                    <div class="col-6 mb-3">
                                        <label class="form-label fw-semibold">পরিমাণ (Qty) *</label>
                                        <input type="number" name="quantity" class="form-control" value="10" min="1" required>
                                    </div>
                                    <div class="col-6 mb-3">
                                        <label class="form-label fw-semibold">পেমেন্ট মেথড</label>
                                        <select name="payment_method" class="form-select">
                                            <option value="Cash">ক্যাশ</option>
                                            <option value="bKash">বিকাশ</option>
                                            <option value="Nagad">নগদ</option>
                                        </select>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-primary w-100 py-2 fw-bold">ক্যাশ মেমো প্রিন্ট ও সেল নিশ্চিত করুন</button>
                            </form>
                        </div>
                    </div>
                </div>

                <div class="col-md-7">
                    <div class="card stat-card">
                        <div class="card-header border-bottom d-flex justify-content-between align-items-center">
                            <h5 class="mb-0">বর্তমান ঔষধ স্টক ও মেয়াদ</h5>
                            <a href="medicines.php" class="btn btn-sm btn-primary">+ নতুন ঔষধ যুক্ত করুন</a>
                        </div>
                        <div class="card-body p-0 table-responsive">
                            <table class="table table-striped table-hover mb-0">
                                <thead class="table-secondary">
                                    <tr>
                                        <th>নাম</th>
                                        <th>কোম্পানি</th>
                                        <th>মূল্য</th>
                                        <th>মজুদ</th>
                                        <th>মেয়াদ</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($medicines as $m): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($m['name']) ?></strong><br><small class="text-muted"><?= htmlspecialchars($m['generic_name']) ?></small></td>
                                        <td><?= htmlspecialchars($m['company']) ?></td>
                                        <td><?= $m['sale_price'] ?> ৳</td>
                                        <td>
                                            <?php if ($m['stock_quantity'] < 10): ?>
                                                <span class="badge bg-danger"><?= $m['stock_quantity'] ?> (স্বল্প স্টক)</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?= $m['stock_quantity'] ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $m['expiry_date'] ?? 'N/A' ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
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
    <?php if (can_view('add_patient')): ?><a href="add_patient.php">👤<br>রোগী এন্ট্রি</a><?php endif; ?>
    <?php if (can_view('pharmacy_pos')): ?><a href="pharmacy_pos.php" class="active">💊<br>ফার্মেসি</a><?php endif; ?>
    <?php if (can_view('medicines')): ?><a href="medicines.php">📦<br>স্টক</a><?php endif; ?>
    <?php if (can_view('reports')): ?><a href="reports.php">📑<br>রিপোর্ট</a><?php endif; ?>
</div>

<?php require_once 'password_modal.php'; ?>

</body>
</html>
