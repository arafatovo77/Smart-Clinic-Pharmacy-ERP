<?php
// লগইন সেশন + রোল গেট (স্কিল ম্যাট্রিক্সের মতো)
// এই ফাইলটি কোনো ডাটাবেস কানেকশন করে না — শুধু সেশন দেখে,
// তাই লগইন না থাকলে ডাটাবেসের আগেই login.php-তে পাঠিয়ে দেয়।
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// বর্তমানে লগইন করা ইউজার (না থাকলে null)
function current_user() {
    return $_SESSION['user'] ?? null;
}

// রোলের বাংলা নাম
function role_label($role) {
    $labels = [
        'admin' => 'অ্যাডমিন',
        'doctor' => 'ডাক্তার',
        'reception' => 'রিসেপশনিস্ট',
        'pharmacy' => 'ফার্মেসি',
        'lab' => 'ল্যাব',
    ];
    return $labels[$role] ?? $role;
}

// কোন রোল কোন পেজ খুলতে পারবে (ডেমোর data-roles-এর মতো)
function role_pages($role) {
    $map = [
        'admin' => ['index', 'opd_serial', 'add_patient', 'cabin_admit', 'discharge', 'doctor_ledger', 'prescription', 'lab_reports', 'pharmacy_pos', 'medicines', 'expenses', 'reports', 'users'],
        'doctor' => ['index', 'opd_serial', 'prescription', 'lab_reports'],
        'reception' => ['index', 'add_patient', 'opd_serial', 'cabin_admit', 'discharge', 'doctor_ledger'],
        'pharmacy' => ['index', 'pharmacy_pos', 'medicines', 'prescription'],
        'lab' => ['index', 'lab_reports', 'prescription'],
    ];
    return $map[$role] ?? [];
}

// এই রোল এই পেজটি দেখতে পারবে কি না
function can_view($page) {
    $user = current_user();
    if (!$user) return false;
    return in_array($page, role_pages($user['role']), true);
}

// লগইন না থাকলে login.php-তে পাঠানো
function require_login() {
    if (!current_user()) {
        header('Location: login.php');
        exit;
    }
}

// পেজ গার্ড: লগইন + রোল চেক (প্রতিটি পেজের একদম উপরে বসে)
function require_page($page) {
    require_login();
    $GLOBALS['CURRENT_PAGE'] = $page;
    if (!can_view($page)) {
        header('Location: index.php?denied=1');
        exit;
    }
}
