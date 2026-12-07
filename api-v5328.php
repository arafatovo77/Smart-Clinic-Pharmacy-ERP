<?php
// ===================================================================
//  স্মার্ট ক্লিনিক ERP — ডেটা সেভ/লোড API (v5.3.17, নিরাপত্তা সংস্করণ)
//  index.php পেজ এটি ব্যবহার করে MySQL-এ ডেটা রাখে।
//
//  v5.3.17 থেকে: লগইন ছাড়া load/save/reset কিছুই চলবে না।
//  লগইন এখন প্রত্যেক ব্যক্তির আলাদা: ডিপার্টমেন্ট → নাম → পাসওয়ার্ড।
//  - action=users-public: নামের তালিকা (সক্রিয় ব্যবহারকারী, হ্যাশ ছাড়া) —
//    লগইন স্ক্রিনের ড্রপডাউনের জন্য; কোনো পাসওয়ার্ড/হ্যাশ ফেরত যায় না।
//  - action=login: ডিপার্টমেন্ট + নাম (বা অ্যাডমিন আইডি) + পাসওয়ার্ড
//    যাচাই করে PHP সেশনে লগইন করায় (সার্ভারেই password_verify)।
//    ভুল পাসওয়ার্ড ৫ বার দিলে ওই অ্যাকাউন্ট ১৫ মিনিট লক হয়
//    (failedAttempts/lockedUntil ব্যবহারকারীর রেকর্ডে থাকে)।
//    অ্যাডমিনের পুরনো SHA-256 হ্যাশ প্রথম লগইনে bcrypt-এ বদলে যায়
//    (migration) — পুরনো রোল-PIN দিয়ে আর লগইন হয় না।
//  - action=load: লগইন করা ব্যবহারকারীই শুধু ডেটা পাবে; পাসওয়ার্ডের
//    key (erp_v16_role_passwords) ও ব্যবহারকারীর passwordHash কখনোই
//    ফেরত দেওয়া হয় না। ৩০ মিনিট অলস থাকলে সেশন শেষ হয় (401)।
//  - action=save: লগইন করা ব্যবহারকারীর ডিপার্টমেন্ট/রোলের অনুমতি
//    অনুযায়ী (allowlist) যাচাই হয়; পাসওয়ার্ডের key লিখতে গেলে 403।
//    ল্যাব/ফার্মেসি/রিসেপশনের বিল-সংক্রান্ত ফিল্ড বদলালেও 403।
//    ছাড় সর্বোচ্চ সীমার বেশি হলে 403।
//  v5.3.24: ল্যাব/রিসেপশন ক্যাটালগে নতুন টেস্ট ও ডাক্তার তালিকায় নতুন
//  ডাক্তার যোগ করতে পারে — তবে শুধু-যোগ (only-added) যাচাই: পুরনো
//  রেকর্ডের দাম/তথ্য বদলানো বা মোছা হলে 403।
//  - action=change-password: নিজের পাসওয়ার্ড বদলানো (কমপক্ষে ৬ অক্ষর)।
//  - action=reset-user-password / add-user / set-user-active: শুধু
//    অ্যাডমিন (ব্যবহারকারী যোগ/নিষ্ক্রিয়/পাসওয়ার্ড রিসেট)।
//  - action=logout: সেশন মুছে ফেলা। action=reset: লগইন করা অ্যাডমিন +
//    অ্যাডমিন পাসওয়ার্ড যাচাইসহ আগের মতো সব ডাটা মোছা (ব্যবহারকারী
//    ও পাসওয়ার্ডের key থেকে যায়, যাতে কেউ লকআউট না হয়)।
// ===================================================================
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store");
require_once 'config.php';
ini_set('session.gc_maxlifetime', 1800);
session_set_cookie_params(1800);
session_start();

// ---- ধ্রুবক ----
define('ERP_LOCK_ATTEMPTS', 5);      // ভুল পাসওয়ার্ডের সীমা
define('ERP_LOCK_SECONDS', 900);     // লক থাকবে ১৫ মিনিট
define('ERP_IDLE_SECONDS', 1800);    // ৩০ মিনিট অলস থাকলে সেশন শেষ
define('ERP_ADMIN_ID', 'admin');     // অ্যাডমিনের স্থির আইডি

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$pdo) {
    respond(["status" => "error", "message" => "ডাটাবেস কানেক্ট হয়নি — config.php চেক করুন"], 500);
}

function erp_db_get($pdo, $key) {
    $stmt = $pdo->prepare("SELECT state_value FROM app_state WHERE state_key = ?");
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    return $row ? (string)$row['state_value'] : null;
}
function erp_db_set($pdo, $key, $value) {
    $stmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $stmt->execute([$key, $value]);
}

// ---- পাসওয়ার্ড যাচাই: bcrypt (নতুন) / SHA-256 (পুরনো) / প্লেইন (সিড) ----
function erp_is_bcrypt($s) {
    return is_string($s) && preg_match('/^\$2[ayb]\$/', $s) === 1;
}
function erp_password_matches($plain, $stored) {
    if ($stored === '' || $stored === null) return false;
    $plain = (string)$plain;
    if (erp_is_bcrypt($stored)) return password_verify($plain, $stored);
    if (is_string($stored) && preg_match('/^[0-9a-f]{64}$/', $stored)) {
        return hash_equals($stored, hash('sha256', $plain));
    }
    return hash_equals((string)$stored, $plain);
}

// ---- ব্যবহারকারী (erp_v16_users): {id, name, department, passwordHash, active,
//      failedAttempts, lockedUntil} — passwordHash কখনো ব্রাউজারে যায় না। ----
function erp_users_list($pdo) {
    $raw = erp_db_get($pdo, 'erp_v16_users');
    $list = $raw ? json_decode($raw, true) : null;
    return is_array($list) ? array_values($list) : [];
}
function erp_users_save($pdo, $list) {
    erp_db_set($pdo, 'erp_v16_users', json_encode(array_values($list), JSON_UNESCAPED_UNICODE));
}
function erp_user_is_locked($u) {
    return isset($u['lockedUntil']) && (int)$u['lockedUntil'] > time();
}
function erp_user_public($u) {
    return [
        'id' => (string)($u['id'] ?? ''),
        'name' => (string)($u['name'] ?? ''),
        'department' => (string)($u['department'] ?? ''),
        'active' => !empty($u['active']),
        'locked' => erp_user_is_locked($u),
    ];
}
function erp_find_admin_user($pdo) {
    foreach (erp_users_list($pdo) as $u) {
        if (is_array($u) && ($u['department'] ?? '') === 'admin') return $u;
    }
    return null;
}
// পুরনো রোল-PIN থেকে অ্যাডমিন মাইগ্রেশন: প্রথম অ্যাডমিন লগইনেই পুরনো
// SHA-256 হ্যাশ মিললে অ্যাডমিন ব্যবহারকারী বানিয়ে bcrypt-এ বদলে নেওয়া হয়।
// নতুন ডাটাবেসে (কোনো পুরনো হ্যাশ নেই) অ্যাডমিন বানানো হয় ডিফল্ট 1234 দিয়ে।
function erp_ensure_admin_user($pdo, $password) {
    $admin = erp_find_admin_user($pdo);
    if ($admin !== null) return $admin;
    $raw = erp_db_get($pdo, 'erp_v16_role_passwords');
    $pwds = $raw ? json_decode($raw, true) : null;
    $stored = is_array($pwds) ? ($pwds['admin'] ?? null) : null;
    if ($stored === null || $stored === '') {
        // নতুন ডাটাবেস: ডিফল্ট অ্যাডমিন (প্রথম লগইনের পর বদলাতে হবে)।
        $admin = ['id' => ERP_ADMIN_ID, 'name' => ERP_ADMIN_ID, 'department' => 'admin',
                  'passwordHash' => password_hash('1234', PASSWORD_DEFAULT),
                  'active' => true, 'failedAttempts' => 0, 'lockedUntil' => 0];
        $users = erp_users_list($pdo);
        $users[] = $admin;
        erp_users_save($pdo, $users);
        return $admin;
    }
    if (!erp_password_matches($password, $stored)) return null;
    $admin = ['id' => ERP_ADMIN_ID, 'name' => ERP_ADMIN_ID, 'department' => 'admin',
              'passwordHash' => password_hash((string)$password, PASSWORD_DEFAULT),
              'active' => true, 'failedAttempts' => 0, 'lockedUntil' => 0];
    $users = erp_users_list($pdo);
    $users[] = $admin;
    erp_users_save($pdo, $users);
    return $admin;
}
function erp_update_user($pdo, $user) {
    $users = erp_users_list($pdo);
    foreach ($users as &$u) {
        if (is_array($u) && (string)($u['id'] ?? '') === (string)$user['id']) { $u = $user; break; }
    }
    unset($u);
    erp_users_save($pdo, $users);
}
// কার্যকলাপের লগে সার্ভার-থেকে লেখা (লগইন সফল/ব্যর্থ) — একই ব্যর্থ
// লগইন ৫ মিনিটের মধ্যে আবার এলে লগে ডুপ্লিকেট জমে না।
function erp_audit_append($pdo, $userName, $department, $action, $detail) {
    $raw = erp_db_get($pdo, 'erp_v15_audit_log');
    $log = $raw ? json_decode($raw, true) : null;
    if (!is_array($log)) $log = [];
    $now = time();
    if (!empty($log) && is_array($log[0]) && ($log[0]['action'] ?? '') === $action
        && ($log[0]['userName'] ?? '') === $userName
        && isset($log[0]['time']) && ($now - strtotime((string)$log[0]['time'])) < 300) {
        return;
    }
    array_unshift($log, ['time' => date('Y-m-d H:i', $now), 'userName' => (string)$userName,
                         'department' => (string)$department, 'action' => (string)$action,
                         'detail' => (string)$detail]);
    if (count($log) > 500) $log = array_slice($log, 0, 500);
    erp_db_set($pdo, 'erp_v15_audit_log', json_encode($log, JSON_UNESCAPED_UNICODE));
}
function erp_doctors_list($pdo) {
    $raw = erp_db_get($pdo, 'erp_v16_doctors');
    $list = $raw ? json_decode($raw, true) : null;
    return is_array($list) ? $list : [];
}
function erp_save_doctors_list($pdo, $list) {
    erp_db_set($pdo, 'erp_v16_doctors', json_encode($list, JSON_UNESCAPED_UNICODE));
}

// ---- সেশন: ব্যবহারকারী (id + নাম + ডিপার্টমেন্ট/রোল) ----
function erp_session_user() {
    return isset($_SESSION['erp_user']) && is_array($_SESSION['erp_user']) ? $_SESSION['erp_user'] : null;
}
function erp_require_login() {
    $u = erp_session_user();
    if ($u === null) {
        respond(["status" => "error", "message" => "লগইন করুন", "code" => "unauthorized"], 401);
    }
    $last = isset($_SESSION['erp_last_activity']) ? (int)$_SESSION['erp_last_activity'] : 0;
    if ($last > 0 && (time() - $last) > ERP_IDLE_SECONDS) {
        $_SESSION = [];
        if (session_id() !== '') session_destroy();
        respond(["status" => "error", "message" => "অলসতার কারণে লগআউট হয়েছে — আবার লগইন করুন", "code" => "session_expired"], 401);
    }
    $_SESSION['erp_last_activity'] = time();
    return $u;
}
function erp_require_admin() {
    $u = erp_require_login();
    if (($u['role'] ?? '') !== 'admin') {
        respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
    }
    return $u;
}
// অচেনা অ্যাকাউন্টে বারবার ভুল চেষ্টা ঠেকাতে সেশন-ভিত্তিক থ্রটল
// (অ্যাকাউন্ট চেনা গেলে per-account লকআউটই যথেষ্ট)।
function erp_throttle_locked() {
    $until = isset($_SESSION['erp_login_lock_until']) ? (int)$_SESSION['erp_login_lock_until'] : 0;
    return $until > time();
}
function erp_throttle_fail() {
    $n = isset($_SESSION['erp_login_attempts']) ? (int)$_SESSION['erp_login_attempts'] + 1 : 1;
    $_SESSION['erp_login_attempts'] = $n;
    if ($n >= ERP_LOCK_ATTEMPTS) {
        $_SESSION['erp_login_lock_until'] = time() + ERP_LOCK_SECONDS;
        $_SESSION['erp_login_attempts'] = 0;
    }
}
function erp_login_ok($user, $role) {
    $_SESSION['erp_user'] = ['id' => (string)$user['id'], 'name' => (string)$user['name'],
                             'department' => (string)$user['department'], 'role' => $role];
    $_SESSION['erp_login_at'] = time();
    $_SESSION['erp_last_activity'] = time();
    $_SESSION['erp_login_attempts'] = 0;
    unset($_SESSION['erp_login_lock_until']);
}

$action = $_GET['action'] ?? 'load';

// ---------- action=users-public: নামের তালিকা (হ্যাশ ছাড়া, লগইন লাগে না) ----------
if ($action === 'users-public') {
    $out = [];
    foreach (erp_users_list($pdo) as $u) {
        if (!is_array($u) || empty($u['active'])) continue;
        if (($u['department'] ?? '') === 'admin') continue; // অ্যাডমিন নামের তালিকায় আসে না
        $out[] = erp_user_public($u);
    }
    respond(["status" => "success", "users" => $out]);
}

// ---------- action=login: ডিপার্টমেন্ট + নাম/অ্যাডমিন-আইডি + পাসওয়ার্ড → সেশন ----------
if ($action === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    if (erp_throttle_locked()) {
        respond(["status" => "error", "message" => "অনেকবার ভুল পাসওয়ার্ড দেওয়া হয়েছে — ১৫ মিনিট পর আবার চেষ্টা করুন", "code" => "locked"], 429);
    }
    $body = json_decode(file_get_contents('php://input'), true);
    $dept = is_array($body) ? (string)($body['department'] ?? '') : '';
    $name = is_array($body) ? trim((string)($body['name'] ?? '')) : '';
    $password = is_array($body) ? (string)($body['password'] ?? '') : '';
    $depts = ['admin', 'doctor', 'reception', 'pharmacy', 'lab', 'pathology']; // v5.3.28: প্যাথোলজি ডিপার্টমেন্ট যোগ
    if (!in_array($dept, $depts, true) || $name === '' || $password === '') {
        erp_throttle_fail();
        respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 401);
    }
    $user = null;
    if ($dept === 'admin') {
        // অ্যাডমিন: নামের বদলে স্থির আইডি 'admin' + পাসওয়ার্ড।
        if ($name !== ERP_ADMIN_ID) {
            erp_throttle_fail();
            respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 401);
        }
        $user = erp_ensure_admin_user($pdo, $password);
        if ($user === null) {
            erp_throttle_fail();
            respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 401);
        }
    } else {
        foreach (erp_users_list($pdo) as $u) {
            if (is_array($u) && ($u['department'] ?? '') === $dept && !empty($u['active'])
                && trim((string)($u['name'] ?? '')) === $name) { $user = $u; break; }
        }
        if ($user === null) {
            erp_throttle_fail();
            respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 401);
        }
    }
    $stored = (string)($user['passwordHash'] ?? '');
    if (erp_user_is_locked($user)) {
        respond(["status" => "error", "message" => "এই অ্যাকাউন্ট লক আছে — ১৫ মিনিট পর আবার চেষ্টা করুন", "code" => "locked"], 429);
    }
    if ($stored === '' || !password_verify($password, $stored)) {
        $user['failedAttempts'] = (int)($user['failedAttempts'] ?? 0) + 1;
        if ($user['failedAttempts'] >= ERP_LOCK_ATTEMPTS) {
            $user['lockedUntil'] = time() + ERP_LOCK_SECONDS;
            $user['failedAttempts'] = 0;
        }
        erp_update_user($pdo, $user);
        erp_audit_append($pdo, (string)$user['name'], $dept, 'লগইন ব্যর্থ', '');
        respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 401);
    }
    $user['failedAttempts'] = 0;
    $user['lockedUntil'] = 0;
    erp_update_user($pdo, $user);
    $role = ($dept === 'admin') ? 'admin' : $dept;
    erp_login_ok($user, $role);
    erp_audit_append($pdo, (string)$user['name'], $dept, 'লগইন', '');
    respond(["status" => "success", "role" => $role, "userName" => (string)$user['name'], "department" => $dept]);
}

// ---------- action=logout: সেশন মুছে ফেলা ----------
if ($action === 'logout') {
    $_SESSION = [];
    if (session_id() !== '') session_destroy();
    respond(["status" => "success"]);
}

// ---------- action=load: লগইন করা ব্যবহারকারীই শুধু ডেটা পাবে ----------
if ($action === 'load') {
    $u = erp_require_login();
    $rows = $pdo->query("SELECT state_key, state_value FROM app_state")->fetchAll();
    $state = [];
    foreach ($rows as $r) $state[$r['state_key']] = $r['state_value'];
    // পাসওয়ার্ডের key ও ব্যবহারকারীর হ্যাশ কখনোই ব্রাউজারে ফেরত দেওয়া হয় না।
    unset($state['erp_v16_role_passwords']);
    if (isset($state['erp_v16_users'])) {
        $users = json_decode($state['erp_v16_users'], true);
        if (is_array($users)) {
            $state['erp_v16_users'] = json_encode(array_map('erp_user_public', $users), JSON_UNESCAPED_UNICODE);
        } else {
            $state['erp_v16_users'] = '[]';
        }
    }
    respond(["status" => "success", "state" => $state, "role" => $u['role'],
             "userName" => $u['name'], "department" => $u['department']]);
}

// ---------- লেখার অনুমতি (allowlist): কোন রোল কোন key বদলাতে পারবে ----------
// শুধু বদলে যাওয়া key যাচাই হয় — অপরিবর্তিত key (পুরো স্টেট একসাথে সেভ হলে)
// বাধা দেয় না, যাতে সাধারণ সেভ চলতে থাকে।
$ERP_WRITE_ALLOW = [
    'admin' => '*',
    'reception' => ['erp_v15_patients', 'erp_v15_discharged', 'erp_v15_labs', 'erp_v15_pharmacy_sales', 'erp_v15_beds', 'erp_v15_lab_catalog', 'erp_v16_doctors'],
    'lab' => ['erp_v15_labs', 'erp_v15_lab_catalog', 'erp_v16_doctors'],
    'pathology' => ['erp_v15_labs', 'erp_v15_lab_catalog', 'erp_v16_doctors'], // v5.3.28: প্যাথোলজি = ল্যাবের সমান অনুমতি
    'doctor' => ['erp_v15_prescriptions', 'erp_v15_rx_meds'],
    'pharmacy' => ['erp_v15_pharmacy_sales', 'erp_v15_medicines'],
];
function erp_json_arr($s) {
    if (!is_string($s)) return null;
    $v = json_decode($s, true);
    return is_array($v) ? $v : null;
}
function erp_index_by_id($arr) {
    $out = [];
    foreach ((array)$arr as $it) {
        if (is_array($it) && isset($it['id'])) $out[(string)$it['id']] = $it;
        elseif (is_array($it) && isset($it['bill_no'])) $out[(string)$it['bill_no']] = $it;
    }
    return $out;
}
// ল্যাব মেমোর বিল-সংক্রান্ত অংশ (রেজাল্ট বাদে): এটা বদলালে ল্যাব রোলের সেভ বাতিল।
function erp_lab_billing_view($memo) {
    $m = is_array($memo) ? $memo : [];
    unset($m['result']);
    if (isset($m['items']) && is_array($m['items'])) {
        // v5.3.28: item.results-ও রেজাল্ট-মাত্র — বিল যাচাইয়ে ধরা হয় না,
        // নইলে ল্যাব/প্যাথোলজির শুধু-রেজাল্ট সেভ 403 খেত।
        foreach ($m['items'] as &$it) { if (is_array($it)) { unset($it['res']); unset($it['results']); } }
        unset($it);
    }
    return $m;
}
function erp_labs_billing_changed($storedJson, $newJson) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($old === null || $new === null) return true;
    if (count($old) !== count($new)) return true;
    foreach (array_keys($new) as $id) { if (!isset($old[$id])) return true; }
    foreach (array_keys($old) as $id) { if (!isset($new[$id])) return true; }
    foreach ($new as $id => $memo) {
        if (json_encode(erp_lab_billing_view($memo)) !== json_encode(erp_lab_billing_view($old[$id]))) return true;
    }
    return false;
}
// ওষুধের দাম বদলালে ফার্মেসি রোলের সেভ বাতিল (স্টক/মেয়াদ বদলানো যাবে)।
function erp_medicines_price_changed($storedJson, $newJson) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($old === null || $new === null) return true;
    if (count($old) !== count($new)) return true;
    foreach ($new as $id => $med) {
        if (!isset($old[$id])) return true;
        $o = $old[$id];
        foreach (['price', 'pricePerPiece', 'boxTotal', 'stripsPerBox', 'name', 'generic', 'company', 'barcode'] as $f) {
            if ((string)($med[$f] ?? '') !== (string)($o[$f] ?? '')) return true;
        }
    }
    return false;
}
// কেবিনের রেট/ধরন বদলালে রিসেপশন রোলের সেভ বাতিল (ভর্তি তথ্য বদলানো যাবে)।
function erp_beds_rate_changed($storedJson, $newJson) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($old === null || $new === null) return true;
    if (count($old) !== count($new)) return true;
    foreach ($new as $id => $bed) {
        if (!isset($old[$id])) return true;
        $o = $old[$id];
        foreach (['rate', 'type', 'name', 'floor'] as $f) {
            if ((string)($bed[$f] ?? '') !== (string)($o[$f] ?? '')) return true;
        }
    }
    return false;
}
// v5.3.24: শুধু-যোগ (only-added) যাচাই — ল্যাব/রিসেপশন ক্যাটালগে নতুন
// টেস্ট ও ডাক্তার তালিকায় নতুন ডাক্তার যোগ করতে পারে, কিন্তু পুরনো
// রেকর্ডের তুলনীয় ফিল্ড বদলাতে বা রেকর্ড মুছতে পারে না। নতুন id
// থাকলে ঠিক আছে; পুরনো id না থাকলে বা তার ফিল্ড বদলে গেলে violation।
// (ডাক্তারের dateCounts তুলনা করা হয় না — সিরিয়াল নিলে রিসেপশনের
// সেভেই ওটা বাড়ে, সেটা বৈধ পরিবর্তন।)
function erp_list_only_added($storedJson, $newJson, $fields) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($old === null || $new === null) return true;
    foreach ($old as $id => $rec) {
        if (!isset($new[$id])) return true;
        foreach ((array)$fields as $f) {
            if ((string)($new[$id][$f] ?? '') !== (string)($rec[$f] ?? '')) return true;
        }
    }
    return false;
}
// v5.3.28: ক্যাটালগে ফরম্যাট (dept/type/params) বদল — শুধু অ্যাডমিন।
// নন-অ্যাডমিন নতুন রেকর্ডে dept/type/params দিলে বা পুরনো রেকর্ডের
// ফরম্যাট বদলালে true। (শুধু নাম/ফি/defaultResult-এর only-added যাচাই
// এই ফিল্ডগুলো ধরে না, তাই আলাদা যাচাই লাগে। অ্যাডমিন আগে সেভ করা
// ফরম্যাট অপরিবর্তিত রেখে সেভ করলে false — ভুল 403 হয় না।)
function erp_lab_catalog_format_changed($storedJson, $newJson) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($old === null || $new === null) return true;
    foreach ($new as $id => $rec) {
        if (!is_array($rec)) continue;
        if (!isset($old[$id])) {
            if (isset($rec['dept']) || isset($rec['type']) || isset($rec['params'])) return true;
            continue;
        }
        foreach (['dept', 'type', 'params'] as $f) {
            if (json_encode($rec[$f] ?? null) !== json_encode($old[$id][$f] ?? null)) return true;
        }
    }
    return false;
}
// সর্বোচ্চ ছাড় (%): সেটিংস থেকে, না থাকলে ১০।
function erp_max_discount_percent($pdo) {
    $raw = erp_db_get($pdo, 'erp_v15_settings');
    $s = $raw ? json_decode($raw, true) : null;
    $v = is_array($s) ? (float)($s['maxDiscountPercent'] ?? 10) : 10;
    if (!is_finite($v) || $v < 0) $v = 10;
    if ($v > 100) $v = 100;
    return $v;
}
// ডিসচার্জের সর্বোচ্চ ছাড় (টাকা): সেটিংস থেকে, না থাকলে ৫০০।
function erp_max_discharge_discount_tk($pdo) {
    $raw = erp_db_get($pdo, 'erp_v15_settings');
    $s = $raw ? json_decode($raw, true) : null;
    $v = is_array($s) ? (float)($s['maxDischargeDiscountTk'] ?? 500) : 500;
    if (!is_finite($v) || $v < 0) $v = 500;
    return $v;
}
// বদলে যাওয়া মেমো/বিক্রিতে ছাড় সীমার বেশি কি না।
function erp_labs_discount_violation($storedJson, $newJson, $maxPct) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($new === null) return false;
    foreach ($new as $id => $memo) {
        if (isset($old[$id]) && json_encode($memo) === json_encode($old[$id])) continue; // অপরিবর্তিত মেমো — পুরনো ছাড় ধরা হবে না
        $gross = 0;
        if (isset($memo['subtotal'])) $gross = (float)$memo['subtotal'];
        elseif (isset($memo['items']) && is_array($memo['items'])) {
            foreach ($memo['items'] as $it) $gross += (float)($it['fee'] ?? 0);
        } else $gross = (float)($memo['fee'] ?? 0) + (float)($memo['disc'] ?? $memo['discount'] ?? 0);
        if ($gross <= 0) continue;
        $cap = $gross * $maxPct / 100;
        if (isset($memo['discType']) && $memo['discType'] === 'pct' && isset($memo['discValue'])) {
            if ((float)$memo['discValue'] > $maxPct + 0.001) return true;
        }
        $discAmt = (float)($memo['disc'] ?? $memo['discount'] ?? 0);
        if ($discAmt > $cap + 0.01) return true;
    }
    return false;
}
function erp_sales_discount_violation($storedJson, $newJson, $maxPct) {
    $old = erp_index_by_id(erp_json_arr($storedJson));
    $new = erp_index_by_id(erp_json_arr($newJson));
    if ($new === null) return false;
    foreach ($new as $id => $sale) {
        if (isset($old[$id]) && json_encode($sale) === json_encode($old[$id])) continue;
        $sub = (float)($sale['subtotal'] ?? 0);
        if ($sub <= 0) {
            if (isset($sale['items']) && is_array($sale['items'])) {
                foreach ($sale['items'] as $it) $sub += (float)($it['sub'] ?? ((float)($it['price'] ?? 0) * (float)($it['qty'] ?? 0)));
            }
        }
        if ($sub <= 0) continue;
        $disc = (float)($sale['discount'] ?? 0);
        if ($disc > $sub * $maxPct / 100 + 0.01) return true;
    }
    return false;
}
// বদলে যাওয়া ডিসচার্জ বিলে ছাড় সীমার (টাকা) বেশি কি না। ডিসচার্জ রেকর্ডের
// id নেই — disNo দিয়ে মেলানো হয়; অপরিবর্তিত পুরনো রেকর্ড ধরা হবে না।
function erp_discharge_discount_violation($storedJson, $newJson, $maxTk) {
    $old = erp_json_arr($storedJson);
    $new = erp_json_arr($newJson);
    if (!is_array($new)) return false;
    $oldByNo = [];
    if (is_array($old)) foreach ($old as $r) {
        if (is_array($r) && isset($r['disNo'])) $oldByNo[(string)$r['disNo']] = $r;
    }
    foreach ($new as $rec) {
        if (!is_array($rec) || !isset($rec['disNo'])) continue;
        $no = (string)$rec['disNo'];
        if (isset($oldByNo[$no]) && json_encode($rec) === json_encode($oldByNo[$no])) continue;
        if ((float)($rec['discount'] ?? 0) > $maxTk + 0.01) return true;
    }
    return false;
}
// v5.3.26: পুরনো ডিসচার্জ রেকর্ডের ছাড়/মোট বদলানো বা রেকর্ড মোছা —
// নন-অ্যাডমিনের জন্য নিষেধ (নতুন রেকর্ড যোগ করা — রিলিজ — চলবে)।
// রেকর্ডের id নেই, disNo দিয়ে মেলানো হয়।
function erp_discharged_edit_removed($storedJson, $newJson) {
    $old = erp_json_arr($storedJson);
    $new = erp_json_arr($newJson);
    if (!is_array($new)) return false;
    $oldByNo = [];
    if (is_array($old)) foreach ($old as $r) {
        if (is_array($r) && isset($r['disNo'])) $oldByNo[(string)$r['disNo']] = $r;
    }
    $newByNo = [];
    foreach ($new as $rec) {
        if (is_array($rec) && isset($rec['disNo'])) $newByNo[(string)$rec['disNo']] = $rec;
    }
    foreach ($oldByNo as $no => $rec) {
        if (!isset($newByNo[$no])) return true; // রেকর্ড মোছা হয়েছে
        foreach (['discount', 'totalCleared'] as $f) {
            if ((string)($newByNo[$no][$f] ?? '') !== (string)($rec[$f] ?? '')) return true;
        }
    }
    return false;
}
// v5.3.27: নতুন ডিসচার্জ রেকর্ডে বকেয়া (balanceAfter > 0) থাকলে true —
// বকেয়া রেখে ডিসচার্জ করা যাবে না। রেকর্ডের id নেই, disNo দিয়ে মেলানো হয়;
// পুরনো রেকর্ড (Feature A এডিট) ধরা হয় না।
function erp_discharged_due_remaining($storedJson, $newJson) {
    $old = erp_json_arr($storedJson);
    $new = erp_json_arr($newJson);
    if (!is_array($new)) return false;
    $oldByNo = [];
    if (is_array($old)) foreach ($old as $r) {
        if (is_array($r) && isset($r['disNo'])) $oldByNo[(string)$r['disNo']] = $r;
    }
    foreach ($new as $rec) {
        if (!is_array($rec) || !isset($rec['disNo'])) continue;
        if (isset($oldByNo[(string)$rec['disNo']])) continue; // পুরনো রেকর্ড — এডিট, এই নিয়ম নয়
        if ((float)($rec['balanceAfter'] ?? 0) > 0.01) return true;
    }
    return false;
}
// v5.3.25: অডিট লগে শুধু নতুন এন্ট্রি যোগ করা যাবে — পুরনো এন্ট্রি মোছা বা
// বদলানো যাবে না। ক্লায়েন্ট unshift করে (নতুন এন্ট্রি সামনে) আর ৫০০-এ
// কেটে ফেলে, তাই লেজের এন্ট্রি ৫০০-এ পৌঁছালে ঝরে যাওয়া বৈধ; মাঝখান
// থেকে মোছা বা বদলানো বৈধ নয়। true = violation (শুধু-যোগ নয়)।
function erp_audit_only_appended($storedJson, $newJson) {
    $old = erp_json_arr($storedJson);
    if ($old === null) $old = [];
    $new = erp_json_arr($newJson);
    if (!is_array($new)) return true;
    $n = count($new);
    $m = count($old);
    $j = 0;
    for ($i = 0; $i < $m; $i++) {
        $enc = json_encode($old[$i]);
        $foundAt = -1;
        for ($k = $j; $k < $n; $k++) {
            if (json_encode($new[$k]) === $enc) { $foundAt = $k; break; }
        }
        if ($foundAt < 0) {
            // $old[$i] নেই — বৈধ শুধু যদি এখান থেকে বাকি সব $old এন্ট্রিও
            // না থাকে (লেজ ঝরে যাওয়া) আর নতুন তালিকা ৫০০-এর cap-এ থাকে।
            if ($n < 500) return true;
            for ($t = $i + 1; $t < $m; $t++) {
                $enc2 = json_encode($old[$t]);
                for ($k = $j; $k < $n; $k++) {
                    if (json_encode($new[$k]) === $enc2) return true;
                }
            }
            return false;
        }
        $j = $foundAt + 1;
    }
    return false;
}

// ---------- action=save: লগইন + allowlist + ছাড় যাচাই করে তারপর লেখা ----------
if ($action === 'save') {
    $u = erp_require_login();
    $role = $u['role'];
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 10 * 1024 * 1024) respond(["status" => "error", "message" => "ডাটা অনেক বড়"], 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) respond(["status" => "error", "message" => "Invalid JSON"], 400);

    // রিসেট প্রজন্ম (generation) যাচাই: সার্ভারে gen থাকলে শুধু সেই gen-এর সেভই চলবে।
    $storedGen = null;
    $grow = $pdo->query("SELECT state_value FROM app_state WHERE state_key = 'erp_reset_gen'")->fetch();
    if ($grow) $storedGen = (string)$grow['state_value'];
    $clientGen = isset($body['erp_reset_gen']) ? (string)$body['erp_reset_gen'] : null;
    unset($body['erp_reset_gen']);
    if ($storedGen !== null && $storedGen !== '' && ($clientGen === null || !hash_equals($storedGen, $clientGen))) {
        respond(["status" => "error", "message" => "stale", "code" => "stale_gen"], 409);
    }

    // পাসওয়ার্ডের key সেভ দিয়ে লেখা যাবে না — পাসওয়ার্ড বদলায় শুধু change-password।
    if (array_key_exists('erp_v16_role_passwords', $body)) {
        respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
    }

    // যাচাই (সব key আগে যাচাই, তারপর লেখা — আংশিক লেখা হবে না)।
    $maxPct = erp_max_discount_percent($pdo);
    $maxDisTk = erp_max_discharge_discount_tk($pdo);
    $allowed = $ERP_WRITE_ALLOW[$role] ?? [];
    $isAdmin = ($role === 'admin');
    $storedVals = [];
    if (!$isAdmin && count($body)) {
        $keys = array_keys($body);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $pdo->prepare("SELECT state_key, state_value FROM app_state WHERE state_key IN ($placeholders)");
        $stmt->execute($keys);
        foreach ($stmt->fetchAll() as $r) $storedVals[$r['state_key']] = (string)$r['state_value'];
    }
    foreach ($body as $key => $value) {
        if (!is_string($key) || !preg_match('/^erp_[A-Za-z0-9_]{1,90}$/', $key)) continue;
        $newRaw = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($isAdmin) continue;
        $inAllow = in_array($key, $allowed, true);
        $changed = !array_key_exists($key, $storedVals) || $storedVals[$key] !== $newRaw;
        // v5.3.25: অডিট লগ — শুধু-যোগ (append-only)। রিসেপশন/ল্যাবের কাজ
        // (ল্যাব বাকি আদায় ইত্যাদি) অডিট এন্ট্রি যোগ করে; v5.3.17 থেকে এই
        // key কোনো নন-অ্যাডমিন allowlist-এ ছিল না বলে তাদের সেভ 403 হতো
        // ("এই পরিবর্তনের অনুমতি নেই") আর লোকাল পেমেন্ট ফিরিয়ে নেওয়া হতো।
        // v5.3.24-এ প্রথম ধরা পড়ে — তখন মনে হয়েছিল only-added যাচাইয়ের
        // দোষ, কিন্তু আসল কারণ এটাই (ল্যাব পেমেন্টে 'বাকি আদায়' এন্ট্রি যোগ হয়)।
        if ($key === 'erp_v15_audit_log' && $changed) {
            if (erp_audit_only_appended($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
            continue;
        }
        if (!$inAllow) {
            if ($changed) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
            continue;
        }
        // অনুমতিপ্রাপ্ত key-তেও বিল-সংক্রান্ত ফিল্ডের যাচাই:
        $storedRaw = $storedVals[$key] ?? null;
        if ($key === 'erp_v15_labs' && ($role === 'lab' || $role === 'pathology') && $storedRaw !== null && $newRaw !== $storedRaw) { // v5.3.28: প্যাথোলজিও ল্যাবের মতো
            if (erp_labs_billing_changed($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
        }
        if ($key === 'erp_v15_medicines' && $role === 'pharmacy' && $storedRaw !== null && $newRaw !== $storedRaw) {
            if (erp_medicines_price_changed($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
        }
        if ($key === 'erp_v15_beds' && $role === 'reception' && $storedRaw !== null && $newRaw !== $storedRaw) {
            if (erp_beds_rate_changed($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
        }
        // v5.3.24: ক্যাটালগে শুধু নতুন টেস্ট যোগ করা যাবে (দাম বদল/মোছা নয়)।
        if ($key === 'erp_v15_lab_catalog' && $storedRaw !== null && $newRaw !== $storedRaw) {
            if (erp_list_only_added($storedRaw, $newRaw, ['name', 'fee', 'defaultResult'])) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
            // v5.3.28: ফরম্যাট (dept/type/params) বদল শুধু অ্যাডমিনের।
            if (erp_lab_catalog_format_changed($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
        }
        // v5.3.24: ডাক্তার তালিকায় শুধু নতুন ডাক্তার যোগ করা যাবে (পুরনো তথ্য বদল/মোছা নয়)।
        // v5.3.25: 'password' তুলনায় নেই — ব্রাউজার hash-পাসওয়ার্ড ছেঁটে ফেলে
        // (erpApplyServerState), আর সার্ভার নিচে পুরনো পাসওয়ার্ডই রাখে; তাই
        // password তুলনা করলে প্রত্যেক নন-অ্যাডমিন সেভ ভুল করে 403 হতো।
        if ($key === 'erp_v16_doctors' && $storedRaw !== null && $newRaw !== $storedRaw) {
            if (erp_list_only_added($storedRaw, $newRaw, ['name', 'spec', 'room', 'fee', 'docShare'])) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "forbidden_key"], 403);
            }
        }
        // ছাড়ের সীমা (বদলে যাওয়া মেমো/বিক্রি):
        if ($key === 'erp_v15_labs' && $newRaw !== $storedRaw) {
            if (erp_labs_discount_violation($storedRaw, $newRaw, $maxPct)) {
                respond(["status" => "error", "message" => "ছাড় সর্বোচ্চ সীমার বেশি", "code" => "discount_over_max"], 403);
            }
        }
        if ($key === 'erp_v15_pharmacy_sales' && $newRaw !== $storedRaw) {
            if (erp_sales_discount_violation($storedRaw, $newRaw, $maxPct)) {
                respond(["status" => "error", "message" => "ছাড় সর্বোচ্চ সীমার বেশি", "code" => "discount_over_max"], 403);
            }
        }
        if ($key === 'erp_v15_discharged' && $newRaw !== $storedRaw) {
            if (erp_discharge_discount_violation($storedRaw, $newRaw, $maxDisTk)) {
                respond(["status" => "error", "message" => "ডিসচার্জ ছাড় সর্বোচ্চ সীমার বেশি", "code" => "discount_over_max"], 403);
            }
        }
        // v5.3.26: নন-অ্যাডমিন পুরনো ডিসচার্জ রেকর্ডের ছাড়/মোট বদলাতে বা
        // রেকর্ড মুছতে পারবে না (নতুন রেকর্ড যোগ করা — রিলিজ — চলবে)।
        if ($key === 'erp_v15_discharged' && $storedRaw !== null && $newRaw !== $storedRaw) {
            if (erp_discharged_edit_removed($storedRaw, $newRaw)) {
                respond(["status" => "error", "message" => "এই পরিবর্তনের অনুমতি নেই", "code" => "discharged_edit_forbidden"], 403);
            }
        }
    }

    // v5.3.27: বকেয়া (ডিউ) রেখে ডিসচার্জ করা যাবে না — নতুন রেকর্ডে balanceAfter > 0
    // হলে 403। ব্যবসায়িক নিয়ম, অনুমতি নয় — অ্যাডমিনসহ সব রোলের জন্য প্রযোজ্য,
    // তাই উপরের লুপের বাইরে (লুপটি অ্যাডমিনের জন্য continue করে)।
    // শুধু নতুন রেকর্ড যোগে (রিলিজ) প্রযোজ্য; পুরনো রেকর্ডের এডিটে নয়।
    if (isset($body['erp_v15_discharged'])) {
        $storedDisRaw = erp_db_get($pdo, 'erp_v15_discharged');
        $newDisRaw = is_string($body['erp_v15_discharged']) ? $body['erp_v15_discharged'] : json_encode($body['erp_v15_discharged'], JSON_UNESCAPED_UNICODE);
        if (erp_discharged_due_remaining($storedDisRaw, $newDisRaw)) {
            respond(["status" => "error", "message" => "বকেয়া থাকায় ডিসচার্জ করা যাবে না — পুরো বিল পরিশোধ করুন", "code" => "discharge_due_remaining"], 403);
        }
    }

    // ডাক্তারের পাসওয়ার্ড সংরক্ষণ: ব্রাউজারে পাসওয়ার্ড রাখা হয় না, তাই
    // ক্লায়েন্ট পাসওয়ার্ড ছাড়া ডাক্তার তালিকা পাঠালে সার্ভারের পুরনো
    // পাসওয়ার্ডই থাকবে (নইলে ডাক্তারদের লগইন ভেঙে যেত)।
    if (isset($body['erp_v16_doctors'])) {
        $storedDocs = erp_doctors_list($pdo);
        $storedById = [];
        foreach ($storedDocs as $d) { if (isset($d['id'])) $storedById[(string)$d['id']] = $d; }
        $incoming = is_string($body['erp_v16_doctors']) ? json_decode($body['erp_v16_doctors'], true) : $body['erp_v16_doctors'];
        if (is_array($incoming)) {
            foreach ($incoming as &$d) {
                if (is_array($d) && isset($d['id']) && isset($storedById[(string)$d['id']])) {
                    if (!$isAdmin) {
                        // v5.3.25: অ্যাডমিন ছাড়া কেউ ডাক্তারের পাসওয়ার্ড বদলাতে
                        // পারবে না — সার্ভারেরটাই থাকবে (খালি পাঠালেও, ভরা পাঠালেও)।
                        $d['password'] = $storedById[(string)$d['id']]['password'] ?? null;
                    } elseif (empty($d['password']) && !empty($storedById[(string)$d['id']]['password'])) {
                        $d['password'] = $storedById[(string)$d['id']]['password'];
                    }
                }
            }
            unset($d);
            $body['erp_v16_doctors'] = json_encode($incoming, JSON_UNESCAPED_UNICODE);
        }
    }

    // ব্যবহারকারীর পাসওয়ার্ড-হ্যাশ সংরক্ষণ: ব্রাউজারে হ্যাশ থাকে না, তাই
    // ক্লায়েন্ট হ্যাশ ছাড়া ব্যবহারকারী তালিকা পাঠালে সার্ভারের পুরনো
    // হ্যাশ + লক তথ্যই থাকবে; অ্যাডমিন রেকর্ড সেভ দিয়ে বানানো যাবে না।
    if (isset($body['erp_v16_users'])) {
        $storedUsers = erp_users_list($pdo);
        $storedById = [];
        foreach ($storedUsers as $d) { if (isset($d['id'])) $storedById[(string)$d['id']] = $d; }
        $incoming = is_string($body['erp_v16_users']) ? json_decode($body['erp_v16_users'], true) : $body['erp_v16_users'];
        if (is_array($incoming)) {
            $clean = [];
            foreach ($incoming as $d) {
                if (!is_array($d) || !isset($d['id'])) continue;
                if (($d['department'] ?? '') === 'admin' && !isset($storedById[(string)$d['id']])) continue;
                $row = ['id' => (string)$d['id'], 'name' => (string)($d['name'] ?? ''),
                        'department' => (string)($d['department'] ?? ''),
                        'active' => !empty($d['active']),
                        'passwordHash' => '', 'failedAttempts' => 0, 'lockedUntil' => 0];
                if (isset($storedById[(string)$d['id']])) {
                    $row['passwordHash'] = (string)($storedById[(string)$d['id']]['passwordHash'] ?? '');
                    $row['failedAttempts'] = (int)($storedById[(string)$d['id']]['failedAttempts'] ?? 0);
                    $row['lockedUntil'] = (int)($storedById[(string)$d['id']]['lockedUntil'] ?? 0);
                }
                $clean[] = $row;
            }
            $body['erp_v16_users'] = json_encode($clean, JSON_UNESCAPED_UNICODE);
        }
    }

    $stmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES (?, ?)
                           ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $saved = 0;
    foreach ($body as $key => $value) {
        // শুধু সফটওয়্যারের নিজের key (erp_...) সেভ হবে
        if (!is_string($key) || !preg_match('/^erp_[A-Za-z0-9_]{1,90}$/', $key)) continue;
        if (!is_string($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        if (strlen($value) > 5 * 1024 * 1024) continue; // একটা key-তে 5MB-এর বেশি নয়
        $stmt->execute([$key, $value]);
        $saved++;
    }
    respond(["status" => "success", "saved" => $saved]);
}

// ---------- action=change-password: নিজের পাসওয়ার্ড বদলানো ----------
if ($action === 'change-password') {
    $u = erp_require_login();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $current = is_array($body) ? (string)($body['currentPassword'] ?? '') : '';
    $next = is_array($body) ? (string)($body['newPassword'] ?? '') : '';
    if (strlen($next) < 6) {
        respond(["status" => "error", "message" => "নতুন পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে"], 400);
    }
    if ($current === '') {
        respond(["status" => "error", "message" => "বর্তমান পাসওয়ার্ড দিন"], 400);
    }
    $user = null;
    foreach (erp_users_list($pdo) as $x) {
        if (is_array($x) && (string)($x['id'] ?? '') === (string)$u['id']) { $user = $x; break; }
    }
    if ($user === null || (string)($user['passwordHash'] ?? '') === '' || !password_verify($current, (string)$user['passwordHash'])) {
        respond(["status" => "error", "message" => "বর্তমান পাসওয়ার্ড সঠিক নয়"], 403);
    }
    $user['passwordHash'] = password_hash($next, PASSWORD_DEFAULT);
    $user['failedAttempts'] = 0;
    $user['lockedUntil'] = 0;
    erp_update_user($pdo, $user);
    erp_audit_append($pdo, (string)$user['name'], (string)$user['department'], 'পাসওয়ার্ড পরিবর্তন', '');
    respond(["status" => "success"]);
}

// ---------- action=add-user: শুধু অ্যাডমিন, নতুন ব্যবহারকারী যোগ ----------
if ($action === 'add-user') {
    $u = erp_require_admin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $name = is_array($body) ? trim((string)($body['name'] ?? '')) : '';
    $dept = is_array($body) ? (string)($body['department'] ?? '') : '';
    $password = is_array($body) ? (string)($body['password'] ?? '') : '';
    $depts = ['doctor', 'lab', 'pathology', 'pharmacy', 'reception']; // v5.3.28: প্যাথোলজি ডিপার্টমেন্ট যোগ
    if ($name === '' || mb_strlen($name) > 100) {
        respond(["status" => "error", "message" => "নাম দিন"], 400);
    }
    if (!in_array($dept, $depts, true)) {
        respond(["status" => "error", "message" => "ডিপার্টমেন্ট ঠিক নয়"], 400);
    }
    if (strlen($password) < 6) {
        respond(["status" => "error", "message" => "পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে"], 400);
    }
    foreach (erp_users_list($pdo) as $x) {
        if (is_array($x) && ($x['department'] ?? '') === $dept
            && mb_strtolower(trim((string)($x['name'] ?? ''))) === mb_strtolower($name)) {
            respond(["status" => "error", "message" => "এই ডিপার্টমেন্টে এই নামে একজন আছেন"], 400);
        }
    }
    $newUser = ['id' => 'u' . time() . bin2hex(random_bytes(3)), 'name' => $name, 'department' => $dept,
                'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
                'active' => true, 'failedAttempts' => 0, 'lockedUntil' => 0];
    $users = erp_users_list($pdo);
    $users[] = $newUser;
    erp_users_save($pdo, $users);
    erp_audit_append($pdo, (string)$u['name'], 'admin', 'ব্যবহারকারী যোগ', $name . ' (' . $dept . ')');
    respond(["status" => "success", "user" => erp_user_public($newUser)]);
}

// ---------- action=set-user-active: শুধু অ্যাডমিন, ব্যবহারকারী সক্রিয়/নিষ্ক্রিয় ----------
if ($action === 'set-user-active') {
    $u = erp_require_admin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $userId = is_array($body) ? (string)($body['userId'] ?? '') : '';
    $active = is_array($body) ? !empty($body['active']) : false;
    $target = null;
    foreach (erp_users_list($pdo) as $x) {
        if (is_array($x) && (string)($x['id'] ?? '') === $userId) { $target = $x; break; }
    }
    if ($target === null) respond(["status" => "error", "message" => "ব্যবহারকারী পাওয়া যায়নি"], 404);
    if (($target['department'] ?? '') === 'admin') {
        respond(["status" => "error", "message" => "অ্যাডমিন নিষ্ক্রিয় করা যায় না"], 403);
    }
    $target['active'] = $active;
    erp_update_user($pdo, $target);
    erp_audit_append($pdo, (string)$u['name'], 'admin',
                     $active ? 'ব্যবহারকারী সক্রিয়' : 'ব্যবহারকারী নিষ্ক্রিয়',
                     (string)$target['name'] . ' (' . (string)$target['department'] . ')');
    respond(["status" => "success", "user" => erp_user_public($target)]);
}

// ---------- action=reset-user-password: শুধু অ্যাডমিন, ব্যবহারকারীর পাসওয়ার্ড রিসেট ----------
if ($action === 'reset-user-password') {
    $u = erp_require_admin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $userId = is_array($body) ? (string)($body['userId'] ?? '') : '';
    $next = is_array($body) ? (string)($body['newPassword'] ?? '') : '';
    if (strlen($next) < 6) {
        respond(["status" => "error", "message" => "নতুন পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে"], 400);
    }
    $target = null;
    foreach (erp_users_list($pdo) as $x) {
        if (is_array($x) && (string)($x['id'] ?? '') === $userId) { $target = $x; break; }
    }
    if ($target === null) respond(["status" => "error", "message" => "ব্যবহারকারী পাওয়া যায়নি"], 404);
    if (($target['department'] ?? '') === 'admin') {
        respond(["status" => "error", "message" => "অ্যাডমিনের পাসওয়ার্ড এভাবে বদলানো যায় না — নিজের পাসওয়ার্ড বদলান"], 403);
    }
    $target['passwordHash'] = password_hash($next, PASSWORD_DEFAULT);
    $target['failedAttempts'] = 0;
    $target['lockedUntil'] = 0;
    erp_update_user($pdo, $target);
    erp_audit_append($pdo, (string)$u['name'], 'admin', 'পাসওয়ার্ড রিসেট',
                     (string)$target['name'] . ' (' . (string)$target['department'] . ')');
    respond(["status" => "success"]);
}

// ---------- action=reset: লগইন করা অ্যাডমিন + অ্যাডমিন পাসওয়ার্ড ----------
if ($action === 'reset') {
    $u = erp_require_admin();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') respond(["status" => "error", "message" => "POST required"], 405);
    $body = json_decode(file_get_contents('php://input'), true);
    $pin = is_array($body) ? (string)($body['password'] ?? $body['pin'] ?? '') : '';
    if ($pin === '') respond(["status" => "error", "message" => "অ্যাডমিন পাসওয়ার্ড দিন"], 403);
    $admin = erp_find_admin_user($pdo);
    if ($admin === null) {
        $admin = erp_ensure_admin_user($pdo, $pin);
        if ($admin === null) respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 403);
    }
    $stored = (string)($admin['passwordHash'] ?? '');
    if ($stored === '' || !password_verify($pin, $stored)) {
        respond(["status" => "error", "message" => "পাসওয়ার্ড সঠিক নয়"], 403);
    }
    // পাসওয়ার্ডের key ও ব্যবহারকারীর তালিকা রেখে বাকি সব ডাটা মোছা
    // (নইলে রিসেটের পর কেউ লগইন করতে পারত না)।
    $pdo->exec("DELETE FROM app_state WHERE state_key NOT IN ('erp_v16_role_passwords', 'erp_v16_users')");
    // নতুন প্রজন্ম: এরপর থেকে শুধু এই gen-এর সেভই চলবে; পুরনো ট্যাবের বাসি সেভ ফিরিয়ে দেওয়া হবে।
    $gen = bin2hex(random_bytes(8));
    $gstmt = $pdo->prepare("INSERT INTO app_state (state_key, state_value) VALUES ('erp_reset_gen', ?)
                            ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)");
    $gstmt->execute([$gen]);
    respond(["status" => "success", "gen" => $gen]);
}

respond(["status" => "error", "message" => "Unknown action"], 400);
