<?php
require_once 'config.php';

$clinic_bills = $pdo->query("SELECT b.*, p.full_name, p.patient_uid FROM billings b LEFT JOIN patients p ON b.patient_id = p.id ORDER BY b.id DESC LIMIT 20")->fetchAll();
$pharmacy_bills = $pdo->query("SELECT * FROM pharmacy_sales ORDER BY id DESC LIMIT 20")->fetchAll();
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>দৈনিক আয় ও ক্যাশ রিপোর্ট</title>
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
                <a href="index.php" class="nav-link">📊 ১. মেইন ড্যাশবোর্ড</a>
                <a href="add_patient.php" class="nav-link">👤 ২. নতুন রোগী ও বিলিং</a>
                <a href="pharmacy_pos.php" class="nav-link">💊 ৩. ফার্মেসি পিওএস (POS)</a>
                <a href="medicines.php" class="nav-link">📦 ৪. ঔষধ স্টক ইনভেন্টরি</a>
                <a href="reports.php" class="nav-link active">📑 ৫. দৈনিক হিসাব রিপোর্ট</a>
            </div>
        </div>

        <!-- মূল কন্টেন্ট -->
        <div class="col-md-9 col-lg-10 p-3 p-md-4">
            <!-- টপ হেডার বার (ডেমো ডিজাইন) -->
            <div class="top-header d-flex flex-wrap justify-content-between align-items-center p-3 mb-4">
                <div>
                    <h4 class="mb-0 fw-bold text-dark">📑 ক্লিনিক ও ফার্মেসি হিসাব রিপোর্ট</h4>
                    <small class="text-muted">সাম্প্রতিক ২০টি ক্লিনিক ইনভয়েস ও ফার্মেসি ক্যাশ মেমো</small>
                </div>
                <div class="mt-2 mt-md-0">
                    <button onclick="window.print()" class="btn btn-outline-secondary btn-sm me-2">🖨️ রিপোর্ট প্রিন্ট করুন</button>
                    <a href="index.php" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ডে ফিরুন</a>
                </div>
            </div>

            <div class="row">
                <div class="col-md-6 mb-4">
                    <div class="card stat-card">
                        <div class="card-header border-bottom">
                            <h6 class="mb-0">ক্লিনিক রিসেপশন ইনভয়েস তালিকা</h6>
                        </div>
                        <div class="card-body p-0 table-responsive">
                            <table class="table table-striped mb-0">
                                <thead>
                                    <tr>
                                        <th>ইনভয়েস</th>
                                        <th>রোগীর নাম</th>
                                        <th>মেথড</th>
                                        <th>টাকা</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($clinic_bills as $cb): ?>
                                    <tr>
                                        <td><small><?= htmlspecialchars($cb['invoice_no']) ?></small></td>
                                        <td><?= htmlspecialchars($cb['full_name']) ?></td>
                                        <td><span class="badge bg-secondary"><?= $cb['payment_method'] ?></span></td>
                                        <td class="fw-bold"><?= number_format($cb['paid_amount'], 0) ?> ৳</td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-md-6 mb-4">
                    <div class="card stat-card">
                        <div class="card-header border-bottom">
                            <h6 class="mb-0">ফার্মেসি ক্যাশ মেমো তালিকা</h6>
                        </div>
                        <div class="card-body p-0 table-responsive">
                            <table class="table table-striped mb-0">
                                <thead>
                                    <tr>
                                        <th>মেমো নং</th>
                                        <th>গ্রাহক</th>
                                        <th>মেথড</th>
                                        <th>টাকা</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($pharmacy_bills as $pb): ?>
                                    <tr>
                                        <td><small><?= htmlspecialchars($pb['bill_no']) ?></small></td>
                                        <td><?= htmlspecialchars($pb['customer_name']) ?></td>
                                        <td><span class="badge bg-secondary"><?= $pb['payment_method'] ?></span></td>
                                        <td class="fw-bold"><?= number_format($pb['paid_amount'], 0) ?> ৳</td>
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
    <a href="index.php">📊<br>হোম</a>
    <a href="add_patient.php">👤<br>রোগী এন্ট্রি</a>
    <a href="pharmacy_pos.php">💊<br>ফার্মেসি</a>
    <a href="medicines.php">📦<br>স্টক</a>
    <a href="reports.php" class="active">📑<br>রিপোর্ট</a>
</div>

</body>
</html>
