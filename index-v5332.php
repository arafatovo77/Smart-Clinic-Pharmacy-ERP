<?php
// ===================================================================
//  স্মার্ট ক্লিনিক ERP — মেইন ফাইল (Hostinger / XAMPP)
//  ডিজাইন ও সব ফিচার Netlify ভার্সনের (smart-clinic-erp-bd.netlify.app) হুবহু কপি।
//  পার্থক্য শুধু একটাই: সব ডেটা MySQL ডাটাবেসে সেভ হয়, তাই PC ও মোবাইলে একই ডেটা দেখা যায়।
//  ⚠️ এই ফাইল সরাসরি এডিট করবেন না — tools/build_index.ps1 দিয়ে তৈরি হয়।
// ===================================================================
require_once 'config.php';
if ($needs_setup) { header('Location: setup.php'); exit; }
header('Cache-Control: no-store, no-cache, must-revalidate');

// v5.3.17: সার্ভারের ডেটা শুধু লগইন করা সেশনেই পেজে বসে — লগইন ছাড়া
// খালি state যায়, তাই লিংক জানলেই আর ডেটা/পাসওয়ার্ড দেখা যায় না।
$erp_state = new stdClass();
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 28800);
    session_set_cookie_params(28800);
    session_start();
}
if ($pdo && isset($_SESSION['erp_role']) && is_string($_SESSION['erp_role'])) {
    $erp_state = [];
    foreach ($pdo->query("SELECT state_key, state_value FROM app_state")->fetchAll() as $r) {
        if ($r['state_key'] === 'erp_v16_role_passwords') continue; // পাসওয়ার্ড কখনোই পেজে নয়
        $erp_state[$r['state_key']] = $r['state_value'];
    }
    // v5.3.25: এমবেড করা state-এ ব্যবহারকারীর হ্যাশ/লক তথ্য থাকবে না —
    // fetch-লোড (api.php?action=load, erp_user_public) যেমন public রূপ দেয়,
    // এমবেডও তেমনই দেবে; নইলে লোডের সময় হ্যাশ ছেঁটে যাওয়ায় key-টি বদলে
    // গেছে ধরে নন-অ্যাডমিনের প্রথম সেভ 403 হতো।
    if (isset($erp_state['erp_v16_users'])) {
        $eu = json_decode($erp_state['erp_v16_users'], true);
        if (is_array($eu)) {
            $erp_state['erp_v16_users'] = json_encode(array_map(function ($u) {
                return [
                    'id' => (string)($u['id'] ?? ''),
                    'name' => (string)($u['name'] ?? ''),
                    'department' => (string)($u['department'] ?? ''),
                    'active' => !empty($u['active']),
                    'locked' => isset($u['lockedUntil']) && (int)$u['lockedUntil'] > time(),
                ];
            }, $eu), JSON_UNESCAPED_UNICODE);
        }
    }
    if (!$erp_state) $erp_state = new stdClass();
}
?>
<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="UTF-8">
    <meta name="theme-color" content="#2563eb">
    <link rel="manifest" href="manifest.json">
<script>
window.__ERP_DB_OK__ = <?= $pdo ? 'true' : 'false' ?>;
window.__ERP_STATE__ = <?= json_encode($erp_state, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script>
// ---- MySQL সিঙ্ক: localStorage-এর সব erp_ ডেটা সার্ভারে সেভ/লোড ----
(function () {
    var ls = window.localStorage;
    function badge(text, color) {
        function show() {
            var b = document.getElementById('erp-sync-badge');
            if (!b) {
                b = document.createElement('div');
                b.id = 'erp-sync-badge';
                b.style.cssText = 'position:fixed;left:12px;bottom:12px;z-index:99999;padding:6px 12px;border-radius:10px;font-size:13px;font-weight:600;color:#fff;box-shadow:0 4px 14px rgba(0,0,0,.18);font-family:Hind Siliguri,sans-serif';
                document.body.appendChild(b);
            }
            b.style.background = color;
            b.textContent = text;
            b.style.display = text ? 'block' : 'none';
        }
        if (document.body) show(); else document.addEventListener('DOMContentLoaded', show);
    }

    if (!window.__ERP_DB_OK__) {
        badge('⚠️ ডাটাবেস কানেক্ট হয়নি — db_settings.php মুছে আবার সেটআপ করুন (ডেটা শুধু এই ব্রাউজারে থাকবে)', '#dc2626');
        return;
    }

    var server = window.__ERP_STATE__ || {};
    // রিসেট প্রজন্ম (generation): সার্ভারে reset হলে নতুন gen আসে; পুরনো gen-এর সেভ সার্ভার ফিরিয়ে দেয়।
    window.__erpGen = (server && typeof server.erp_reset_gen === 'string') ? server.erp_reset_gen : null;
    // v5.3.19: প্রথম সফল সার্ভার-লোডের আগে কিছুই আপলোড হবে না। সেশনে পেজ
    // খুললে এমবেড করা স্টেটই সফল লোড — সেটা বসলে নিচে ফ্ল্যাগ ওঠে।
    window.__erpServerLoaded = false;
    // ১. সার্ভারের ডেটা দিয়ে ব্রাউজারের ডেটা মিলিয়ে নেওয়া (সার্ভারই আসল)
    // সার্ভারে থাকা key গুলো লোকাল ডেটার ওপর বসে (খালি [] হলেও — অন্য ডিভাইসে মোছা ডেটা এভাবেই ছড়ায়);
    // সার্ভারে নেই এমন লোকাল key মুছবেন না — সার্ভার খালি থাকলে (নতুন DB) লোকাল ডেটা হারিয়ে যেত।
    Object.keys(server).forEach(function (k) { ls.setItem(k, server[k]); });
    // v5.3.19: এমবেড করা স্টেটে key থাকলে (লগইন করা সেশন) সার্ভারের ডেটা
    // এইমাত্র বসানো হয়েছে — সফল লোড ধরা হবে। সেশন ছাড়া এমবেড খালি থাকে।
    if (Object.keys(server).length) window.__erpServerLoaded = true;

    // ২. কিছু সেভ হলে সার্ভারে পাঠানো
    var origSet = Storage.prototype.setItem;
    var pending = {}, timer = null, retryTimer = null;

    Storage.prototype.setItem = function (key, value) {
        origSet.call(this, key, value);
        key = String(key); value = String(value);
        if (this === ls && key.indexOf('erp_') === 0 && server[key] !== value) {
            server[key] = value;
            pending[key] = value;
            clearTimeout(timer);
            timer = setTimeout(flush, 400);
        }
    };

    // v5.3.7 (ex-v5.3.3): wipe-এর চিহ্ন চেনা — All Reset-এ মোছা ১২ তালিকার
    // (ERP_RESET_KEYS) মধ্যে ৪টি বা তার বেশি একসাথে '[]' হলে এটা একসাথে সব মুছে ফেলা।
    // একটা তালিকার শেষ আইটেম মোছা (১টি) বা নতুন DB-তে প্রথম সেভ (সিডে খালি থাকে
    // সর্বোচ্চ ২টি) কখনো এই সীমা ছোঁয় না। আসল রিসেট action=reset দিয়ে হয়,
    // রিস্টোর স্পষ্ট সেভ দিয়ে হয় — কোনোটাই এই বিলম্বিত সিঙ্ক দিয়ে যায় না।
    var ERP_WIPE_KEYS = ['erp_v15_patients', 'erp_v15_discharged', 'erp_v15_doc_payouts', 'erp_v15_labs', 'erp_v15_medicines', 'erp_v15_pharmacy_sales', 'erp_v15_rx_meds', 'erp_v15_prescriptions', 'erp_v16_doctors', 'erp_v16_staff_salaries', 'erp_v16_other_expenses', 'erp_v16_salary_payments'];
    function erpPayloadWipesAll(payload) {
        var empty = 0;
        ERP_WIPE_KEYS.forEach(function (k) {
            var v = payload[k];
            if (typeof v !== 'string') return;
            var a;
            try { a = JSON.parse(v); } catch (e) { return; }
            if (Array.isArray(a) && !a.length) empty++;
        });
        return empty >= 4;
    }

    function flush(useBeacon) {
        // v5.3.19: প্রথম সফল লোডের আগে সার্ভারে কিছু পাঠানো হবে না — ডেমো
        // ডেটা ওঠা আটকাতে। বাকি থাকা সেভ লোকালেই থাকবে; লোড সফল হলে আবার
        // চেষ্টা হবে (নিচে ৪০০ মি.সে. টাইমার আবার বসানো হচ্ছে)।
        if (!window.__erpServerLoaded) {
            if (Object.keys(pending).length) { clearTimeout(timer); timer = setTimeout(flush, 400); }
            return;
        }
        var keys = Object.keys(pending);
        if (!keys.length) return;
        var sent = pending; pending = {};
        var payload = {};
        Object.keys(sent).forEach(function (k) { payload[k] = sent[k]; });
        if (window.__erpGen) payload.erp_reset_gen = window.__erpGen;
        // v5.3.7 (ex-v5.3.3): wipe-এর payload সার্ভারে যাবে না — ফেলে দিয়ে সার্ভার থেকে
        // তাজা ডাটা লোড করা হবে (সার্ভারে আসল ডাটা থাকলে এই ট্যাবেই ফিরে আসবে)।
        if (erpPayloadWipesAll(payload)) {
            badge('\u26a0\ufe0f সব ডাটা একসাথে মুছে যাওয়া আটকানো হয়েছে — সার্ভার থেকে তাজা ডাটা লোড হচ্ছে...', '#d97706');
            if (window.erpLoadFromServer) window.erpLoadFromServer();
            return;
        }
        var body = JSON.stringify(payload);
        if (useBeacon === true && navigator.sendBeacon) {
            navigator.sendBeacon('api.php?action=save', new Blob([body], { type: 'application/json' }));
            return;
        }
        fetch('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: body.length < 60000 })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j.status === 'success') { badge('', '#059669'); return; }
                if (j.code === 'unauthorized') {
                    // v5.3.17: সেশন শেষ — আবার লগইন করতে হবে। বাকি থাকা সেভ মুছবে না;
                    // লগইনের পর আবার সিঙ্ক হবে (লোকাল এডিট localStorage-এই থাকে)।
                    Object.keys(sent).forEach(function (k) { if (!(k in pending)) pending[k] = sent[k]; });
                    badge('⚠️ সেশন শেষ হয়েছে — আবার লগইন করুন', '#d97706');
                    if (window.erpShowLoginAgain) window.erpShowLoginAgain();
                    return;
                }
                if (j.code === 'forbidden_key' || j.code === 'discount_over_max' || j.code === 'discharged_edit_forbidden' || j.code === 'discharge_due_remaining') {
                    // v5.3.17: সার্ভার এই পরিবর্তন মানেনি — লোকাল পরিবর্তন ফিরিয়ে নিয়ে
                    // সার্ভারের ডাটা লোড করা হবে (আবার চেষ্টা করে লাভ নেই)।
                    badge('⚠️ ' + (j.message || 'এই পরিবর্তনের অনুমতি নেই'), '#dc2626');
                    if (window.erpLoadFromServer) window.erpLoadFromServer();
                    return;
                }
                if (j.code === 'stale_gen') {
                    // এই ট্যাবের ডেটা পুরনো — অন্য ট্যাবে/ডিভাইসে All Reset হয়েছে।
                    // বাসি ডেটা আর সার্ভারে পাঠাবেন না; সার্ভারের নতুন (খালি) ডেটা লোড করুন।
                    badge('⚠️ অন্য ডিভাইসে ডাটা রিসেট হয়েছে — নতুন ডাটা লোড হচ্ছে...', '#d97706');
                    if (window.erpLoadFromServer) window.erpLoadFromServer();
                    return;
                }
                throw new Error(j.message || 'save failed');
            })
            .catch(function () {
                Object.keys(sent).forEach(function (k) { if (!(k in pending)) pending[k] = sent[k]; });
                badge('⚠️ সার্ভারে সেভ হয়নি — ইন্টারনেট চেক করুন, আবার চেষ্টা হচ্ছে...', '#d97706');
                clearTimeout(retryTimer);
                retryTimer = setTimeout(flush, 5000);
            });
    }

    window.addEventListener('pagehide', function () { flush(true); });
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') flush(true); });
    window.erpFlushNow = flush;
    // All Reset-এর আগে ডাকা হয়: বাকি থাকা (বাসি) সেভ বাতিল করে, যাতে রিসেটের পর পুরনো ডেটা আর সার্ভারে না যায়।
    window.__erpCancelPending = function () { pending = {}; clearTimeout(timer); clearTimeout(retryTimer); };
})();
</script>

    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>স্মার্ট ক্লিনিক ERP — Clinic, Lab & Pharmacy</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
    <style>
        :root {
            --bg-app: #f4f7fb;
            --bg-card: #ffffff;
            --sidebar-bg: #0f172a;
            --sidebar-hover: #1e293b;
            --primary: #2563eb;
            --primary-dark: #1d4ed8;
            --primary-soft: #eff6ff;
            --emerald: #10b981;
            --emerald-soft: #ecfdf5;
            --rose: #ef4444;
            --rose-soft: #fef2f2;
            --amber: #f59e0b;
            --amber-soft: #fffbeb;
            --violet: #7c3aed;
            --violet-soft: #f5f3ff;
            --teal: #0d9488;
            --teal-soft: #f0fdfa;
            --border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
        }

        body {
            background-color: var(--bg-app);
            font-family: 'Hind Siliguri', 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            color: var(--text-main);
            font-size: 14.5px;
            -webkit-font-smoothing: antialiased;
        }

        h1, h2, h3, h4, h5, h6, .num-font {
            font-family: 'Plus Jakarta Sans', 'Hind Siliguri', sans-serif;
            font-variant-numeric: tabular-nums;
        }

        .btn-primary { background-color: var(--primary); border-color: var(--primary); font-weight: 600; border-radius: 10px; }
        .btn-primary:hover, .btn-primary:focus { background-color: var(--primary-dark); border-color: var(--primary-dark); }
        .btn-danger { background-color: #dc2626; border-color: #dc2626; font-weight: 600; border-radius: 10px; }
        .btn-success { background-color: #059669; border-color: #059669; font-weight: 600; border-radius: 10px; }
        .btn-outline-secondary { border-color: #cbd5e1; color: #334155; font-weight: 600; border-radius: 10px; }
        .btn-outline-secondary:hover { background-color: #f1f5f9; color: #0f172a; border-color: #94a3b8; }

        .form-control, .form-select {
            border-radius: 10px;
            border-color: #cbd5e1;
            font-size: 14px;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }

        /* Sleek Grouped Sidebar */
        .sidebar {
            min-height: 100vh;
            background: var(--sidebar-bg);
            color: #fff;
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
            border-right: 1px solid #1e293b;
        }
        .brand-mark {
            width: 38px; height: 38px;
            border-radius: 11px;
            background: linear-gradient(135deg, #3b82f6, #1d4ed8);
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 19px;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.35);
        }
        .nav-group-label {
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            color: #64748b;
            font-weight: 700;
            padding: 12px 12px 4px;
        }
        .sidebar .nav-link {
            color: #cbd5e1;
            padding: 9px 12px;
            border-radius: 10px;
            margin-bottom: 3px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 500;
            display: flex;
            align-items: center;
            gap: 9px;
            transition: all 0.15s ease;
        }
        .sidebar .nav-link:hover { background: var(--sidebar-hover); color: #fff; }
        .sidebar .nav-link.active {
            background: var(--primary);
            color: #fff;
            font-weight: 600;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.3);
        }
        .nav-ico {
            width: 22px; text-align: center; font-size: 15px; flex-shrink: 0;
        }

        /* Top Bar */
        .top-header {
            background: var(--bg-card);
            border-radius: 16px;
            border: 1px solid var(--border);
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03);
        }
        .live-dot {
            width: 8px; height: 8px; background: var(--emerald);
            border-radius: 50%; display: inline-block;
            box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.2);
        }
        .control-pill {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 3px 10px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* Cards & KPIs */
        .stat-card {
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--bg-card);
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03);
        }
        .kpi-card {
            border: 1px solid var(--border);
            border-radius: 16px;
            background: var(--bg-card);
            padding: 18px 20px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03);
            transition: transform 0.15s ease, box-shadow 0.15s ease;
            height: 100%;
        }
        .kpi-card:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(15, 23, 42, 0.06);
        }
        .kpi-icon {
            width: 42px; height: 42px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 19px;
            flex-shrink: 0;
        }
        .kpi-value {
            font-size: 1.75rem;
            font-weight: 800;
            line-height: 1.15;
            color: var(--text-main);
            letter-spacing: -0.02em;
        }
        .kpi-label {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted);
        }

        /* Segmented Switcher */
        .seg-wrap {
            background: #f1f5f9;
            padding: 5px;
            border-radius: 12px;
            display: inline-flex;
            gap: 4px;
            border: 1px solid #e2e8f0;
        }
        .period-pill, .floor-pill {
            cursor: pointer;
            font-weight: 600;
            border-radius: 9px !important;
            padding: 6px 14px;
            font-size: 13px;
            border: none;
        }

        /* Quick Action Tiles */
        .quick-tile {
            border: 1px solid var(--border);
            background: #f8fafc;
            border-radius: 14px;
            padding: 14px 12px;
            text-align: left;
            display: flex;
            align-items: center;
            gap: 11px;
            width: 100%;
            transition: all 0.15s ease;
            cursor: pointer;
        }
        .quick-tile:hover {
            background: var(--primary-soft);
            border-color: #93c5fd;
            transform: translateY(-1px);
        }
        .quick-tile-ico {
            width: 38px; height: 38px;
            border-radius: 10px;
            background: #fff;
            border: 1px solid var(--border);
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 17px;
            flex-shrink: 0;
        }

        /* Soft Badges */
        .soft-badge {
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .soft-blue { background: var(--primary-soft); color: #1d4ed8; }
        .soft-green { background: var(--emerald-soft); color: #047857; }
        .soft-red { background: var(--rose-soft); color: #b91c1c; }
        .soft-amber { background: var(--amber-soft); color: #b45309; }
        .soft-slate { background: #f1f5f9; color: #334155; }

        /* Tabs & Cabins */
        .tab-section { display: none; }
        .tab-section.active { display: block; animation: fadeIn 0.18s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(3px); } to { opacity: 1; transform: translateY(0); } }

        .floor-section-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid var(--border);
            margin-bottom: 16px;
            overflow: hidden;
        }
        .floor-banner {
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            color: var(--text-main);
            padding: 11px 18px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .bed-box {
            border-radius: 14px;
            padding: 14px;
            text-align: left;
            position: relative;
            height: 100%;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .bed-box:hover { transform: translateY(-2px); box-shadow: 0 6px 14px rgba(15, 23, 42, 0.06); }
        .bed-free { background: #f0fdf4; border: 1.5px solid #86efac; color: #14532d; }
        .bed-booked { background: #fff1f2; border: 1.5px solid #fda4af; color: #881337; }
        .bed-selected { outline: 2.5px solid var(--primary); outline-offset: 2px; background: #eff6ff; }

        .scanner-box {
            background: #f8fafc;
            border: 1.5px dashed #cbd5e1;
            border-radius: 14px;
            padding: 14px 16px;
        }
        .admit-drawer {
            background: #ffffff;
            border: 1px solid #bfdbfe;
            border-left: 4px solid var(--primary);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.05);
        }
        .discharge-drawer {
            background: #ffffff;
            border: 1px solid #fecaca;
            border-left: 4px solid #dc2626;
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 6px 18px rgba(220, 38, 38, 0.06);
        }
        /* v5.3.20: ডিসচার্জে বাছাই হলে বক্সটা হালকা লাল হবে, আর তালিকায় ওই রোগীর সারিও হালকা লাল হবে। */
        .discharge-drawer.discharge-selected {
            background: #fde8e8;
            border-color: #fca5a5;
        }
        #active-ipd-patients-body tr.ipd-row-selected,
        #active-ipd-patients-body tr.ipd-row-selected td {
            background: #fef2f2;
        }
        .sub-mode-btn { font-size: 14.5px; font-weight: 700; padding: 10px 18px; border-radius: 11px; }

        /* Clean Tables */
        .table thead th {
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            font-weight: 700;
            color: #475569;
            background: #f8fafc;
            border-bottom: 1px solid var(--border);
            padding: 10px 12px;
        }
        .table td { padding: 10px 12px; border-color: #f1f5f9; }
        .doc-row-paid { background-color: #f0fdf4 !important; }
        .doc-row-paid td { background-color: #f0fdf4 !important; color: #14532d; }

        /* Visual Progress & Charts */
        .stacked-bar {
            height: 14px;
            border-radius: 999px;
            background: #f1f5f9;
            overflow: hidden;
            display: flex;
            gap: 2px;
        }
        .stacked-seg { height: 100%; transition: width 0.35s ease; }
        .metric-bar-track {
            height: 9px;
            background: #f1f5f9;
            border-radius: 999px;
            overflow: hidden;
        }
        .metric-bar-fill {
            height: 100%;
            border-radius: 999px;
            transition: width 0.35s ease;
        }
        .donut-ring {
            width: 152px;
            height: 152px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto;
            position: relative;
        }
        .donut-hole {
            width: 106px;
            height: 106px;
            border-radius: 50%;
            background: #ffffff;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            box-shadow: inset 0 1px 4px rgba(15,23,42,0.06);
        }

        /* Modal & Print */
        .login-modal-backdrop {
            position: fixed; inset: 0; background: rgba(15,23,42,0.55);
            backdrop-filter: blur(3px);
            z-index: 2500; display: none; align-items: center; justify-content: center; padding: 15px;
        }
        .login-modal-card {
            background: #ffffff; border-radius: 18px; max-width: 440px; width: 100%;
            border: 1px solid var(--border); padding: 24px;
            box-shadow: 0 20px 40px rgba(15, 23, 42, 0.2);
        }
        .a4-print-sheet {
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            padding: 24px 28px;
            font-size: 14px !important;
            line-height: 1.55;
            color: #0f172a;
            max-width: 210mm;
            margin: 0 auto;
        }
        .a4-print-sheet table th, .a4-print-sheet table td {
            font-size: 13.5px !important;
            padding: 8px 10px !important;
        }
        /* Sleek File/Window Circular Close Cross (X) Button */
        .close-circle-btn {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            border: 1px solid #cbd5e1;
            background: #f8fafc;
            color: #475569;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            cursor: pointer;
            transition: all 0.16s ease;
            flex-shrink: 0;
        }
        .close-circle-btn:hover {
            background: #fee2e2;
            border-color: #fca5a5;
            color: #dc2626;
            transform: scale(1.06);
        }
        .pad-edit-btn {
            border: 1px dashed #cbd5e1;
            background: #f8fafc;
            color: #475569;
            border-radius: 7px;
            font-size: 11.5px;
            font-weight: 600;
            padding: 2px 8px;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .pad-edit-btn:hover {
            background: var(--primary-soft);
            border-color: #93c5fd;
            color: var(--primary);
        }
        .print-brand-letterhead {
            display: none;
        }
        .voucher-modal-card {
            background: #ffffff;
            border-radius: 18px;
            max-width: 760px;
            width: 100%;
            max-height: 92vh;
            overflow-y: auto;
            border: 1px solid var(--border);
            padding: 22px 24px;
            box-shadow: 0 24px 48px rgba(15, 23, 42, 0.25);
            position: relative;
        }
        .paid-stamp {
            display: inline-block;
            border: 2px solid #059669;
            color: #059669;
            background: #ecfdf5;
            font-weight: 800;
            padding: 4px 14px;
            border-radius: 8px;
            letter-spacing: 0.04em;
            font-size: 13px;
        }
        @media print {
            @page { size: A4 portrait; margin: 10mm; }
            body { background: #fff !important; font-size: 13.5px !important; padding: 0 !important; }
            .sidebar, .top-header, .mobile-nav, .no-print-zone { display: none !important; }
            .col-md-9, .col-lg-10 { width: 100% !important; max-width: 100% !important; flex: 0 0 100% !important; padding: 0 !important; }
            .a4-print-sheet, .stat-card, .kpi-card { border: 1px solid #cbd5e1 !important; box-shadow: none !important; page-break-inside: avoid; }
            .print-brand-letterhead {
                display: flex !important;
                justify-content: space-between;
                align-items: center;
                border-bottom: 2px solid #0f172a;
                padding-bottom: 10px;
                margin-bottom: 16px;
            }
            body.printing-discharge-voucher .print-brand-letterhead,
            body.printing-opd-voucher .print-brand-letterhead,
            body.printing-lab-report .print-brand-letterhead,
            body.printing-lab-receipt .print-brand-letterhead,
            body.printing-lis-report .print-brand-letterhead,
            body.printing-pharm-memo .print-brand-letterhead,
            body.printing-prescription .print-brand-letterhead,
            body.printing-stock-list .print-brand-letterhead,
            body.printing-order-list .print-brand-letterhead,
            body.printing-salary-report .print-brand-letterhead,
            #tab-doctors .print-brand-letterhead {
                display: none !important;
            }

            body.printing-discharge-voucher .container-fluid,
            body.printing-discharge-voucher #role-login-modal, body.printing-discharge-voucher #all-reset-modal, body.printing-discharge-voucher #erp-edit-pay-modal,
            body.printing-discharge-voucher #clinic-brand-modal,
            body.printing-discharge-voucher #opd-voucher-modal, body.printing-discharge-voucher #admission-receipt-modal {
                display: none !important;
            }
            body.printing-discharge-voucher #discharge-voucher-modal {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
                backdrop-filter: none !important;
            }
            body.printing-discharge-voucher .voucher-modal-card {
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
            body.printing-discharge-voucher #discharge-voucher-sheet {
                border: 1px solid #0f172a !important;
                max-width: 100% !important;
            }

            body.printing-opd-voucher .container-fluid,
            body.printing-opd-voucher #role-login-modal, body.printing-opd-voucher #all-reset-modal, body.printing-opd-voucher #erp-edit-pay-modal,
            body.printing-opd-voucher #clinic-brand-modal,
            body.printing-opd-voucher #discharge-voucher-modal, body.printing-opd-voucher #admission-receipt-modal {
                display: none !important;
            }
            body.printing-opd-voucher #opd-voucher-modal {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
                backdrop-filter: none !important;
            }
            body.printing-opd-voucher .voucher-modal-card {
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
            body.printing-opd-voucher #opd-voucher-sheet {
                border: 1px solid #0f172a !important;
                max-width: 100% !important;
            }

            body.printing-lab-receipt .container-fluid,
            body.printing-lab-receipt #role-login-modal, body.printing-lab-receipt #all-reset-modal, body.printing-lab-receipt #erp-edit-pay-modal,
            body.printing-lab-receipt #clinic-brand-modal,
            body.printing-lab-receipt #discharge-voucher-modal, body.printing-lab-receipt #opd-voucher-modal, body.printing-lab-receipt #admission-receipt-modal,
            body.printing-lab-receipt #erp-lab-pay-modal, body.printing-lab-receipt #erp-lab-refund-modal, body.printing-lab-receipt #barcode-scan-modal {
                display: none !important;
            }
            body.printing-lab-receipt #erp-lab-receipt-modal {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
                backdrop-filter: none !important;
            }
            body.printing-lab-receipt .voucher-modal-card {
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
            body.printing-lab-receipt #lab-receipt-sheet {
                border: 1px solid #0f172a !important;
                max-width: 100% !important;
            }

            /* v5.3.28: প্যাথোলজি (LIS) রিপোর্ট প্রিন্ট — শুধু LIS মডালটাই ছাপা হয়। */
            body.printing-lis-report .container-fluid,
            body.printing-lis-report #role-login-modal, body.printing-lis-report #all-reset-modal, body.printing-lis-report #erp-edit-pay-modal,
            body.printing-lis-report #clinic-brand-modal,
            body.printing-lis-report #discharge-voucher-modal, body.printing-lis-report #opd-voucher-modal, body.printing-lis-report #admission-receipt-modal,
            body.printing-lis-report #erp-lab-pay-modal, body.printing-lis-report #erp-lab-refund-modal, body.printing-lis-report #erp-lab-receipt-modal, body.printing-lis-report #barcode-scan-modal {
                display: none !important;
            }
            body.printing-lis-report #erp-lis-report-modal {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
                backdrop-filter: none !important;
            }
            body.printing-lis-report .voucher-modal-card {
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
            body.printing-lis-report #lis-report-sheet {
                border: 1px solid #0f172a !important;
                max-width: 100% !important;
                box-shadow: none !important;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
            body.printing-lis-report #lis-report-sheet thead { display: table-header-group; }
            body.printing-lis-report #lis-report-sheet tr { page-break-inside: avoid; }
            body.printing-lis-report .lis-out-range { color: #dc2626 !important; font-weight: 700 !important; }

            /* v5.3.28: ভর্তি রসিদ প্রিন্ট — শুধু রসিদ মডালটাই ছাপা হয় (ডিসচার্জ ভাউচারের মতো)। */
            body.printing-admission-receipt .container-fluid,
            body.printing-admission-receipt #role-login-modal, body.printing-admission-receipt #all-reset-modal, body.printing-admission-receipt #erp-edit-pay-modal,
            body.printing-admission-receipt #clinic-brand-modal,
            body.printing-admission-receipt #discharge-voucher-modal, body.printing-admission-receipt #opd-voucher-modal,
            body.printing-admission-receipt #erp-lab-pay-modal, body.printing-admission-receipt #erp-lab-refund-modal, body.printing-admission-receipt #erp-lab-receipt-modal, body.printing-admission-receipt #erp-lis-report-modal, body.printing-admission-receipt #barcode-scan-modal {
                display: none !important;
            }
            body.printing-admission-receipt #admission-receipt-modal {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
                backdrop-filter: none !important;
            }
            body.printing-admission-receipt .voucher-modal-card {
                max-width: 100% !important;
                max-height: none !important;
                overflow: visible !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
            }
            body.printing-admission-receipt #admission-receipt-sheet {
                border: 1px solid #0f172a !important;
                max-width: 100% !important;
                box-shadow: none !important;
            }

            /* v5.3.27 (2+3): ল্যাব রিপোর্ট প্রিন্ট — শুধু শিটটাই ছাপা হয়, পুরো পেজ
               জুড়ে, রসিদের মতোই পূর্ণ বিবরণ (নাম-ঠিকানা, টেস্ট, মোট, জমা, বাকি)।
               আগে printing-lab-report-এর কোনো নিয়মই ছিল না — শিট ৫৮% চওড়া
               (col-md-7) ছাপা হতো, ব্যাজ/ব্যাকগ্রাউন্ডের রঙ আসতো না। */
            body.printing-lab-report #tab-lab .row > .col-md-7 {
                width: 100% !important;
                max-width: 100% !important;
                flex: 0 0 100% !important;
                padding: 0 !important;
            }
            body.printing-lab-report #lab-a4-report-sheet {
                margin: 0 !important;
                max-width: 100% !important;
                border: 1px solid #0f172a !important;
                box-shadow: none !important;
                page-break-inside: auto;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
            body.printing-lab-report #lab-a4-report-sheet thead { display: table-header-group; }
            body.printing-lab-report #lab-a4-report-sheet tfoot { display: table-footer-group; }
            body.printing-lab-report #lab-a4-report-sheet tr { page-break-inside: avoid; }
            body.printing-lab-report #lab-a4-report-sheet .table-light,
            body.printing-lab-report #lab-a4-report-sheet .bg-light,
            body.printing-lab-report #lab-a4-report-sheet .badge,
            body.printing-lab-report #lab-a4-report-sheet .soft-badge,
            body.printing-lab-report #lab-a4-report-sheet .alert {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
            body.printing-lab-report #lab-a4-report-sheet .border-bottom {
                border-bottom: 2px solid #0f172a !important;
            }

            body.printing-stock-list .container-fluid,
            body.printing-stock-list #role-login-modal, body.printing-stock-list #all-reset-modal, body.printing-stock-list #erp-edit-pay-modal,
            body.printing-stock-list #clinic-brand-modal, body.printing-stock-list #barcode-scan-modal,
            body.printing-stock-list #discharge-voucher-modal, body.printing-stock-list #opd-voucher-modal, body.printing-stock-list #admission-receipt-modal {
                display: none !important;
            }
            body.printing-stock-list #stock-print-sheet {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
            }
            body.printing-order-list .container-fluid,
            body.printing-order-list #role-login-modal, body.printing-order-list #all-reset-modal, body.printing-order-list #erp-edit-pay-modal,
            body.printing-order-list #clinic-brand-modal, body.printing-order-list #barcode-scan-modal,
            body.printing-order-list #discharge-voucher-modal, body.printing-order-list #opd-voucher-modal, body.printing-order-list #admission-receipt-modal {
                display: none !important;
            }
            body.printing-order-list #order-print-sheet {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
            }
            body.printing-salary-report .container-fluid,
            body.printing-salary-report #role-login-modal, body.printing-salary-report #all-reset-modal, body.printing-salary-report #erp-edit-pay-modal,
            body.printing-salary-report #clinic-brand-modal, body.printing-salary-report #barcode-scan-modal,
            body.printing-salary-report #discharge-voucher-modal, body.printing-salary-report #opd-voucher-modal, body.printing-salary-report #admission-receipt-modal {
                display: none !important;
            }
            body.printing-salary-report #salary-print-sheet {
                display: block !important;
                position: static !important;
                background: #fff !important;
                padding: 0 !important;
            }
        }

        .mobile-nav { display: none; }
        #stock-print-sheet, #order-print-sheet, #salary-print-sheet { display: none; }
        @media (max-width: 768px) {
            .sidebar { display: none; }
            body { padding-bottom: 80px; }
            .mobile-nav {
                display: flex; position: fixed; bottom: 0; left: 0; right: 0;
                background: #ffffff; border-top: 1px solid var(--border);
                justify-content: space-around; padding: 8px 0; z-index: 1000;
                box-shadow: 0 -4px 12px rgba(15, 23, 42, 0.05);
            }
            .mobile-nav a { text-decoration: none; color: #64748b; font-size: 11px; text-align: center; font-weight: 600; cursor: pointer; }
            .mobile-nav a.active { color: var(--primary); }
        }
                body.erp-locked>.container-fluid, body.erp-locked>.mobile-nav { visibility: hidden !important; }
        /* v5.3.4: ল্যাব মেমো হিস্ট্রি বক্স সিস্টেম */
        .lab-memo-box {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-left: 4px solid #3b82f6;
            border-radius: 10px;
            padding: 10px 12px;
            cursor: pointer;
            transition: all .15s ease;
        }
        .lab-memo-box:hover {
            border-color: #93c5fd;
            background: #f8fafc;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .06);
        }
        .lab-memo-box.active {
            border-color: #2563eb;
            background: #eff6ff;
            box-shadow: 0 2px 10px rgba(37, 99, 235, .12);
        }
        .lab-memo-box.is-due { border-left-color: #ef4444; }
        .lab-memo-box.is-refunded { border-left-color: #f59e0b; background: #fffbeb; }
        .lab-memo-box.is-full-refund { border-left-color: #dc2626; background: #fef2f2; opacity: .92; }

        /* v5.3.4: রিপোর্ট পেজ প্রিমিয়াম ডিজাইন */
        #tab-reports .rep-header-bar {
            background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%);
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 14px 18px;
            box-shadow: 0 2px 10px rgba(15, 23, 42, .04);
        }
        #tab-reports .kpi-card {
            border-radius: 14px;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .05);
            transition: transform .18s ease, box-shadow .18s ease;
        }
        #tab-reports .kpi-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 20px rgba(15, 23, 42, .08);
        }
        #tab-reports .stat-card {
            border-radius: 14px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 3px 12px rgba(15, 23, 42, .04);
        }
        #tab-reports thead th {
            position: sticky;
            top: 0;
            background: #f8fafc;
            z-index: 2;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .02em;
            color: #475569;
            border-bottom: 2px solid #e2e8f0;
        }
        #tab-reports .donut-ring {
            box-shadow: 0 6px 20px rgba(15, 23, 42, .08);
        }
        #tab-reports .metric-bar-track {
            height: 10px;
            border-radius: 999px;
            background: #f1f5f9;
            overflow: hidden;
        }
        #tab-reports .metric-bar-fill {
            border-radius: 999px;
            transition: width .35s ease;
        }

        /* v5.3.11: ল্যাব পেজ স্ট্যান্ডার্ড লুক — শুধু #tab-lab ও ল্যাব মোডাল।
           শুধু চেহারা (CSS + additive class); কোনো id/class/JS/তথ্য বদলানো হয়নি।
           সাদা-পরিষ্কার ক্লিনিকাল লুক — রঙ শুধু দরকারি জায়গায় (বাটন, স্ট্যাটাস)।
           প্রিন্ট CSS ছোঁয়া হয়নি — শিটের পেমেন্ট সারি ও স্ট্যাম্প আগের মতোই ছাপা হয়। */
        #tab-lab .lab-std-form,
        #tab-lab .lab-std-due,
        #tab-lab .lab-std-history {
            border-radius: 16px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        /* --- সেকশন শিরোনাম --- */
        #tab-lab > .d-flex:first-child {
            border-bottom: 1px solid var(--border);
            padding-bottom: 12px;
        }
        #tab-lab > .d-flex:first-child h5 { font-size: 17px; letter-spacing: -0.01em; }
        /* --- নতুন মেমো ফর্ম কার্ড --- */
        #tab-lab .lab-std-form > h6 {
            font-size: 15px;
            border-bottom: 1px solid var(--border);
            padding-bottom: 10px;
        }
        #tab-lab .lab-std-form label,
        #tab-lab .lab-std-form .form-label { color: #334155; }
        #tab-lab .lab-std-mode {
            background: #f1f5f9;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 5px;
        }
        #tab-lab .lab-std-mode .btn { border-radius: 9px; border: none; box-shadow: none; }
        #tab-lab .lab-std-mode .btn-outline-secondary { background: transparent; color: #475569; }
        #tab-lab .lab-std-mode .btn-outline-secondary:hover { background: #ffffff; color: #0f172a; }
        #tab-lab #selected-lab-tests-list .soft-badge {
            border: 1px solid #bfdbfe;
            padding: 5px 10px;
            font-size: 12px;
        }
        #tab-lab #selected-lab-tests-list .soft-badge .btn { color: #1d4ed8; }
        #tab-lab .lab-std-totals {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 12px;
        }
        #tab-lab .lab-std-totals .fs-5 { font-size: 1.3rem; }
        #tab-lab .lab-std-form .form-control.bg-light.text-danger {
            background: #fef2f2;
            border-color: #fecaca;
        }
        /* --- A4 শিট (স্ক্রিনে পরিষ্কার, প্রিন্টে আগের মতো) --- */
        #tab-lab .lab-std-sheet { box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05); }
        #tab-lab .lab-std-sheet h5 { font-size: 17px; }
        #tab-lab .lab-std-patient {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 10px 14px;
        }
        #tab-lab .lab-std-patient strong { color: #475569; font-weight: 600; }
        #tab-lab #lab-sheet-pay-stamp.alert-success {
            background: #ecfdf5;
            border: 1px solid #6ee7b7;
            color: #065f46;
            border-radius: 10px;
            font-weight: 600;
        }
        #tab-lab #lab-sheet-pay-stamp.alert-danger {
            background: #fef2f2;
            border: 1px solid #fca5a5;
            color: #991b1b;
            border-radius: 10px;
            font-weight: 600;
        }
        #tab-lab .lab-std-sheet table thead th {
            background: #f1f5f9;
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #475569;
        }
        #tab-lab .lab-std-sheet table tfoot tr:nth-child(3) td { border-top: 2px solid #cbd5e1; }
        #tab-lab .lab-std-sheet #lab-sheet-total { font-size: 15px; }
        #tab-lab .lab-std-sheet > div.border-top { padding-top: 12px; }
        /* --- বাকি লিস্ট কার্ড --- */
        #tab-lab .lab-std-due > .d-flex:first-child {
            border-bottom: 1px solid #f1f5f9;
            padding-bottom: 10px;
        }
        #tab-lab #lab-due-list-body .lab-memo-box {
            border-radius: 12px;
            padding: 12px 14px;
        }
        #tab-lab #lab-due-list-body .lab-memo-box:hover {
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.07);
            transform: translateY(-1px);
        }
        /* --- হিস্ট্রি কার্ড --- */
        #tab-lab .lab-std-history > .d-flex:first-child {
            border-bottom: 1px solid #f1f5f9;
            padding-bottom: 10px;
        }
        #tab-lab #lab-history-filter-group { border-radius: 10px; overflow: hidden; }
        #tab-lab #lab-reports-body .lab-memo-box {
            border-radius: 12px;
            padding: 12px 14px;
        }
        #tab-lab #lab-reports-body .lab-memo-box:hover {
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.07);
            transform: translateY(-1px);
        }
        #tab-lab #lab-reports-body .lab-memo-box .badge.bg-light {
            border-radius: 999px;
            padding: 4px 9px;
            font-weight: 500;
        }
        /* v5.3.26 (G): ল্যাব হিস্ট্রি টোটাল কার্ড + নামের তালিকা (zebra) */
        #tab-lab .lab-total-card { display: flex; align-items: center; gap: 10px; padding: 14px 16px; border-radius: 12px; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        #tab-lab .lab-total-blue { background: #eff6ff; }
        #tab-lab .lab-total-green { background: #f0fdf4; }
        #tab-lab .lab-total-red { background: #fef2f2; }
        #tab-lab .lab-total-orange { background: #fff7ed; }
        #tab-lab .lab-total-blue .lab-total-amount { color: #1d4ed8; }
        #tab-lab .lab-total-green .lab-total-amount { color: #15803d; }
        #tab-lab .lab-total-red .lab-total-amount { color: #b91c1c; }
        #tab-lab .lab-total-orange .lab-total-amount { color: #c2410c; }
        #tab-lab .lab-total-icon { font-size: 22px; line-height: 1; }
        #tab-lab .lab-total-amount { font-size: 1.25rem; font-weight: 700; line-height: 1.2; }
        #tab-lab .lab-total-label { font-size: 12px; color: #64748b; }
        #tab-lab .lab-history-name-list { max-height: 360px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 12px; }
        /* v5.3.27 (F): হিস্ট্রির সারি — নাম | বয়স | মোবাইল, তিনটি সারিবদ্ধ কলাম। */
        #tab-lab .lab-history-name-row, #tab-lab .lab-history-name-head { display: grid; grid-template-columns: minmax(0, 1fr) 100px 130px; gap: 8px; align-items: center; width: 100%; text-align: left; padding: 10px 14px; }
        #tab-lab .lab-history-name-head { position: sticky; top: 0; z-index: 1; padding: 8px 14px; font-size: 12px; font-weight: 700; color: #64748b; background: #f1f5f9; border-bottom: 1px solid #e2e8f0; }
        #tab-lab .lab-history-name-row { border: 0; background: transparent; font-weight: 600; cursor: pointer; }
        #tab-lab .lab-history-name-row:nth-of-type(odd) { background: #f8fafc; }
        #tab-lab .lab-history-name-row:nth-of-type(even) { background: #ffffff; }
        #tab-lab .lab-history-name-row:hover { background: #e0e7ff; }
        #tab-lab .lab-history-name-row.active { background: #dbeafe; }
        #tab-lab .lab-history-name-cell { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        #tab-lab .lab-history-name-cell.age, #tab-lab .lab-history-name-cell.phone { font-weight: 500; }
        #tab-lab .lab-history-name-cell.missing { color: #94a3b8; }
        /* --- বাকি পরিশোধ মোডাল --- */
        #erp-lab-pay-modal #lab-pay-amount { font-size: 17px; padding: 9px 12px; }
        /* --- পেমেন্ট-ক্লিয়ার রসিদ মোডাল --- */
        #erp-lab-receipt-modal #lab-receipt-sheet { box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05); }
        /* v5.3.13: v5.3.12 ডিজাইনটাই — ব্যাকগ্রাউন্ড হোয়াইট, রঙের টোন
           একই (নীল/লাল/হলুদ আগের মতো)। শুধু #tab-lab-এর বিলিং ফর্ম +
           বাকি লিস্ট কার্ড ও Collect due মোডাল। A4 শিট (সাদা কাগজ),
           হিস্ট্রি কার্ড ও রসিদ মোডাল আগের মতোই থাকে। প্রিন্ট CSS
           ছোঁয়া হয়নি। */
        #tab-lab .lab-std-form,
        #tab-lab .lab-std-due {
            background: #ffffff;
            border-color: #e2e8f0;
            color: #0f172a;
            color-scheme: light;
        }
        #tab-lab .lab-std-form > .lab-bill-head {
            border-bottom: 1px solid #e2e8f0;
            padding-bottom: 10px;
        }
        #tab-lab .lab-std-form > .lab-bill-head h6 { font-size: 15px; color: #0f172a; }
        #tab-lab .lab-std-form .lab-memo-no { color: #64748b; }
        #tab-lab .lab-std-form label,
        #tab-lab .lab-std-form .form-label { color: #334155; }
        #tab-lab .lab-std-form .text-muted,
        #tab-lab .lab-std-due .text-muted { color: #64748b; }
        #tab-lab .lab-std-form .form-control,
        #tab-lab .lab-std-form .form-select,
        #erp-lab-pay-modal .form-control,
        #erp-lab-pay-modal .form-select {
            background-color: #ffffff;
            border-color: #cbd5e1;
            color: #0f172a;
        }
        #tab-lab .lab-std-form .form-control:focus,
        #tab-lab .lab-std-form .form-select:focus,
        #erp-lab-pay-modal .form-control:focus,
        #erp-lab-pay-modal .form-select:focus {
            border-color: #60a5fa;
            box-shadow: 0 0 0 2px rgba(96, 165, 250, 0.25);
            background-color: #ffffff;
            color: #0f172a;
        }
        #tab-lab .lab-std-form .form-control::placeholder { color: #94a3b8; }
        #tab-lab .lab-std-form .form-select,
        #erp-lab-pay-modal .form-select {
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%2364748b' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e");
            background-repeat: no-repeat;
            background-position: right 0.75rem center;
            background-size: 16px 12px;
        }
        #tab-lab .lab-std-form .input-group-text { background: #f8fafc; border-color: #cbd5e1; color: #475569; }
        /* v5.3.14: টেস্ট যোগ করার জায়গাটা হালকা নীল — চোখে পড়ে, সিলেক্ট করা সহজ। */
        #tab-lab #lab-test-select,
        #tab-lab #custom-test-name,
        #tab-lab #custom-test-fee {
            background-color: #eff6ff;
        }
        #tab-lab #lab-test-select:focus,
        #tab-lab #custom-test-name:focus,
        #tab-lab #custom-test-fee:focus {
            background-color: #eff6ff;
            border-color: #60a5fa;
        }
        #tab-lab #lab-add-test-btn {
            background-color: #eff6ff;
            border-radius: 8px;
            padding: 2px 8px;
        }
        #tab-lab .lab-std-mode {
            background: #f8fafc;
            border-color: #e2e8f0;
        }
        #tab-lab .lab-std-mode .btn-outline-secondary { color: #475569; }
        #tab-lab .lab-std-mode .btn-outline-secondary:hover { background: #e2e8f0; color: #0f172a; }
        #tab-lab #lab-admitted-patient-box {
            background: #f8fafc;
            border-color: #e2e8f0;
        }
        #tab-lab #selected-lab-tests-list .soft-badge {
            background: transparent;
            border-color: #3b82f6;
            color: #1d4ed8;
        }
        #tab-lab #selected-lab-tests-list .soft-badge .btn { color: #3b82f6; }
        #tab-lab .lab-std-totals {
            background: #f8fafc;
            border-color: #e2e8f0;
        }
        #tab-lab .lab-std-totals .lab-tot-label { color: #64748b; }
        #tab-lab .lab-std-totals .text-danger { color: #dc2626; }
        #tab-lab .lab-std-totals .lab-due-box {
            background: rgba(220, 38, 38, 0.08);
            color: #b91c1c;
        }
        #tab-lab .lab-std-totals .lab-due-box strong { color: #dc2626; }
        #tab-lab .lab-std-form .btn-outline-light { border-color: #cbd5e1; color: #334155; }
        #tab-lab .lab-std-form .btn-outline-light:hover { background: #f1f5f9; color: #0f172a; border-color: #cbd5e1; }
        /* --- বাকি লিস্ট কার্ড (হোয়াইট) --- */
        #tab-lab .lab-std-due > .d-flex:first-child { border-bottom-color: #e2e8f0; }
        #tab-lab .lab-std-due .lab-total-due { color: #64748b; }
        #tab-lab .lab-std-due .lab-total-due strong { color: #0f172a; }
        #tab-lab #lab-due-list-body .lab-memo-box {
            background: #ffffff;
            border-color: #e2e8f0;
        }
        #tab-lab #lab-due-list-body .lab-memo-box:hover {
            box-shadow: 0 4px 14px rgba(15, 23, 42, 0.12);
            transform: translateY(-1px);
        }
        #tab-lab #lab-due-list-body .lab-memo-box .text-muted { color: #64748b; }
        #tab-lab #lab-due-list-body .lab-memo-box .text-danger { color: #dc2626; }
        #tab-lab #lab-due-list-body .bg-light {
            background: #f8fafc;
            color: #64748b;
            border-color: #e2e8f0;
        }
        #tab-lab .lab-collect-btn {
            background: transparent;
            border: 1px solid #cbd5e1;
            color: #334155;
            border-radius: 999px;
            padding: 3px 14px;
        }
        #tab-lab .lab-collect-btn:hover { background: #f1f5f9; color: #0f172a; border-color: #94a3b8; }
        /* --- Collect due মোডাল (হোয়াইট) --- */
        #erp-lab-pay-modal .login-modal-card {
            background: #ffffff;
            border-color: #e2e8f0;
            color: #0f172a;
            color-scheme: light;
        }
        #erp-lab-pay-modal .lab-collect-head { border-bottom: 1px solid #e2e8f0; }
        #erp-lab-pay-modal .lab-collect-head h5 { color: #3b82f6; }
        #erp-lab-pay-modal .lab-memo-no { color: #64748b; }
        #erp-lab-pay-modal .lab-pay-sub { color: #64748b; }
        #erp-lab-pay-modal .close-circle-btn { background: #f1f5f9; border-color: #cbd5e1; color: #334155; }
        #erp-lab-pay-modal .lab-collect-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 12px 10px;
            text-align: center;
        }
        #erp-lab-pay-modal .lab-collect-box-label { color: #64748b; font-size: 13px; }
        #erp-lab-pay-modal .lab-collect-box-val { font-size: 22px; font-weight: 700; color: #0f172a; }
        #erp-lab-pay-modal .lab-collect-box-due {
            background: rgba(220, 38, 38, 0.08);
            border-color: rgba(220, 38, 38, 0.35);
        }
        #erp-lab-pay-modal .lab-collect-box-due .lab-collect-box-label,
        #erp-lab-pay-modal .lab-collect-box-due .lab-collect-box-val { color: #dc2626; }
        #erp-lab-pay-modal .lab-collect-hist-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 2px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 14px;
        }
        #erp-lab-pay-modal .lab-collect-hist-row:last-child { border-bottom: none; }
        #erp-lab-pay-modal .lab-collect-hist-empty { color: #64748b; font-size: 14px; padding: 6px 2px; }
        #erp-lab-pay-modal .lab-pay-amount { text-align: right; }
        #erp-lab-pay-modal .lab-remaining-box {
            background: rgba(234, 179, 8, 0.18);
            color: #854d0e;
        }
        #erp-lab-pay-modal .btn-outline-light { border-color: #cbd5e1; color: #334155; }
        #erp-lab-pay-modal .btn-outline-light:hover { background: #f1f5f9; color: #0f172a; border-color: #cbd5e1; }
        #erp-lab-pay-modal label,
        #erp-lab-pay-modal .form-label { color: #334155; }
        #erp-lab-pay-modal .text-muted { color: #64748b; }
        /* --- v5.3.22: বাকি পরিশোধ মোডাল — ছবির মতো (হেডার ব্যাজ, লাল ব্যানার, লাইভ বাকি) --- */
        #erp-lab-pay-modal .lab-pay-badge { background: #991b1b; color: #ffffff; border-radius: 999px; padding: 3px 12px; font-weight: 700; font-size: 13px; }
        #erp-lab-pay-modal .lab-pay-banner { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; border-radius: 10px; padding: 10px 12px; font-weight: 700; font-size: 14px; }
        #erp-lab-pay-modal #lab-pay-remaining { color: #dc2626; }
        #erp-lab-pay-modal #lab-pay-remaining.is-zero { color: #16a34a; }
        #erp-lab-pay-modal .lab-pay-fulldue-btn { white-space: nowrap; }

        @media (max-width: 768px) {
            #tab-lab .lab-std-sheet { padding: 18px; }
        }
    </style>
</head>
<body>

<div class="container-fluid">
    <div class="row">
        <!-- সংক্ষিপ্ত ও গোছানো সাইডবার -->
        <div class="col-md-3 col-lg-2 sidebar p-3">
            <div class="d-flex align-items-center gap-2 pb-3 mb-2 border-bottom border-secondary border-opacity-25">
                <div class="brand-mark">🏥</div>
                <div class="lh-sm text-truncate">
                    <div class="fw-bold text-white text-truncate" style="font-size: 15.5px;" id="sidebar-clinic-title">স্মার্ট ক্লিনিক</div>
                    <span class="text-white-50" style="font-size: 11.5px;" id="sidebar-role-badge">👑 অ্যাডমিন প্যানেল</span>
                </div>
            </div>

            <div class="nav flex-column" id="sidebar-nav">
                <div class="nav-group-label" data-bn="ওভারভিউ" data-en="OVERVIEW">ওভারভিউ</div>
                <a class="nav-link active" id="nav-dashboard" data-roles="admin" onclick="showTab('dashboard', 'nav-dashboard')">
                    <span class="nav-ico">📊</span><span data-bn="ড্যাশবোর্ড" data-en="Dashboard">ড্যাশবোর্ড</span>
                </a>

                <div class="nav-group-label" data-bn="রোগী ও কেবিন" data-en="PATIENTS & CABINS">রোগী ও কেবিন</div>
                <a class="nav-link" id="nav-patient" data-roles="admin,reception" onclick="showTab('patient', 'nav-patient')">
                    <span class="nav-ico">👤</span><span data-bn="আউটডোর ও সিরিয়াল" data-en="OPD & Serial">আউটডোর ও সিরিয়াল</span>
                </a>
                <a class="nav-link" id="nav-beds" data-roles="admin,reception" onclick="openIpdSubMode('admit')">
                    <span class="nav-ico">🛏️</span><span data-bn="কেবিন ভর্তি" data-en="Cabin Admit">কেবিন ভর্তি</span>
                </a>
                <a class="nav-link" id="nav-ipdlist" data-roles="admin,reception" onclick="openIpdSubMode('list')">
                    <span class="nav-ico">💳</span><span data-bn="ডিসচার্জ ও বিল" data-en="Discharge & Bill">ডিসচার্জ ও বিল</span>
                </a>
                <a class="nav-link" id="nav-history" data-roles="admin,reception,doctor" onclick="showTab('history', 'nav-history')">
                    <span class="nav-ico">📋</span><span data-bn="পেশেন্ট হিস্টোরি" data-en="Patient History">পেশেন্ট হিস্টোরি</span>
                </a>
                <a class="nav-link" id="nav-report-hub" data-roles="admin,reception" onclick="showTab('report-hub', 'nav-report-hub')">
                    <span class="nav-ico">🖨️</span><span data-bn="রিপোর্ট" data-en="Reports">রিপোর্ট</span>
                </a> <!-- v5.3.28: রিপোর্ট হাব — সব রিপোর্টের প্রিন্ট এক জায়গায় (রিসেপশন + অ্যাডমিন) -->

                <div class="nav-group-label" data-bn="ডাক্তার ও ল্যাব" data-en="CLINICAL">ডাক্তার ও ল্যাব</div>
                <a class="nav-link" id="nav-docpay" data-roles="admin,reception" onclick="showTab('docpay', 'nav-docpay')">
                    <span class="nav-ico">👨‍⚕️</span><span data-bn="ডাক্তার হিসাব" data-en="Doctor Ledger">ডাক্তার হিসাব</span>
                </a>
                <a class="nav-link" id="nav-doctors" data-roles="admin,doctor" onclick="showTab('doctors', 'nav-doctors')">
                    <span class="nav-ico">📝</span><span data-bn="ই-প্রেসক্রিপশন" data-en="E-Prescription">ই-প্রেসক্রিপশন</span>
                </a>
                <a class="nav-link" id="nav-lab" data-roles="admin,lab,reception" onclick="showTab('lab', 'nav-lab')">
                    <span class="nav-ico" id="nav-lab-ico">🔬</span><span id="nav-lab-label" data-bn="ল্যাব রিপোর্ট" data-en="Pathology Lab">ল্যাব রিপোর্ট</span>
                </a>
                <!-- v5.3.32: প্যাথোলজি নিজের ডিপার্টমেন্ট — ল্যাব সেকশনের ভেতরে নয়, আলাদা ট্যাব। -->
                <a class="nav-link" id="nav-pathology" data-roles="admin,lab,pathology,reception" onclick="showTab('pathology', 'nav-pathology')">
                    <span class="nav-ico">🧪</span><span data-bn="প্যাথোলজি" data-en="Pathology">প্যাথোলজি</span>
                </a>

                <div class="nav-group-label" data-bn="ফার্মেসি" data-en="PHARMACY">ফার্মেসি</div>
                <a class="nav-link" id="nav-pharmacy" data-roles="admin,pharmacy" onclick="showTab('pharmacy', 'nav-pharmacy')">
                    <span class="nav-ico">💊</span><span data-bn="ফার্মেসি POS" data-en="Pharmacy POS">ফার্মেসি POS</span>
                </a>
                <a class="nav-link" id="nav-inventory" data-roles="admin,pharmacy" onclick="showTab('inventory', 'nav-inventory')">
                    <span class="nav-ico">📦</span><span data-bn="ওষুধ স্টক" data-en="Medicine Stock">ওষুধ স্টক</span>
                </a>

                <div class="nav-group-label" data-bn="ম্যানেজমেন্ট" data-en="MANAGEMENT">ম্যানেজমেন্ট</div>
                <a class="nav-link" id="nav-expenses" data-roles="admin" onclick="showTab('expenses', 'nav-expenses')">
                    <span class="nav-ico">💸</span><span data-bn="ব্যয় ও স্টাফ বেতন" data-en="Costs & Salaries">ব্যয় ও স্টাফ বেতন</span>
                </a>
                <a class="nav-link" id="nav-reports" data-roles="admin" onclick="showTab('reports', 'nav-reports')">
                    <span class="nav-ico">📈</span><span data-bn="আয়-ব্যয় রিপোর্ট" data-en="Income & Expense">আয়-ব্যয় রিপোর্ট</span>
                </a>
                <a class="nav-link" id="nav-passwords" data-roles="admin" onclick="showTab('passwords', 'nav-passwords')">
                    <span class="nav-ico">🔐</span><span data-bn="পাসওয়ার্ড ও রোল" data-en="Access & Roles">পাসওয়ার্ড ও রোল</span>
                </a>
            </div>

            <div class="mt-4 pt-3 border-top border-secondary border-opacity-25 d-none">
                <select id="sidebar-lang-select" onchange="setLanguage(this.value)">
                    <option value="bn">বাংলা</option>
                    <option value="en">English</option>
                </select>
            </div>
        </div>

        <!-- মূল কন্টেন্ট এরিয়া -->
        <div class="col-md-9 col-lg-10 p-3 p-md-4">

            <!-- যেকোনো সাধারণ রিপোর্ট প্রিন্টের সময় অটো হাসপাতাল লেটারহেড -->
            <div class="print-brand-letterhead">
                <div>
                    <h4 class="fw-bold mb-0">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="small text-muted dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end small">
                    <strong>অফিসিয়াল রিপোর্ট</strong><br>
                    <span class="text-muted">তারিখ: ১৯/১১/২০২৬</span>
                </div>
            </div>

            <!-- ক্লিন টপ বার -->
            <div class="top-header d-flex flex-wrap justify-content-between align-items-center px-3 py-2 mb-4">
                <div class="d-flex align-items-center gap-2 gap-md-3 py-1">
                    <div>
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="mb-0 fw-bold text-dark dyn-clinic-name" id="top-clinic-title">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</h5>
                            <button type="button" class="pad-edit-btn no-print-zone" onclick="openClinicBrandModal()" title="হাসপাতালের নাম ও ঠিকানা পরিবর্তন করুন">✏️ নাম এডিট</button>
                        </div>
                        <small class="text-muted" id="role-permission-desc">লাইভ ড্যাশবোর্ড ও একাউন্টস</small>
                    </div>
                    <span class="soft-badge soft-green d-none d-lg-inline-flex">
                        <span class="live-dot"></span> <span id="top-cabin-quick-pill">১৭ খালি • ৩ ভর্তি</span>
                    </span>
                </div>

                <div class="d-flex flex-wrap align-items-center gap-2 py-1">
                    <div class="control-pill">
                        <span class="small text-muted fw-semibold">রোল:</span>
                        <select id="user-role-select" class="form-select form-select-sm fw-bold border-0 bg-transparent py-0 ps-1 pe-4" style="width: auto;" onchange="promptRolePassword(this.value)">
                            <option value="admin">👑 অ্যাডমিন</option>
                            <option value="doctor">👨‍⚕️ ডাক্তার</option>
                            <option value="reception">👤 রিসেপশন</option>
                            <option value="pharmacy">💊 ফার্মেসি</option>
                            <option value="lab">🔬 ল্যাব</option>
                            <option value="pathology">🧪 প্যাথোলজি</option>
                        </select>
                        <button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="openRoleLoginModal(currentUserRole)" title="লগইন পরিবর্তন">🔑</button>
                        <button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="erpLogout()" title="লগ আউট — স্ক্রিন লক হবে">লগ আউট</button>
                    </div>

                    <div class="control-pill">
                        <select id="top-lang-select" class="form-select form-select-sm fw-bold border-0 bg-transparent py-0 ps-1 pe-4" style="width: auto;" onchange="setLanguage(this.value)">
                            <option value="bn">🇧🇩 বাংলা</option>
                            <option value="en">🇬🇧 English</option>
                        </select>
                    </div>
                </div>
            </div>

            <!-- ১. মেইন ড্যাশবোর্ড -->
            <div id="tab-dashboard" class="tab-section active">

                <!-- সংক্ষিপ্ত সময়কাল ও কাস্টম তারিখ ফিল্টার -->
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <h5 class="fw-bold mb-0" data-bn="এক নজরে ক্লিনিকের চিত্র" data-en="Clinic Overview">এক নজরে ক্লিনিকের চিত্র</h5>
                        <small class="text-muted fw-medium" id="period-subtitle-text">আজকের লাইভ হিসাব</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <div class="seg-wrap flex-wrap" id="period-filter-btns">
                            <button type="button" class="btn btn-sm btn-primary period-pill" onclick="setDashboardPeriod('daily')">আজ</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('weekly')">৭ দিন</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('monthly')">১ মাস</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('sixmonths')">৬ মাস</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('yearly')">১ বছর</button>
                        </div>
                        <div class="d-inline-flex align-items-center gap-1 bg-white border rounded-3 px-2 py-1 shadow-sm" title="কাস্টম তারিখ অনুযায়ী লাভ-লস দেখুন">
                            <span class="small">📅</span>
                            <input type="date" id="dash-date-from" class="form-control form-control-sm border-0 py-0 px-1 fw-semibold" style="width: 126px;" data-today onchange="applyCustomDateRange('dash')">
                            <span class="text-muted small fw-bold">→</span>
                            <input type="date" id="dash-date-to" class="form-control form-control-sm border-0 py-0 px-1 fw-semibold" style="width: 126px;" data-today onchange="applyCustomDateRange('dash')">
                        </div>
                    </div>
                </div>

                <!-- ৪টি ভিজ্যুয়াল KPI কার্ড -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="kpi-label"><span class="period-badge-label">আজকের</span> রোগী</span>
                                <span class="kpi-icon" style="background: var(--primary-soft); color: var(--primary);">👥</span>
                            </div>
                            <div class="kpi-value num-font" id="stat-patients">0</div>
                            <small class="text-muted">আউটডোর ও কেবিন</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="kpi-label">ক্লিনিক ও ল্যাব আয়</span>
                                <span class="kpi-icon" style="background: var(--violet-soft); color: var(--violet);">🏥</span>
                            </div>
                            <div class="kpi-value num-font"><span id="stat-clinic-income">0</span> ৳</div>
                            <small class="text-muted">ভিজিট • কেবিন • টেস্ট</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="kpi-label">ফার্মেসি বিক্রি</span>
                                <span class="kpi-icon" style="background: var(--teal-soft); color: var(--teal);">💊</span>
                            </div>
                            <div class="kpi-value num-font"><span id="stat-pharmacy-income">0</span> ৳</div>
                            <small class="text-muted">ওষুধ ক্যাশ ও POS</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card" id="dash-profit-card" style="border-color: #a7f3d0; background: linear-gradient(180deg, #ffffff 0%, #f0fdf4 100%);">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <span class="kpi-label text-success fw-bold" id="dash-profit-label">নিট লাভ (Profit)</span>
                                <span class="kpi-icon" id="dash-profit-icon" style="background: var(--emerald-soft); color: var(--emerald);">📈</span>
                            </div>
                            <div class="kpi-value num-font text-success" id="dash-profit-val-wrap"><span id="stat-net-profit">0</span> ৳</div>
                            <small class="text-danger fw-semibold">মোট ব্যয়: -<span id="stat-doc-expense">0</span> ৳</small>
                        </div>
                    </div>
                </div>

                <!-- ওষুধ স্টক ভ্যালু (v5.3, শুধু অ্যাডমিন দেখবে) -->
                <div class="stat-card p-3 mb-4 no-print-zone" id="dash-stock-value-card" style="display:none;">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div><span class="fw-bold">💊 ওষুধ স্টক ভ্যালু</span> <small class="text-muted">— মোট কত টাকার ওষুধ স্টকে আছে (শুধু অ্যাডমিন)</small></div>
                        <div class="text-end"><span class="fs-4 fw-bold text-primary num-font"><span id="dash-stock-value">0</span> ৳</span> <small class="text-muted">(<span id="dash-stock-qty">0</span> পাতা • <span id="dash-stock-types">0</span> টি ওষুধ)</small></div>
                    </div>
                </div>

                <!-- ভিজ্যুয়াল ইনকাম গ্রাফ + কুইক অ্যাকশন টাইলস -->
                <div class="row g-3 mb-4">
                    <div class="col-lg-7">
                        <div class="stat-card p-3 h-100 d-flex flex-column justify-content-between">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold">📊 আয়ের উৎস ও লাভের অনুপাত</span>
                                <div class="d-flex gap-3">
                                    <a onclick="showTab('expenses', 'nav-expenses')" class="small fw-bold text-danger text-decoration-none" style="cursor:pointer;">+ ব্যয় ও বেতন এন্ট্রি</a>
                                    <a onclick="showTab('reports', 'nav-reports')" class="small fw-bold text-primary text-decoration-none" style="cursor:pointer;">বিস্তারিত রিপোর্ট →</a>
                                </div>
                            </div>
                            <div class="stacked-bar my-2" id="dash-revenue-bar">
                                <div class="stacked-seg" style="width:55%; background:#2563eb;"></div>
                                <div class="stacked-seg" style="width:25%; background:#7c3aed;"></div>
                                <div class="stacked-seg" style="width:20%; background:#0d9488;"></div>
                            </div>
                            <div class="row g-2 mt-1 small" id="dash-revenue-legend"></div>
                        </div>
                    </div>

                    <div class="col-lg-5">
                        <div class="row g-2 h-100">
                            <div class="col-6">
                                <button type="button" onclick="showTab('patient', 'nav-patient')" class="quick-tile h-100">
                                    <span class="quick-tile-ico">👤</span>
                                    <div>
                                        <div class="fw-bold text-dark lh-sm">রোগী সিরিয়াল</div>
                                        <small class="text-muted">OPD ও ফোন</small>
                                    </div>
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" onclick="openIpdSubMode('admit')" class="quick-tile h-100">
                                    <span class="quick-tile-ico">🛏️</span>
                                    <div>
                                        <div class="fw-bold text-dark lh-sm">কেবিন ভর্তি</div>
                                        <small class="text-muted">৫ তলা ম্যাপ</small>
                                    </div>
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" onclick="openIpdSubMode('list')" class="quick-tile h-100">
                                    <span class="quick-tile-ico">💳</span>
                                    <div>
                                        <div class="fw-bold text-dark lh-sm">কেবিন ডিসচার্জ</div>
                                        <small class="text-muted">বিল ও রিলিজ</small>
                                    </div>
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" onclick="showTab('pharmacy', 'nav-pharmacy')" class="quick-tile h-100">
                                    <span class="quick-tile-ico">💊</span>
                                    <div>
                                        <div class="fw-bold text-dark lh-sm">ফার্মেসি POS</div>
                                        <small class="text-muted">ওষুধ বিক্রি</small>
                                    </div>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- সাম্প্রতিক রোগী তালিকা -->
                <div class="stat-card p-3 p-md-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                        <h6 class="fw-bold mb-0">সাম্প্রতিক রোগী তালিকা</h6>
                        <div class="d-flex gap-2">
                            <button onclick="showTab('patient', 'nav-patient')" class="btn btn-primary btn-sm">+ নতুন রোগী</button>
                            <button onclick="openIpdSubMode('list')" class="btn btn-outline-secondary btn-sm">ভর্তি তালিকা</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>তারিখ</th>
                                    <th>টোকেন</th>
                                    <th>রোগীর নাম</th>
                                    <th>ডাক্তার</th>
                                    <th>অবস্থান</th>
                                    <th>জমা</th>
                                    <th class="text-end">অ্যাকশন</th>
                                </tr>
                            </thead>
                            <tbody id="recent-patients-body"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ২. আউটডোর ও ফোন সিরিয়াল (OPD) -->
            <div id="tab-patient" class="tab-section">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <h5 class="fw-bold mb-0">আউটডোর ভিজিট ও ফোন সিরিয়াল</h5>
                        <small class="text-muted">সরাসরি রোগী এন্ট্রি অথবা ফোনে অগ্রিম সিরিয়াল বুকিং</small>
                    </div>
                    <div class="d-flex gap-2">
                        <button onclick="openIpdSubMode('admit')" class="btn btn-outline-secondary btn-sm">🛏️ কেবিন ভর্তি</button>
                        <button onclick="showTab('dashboard', 'nav-dashboard')" class="btn btn-outline-secondary btn-sm admin-only-btn">← ড্যাশবোর্ড</button>
                    </div>
                </div>

                <!-- v5.3.4: ডাক্তার-ভিত্তিক সিরিয়াল কাউন্টার -->
                <div class="stat-card p-3 mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">🩺 ডাক্তার-ভিত্তিক আজকের সিরিয়াল অবস্থা</h6>
                            <small class="text-muted">কোন ডাক্তারের কয়টি সিরিয়াল আছে তা সরাসরি দেখুন (ডাক্তার সিলেক্ট করতে কার্ডে ক্লিক করুন)</small>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="soft-badge soft-blue" id="doc-serial-board-date-badge">আজ</span>
                        </div>
                    </div>
                    <div id="doc-wise-serial-board" class="row g-2"></div>
                </div>

                <div class="stat-card p-3 p-md-4 mb-4">
                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <button type="button" id="btn-opd-walkin" onclick="setOpdBookingMode('Walk-in')" class="btn btn-primary w-100 py-2">
                                👤 সরাসরি ভিজিট (Walk-in OPD)
                            </button>
                        </div>
                        <div class="col-md-6">
                            <button type="button" id="btn-opd-phone" onclick="setOpdBookingMode('Phone')" class="btn btn-outline-secondary w-100 py-2">
                                📞 ফোনে অগ্রিম সিরিয়াল
                            </button>
                        </div>
                    </div>

                    <div id="patient-alert"></div>
                    <form onsubmit="addOpdPatient(event)">
                        <input type="hidden" id="p-booking-mode" value="Walk-in">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">তারিখ *</label>
                                <input type="date" id="p-date" class="form-control fw-semibold" data-today required onchange="renderDocWiseSerialBoard()">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">রোগীর নাম *</label>
                                <input type="text" id="p-name" class="form-control fw-semibold" required placeholder="Md. Rafiqul Islam">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">মোবাইল নম্বর *</label>
                                <input type="text" id="p-phone" class="form-control fw-semibold" required placeholder="017xxxxxxxx">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">বয়স ও লিঙ্গ</label>
                                <div class="input-group">
                                    <input type="number" id="p-age" class="form-control" value="35" placeholder="বয়স">
                                    <select id="p-gender" class="form-select">
                                        <option value="Male">পুরুষ</option>
                                        <option value="Female">মহিলা</option>
                                    </select>
                                </div>
                            </div>

                            <div class="col-md-5">
                                <label class="form-label small fw-bold mb-1">ডাক্তার নির্বাচন / কাস্টম নাম *</label>
                                <select id="p-doctor" class="form-select fw-semibold" onchange="updateDocFee()"></select>
                                <div id="p-custom-doctor-wrap" class="mt-2" style="display:none;">
                                    <input type="text" id="p-custom-doctor" class="form-control form-control-sm fw-semibold border-primary" placeholder="✏️ কাস্টম ডাক্তারের নাম লিখুন (যেমন: Dr. Rahim Uddin)...">
                                </div>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold mb-1">রক্তের গ্রুপ</label>
                                <select id="p-blood" class="form-select">
                                    <option value="A+">A+</option>
                                    <option value="A-">A-</option>
                                    <option value="B+">B+</option>
                                    <option value="B-">B-</option>
                                    <option value="O+">O+</option>
                                    <option value="O-">O-</option>
                                    <option value="AB+">AB+</option>
                                    <option value="AB-">AB-</option>
                                    <option value="জানা নেই">জানা নেই</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">ভিজিট ফি (৳)</label>
                                <input type="number" id="p-doc-fee" class="form-control fw-bold" value="700" required>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-bold mb-1">ছাড় (৳)</label>
                                <input type="number" id="p-discount" class="form-control" value="0">
                            </div>

                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">পেমেন্ট মাধ্যম</label>
                                <select id="p-method" class="form-select fw-semibold">
                                    <option value="Cash">💵 Cash (নগদ)</option>
                                    <option value="bKash">📱 bKash</option>
                                    <option value="Nagad">📲 Nagad</option>
                                    <option value="Card">💳 Card</option>
                                    <option value="Phone Booking (Pay at Counter)">📞 ফোন বুকিং (পরে দিবে)</option>
                                </select>
                            </div>
                            <div class="col-md-8 d-flex align-items-end">
                                <button type="submit" id="btn-opd-submit" class="btn btn-primary w-100 py-2">
                                    ✓ সিরিয়াল টোকেন ও মেমো তৈরি করুন
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- v5.3.5: ডাক্তার-ভিত্তিক সিরিয়াল ওয়েটিং লিস্ট (OPD / ফোন / OT) -->
                <div class="stat-card p-3 mb-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">⏳ ডাক্তার-ভিত্তিক সিরিয়াল ওয়েটিং লিস্ট</h6>
                            <small class="text-muted">প্রতিটি ডাক্তারের রোগীদের সিরিয়াল নম্বর অনুযায়ী তালিকা (OPD, ফোন ও OT)</small>
                        </div>
                        <span class="soft-badge soft-blue" id="doc-waitlist-count-badge">০ জন</span>
                    </div>
                    <div id="doc-waitlist-pills" class="d-flex flex-wrap gap-1 mb-3"></div>
                    <div id="doc-serial-waitlist-container" class="d-flex flex-column gap-3"></div>
                </div>

                <!-- ফোন সিরিয়াল কিউ -->
                <div class="stat-card p-3 mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0">📞 অগ্রিম ফোন সিরিয়াল তালিকা</h6>
                        <span class="soft-badge soft-amber" id="phone-serial-count-badge">0 টি সিরিয়াল</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>তারিখ</th>
                                    <th>টোকেন</th>
                                    <th>রোগী</th>
                                    <th>মোবাইল</th>
                                    <th>ডাক্তার</th>
                                    <th>স্ট্যাটাস</th>
                                    <th class="text-end">অ্যাকশন</th>
                                </tr>
                            </thead>
                            <tbody id="phone-serial-list-body"></tbody>
                        </table>
                    </div>
                </div>

                <!-- সকল রোগীর হিস্ট্রি -->
                <div class="stat-card p-3 p-md-4">
                    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                        <h6 class="fw-bold mb-0">🗂️ সকল রোগীর হিস্ট্রি</h6>
                        <div class="d-flex gap-2 align-items-center">
                            <div class="input-group input-group-sm" style="width: 260px;">
                                <span class="input-group-text bg-light border-end-0">🔍</span>
                                <input type="text" id="master-patient-search" class="form-control border-start-0" placeholder="নাম, মোবাইল বা টোকেন..." oninput="renderAll()">
                            </div>
                            <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">🖨️ প্রিন্ট</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead>
                                <tr>
                                    <th>টোকেন</th>
                                    <th>রোগীর তথ্য</th>
                                    <th>মোবাইল</th>
                                    <th>ডাক্তার</th>
                                    <th>ধরন / কেবিন</th>
                                    <th>ল্যাব ও ওষুধ</th>
                                    <th>হিসাব</th>
                                    <th class="text-end">অ্যাকশন</th>
                                </tr>
                            </thead>
                            <tbody id="master-patient-history-body"></tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- ২ক. পেশেন্ট হিস্টোরি -->
            <div id="tab-history" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">📋 পেশেন্ট হিস্টোরি</h5>
                        <small class="text-muted">একজন রোগীর সব ভিজিট, ভর্তি, বিল, ল্যাব, প্রেসক্রিপশন ও ফার্মেসি কেনা — তারিখ অনুযায়ী (নতুন আগে) • ডিসচার্জ হয়ে সব কাজ সম্পূর্ণ হলে তবেই দেখাবে</small>
                    </div>
                    <button onclick="showTab('patient', 'nav-patient')" class="btn btn-outline-secondary btn-sm">← আউটডোর ও সিরিয়াল</button>
                </div>
                <!-- v5.3.21: একীভূত পেশেন্ট হিস্ট্রি — সব রোগীর ভর্তি / ওটি / সিরিয়াল এক টেবিলে (নতুন আগে) -->
                <div class="stat-card p-3 mb-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">📋 সকল রোগীর হিস্ট্রি — ভর্তি / ওটি / সিরিয়াল</h6>
                            <small class="text-muted">ডিসচার্জ হয়ে সব কাজ সম্পূর্ণ (ল্যাব বকেয়া নেই) হলে রেকর্ড নিজে থেকে এখানে জমা হয় (নতুন আগে)</small>
                        </div>
                        <span class="soft-badge soft-blue" id="unified-history-count">০ জন</span>
                    </div>
                    <div class="d-flex flex-wrap gap-2 mb-2">
                        <div class="input-group input-group-sm" style="min-width: 220px; flex: 1;">
                            <span class="input-group-text bg-light border-end-0">🔍</span>
                            <input type="text" id="unified-history-search" class="form-control border-start-0" placeholder="নাম বা মোবাইল নম্বর দিয়ে খুঁজুন..." oninput="renderUnifiedPatientHistory()">
                        </div>
                        <select id="unified-history-type-filter" class="form-select form-select-sm" style="width: 130px;" onchange="renderUnifiedPatientHistory()">
                            <option value="ALL">সব ধরন</option>
                            <option value="ভর্তি">ভর্তি</option>
                            <option value="সিরিয়াল">সিরিয়াল</option>
                            <option value="ওটি">ওটি</option>
                        </select>
                        <button type="button" class="btn btn-success btn-sm" onclick="exportUnifiedPatientHistoryCsv()">📥 এক্সেল ডাউনলোড</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead>
                                <tr>
                                    <th>তারিখ</th>
                                    <th>রোগীর নাম</th>
                                    <th>সিরিয়াল/আইপিডি নম্বর</th>
                                    <th>মোবাইল নম্বর</th>
                                    <th>ধরন</th>
                                    <th>বিবরণ</th>
                                </tr>
                            </thead>
                            <tbody id="unified-history-body"></tbody>
                        </table>
                    </div>
                </div>
                <div class="stat-card p-3 mb-3 no-print-zone">
                    <div class="input-group">
                        <span class="input-group-text bg-light">🔍</span>
                        <input type="text" id="history-search-input" class="form-control" placeholder="রোগীর নাম বা মোবাইল নম্বর লিখুন..." oninput="renderPatientHistory()">
                        <button type="button" class="btn btn-outline-secondary" onclick="clearHistorySearch()">✕</button>
                    </div>
                    <div id="history-search-results" class="mt-2"></div>
                </div>
                <div id="history-patient-card" class="stat-card p-3 mb-3"></div>
                <div id="history-timeline" class="stat-card p-3"></div>
            </div>

            <!-- ৩ ও ৪. কেবিন ভর্তি ও ডিসচার্জ -->
            <div id="tab-beds" class="tab-section">
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <button type="button" id="btn-ipd-mode-admit" onclick="openIpdSubMode('admit')" class="btn btn-primary w-100 sub-mode-btn">
                            🛏️ কেবিন ম্যাপ ও নতুন ভর্তি
                        </button>
                    </div>
                    <div class="col-md-6">
                        <button type="button" id="btn-ipd-mode-list" onclick="openIpdSubMode('list')" class="btn btn-outline-secondary w-100 sub-mode-btn">
                            💳 ভর্তি রোগীর তালিকা ও ডিসচার্জ
                        </button>
                    </div>
                </div>

                <!-- পেমেন্ট ক্লিয়ার ও ডিসচার্জ প্যানেল -->
                <div class="discharge-drawer mb-4" id="payment-clear-discharge-box" style="display: none;">
                    <div class="d-flex justify-content-between align-items-start border-bottom pb-2 mb-3">
                        <div>
                            <h5 class="fw-bold mb-0">💳 ফাইনাল বিল ও কেবিন ডিসচার্জ</h5>
                            <small class="text-muted">বিল পরিশোধ করলেই কেবিনটি নতুন রোগীর জন্য খালি হয়ে যাবে</small>
                        </div>
                        <button type="button" class="close-circle-btn" onclick="closeDischargePanel()" aria-label="Close" title="প্যানেল লুকান">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                        </button>
                    </div>

                    <form onsubmit="confirmPaymentClearAndDischarge(event)">
                        <input type="hidden" id="dis-bed-id">
                        <div class="row g-3 mb-3">
                            <div class="col-md-5">
                                <label class="small fw-bold mb-1">ভর্তি রোগী নির্বাচন</label>
                                <select id="dis-select-booked-patient" class="form-select fw-bold" onchange="openDischargePanel(Number(this.value))"></select>
                            </div>
                            <div class="col-md-4">
                                <label class="small fw-bold mb-1">বরাদ্দ কেবিন</label>
                                <input type="text" id="dis-cabin-info" class="form-control fw-semibold bg-light" readonly>
                                <input type="hidden" id="dis-patient-name">
                            </div>
                            <div class="col-md-3">
                                <label class="small fw-bold mb-1">মোট অবস্থান (দিন)</label>
                                <div class="input-group">
                                    <input type="number" id="dis-days" class="form-control fw-bold text-center" value="2" min="1" oninput="recalcDischargeBill()">
                                    <span class="input-group-text bg-light">দিন</span>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3 align-items-end">
                            <div class="col-md-4">
                                <label class="small fw-bold mb-1">🕒 ভর্তির তারিখ ও সময় (ফিক্সড)</label>
                                <input type="text" id="dis-admit-datetime-view" class="form-control form-control-sm fw-semibold bg-light" readonly>
                                <input type="hidden" id="dis-admit-date-raw">
                                <input type="hidden" id="dis-admit-time-raw">
                            </div>
                            <div class="col-6 col-md-3">
                                <label class="small fw-bold mb-1">রিলিজের তারিখ *</label>
                                <input type="date" id="dis-date" class="form-control form-control-sm fw-semibold" data-today required onchange="updateDischargeStayDuration(true)">
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="small fw-bold mb-1">রিলিজের সময় *</label>
                                <input type="time" id="dis-time" class="form-control form-control-sm fw-semibold" required onchange="updateDischargeStayDuration(true)">
                            </div>
                            <div class="col-md-3">
                                <div class="p-2 rounded-3 border bg-light text-center">
                                    <small class="text-muted d-block" style="font-size:11px;">⏱️ মোট অবস্থানকাল</small>
                                    <strong class="text-primary small" id="dis-stay-duration-view">—</strong>
                                </div>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 bg-light border h-100">
                                    <small class="text-muted fw-bold d-block">কেবিন ভাড়া</small>
                                    <div class="fs-5 fw-bold mt-1"><span id="dis-cabin-rent-total-view">0</span> ৳</div>
                                    <small class="text-muted" id="dis-cabin-calc-formula">(2 দিন × 2500 ৳)</small>
                                    <input type="number" id="dis-rate" class="d-none" readonly>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 bg-light border h-100">
                                    <small class="text-muted fw-bold d-block">ওষুধ বকেয়া (৳)</small>
                                    <input type="number" id="dis-med-due" class="form-control form-control-sm fw-bold text-danger mt-1 bg-light" value="0" readonly title="কেবিনের ওষুধ বকেয়া থেকে অটো — হাতে বদলানো যাবে না">
                                    <small class="text-muted d-block mt-1 text-truncate" id="dis-med-items-text">অটো যুক্ত</small>
                                    <div id="dis-med-items-box" style="display:none;"></div>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 bg-light border h-100">
                                    <small class="text-muted fw-bold d-block">ল্যাব ও অন্যান্য (৳)</small>
                                    <div class="d-flex gap-1 mt-1">
                                        <input type="number" id="dis-lab-due" class="form-control form-control-sm fw-bold bg-light" value="0" title="ল্যাব বকেয়া (অটো — হাতে বদলানো যাবে না)" readonly>
                                        <input type="number" id="dis-extra-fee" class="form-control form-control-sm" value="0" placeholder="OT/অন্যান্য" oninput="recalcDischargeBill()">
                                    </div>
                                    <small class="text-muted d-block mt-1 text-truncate" id="dis-lab-items-text">ল্যাব বকেয়া</small>
                                </div>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="p-3 rounded-3 border h-100" style="background: var(--rose-soft); border-color: #fecaca !important;">
                                    <div class="d-flex justify-content-between small">
                                        <span>মোট বিল:</span><strong><span id="dis-total-bill-view">0</span> ৳</strong>
                                        <input type="hidden" id="dis-total-bill">
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center small text-success">
                                        <span>ছাড় (৳):</span><strong><input type="number" id="dis-discount" class="form-control form-control-sm fw-bold text-success d-inline-block" style="width: 88px;" value="0" min="0" oninput="recalcDischargeBill()"> ৳</strong>
                                    </div>
                                    <div class="d-flex justify-content-between small text-success border-bottom pb-1 mb-1">
                                        <span>অগ্রিম জমা:</span><strong>-<span id="dis-advance-paid-view">0</span> ৳</strong>
                                        <input type="hidden" id="dis-advance-paid">
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center small">
                                        <span>পরিশোধযোগ্য (৳):</span><strong><input type="number" id="dis-due-amount" class="form-control form-control-sm fw-bold text-danger d-inline-block" style="width: 88px;" value="0" min="0" oninput="recalcDischargeBill()"> ৳</strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center">
                                        <span class="fw-bold small">নেট বকেয়া:</span>
                                        <strong class="fs-5 text-danger" id="dis-net-due-wrap"><span id="dis-due-amount-view">0</span> ৳</strong>
                                    </div>
                                    <div id="dis-overpay-warn" class="alert alert-danger py-1 px-2 small mb-0 mt-2" style="display:none;"></div>
                                    <div id="dis-disc-cap-warn" class="alert alert-danger py-1 px-2 small mb-0 mt-2" style="display:none;"></div>
                                    <div id="dis-due-block-warn" class="alert alert-danger py-1 px-2 small mb-0 mt-2" style="display:none;"></div>
                                </div>
                            </div>
                        </div>

                        <div class="p-3 rounded-3 bg-light border mb-3" id="dis-detailed-med-log-card">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="small fw-bold">বকেয়া ওষুধ ও ল্যাব মেমো বিবরণ</span>
                                <span class="soft-badge soft-slate" id="dis-med-log-count-badge">বিস্তারিত</span>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-sm bg-white table-bordered align-middle mb-0 small">
                                    <thead>
                                        <tr>
                                            <th>সময়</th>
                                            <th>মেমো</th>
                                            <th>রোগী ও কেবিন</th>
                                            <th>বিবরণ</th>
                                            <th class="text-end">টাকা</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dis-detailed-med-log-body"></tbody>
                                </table>
                            </div>
                        </div>

                        <div class="row g-2 align-items-end">
                            <div class="col-md-4">
                                <label class="small fw-bold mb-1">পেমেন্ট মাধ্যম</label>
                                <select id="dis-pay-method" class="form-select fw-semibold">
                                    <option value="Cash">💵 Cash (নগদ)</option>
                                    <option value="bKash">📱 bKash</option>
                                    <option value="Nagad">📲 Nagad</option>
                                    <option value="Card">💳 Card</option>
                                </select>
                            </div>
                            <div class="col-md-8">
                                <button type="submit" id="dis-release-btn" class="btn btn-primary w-100 py-2" disabled>
                                    ✓ পেমেন্ট ক্লিয়ার ও রিলিজ দিন
                                </button>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- সাব-ভিউ ১: কেবিনে রোগী ভর্তি -->
                <div id="ipd-subview-admit">
                    <div class="admit-drawer mb-3" id="visual-cabin-admit-box">
                        <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2">
                            <h6 class="fw-bold mb-0">🛏️ নতুন রোগী কেবিন ভর্তি <small class="text-muted fw-normal">(নিচের যেকোনো খালি কেবিনে ক্লিক করুন)</small></h6>
                            <span class="soft-badge soft-blue" id="selected-cabin-badge">✓ 1st Floor - Cabin-102</span>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <button type="button" id="btn-admit-mode-normal" onclick="setIpdAdmitMode('normal')" class="btn btn-primary btn-sm w-100 py-2">
                                    🛏️ সাধারণ কেবিন ভর্তি (Normal Admit)
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" id="btn-admit-mode-ot" onclick="setIpdAdmitMode('ot')" class="btn btn-outline-secondary btn-sm w-100 py-2">
                                    🔪 OT রোগী ভর্তি (OT Patient Admitted)
                                </button>
                            </div>
                        </div>
                        <div id="admit-room-alert"></div>
                        <form onsubmit="confirmVisualCabinAdmission(event)">
                            <input type="hidden" id="selected-cabin-id" value="102">
                            <input type="hidden" id="ipd-admit-type" value="normal">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-3">
                                    <label class="small fw-bold mb-1">কেবিন</label>
                                    <input type="text" id="selected-cabin-display" class="form-control form-control-sm fw-bold bg-light" value="1st Floor — Cabin-102 (Non-AC Cabin)" readonly>
                                </div>
                                <div class="col-md-3">
                                    <label class="small fw-bold mb-1">রোগীর নাম *</label>
                                    <input type="text" id="ipd-patient-name" class="form-control form-control-sm fw-semibold" required placeholder="Md. Hasan Ali">
                                </div>
                                <div class="col-md-2">
                                    <label class="small fw-bold mb-1">মোবাইল ও বয়স</label>
                                    <div class="input-group input-group-sm">
                                        <input type="text" id="ipd-patient-phone" class="form-control" placeholder="017...">
                                        <input type="number" id="ipd-patient-age" class="form-control" style="max-width:54px;" value="40">
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <label class="small fw-bold mb-1">ডাক্তার / সার্জন</label>
                                    <select id="ipd-doctor" class="form-select form-select-sm"></select>
                                </div>
                                <div class="col-6 col-md-1">
                                    <label class="small fw-bold mb-1">ভাড়া/দিন</label>
                                    <input type="number" id="ipd-cabin-rate" class="form-control form-control-sm fw-bold" value="1500" required>
                                </div>
                                <div class="col-6 col-md-1">
                                    <label class="small fw-bold mb-1">অগ্রিম</label>
                                    <input type="number" id="ipd-advance-paid" class="form-control form-control-sm fw-bold" value="1000" required>
                                </div>
                            </div>
                            <div class="row g-2 mt-2">
                                <div class="col-md-4">
                                    <label class="small fw-bold mb-1">ভর্তির তারিখ *</label>
                                    <input type="date" id="ipd-admit-date" class="form-control form-control-sm fw-semibold" data-today required>
                                </div>
                            </div>

                            <!-- OT Patient Admitted অতিরিক্ত তথ্য -->
                            <div id="ipd-ot-fields-box" style="display: none;" class="row g-2 mt-2 p-2 rounded-3 bg-light border mx-0">
                                <div class="col-md-6">
                                    <label class="small fw-bold text-danger mb-1">🔪 অপারেশনের নাম (OT Procedure) *</label>
                                    <input type="text" id="ipd-ot-procedure" list="ot-procedure-datalist" class="form-control form-control-sm fw-semibold" placeholder="যেমন: Appendectomy / C-Section / Hernia Repair">
                                    <datalist id="ot-procedure-datalist">
                                        <option value="Caesarean Section (C-Section)">
                                        <option value="Appendectomy">
                                        <option value="Laparoscopic Cholecystectomy">
                                        <option value="Hernia Repair">
                                        <option value="Orthopedic Fracture Fixation">
                                        <option value="D&C / Minor OT">
                                    </datalist>
                                </div>
                                <div class="col-md-3">
                                    <label class="small fw-bold text-danger mb-1">অপারেশনের তারিখ</label>
                                    <input type="date" id="ipd-ot-date" class="form-control form-control-sm fw-semibold" data-today>
                                </div>
                                <div class="col-md-3">
                                    <label class="small fw-bold text-danger mb-1">OT চার্জ / প্যাকেজ (৳)</label>
                                    <input type="number" id="ipd-ot-fee" class="form-control form-control-sm fw-bold text-danger" value="15000" min="0">
                                </div>
                            </div>

                            <div class="mt-2">
                                <button type="submit" id="btn-ipd-admit-submit" class="btn btn-primary btn-sm w-100 py-2">✓ কেবিন ভর্তি নিশ্চিত করুন</button>
                            </div>
                        </form>
                    </div>

                    <!-- ফ্লোর ফিল্টার ও নতুন কেবিন বাটন -->
                    <div class="stat-card p-3 mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex flex-wrap align-items-center gap-1" id="floor-filter-buttons">
                                <select id="floor-dropdown-select" class="d-none" onchange="filterFloor(this.value)">
                                    <option value="ALL">ALL</option>
                                    <option value="1st Floor">1st Floor</option>
                                    <option value="2nd Floor">2nd Floor</option>
                                    <option value="3rd Floor">3rd Floor</option>
                                    <option value="4th Floor">4th Floor</option>
                                    <option value="5th Floor">5th Floor</option>
                                </select>
                                <button class="btn btn-sm btn-primary floor-pill" onclick="filterFloor('ALL')">সব ফ্লোর</button>
                                <button class="btn btn-sm btn-outline-secondary floor-pill" onclick="filterFloor('1st Floor')">১ম তলা</button>
                                <button class="btn btn-sm btn-outline-secondary floor-pill" onclick="filterFloor('2nd Floor')">২য় তলা</button>
                                <button class="btn btn-sm btn-outline-secondary floor-pill" onclick="filterFloor('3rd Floor')">৩য় তলা</button>
                                <button class="btn btn-sm btn-outline-secondary floor-pill" onclick="filterFloor('4th Floor')">৪র্থ তলা</button>
                                <button class="btn btn-sm btn-outline-secondary floor-pill" onclick="filterFloor('5th Floor')">৫ম তলা</button>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <span class="soft-badge soft-green">🟢 খালি: <strong id="count-free-beds">0</strong></span>
                                <span class="soft-badge soft-red">🔴 বুকড: <strong id="count-booked-beds">0</strong></span>
                                <button class="btn btn-sm btn-outline-secondary py-1" type="button" onclick="document.getElementById('new-cabin-collapse').style.display = document.getElementById('new-cabin-collapse').style.display === 'none' ? 'block' : 'none'">+ নতুন কেবিন</button>
                            </div>
                        </div>

                        <div id="new-cabin-collapse" style="display: none;" class="mt-3 pt-3 border-top">
                            <div id="room-entry-alert"></div>
                            <form onsubmit="addNewRoomEntry(event)">
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-3">
                                        <select id="nr-floor" class="form-select form-select-sm">
                                            <option value="1st Floor">1st Floor</option>
                                            <option value="2nd Floor">2nd Floor</option>
                                            <option value="3rd Floor">3rd Floor</option>
                                            <option value="4th Floor">4th Floor</option>
                                            <option value="5th Floor">5th Floor</option>
                                        </select>
                                    </div>
                                    <div class="col-md-3">
                                        <input type="text" id="nr-name" class="form-control form-control-sm" required placeholder="কেবিন নং (Cabin-105)">
                                    </div>
                                    <div class="col-md-3">
                                        <select id="nr-type" class="form-select form-select-sm">
                                            <option value="AC Cabin">❄️ AC Cabin</option>
                                            <option value="Non-AC Cabin">🌀 Non-AC Cabin</option>
                                            <option value="VIP AC Cabin">👑 VIP AC Cabin</option>
                                            <option value="General Bed">🛏️ General Bed</option>
                                            <option value="ICU Bed">🏥 ICU Bed</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <input type="number" id="nr-rate" class="form-control form-control-sm" value="2500" required placeholder="ভাড়া ৳">
                                    </div>
                                    <div class="col-md-1">
                                        <button type="submit" class="btn btn-primary btn-sm w-100">যোগ</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div id="floor-wise-visual-container"></div>
                </div>

                <!-- সাব-ভিউ ২: ভর্তি তালিকা ও ডিসচার্জ -->
                <div id="ipd-subview-list" style="display: none;">
                    <div id="discharge-success-alert"></div>

                    <div class="stat-card p-3 p-md-4 mb-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold mb-0">বর্তমানে ভর্তি রোগীদের তালিকা</h6>
                            <button onclick="openIpdSubMode('admit')" class="btn btn-outline-secondary btn-sm">+ নতুন ভর্তি</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>তারিখ</th>
                                        <th>কেবিন</th>
                                        <th>ধরন</th>
                                        <th>রোগীর নাম</th>
                                        <th>ডাক্তার</th>
                                        <th>ভাড়া/দিন</th>
                                        <th>অগ্রিম</th>
                                        <th>ওষুধ ও ল্যাব বকেয়া</th>
                                        <th class="text-end">অ্যাকশন</th>
                                    </tr>
                                </thead>
                                <tbody id="active-ipd-patients-body"></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="stat-card p-3 p-md-4">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold mb-0">রিলিজ হওয়া রোগীদের হিস্ট্রি ও ভাউচার</h6>
                            <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">🖨️ তালিকা প্রিন্ট</button>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>ভাউচার নং</th>
                                        <th>তারিখ</th>
                                        <th>রোগীর নাম</th>
                                        <th>কেবিন</th>
                                        <th>অবস্থান</th>
                                        <th>মোট বিল</th>
                                        <th>নগদ পরিশোধ</th>
                                        <th>বকেয়া</th>
                                        <th>স্ট্যাটাস</th>
                                        <th class="text-end">অ্যাকশন</th>
                                    </tr>
                                </thead>
                                <tbody id="discharged-patients-history-body"></tbody>
                            </table>
                        </div>
                        <input type="hidden" id="ipd-master-patient-search">
                        <tbody id="ipd-master-patient-history-body" class="d-none"></tbody>
                    </div>
                </div>
            </div>

            <!-- ৫. ডাক্তার হিসাব -->
            <div id="tab-docpay" class="tab-section">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <h5 class="fw-bold mb-0">ডাক্তার কমিশন ও রোগী হিসাব</h5>
                        <small class="text-muted" id="doc-table-date-label">আজকের হিসাব</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <input type="date" id="doc-filter-date" class="form-control form-control-sm fw-semibold" style="width: 150px;" data-today onchange="setDocFilterDate(this.value)">
                        <button class="btn btn-sm btn-primary" id="btn-date-today" onclick="setDocFilterDate(erpTodayStr())">আজ</button>
                        <button class="btn btn-sm btn-outline-secondary" id="btn-date-yesterday" onclick="setDocFilterDate(erpYesterdayStr())">গতকাল</button>
                        <button class="btn btn-sm btn-outline-secondary" id="btn-date-all" onclick="setDocFilterDate('ALL')">সব তারিখ</button>
                        <span class="soft-badge soft-blue" id="date-total-patients-badge">0 জন</span>
                    </div>
                </div>

                <div class="stat-card p-3 mb-4">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead>
                                <tr>
                                    <th>ডাক্তার ও রুম</th>
                                    <th style="width: 95px;">ভিজিট ফি</th>
                                    <th style="width: 105px;">ডাক্তার পান</th>
                                    <th>ক্লিনিক পায়</th>
                                    <th style="width: 100px;">রোগী সংখ্যা</th>
                                    <th>মোট কালেকশন</th>
                                    <th>ডাক্তার প্রাপ্য</th>
                                    <th>পরিশোধিত</th>
                                    <th>বকেয়া</th>
                                    <th class="text-end">পেমেন্ট</th>
                                </tr>
                            </thead>
                            <tbody id="doc-ledger-body"></tbody>
                        </table>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="stat-card p-3 h-100">
                            <h6 class="fw-bold mb-2">ডাক্তারভিত্তিক রোগী তালিকা</h6>
                            <div class="table-responsive" style="max-height: 250px; overflow-y: auto;">
                                <table class="table table-sm align-middle mb-0 small">
                                    <thead>
                                        <tr><th>তারিখ</th><th>টোকেন</th><th>রোগী</th><th>ডাক্তার</th><th>অবস্থান</th></tr>
                                    </thead>
                                    <tbody id="date-wise-doc-patients-body"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="stat-card p-3 mb-3">
                            <h6 class="fw-bold mb-2">+ নতুন ডাক্তার যুক্ত করুন</h6>
                            <div id="newdoc-alert"></div>
                            <form onsubmit="addNewDoctor(event)">
                                <div class="row g-2">
                                    <div class="col-md-6">
                                        <input type="text" id="nd-name" class="form-control form-control-sm" required placeholder="ডাক্তারের নাম ও ডিগ্রি">
                                    </div>
                                    <div class="col-md-6">
                                        <input type="text" id="nd-spec" class="form-control form-control-sm" required placeholder="বিশেষজ্ঞ (যেমন: Medicine)">
                                    </div>
                                    <div class="col-md-3">
                                        <input type="text" id="nd-room" class="form-control form-control-sm" required placeholder="Room 105">
                                    </div>
                                    <div class="col-md-3">
                                        <input type="number" id="nd-fee" class="form-control form-control-sm" value="700" required title="ভিজিট ফি">
                                    </div>
                                    <div class="col-md-3">
                                        <input type="number" id="nd-share" class="form-control form-control-sm" value="500" required title="ডাক্তার কমিশন">
                                    </div>
                                    <div class="col-md-3">
                                        <button type="submit" class="btn btn-primary btn-sm w-100">+ যুক্ত করুন</button>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <div class="stat-card p-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold mb-0">পেমেন্ট ভাউচার হিস্ট্রি</h6>
                                <button onclick="window.print()" class="btn btn-outline-secondary btn-sm py-0">🖨️ প্রিন্ট</button>
                            </div>
                            <div class="table-responsive" style="max-height: 150px; overflow-y: auto;">
                                <table class="table table-sm align-middle mb-0 small">
                                    <thead>
                                        <tr><th>তারিখ</th><th>ভাউচার</th><th>ডাক্তার</th><th>নোট</th><th class="text-end">টাকা</th></tr>
                                    </thead>
                                    <tbody id="doc-payout-history-body"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ৬. ডিজিটাল ই-প্রেসক্রিপশন -->
            <div id="tab-doctors" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">ডিজিটাল ই-প্রেসক্রিপশন</h5>
                        <small class="text-muted">রোগী সিলেক্ট করে সিরিয়াল অনুযায়ী ওষুধ ও টেস্ট লিখুন</small>
                    </div>
                    <button onclick="showTab('dashboard', 'nav-dashboard')" class="btn btn-outline-secondary btn-sm admin-only-btn">← ড্যাশবোর্ড</button>
                </div>

                <div class="row g-3">
                    <div class="col-md-5 no-print-zone">
                        <div class="stat-card p-3">
                            <h6 class="fw-bold border-bottom pb-2 mb-3">প্রেসক্রিপশন এন্ট্রি</h6>
                            <form onsubmit="generatePrescription(event)">
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">রোগী নির্বাচন</label>
                                    <select id="rx-patient" class="form-select form-select-sm fw-semibold" onchange="generatePrescription()"></select>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">প্রেসক্রিপশনের তারিখ</label>
                                    <input type="date" id="rx-date" class="form-control form-control-sm fw-semibold" data-today oninput="generatePrescription()">
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">BP</label>
                                        <input type="text" id="rx-bp" class="form-control form-control-sm" value="120/80 mmHg" oninput="generatePrescription()">
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">ওজন</label>
                                        <input type="text" id="rx-weight" class="form-control form-control-sm" value="68 kg" oninput="generatePrescription()">
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">তাপমাত্রা</label>
                                        <input type="text" id="rx-temp" class="form-control form-control-sm" value="100.4 °F" oninput="generatePrescription()">
                                    </div>
                                </div>
                                <div class="mb-2">
                                    <label class="form-label small fw-bold mb-1">রোগ নির্ণয় (Diagnosis)</label>
                                    <input type="text" id="rx-diag" class="form-control form-control-sm fw-semibold" value="Acute Viral Fever, PUD & Generalized Weakness" oninput="generatePrescription()" required>
                                </div>

                                <div class="p-2 rounded-3 bg-light border mb-2">
                                    <label class="form-label small fw-bold mb-1">💊 ওষুধ যোগ করুন</label>
                                    <div class="row g-1 mb-2">
                                        <div class="col-4">
                                            <select id="rx-add-type" class="form-select form-select-sm fw-semibold">
                                                <option value="Tab.">Tab.</option>
                                                <option value="Cap.">Cap.</option>
                                                <option value="Syp.">Syp.</option>
                                                <option value="Inj.">Inj.</option>
                                                <option value="Drop">Drop</option>
                                            </select>
                                        </div>
                                        <div class="col-8">
                                            <input type="text" id="rx-add-name" list="medicine-datalist" class="form-control form-control-sm fw-semibold" placeholder="ওষুধের নাম (যেমন: Napa)">
                                        </div>
                                        <div class="col-4">
                                            <select id="rx-add-dose" class="form-select form-select-sm fw-semibold">
                                                <option value="1+1+1">1+1+1</option>
                                                <option value="1+0+1">1+0+1</option>
                                                <option value="0+0+1">0+0+1</option>
                                                <option value="1+0+0">1+0+0</option>
                                                <option value="0+1+0">0+1+0</option>
                                                <option value="1+1+1+1">1+1+1+1</option>
                                            </select>
                                        </div>
                                        <div class="col-4">
                                            <select id="rx-add-meal" class="form-select form-select-sm">
                                                <option value="ভরা পেটে">ভরা পেটে</option>
                                                <option value="খালি পেটে">খালি পেটে</option>
                                                <option value="রাতে ঘুমানোর আগে">ঘুমানোর আগে</option>
                                            </select>
                                        </div>
                                        <div class="col-4">
                                            <input type="text" id="rx-add-days" class="form-control form-control-sm fw-semibold" value="7 Days" placeholder="দিন">
                                        </div>
                                    </div>
                                    <button type="button" onclick="addSerialRxMedicine()" class="btn btn-primary btn-sm w-100">+ তালিকায় যোগ করুন</button>
                                </div>

                                <div class="table-responsive mb-2" style="max-height: 165px; overflow-y: auto;">
                                    <table class="table table-sm table-bordered align-middle mb-0 small bg-white">
                                        <thead>
                                            <tr><th>#</th><th>ওষুধ</th><th>মাত্রা</th><th>দিন</th><th></th></tr>
                                        </thead>
                                        <tbody id="rx-serial-builder-body"></tbody>
                                    </table>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-bold mb-1">পরামর্শকৃত টেস্ট (Investigations)</label>
                                    <input type="text" id="rx-tests" class="form-control form-control-sm fw-semibold" value="CBC with ESR, RBS, Urine R/E, S. Creatinine" oninput="generatePrescription()">
                                </div>
                                <button type="submit" class="btn btn-outline-secondary w-100 btn-sm py-2">✓ প্রেসক্রিপশন সংরক্ষণ ও প্রিভিউ</button>
                            </form>
                        </div>
                    </div>

                    <div class="col-md-7">
                        <div class="a4-print-sheet">
                            <div class="d-flex justify-content-between border-bottom pb-2 mb-3">
                                <div>
                                    <div class="d-flex align-items-center gap-2">
                                        <h5 class="fw-bold mb-0">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h5>
                                        <button type="button" class="pad-edit-btn no-print-zone" onclick="openClinicBrandModal()" title="হাসপাতালের নাম পরিবর্তন">✏️</button>
                                    </div>
                                    <div style="font-size: 12.5px;" class="text-muted dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                                </div>
                                <div class="text-end">
                                    <h6 class="fw-bold mb-0" id="view-rx-doc">Dr. Mahmudul Hasan (MBBS, FCPS)</h6>
                                    <div style="font-size: 12.5px;" class="text-muted">Medicine & Cardiology</div>
                                </div>
                            </div>
                            <div class="d-flex justify-content-between bg-light border p-2 rounded mb-3" style="font-size: 13.5px;">
                                <span><strong>Patient:</strong> <span id="view-rx-name" class="fw-bold">Md. Rafiqul Islam</span></span>
                                <span><strong>Age/Sex:</strong> <span id="view-rx-age">42 Yrs (Male)</span></span>
                                <span><strong>Date:</strong> <span id="view-rx-date">19/11/2026</span></span>
                            </div>
                            <div class="row">
                                <div class="col-4 border-end">
                                    <div class="fw-bold small text-uppercase text-muted mb-1">Vitals</div>
                                    <ul class="ps-3 mb-3 small">
                                        <li>BP: <span id="view-rx-bp">120/80 mmHg</span></li>
                                        <li>Weight: <span id="view-rx-weight">68 kg</span></li>
                                        <li>Temp: <span id="view-rx-temp">100.4 °F</span></li>
                                    </ul>
                                    <div class="fw-bold small text-uppercase text-muted mb-1">Diagnosis</div>
                                    <p class="fw-semibold small mb-3" id="view-rx-diag">Acute Viral Fever, PUD & Generalized Weakness</p>
                                    <div class="fw-bold small text-uppercase text-muted mb-1">Tests Advised</div>
                                    <p class="fw-semibold small mb-0" id="view-rx-tests">CBC with ESR, RBS, Urine R/E, S. Creatinine</p>
                                </div>
                                <div class="col-8 ps-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h5 class="fw-bold mb-0">℞</h5>
                                        <span class="soft-badge soft-blue" id="view-rx-med-count">3 Medicines</span>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-bordered align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th style="width: 40px;">#</th>
                                                    <th>Medicine</th>
                                                    <th>Dosage</th>
                                                    <th>Duration</th>
                                                </tr>
                                            </thead>
                                            <tbody id="view-rx-serial-meds-body"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                                <span class="small"><strong>Signature:</strong> ______________________</span>
                                <button onclick="printPrescription()" class="btn btn-primary btn-sm no-print-zone">🖨️ প্রিন্ট প্রেসক্রিপশন</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- v5.3.28: রিপোর্ট হাব — সব রিপোর্টের প্রিন্ট এক জায়গায় (রিসেপশন + অ্যাডমিন)।
                 v5.3.29: ধরন অনুযায়ী ৪টি সাবসেকশন — ল্যাব / ওটি / ভর্তি রোগী / অন্যান্য।
                 অ্যাডমিনের সেনসিটিভ রিপোর্ট (আয়-ব্যয়, ডাক্তার হিসাব, ব্যয়/বেতন, স্যালারি,
                 স্টক/অর্ডার, অডিট লগ) কোনো সাবসেকশনেই নেই — সেগুলো আগের মতো তাদের নিজের জায়গায়ই আছে। -->
            <div id="tab-report-hub" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">🖨️ রিপোর্ট</h5>
                        <small class="text-muted">সব ধরনের রিপোর্টের প্রিন্ট এক জায়গায় — রোগীর নাম অনুযায়ী সাজানো (অ্যাডমিনের সেনসিটিভ রিপোর্ট এখানে নেই)</small>
                    </div>
                </div>
                <div class="stat-card p-3 mb-3">
                    <!-- v5.3.29: সাবসেকশনের তালিকা — পেশাদার চেহারা: অ্যাপের বিদ্যমান
                         bg-white / border / rounded-3 / shadow-sm চিপ আর soft-badge-ই
                         ব্যবহার হয়েছে; নতুন রং বা নতুন ডিজাইন নয়। -->
                    <div id="report-hub-sections" class="row g-2"></div>
                    <div id="report-hub-table-wrap" style="display:none;">
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="setReportHubSection(null)">← সব সাবসেকশন</button>
                            <strong id="report-hub-section-title" class="mb-0"></strong>
                            <span class="soft-badge soft-blue" id="report-hub-count">০টি রিপোর্ট</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mb-2">
                            <div class="input-group input-group-sm" style="min-width: 220px; flex: 1;">
                                <span class="input-group-text bg-light border-end-0">🔍</span>
                                <input type="text" id="report-hub-search" class="form-control border-start-0" placeholder="রোগীর নাম দিয়ে খুঁজুন..." oninput="renderReportHub()">
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0 small">
                                <thead>
                                    <tr>
                                        <th>রোগীর নাম</th>
                                        <th>রিপোর্টের ধরন</th>
                                        <th>নম্বর / পরিচয়</th>
                                        <th>তারিখ</th>
                                        <th class="text-end">প্রিন্ট</th>
                                    </tr>
                                </thead>
                                <tbody id="report-hub-body"></tbody>
                            </table>
                        </div>
                        <small class="text-muted d-block mt-2">LIS রেজাল্ট রিপোর্ট ছাপা যাবে শুধু রিপোর্ট সম্পূর্ণ হলে আর বিল পুরো পরিশোধ হলে (বকেয়া থাকলে প্রিন্ট বন্ধ)। ল্যাব মেমো / ফার্মেসি বিল ছাপাতে গেলে সংশ্লিষ্ট ট্যাবে গিয়ে ছাপা হয়।</small>
                    </div>
                </div>
            </div>

            <!-- ৭. প্যাথলজি ল্যাব মেমো ও রিপোর্ট -->
            <div id="tab-lab" class="tab-section lab-std">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">প্যাথলজি ল্যাব মেমো ও রিপোর্ট</h5>
                        <small class="text-muted">নগদ বা কেবিন রোগীর ল্যাব টেস্ট বিলিং</small>
                    </div>
                    <button onclick="showTab('dashboard', 'nav-dashboard')" class="btn btn-outline-secondary btn-sm admin-only-btn">← ড্যাশবোর্ড</button>
                </div>

                <div class="row g-3">
                    <div class="col-md-5 no-print-zone">
                        <div class="stat-card p-3 lab-std-form">
                            <div class="d-flex justify-content-between align-items-center mb-3 lab-bill-head">
                                <h6 class="fw-bold mb-0">🧪 Lab billing</h6>
                                <span class="small lab-memo-no">Memo no: <span id="lab-form-memo-no">—</span></span>
                            </div>
                            <div id="lab-alert"></div>
                            <form onsubmit="saveLabMemoOnly(event)">
                                <div class="row g-2 mb-3 lab-std-mode">
                                    <div class="col-6">
                                        <button type="button" id="btn-lab-mode-normal" onclick="setLabSaleMode('normal')" class="btn btn-sm btn-primary w-100 py-2">
                                            💵 সাধারণ রোগী
                                        </button>
                                    </div>
                                    <div class="col-6">
                                        <button type="button" id="btn-lab-mode-admitted" onclick="setLabSaleMode('admitted')" class="btn btn-sm btn-outline-secondary w-100 py-2">
                                            🛏️ কেবিন রোগী
                                        </button>
                                    </div>
                                </div>

                                <div id="lab-admitted-patient-box" style="display: none;" class="p-2 rounded-3 bg-light border mb-3">
                                    <label class="small fw-bold mb-1">ভর্তি রোগী নির্বাচন</label>
                                    <select id="lab-admitted-bed-select" class="form-select form-select-sm fw-semibold mb-2" onchange="onSelectAdmittedPatientForLab()"></select>
                                    <select id="lab-admitted-pay-type" class="form-select form-select-sm fw-semibold">
                                        <option value="DUE">📌 কেবিন বিলে বকেয়া যোগ</option>
                                        <option value="PAID">💵 এখনই নগদ পেমেন্ট</option>
                                    </select>
                                    <div class="mt-2 small" id="lab-admitted-prev-log"></div>
                                </div>

                                <!-- v5.3.24: নাম, বয়স/লিঙ্গ ও মোবাইল এক সারিতে; ব্লাড গ্রুপের ঘর ল্যাব এন্ট্রি থেকে তুলে দেওয়া হয়েছে। -->
                                <div class="row g-2 mb-2">
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">রোগীর নাম *</label>
                                        <input type="text" id="lab-patient" list="patient-datalist" class="form-control form-control-sm fw-semibold" required placeholder="রোগীর নাম" oninput="renderLabA4Sheet()">
                                        <datalist id="patient-datalist"></datalist>
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">বয়স / লিঙ্গ</label>
                                        <input type="text" id="lab-age-gender" class="form-control form-control-sm fw-semibold" placeholder="35 yrs / Male" oninput="renderLabA4Sheet()">
                                    </div>
                                    <div class="col-4">
                                        <label class="form-label small fw-bold mb-1">মোবাইল</label>
                                        <input type="tel" id="lab-phone" class="form-control form-control-sm fw-semibold" placeholder="01XXXXXXXXX" oninput="renderLabA4Sheet()">
                                    </div>
                                </div>
                                <!-- v5.3.26: রোগীর ঠিকানা (ঐচ্ছিক — প্রিভিউ/প্রিন্টে দেখানো হয়) -->
                                <div class="row g-2 mb-2">
                                    <div class="col-12">
                                        <label class="form-label small fw-bold mb-1">ঠিকানা (ঐচ্ছিক)</label>
                                        <input type="text" id="lab-address" class="form-control form-control-sm fw-semibold" placeholder="রোগীর ঠিকানা" oninput="renderLabA4Sheet()">
                                    </div>
                                </div>
                                <div class="row g-2 mb-2">
                                    <div class="col-12">
                                        <label class="form-label small fw-bold mb-1">রেফার্ড ডাক্তার</label>
                                        <select id="lab-ref-doc" class="form-select form-select-sm" onchange="renderLabA4Sheet()"></select>
                                    </div>
                                </div>
                                <!-- v5.3.24: ল্যাব থেকেই নতুন ডাক্তার রেফারেন্স যোগ (নাম আবশ্যক, ফি ঐচ্ছিক)। -->
                                <div class="input-group input-group-sm mb-2">
                                    <input type="text" id="lab-new-doc-name" class="form-control" placeholder="নতুন ডাক্তারের নাম...">
                                    <input type="number" id="lab-new-doc-fee" class="form-control" style="max-width: 85px;" placeholder="ফি ৳" min="0">
                                    <button type="button" class="btn btn-outline-secondary" onclick="addLabRefDoctor()">+ ডাক্তার যোগ</button>
                                </div>

                                <div class="d-flex justify-content-between align-items-center mt-2 mb-1">
                                    <label class="form-label small fw-bold mb-0">Tests</label>
                                    <span class="d-flex align-items-center gap-2">
                                        <button type="button" id="lab-add-test-btn" class="btn btn-link btn-sm p-0 text-decoration-none" onclick="document.getElementById('lab-test-search-input').focus()">+ Add test</button>
                                        <span class="soft-badge soft-slate" id="selected-test-count-badge">সিলেক্ট হয়নি</span>
                                    </span>
                                </div>
                                <div class="input-group input-group-sm mb-2">
                                    <span class="input-group-text bg-light">🔍</span>
                                    <input type="text" id="lab-test-search-input" class="form-control" placeholder="সার্চ (CBC, USG, X-Ray)..." oninput="renderLabTestDropdown()">
                                    <button type="button" class="btn btn-outline-secondary" onclick="clearLabTestSearch()">✕</button>
                                </div>
                                <select id="lab-test-select" class="form-select form-select-sm fw-semibold mb-2" onchange="onLabTestSelect()"></select>

                                <!-- v5.3.28: প্যাথোলজি (LIS) — প্যারামিটার থাকা টেস্ট সিলেক্ট হলে এখানে প্রতি প্যারামিটারে রেজাল্ট লেখার ঘর আসে। -->
                                <div id="lab-result-entry" class="mb-2"></div>

                                <div class="input-group input-group-sm mb-3" data-roles="admin,lab,pathology,reception">
                                    <input type="text" id="custom-test-name" class="form-control" placeholder="নতুন টেস্টের নাম...">
                                    <input type="number" id="custom-test-fee" class="form-control" style="max-width: 85px;" placeholder="ফি ৳">
                                    <button type="button" class="btn btn-outline-secondary" onclick="addCustomLabTest()">+ যোগ</button>
                                </div>

                                <div class="border rounded-3 p-2 mb-3 lab-std-totals">
                                    <div class="d-flex justify-content-between align-items-center py-1">
                                        <span class="small lab-tot-label">মোট</span>
                                        <strong><span id="lab-subtotal-view">0</span> ৳</strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center py-1" data-roles="admin,reception">
                                        <span class="small lab-tot-label">ছাড়</span>
                                        <span class="d-flex align-items-center gap-1">
                                            <select id="lab-disc-type" class="form-select form-select-sm" style="width: 70px;" onchange="calcLabTotal()">
                                                <option value="tk" selected>Tk</option>
                                                <option value="pct">%</option>
                                            </select>
                                            <input type="number" id="lab-disc" class="form-control form-control-sm" style="width: 90px;" value="0" min="0" oninput="calcLabTotal()">
                                            <span id="lab-disc-view" class="small text-muted"></span>
                                        </span>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center py-1">
                                        <span class="small fw-bold lab-tot-label">নেট বিল</span>
                                        <strong class="fs-5 text-danger"><span id="lab-net-view">0</span> ৳</strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center py-1" data-roles="admin,reception">
                                        <span class="small lab-tot-label">জমা / এখন দিল (৳)</span>
                                        <input type="number" id="lab-paid-now" class="form-control form-control-sm fw-semibold" style="width: 110px;" value="0" min="0" oninput="calcLabTotal()">
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center lab-due-box px-2 py-2 mt-1 rounded-3">
                                        <span class="small fw-bold">বাকি থাকবে</span>
                                        <strong class="fs-5"><span id="lab-due-view">0</span> ৳</strong>
                                    </div>
                                </div>

                                <div class="row g-2 mb-2">
                                    <div class="col-md-4">
                                        <label class="small fw-bold mb-1">মেমোর তারিখ</label>
                                        <input type="date" id="lab-date" class="form-control form-control-sm fw-semibold" data-today onchange="renderLabA4Sheet()" oninput="renderLabA4Sheet()">
                                    </div>
                                    <div class="col-md-8">
                                        <label class="small fw-bold mb-1">মাধ্যম</label>
                                        <select id="lab-method" class="form-select form-select-sm fw-semibold">
                                            <option value="Cash">Cash (নগদ)</option>
                                            <option value="bKash">bKash</option>
                                            <option value="Nagad">Nagad</option>
                                            <option value="Cabin Due (ডিসচার্জের সময় দিবে)">🛏️ কেবিন বকেয়া</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- v5.3.27 (1): সেভ বাটন এখন ডান পাশের প্রিভিউতে (শিটের হেডারে) — ফর্মে শুধু Preview + প্রিন্ট। -->
                                <div class="row g-2">
                                    <div class="col-6">
                                        <button type="button" id="btn-lab-preview" class="btn btn-outline-light w-100 btn-sm py-2" onclick="previewLabMemo()">👁️ Preview</button>
                                    </div>
                                    <div class="col-6" id="lab-print-btn-col">
                                        <button type="button" id="btn-lab-print" class="btn btn-primary w-100 btn-sm py-2" onclick="printLabMemo()">🖨️ প্রিন্ট</button>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <div class="stat-card p-3 lab-std-form mt-3 no-print-zone" id="lab-catalog-manage-card" data-roles="admin,lab,pathology,reception">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold mb-0">🧪 টেস্ট তালিকা পরিচালনা</h6>
                                <span class="small text-muted">দাম বদল ও মোছা শুধু অ্যাডমিন</span>
                            </div>
                            <div id="lab-catalog-manage-alert"></div>
                            <div class="input-group input-group-sm mb-2">
                                <input type="text" id="lab-catalog-new-name" class="form-control" placeholder="নতুন টেস্টের নাম...">
                                <input type="number" id="lab-catalog-new-fee" class="form-control" style="max-width: 90px;" placeholder="ফি ৳" min="0">
                                <button type="button" class="btn btn-primary" onclick="addLabCatalogTest()">+ যোগ করুন</button>
                            </div>
                            <!-- v5.3.28: ফরম্যাট তৈরি/এডিট — শুধু অ্যাডমিন (data-roles + JS গার্ড, দুটোই)। -->
                            <div data-roles="admin" class="border-top pt-2 mt-2">
                                <button type="button" id="lab-format-toggle-btn" class="btn btn-outline-primary btn-sm w-100" onclick="toggleLisFormatEditor()">＋ ফরম্যাট তৈরি করুন</button>
                                <div id="lab-format-editor" style="display:none;" class="mt-2">
                                    <div class="row g-2 mb-2">
                                        <div class="col-7"><input type="text" id="lab-format-name" class="form-control form-control-sm" placeholder="ফরম্যাটের নাম (টেস্টের নাম)..."></div>
                                        <div class="col-5"><input type="number" id="lab-format-fee" class="form-control form-control-sm" placeholder="ফি ৳" min="0"></div>
                                    </div>
                                    <div class="row g-2 mb-2">
                                        <div class="col-7">
                                            <select id="lab-format-dept" class="form-select form-select-sm">
                                                <option value="">— বিভাগ বাছুন —</option>
                                                <option value="biochem">বায়োকেমিস্ট্রি</option>
                                                <option value="hema">হেমাটোলজি</option>
                                                <option value="sero">সেরোলজি</option>
                                                <option value="hormone">হরমোন ও ইমিউনোলজি</option>
                                                <option value="micro">মাইক্রোবায়োলজি</option>
                                                <option value="urine">ইউরিন</option>
                                                <option value="semen">সিমেন</option>
                                                <option value="mt">ম্যানটক্স</option>
                                                <option value="bloodbank">ব্লাড ব্যাংক</option>
                                                <option value="imaging">ইমেজিং</option>
                                            </select>
                                        </div>
                                        <div class="col-5"><select id="lab-format-type" class="form-select form-select-sm" onchange="lisFormatTypeChanged()">
                                                <option value="table">টেবিল ধরন</option>
                                                <option value="antibiogram">অ্যান্টিবায়োগ্রাম</option>
                                                <option value="semen">সিমেন</option>
                                                <option value="mt">ম্যানটক্স</option>
                                                <option value="crossmatch">ক্রস ম্যাচ</option>
                                                <option value="freetext">ফ্রি-টেক্সট</option>
                                            </select></div>
                                    </div>
                                    <div id="lab-format-params-wrap">
                                    <div class="small fw-bold mb-1">প্যারামিটার (নাম • ইউনিট • নরমাল ভ্যালু)</div>
                                    <div id="lab-format-params-body"></div>
                                    <button type="button" class="btn btn-outline-secondary btn-sm mb-2" onclick="lisFormatAddParamRow()">＋ প্যারামিটার যোগ করুন</button>
                                    </div>
                                    <div id="lab-format-msg"></div>
                                    <div class="d-flex gap-2">
                                        <button type="button" class="btn btn-primary btn-sm flex-fill" onclick="saveLisFormat()">💾 ফরম্যাট সেভ করুন</button>
                                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="toggleLisFormatEditor(true)">✕ বন্ধ</button>
                                    </div>
                                </div>
                            </div>
                            <div id="lab-catalog-manage-body" style="max-height: 260px; overflow-y: auto;"></div>
                        </div>
                    </div>

                    <div class="col-md-7">
                        <div class="a4-print-sheet mb-3 lab-std-sheet" id="lab-a4-report-sheet">
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
                                <div>
                                    <div class="d-flex align-items-center gap-2">
                                        <h5 class="fw-bold mb-0">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h5>
                                        <button type="button" class="pad-edit-btn no-print-zone" onclick="openClinicBrandModal()" title="হাসপাতালের নাম পরিবর্তন">✏️</button>
                                    </div>
                                    <div style="font-size: 12.5px;" class="text-muted dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                                </div>
                                <div class="text-end">
                                    <span class="soft-badge soft-blue">🔬 LAB REPORT</span>
                                    <div class="fw-bold mt-1 small" id="lab-sheet-memo-no">Memo: LAB-M-501</div>
                                </div>
                            </div>

                            <div class="row bg-light border rounded p-2 mb-3 mx-0 lab-std-patient" style="font-size: 13.5px;">
                                <div class="col-md-4"><strong>Patient:</strong> <span id="lab-sheet-patient" class="fw-bold">Md. Rafiqul Islam</span><div class="small text-muted" id="lab-sheet-patient-meta"></div></div>
                                <div class="col-md-5"><strong>Ref. By:</strong> <span id="lab-sheet-doctor">Dr. Mahmudul Hasan</span></div>
                                <div class="col-md-3 text-md-end"><span id="lab-sheet-pay" class="badge bg-success">1050 ৳</span></div>
                            </div>
                            <div id="lab-sheet-pay-stamp" class="alert py-2 px-3 small mb-3" style="display:none;"></div>
                            <div id="lab-sheet-refund-banner" class="alert alert-danger py-2 px-3 small mb-3" style="display:none;"></div>

                            <div class="table-responsive mb-3">
                                <table class="table table-bordered align-middle mb-0">
                                    <thead>
                                        <tr>
                                            <th style="width: 40px;">#</th>
                                            <th>Test Name</th>
                                            <th style="width: 110px;" class="text-end">Fee (৳)</th>
                                            <th id="lab-sheet-del-col-head" style="width: 42px;" class="no-print-zone">🗑️</th>
                                        </tr>
                                    </thead>
                                    <tbody id="lab-sheet-items-body"></tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr id="lab-sheet-subtotal-row" style="display:none;">
                                            <td colspan="2" class="text-end">মোট:</td>
                                            <td class="text-end"><span id="lab-sheet-subtotal">0</span> ৳</td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                        <tr id="lab-sheet-discount-row" style="display:none;">
                                            <td colspan="2" class="text-end text-success">ছাড় (-):</td>
                                            <td class="text-end text-success">- <span id="lab-sheet-discount">0</span> ৳ <span id="lab-sheet-discount-pct"></span></td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                        <tr>
                                            <td colspan="2" class="text-end">মোট টাকা:</td>
                                            <td class="text-end text-danger"><span id="lab-sheet-total">1050</span> ৳</td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                        <tr id="lab-sheet-paid-row">
                                            <td colspan="2" class="text-end text-success">জমা:</td>
                                            <td class="text-end text-success"><span id="lab-sheet-paid">0</span> ৳</td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                        <tr id="lab-sheet-breakdown-row" style="display:none;">
                                            <td colspan="2" class="text-end text-muted" style="font-weight:normal; font-size:12px;">ভাঙন:</td>
                                            <td class="text-end text-muted" style="font-weight:normal; font-size:12px;"><span id="lab-sheet-breakdown"></span></td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                        <tr id="lab-sheet-due-row">
                                            <td colspan="2" class="text-end text-danger" id="lab-sheet-due-label">বাকি:</td>
                                            <td class="text-end text-danger" id="lab-sheet-due-cell"><span id="lab-sheet-due">0</span> ৳</td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div class="small text-muted mb-2">⚠️ এই রিপোর্টে টেস্টের রেজাল্ট/রেফারেন্স দেখানো হয় না — শুধু টেস্টের নাম ও ফি।</div>

                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 pt-2 border-top small">
                                <span><strong>রিসেপশনিস্ট:</strong> ______________________</span>
                                <span class="text-muted">ধন্যবাদ!</span>
                                <div class="d-flex gap-2 no-print-zone">
                                    <button type="button" id="btn-lab-sheet-refund" onclick="openLabRefundModal(currentViewedLabId)" class="btn btn-outline-danger btn-sm" style="display:none;">💸 টাকা রিটার্ন / রিফান্ড</button>
                                    <button type="button" id="btn-lab-sheet-paydue" onclick="openLabPayDueModal(currentViewedLabId)" class="btn btn-outline-success btn-sm" style="display:none;">💰 বাকি পরিশোধ</button>
                                    <button type="button" id="btn-lab-sheet-receipt" onclick="openLabReceiptModal(currentViewedLabId)" class="btn btn-outline-primary btn-sm" style="display:none;">🧾 রসিদ প্রিন্ট</button>
                                    <!-- v5.3.27 (1): সেভ বাটন প্রিভিউতেই — টেস্ট যোগ, প্রিভিউ দেখা ও সেভ এক জায়গায়। ড্রাফটেও দেখায়। -->
                                    <button type="button" id="btn-lab-sheet-save" onclick="saveLabMemoOnly(event)" class="btn btn-primary btn-sm">💾 সেভ</button>
                                    <!-- v5.3.28: প্যাথোলজি রিপোর্ট — সেভ করা মেমোর আলাদা রিপোর্ট ভিউ (ড্রাফটে দেখায় না)। -->
                                    <button type="button" id="btn-lab-sheet-lis" onclick="openLisReportModal(currentViewedLabId)" class="btn btn-outline-primary btn-sm" style="display:none;">📋 প্যাথোলজি রিপোর্ট</button>
                                    <!-- v5.3.28 (সংশোধিত): LIS রিপোর্ট প্রিন্ট শুধু রিসেপশন থেকে — রিপোর্ট সম্পূর্ণ + পুরো পেমেন্ট হলে; প্যাথোলজি/ল্যাব এই বাটন দেখে না। -->
                                    <button type="button" id="btn-lab-sheet-lis-print" onclick="printLisReport(currentViewedLabId)" class="btn btn-primary btn-sm" style="display:none;">🖨️ প্রিন্ট রিপোর্ট</button>
                                    <button type="button" onclick="clearLabSheetPreview()" class="btn btn-outline-secondary btn-sm">✓ ডান</button>
                                    <button type="button" onclick="printLabReport()" class="btn btn-primary btn-sm">🖨️ প্রিন্ট রিপোর্ট</button>
                                </div>
                            </div>
                            <div id="lab-sheet-lis-print-msg" class="alert alert-warning py-1 px-2 small mt-2 mb-0 no-print-zone" style="display:none;"></div>
                        </div>

                        <div class="stat-card p-3 no-print-zone mb-3 lab-std-due" id="lab-due-list-card">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div>
                                    <h6 class="fw-bold mb-0">💰 বাকি লিস্ট (Due List)</h6>
                                    <small class="text-muted">রিপোর্ট নিতে আসলে নামে ক্লিক করুন — বাকি পরিশোধ করে রসিদ দিন</small>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="soft-badge soft-slate" id="lab-due-count-badge">০টি</span>
                                    <span class="small lab-total-due">Total due: <strong><span id="lab-due-total-view">0</span> ৳</strong></span>
                                </div>
                            </div>
                            <div class="input-group input-group-sm mb-2">
                                <span class="input-group-text bg-light">🔍</span>
                                <input type="text" id="lab-due-search" class="form-control" placeholder="নাম / মোবাইল / মেমো নং দিয়ে খুঁজুন..." oninput="renderLabDueList()">
                                <button type="button" class="btn btn-outline-secondary" onclick="clearLabDueSearch()">✕</button>
                            </div>
                            <div id="lab-due-list-body" class="d-flex flex-column gap-2" style="max-height: 260px; overflow-y: auto; padding-right: 2px;"></div>
                        </div>

                    </div>
                </div>

                <!-- v5.3.26 (G): ল্যাব মেমো হিস্ট্রি — পুরো পেজ জুড়ে টোটাল সেকশন + নামের তালিকা -->
                <div class="row mt-3">
                    <div class="col-12">
                        <div class="stat-card p-3 no-print-zone lab-std-history">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2">
                                    <h6 class="fw-bold mb-0">📋 ল্যাব মেমো হিস্ট্রি</h6>
                                    <span class="soft-badge soft-slate" id="lab-history-count-badge">০টি</span>
                                </div>
                                <div class="input-group input-group-sm" style="max-width: 320px;">
                                    <span class="input-group-text bg-light">🔍</span>
                                    <input type="text" id="lab-history-search" class="form-control" placeholder="মেমো নং, রোগী বা টেস্ট খুঁজুন..." oninput="renderLabHistoryList()">
                                </div>
                            </div>
                            <div class="btn-group btn-group-sm mb-3" role="group" id="lab-history-filter-group">
                                <button type="button" class="btn btn-primary" data-lab-flt="ALL" onclick="setLabHistoryFilter('ALL')">সব</button>
                                <button type="button" class="btn btn-outline-secondary" data-lab-flt="DUE" onclick="setLabHistoryFilter('DUE')">বকেয়া</button>
                                <button type="button" class="btn btn-outline-secondary" data-lab-flt="PAID" onclick="setLabHistoryFilter('PAID')">পরিশোধ</button>
                            </div>
                            <div class="row g-2 mb-3" id="lab-history-totals">
                                <div class="col-6 col-md-3">
                                    <div class="lab-total-card lab-total-blue">
                                        <span class="lab-total-icon">🧾</span>
                                        <div>
                                            <div class="lab-total-amount" id="lab-total-bill-view">0 ৳</div>
                                            <div class="lab-total-label">মোট বিল</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="lab-total-card lab-total-green">
                                        <span class="lab-total-icon">💵</span>
                                        <div>
                                            <div class="lab-total-amount" id="lab-total-paid-view">0 ৳</div>
                                            <div class="lab-total-label">পেইড</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="lab-total-card lab-total-red">
                                        <span class="lab-total-icon">⏰</span>
                                        <div>
                                            <div class="lab-total-amount" id="lab-total-due-view">0 ৳</div>
                                            <div class="lab-total-label">বকেয়া</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="lab-total-card lab-total-orange">
                                        <span class="lab-total-icon">↩️</span>
                                        <div>
                                            <div class="lab-total-amount" id="lab-total-refund-view">0 ৳</div>
                                            <div class="lab-total-label">রিটার্ন</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div id="lab-reports-body" class="lab-history-name-list"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ৭ক. প্যাথোলজি (LIS) — v5.3.32: নিজের ডিপার্টমেন্ট ট্যাব। শুধু রিপোর্টের
                 তালিকা: রেজাল্ট লেখা/দেখা। মেমো তৈরি, বিলিং/পেমেন্ট, ক্যাটালগ বা দাম
                 এডিট এখানে নেই — সেগুলো শুধু ল্যাব ট্যাবে। পেমেন্ট শুধু তথ্য। -->
            <div id="tab-pathology" class="tab-section lab-std">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">🧪 প্যাথোলজি</h5>
                        <small class="text-muted">ল্যাব রিপোর্ট (LIS) — রেজাল্ট লেখা ও দেখা; বিলিং ও মেমো ল্যাব ট্যাবে</small>
                    </div>
                </div>
                <div class="row">
                    <div class="col-12">
                        <div class="stat-card p-3 no-print-zone lab-std-history">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2">
                                    <h6 class="fw-bold mb-0">📋 প্যাথোলজি রিপোর্ট</h6>
                                    <span class="soft-badge soft-slate" id="pathology-report-count-badge">০টি</span>
                                </div>
                                <div class="input-group input-group-sm" style="max-width: 320px;">
                                    <span class="input-group-text bg-light">🔍</span>
                                    <input type="text" id="pathology-search" class="form-control" placeholder="রোগীর নাম / মেমো নং দিয়ে খুঁজুন..." oninput="renderPathologyList()">
                                </div>
                            </div>
                            <div id="pathology-reports-body"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ৮. ফার্মেসি POS -->
            <div id="tab-pharmacy" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
                    <div>
                        <h5 class="fw-bold mb-0">ফার্মেসি POS ও ক্যাশ মেমো</h5>
                        <small class="text-muted">বারকোড স্ক্যান বা সার্চ করে দ্রুত ওষুধ বিক্রি</small>
                    </div>
                    <div class="d-flex gap-2">
                        <button onclick="showTab('inventory', 'nav-inventory')" class="btn btn-outline-secondary btn-sm">📦 স্টক ইনভেন্টরি</button>
                        <button onclick="showTab('dashboard', 'nav-dashboard')" class="btn btn-outline-secondary btn-sm admin-only-btn">← ড্যাশবোর্ড</button>
                    </div>
                </div>

                <div class="scanner-box mb-3 no-print-zone">
                    <div class="row align-items-center g-2">
                        <div class="col-md-5">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white fw-bold">📷 বারকোড</span>
                                <input type="text" id="pos-barcode-input" class="form-control fw-semibold" placeholder="বারকোড স্ক্যান করুন (যেমন: 89411001)..." onchange="scanPosBarcode(this.value)">
                                <button type="button" class="btn btn-outline-primary btn-sm" onclick="openBarcodeScanner('pos-barcode-input')">📷 স্ক্যান</button>
                            </div>
                        </div>
                        <div class="col-md-7 d-flex flex-wrap align-items-center gap-1">
                            <small class="text-muted me-1">দ্রুত যোগ:</small>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="simulatePosScan('89411001')">+ Napa Extra</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="simulatePosScan('89411002')">+ Seclo 20</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="simulatePosScan('89411003')">+ Sergel 20</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="simulatePosScan('89411004')">+ Monas 10</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="simulatePosScan('89411005')">+ Azithrocin</button>
                        </div>
                    </div>
                </div>

                <div class="row g-3">
                    <div class="col-md-7 no-print-zone">
                        <div class="stat-card p-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold mb-0">🛒 ওষুধের বিল তৈরি</h6>
                                <button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="clearPosCart()">সব মুছুন</button>
                            </div>
                            <div id="pos-alert"></div>

                            <div class="row g-2 mb-3 bg-light p-2 rounded-3 border mx-0">
                                <div class="col-md-4">
                                    <label class="small fw-bold">ওষুধের নাম *</label>
                                    <input type="text" id="pos-search-med" list="medicine-datalist" class="form-control form-control-sm fw-semibold" placeholder="সার্চ বা নতুন নাম..." oninput="onTypeSearchMed(this.value)">
                                    <datalist id="medicine-datalist"></datalist>
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="small fw-bold">ইউনিট</label>
                                    <select id="pos-sell-unit" class="form-select form-select-sm fw-semibold" onchange="onChangePosSellUnit()">
                                        <option value="strip">পাতা</option>
                                        <option value="pcs">পিস</option>
                                    </select>
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="small fw-bold" id="pos-price-label">দাম (৳/পাতা)</label>
                                    <input type="number" step="0.01" id="pos-unit-price" class="form-control form-control-sm fw-semibold" value="2.50">
                                </div>
                                <div class="col-6 col-md-2">
                                    <label class="small fw-bold" id="pos-qty-label">সংখ্যা (পাতা)</label>
                                    <input type="number" id="pos-qty" class="form-control form-control-sm fw-semibold" value="1" min="1">
                                </div>
                                <div class="col-6 col-md-2 d-flex align-items-end">
                                    <button type="button" onclick="addSearchedMedToCart()" class="btn btn-primary btn-sm w-100">+ যোগ</button>
                                </div>
                                <div class="col-12 mt-1" id="pos-live-stock-info" style="display:none;"></div>
                            </div>

                            <div class="table-responsive mb-3">
                                <table class="table table-sm table-hover align-middle mb-0">
                                    <thead>
                                        <tr><th>#</th><th>ওষুধ ও স্টক</th><th style="width: 110px;">সংখ্যা</th><th style="width: 85px;">দর (৳)</th><th>মোট</th><th></th></tr>
                                    </thead>
                                    <tbody id="pos-cart-body"></tbody>
                                </table>
                            </div>

                            <div class="row g-2 mb-2">
                                <div class="col-6">
                                    <button type="button" id="btn-pos-mode-normal" onclick="setPosSaleMode('normal')" class="btn btn-primary btn-sm w-100 py-2">
                                        💵 নগদ বিক্রি
                                    </button>
                                </div>
                                <div class="col-6">
                                    <button type="button" id="btn-pos-mode-admitted" onclick="setPosSaleMode('admitted')" class="btn btn-outline-secondary btn-sm w-100 py-2">
                                        🛏️ কেবিন রোগী (বকেয়া)
                                    </button>
                                </div>
                            </div>

                            <div id="pos-admitted-patient-box" style="display: none;" class="p-2 rounded-3 bg-light border mb-3">
                                <div class="row g-2">
                                    <div class="col-md-7">
                                        <label class="small fw-bold">ভর্তি রোগী নির্বাচন</label>
                                        <select id="pos-admitted-bed-select" class="form-select form-select-sm fw-semibold" onchange="onSelectAdmittedPatientForPos()"></select>
                                    </div>
                                    <div class="col-md-5">
                                        <label class="small fw-bold">বিলের ধরন</label>
                                        <select id="pos-admitted-pay-type" class="form-select form-select-sm fw-semibold" onchange="renderPosCart()">
                                            <option value="DUE">📌 কেবিন বিলে যোগ</option>
                                            <option value="PAID">💵 নগদ পরিশোধ</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="mt-2 small" id="pos-admitted-prev-log"></div>
                            </div>

                            <div class="row g-2 align-items-center bg-light p-2 rounded-3 border mb-3 mx-0">
                                <div class="col-md-4">
                                    <label class="small fw-bold" id="pos-customer-label">গ্রাহক / রোগী</label>
                                    <input type="text" id="pos-customer" class="form-control form-control-sm fw-semibold" placeholder="Walk-in Customer">
                                </div>
                                <div class="col-md-2">
                                    <label class="small fw-bold">ছাড় (৳)</label>
                                    <input type="number" id="pos-discount" class="form-control form-control-sm" value="0" oninput="renderPosCart()">
                                </div>
                                <div class="col-md-3">
                                    <label class="small fw-bold">পেমেন্ট</label>
                                    <select id="pos-method" class="form-select form-select-sm fw-semibold">
                                        <option value="Cash">Cash (নগদ)</option>
                                        <option value="bKash">bKash</option>
                                        <option value="Nagad">Nagad</option>
                                        <option value="Cabin Due (ডিসচার্জের সময় দিবে)">🛏️ কেবিন বকেয়া</option>
                                    </select>
                                </div>
                                <div class="col-md-3 text-end">
                                    <small class="text-muted d-block">সর্বমোট (<span id="pos-item-count">0</span>টি)</small>
                                    <strong class="fs-4 text-primary"><span id="pos-cart-total">0</span> ৳</strong>
                                </div>
                            </div>

                            <div class="row g-2 mb-2">
                                <div class="col-md-4">
                                    <label class="small fw-bold">বিক্রির তারিখ</label>
                                    <input type="date" id="pos-date" class="form-control form-control-sm fw-semibold" data-today>
                                </div>
                            </div>

                            <button type="button" id="btn-pos-checkout" onclick="checkoutPosCart()" class="btn btn-primary w-100 py-2">
                                🖨️ সেল নিশ্চিত ও মেমো তৈরি করুন
                            </button>
                        </div>
                    </div>

                    <div class="col-md-5">
                        <div class="a4-print-sheet mb-3" id="pharm-a4-report-sheet">
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-2">
                                <div>
                                    <div class="d-flex align-items-center gap-2">
                                        <h6 class="fw-bold mb-0">💊 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h6>
                                        <button type="button" class="pad-edit-btn no-print-zone" onclick="openClinicBrandModal()" title="হাসপাতালের নাম পরিবর্তন">✏️</button>
                                    </div>
                                    <div style="font-size: 11.5px;" class="text-muted dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                                </div>
                                <div class="text-end">
                                    <span class="badge bg-success" id="pharm-sheet-badge">PAID</span>
                                    <div style="font-size: 12.5px;" class="fw-bold" id="pharm-sheet-memo-no">PHARM-201</div>
                                </div>
                            </div>

                            <div class="bg-light border rounded p-2 mb-2" style="font-size: 13px;">
                                <div><strong>Customer:</strong> <span id="pharm-sheet-customer" class="fw-bold">Md. Rafiqul Islam</span></div>
                                <div><strong>Status:</strong> <span id="pharm-sheet-method" class="fw-bold text-danger">Cabin Due</span></div>
                            </div>

                            <div class="table-responsive mb-2">
                                <table class="table table-bordered align-middle mb-0">
                                    <thead>
                                        <tr><th>#</th><th>Medicine & Qty</th><th class="text-end">Amount</th></tr>
                                    </thead>
                                    <tbody id="pharm-sheet-items-body"></tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr id="pharm-sheet-subtotal-row" style="display:none;">
                                            <td colspan="2" class="text-end">মোট:</td>
                                            <td class="text-end"><span id="pharm-sheet-subtotal">0</span> ৳</td>
                                        </tr>
                                        <tr id="pharm-sheet-discount-row" style="display:none;">
                                            <td colspan="2" class="text-end text-success">ছাড় (-):</td>
                                            <td class="text-end text-success">- <span id="pharm-sheet-discount">0</span> ৳</td>
                                        </tr>
                                        <tr>
                                            <td colspan="2" class="text-end">Total:</td>
                                            <td class="text-end"><span id="pharm-sheet-total">269</span> ৳</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>

                            <div class="d-flex justify-content-between align-items-center pt-2 border-top small">
                                <span><strong>Pharmacist:</strong> _____________</span>
                                <button type="button" onclick="printPharmMemo()" class="btn btn-primary btn-sm no-print-zone">🖨️ প্রিন্ট</button>
                            </div>
                        </div>

                        <div class="stat-card p-3 mb-3 no-print-zone">
                            <h6 class="fw-bold small mb-2">সাম্প্রতিক ফার্মেসি মেমো</h6>
                        <small class="text-muted d-block mb-2">শুধু দেখা যাবে — হিস্টোরি থেকে মোছা যাবে না</small>
                            <div class="table-responsive" style="max-height: 140px; overflow-y: auto;">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead>
                                        <tr><th>মেমো</th><th>তারিখ</th><th>গ্রাহক</th><th>বিল</th><th></th></tr>
                                    </thead>
                                    <tbody id="pharm-sales-history-body"></tbody>
                                </table>
                            </div>
                        </div>

                        <div class="stat-card p-3 no-print-zone">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="fw-bold small mb-0">ওষুধ স্টক তালিকা</h6>
                                <input type="text" id="stock-filter-input" class="form-control form-control-sm" style="width: 165px;" placeholder="🔍 স্টক সার্চ..." oninput="renderAll()">
                            </div>
                            <small class="text-muted d-block mb-2" id="pos-stock-summary"></small>
                            <div class="table-responsive" style="max-height: 195px; overflow-y: auto;">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead>
                                        <tr id="med-stock-head"><th>ওষুধ</th><th>দাম</th><th>স্টক</th><th></th></tr>
                                    </thead>
                                    <tbody id="med-stock-body"></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ৯. ওষুধ স্টক ইনভেন্টরি -->
            <div id="tab-inventory" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h5 class="fw-bold mb-0">ওষুধ স্টক ও বারকোড ইনভেন্টরি</h5>
                        <small class="text-muted">বারকোড স্ক্যান করে দ্রুত স্টক বৃদ্ধি বা নতুন ওষুধ নিবন্ধন</small>
                    </div>
                    <button onclick="showTab('pharmacy', 'nav-pharmacy')" class="btn btn-outline-secondary btn-sm">← ফার্মেসি POS</button>
                </div>

                <div class="scanner-box mb-4">
                    <div id="scan-stock-alert"></div>
                    <div class="row g-2 align-items-center">
                        <div class="col-md-4">
                            <div class="input-group input-group-sm">
                                <span class="input-group-text bg-white fw-bold">🔫 বারকোড</span>
                                <input type="text" id="stock-scan-input" class="form-control fw-semibold" placeholder="বারকোড স্ক্যান করুন..." onchange="lookupStockBarcode(this.value)">
                                <button type="button" class="btn btn-outline-primary btn-sm" onclick="openBarcodeScanner('stock-scan-input')">📷 স্ক্যান</button>
                            </div>
                        </div>
                        <!-- v5.3.6: বারকোডে স্টক যোগ — পাতা বা বক্স -->
                        <div class="col-md-2">
                            <label class="small fw-bold d-block mb-1">যোগ করবেন</label>
                            <div class="input-group input-group-sm">
                                <input type="number" id="stock-scan-qty" class="form-control fw-bold" value="50" min="1" placeholder="যেমন: 50">
                                <select id="stock-scan-unit" class="form-select fw-bold" style="max-width:82px">
                                    <option value="strip" selected>পাতা</option>
                                    <option value="box">বক্স</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <button type="button" onclick="quickBarcodeStockAdd()" class="btn btn-primary btn-sm w-100">+ স্টক যোগ</button>
                        </div>
                        <div class="col-md-4 d-flex gap-1 flex-wrap">
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="simulateStockScan('89411001')">+50 Napa</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="simulateStockScan('89411005')">+50 Azithrocin</button>
                        </div>
                    </div>
                </div>

                <div class="stat-card p-4">
                    <h6 class="fw-bold mb-3">+ নতুন ওষুধ স্টকে যুক্ত করুন</h6>
                    <div id="inv-alert"></div>
                    <form onsubmit="addMedicine(event)">
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">বারকোড (ঐচ্ছিক)</label>
                                <div class="input-group">
                                    <input type="text" id="m-barcode" class="form-control" placeholder="89411009">
                                    <button type="button" class="btn btn-outline-primary" onclick="openBarcodeScanner('m-barcode')">📷 স্ক্যান</button>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">ওষুধের নাম *</label>
                                <input type="text" id="m-name" class="form-control" required placeholder="Napa Rapid 500mg">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">জেনেরিক নাম</label>
                                <input type="text" id="m-generic" class="form-control" placeholder="Paracetamol">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">কোম্পানি</label>
                                <input type="text" id="m-company" class="form-control" placeholder="Beximco Pharma" list="company-datalist">
                                <datalist id="company-datalist">
                                    <option value="Beximco Pharma"></option>
                                    <option value="Square Pharmaceuticals"></option>
                                    <option value="Renata Limited"></option>
                                    <option value="Incepta Pharmaceuticals"></option>
                                    <option value="ACI Limited"></option>
                                    <option value="Eskayef Pharmaceuticals"></option>
                                    <option value="Aristopharma"></option>
                                    <option value="Drug International"></option>
                                    <option value="Healthcare Pharmaceuticals"></option>
                                    <option value="Opsonin Pharma"></option>
                                    <option value="Nuvista Pharma"></option>
                                    <option value="ACME Laboratories"></option>
                                </datalist>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">প্রতি পাতার দাম (৳) *</label>
                                <input type="number" step="0.01" id="m-price" class="form-control" value="3.00" required oninput="updateMedBoxTotal()">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">প্রতি পিসের দাম (৳)</label>
                                <input type="number" step="0.01" id="m-price-per-piece" class="form-control" placeholder="0.25">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">এক বক্সে কয় পাতা</label>
                                <input type="number" id="m-strips-per-box" class="form-control" placeholder="10" min="1" oninput="updateMedBoxTotal()">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold mb-1">এক বক্সের মোট দাম (৳, অটো)</label>
                                <input type="text" id="m-box-total" class="form-control" value="—" readonly>
                            </div>
                            <!-- v5.3.6: নতুন ওষুধের স্টক — পাতা বা বক্স -->
                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">বর্তমান স্টক *</label>
                                <div class="input-group">
                                    <input type="number" id="m-stock" class="form-control" value="200" required>
                                    <select id="m-stock-unit" class="form-select fw-bold" style="max-width:90px">
                                        <option value="strip" selected>পাতা</option>
                                        <option value="box">বক্স</option>
                                    </select>
                                </div>
                                <small class="text-muted">নতুন ওষুধটি এখন স্টকে যত পাতা/বক্স আছে</small>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">কম হলে সতর্ক (পাতা)</label>
                                <input type="number" id="m-low-limit" class="form-control" value="10" min="0">
                                <small class="text-muted">স্টক এত পাতা বা তার কম হলে লাল দেখাবে</small>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small fw-bold mb-1">মেয়াদ উত্তীর্ণের তারিখ *</label>
                                <input type="date" id="m-expiry" class="form-control" value="2028-12-31" required>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary px-4 py-2 mt-3">+ স্টকে সেভ করুন</button>
                    </form>
                </div>

                <!-- v5.3: স্টক সারাংশ (মোট ভ্যালু শুধু অ্যাডমিন দেখবে) -->
                <div class="row g-3 mb-4" id="inv-summary-row"></div>

                <!-- v5.3: সব ওষুধের সম্পূর্ণ তালিকা -->
                <div class="stat-card p-3 mb-4" id="inv-full-list-card">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">📋 সব ওষুধের তালিকা</h6>
                            <small class="text-muted">সব ওষুধ এক জায়গায় — স্টক, দাম, মেয়াদ ও সতর্কতা</small>
                        </div>
                        <div class="d-flex flex-wrap gap-2 no-print-zone">
                            <select id="inv-company-filter" class="form-select form-select-sm" style="width:170px;" onchange="renderAll()">
                                <option value="ALL">সব কোম্পানি</option>
                            </select>
                            <input type="text" id="inv-list-search" class="form-control form-control-sm" style="width:170px;" placeholder="🔍 ওষুধ খুঁজুন..." oninput="renderFullStockList()">
                            <button type="button" class="btn btn-outline-success btn-sm" onclick="exportStockCsv()">📥 Excel নামান</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="printStockList()">🖨️ প্রিন্ট</button>
                        </div>
                    </div>
                    <div class="table-responsive" style="max-height: 340px; overflow-y: auto;">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead id="inv-full-list-head"></thead>
                            <tbody id="inv-full-list-body"></tbody>
                        </table>
                    </div>
                    <small class="text-muted" id="inv-full-list-count"></small>
                </div>

                <!-- v5.3.4: ওষুধ অর্ডার লিস্ট (বক্স / পাতা + Excel এক্সপোর্ট) -->
                <div class="stat-card p-3 mb-4" id="inv-order-card">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">📦 ওষুধ অর্ডার লিস্ট (বক্স / পাতা)</h6>
                            <small class="text-muted">কম স্টকের ওষুধ স্বয়ংক্রিয়ভাবে যুক্ত হয়, চাইলে যেকোনো ওষুধ বক্স বা পাতা হিসেবে অর্ডারে যোগ করুন</small>
                        </div>
                        <div class="d-flex flex-wrap gap-2 no-print-zone">
                            <button type="button" class="btn btn-success btn-sm" onclick="exportOrderExcel()">📥 অর্ডার Excel নামান</button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="printOrderList()">🖨️ অর্ডার প্রিন্ট</button>
                        </div>
                    </div>
                    <div class="row g-2 bg-light border rounded-3 p-2 mb-3 mx-0 no-print-zone">
                        <div class="col-md-4">
                            <label class="small fw-bold mb-1">ওষুধ নির্বাচন / নাম</label>
                            <input type="text" id="order-add-med-name" list="medicine-datalist" class="form-control form-control-sm fw-semibold" placeholder="ওষুধ খুঁজুন বা নাম লিখুন...">
                        </div>
                        <div class="col-md-2">
                            <label class="small fw-bold mb-1">কোম্পানি</label>
                            <input type="text" id="order-add-company" class="form-control form-control-sm" placeholder="ঐচ্ছিক">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="small fw-bold mb-1">পরিমাণ</label>
                            <input type="number" id="order-add-qty" class="form-control form-control-sm fw-bold text-center" value="5" min="1">
                        </div>
                        <div class="col-4 col-md-2">
                            <label class="small fw-bold mb-1">ইউনিট</label>
                            <select id="order-add-unit" class="form-select form-select-sm fw-semibold">
                                <option value="বক্স">📦 বক্স</option>
                                <option value="পাতা">💊 পাতা</option>
                            </select>
                        </div>
                        <div class="col-4 col-md-2 d-flex align-items-end">
                            <button type="button" class="btn btn-primary btn-sm w-100" onclick="addManualOrderItem()">+ অর্ডারে যোগ</button>
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead>
                                <tr><th>#</th><th>ওষুধ</th><th>কোম্পানি</th><th>বারকোড</th><th>বর্তমান স্টক</th><th>অর্ডার পরিমাণ</th><th>ইউনিট (বক্স/পাতা)</th><th class="no-print-zone"></th></tr>
                            </thead>
                            <tbody id="inv-order-body"></tbody>
                        </table>
                    </div>
                    <small class="text-muted d-block mt-2" id="inv-order-count"></small>
                </div>
            </div>

            <!-- ৯.৫ অ্যাডমিন ব্যয়, প্রজেক্ট কস্ট ও স্টাফ বেতন ম্যানেজমেন্ট -->
            <div id="tab-expenses" class="tab-section">
                <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                    <div>
                        <h5 class="fw-bold mb-0">ব্যয়, প্রজেক্ট কস্ট ও স্টাফ বেতন হিসাব</h5>
                        <small class="text-muted">স্টাফদের কার কত বেতন দেওয়া হয়েছে এবং কী কী ব্যয় হয়েছে তা ইনপুট দিলেই সরাসরি লাভ-ক্ষতি আপডেট হবে</small>
                    </div>
                    <div class="d-flex gap-2 no-print-zone">
                        <button type="button" onclick="showTab('reports', 'nav-reports')" class="btn btn-outline-primary btn-sm">📈 পূর্ণাঙ্গ রিপোর্ট দেখুন</button>
                        <button type="button" onclick="window.print()" class="btn btn-outline-secondary btn-sm">🖨️ প্রিন্ট</button>
                    </div>
                </div>

                <!-- সরাসরি প্লাস-মাইনাস লাভ-ক্ষতি লাইভ ক্যালকুলেটর বার -->
                <div class="stat-card p-3 mb-4">
                    <div class="row g-3 align-items-center text-center text-md-start">
                        <div class="col-md-4">
                            <div class="p-3 rounded-3 h-100" style="background: var(--primary-soft); border: 1px solid #bfdbfe;">
                                <div class="small fw-bold text-primary mb-1">(+) সর্বমোট আয় (Total Income)</div>
                                <div class="fs-4 fw-bold text-primary num-font">+<span id="exp-tab-total-inc">0</span> ৳</div>
                                <small class="text-muted">ক্লিনিক • কেবিন • ল্যাব • ফার্মেসি</small>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="p-3 rounded-3 h-100" style="background: var(--rose-soft); border: 1px solid #fecaca;">
                                <div class="small fw-bold text-danger mb-1">(−) সর্বমোট ব্যয় (Total Cost)</div>
                                <div class="fs-4 fw-bold text-danger num-font">−<span id="exp-tab-total-cost">0</span> ৳</div>
                                <small class="text-muted d-block">
                                    ডাক্তার: <strong id="exp-sub-doc">0</strong>৳ • বেতন: <strong id="exp-sub-staff">0</strong>৳ • খরচ: <strong id="exp-sub-other">0</strong>৳
                                </small>
                            </div>
                        </div>

                        <div class="col-md-4">
                            <div class="p-3 rounded-3 h-100" id="exp-tab-result-box" style="background: var(--emerald-soft); border: 1.5px solid #6ee7b7;">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="small fw-bold text-success" id="exp-tab-result-title">(=) সরাসরি নিট লাভ (Profit)</span>
                                    <span class="soft-badge soft-green" id="exp-tab-result-badge">লাভ</span>
                                </div>
                                <div class="fs-3 fw-bold text-success num-font" id="exp-tab-result-val">+0 ৳</div>
                                <small class="text-muted">আয় থেকে সকল ব্যয় বিয়োগফল</small>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row g-3">
                    <!-- বাম পাশ: স্টাফদের বেতন তালিকা (কার কত বেতন দেওয়া হয়েছে) -->
                    <div class="col-lg-6">
                        <div class="stat-card p-3 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div>
                                    <h6 class="fw-bold mb-0">👥 স্টাফদের বেতন তালিকা</h6>
                                    <small class="text-muted">কার কত বেতন নির্ধারিত ও কত টাকা দেওয়া হয়েছে</small>
                                </div>
                                <span class="soft-badge soft-blue" id="staff-count-badge">0 জন স্টাফ</span>
                            </div>

                            <!-- স্টাফ খুঁজুন -->
                            <div class="input-group input-group-sm mb-2 no-print-zone">
                                <span class="input-group-text bg-light">🔍</span>
                                <input type="text" id="staff-list-search" class="form-control" placeholder="স্টাফ খুঁজুন (নাম/পদবি)..." oninput="renderAll()">
                            </div>

                            <!-- নতুন স্টাফ যোগ করার ফর্ম -->
                            <form onsubmit="addStaffMember(event)" class="bg-light border rounded-3 p-2 mb-3 no-print-zone">
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-4">
                                        <label class="small fw-bold">স্টাফের নাম *</label>
                                        <input type="text" id="st-name" class="form-control form-control-sm fw-semibold" placeholder="যেমন: রাহিমা আক্তার" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="small fw-bold">পদবি</label>
                                        <select id="st-role" class="form-select form-select-sm">
                                            <option value="সিনিয়র নার্স">সিনিয়র নার্স</option>
                                            <option value="ল্যাব টেকনিশিয়ান">ল্যাব টেকনিশিয়ান</option>
                                            <option value="রিসেপশনিস্ট">রিসেপশনিস্ট</option>
                                            <option value="ফার্মাসিস্ট">ফার্মাসিস্ট</option>
                                            <option value="ম্যানেজার">ম্যানেজার</option>
                                            <option value="ওয়ার্ড বয় / ক্লিনার">ওয়ার্ড বয় / ক্লিনার</option>
                                        </select>
                                    </div>
                                    <div class="col-6 col-md-2">
                                        <label class="small fw-bold">বেতন ৳</label>
                                        <input type="number" id="st-salary" class="form-control form-control-sm fw-bold" placeholder="10000" min="0" required>
                                    </div>
                                    <div class="col-6 col-md-3">
                                        <label class="small fw-bold">দেওয়া হলো ৳</label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" id="st-paid" class="form-control fw-bold" placeholder="5000" min="0" value="0" required>
                                            <button type="submit" class="btn btn-primary fw-bold">+</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="row g-2 mt-2">
                                    <div class="col-md-4">
                                        <label class="small fw-bold">যোগদানের তারিখ</label>
                                        <input type="date" id="st-date" class="form-control form-control-sm fw-semibold" data-today>
                                    </div>
                                    <div class="col-md-8">
                                        <!-- v5.3.27: নিজের পদ যোগ (শুধু অ্যাডমিন — এই ট্যাবই অ্যাডমিন-শুধু) -->
                                        <label class="small fw-bold">নতুন পদ যোগ করুন</label>
                                        <div id="st-role-custom-wrap">
                                            <div class="input-group input-group-sm">
                                                <input type="text" id="st-new-role" class="form-control fw-semibold" placeholder="নতুন পদের নাম লিখুন (যেমন: ড্রাইভার)" maxlength="60" onkeydown="if(event.key==='Enter'){event.preventDefault();addSalaryPosition();}">
                                                <button type="button" class="btn btn-outline-danger fw-bold" onclick="addSalaryPosition()">＋ পদ যোগ করুন</button>
                                            </div>
                                            <div id="st-role-msg" class="mt-1"></div>
                                            <div id="st-role-custom-list" class="mt-1 d-flex flex-wrap gap-1"></div>
                                        </div>
                                    </div>
                                </div>
                            </form>

                            <div class="table-responsive">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead>
                                        <tr>
                                            <th>স্টাফের নাম ও পদবি</th>
                                            <th>তারিখ</th>
                                            <th style="width: 100px;">বেতন (৳)</th>
                                            <th style="width: 110px;">দেওয়া হয়েছে (৳)</th>
                                            <th>বকেয়া</th>
                                            <th class="text-end no-print-zone">অ্যাকশন</th>
                                        </tr>
                                    </thead>
                                    <tbody id="staff-salary-body"></tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td colspan="3" class="text-end">মোট প্রদত্ত স্টাফ বেতন:</td>
                                            <td class="text-danger fs-6 num-font">−<span id="staff-total-paid-foot">0</span> ৳</td>
                                            <td colspan="2"><small class="text-muted">বকেয়া: <span id="staff-total-due-foot">0</span> ৳</small></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- ডান পাশ: কী কী ব্যয় করা হয়েছে (সকল প্রজেক্ট ও অপারেশন খরচ ইনপুট) -->
                    <div class="col-lg-6">
                        <div class="stat-card p-3 h-100">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div>
                                    <h6 class="fw-bold mb-0">🧾 অন্যান্য ব্যয় ও প্রজেক্ট কস্ট খাতা</h6>
                                    <small class="text-muted">কী কী খাতে বা প্রজেক্টে কত ব্যয় করা হয়েছে তার তালিকা</small>
                                </div>
                                <span class="soft-badge soft-red" id="other-exp-count-badge">0টি খরচ</span>
                            </div>

                            <!-- নতুন ব্যয় / প্রজেক্ট খরচ লেখার ফর্ম -->
                            <form onsubmit="addAdminExpenseFromPanel(event)" class="bg-light border rounded-3 p-2 mb-3 no-print-zone">
                                <div class="row g-2 mb-2">
                                    <div class="col-md-4">
                                        <label class="small fw-bold">তারিখ</label>
                                        <input type="date" id="adm-exp-date" class="form-control form-control-sm fw-semibold" data-today required>
                                    </div>
                                    <div class="col-md-8">
                                        <label class="small fw-bold">ব্যয়ের খাত / প্রজেক্ট নির্বাচন *</label>
                                        <select id="adm-exp-cat" class="form-select form-select-sm fw-semibold">
                                            <option value="ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ">🏢 ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ</option>
                                            <option value="বিদ্যুৎ, গ্যাস ও জেনারেটর বিল">⚡ বিদ্যুৎ, গ্যাস ও জেনারেটর বিল</option>
                                            <option value="ল্যাব রিএজেন্ট ও মেশিনারি প্রজেক্ট">🧪 ল্যাব রিএজেন্ট ও মেশিনারি প্রজেক্ট</option>
                                            <option value="কেবিন সংস্কার ও নতুন প্রজেক্ট">🏗️ কেবিন সংস্কার ও নতুন প্রজেক্ট</option>
                                            <option value="ফার্মেসি ওষুধ পাইকারি ক্রয়">💊 ফার্মেসি ওষুধ পাইকারি ক্রয়</option>
                                            <option value="মার্কেটিং, সাইনবোর্ড ও প্রিন্টিং">📢 মার্কেটিং, সাইনবোর্ড ও প্রিন্টিং</option>
                                            <option value="অফিস খরচ ও আপ্যায়ন">☕ অফিস খরচ ও আপ্যায়ন</option>
                                            <option value="অন্যান্য ব্যয়">📌 অন্যান্য ব্যয়</option>
                                        </select>
                                        <!-- v5.3.26: নিজের খাত যোগ (শুধু অ্যাডমিন) -->
                                        <div id="adm-exp-cat-custom-wrap" class="mt-2">
                                            <div class="input-group input-group-sm">
                                                <input type="text" id="adm-exp-new-cat" class="form-control fw-semibold" placeholder="নতুন খাতের নাম লিখুন" maxlength="60" onkeydown="if(event.key==='Enter'){event.preventDefault();addExpenseCategory();}">
                                                <button type="button" class="btn btn-outline-danger fw-bold" onclick="addExpenseCategory()">＋ খাত যোগ করুন</button>
                                            </div>
                                            <div id="adm-exp-cat-msg" class="mt-1"></div>
                                            <div id="adm-exp-cat-custom-list" class="mt-1 d-flex flex-wrap gap-1"></div>
                                        </div>
                                    </div>
                                </div>
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-5">
                                        <label class="small fw-bold">কী ব্যয় করা হয়েছে (বিবরণ লিখুন) *</label>
                                        <input type="text" id="adm-exp-note" class="form-control form-control-sm fw-semibold" placeholder="যেমন: নতুন ইসিজি মেশিন ক্রয় / নভেম্বর বিদ্যুৎ বিল" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="small fw-bold">পেমেন্ট মাধ্যম</label>
                                        <select id="adm-exp-method" class="form-select form-select-sm fw-semibold">
                                            <option value="Cash">💵 Cash (নগদ)</option>
                                            <option value="bKash">📱 bKash</option>
                                            <option value="Nagad">📲 Nagad</option>
                                            <option value="Card">💳 Card</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="small fw-bold">খরচের পরিমাণ (৳) *</label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" id="adm-exp-amount" class="form-control fw-bold text-danger" placeholder="টাকা ৳" min="1" required>
                                            <button type="submit" class="btn btn-danger fw-bold">+ যোগ</button>
                                        </div>
                                    </div>
                                </div>
                            </form>

                            <div class="table-responsive" style="max-height: 320px; overflow-y: auto;">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead>
                                        <tr>
                                            <th>খাত / প্রজেক্ট</th>
                                            <th>কী ব্যয় করা হয়েছে (বিবরণ)</th>
                                            <th>মাধ্যম</th>
                                            <th style="width: 115px;">টাকা (৳)</th>
                                            <th class="text-end no-print-zone"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="adm-expense-table-body"></tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td colspan="3" class="text-end">মোট প্রজেক্ট ও অন্যান্য ব্যয়:</td>
                                            <td class="text-danger fs-6 num-font">−<span id="adm-other-exp-foot">0</span> ৳</td>
                                            <td class="no-print-zone"></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- v5.3.2: মাসিক বেতন রিপোর্ট (সংরক্ষিত রোস্টার + মাস অনুযায়ী) -->
                <div class="stat-card p-3 mt-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <div>
                            <h6 class="fw-bold mb-0">📅 মাসিক বেতন রিপোর্ট</h6>
                            <small class="text-muted">স্টাফ একবার যোগ করলেই রোস্টারে থাকবে — পরের মাসে নাম না লিখে তালিকা থেকে বেছে বেতন দিন</small>
                        </div>
                        <span class="soft-badge soft-blue" id="salary-report-count-badge">0 জন</span>
                    </div>
                    <div id="salary-report-alert"></div>
                    <!-- বেতন দেওয়ার ফর্ম -->
                    <form onsubmit="addSalaryPayment(event)" class="bg-light border rounded-3 p-2 mb-3 no-print-zone">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-4">
                                <label class="small fw-bold">স্টাফ নির্বাচন *</label>
                                <select id="sal-pay-staff" class="form-select form-select-sm fw-semibold" onchange="onSalaryPayStaffChange()"></select>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="small fw-bold">মাস *</label>
                                <input type="month" id="sal-pay-month" class="form-control form-control-sm fw-semibold" data-salary-month>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="small fw-bold">বেতন (৳) *</label>
                                <input type="number" id="sal-pay-amount" class="form-control form-control-sm fw-bold" min="0" required>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="small fw-bold">পেমেন্টের তারিখ</label>
                                <input type="date" id="sal-pay-date" class="form-control form-control-sm fw-semibold" data-today>
                            </div>
                            <div class="col-6 col-md-2">
                                <label class="small fw-bold">দেওয়া হলো (৳)</label>
                                <div class="input-group input-group-sm">
                                    <input type="number" id="sal-pay-paid" class="form-control fw-bold" min="0" value="0" required>
                                    <button type="submit" class="btn btn-primary fw-bold">+ দিন</button>
                                </div>
                            </div>
                        </div>
                        <div class="row g-2 mt-1">
                            <div class="col-md-4">
                                <label class="small fw-bold">পেমেন্ট মাধ্যম</label>
                                <select id="sal-pay-method" class="form-select form-select-sm fw-semibold">
                                    <option value="Cash">💵 Cash (নগদ)</option>
                                    <option value="bKash">📱 bKash</option>
                                    <option value="Nagad">📲 Nagad</option>
                                    <option value="Card">💳 Card</option>
                                </select>
                            </div>
                        </div>
                    </form>
                    <!-- রিপোর্ট ফিল্টার + এক্সপোর্ট -->
                    <div class="d-flex flex-wrap gap-2 align-items-end mb-2 no-print-zone">
                        <div>
                            <label class="small fw-bold">মাস দেখুন</label>
                            <input type="month" id="salary-report-month" class="form-control form-control-sm fw-semibold" data-salary-month onchange="renderSalaryReport()">
                        </div>
                        <div class="flex-grow-1" style="min-width: 160px;">
                            <label class="small fw-bold">খুঁজুন (নাম/পদবি)</label>
                            <input type="text" id="salary-report-search" class="form-control form-control-sm" placeholder="নাম লিখুন..." oninput="renderSalaryReport()">
                        </div>
                        <div>
                            <label class="small fw-bold">পদবি অনুযায়ী</label>
                            <select id="salary-report-role" class="form-select form-select-sm fw-semibold" onchange="renderSalaryReport()"><option value="">সব পদবি</option></select>
                        </div>
                        <div>
                            <label class="small fw-bold">পেমেন্টের তারিখ</label>
                            <input type="date" id="salary-report-pay-date" class="form-control form-control-sm fw-semibold" data-today>
                        </div>
                        <button type="button" class="btn btn-success btn-sm" onclick="exportSalaryReportExcel()">📥 Excel নামান</button>
                        <button type="button" class="btn btn-outline-secondary btn-sm" onclick="printSalaryReport()">🖨️ প্রিন্ট / PDF</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead>
                                <tr>
                                    <th>স্টাফের নাম ও পদবি</th>
                                    <th>বেতন (৳)</th>
                                    <th>দেওয়া হয়েছে (৳)</th>
                                    <th>বকেয়া (৳)</th>
                                    <th>পেমেন্টের তারিখ</th>
                                    <th>অবস্থা</th>
                                </tr>
                            </thead>
                            <tbody id="salary-report-body"></tbody>
                            <tfoot class="table-light fw-bold">
                                <tr>
                                    <td class="text-end">মোট:</td>
                                    <td id="salary-report-total-salary">0 ৳</td>
                                    <td id="salary-report-total-paid">0 ৳</td>
                                    <td id="salary-report-total-due">0 ৳</td>
                                    <td colspan="2"></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div id="salary-report-summary" class="small fw-bold mt-2"></div>
                    <div class="mt-3">
                        <h6 class="fw-bold mb-1">💵 এই মাসের পেমেন্টের তালিকা</h6>
                        <div class="table-responsive" style="max-height: 220px; overflow-y: auto;">
                            <table class="table table-sm align-middle mb-0 small">
                                <thead><tr><th>তারিখ</th><th>স্টাফ</th><th>মাধ্যম</th><th>বেতন (৳)</th><th>দেওয়া (৳)</th><th class="text-end no-print-zone"></th></tr></thead>
                                <tbody id="salary-payments-body"></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ১০. নতুন ভিজ্যুয়াল আয়-ব্যয় ও নিট লাভ রিপোর্ট (COMPLETELY REDESIGNED) -->
            <div id="tab-reports" class="tab-section">
                <!-- হেডার ও পিরিয়ড সুইচার -->
                <div class="rep-header-bar d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                    <div>
                        <h5 class="fw-bold mb-0">📊 আয়, ব্যয় ও লাভ-লস স্টেটমেন্ট</h5>
                        <small class="text-muted fw-medium" id="rep-period-subtitle">সকল খাতের সম্মিলিত আর্থিক প্রতিবেদন</small>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2 no-print-zone">
                        <div class="seg-wrap" id="rep-period-btns">
                            <button type="button" class="btn btn-sm btn-primary period-pill" onclick="setDashboardPeriod('daily')">আজ</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('weekly')">৭ দিন</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('monthly')">১ মাস</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('sixmonths')">৬ মাস</button>
                            <button type="button" class="btn btn-sm text-secondary period-pill" onclick="setDashboardPeriod('yearly')">১ বছর</button>
                        </div>
                        <div class="d-inline-flex align-items-center gap-1 bg-white border rounded-3 px-2 py-1 shadow-sm" title="কাস্টম তারিখ অনুযায়ী লাভ-লস দেখুন">
                            <span class="small">📅</span>
                            <input type="date" id="rep-date-from" class="form-control form-control-sm border-0 py-0 px-1 fw-semibold" style="width: 126px;" data-today onchange="applyCustomDateRange('rep')">
                            <span class="text-muted small fw-bold">→</span>
                            <input type="date" id="rep-date-to" class="form-control form-control-sm border-0 py-0 px-1 fw-semibold" style="width: 126px;" data-today onchange="applyCustomDateRange('rep')">
                        </div>
                        <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">🖨️ প্রিন্ট</button>
                    </div>
                </div>

                <!-- ৪টি এক্সিকিউটিভ ফিন্যান্সিয়াল সামারি কার্ড -->
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card" style="border-top: 3px solid var(--primary);">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <span class="kpi-label">সর্বমোট আয় (Income)</span>
                                <span class="kpi-icon" style="background: var(--primary-soft); color: var(--primary);">💰</span>
                            </div>
                            <div class="kpi-value num-font text-primary"><span id="rep-total-income">0</span> ৳</div>
                            <small class="text-muted">ক্লিনিক • কেবিন • ল্যাব • ফার্মেসি</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card" style="border-top: 3px solid var(--rose);">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <span class="kpi-label">সর্বমোট ব্যয় (Expense)</span>
                                <span class="kpi-icon" style="background: var(--rose-soft); color: var(--rose);">📤</span>
                            </div>
                            <div class="kpi-value num-font text-danger"><span id="rep-total-expense">0</span> ৳</div>
                            <small class="text-muted">ডাক্তার কমিশন ও অপারেশন খরচ</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card" id="rep-profit-card" style="border-top: 3px solid var(--emerald); background: linear-gradient(180deg, #ffffff 0%, #f0fdf4 100%);">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <span class="kpi-label text-success fw-bold" id="rep-profit-label">নিট লাভ (Net Profit)</span>
                                <span class="soft-badge soft-green" id="rep-profit-margin-badge">0% লাভ</span>
                            </div>
                            <div class="kpi-value num-font text-success" id="rep-profit-val-wrap"><span id="rep-net-profit">0</span> ৳</div>
                            <small class="text-muted">সকল ব্যয় বাদে প্রকৃত ফলাফল</small>
                        </div>
                    </div>
                    <div class="col-6 col-lg-3">
                        <div class="kpi-card" style="border-top: 3px solid var(--amber);">
                            <div class="d-flex justify-content-between align-items-start mb-1">
                                <span class="kpi-label">বকেয়া বিল (Receivable)</span>
                                <span class="kpi-icon" style="background: var(--amber-soft); color: var(--amber);">⏳</span>
                            </div>
                            <div class="kpi-value num-font" style="color: #b45309;"><span id="rep-pending-due">0</span> ৳</div>
                            <small class="text-muted">ভর্তি কেবিন ও সিরিয়াল বকেয়া</small>
                        </div>
                    </div>
                </div>

                <!-- ভিজ্যুয়াল ডোনাট চার্ট + খাতওয়ারী বার + নতুন খরচ এন্ট্রি -->
                <div class="row g-3 mb-4">
                    <!-- ১. আয় বনাম ব্যয় ডোনাট চার্ট -->
                    <div class="col-lg-4">
                        <div class="stat-card p-3 h-100 d-flex flex-column justify-content-between">
                            <h6 class="fw-bold mb-2">আয় বনাম ব্যয় অনুপাত</h6>
                            <div class="my-2">
                                <div class="donut-ring" id="rep-donut-ring" style="background: conic-gradient(#10b981 0% 70%, #ef4444 70% 100%);">
                                    <div class="donut-hole">
                                        <small class="text-muted" style="font-size: 11px;">নিট মার্জিন</small>
                                        <strong class="fs-5 text-success num-font" id="rep-donut-pct">70%</strong>
                                    </div>
                                </div>
                            </div>
                            <div class="d-flex justify-content-around small pt-2 border-top">
                                <span><span style="color:#10b981;">●</span> নিট লাভ: <strong id="rep-legend-profit">0 ৳</strong></span>
                                <span><span style="color:#ef4444;">●</span> ব্যয়: <strong id="rep-legend-exp">0 ৳</strong></span>
                            </div>
                        </div>
                    </div>

                    <!-- ২. কোন ডিপার্টমেন্ট থেকে কত আয় (Visual Progress Bars) -->
                    <div class="col-lg-4">
                        <div class="stat-card p-3 h-100 d-flex flex-column justify-content-between">
                            <h6 class="fw-bold mb-2">খাতভিত্তিক আয়ের চিত্র</h6>
                            <div id="rep-dept-bars" class="d-flex flex-column gap-3 my-auto py-1"></div>
                            <div class="small text-muted pt-2 border-top d-flex justify-content-between">
                                <span>সবচেয়ে বেশি আয়:</span>
                                <strong class="text-dark" id="rep-top-dept-name">ক্লিনিক ও কেবিন</strong>
                            </div>
                        </div>
                    </div>

                    <!-- ৩. ক্লিনিকের অন্যান্য ব্যয় এন্ট্রি ও স্টাফ বেতন শর্টকাট -->
                    <div class="col-lg-4 no-print-zone">
                        <div class="stat-card p-3 h-100 d-flex flex-column justify-content-between">
                            <div>
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <h6 class="fw-bold mb-0">+ দ্রুত ব্যয় এন্ট্রি</h6>
                                    <button type="button" onclick="showTab('expenses', 'nav-expenses')" class="btn btn-sm btn-outline-danger py-0 px-2">👥 স্টাফ বেতন প্যানেল →</button>
                                </div>
                                <div id="expense-add-alert"></div>
                                <form onsubmit="addClinicGeneralExpense(event)">
                                    <div class="mb-2">
                                        <select id="exp-cat" class="form-select form-select-sm fw-semibold">
                                            <option value="ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ">🏢 ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ</option>
                                            <option value="বিদ্যুৎ ও জেনারেটর বিল">⚡ বিদ্যুৎ ও জেনারেটর বিল</option>
                                            <option value="ল্যাব রিএজেন্ট ও মেশিনারি">🧪 ল্যাব রিএজেন্ট ও মেশিনারি</option>
                                            <option value="কেবিন সংস্কার ও প্রজেক্ট খরচ">🏗️ কেবিন সংস্কার ও প্রজেক্ট খরচ</option>
                                            <option value="অফিস, প্রিন্টিং ও আপ্যায়ন">☕ অফিস, প্রিন্টিং ও আপ্যায়ন</option>
                                        </select>
                                    </div>
                                    <div class="row g-2 mb-2">
                                        <div class="col-7">
                                            <input type="text" id="exp-note" class="form-control form-control-sm" placeholder="কী ব্যয় করা হয়েছে...">
                                        </div>
                                        <div class="col-5">
                                            <input type="number" id="exp-amount" class="form-control form-control-sm fw-bold" placeholder="টাকা ৳" min="1" required>
                                        </div>
                                    </div>
                                    <div class="row g-2 mb-2">
                                        <div class="col-6">
                                            <label class="small fw-bold">তারিখ</label>
                                            <input type="date" id="exp-date" class="form-control form-control-sm fw-semibold" data-today>
                                        </div>
                                        <div class="col-6">
                                            <label class="small fw-bold">পেমেন্ট মাধ্যম</label>
                                            <select id="exp-method" class="form-select form-select-sm fw-semibold">
                                                <option value="Cash">💵 Cash (নগদ)</option>
                                                <option value="bKash">📱 bKash</option>
                                                <option value="Nagad">📲 Nagad</option>
                                                <option value="Card">💳 Card</option>
                                            </select>
                                        </div>
                                    </div>
                                    <button type="submit" class="btn btn-danger btn-sm w-100 py-2">+ ব্যয় যোগ ও লাভ-লস আপডেট</button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- পরিষ্কার ২-কলাম আয় ও ব্যয় লেজার টেবিল -->
                <div class="row g-3">
                    <!-- বাম পাশ: সকল আয়ের খতিয়ান -->
                    <div class="col-lg-7">
                        <div class="stat-card p-3 h-100">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="soft-badge soft-green">▲ আয়ের খতিয়ান</span>
                                    <small class="text-muted fw-semibold" id="rep-income-count-label">০টি লেনদেন</small>
                                </div>
                                <div class="seg-wrap no-print-zone" id="rep-inc-filter-btns">
                                    <button type="button" class="btn btn-sm btn-primary period-pill py-1 px-2" onclick="setReportIncomeFilter('ALL')">সব</button>
                                    <button type="button" class="btn btn-sm text-secondary period-pill py-1 px-2" onclick="setReportIncomeFilter('CLINIC')">ক্লিনিক</button>
                                    <button type="button" class="btn btn-sm text-secondary period-pill py-1 px-2" onclick="setReportIncomeFilter('LAB')">ল্যাব</button>
                                    <button type="button" class="btn btn-sm text-secondary period-pill py-1 px-2" onclick="setReportIncomeFilter('PHARM')">ফার্মেসি</button>
                                </div>
                            </div>

                            <div class="table-responsive" style="max-height: 360px; overflow-y: auto;">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead>
                                        <tr>
                                            <th>খাত</th>
                                            <th>ভাউচার / তারিখ</th>
                                            <th>রোগী / বিবরণ</th>
                                            <th>মাধ্যম</th>
                                            <th class="text-end">জমা (৳)</th>
                                            <th class="no-print-zone"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="rep-unified-income-body"></tbody>
                                    <tfoot class="table-light fw-bold">
                                        <tr>
                                            <td colspan="5" class="text-end">তালিকাভুক্ত মোট নগদ আয়:</td>
                                            <td class="text-end text-success fs-6">+<span id="rep-ledger-inc-sum">0</span> ৳</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                            <div class="small text-muted mt-2" id="rep-income-method-summary"></div>
                        </div>
                    </div>

                    <!-- ডান পাশ: সকল ব্যয়ের খতিয়ান ও নিট ব্যালেন্স -->
                    <div class="col-lg-5">
                        <div class="stat-card p-3 h-100 d-flex flex-column justify-content-between">
                            <div>
                                <div class="d-flex justify-content-between align-items-center mb-3">
                                    <span class="soft-badge soft-red">▼ ব্যয়ের খতিয়ান</span>
                                    <small class="text-muted fw-semibold" id="rep-expense-count-label">০টি ভাউচার</small>
                                </div>

                                <div class="table-responsive" style="max-height: 295px; overflow-y: auto;">
                                    <table class="table table-sm table-hover align-middle mb-0 small">
                                        <thead>
                                            <tr>
                                                <th>খাত ও ভাউচার</th>
                                                <th>বিবরণ</th>
                                                <th>মাধ্যম</th>
                                                <th class="text-end">খরচ (৳)</th>
                                                <th class="no-print-zone"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="rep-unified-expense-body"></tbody>
                                        <tfoot class="table-light fw-bold">
                                            <tr>
                                                <td colspan="3" class="text-end">মোট ভাউচার ব্যয়:</td>
                                                <td class="text-end text-danger fs-6">-<span id="rep-ledger-exp-sum">0</span> ৳</td>
                                                <td class="no-print-zone"></td>
                                            </tr>
                                        </tfoot>
                                    </table>
                                </div>
                                <div class="small text-muted mt-2" id="rep-expense-method-summary"></div>
                            </div>

                            <!-- নিট ব্যালেন্স বক্স -->
                            <div class="p-3 rounded-3 mt-3 d-flex justify-content-between align-items-center" style="background: var(--emerald-soft); border: 1px solid #a7f3d0;">
                                <div>
                                    <div class="fw-bold text-dark">চূড়ান্ত নিট লাভ (আয় − ব্যয়)</div>
                                    <small class="text-muted">নির্বাচিত সময়কাল অনুযায়ী</small>
                                </div>
                                <div class="fs-4 fw-bold text-success num-font"><span id="rep-bottom-net-profit">0</span> ৳</div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- লিগ্যাসি হিডেন এলিমেন্টস (কম্প্যাটিবিলিটির জন্য) -->
                <div class="d-none">
                    <table><tbody id="report-clinic-body"></tbody><tbody id="report-lab-body"></tbody><tbody id="report-pharmacy-body"></tbody><tbody id="report-expense-body"></tbody></table>
                </div>
            </div>

            <!-- ১১. হাসপাতাল নাম, প্যাড সেটিংস ও পাসওয়ার্ড কন্ট্রোল -->
            <div id="tab-passwords" class="tab-section">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h5 class="fw-bold mb-0">হাসপাতালের নাম, প্যাড ও পাসওয়ার্ড সেটিংস</h5>
                        <small class="text-muted">প্যাডের হেডিং ও ডিপার্টমেন্ট লগইন পিন নিয়ন্ত্রণ</small>
                    </div>
                    <button onclick="showTab('dashboard', 'nav-dashboard')" class="btn btn-outline-secondary btn-sm">← ড্যাশবোর্ড</button>
                </div>

                <!-- হাসপাতালের নাম ও প্রিন্ট প্যাড হেডিং সেটিংস কার্ড -->
                <div class="stat-card p-3 mb-3">
                    <h6 class="fw-bold mb-2">🏥 হাসপাতাল / ক্লিনিকের নাম ও প্রিন্ট প্যাড হেডিং</h6>
                    <small class="text-muted d-block mb-3">এখানে নাম পরিবর্তন করলে প্রেসক্রিপশন, ল্যাব রিপোর্ট, ফার্মেসি মেমো ও ডিসচার্জ ভাউচারসহ সব প্রিন্ট প্যাডে অটো পরিবর্তন হবে।</small>
                    <div id="brand-inline-alert"></div>
                    <form onsubmit="saveClinicBrandInline(event)">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-5">
                                <label class="small fw-bold mb-1">হাসপাতাল / ক্লিনিকের পূর্ণ নাম *</label>
                                <input type="text" id="inline-clinic-name" class="form-control form-control-sm fw-bold" required>
                            </div>
                            <div class="col-md-4">
                                <label class="small fw-bold mb-1">ঠিকানা</label>
                                <input type="text" id="inline-clinic-address" class="form-control form-control-sm" required>
                            </div>
                            <div class="col-md-3">
                                <label class="small fw-bold mb-1">হটলাইন / মোবাইল</label>
                                <div class="input-group input-group-sm">
                                    <input type="text" id="inline-clinic-phone" class="form-control fw-semibold" required>
                                    <button type="submit" class="btn btn-primary fw-bold">✓ সেভ</button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>

                <div id="password-save-alert"></div>

                                <!-- v5.3.17: লগইন ব্যবস্থা — প্রত্যেকের আলাদা অ্যাকাউন্ট (শুধু অ্যাডমিন) -->
                <div class="alert alert-danger py-2 small mb-3">
                    <strong>⚠️ প্রথমে অ্যাডমিন পাসওয়ার্ড বদলান:</strong> অ্যাডমিন আইডি <strong>admin</strong>, ডিফল্ট পাসওয়ার্ড <strong>1234</strong> — প্রথম লগইনের পরই এটা বদলে নিন (কমপক্ষে ৬ অক্ষর)। পুরনো রোল-PIN (1234/2222/3333/4444/5555) দিয়ে আর লগইন হয় না — প্রত্যেক কর্মীকে নিচে থেকে আলাদা অ্যাকাউন্ট (নাম + ডিপার্টমেন্ট + পাসওয়ার্ড) বানিয়ে দিতে হবে, তারপর তারা নিজের নাম বেছে লগইন করবে।
                    নতুন পাসওয়ার্ড কাউকে জানাবেন না; লিখে রাখলে নিরাপদ জায়গায় রাখুন।
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="stat-card p-3 h-100">
                            <h6 class="fw-bold mb-1">👑 অ্যাডমিন পাসওয়ার্ড</h6>
                            <small class="text-muted d-block mb-2">অ্যাডমিন নিজের পাসওয়ার্ড বদলায় — বর্তমান পাসওয়ার্ড লাগে (কমপক্ষে ৬ অক্ষর)। পাসওয়ার্ড দেখা যায় না।</small>
                            <div class="d-flex flex-column gap-1" style="max-width: 320px;">
                                <input type="password" id="pin-cur-admin" class="form-control form-control-sm fw-bold text-center" placeholder="বর্তমান অ্যাডমিন পাসওয়ার্ড" autocomplete="current-password">
                                <input type="password" id="pin-new-admin" class="form-control form-control-sm fw-bold text-center" placeholder="নতুন পাসওয়ার্ড (কমপক্ষে ৬ অক্ষর)" autocomplete="new-password">
                                <input type="password" id="pin-confirm-admin" class="form-control form-control-sm fw-bold text-center" placeholder="নতুন পাসওয়ার্ড আবার" autocomplete="new-password">
                                <button type="button" class="btn btn-primary btn-sm fw-bold" onclick="erpSaveAdminPassword()">✓ পাসওয়ার্ড বদলান</button>
                            </div>
                                <div class="mt-3 pt-3 border-top">
                                    <button type="button" class="btn btn-outline-danger btn-sm fw-bold w-100" onclick="clearAllData()">🗑️ সব ডাটা রিসেট (All Reset)</button>
                                    <small class="text-muted d-block mt-1">সব রোগী, ডিসচার্জ বিল, ডাক্তার হিসাব, ল্যাব রিপোর্ট, ওষুধ স্টক, ফার্মেসি বিক্রি, খরচ ও বেতনের ডাটা মুছে যাবে। পাসওয়ার্ড, ব্যবহারকারী, ক্লিনিকের নাম, ল্যাব টেস্টের তালিকা ও কেবিনের তালিকা ঠিক থাকবে।</small>
                                </div>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="stat-card p-3 h-100">
                            <h6 class="fw-bold mb-1">👥 ব্যবহারকারী (স্টাফ লগইন)</h6>
                            <small class="text-muted d-block mb-2">যার নাম এখানে যোগ হবে, সে-ই নিজের ডিপার্টমেন্ট + নাম বেছে লগইন করতে পারবে। নিষ্ক্রিয় করলে সে আর লগইন করতে পারবে না।</small>
                            <div id="user-manage-alert"></div>
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-0 small">
                                    <thead>
                                        <tr>
                                            <th>নাম</th>
                                            <th>ডিপার্টমেন্ট</th>
                                            <th>অবস্থা</th>
                                            <th class="text-end">কাজ</th>
                                        </tr>
                                    </thead>
                                    <tbody id="erp-users-body"></tbody>
                                </table>
                            </div>
                            <div class="mt-3 pt-3 border-top">
                                <div class="row g-2 align-items-end">
                                    <div class="col-5">
                                        <label class="small fw-bold mb-1">নাম *</label>
                                        <input type="text" id="new-user-name" class="form-control form-control-sm fw-bold" placeholder="যেমন: রহিম উদ্দিন">
                                    </div>
                                    <div class="col-4">
                                        <label class="small fw-bold mb-1">ডিপার্টমেন্ট *</label>
                                        <select id="new-user-dept" class="form-select form-select-sm fw-semibold">
                                            <option value="doctor">👨‍⚕️ ডাক্তার</option>
                                            <option value="reception">👤 রিসেপশন</option>
                                            <option value="pharmacy">💊 ফার্মেসি</option>
                                            <option value="lab">🔬 ল্যাব</option>
                                            <option value="pathology">🧪 প্যাথোলজি</option>
                                        </select>
                                    </div>
                                    <div class="col-3">
                                        <label class="small fw-bold mb-1">পাসওয়ার্ড *</label>
                                        <input type="password" id="new-user-password" class="form-control form-control-sm fw-bold text-center" placeholder="কমপক্ষে ৬ অক্ষর" autocomplete="new-password">
                                    </div>
                                </div>
                                <button type="button" class="btn btn-primary btn-sm fw-bold w-100 mt-2" onclick="erpAddUser()">+ ব্যবহারকারী যোগ করুন</button>
                            </div>
                        </div>
                    </div>
                </div>

<!-- v5.3.17: সর্বোচ্চ ছাড় (%) — শুধু অ্যাডমিন -->
                <div class="stat-card p-3 mt-3" id="max-discount-card">
                    <h6 class="fw-bold mb-1">💸 সর্বোচ্চ ছাড় (%)</h6>
                    <small class="text-muted d-block mb-2">ল্যাব ও ফার্মেসিতে %-এ এর বেশি ছাড় দেওয়া যাবে না; ডিসচার্জে টাকায় এর বেশি ছাড় দেওয়া যাবে না। আগে সেভ হওয়া মেমোর ছাড় বদলাবে না।</small>
                    <div id="max-discount-alert"></div>
                    <div class="d-flex gap-2 align-items-end" style="max-width: 320px;">
                        <div class="flex-fill">
                            <label class="small fw-bold mb-1">সর্বোচ্চ ছাড় (%)</label>
                            <input type="number" id="max-discount-input" class="form-control form-control-sm fw-bold" min="0" max="100" step="1" value="10">
                        </div>
                        <button type="button" class="btn btn-primary btn-sm fw-bold" onclick="erpSaveMaxDiscount()">✓ সেভ</button>
                    </div>
                    <div id="max-discharge-discount-alert"></div>
                    <div class="d-flex gap-2 align-items-end mt-2" style="max-width: 320px;">
                        <div class="flex-fill">
                            <label class="small fw-bold mb-1">ডিসচার্জের সর্বোচ্চ ছাড় (৳)</label>
                            <input type="number" id="max-discharge-discount-input" class="form-control form-control-sm fw-bold" min="0" step="1" value="500">
                        </div>
                        <button type="button" class="btn btn-primary btn-sm fw-bold" onclick="erpSaveMaxDischargeDiscount()">✓ সেভ</button>
                    </div>
                </div>

                <!-- v5.3.17: কার্যকলাপের লগ — কে কী করল (শুধু অ্যাডমিন) -->
                <div class="stat-card p-3 mt-3" id="audit-log-card">
                    <h6 class="fw-bold mb-1">📋 কার্যকলাপের লগ</h6>
                    <small class="text-muted d-block mb-2">লগইন, দাম পরিবর্তন, ডিলিট, রিফান্ড, বাকি আদায়, পাসওয়ার্ড ও ব্যবহারকারী পরিবর্তন — সব এখানে লেখা থাকে। মুছতে/বদলাতে পারবেন না; শুধু All Reset-এ মুছে যায়।</small>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead><tr><th>সময়</th><th>নাম</th><th>ডিপার্টমেন্ট</th><th>কাজ</th><th>বিবরণ</th></tr></thead>
                            <tbody id="audit-log-body"></tbody>
                        </table>
                    </div>
                </div>

                <!-- v5.3: ব্যাকআপ ও রিস্টোর (শুধু অ্যাডমিন) -->
                <div class="stat-card p-3 mt-3" id="backup-card">
                    <h6 class="fw-bold mb-1">💾 ব্যাকআপ ও রিস্টোর</h6>
                    <small class="text-muted d-block mb-3">সব তথ্যের ব্যাকআপ নিন। রিস্টোর শুধু JSON ব্যাকআপ ফাইল দিয়ে হয় — Excel/CSV ব্যাকআপ শুধু দেখার ও রাখার জন্য, ওগুলো দিয়ে রিস্টোর হয় না। ব্যাকআপ ফাইলে কোনো পাসওয়ার্ড থাকে না।</small>
                    <div id="backup-alert"></div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="backupExcel()">📥 ব্যাকআপ নিন (Excel)</button>
                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="backupCsv()">📥 ব্যাকআপ নিন (CSV)</button>
                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="backupJson()">📥 ব্যাকআপ নিন (JSON — রিস্টোরের জন্য)</button>
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="document.getElementById('restore-file-input').click()">↩️ রিস্টোর করুন (JSON)</button>
                        <input type="file" id="restore-file-input" accept=".json,application/json" style="display:none;" onchange="onRestoreFilePicked(this)">
                    </div>
                </div>
            </div>

        </div>
    </div>
</div>

<!-- প্রিন্টেবল কেবিন ডিসচার্জ ও ফাইনাল বিল ক্লিয়ারেন্স ভাউচার মডাল -->
<div class="login-modal-backdrop" id="discharge-voucher-modal" onclick="if(event.target===this) closeDischargeVoucherModal()">
    <div class="voucher-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
            <div class="d-flex align-items-center gap-2">
                <span class="soft-badge soft-green">✓ কেবিন রিলিজ ভাউচার</span>
                <button type="button" class="pad-edit-btn" onclick="openClinicBrandModal()">✏️ হাসপাতালের নাম পরিবর্তন</button>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="printDischargeVoucher()" class="btn btn-primary btn-sm px-3 py-1">🖨️ প্রিন্ট ভাউচার</button>
                <button type="button" class="close-circle-btn" onclick="closeDischargeVoucherModal()" aria-label="Close" title="কেটে দিন">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>

        <div class="a4-print-sheet" id="discharge-voucher-sheet">
            <!-- ক্লিনিক হেডার (ডায়নামিক নাম) -->
            <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
                <div>
                    <h4 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="text-muted small dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end">
                    <div class="paid-stamp mb-1">✓ ডিসচার্জ ও বিল পরিশোধিত</div>
                    <div class="small fw-bold" id="dv-voucher-no">ভাউচার নং: DIS-801</div>
                    <div class="small text-muted" id="dv-date-time">তারিখ: 2026-11-19</div>
                </div>
            </div>

            <!-- রোগীর ও কেবিনের তথ্য -->
            <div class="row g-2 bg-light border rounded-3 p-2 mb-3 mx-0 small">
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">রোগীর নাম:</span>
                    <strong class="fs-6 text-dark" id="dv-patient-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">কনসালটেন্ট ডাক্তার:</span>
                    <strong id="dv-doctor-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">রিলিজকৃত কেবিন:</span>
                    <strong class="text-primary" id="dv-cabin-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">ভর্তির তারিখ ও সময়:</span>
                    <strong id="dv-admit-date">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">মোট অবস্থানকাল:</span>
                    <strong id="dv-days-stayed">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">কেবিন বর্তমান অবস্থা:</span>
                    <span class="badge bg-success">খালি ও রিলিজড ✓</span>
                </div>
            </div>

            <!-- খাতওয়ারী পূর্ণাঙ্গ বিলের বিবরণ -->
            <h6 class="fw-bold small text-uppercase text-muted mb-2">খাতওয়ারী বিলের বিবরণ (Bill Breakdown)</h6>
            <div class="table-responsive mb-3">
                <table class="table table-bordered align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width: 45px;">ক্রমিক</th>
                            <th>বিলের খাত</th>
                            <th>বিস্তারিত বিবরণ / পূর্বের বকেয়া মেমো</th>
                            <th style="width: 130px;" class="text-end">পরিমাণ (৳)</th>
                        </tr>
                    </thead>
                    <tbody id="dv-items-body"></tbody>
                </table>
            </div>

            <!-- পূর্বের বকেয়া, অগ্রিম ও এখন পরিশোধিত টাকার পরিষ্কার হিসাব -->
            <div class="row justify-content-end mb-4">
                <div class="col-md-7">
                    <div class="border rounded-3 p-3 bg-light">
                        <div class="d-flex justify-content-between mb-1">
                            <span>সর্বমোট বিল (কেবিন + ওষুধ + ল্যাব):</span>
                            <strong class="num-font"><span id="dv-gross-total">0</span> ৳</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-1 text-success" id="dv-discount-row" style="display:none;">
                            <span>ছাড় বাদ (-):</span>
                            <strong class="num-font">- <span id="dv-discount">0</span> ৳</strong>
                        </div>
                        <div class="d-flex justify-content-between mb-1 text-success">
                            <span>ভর্তির সময় পূর্বের অগ্রিম জমা বাদ (-):</span>
                            <strong class="num-font">- <span id="dv-advance-paid">0</span> ৳</strong>
                        </div>
                        <div class="d-flex justify-content-between py-2 my-1 border-top border-bottom">
                            <span class="fw-bold text-danger">ডিসচার্জের পূর্বে মোট বকেয়া ছিল:</span>
                            <strong class="fs-6 text-danger num-font"><span id="dv-prev-due">0</span> ৳</strong>
                        </div>
                        <div class="d-flex justify-content-between py-1">
                            <span class="fw-bold text-dark">এখন নগদ/পেমেন্ট প্রদান (<span id="dv-pay-method">Cash</span>):</span>
                            <strong class="fs-5 text-success num-font"><span id="dv-paid-now">0</span> ৳</strong>
                        </div>
                        <div class="d-flex justify-content-between pt-2 mt-1 border-top">
                            <span class="fw-bold">বর্তমান অবশিষ্ট বকেয়া (Balance Due):</span>
                            <strong class="text-success" id="dv-balance-after">0 ৳ (সম্পূর্ণ পরিশোধিত)</strong>
                        </div>
                    </div>
                </div>
            </div>

            <!-- স্বাক্ষর অংশ -->
            <div class="d-flex justify-content-between align-items-end pt-4 mt-3 border-top small">
                <div class="text-center">
                    <div class="mb-1">____________________________</div>
                    <strong>রোগী / অভিভাবকের স্বাক্ষর</strong>
                </div>
                <div class="text-center text-muted" style="font-size: 12px;">
                    ধন্যবাদ — আপনার দ্রুত সুস্থতা কামনা করি
                </div>
                <div class="text-center">
                    <div class="mb-1">____________________________</div>
                    <strong>ক্যাশিয়ার / রিসেপশন স্বাক্ষর</strong>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- v5.3.28: ভর্তি রসিদ মডাল — নতুন ভর্তি / ওটি ভর্তির পর রোগীকে দেওয়ার রসিদ (অগ্রিম + অতিরিক্ত চার্জ + মোট পরিশোধ)। এই রসিদে কোনো পেমেন্ট গেট নেই — ভর্তির সময় অগ্রিম দেওয়ার পরেই দেওয়া হয়। -->
<div class="login-modal-backdrop" id="admission-receipt-modal" onclick="if(event.target===this) closeAdmissionReceiptModal()" style="display:none;">
    <div class="voucher-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
            <div class="d-flex align-items-center gap-2">
                <span class="soft-badge soft-green">✓ ভর্তি রসিদ</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="printAdmissionReceipt()" class="btn btn-primary btn-sm px-3 py-1">🖨️ প্রিন্ট রসিদ</button>
                <button type="button" class="close-circle-btn" onclick="closeAdmissionReceiptModal()" aria-label="Close" title="কেটে দিন">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>

        <div class="a4-print-sheet" id="admission-receipt-sheet">
            <!-- ক্লিনিক হেডার (ডায়নামিক নাম) -->
            <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
                <div>
                    <h4 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="text-muted small dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end">
                    <div class="paid-stamp mb-1">✓ ভর্তি রসিদ</div>
                    <div class="small fw-bold" id="ar-receipt-no">রসিদ নং: —</div>
                    <div class="small text-muted" id="ar-date-time">তারিখ: —</div>
                </div>
            </div>

            <!-- রোগীর ও কেবিনের তথ্য -->
            <div class="row g-2 bg-light border rounded-3 p-2 mb-3 mx-0 small">
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">রোগীর নাম:</span>
                    <strong class="fs-6 text-dark" id="ar-patient-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">কনসালটেন্ট ডাক্তার:</span>
                    <strong id="ar-doctor-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">কেবিন:</span>
                    <strong class="text-primary" id="ar-cabin-name">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">ভর্তির তারিখ ও সময়:</span>
                    <strong id="ar-admit-date">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">ভাড়া/দিন:</span>
                    <strong id="ar-rate">-</strong>
                </div>
                <div class="col-6 col-md-4">
                    <span class="text-muted d-block">সিরিয়াল:</span>
                    <strong id="ar-serial">-</strong>
                </div>
            </div>

            <!-- ওটি হলে অপারেশনের তথ্য -->
            <div class="row g-2 bg-light border rounded-3 p-2 mb-3 mx-0 small" id="ar-ot-row" style="display:none;">
                <div class="col-6 col-md-6">
                    <span class="text-muted d-block">🔪 অপারেশনের নাম:</span>
                    <strong id="ar-ot-procedure">-</strong>
                </div>
                <div class="col-6 col-md-6">
                    <span class="text-muted d-block">OT চার্জ / প্যাকেজ:</span>
                    <strong id="ar-ot-fee">-</strong>
                </div>
            </div>

            <!-- পরিশোধের বিবরণ -->
            <h6 class="fw-bold small text-uppercase text-muted mb-2">পরিশোধের বিবরণ</h6>
            <div class="table-responsive mb-3">
                <table class="table table-bordered align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width: 45px;">ক্রমিক</th>
                            <th>খাত</th>
                            <th class="text-end">টাকা</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>১</td>
                            <td><strong>অগ্রিম (Advance)</strong></td>
                            <td class="text-end fw-bold"><span id="ar-advance">0</span> ৳</td>
                        </tr>
                        <tr>
                            <td>২</td>
                            <td><strong id="ar-extra-label">অতিরিক্ত চার্জ</strong></td>
                            <td class="text-end fw-bold"><span id="ar-extra">0</span> ৳</td>
                        </tr>
                        <tr class="table-light">
                            <td></td>
                            <td><strong class="fs-6">মোট পরিশোধ</strong></td>
                            <td class="text-end fw-bold fs-6 text-success"><span id="ar-total">0</span> ৳</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mb-0">ভর্তির সময় উপরের টাকা জমা হয়েছে। বাকি বিল ডিসচার্জের সময় হিসাব করে পরিশোধ করতে হবে।</p>

            <!-- স্বাক্ষর অংশ -->
            <div class="d-flex justify-content-between align-items-end pt-4 mt-3 border-top small">
                <div class="text-center">
                    <div class="mb-1">____________________________</div>
                    <strong>রোগী / অভিভাবকের স্বাক্ষর</strong>
                </div>
                <div class="text-center text-muted" style="font-size: 12px;">
                    ধন্যবাদ — আপনার দ্রুত সুস্থতা কামনা করি
                </div>
                <div class="text-center">
                    <div class="mb-1">____________________________</div>
                    <strong>ক্যাশিয়ার / রিসেপশন স্বাক্ষর</strong>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- প্রিন্টেবল OPD সিরিয়াল ও মানি রিসিট ভাউচার মডাল -->
<div class="login-modal-backdrop" id="opd-voucher-modal" onclick="if(event.target===this) closeOpdVoucherModal()">
    <div class="voucher-modal-card" style="max-width: 640px;">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
            <div class="d-flex align-items-center gap-2">
                <span class="soft-badge soft-blue">🧾 আউটডোর ভিজিট টোকেন ও ভাউচার</span>
                <button type="button" class="pad-edit-btn" onclick="openClinicBrandModal()">✏️ নাম পরিবর্তন</button>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="printOpdVoucher()" class="btn btn-primary btn-sm px-3 py-1">🖨️ প্রিন্ট ভাউচার</button>
                <button type="button" class="close-circle-btn" onclick="closeOpdVoucherModal()" aria-label="Close" title="কেটে দিন">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>

        <div class="a4-print-sheet" id="opd-voucher-sheet">
            <div class="d-flex justify-content-between align-items-start border-bottom pb-2 mb-3">
                <div>
                    <h4 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="text-muted small dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end">
                    <div class="paid-stamp mb-1" id="ov-status-stamp">✓ ভিজিট ফি পরিশোধিত</div>
                    <div class="small fw-bold" id="ov-token-no">টোকেন: OPD-01</div>
                    <div class="small text-muted" id="ov-date">তারিখ: 2026-11-19</div>
                </div>
            </div>
            <div class="row g-2 bg-light border rounded-3 p-2 mb-3 mx-0 small">
                <div class="col-6"><strong>রোগীর নাম:</strong> <span id="ov-name">-</span></div>
                <div class="col-6"><strong>মোবাইল:</strong> <span id="ov-phone">-</span></div>
                <div class="col-6"><strong>বয়স ও লিঙ্গ:</strong> <span id="ov-age">-</span></div>
                <div class="col-6"><strong>ডাক্তার:</strong> <span id="ov-doctor" class="fw-bold">-</span></div>
            </div>
            <table class="table table-bordered align-middle mb-3">
                <thead>
                    <tr><th>বিবরণ</th><th>মাধ্যম</th><th class="text-end">পরিমাণ (৳)</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong>ডাক্তার কনসালটেশন / আউটডোর ভিজিট ফি</strong></td>
                        <td id="ov-method">Cash</td>
                        <td class="text-end fw-bold fs-6 num-font"><span id="ov-amount">0</span> ৳</td>
                    </tr>
                    <tr id="ov-discount-row" style="display:none;">
                        <td><strong class="text-success">ছাড়</strong></td>
                        <td>—</td>
                        <td class="text-end fw-bold fs-6 num-font text-success">- <span id="ov-discount">0</span> ৳</td>
                    </tr>
                    <tr id="ov-net-row" style="display:none;">
                        <td><strong>নেট পরিশোধ</strong></td>
                        <td id="ov-net-method">Cash</td>
                        <td class="text-end fw-bold fs-6 num-font"><span id="ov-net-amount">0</span> ৳</td>
                    </tr>
                </tbody>
            </table>
            <div class="d-flex justify-content-between pt-3 border-top small">
                <span><strong>রোগীর স্বাক্ষর:</strong> __________________</span>
                <span><strong>রিসেপশন স্বাক্ষর:</strong> __________________</span>
            </div>
        </div>
    </div>
</div>

<!-- হাসপাতালের নাম ও প্রিন্ট প্যাড হেডিং পরিবর্তন পপ-আপ মডাল -->
<div class="login-modal-backdrop" id="clinic-brand-modal" onclick="if(event.target===this) closeClinicBrandModal()">
    <div class="login-modal-card" style="max-width: 480px;">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <div>
                <h5 class="fw-bold mb-0">🏥 হাসপাতালের নাম ও প্যাড সেটিংস</h5>
                <small class="text-muted">সব ভাউচার, প্রেসক্রিপশন ও রিপোর্টের হেডিং</small>
            </div>
            <button type="button" class="close-circle-btn" onclick="closeClinicBrandModal()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <form onsubmit="saveClinicBrandFromModal(event)">
            <div class="mb-3">
                <label class="form-label small fw-bold">হাসপাতাল / ক্লিনিকের নাম *</label>
                <input type="text" id="modal-clinic-name" class="form-control fw-bold" placeholder="যেমন: আল-মদিনা জেনারেল হাসপাতাল ও ডায়াগনস্টিক" required>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">ঠিকানা *</label>
                <input type="text" id="modal-clinic-address" class="form-control" placeholder="যেমন: স্টেশন রোড, সদর, ঢাকা" required>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">হটলাইন / মোবাইল নম্বর *</label>
                <input type="text" id="modal-clinic-phone" class="form-control fw-semibold" placeholder="+880 1711-000000" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2">✓ সব প্যাড ও ভাউচারে সেভ করুন</button>
        </form>
    </div>
</div>

<!-- রোল লগইন মডাল -->
<div class="login-modal-backdrop" id="role-login-modal" onclick="if(event.target===this) cancelRoleLogin()">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">🔐 লগইন</h5>
            <button type="button" class="close-circle-btn" onclick="cancelRoleLogin()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <div id="role-login-error"></div>

        <form onsubmit="verifyAndSwitchRole(event)">
            <div class="mb-3">
                <label class="form-label small fw-bold">ডিপার্টমেন্ট নির্বাচন</label>
                <select id="modal-dept-select" class="form-select fw-semibold" onchange="onModalDeptChange(this.value)">
                    <option value="admin">👑 অ্যাডমিন</option>
                    <option value="doctor">👨‍⚕️ ডাক্তার</option>
                    <option value="reception">👤 রিসেপশন</option>
                    <option value="pharmacy">💊 ফার্মেসি</option>
                    <option value="lab">🔬 ল্যাব</option>
                    <option value="pathology">🧪 প্যাথোলজি</option>
                </select>
            </div>

            <div class="mb-3" id="modal-user-select-box">
                <label class="form-label small fw-bold">নাম দিন *</label>
                <select id="modal-user-select" class="form-select fw-semibold"></select>
                <div id="modal-no-users-note" class="alert alert-warning py-2 small mt-2" style="display: none;">এই ডিপার্টমেন্টে এখনো কেউ যোগ হয়নি — অ্যাডমিনকে ব্যবহারকারী যোগ করতে বলুন।</div>
            </div>

            <div class="mb-3" id="modal-admin-id-box" style="display: none;">
                <label class="form-label small fw-bold">অ্যাডমিন আইডি *</label>
                <input type="text" id="modal-admin-id" class="form-control form-control-lg fw-bold text-center" value="admin" autocomplete="username">
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold">পাসওয়ার্ড দিন *</label>
                <div class="input-group">
                    <input type="password" id="modal-role-password" class="form-control form-control-lg fw-bold text-center" placeholder="••••" required>
                    <button type="button" id="modal-role-password-eye" class="btn btn-outline-secondary" onclick="toggleLoginPinVisibility(this)" title="পাসওয়ার্ড দেখুন / লুকান">👁️</button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100 py-2">✓ প্রবেশ করুন</button>
        </form>
    </div>
</div>

<!-- সব ডাটা রিসেট (All Reset) মোডাল — native confirm()/prompt() এর বদলে (v5.2) -->
<div class="login-modal-backdrop" id="all-reset-modal" onclick="if(event.target===this) cancelAllReset()">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">🗑️ সব ডাটা রিসেট</h5>
            <button type="button" class="close-circle-btn" onclick="cancelAllReset()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <div id="all-reset-error"></div>

        <div class="alert alert-warning py-2 small">⚠️ সব ডাটা রিসেট হবে — রোগী, ডিসচার্জ বিল, ডাক্তার হিসাব, ল্যাব রিপোর্ট, ওষুধ স্টক, ফার্মেসি বিক্রি, খরচ ও বেতনসহ সবকিছু মুছে যাবে, আর সব কেবিন খালি করা হবে।</div>
        <p class="small text-muted mb-3">পাসওয়ার্ড, ক্লিনিকের নাম, ল্যাব টেস্টের তালিকা ও কেবিনের তালিকা (নাম/রেট) ঠিক থাকবে — শুধু ভর্তি রোগী থাকবে না।</p>

        <form onsubmit="confirmAllReset(event)">
            <div class="mb-3">
                <label class="form-label small fw-bold">অ্যাডমিন পাসওয়ার্ড দিন *</label>
                <input type="password" id="all-reset-pin" class="form-control form-control-lg fw-bold text-center" placeholder="••••" required>
            </div>

            <div class="d-flex gap-2">
                <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelAllReset()">বাতিল</button>
                <button type="submit" class="btn btn-danger flex-fill py-2">হ্যাঁ, সব মুছে ফেলুন</button>
            </div>
        </form>
    </div>
</div>

<!-- v5.3.25: ডাক্তার মোছার নিশ্চিতকরণ মোডাল (ইন-পেজ — native confirm নয়) -->
<div class="login-modal-backdrop" id="doc-delete-modal" onclick="if(event.target===this) cancelDeleteDoctor()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0" id="doc-delete-title">🗑️ ডাক্তার মুছুন</h5>
            <button type="button" class="close-circle-btn" onclick="cancelDeleteDoctor()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="doc-delete-msg"></div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelDeleteDoctor()">বাতিল</button>
            <button type="button" class="btn btn-danger flex-fill py-2" id="doc-delete-confirm-btn" onclick="confirmDeleteDoctor()">হ্যাঁ, মুছে ফেলুন</button>
        </div>
    </div>
</div>

<!-- v5.3.26: ডিসচার্জ বিলের ছাড় ঠিক করার মোডাল (শুধু অ্যাডমিন — ইন-পেজ, native confirm নয়) -->
<div class="login-modal-backdrop" id="dis-bill-edit-modal" onclick="if(event.target===this) cancelEditDischargeBill()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">✏️ বিলের ছাড় ঠিক করুন</h5>
            <button type="button" class="close-circle-btn" onclick="cancelEditDischargeBill()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="dis-bill-edit-summary" class="small mb-2"></div>
        <div id="dis-bill-edit-current" class="small mb-2"></div>
        <div class="mb-2">
            <label class="small fw-bold">নতুন ছাড় (৳)</label>
            <input type="number" id="dis-bill-edit-discount" class="form-control fw-bold" min="0" step="1" oninput="updateDischargeBillEditLive()">
            <small class="text-muted">ছাড় ০ থেকে মোট বিলের মধ্যে হতে হবে। অ্যাডমিনের জন্য ছাড়ের সীমা প্রযোজ্য নয়।</small>
        </div>
        <div id="dis-bill-edit-live" class="mb-2"></div>
        <div id="dis-bill-edit-error"></div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelEditDischargeBill()">বাতিল</button>
            <button type="button" class="btn btn-primary flex-fill py-2" onclick="saveEditDischargeBill()">সেভ করুন</button>
        </div>
    </div>
</div>

<!-- v5.3.26: ডিসচার্জ বিল মোছার নিশ্চিতকরণ মোডাল (শুধু অ্যাডমিন — ইন-পেজ, native confirm নয়) -->
<div class="login-modal-backdrop" id="dis-bill-delete-modal" onclick="if(event.target===this) cancelDeleteDischargeBill()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0" id="dis-bill-delete-title">🗑️ ডিসচার্জ বিল মুছুন</h5>
            <button type="button" class="close-circle-btn" onclick="cancelDeleteDischargeBill()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div id="dis-bill-delete-msg"></div>
        <div class="alert alert-info py-2 small">শুধু এই বিলের রেকর্ড মুছে যাবে — রোগী ডিসচার্জ অবস্থাতেই থাকবে, বেড খালিই থাকবে। ফার্মেসি/ল্যাবের পরিশোধ করা বকেয়া আবার বকেয়া হবে না।</div>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelDeleteDischargeBill()">বাতিল</button>
            <button type="button" class="btn btn-danger flex-fill py-2" id="dis-bill-delete-confirm-btn" onclick="confirmDeleteDischargeBill()">হ্যাঁ, মুছে ফেলুন</button>
        </div>
    </div>
</div>

<!-- v5.3.2: পেমেন্ট মাধ্যম/টাকা/তারিখ ঠিক করার মোডাল (শুধু অ্যাডমিন) -->
<div class="login-modal-backdrop" id="erp-edit-pay-modal" onclick="if(event.target===this) cancelEditPayment()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">✏️ পেমেন্ট ঠিক করুন</h5>
            <button type="button" class="close-circle-btn" onclick="cancelEditPayment()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <div id="erp-edit-pay-desc" class="small text-muted mb-3"></div>
        <div id="erp-edit-pay-error"></div>

        <form onsubmit="saveEditPayment(event)">
            <div class="mb-3">
                <label class="form-label small fw-bold">পেমেন্ট মাধ্যম *</label>
                <select id="erp-edit-pay-method" class="form-select fw-semibold">
                    <option value="Cash">💵 Cash (নগদ)</option>
                    <option value="bKash">📱 bKash</option>
                    <option value="Nagad">📲 Nagad</option>
                    <option value="Card">💳 Card</option>
                    <option value="Phone Booking (Pay at Counter)">📞 ফোন বুকিং (পরে দিবে)</option>
                    <option value="Cabin Due (ডিসচার্জের সময় দিবে)">🛏️ কেবিন বকেয়া</option>
                </select>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold">পরিমাণ (৳) *</label>
                    <input type="number" id="erp-edit-pay-amount" class="form-control fw-bold" min="0" required>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold">তারিখ *</label>
                    <input type="date" id="erp-edit-pay-date" class="form-control fw-semibold" required>
                </div>
            </div>

            <div class="d-flex gap-2">
                <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelEditPayment()">বাতিল</button>
                <button type="submit" class="btn btn-primary flex-fill py-2">✓ সংরক্ষণ করুন</button>
            </div>
        </form>
    </div>
</div>

<!-- v5.3.4: ল্যাব টেস্ট টাকা রিটার্ন / রিফান্ড মোডাল -->
<div class="login-modal-backdrop" id="erp-lab-refund-modal" onclick="if(event.target===this) closeLabRefundModal()" style="display:none;">
    <div class="login-modal-card" style="max-width: 480px;">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0 text-danger">💸 ল্যাব টেস্ট টাকা রিটার্ন (রিফান্ড)</h5>
            <button type="button" class="close-circle-btn" onclick="closeLabRefundModal()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <div id="lab-refund-summary" class="p-2 rounded-3 bg-light border small mb-3"></div>
        <div id="lab-refund-error"></div>

        <form onsubmit="confirmLabRefund(event)">
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label class="form-label small fw-bold mb-0">যে টেস্টগুলো রিটার্ন করবেন</label>
                    <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" onclick="toggleAllLabRefundTests()">সব সিলেক্ট / আনসিলেক্ট</button>
                </div>
                <div id="lab-refund-tests-list" class="border rounded-3 p-2 bg-white" style="max-height: 150px; overflow-y: auto;"></div>
            </div>

            <div class="row g-2 mb-3">
                <div class="col-6">
                    <label class="form-label small fw-bold mb-1">রিটার্ন টাকা (৳) *</label>
                    <input type="number" id="lab-refund-amount" class="form-control fw-bold text-danger" min="1" step="any" required>
                </div>
                <div class="col-6">
                    <label class="form-label small fw-bold mb-1">রিটার্ন মাধ্যম *</label>
                    <select id="lab-refund-method" class="form-select fw-semibold">
                        <option value="Cash">💵 Cash (নগদ)</option>
                        <option value="bKash">📱 bKash</option>
                        <option value="Nagad">📲 Nagad</option>
                        <option value="Card">💳 Card</option>
                    </select>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label small fw-bold mb-1">রিটার্নের কারণ (ঐচ্ছিক)</label>
                <input type="text" id="lab-refund-reason" class="form-control form-control-sm" placeholder="যেমন: রোগী টেস্ট বাতিল করেছেন / পরে করবেন না">
            </div>

            <div class="d-flex gap-2">
                <button type="button" class="btn btn-secondary flex-fill py-2" onclick="closeLabRefundModal()">বাতিল</button>
                <button type="submit" class="btn btn-danger flex-fill py-2">💸 টাকা রিটার্ন নিশ্চিত করুন</button>
            </div>
        </form>
    </div>
</div>

<!-- v5.3.8: ল্যাব বাকি পরিশোধ মডাল — v5.3.22: ছবির মতো সাজানো (হেডার ব্যাজ, লাল ব্যানার, টেস্ট টেবিল, এখন দিচ্ছি + পুরো বাকি, লাইভ বাকি) -->
<div class="login-modal-backdrop" id="erp-lab-pay-modal" onclick="if(event.target===this) closeLabPayDueModal()" style="display:none;">
    <div class="login-modal-card lab-collect-card" style="max-width: 480px;">
        <div class="d-flex justify-content-between align-items-start lab-collect-head pb-2 mb-2">
            <div>
                <h5 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h5>
                <div class="mb-1"><span class="lab-pay-badge" id="lab-pay-badge">জমা ০ ৳ • বাকি ০ ৳</span></div>
                <div class="small text-muted" id="lab-pay-patient-line">Patient: — • — • —</div>
            </div>
            <button type="button" class="close-circle-btn" onclick="closeLabPayDueModal()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>

        <div class="lab-pay-banner mb-3" id="lab-pay-banner">—</div>

        <div class="table-responsive mb-2">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead class="table-light"><tr><th style="width:36px;">#</th><th>TEST NAME</th><th style="width:110px;" class="text-end">FEE (৳)</th></tr></thead>
                <tbody id="lab-pay-tests-body"></tbody>
            </table>
        </div>

        <div class="mb-3">
            <div class="d-flex justify-content-between py-1" id="lab-pay-gross-row" style="display:none;">
                <span class="small">মোট:</span><strong><span id="lab-pay-gross">0</span> ৳</strong>
            </div>
            <div class="d-flex justify-content-between py-1 text-success" id="lab-pay-disc-row" style="display:none;">
                <span class="small">ছাড়:</span><strong>- <span id="lab-pay-disc">0</span></strong>
            </div>
            <div class="d-flex justify-content-between py-1">
                <span class="small fw-bold">Net Payable:</span><strong class="fs-5"><span id="lab-pay-net">0</span> ৳</strong>
            </div>
            <div class="d-flex justify-content-between py-1 text-success">
                <span class="small fw-bold">জমা:</span><strong><span id="lab-pay-paid">0</span> ৳</strong>
            </div>
        </div>

        <form onsubmit="confirmLabPayDue(event)">
            <div class="mb-2">
                <label class="form-label small fw-bold mb-1">এখন দিচ্ছি (৳)</label>
                <div class="d-flex gap-2">
                    <input type="number" id="lab-pay-amount" class="form-control fw-bold lab-pay-amount" min="0" step="any" value="0" oninput="updateLabPayRemaining()">
                    <button type="button" class="btn btn-outline-secondary fw-bold lab-pay-fulldue-btn" onclick="labPayFillFullDue()">পুরো বাকি</button>
                </div>
            </div>

            <div class="d-flex justify-content-between align-items-center lab-remaining-box px-3 py-2 mb-2 rounded-3">
                <span class="small fw-bold">বাকি:</span>
                <strong class="fs-5" id="lab-pay-remaining">0</strong>
            </div>
            <div id="lab-pay-overwarn"></div>
            <div id="lab-pay-error"></div>

            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="small fw-bold">মাধ্যম:</span>
                <select id="lab-pay-method" class="form-select fw-semibold" style="max-width: 200px;">
                    <option value="Cash">💵 Cash (নগদ)</option>
                    <option value="bKash">📱 bKash</option>
                    <option value="Nagad">📲 Nagad</option>
                    <option value="Card">💳 Card</option>
                </select>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary flex-fill py-2">বাকি পরিশোধ</button>
                <button type="button" class="btn btn-outline-secondary flex-fill py-2" onclick="labPayResetField()">আবার শুরু</button>
            </div>
        </form>
    </div>
</div>

<!-- v5.3.9: ল্যাব পেমেন্ট-ক্লিয়ার রসিদ মডাল -->
<div class="login-modal-backdrop" id="erp-lab-receipt-modal" onclick="if(event.target===this) closeLabReceiptModal()" style="display:none;">
    <div class="voucher-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
            <div class="d-flex align-items-center gap-2">
                <span class="soft-badge soft-green" id="lab-receipt-badge">✓ পেমেন্ট ক্লিয়ার হয়েছে</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="printLabReceipt()" class="btn btn-primary btn-sm px-3 py-1">🖨️ প্রিন্ট রসিদ</button>
                <button type="button" class="close-circle-btn" onclick="closeLabReceiptModal()" aria-label="Close" title="কেটে দিন">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>

        <div class="a4-print-sheet" id="lab-receipt-sheet">
            <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
                <div>
                    <h4 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="text-muted small dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end">
                    <div class="paid-stamp mb-1" id="lab-receipt-stamp">✓ পেমেন্ট ক্লিয়ার হয়েছে</div>
                    <div class="small fw-bold" id="lab-receipt-no">রসিদ নং: LAB-000</div>
                </div>
            </div>
            <div class="row g-2 mb-3 small">
                <div class="col-6"><strong>রোগী:</strong> <span id="lab-receipt-patient">—</span></div>
                <div class="col-6"><strong>তারিখ:</strong> <span id="lab-receipt-date">—</span></div>
                <div class="col-6"><strong>রেফার্ড ডাক্তার:</strong> <span id="lab-receipt-doctor">—</span></div>
                <div class="col-6"><strong>মেমো নং:</strong> <span id="lab-receipt-memo">—</span></div>
                <div class="col-6"><strong>বয়স:</strong> <span id="lab-receipt-age">—</span></div>
                <div class="col-6"><strong>মোবাইল:</strong> <span id="lab-receipt-phone">—</span></div>
                <div class="col-12" id="lab-receipt-address-row" style="display:none;"><strong>ঠিকানা:</strong> <span id="lab-receipt-address">—</span></div>
            </div>
            <table class="table table-bordered table-sm" style="font-size:13px;">
                <thead class="table-light"><tr><th>#</th><th>টেস্টের নাম</th><th class="text-end">ফি (৳)</th></tr></thead>
                <tbody id="lab-receipt-items-body"></tbody>
                <tfoot class="table-light fw-bold">
                    <tr><td colspan="2" class="text-end">মোট:</td><td class="text-end"><span id="lab-receipt-subtotal">0</span> ৳</td></tr>
                    <tr id="lab-receipt-discount-row" style="display:none;"><td colspan="2" class="text-end text-success">ছাড় (-):</td><td class="text-end text-success">- <span id="lab-receipt-discount">0</span> ৳ <span id="lab-receipt-discount-pct"></span></td></tr>
                    <tr><td colspan="2" class="text-end">নেট বিল:</td><td class="text-end text-danger"><span id="lab-receipt-total">0</span> ৳</td></tr>
                    <tr><td colspan="2" class="text-end text-success">অগ্রিম জমা:</td><td class="text-end text-success"><span id="lab-receipt-advance">0</span> ৳</td></tr>
                    <tr id="lab-receipt-prevpaid-row" style="display:none;"><td colspan="2" class="text-end">আগের জমা:</td><td class="text-end"><span id="lab-receipt-prevpaid">0</span> ৳</td></tr>
                    <tr><td colspan="2" class="text-end text-success">শেষ পেমেন্ট:</td><td class="text-end text-success"><span id="lab-receipt-lastpay">—</span></td></tr>
                    <tr><td colspan="2" class="text-end">মোট পরিশোধ:</td><td class="text-end"><span id="lab-receipt-paid">0</span> ৳</td></tr>
                    <tr><td colspan="2" class="text-end text-danger">বাকি:</td><td class="text-end text-danger"><span id="lab-receipt-due">0</span> ৳</td></tr>
                </tfoot>
            </table>
            <div class="small text-muted mb-2">⚠️ এই রসিদে টেস্টের রেজাল্ট/রেফারেন্স দেখানো হয় না — শুধু টেস্টের নাম ও ফি।</div>
            <div class="d-flex justify-content-between align-items-center pt-2 border-top small">
                <span><strong>রিসেপশনিস্ট:</strong> ______________________</span>
                <span class="text-muted">ধন্যবাদ!</span>
            </div>
        </div>
    </div>
</div>

<!-- v5.3.28: প্যাথোলজি (LIS) রিপোর্ট মডাল — বিলিং মেমো থেকে আলাদা রিপোর্ট ভিউ।
     সংশোধিত নিয়ম (2026-12-07 15:03): প্যাথোলজি শুধু রিপোর্ট তৈরি/সেভ করে —
     এই ভিউতে কোনো প্রিন্ট বাটন নেই। প্রিন্ট শুধু রিসেপশন থেকে (শিটের বাটন),
     রিপোর্ট সম্পূর্ণ + পুরো পেমেন্ট হলে। -->
<div class="login-modal-backdrop" id="erp-lis-report-modal" onclick="if(event.target===this) closeLisReportModal()" style="display:none;">
    <div class="voucher-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-3 no-print-zone">
            <div class="d-flex align-items-center gap-2">
                <span class="soft-badge soft-blue" id="lis-report-badge">🔬 প্যাথোলজি রিপোর্ট</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" id="btn-lis-edit-results" onclick="toggleLisResultEdit()" class="btn btn-outline-secondary btn-sm px-3 py-1">✏️ রেজাল্ট লিখুন</button>
                <button type="button" id="btn-lis-save-results" onclick="saveLisResults()" class="btn btn-primary btn-sm px-3 py-1" style="display:none;">💾 রেজাল্ট সেভ করুন</button>
                <button type="button" class="close-circle-btn" onclick="closeLisReportModal()" aria-label="Close" title="কেটে দিন">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
            </div>
        </div>
        <div id="lis-edit-msg" class="alert py-2 px-3 small mb-3 no-print-zone" style="display:none;"></div>

        <div class="a4-print-sheet" id="lis-report-sheet">
            <div class="d-flex justify-content-between align-items-start border-bottom pb-3 mb-3">
                <div>
                    <h4 class="fw-bold mb-1">🏥 <span class="dyn-clinic-name">স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি</span></h4>
                    <div class="text-muted small dyn-clinic-sub">মেইন রোড, ঢাকা, বাংলাদেশ | হটলাইন: +880 1711-000000</div>
                </div>
                <div class="text-end">
                    <div class="small fw-bold" id="lis-report-no">রিপোর্ট নং: LAB-000</div>
                    <div class="small text-muted" id="lis-report-date">—</div>
                </div>
            </div>
            <div class="row bg-light border rounded p-2 mb-3 mx-0 lab-std-patient" style="font-size: 13.5px;">
                <div class="col-md-4"><strong>রোগী:</strong> <span id="lis-report-patient" class="fw-bold">—</span><div class="small text-muted" id="lis-report-patient-meta"></div></div>
                <div class="col-md-5"><strong>রেফার্ড ডাক্তার:</strong> <span id="lis-report-doctor">—</span><div class="small text-muted">মেমো: <span id="lis-report-memo">—</span> • <span id="lis-report-memo-date">—</span></div></div>
                <div class="col-md-3 text-md-end"><span id="lis-report-pay" class="badge bg-success">—</span></div>
            </div>
            <div id="lis-report-body"></div>
            <div class="d-flex justify-content-between align-items-center pt-2 border-top small mt-3">
                <span><strong>ল্যাব টেকনোলজিস্ট:</strong> ______________________</span>
                <span class="text-muted">ধন্যবাদ!</span>
            </div>
        </div>
    </div>
</div>

<!-- মোবাইল বটম বার -->
<div class="mobile-nav">
    <a onclick="showTab('dashboard', 'nav-dashboard')" id="mnav-dashboard" class="active" data-roles="admin">📊<br>হোম</a>
    <a onclick="showTab('patient', 'nav-patient')" id="mnav-patient" data-roles="admin,reception">👤<br>সিরিয়াল</a>
    <a onclick="openIpdSubMode('admit')" id="mnav-beds" data-roles="admin,reception">🛏️<br>কেবিন</a>
    <a onclick="showTab('pharmacy', 'nav-pharmacy')" id="mnav-pharmacy" data-roles="admin,pharmacy">💊<br>ফার্মেসি</a>
    <a onclick="showTab('reports', 'nav-reports')" id="mnav-reports" data-roles="admin">📈<br>হিসাব</a>
</div>

<!-- v5.3: ক্যামেরা বারকোড স্ক্যানার মোডাল -->
<div class="login-modal-backdrop" id="barcode-scan-modal" onclick="if(event.target===this) closeBarcodeScanner()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="fw-bold mb-0">📷 বারকোড স্ক্যান</h6>
            <button type="button" class="close-circle-btn" onclick="closeBarcodeScanner()">×</button>
        </div>
        <div id="barcode-reader" style="width:100%;"></div>
        <div id="barcode-scan-msg" class="small mt-2 text-muted">ক্যামেরা চালু হচ্ছে… বারকোডটি ক্যামেরার সামনে ধরুন।</div>
        <button type="button" class="btn btn-outline-secondary btn-sm w-100 mt-2" onclick="closeBarcodeScanner()">✕ বন্ধ করুন</button>
    </div>
</div>

<!-- v5.3: রিস্টোর নিশ্চিতকরণ মোডাল -->
<div class="login-modal-backdrop" id="restore-modal" onclick="if(event.target===this) cancelRestore()" style="display:none;">
    <div class="login-modal-card">
        <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-3">
            <h5 class="fw-bold mb-0">↩️ ব্যাকআপ রিস্টোর</h5>
            <button type="button" class="close-circle-btn" onclick="cancelRestore()" aria-label="Close" title="কেটে দিন">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M18 6L6 18M6 6l12 12"/></svg>
            </button>
        </div>
        <div class="alert alert-warning py-2 small">⚠️ বর্তমান সব ডাটা মুছে ব্যাকআপের ডাটা বসবে। পাসওয়ার্ড বদলাবে না — বর্তমান ডাক্তারদের পাসওয়ার্ড যেমন আছে তেমনই থাকবে। এই কাজটি ফেরানো যাবে না।</div>
        <div id="restore-file-info" class="small mb-2"></div>
        <div id="restore-error"></div>
        <form onsubmit="confirmRestore(event)">
            <div class="mb-3">
                <label class="form-label small fw-bold">অ্যাডমিন পাসওয়ার্ড দিন *</label>
                <input type="password" id="restore-pin" class="form-control form-control-lg fw-bold text-center" placeholder="••••" required>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-secondary flex-fill py-2" onclick="cancelRestore()">বাতিল</button>
                <button type="submit" class="btn btn-danger flex-fill py-2">হ্যাঁ, রিস্টোর করুন</button>
            </div>
        </form>
    </div>
</div>

<!-- v5.3: প্রিন্ট শিট (শুধু প্রিন্টের সময় দেখাবে) -->
<div id="stock-print-sheet"><div id="stock-print-content"></div></div>
<div id="order-print-sheet"><div id="order-print-content"></div></div>
<div id="salary-print-sheet"><div id="salary-print-content"></div></div>

<script>
// ---- v5.3.2: তারিখের হেল্পার (সব জায়গায় তারিখ) ----
// erpTodayStr: স্থানীয় (ঢাকা) তারিখ YYYY-MM-DD — toISOString() UTC, তাই ঢাকায় আগের দিন দেখাতে পারে।
function erpTodayStr() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function erpYesterdayStr() {
    var d = new Date(Date.now() - 86400000);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
// erpShowDate: ISO তারিখ DD-MM-YYYY আকারে দেখায়; সময় থাকলে (YYYY-MM-DD HH:MM) সেটাও রাখে; খালি হলে '—'
function erpShowDate(v) {
    if (!v) return '—';
    var s = String(v).trim();
    if (!s) return '—';
    var datePart = s.split(' ')[0];
    var p = datePart.split('-');
    if (p.length === 3 && /^\d{4}$/.test(p[0])) {
        var rest = s.slice(datePart.length);
        return p[2] + '-' + p[1] + '-' + p[0] + rest;
    }
    return s;
}
function erpBnDigits(s) { return String(s).replace(/[0-9]/g, function (d) { return '০১২৩৪৫৬৭৮৯'[Number(d)]; }); }
function erpMonthBn(ym) {
    if (!ym) return '—';
    var p = String(ym).split('-');
    var names = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];
    var m = Number(p[1]);
    if (!p[0] || !m || m < 1 || m > 12) return ym;
    return names[m - 1] + ' ' + erpBnDigits(p[0]);
}
// খালি date/month ইনপুটে আজকের তারিখ/মাস বসানো (হার্ডকোড করা তারিখ আর নেই)
function erpSetTodayDefaults() {
    document.querySelectorAll('input[type="date"][data-today]').forEach(function (el) {
        if (!el.value) el.value = erpTodayStr();
    });
    document.querySelectorAll('input[type="month"][data-salary-month]').forEach(function (el) {
        if (!el.value) el.value = erpTodayStr().slice(0, 7);
    });
}
document.addEventListener('DOMContentLoaded', erpSetTodayDefaults);
let currentLang = 'bn';
// v5.3.17: লগইনের আগে কোনো রোল নয় — অ্যাপ অ্যাডমিন হিসেবে শুরু হয় না (C1)।
let currentUserRole = null;
// v5.3.17: সেটিংস (সর্বোচ্চ ছাড় %) ও অডিট লগ — সার্ভারে সিঙ্ক হয়, ব্যাকআপে থাকে,
// All Reset-এ মোছা হয় না।
let erpSettings = JSON.parse(localStorage.getItem('erp_v15_settings')) || { maxDiscountPercent: 10 };
let erpAuditLog = JSON.parse(localStorage.getItem('erp_v15_audit_log')) || [];
// v5.3.17: ব্যবহারকারী (নাম + ডিপার্টমেন্ট + সক্রিয়/নিষ্ক্রিয় — হ্যাশ কখনো নয়)।
let erpUsers = JSON.parse(localStorage.getItem('erp_v16_users')) || [];
let currentUserName = '';
let currentUserDepartment = '';
// v5.3.17: ৩০ মিনিট অলস থাকলে অটো লগআউট (ডিফল্ট)।
var erpIdleTimeoutMs = 30 * 60 * 1000;
var erpIdleTimer = null;
var erpLoginUsers = []; // লগইন স্ক্রিনের নামের তালিকা (সার্ভার থেকে, হ্যাশ ছাড়া)
let selectedFloorFilter = 'ALL';
let selectedDocDate = erpTodayStr();
let dashboardPeriod = 'daily';
let customDateFrom = erpTodayStr();
let customDateTo = erpTodayStr();
let customDaysCount = 1;
let reportIncomeFilter = 'ALL';
let currentSelectedCabinId = 102;
let currentIpdSubMode = 'admit';
let currentPosSaleMode = 'normal';
let currentLabSaleMode = 'normal';
let selectedLabTestIds = []; // v5.3: এক মেমোতে একাধিক টেস্ট (আগে একটি ছিল)

let clinicBrand = JSON.parse(localStorage.getItem('erp_v16_clinic_brand')) || {
    name: 'স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি',
    address: 'মেইন রোড, ঢাকা, বাংলাদেশ',
    phone: '+880 1711-000000'
};

function applyClinicBrandUI() {
    const subText = `${clinicBrand.address} | হটলাইন: ${clinicBrand.phone}`;
    document.querySelectorAll('.dyn-clinic-name').forEach(el => {
        el.innerText = clinicBrand.name;
    });
    document.querySelectorAll('.dyn-clinic-sub').forEach(el => {
        el.innerText = subText;
    });
    const sideTitle = document.getElementById('sidebar-clinic-title');
    if (sideTitle) {
        sideTitle.innerText = clinicBrand.name.split(',')[0].trim() || clinicBrand.name;
    }
    document.title = `${clinicBrand.name} — ERP`;

    const inName = document.getElementById('inline-clinic-name');
    const inAddr = document.getElementById('inline-clinic-address');
    const inPhone = document.getElementById('inline-clinic-phone');
    if (inName && document.activeElement !== inName) inName.value = clinicBrand.name;
    if (inAddr && document.activeElement !== inAddr) inAddr.value = clinicBrand.address;
    if (inPhone && document.activeElement !== inPhone) inPhone.value = clinicBrand.phone;
}

function openClinicBrandModal() {
    document.getElementById('modal-clinic-name').value = clinicBrand.name;
    document.getElementById('modal-clinic-address').value = clinicBrand.address;
    document.getElementById('modal-clinic-phone').value = clinicBrand.phone;
    document.getElementById('clinic-brand-modal').style.display = 'flex';
    setTimeout(() => document.getElementById('modal-clinic-name')?.focus(), 80);
}

function closeClinicBrandModal() {
    document.getElementById('clinic-brand-modal').style.display = 'none';
}

function saveClinicBrandFromModal(e) {
    e.preventDefault();
    clinicBrand = {
        name: document.getElementById('modal-clinic-name').value.trim() || 'স্মার্ট ক্লিনিক',
        address: document.getElementById('modal-clinic-address').value.trim() || 'ঢাকা, বাংলাদেশ',
        phone: document.getElementById('modal-clinic-phone').value.trim() || '+880 1711-000000'
    };
    localStorage.setItem('erp_v16_clinic_brand', JSON.stringify(clinicBrand));
    applyClinicBrandUI();
    closeClinicBrandModal();
}

function saveClinicBrandInline(e) {
    e.preventDefault();
    clinicBrand = {
        name: document.getElementById('inline-clinic-name').value.trim() || 'স্মার্ট ক্লিনিক',
        address: document.getElementById('inline-clinic-address').value.trim() || 'ঢাকা, বাংলাদেশ',
        phone: document.getElementById('inline-clinic-phone').value.trim() || '+880 1711-000000'
    };
    localStorage.setItem('erp_v16_clinic_brand', JSON.stringify(clinicBrand));
    applyClinicBrandUI();
    const al = document.getElementById('brand-inline-alert');
    if (al) {
        al.innerHTML = `<div class="alert alert-success py-1 small">✓ হাসপাতালের নাম ও ঠিকানা সব প্রিন্ট প্যাডে আপডেট হয়েছে।</div>`;
        setTimeout(() => { al.innerHTML = ''; }, 3000);
    }
}
const ALL_FLOORS = ['1st Floor', '2nd Floor', '3rd Floor', '4th Floor', '5th Floor'];
const FLOOR_BN = {
    '1st Floor': '১ম তলা',
    '2nd Floor': '২য় তলা',
    '3rd Floor': '৩য় তলা',
    '4th Floor': '৪র্থ তলা',
    '5th Floor': '৫ম তলা'
};

function sortWithSearchTop(list, query, getTextFn) {
    const q = (query || '').trim().toLowerCase();
    if (!q) return list.slice();
    return list.slice().sort((a, b) => {
        const ta = getTextFn(a).toLowerCase();
        const tb = getTextFn(b).toLowerCase();
        const aStarts = ta.startsWith(q);
        const bStarts = tb.startsWith(q);
        if (aStarts && !bStarts) return -1;
        if (!aStarts && bStarts) return 1;
        const aInc = ta.includes(q);
        const bInc = tb.includes(q);
        if (aInc && !bInc) return -1;
        if (!aInc && bInc) return 1;
        return 0;
    });
}

function setLabSaleMode(mode) {
    currentLabSaleMode = mode;
    const btnNorm = document.getElementById('btn-lab-mode-normal');
    const btnAdm = document.getElementById('btn-lab-mode-admitted');
    const admBox = document.getElementById('lab-admitted-patient-box');
    const patInput = document.getElementById('lab-patient');
    const methodSel = document.getElementById('lab-method');
    // v5.3.27 (1): সেভ বাটন এখন শিটের হেডারে (#btn-lab-sheet-save)।
    const btnSave = document.getElementById('btn-lab-sheet-save');
    const printBtnCol = document.getElementById('lab-print-btn-col');

    if (mode === 'admitted') {
        btnNorm.className = 'btn btn-sm btn-outline-secondary w-100 py-2';
        btnAdm.className = 'btn btn-sm btn-primary w-100 py-2';
        admBox.style.display = 'block';
        methodSel.value = 'Cabin Due (ডিসচার্জের সময় দিবে)';
        if (btnSave) btnSave.innerText = '✓ কেবিন বিলে যোগ করুন';
        if (printBtnCol) printBtnCol.style.display = 'none';
        populateAdmittedPatientsInLab();
        onSelectAdmittedPatientForLab();
    } else {
        btnNorm.className = 'btn btn-sm btn-primary w-100 py-2';
        btnAdm.className = 'btn btn-sm btn-outline-secondary w-100 py-2';
        admBox.style.display = 'none';
        patInput.value = '';
        patInput.readOnly = false;
        const labPhoneEl = document.getElementById('lab-phone');
        if (labPhoneEl) labPhoneEl.value = '';
        const labAgeEl = document.getElementById('lab-age-gender');
        if (labAgeEl) labAgeEl.value = '';
        methodSel.value = 'Cash';
        if (btnSave) btnSave.innerText = '💾 সেভ';
        if (printBtnCol) printBtnCol.style.display = '';
    }
}

function populateAdmittedPatientsInLab() {
    const sel = document.getElementById('lab-admitted-bed-select');
    if (!sel) return;
    const bookedBeds = beds.filter(b => b.status === 'Booked');
    if (bookedBeds.length === 0) {
        sel.innerHTML = `<option value="">-- কোনো ভর্তি রোগী নেই --</option>`;
        return;
    }
    const prevVal = sel.value;
    sel.innerHTML = bookedBeds.map(b =>
        `<option value="${b.id}">${b.patient} — ${b.name} (বকেয়া: ${labDueForBed(b.id)} ৳)</option>`
    ).join('');
    if (prevVal && bookedBeds.some(b => String(b.id) === String(prevVal))) {
        sel.value = prevVal;
    }
}

function onSelectAdmittedPatientForLab() {
    if (currentLabSaleMode !== 'admitted') return;
    const sel = document.getElementById('lab-admitted-bed-select');
    const patInput = document.getElementById('lab-patient');
    const docSel = document.getElementById('lab-ref-doc');
    const logDiv = document.getElementById('lab-admitted-prev-log');
    if (!sel || !patInput) return;
    const bedId = Number(sel.value);
    const b = beds.find(x => x.id === bedId);
    if (b) {
        patInput.value = `${b.patient} [${b.name}]`;
        patInput.readOnly = true;
        if (b.doctor && docSel) docSel.value = b.doctor;
        // v5.3.12: ভর্তি রোগীর ফোন/বয়স-লিঙ্গ রেকর্ড থেকে বসানো হয় (v5.3.24: ব্লাড গ্রুপ আর ল্যাব ফর্মে নেই)।
        const rec = (typeof patients !== 'undefined' && patients) ? patients.find(function (p) { return p.name === b.patient; }) : null;
        const phoneEl = document.getElementById('lab-phone');
        if (phoneEl) phoneEl.value = (rec && rec.phone) || '';
        const agEl = document.getElementById('lab-age-gender');
        if (agEl) agEl.value = rec ? [rec.age ? rec.age + ' yrs' : '', rec.gender || ''].filter(Boolean).join(' / ') : '';
        const dueLabs = labReports.filter(l => l.bedId === b.id && labMemoDue(l) > 0);
        if (logDiv) {
            logDiv.innerHTML = dueLabs.length > 0
                ? `<span class="text-danger fw-semibold">পূর্বের ল্যাব বকেয়া: ${labDueForBed(b.id)} ৳</span>`
                : `<span class="text-success fw-semibold">✓ পূর্বের বকেয়া নেই</span>`;
        }
    } else {
        patInput.value = '';
        patInput.readOnly = false;
        if (logDiv) logDiv.innerHTML = '';
    }
    // v5.3.26: কেবিন রোগী বসালেও ড্রাফট প্রিভিউ লাইভ আপডেট হয়।
    renderLabA4Sheet();
}

function setPosSaleMode(mode) {
    currentPosSaleMode = mode;
    const btnNormal = document.getElementById('btn-pos-mode-normal');
    const btnAdmit = document.getElementById('btn-pos-mode-admitted');
    const admitBox = document.getElementById('pos-admitted-patient-box');
    const custInput = document.getElementById('pos-customer');
    const methodSel = document.getElementById('pos-method');
    const checkoutBtn = document.getElementById('btn-pos-checkout');

    if (mode === 'admitted') {
        btnNormal.className = 'btn btn-outline-secondary btn-sm w-100 py-2';
        btnAdmit.className = 'btn btn-primary btn-sm w-100 py-2';
        admitBox.style.display = 'block';
        methodSel.value = 'Cabin Due (ডিসচার্জের সময় দিবে)';
        checkoutBtn.innerText = '🛏️ কেবিন একাউন্টে যোগ করুন';
        populateAdmittedPatientsInPos();
        onSelectAdmittedPatientForPos();
    } else {
        btnNormal.className = 'btn btn-primary btn-sm w-100 py-2';
        btnAdmit.className = 'btn btn-outline-secondary btn-sm w-100 py-2';
        admitBox.style.display = 'none';
        custInput.value = '';
        custInput.readOnly = false;
        methodSel.value = 'Cash';
        checkoutBtn.innerText = '🖨️ সেল নিশ্চিত ও মেমো তৈরি করুন';
    }
}

function populateAdmittedPatientsInPos() {
    const sel = document.getElementById('pos-admitted-bed-select');
    if (!sel) return;
    const bookedBeds = beds.filter(b => b.status === 'Booked');
    if (bookedBeds.length === 0) {
        sel.innerHTML = `<option value="">-- কোনো ভর্তি রোগী নেই --</option>`;
        return;
    }
    const prevVal = sel.value;
    sel.innerHTML = bookedBeds.map(b =>
        `<option value="${b.id}">${b.patient} — ${b.name} (ওষুধ বকেয়া: ${b.medicineDue || 0} ৳)</option>`
    ).join('');
    if (prevVal && bookedBeds.some(b => String(b.id) === String(prevVal))) {
        sel.value = prevVal;
    }
}

function onSelectAdmittedPatientForPos() {
    if (currentPosSaleMode !== 'admitted') return;
    const sel = document.getElementById('pos-admitted-bed-select');
    const custInput = document.getElementById('pos-customer');
    const logDiv = document.getElementById('pos-admitted-prev-log');
    if (!sel || !custInput) return;
    const bedId = Number(sel.value);
    const b = beds.find(x => x.id === bedId);
    if (b) {
        custInput.value = `${b.patient} (${b.name})`;
        custInput.readOnly = true;
        const dueMeds = pharmacySales.filter(s => s.bedId === b.id && s.isDue);
        if (logDiv) {
            logDiv.innerHTML = dueMeds.length > 0
                ? `<span class="text-danger fw-semibold">পূর্বের ওষুধ বকেয়া: ${b.medicineDue || 0} ৳ (${dueMeds.length}টি মেমো)</span>`
                : `<span class="text-success fw-semibold">✓ পূর্বের কোনো ওষুধ বকেয়া নেই</span>`;
        }
    } else {
        custInput.value = '';
        custInput.readOnly = false;
        if (logDiv) logDiv.innerHTML = '';
    }
}

function openPosForAdmittedPatient(bedId, event) {
    if (event) event.stopPropagation();
    showTab('pharmacy', 'nav-pharmacy');
    setPosSaleMode('admitted');
    const sel = document.getElementById('pos-admitted-bed-select');
    if (sel) {
        sel.value = bedId;
        onSelectAdmittedPatientForPos();
    }
}

function openLabForAdmittedPatient(bedId, event) {
    if (event) event.stopPropagation();
    showTab('lab', 'nav-lab');
    setLabSaleMode('admitted');
    const sel = document.getElementById('lab-admitted-bed-select');
    if (sel) {
        sel.value = bedId;
        onSelectAdmittedPatientForLab();
    }
}

function openIpdSubMode(mode) {
    currentIpdSubMode = mode;
    showTab('beds', mode === 'admit' ? 'nav-beds' : 'nav-ipdlist');

    document.getElementById('ipd-subview-admit').style.display = mode === 'admit' ? 'block' : 'none';
    document.getElementById('ipd-subview-list').style.display = mode === 'list' ? 'block' : 'none';

    document.getElementById('btn-ipd-mode-admit').className = mode === 'admit'
        ? 'btn btn-primary w-100 sub-mode-btn'
        : 'btn btn-outline-secondary w-100 sub-mode-btn';
    document.getElementById('btn-ipd-mode-list').className = mode === 'list'
        ? 'btn btn-primary w-100 sub-mode-btn'
        : 'btn btn-outline-secondary w-100 sub-mode-btn';

    renderAll();

    // v5.3.20: তালিকায় গেলেই আর নিজে থেকে ডিসচার্জ বাছাই হবে না — বাছাই
    // হবে শুধু রোগীর ডিসচার্জ বাটন চাপলে।
}

function formatDurationHumanBn(totalDays) {
    const yrs = Math.floor(totalDays / 365);
    const remAfterYrs = totalDays % 365;
    const mos = Math.floor(remAfterYrs / 30);
    const dys = remAfterYrs % 30;
    const parts = [];
    if (yrs > 0) parts.push(`${yrs} বছর`);
    if (mos > 0) parts.push(`${mos} মাস`);
    if (dys > 0 || parts.length === 0) parts.push(`${dys || totalDays} দিন`);
    if (totalDays > 30) {
        return `${parts.join(' ')} (মোট ${totalDays} দিন)`;
    }
    return `${totalDays} দিন`;
}

function syncPeriodDateInputs(fromStr, toStr) {
    ['dash-date-from', 'rep-date-from'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = fromStr;
    });
    ['dash-date-to', 'rep-date-to'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.value = toStr;
    });
}

function setDashboardPeriod(period) {
    dashboardPeriod = period;
    const baseEnd = new Date(erpTodayStr() + 'T00:00:00');
    const daysMap = { daily: 1, weekly: 7, monthly: 30, sixmonths: 180, yearly: 365 };
    const span = daysMap[period] || 1;
    const startDt = new Date(baseEnd.getTime() - (span - 1) * 86400000);
    customDateFrom = startDt.toISOString().slice(0, 10);
    customDateTo = erpTodayStr();
    customDaysCount = span;
    syncPeriodDateInputs(customDateFrom, customDateTo);

    const labels = {
        daily: { badge: 'আজকের', desc: 'আজকের লাইভ লাভ-লস হিসাব (১ দিন)' },
        weekly: { badge: '৭ দিনের', desc: `সাপ্তাহিক হিসাব (${customDateFrom} → ${customDateTo} • ৭ দিন)` },
        monthly: { badge: '১ মাসের', desc: `মাসিক হিসাব (${customDateFrom} → ${customDateTo} • ১ মাস)` },
        sixmonths: { badge: '৬ মাসের', desc: `ষাণ্মাসিক হিসাব (${customDateFrom} → ${customDateTo} • ৬ মাস)` },
        yearly: { badge: 'বাৎসরিক', desc: `বাৎসরিক হিসাব (${customDateFrom} → ${customDateTo} • ১ বছর)` }
    };
    const sub1 = document.getElementById('period-subtitle-text');
    if (sub1) sub1.innerText = labels[period].desc;
    const sub2 = document.getElementById('rep-period-subtitle');
    if (sub2) sub2.innerText = labels[period].desc;

    document.querySelectorAll('.period-badge-label').forEach(el => el.innerText = labels[period].badge);

    const periodKeys = ['daily', 'weekly', 'monthly', 'sixmonths', 'yearly'];
    ['#period-filter-btns', '#rep-period-btns'].forEach(sel => {
        document.querySelectorAll(sel + ' button').forEach((btn, idx) => {
            btn.className = periodKeys[idx] === period
                ? 'btn btn-sm btn-primary period-pill'
                : 'btn btn-sm text-secondary period-pill';
        });
    });
    renderAll();
}

function applyCustomDateRange(source) {
    const fEl = document.getElementById(source === 'rep' ? 'rep-date-from' : 'dash-date-from');
    const tEl = document.getElementById(source === 'rep' ? 'rep-date-to' : 'dash-date-to');
    if (!fEl || !tEl || !fEl.value || !tEl.value) return;

    let fStr = fEl.value;
    let tStr = tEl.value;
    if (fStr > tStr) {
        const tmp = fStr;
        fStr = tStr;
        tStr = tmp;
    }

    customDateFrom = fStr;
    customDateTo = tStr;
    syncPeriodDateInputs(fStr, tStr);

    const d1 = new Date(fStr + 'T00:00:00');
    const d2 = new Date(tStr + 'T00:00:00');
    customDaysCount = Math.max(1, Math.round((d2 - d1) / 86400000) + 1);
    dashboardPeriod = 'custom';

    const humanSpan = formatDurationHumanBn(customDaysCount);
    const descText = `📅 কাস্টম হিসাব: ${fStr} থেকে ${tStr} • ${humanSpan}`;

    const sub1 = document.getElementById('period-subtitle-text');
    if (sub1) sub1.innerText = descText;
    const sub2 = document.getElementById('rep-period-subtitle');
    if (sub2) sub2.innerText = descText;

    document.querySelectorAll('.period-badge-label').forEach(el => {
        el.innerText = `${customDaysCount} দিনের`;
    });

    ['#period-filter-btns', '#rep-period-btns'].forEach(sel => {
        document.querySelectorAll(sel + ' button').forEach(btn => {
            btn.className = 'btn btn-sm text-secondary period-pill';
        });
    });

    renderAll();
}

function setReportIncomeFilter(flt) {
    reportIncomeFilter = flt;
    const keys = ['ALL', 'CLINIC', 'LAB', 'PHARM'];
    document.querySelectorAll('#rep-inc-filter-btns button').forEach((btn, idx) => {
        btn.className = keys[idx] === flt
            ? 'btn btn-sm btn-primary period-pill py-1 px-2'
            : 'btn btn-sm text-secondary period-pill py-1 px-2';
    });
    renderAll();
}

// v5.3.31: প্যাথোলজি লগইনে সাইডবারের ল্যাব ন্যাভ "🧪 প্যাথোলজি" দেখায়;
// অন্য রোলে আগের "ল্যাব রিপোর্ট"-ই থাকে। data-bn/data-en-ও বদলানো হয় যাতে
// ভাষা বদলালেও (setLanguage) রোল-অনুযায়ী লেবেল থাকে। ল্যাব সেকশনের হেডিং
// ("প্যাথলজি ল্যাব মেমো ও রিপোর্ট") এতে বদলায় না — শুধু ন্যাভ লেবেল।
function erpApplyLabNavLabel(role) {
    const labelEl = document.getElementById('nav-lab-label');
    const icoEl = document.getElementById('nav-lab-ico');
    if (!labelEl) return;
    const isPath = (role === 'pathology');
    labelEl.setAttribute('data-bn', isPath ? 'প্যাথোলজি' : 'ল্যাব রিপোর্ট');
    labelEl.setAttribute('data-en', isPath ? 'Pathology' : 'Pathology Lab');
    labelEl.innerText = (typeof currentLang !== 'undefined' && currentLang === 'en')
        ? labelEl.getAttribute('data-en') : labelEl.getAttribute('data-bn');
    if (icoEl) icoEl.innerText = isPath ? '🧪' : '🔬';
}

function changeUserRole(role) {
    // v5.3.17: সার্ভার-লগইন ছাড়া রোল বদলানো যাবে না — রোল বদলায় শুধু
    // verifyAndSwitchRole() (সার্ভার লগইন সফল হলে) বা erpLoadFromServer()
    // (আগের সেশন যাচাই হলে)।
    if (typeof window !== 'undefined' && !window.__erpRoleSwitchAllowed) return;
    currentUserRole = role;
    erpApplyLabNavLabel(role);
    const roleNames = {
        admin: '👑 অ্যাডমিন প্যানেল',
        pharmacy: '💊 ফার্মেসি ইউজার',
        lab: '🔬 ল্যাব ইউজার',
        pathology: '🧪 প্যাথোলজি',
        reception: '👤 রিসেপশন ডেস্ক',
        doctor: '👨‍⚕️ ডাক্তার প্যানেল'
    };
    document.getElementById('sidebar-role-badge').innerText = roleNames[role];
    document.getElementById('role-permission-desc').innerText = roleNames[role];

    let firstAllowedTab = 'dashboard';
    let firstAllowedNavId = 'nav-dashboard';
    document.querySelectorAll('#sidebar-nav .nav-link').forEach(link => {
        const allowed = link.getAttribute('data-roles').split(',');
        if (allowed.includes(role)) {
            link.style.display = 'flex';
            if (firstAllowedTab === 'dashboard' && role !== 'admin') {
                firstAllowedTab = 'patient';
                firstAllowedNavId = 'nav-patient';
            }
        } else {
            link.style.display = 'none';
        }
    });

    document.querySelectorAll('.admin-only-btn').forEach(btn => {
        btn.style.display = role === 'admin' ? 'inline-block' : 'none';
    });

    // v5.3.16: data-roles গেটিং — সাইডবারের বাইরের এলিমেন্ট (ল্যাবের
    // অ্যাডমিন-অনলি কার্ড / কাস্টম টেস্ট সারি); ন্যাভ লিংক উপরের লুপে থাকে।
    document.querySelectorAll('[data-roles]').forEach(el => {
        if (el.closest('#sidebar-nav')) return;
        const allowed = el.getAttribute('data-roles').split(',');
        el.style.display = allowed.includes(role) ? '' : 'none';
    });

    if (role === 'admin') {
        showTab('dashboard', 'nav-dashboard');
    } else if (role === 'pharmacy') {
        showTab('pharmacy', 'nav-pharmacy');
    } else if (role === 'pathology') {
        showTab('pathology', 'nav-pathology');
    } else if (role === 'lab') {
        showTab('lab', 'nav-lab');
    } else if (role === 'doctor') {
        showTab('doctors', 'nav-doctors');
    } else {
        showTab(firstAllowedTab, firstAllowedNavId);
    }
}

function setLanguage(lang) {
    currentLang = lang;
    const topSel = document.getElementById('top-lang-select');
    const sideSel = document.getElementById('sidebar-lang-select');
    if (topSel) topSel.value = lang;
    if (sideSel) sideSel.value = lang;

    document.querySelectorAll('[data-bn]').forEach(el => {
        el.innerText = el.getAttribute('data-' + currentLang);
    });
    renderAll();
}

// ---- v5.3.17: পাসওয়ার্ড এখন শুধু সার্ভারে যাচাই হয় (api.php) —
// ব্রাউজারে কোনো PIN/hash রাখা হয় না, JS-এ পাসওয়ার্ড hash করা হয় না।
// লগইন: verifyAndSwitchRole() → api.php?action=login (password_verify)।
// পাসওয়ার্ড বদল: erpSaveAdminPassword() → api.php?action=change-password।
// ব্যবহারকারী যোগ/নিষ্ক্রিয়/রিসেট: erpAddUser()/erpSetUserActive()/erpResetUserPassword()।

// v5.3.19: সার্ভার-ব্যাকড ইনস্টলে (DB_OK) ডেমো ডেটা কখনোই ডিফল্ট হবে না — খালি []।
// ডেমো শুধু DB-ছাড়া (লোকাল/XAMPP ডেমো) মোডে থাকে। ডেমো ডেটা শুধু preview.html-এ।
function erpSeedOrEmpty(demo) { return (typeof window !== 'undefined' && window.__ERP_DB_OK__) ? [] : demo; }

let doctors = JSON.parse(localStorage.getItem('erp_v16_doctors')) || erpSeedOrEmpty([
    { id: 1, name: 'Dr. Mahmudul Hasan (MBBS, FCPS)', spec: 'Medicine & Cardiology', room: 'Room 101', fee: 700, docShare: 500, password: 'doc1', dateCounts: { '2026-11-19': 28, '2026-11-18': 35 } },
    { id: 2, name: 'Dr. Nusrat Jahan (MBBS, DGO)', spec: 'Gynecology & Obstetrics', room: 'Room 102', fee: 700, docShare: 500, password: 'doc2', dateCounts: { '2026-11-19': 24, '2026-11-18': 30 } },
    { id: 3, name: 'Dr. Tanvir Ahmed (MBBS, DCH)', spec: 'Child & Pediatrics', room: 'Room 103', fee: 600, docShare: 450, password: 'doc3', dateCounts: { '2026-11-19': 20, '2026-11-18': 22 } },
    { id: 4, name: 'Dr. Saiful Islam (MBBS, MS)', spec: 'Orthopedics & Trauma', room: 'Room 104', fee: 800, docShare: 600, password: 'doc4', dateCounts: { '2026-11-19': 15, '2026-11-18': 18 } }
]);

let pendingTargetDept = 'admin';
let activeLoggedInDoctorName = '';

function promptRolePassword(targetRole) {
    if (targetRole === currentUserRole && targetRole !== 'doctor') return;
    openRoleLoginModal(targetRole);
}

// v5.3.17: লগইন এখন প্রত্যেক ব্যক্তির আলাদা — ডিপার্টমেন্ট → নাম → পাসওয়ার্ড।
// নামের তালিকা সার্ভার থেকে আসে (action=users-public, হ্যাশ ছাড়া); অ্যাডমিন
// নামের তালিকায় থাকে না — অ্যাডমিন আইডি 'admin' + পাসওয়ার্ড দিয়ে ঢোকে।
function erpLoginUsersForDept(dept) {
    return (erpLoginUsers || []).filter(function (u) {
        return u && (u.department || '') === dept && u.active;
    });
}
async function erpLoadLoginUsers() {
    try {
        var r = await fetch('api.php?action=users-public', { cache: 'no-store' });
        var j = await r.json();
        if (j && j.status === 'success' && Array.isArray(j.users)) erpLoginUsers = j.users;
    } catch (e) { /* সার্ভার ডাউন — খালি তালিকাই থাকবে */ }
}
function erpFillLoginNameList(dept) {
    var sel = document.getElementById('modal-user-select');
    var note = document.getElementById('modal-no-users-note');
    if (!sel) return;
    var list = erpLoginUsersForDept(dept);
    sel.innerHTML = list.map(function (u) {
        return '<option value="' + String(u.name).replace(/"/g, '&quot;') + '">' + String(u.name) + (u.locked ? ' 🔒' : '') + '</option>';
    }).join('');
    if (note) note.style.display = list.length ? 'none' : 'block';
}
function onModalDeptChange(dept) {
    pendingTargetDept = dept;
    var isAdmin = dept === 'admin';
    var userBox = document.getElementById('modal-user-select-box');
    var adminBox = document.getElementById('modal-admin-id-box');
    if (userBox) userBox.style.display = isAdmin ? 'none' : 'block';
    if (adminBox) adminBox.style.display = isAdmin ? 'block' : 'none';
    if (!isAdmin) erpFillLoginNameList(dept);
}

function openRoleLoginModal(targetDept) {
    pendingTargetDept = targetDept || currentUserDepartment || currentUserRole || 'admin';
    const modal = document.getElementById('role-login-modal');
    const deptSel = document.getElementById('modal-dept-select');
    const errDiv = document.getElementById('role-login-error');
    const passInput = document.getElementById('modal-role-password');

    if (deptSel) deptSel.value = pendingTargetDept;
    if (errDiv) errDiv.innerHTML = '';
    if (passInput) { passInput.value = ''; passInput.type = 'password'; }
    const eyeBtn = document.getElementById('modal-role-password-eye');
    if (eyeBtn) eyeBtn.innerText = '👁️';

    onModalDeptChange(pendingTargetDept);
    erpLoadLoginUsers().then(function () { erpFillLoginNameList(pendingTargetDept); });
    modal.style.display = 'flex';
    setTimeout(() => passInput && passInput.focus(), 100);
}

function cancelRoleLogin() {
    if (window.__ERP_GATE__) return; // প্রথমবারের লক — পাসওয়ার্ড ছাড়া বন্ধ করা যাবে না
    document.getElementById('role-login-modal').style.display = 'none';
    const topSel = document.getElementById('user-role-select');
    if (topSel) topSel.value = currentUserRole;
}

// v5.3.15: লগআউট — স্ক্রিন আবার লক হয়, পাসওয়ার্ড ছাড়া খোলে না (প্রথমবারের লকের মতোই)।
// v5.3.17: সার্ভার সেশনও শেষ করা হয় + এই ডিভাইসের লোকাল ডেটা মোছা হয়
// (সার্ভারই আসল — পরের লগইনে সেখান থেকে আবার লোড হবে)।
async function erpLogout(reason) {
    try { await fetch('api.php?action=logout', { method: 'POST', cache: 'no-store' }); } catch (e) {}
    try { sessionStorage.removeItem('erp_session_unlocked'); } catch (e) {}
    try {
        Object.keys(localStorage).forEach(function (k) { if (k.indexOf('erp_') === 0) localStorage.removeItem(k); });
    } catch (e) {}
    currentUserRole = null;
    erpApplyLabNavLabel('admin');
    currentUserName = '';
    currentUserDepartment = '';
    if (erpIdleTimer) { clearTimeout(erpIdleTimer); erpIdleTimer = null; }
    window.__erpRoleSwitchAllowed = false;
    window.__ERP_GATE__ = true;
    document.body.classList.add('erp-locked');
    openRoleLoginModal('admin');
    if (reason === 'idle') {
        var errDiv = document.getElementById('role-login-error');
        if (errDiv) errDiv.innerHTML = '<div class="alert alert-warning py-2 small">৩০ মিনিট কোনো কাজ হয়নি — অটো লগআউট হয়েছে। আবার লগইন করুন।</div>';
    }
}

// v5.3.15: লগইন পাসওয়ার্ড দেখা / লুকানো (চোখ আইকন)।
function toggleLoginPinVisibility(btn) {
    const inp = document.getElementById('modal-role-password');
    if (!inp) return;
    const show = inp.type === 'password';
    inp.type = show ? 'text' : 'password';
    if (btn) btn.innerText = show ? '🙈' : '👁️';
    inp.focus();
}

// v5.3.17: লগইন এখন সার্ভারে যাচাই হয় (api.php?action=login, password_verify) —
// ডিপার্টমেন্ট + নাম (অ্যাডমিন হলে আইডি) + পাসওয়ার্ড। ব্রাউজারে কোনো
// PIN/hash মেলানো হয় না। ভুল পাসওয়ার্ড ৫ বার দিলে ওই অ্যাকাউন্ট
// ১৫ মিনিটের জন্য লক হয় (429)।
async function verifyAndSwitchRole(e) {
    e.preventDefault();
    const deptVal = document.getElementById('modal-dept-select').value;
    const typedPass = document.getElementById('modal-role-password').value.trim();
    const errDiv = document.getElementById('role-login-error');
    function showErr(html) { if (errDiv) errDiv.innerHTML = html; }
    if (!typedPass) { showErr(`<div class="alert alert-danger py-2 small">পাসওয়ার্ড দিন।</div>`); return; }
    let nameVal = '';
    if (deptVal === 'admin') {
        nameVal = (document.getElementById('modal-admin-id').value || '').trim();
        if (!nameVal) { showErr(`<div class="alert alert-danger py-2 small">অ্যাডমিন আইডি দিন।</div>`); return; }
    } else {
        const sel = document.getElementById('modal-user-select');
        nameVal = sel ? (sel.value || '') : '';
        if (!nameVal) { showErr(`<div class="alert alert-danger py-2 small">নাম বেছে নিন — এই ডিপার্টমেন্টে এখনো কেউ যোগ হয়নি।</div>`); return; }
    }
    let j = null;
    try {
        const r = await fetch('api.php?action=login', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ department: deptVal, name: nameVal, password: typedPass }) });
        j = await r.json();
    } catch (err) { j = null; }
    if (!j || j.status !== 'success') {
        const msg = (j && j.code === 'locked')
            ? (j.message || 'অনেকবার ভুল পাসওয়ার্ড দেওয়া হয়েছে — ১৫ মিনিট পর আবার চেষ্টা করুন')
            : 'পাসওয়ার্ড সঠিক নয়!';
        showErr(`<div class="alert alert-danger py-2 small">${msg}</div>`);
        return;
    }
    // সার্ভার লগইন সফল — রোল বদলানো যাবে।
    window.__erpRoleSwitchAllowed = true;
    currentUserName = j.userName || nameVal;
    currentUserDepartment = j.department || deptVal;
    activeLoggedInDoctorName = (deptVal === 'doctor' && j.userName) ? j.userName : '';
    document.getElementById('role-login-modal').style.display = 'none';
    if (window.__ERP_GATE__) { window.__ERP_GATE__ = false; try { sessionStorage.setItem('erp_session_unlocked', '1'); } catch (e2) {} document.body.classList.remove('erp-locked'); }
    document.getElementById('user-role-select').value = j.role;
    changeUserRole(j.role);

    if (activeLoggedInDoctorName) {
        const docObj = doctors.find(function (d) { return d.name === activeLoggedInDoctorName; });
        document.getElementById('sidebar-role-badge').innerText = `👨‍⚕️ ${activeLoggedInDoctorName}`;
        document.getElementById('role-permission-desc').innerText = docObj ? `${docObj.name} (${docObj.room})` : activeLoggedInDoctorName;
        const viewDoc = document.getElementById('view-rx-doc');
        if (viewDoc) viewDoc.innerText = activeLoggedInDoctorName;
    }
    // সার্ভার থেকে তাজা ডাটা লোড। লোড সফল হলে erpLoadFromServer-এর ভেতরেই
    // ফ্ল্যাগ উঠবে আর আটকে থাকা সেভ পাঠানো হবে — লোডের আগেই flush ডাকলে
    // (আগের মতো) ডেমো ডেটা সার্ভারে উঠে যেত। (v5.3.19)
    erpResetIdleTimer();
    if (window.erpLoadFromServer) window.erpLoadFromServer();
}

// v5.3.17: ৩০ মিনিট অলস থাকলে অটো লগআউট — ক্লিক/কি-চাপে টাইমার আবার শুরু হয়।
function erpResetIdleTimer() {
    if (erpIdleTimer) { clearTimeout(erpIdleTimer); erpIdleTimer = null; }
    if (!currentUserRole) return;
    erpIdleTimer = setTimeout(function () { erpLogout('idle'); }, erpIdleTimeoutMs);
}
function erpStartIdleWatch() {
    ['click', 'keydown', 'touchstart'].forEach(function (ev) {
        document.addEventListener(ev, erpResetIdleTimer, true);
    });
    erpResetIdleTimer();
}

// v5.3.17: পুরনো SHA-256 hash-এর মাইগ্রেশন (bcrypt-এ) সার্ভারেই হয় (api.php) —
// ব্রাউজারে আর কোনো মাইগ্রেশন নেই।
// v5.3.17: পুরনো SHA-256 hash-এর মাইগ্রেশন (bcrypt-এ) সার্ভারেই হয় (api.php) —
// ব্রাউজারে আর কোনো মাইগ্রেশন নেই।
// ---- ডেমো ডাটা মুছে ফেলা (পাসওয়ার্ড ও ক্লিনিকের নাম ঠিক থাকবে) ----
// All Reset-এ মোছা হবে এমন ১০টি লেনদেনের তালিকা (সার্ভারের key)। পাসওয়ার্ড, ক্লিনিকের নাম ও
// ল্যাব টেস্টের তালিকা (erp_v15_lab_catalog) কখনোই এর মধ্যে নেই। কেবিনের তালিকা (erp_v15_beds)
// মুছবে না — কিন্তু v5.3.1 থেকে সব কেবিন খালি (Free) করে দেওয়া হবে, যাতে ভর্তি রোগী থেকে না যায়।
var ERP_RESET_KEYS = ['erp_v15_patients', 'erp_v15_discharged', 'erp_v15_doc_payouts', 'erp_v15_labs', 'erp_v15_medicines', 'erp_v15_pharmacy_sales', 'erp_v15_rx_meds', 'erp_v15_prescriptions', 'erp_v16_doctors', 'erp_v16_staff_salaries', 'erp_v16_other_expenses', 'erp_v16_salary_payments'];
var ERP_RESET_LABELS = { erp_v15_patients: 'রোগী', erp_v15_discharged: 'ডিসচার্জ বিল', erp_v15_doc_payouts: 'ডাক্তার হিসাব', erp_v15_labs: 'ল্যাব রিপোর্ট', erp_v15_medicines: 'ওষুধ স্টক', erp_v15_pharmacy_sales: 'ফার্মেসি বিক্রি', erp_v15_rx_meds: 'প্রেসক্রিপশনের ওষুধ', erp_v15_prescriptions: 'প্রেসক্রিপশন', erp_v16_doctors: 'ডাক্তার', erp_v16_staff_salaries: 'স্টাফ বেতন', erp_v16_other_expenses: 'খরচ', erp_v16_salary_payments: 'মাসিক বেতন' };

// সার্ভারে ওই key গুলো আসলেই খালি [] কি না যাচাই করে; খালি নয় এমন key-এর তালিকা ফেরত দেয়।
async function erpVerifyEmptyState(keys, fetchImpl) {
    fetchImpl = fetchImpl || window.fetch;
    var r = await fetchImpl('api.php?action=load', { cache: 'no-store' });
    var j = await r.json();
    if (!j || j.status !== 'success' || !j.state) return keys.slice();
    var bad = [];
    keys.forEach(function (k) {
        var raw = j.state[k];
        if (raw === undefined) { bad.push(k); return; } // সার্ভারে row-ই নেই = খালি সেভ হয়নি
        var v;
        try { v = JSON.parse(raw); } catch (e) { bad.push(k); return; }
        if (!Array.isArray(v) || v.length) bad.push(k);
    });
    return bad;
}

// যাচাই + একবার মেরামত: খালি নয় এমন key-তে আবার [] পাঠিয়ে আবার যাচাই করে।
async function erpVerifyAndRepairEmpty(keys, fetchImpl, gen) {
    var bad = await erpVerifyEmptyState(keys, fetchImpl);
    if (bad.length) {
        var retry = {};
        bad.forEach(function (k) { retry[k] = '[]'; });
        if (gen) retry.erp_reset_gen = gen;
        await fetchImpl('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(retry) });
        bad = await erpVerifyEmptyState(keys, fetchImpl);
    }
    return bad;
}

// ---- কেবিন খালি করা (v5.3.1) ----
// All Reset-এ কেবিনের সংজ্ঞা (নাম/ফ্লোর/ধরন/রেট) ঠিক থাকবে, শুধু ভর্তি তথ্য মুছে সব কেবিন
// খালি করা হবে — নইলে ডেমো ভর্তি (যেমন Cabin-102-এ hasan) রিসেটের পরও থেকে যেত।
// খালি কেবিনের আকার ডিসচার্জের সময়কার মতোই (patient: 'Available')।
function erpFreeBed(b) {
    if (!b || typeof b !== 'object') return b;
    b.status = 'Free';
    b.patient = 'Available';
    b.doctor = '';
    b.admitDate = '';
    b.advancePaid = 0;
    b.medicineDue = 0;
    b.medicineItems = [];
    b.labDue = 0;
    b.labItems = [];
    b.isOt = false;
    b.otProcedure = '';
    b.otFee = 0;
    b.otDate = '';
    return b;
}
function erpFreeAllBeds(list) {
    if (!Array.isArray(list)) return [];
    list.forEach(function (b) { erpFreeBed(b); });
    return list;
}

// সার্ভারে সব কেবিন আসলেই খালি (Free) কি না যাচাই করে; বুকড কেবিনের নামের তালিকা ফেরত দেয়।
async function erpVerifyBedsFree(fetchImpl, gen) {
    fetchImpl = fetchImpl || window.fetch;
    var r = await fetchImpl('api.php?action=load', { cache: 'no-store' });
    var j = await r.json();
    if (!j || j.status !== 'success' || !j.state) return ['__load__'];
    var raw = j.state.erp_v15_beds;
    if (raw === undefined) return ['__missing__'];
    var v;
    try { v = JSON.parse(raw); } catch (e) { return ['__badjson__']; }
    if (!Array.isArray(v) || !v.length) return ['__empty__'];
    var bad = [];
    v.forEach(function (b) {
        if (!b || b.status !== 'Free') bad.push(b && (b.name || ('Cabin-' + (b.id || '?'))));
    });
    return bad;
}

// যাচাই + একবার মেরামত: খালি নয় এমন কেবিন থাকলে খালি কেবিনের তালিকা আবার সেভ করে যাচাই করে।
async function erpVerifyAndRepairBedsFree(fetchImpl, gen) {
    var bad = await erpVerifyBedsFree(fetchImpl, gen);
    if (bad.length) {
        var body = { erp_v15_beds: JSON.stringify(beds) };
        if (gen) body.erp_reset_gen = gen;
        await fetchImpl('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
        bad = await erpVerifyBedsFree(fetchImpl, gen);
    }
    return bad;
}

// ---- সব ডাটা রিসেট (All Reset) — পাতার ভেতরের মোডাল (v5.2) ----
// আগের native confirm()/prompt() অটোমেটেড ব্রাউজারে নিজে থেকে বন্ধ হয়ে যেত,
// তাই এখন পাতার ভেতরেই মোডাল দিয়ে নিশ্চিত করা হয়। রিসেটের বাকি ধাপ অপরিবর্তিত।
function openAllResetModal() {
    var modal = document.getElementById('all-reset-modal');
    var errDiv = document.getElementById('all-reset-error');
    var pinInput = document.getElementById('all-reset-pin');
    if (errDiv) errDiv.innerHTML = '';
    if (pinInput) pinInput.value = '';
    if (modal) modal.style.display = 'flex';
    setTimeout(function () { if (pinInput) pinInput.focus(); }, 100);
}
function cancelAllReset() {
    var modal = document.getElementById('all-reset-modal');
    var errDiv = document.getElementById('all-reset-error');
    var pinInput = document.getElementById('all-reset-pin');
    if (modal) modal.style.display = 'none';
    if (errDiv) errDiv.innerHTML = '';
    if (pinInput) pinInput.value = '';
}
function clearAllData() { openAllResetModal(); }
var __allResetRunning = false;
async function confirmAllReset(e) {
    if (e) e.preventDefault();
    if (__allResetRunning) return;
    // v5.3.7 (ex-v5.3.4): সব ডাটা রিসেট শুধু অ্যাডমিন করতে পারবে।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var pinInput = document.getElementById('all-reset-pin');
    var pin = pinInput ? pinInput.value : '';
    if (!pin) return;
    __allResetRunning = true;
    var al = document.getElementById('password-save-alert');
    var errDiv = document.getElementById('all-reset-error');
    function showMsg(html) { if (al) al.innerHTML = html; if (errDiv) errDiv.innerHTML = html; }
    try {
        // ০. বাকি থাকা বাসি সেভ বাতিল করা — রিসেটের পর পুরনো ডেটা আর সার্ভারে না যায়
        if (window.__erpCancelPending) window.__erpCancelPending();
        // v5.3.19: gen শুধু রিসেটের জবাব (ধাপ ১) থেকে নেওয়া হয় — আগের ধাপ ০ক
        // লোডের জবাব থেকে state না বসিয়ে gen বসাত; সেটা তুলে দেওয়া হয়েছে।
        // ১. সার্ভারের সব ডাটা মোছা (লগইন করা অ্যাডমিন + অ্যাডমিন পাসওয়ার্ড যাচাইসহ)
        // — নতুন প্রজন্ম (gen) ফেরত আসে। v5.3.17: পাসওয়ার্ড আর সেভ দিয়ে পাঠানো হয় না।
        var r2 = await fetch('api.php?action=reset', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password: pin }) });
        var j2 = await r2.json();
        if (!j2 || j2.status !== 'success') {
            showMsg('<div class="alert alert-danger py-2 small">✕ অ্যাডমিন পাসওয়ার্ড সঠিক নয় — কোনো ডাটা মোছা হয়নি। আবার চেষ্টা করুন।</div>');
            if (pinInput) { pinInput.value = ''; pinInput.focus(); }
            __allResetRunning = false;
            return;
        }
        if (j2.gen) window.__erpGen = j2.gen;
        // ২ক. অন্য ট্যাব/ডিভাইসকে জানানো — ওই ট্যাবগুলো নিজের পুরনো ডেটা মুছে রিলোড হবে
        var resetAt = String(Date.now());
        try { localStorage.setItem('erp_reset_at', resetAt); } catch (e1) {}
        // ৩. লোকাল ডাটা খালি করা — key মুছলে ডেমো ডাটা আবার ফিরে আসে, তাই খালি [] বসানো হচ্ছে
        patients = []; dischargedHistory = []; doctorPayouts = [];
        labReports = []; medicines = []; pharmacySales = []; rxSerialMedicines = []; prescriptions = [];
        doctors = []; staffMembers = []; otherExpenses = []; salaryPayments = [];
        // ৩ক. সব কেবিন খালি করা (v5.3.1) — সংজ্ঞা (নাম/রেট) ঠিক থাকবে, শুধু ভর্তি তথ্য মুছবে;
        // saveState()-এর আগে খালি করলে বিলম্বিত সিঙ্কও খালি কেবিনই পাঠাবে, বুকড কেবিন আর ফিরবে না
        erpFreeAllBeds(beds);
        saveState();
        // ৪. সার্ভারে খালি ডাটা স্পষ্ট করে সেভ করা
        var emptyState = {
            erp_v15_patients: '[]', erp_v15_discharged: '[]', erp_v15_doc_payouts: '[]',
            erp_v15_labs: '[]', erp_v15_medicines: '[]', erp_v15_pharmacy_sales: '[]',
            erp_v15_rx_meds: '[]', erp_v15_prescriptions: '[]', erp_v16_doctors: '[]',
            erp_v16_staff_salaries: '[]', erp_v16_other_expenses: '[]', erp_v16_salary_payments: '[]',
            erp_v15_beds: JSON.stringify(beds),
            erp_reset_at: resetAt
        };
        if (window.__erpGen) emptyState.erp_reset_gen = window.__erpGen;
        await fetch('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(emptyState) });
        // v5.3.7 (ex-v5.3.3): ধাপ-৩-এর saveState() থেকে বাকি থাকা বিলম্বিত সিঙ্ক বাতিল —
        // খালি ডাটা ধাপ-৪-এ স্পষ্টভাবে সেভ হয়েই গেছে; বিলম্বিত flush-এর গার্ড যাতে
        // রি-সিঙ্ক করে রিসেটের আগের ডাটা আবার না তোলে।
        if (window.__erpCancelPending) window.__erpCancelPending();
        // ৫. যাচাই: সার্ভারে আসলেই সব খালি কি না; না হলে একবার আবার চেষ্টা, তাও না হলে রিলোড নয়
        var bad = await erpVerifyAndRepairEmpty(ERP_RESET_KEYS, window.fetch, window.__erpGen || null);
        if (bad.length) {
            var names = bad.map(function (k) { return ERP_RESET_LABELS[k] || k; }).join(', ');
            showMsg('<div class="alert alert-danger py-2 small">✕ এই ডাটাগুলো মোছা যায়নি: <strong>' + names + '</strong> — ইন্টারনেট চেক করে আবার চেষ্টা করুন। কোনো রিলোড হয়নি, আপনার ডাটা যেমন আছে তেমনই আছে।</div>');
            __allResetRunning = false;
            return;
        }
        // ৫ক. যাচাই: সার্ভারে সব কেবিন আসলেই খালি কি না (v5.3.1); না হলে রিলোড নয়
        var badBeds = await erpVerifyAndRepairBedsFree(window.fetch, window.__erpGen || null);
        if (badBeds.length) {
            var bedNames = badBeds.filter(function (n) { return n && n.indexOf('__') !== 0; }).join(', ');
            showMsg('<div class="alert alert-danger py-2 small">✕ এই কেবিনগুলো খালি করা যায়নি: <strong>' + (bedNames || 'কেবিনের তালিকা') + '</strong> — ইন্টারনেট চেক করে আবার চেষ্টা করুন। কোনো রিলোড হয়নি, আপনার ডাটা যেমন আছে তেমনই আছে।</div>');
            __allResetRunning = false;
            return;
        }
        showMsg('<div class="alert alert-success py-2 small">✓ সব ডাটা রিসেট হয়েছে — সব তালিকা খালি ও সব কেবিন খালি যাচাই করা হয়েছে।</div>');
        setTimeout(function () { location.reload(); }, 700);
    } catch (e2) {
        showMsg('<div class="alert alert-danger py-2 small">✕ সার্ভারের সাথে যোগাযোগ হয়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন। কোনো ডাটা মোছা হয়নি।</div>');
        __allResetRunning = false;
    }
}
function clearDemoData() { return clearAllData(); }

// ---- v5.3.2: পেমেন্ট মাধ্যম/টাকা/তারিখ ঠিক করা (শুধু অ্যাডমিন) ----
// আয়-ব্যয়ের খতিয়ানের প্রতিটি রেকর্ডের আসল ফিল্ডেই ঠিক করা হয়, তাই রিপোর্টের
// মাধ্যম-অনুযায়ী মোট, তালিকা আর ড্যাশবোর্ডের আয় — সবই একসাথে আপডেট হয়:
// রোগী: paid/method/date • ডিসচার্জ: totalCleared+paidNow/method/date • ল্যাব: fee/method/date
// ফার্মেসি: amount/method/date • ডাক্তার পেআউট: amount/method/date
// ব্যয়: amount/method/date (পুরনো রেকর্ডে method না থাকলে এখান থেকে সেট করা যায়)
// বেতন পেমেন্ট: paid/method/date • স্টাফের সারসংক্ষেপ সারি (st.paid) একক রেকর্ড নয়,
// তাই তার এডিট বোতাম নেই — স্টাফের টাকা স্টাফ তালিকায় আর বেতন রিপোর্টে ঠিক করা যায়।
function erpMethodOptionsHtml(cur) {
    var methods = ['Cash', 'bKash', 'Nagad', 'Card'];
    var html = '<option value=""' + (!cur ? ' selected' : '') + '>—</option>';
    methods.forEach(function (m) {
        html += '<option value="' + m + '"' + (cur === m ? ' selected' : '') + '>' + m + '</option>';
    });
    return html;
}
function erpMethodSummary(rows) {
    var totals = {};
    (rows || []).forEach(function (it) {
        var m = it.methodKey || it.method || 'Cash';
        if (typeof m === 'string' && m.indexOf('<') !== -1) m = 'বকেয়া';
        totals[m] = (totals[m] || 0) + (Number(it.amount) || 0);
    });
    var parts = Object.keys(totals).map(function (m) { return m + ' ' + totals[m].toLocaleString() + ' ৳'; });
    return parts.length ? 'মাধ্যম অনুযায়ী: ' + parts.join(' • ') : '';
}
var __erpEditPayTarget = null;
function erpFindPayRecord(src, id) {
    if (src === 'patient') return patients.find(function (x) { return x.uid === id || x.serial === id; });
    if (src === 'discharge') return dischargedHistory.find(function (x) { return x.disNo === id; });
    if (src === 'lab') return labReports.find(function (x) { return x.id === id; });
    if (src === 'pharmacy') return pharmacySales.find(function (x) { return x.bill_no === id; });
    if (src === 'payout') return doctorPayouts.find(function (x) { return x.voucher === id; });
    if (src === 'expense') return otherExpenses.find(function (x) { return Number(x.id) === Number(id); });
    if (src === 'salary') return salaryPayments.find(function (x) { return Number(x.id) === Number(id); });
    return null;
}
function erpPayRecordAmount(src, rec) {
    if (src === 'patient') return Number(rec.paid) || 0;
    if (src === 'discharge') return Number(rec.totalCleared) || 0;
    if (src === 'lab') return Number(rec.fee) || 0;
    if (src === 'salary') return Number(rec.paid) || 0;
    return Number(rec.amount) || 0;
}
function erpPayRecordLabel(src, rec) {
    if (src === 'patient') return 'ক্লিনিক • ' + (rec.serial || rec.uid || '') + ' • ' + (rec.name || '');
    if (src === 'discharge') return 'ডিসচার্জ • ' + (rec.disNo || '') + ' • ' + (rec.patient || '');
    if (src === 'lab') return 'ল্যাব • ' + (rec.id || '') + ' • ' + (rec.patientName || rec.patient || '');
    if (src === 'pharmacy') return 'ফার্মেসি • ' + (rec.bill_no || '') + ' • ' + (rec.patientName || rec.customer || '');
    if (src === 'payout') return 'ডাক্তার কমিশন • ' + (rec.voucher || '') + ' • ' + (rec.doctor || '');
    if (src === 'expense') return 'ব্যয় • ' + (rec.voucher || '') + ' • ' + (rec.category || '');
    if (src === 'salary') return 'বেতন • ' + (rec.month ? erpMonthBn(rec.month) : '') + ' • ' + (rec.staffName || '');
    return '';
}
function openEditPayment(src, id) {
    if (currentUserRole !== 'admin') return;
    var rec = erpFindPayRecord(src, id);
    if (!rec) return;
    __erpEditPayTarget = { src: src, id: id };
    var methodSel = document.getElementById('erp-edit-pay-method');
    var curMethod = rec.method || '';
    if (methodSel) {
        var has = false;
        for (var i = 0; i < methodSel.options.length; i++) { if (methodSel.options[i].value === curMethod) { has = true; break; } }
        methodSel.value = has ? curMethod : 'Cash';
    }
    var amtEl = document.getElementById('erp-edit-pay-amount');
    if (amtEl) amtEl.value = erpPayRecordAmount(src, rec);
    var dateEl = document.getElementById('erp-edit-pay-date');
    if (dateEl) dateEl.value = rec.date || erpTodayStr();
    var descEl = document.getElementById('erp-edit-pay-desc');
    if (descEl) descEl.innerText = erpPayRecordLabel(src, rec);
    var errEl = document.getElementById('erp-edit-pay-error');
    if (errEl) errEl.innerHTML = '';
    var modal = document.getElementById('erp-edit-pay-modal');
    if (modal) modal.style.display = 'flex';
}
function cancelEditPayment() {
    var modal = document.getElementById('erp-edit-pay-modal');
    if (modal) modal.style.display = 'none';
    __erpEditPayTarget = null;
}
function saveEditPayment(e) {
    if (e) e.preventDefault();
    if (currentUserRole !== 'admin') return;
    var t = __erpEditPayTarget;
    if (!t) return;
    var rec = erpFindPayRecord(t.src, t.id);
    if (!rec) { cancelEditPayment(); return; }
    var method = (document.getElementById('erp-edit-pay-method') || {}).value || 'Cash';
    var amount = Math.max(0, Number((document.getElementById('erp-edit-pay-amount') || {}).value) || 0);
    var date = (document.getElementById('erp-edit-pay-date') || {}).value || erpTodayStr();
    rec.method = method;
    rec.date = date;
    if (typeof rec.dateTime === 'string' && rec.dateTime.indexOf(' ') > 0) {
        rec.dateTime = date + rec.dateTime.slice(rec.dateTime.indexOf(' '));
    }
    if (t.src === 'patient') { rec.paid = amount; }
    else if (t.src === 'discharge') { rec.totalCleared = amount; rec.paidNow = amount; }
    else if (t.src === 'lab') { rec.fee = amount; }
    else if (t.src === 'pharmacy') { rec.amount = amount; }
    else if (t.src === 'payout') { rec.amount = amount; }
    else if (t.src === 'expense') { rec.amount = amount; }
    else if (t.src === 'salary') { rec.paid = amount; }
    saveState();
    cancelEditPayment();
}


// ---- v5.3: ব্যাকআপ ও রিস্টোর (শুধু অ্যাডমিন) ----
// ব্যাকআপে থাকে: ১০টি লেনদেনের তালিকা + কেবিন + ল্যাব ক্যাটালগ + ক্লিনিক তথ্য।
// পাসওয়ার্ড (রোল PIN, ডাক্তারদের পাসওয়ার্ড) কখনো ব্যাকআপে লেখা হয় না।
var BACKUP_SECTIONS = [
    { key: 'patients', label: 'রোগী', sheet: 'Patients', lsKey: 'erp_v15_patients', get: function () { return patients; }, set: function (v) { patients = v; } },
    { key: 'discharged', label: 'ডিসচার্জ বিল', sheet: 'Discharged', lsKey: 'erp_v15_discharged', get: function () { return dischargedHistory; }, set: function (v) { dischargedHistory = v; } },
    { key: 'docPayouts', label: 'ডাক্তার হিসাব', sheet: 'DoctorPayouts', lsKey: 'erp_v15_doc_payouts', get: function () { return doctorPayouts; }, set: function (v) { doctorPayouts = v; } },
    { key: 'labs', label: 'ল্যাব রিপোর্ট', sheet: 'LabReports', lsKey: 'erp_v15_labs', get: function () { return labReports; }, set: function (v) { labReports = v; } },
    { key: 'medicines', label: 'ওষুধ স্টক', sheet: 'Medicines', lsKey: 'erp_v15_medicines', get: function () { return medicines; }, set: function (v) { medicines = v; } },
    { key: 'pharmacySales', label: 'ফার্মেসি বিক্রি', sheet: 'PharmacySales', lsKey: 'erp_v15_pharmacy_sales', get: function () { return pharmacySales; }, set: function (v) { pharmacySales = v; } },
    { key: 'otherExpenses', label: 'খরচ', sheet: 'Expenses', lsKey: 'erp_v16_other_expenses', get: function () { return otherExpenses; }, set: function (v) { otherExpenses = v; } },
    { key: 'staffSalaries', label: 'স্টাফ বেতন', sheet: 'Salaries', lsKey: 'erp_v16_staff_salaries', get: function () { return staffMembers; }, set: function (v) { staffMembers = v; } },
    { key: 'salaryPayments', label: 'মাসিক বেতন', sheet: 'SalaryPayments', lsKey: 'erp_v16_salary_payments', get: function () { return salaryPayments; }, set: function (v) { salaryPayments = v; } },
    { key: 'doctors', label: 'ডাক্তার', sheet: 'Doctors', lsKey: 'erp_v16_doctors', get: function () { return doctors; }, set: function (v) { doctors = v; } },
    { key: 'rxMeds', label: 'প্রেসক্রিপশনের ওষুধ', sheet: 'RxMeds', lsKey: 'erp_v15_rx_meds', get: function () { return rxSerialMedicines; }, set: function (v) { rxSerialMedicines = v; } },
    { key: 'prescriptions', label: 'প্রেসক্রিপশন', sheet: 'Prescriptions', lsKey: 'erp_v15_prescriptions', get: function () { return prescriptions; }, set: function (v) { prescriptions = v; } },
    { key: 'beds', label: 'কেবিন', sheet: 'Beds', lsKey: 'erp_v15_beds', get: function () { return beds; }, set: function (v) { beds = v; } },
    { key: 'labCatalog', label: 'ল্যাব ক্যাটালগ', sheet: 'LabCatalog', lsKey: 'erp_v15_lab_catalog', get: function () { return labCatalog; }, set: function (v) { labCatalog = v; } },
    { key: 'settings', label: 'সেটিংস (সর্বোচ্চ ছাড়)', sheet: 'Settings', lsKey: 'erp_v15_settings', single: true, get: function () { return erpSettings; }, set: function (v) { erpSettings = v || { maxDiscountPercent: 10 }; } },
    { key: 'users', label: 'ব্যবহারকারী', sheet: 'Users', lsKey: 'erp_v16_users', get: function () { return erpUsers; }, set: function (v) { erpUsers = v || []; } },
    { key: 'auditLog', label: 'অডিট লগ', sheet: 'AuditLog', lsKey: 'erp_v15_audit_log', get: function () { return erpAuditLog; }, set: function (v) { erpAuditLog = v || []; } },
    { key: 'clinicBrand', label: 'ক্লিনিক তথ্য', sheet: 'ClinicInfo', lsKey: 'erp_v16_clinic_brand', single: true, get: function () { return clinicBrand; }, set: function (v) { clinicBrand = v; } }
];
function backupSafeRows(section) {
    var rows = section.get();
    if (section.single) return rows;
    return (rows || []).map(function (r) {
        if (!r || typeof r !== 'object') return r;
        var c = {};
        Object.keys(r).forEach(function (k) { if (k !== 'password' && k !== 'passwordHash' && k !== 'failedAttempts' && k !== 'lockedUntil') c[k] = r[k]; });
        return c;
    });
}
function backupFlatRow(r) {
    var o = {};
    Object.keys(r || {}).forEach(function (k) {
        var v = r[k];
        o[k] = (v !== null && typeof v === 'object') ? JSON.stringify(v) : (v == null ? '' : v);
    });
    return o;
}
function backupDataObject() {
    var sections = {};
    BACKUP_SECTIONS.forEach(function (s) { sections[s.key] = backupSafeRows(s); });
    return { app: 'smart-clinic-erp', version: 1, exportedAt: new Date().toISOString(), sections: sections };
}
function downloadBlobFile(filename, blob) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
}
function backupAlert(html) { var el = document.getElementById('backup-alert'); if (el) el.innerHTML = html; }
function backupRequireAdmin() {
    if (currentUserRole !== 'admin') { backupAlert('<div class="alert alert-danger py-2 small">✕ ব্যাকআপ শুধু অ্যাডমিন নিতে পারবে।</div>'); return false; }
    return true;
}
function backupJson() {
    if (!backupRequireAdmin()) return;
    var data = backupDataObject();
    downloadBlobFile('clinic-backup-' + todayStamp() + '.json', new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
    backupAlert('<div class="alert alert-success py-2 small">✓ JSON ব্যাকআপ নামানো হয়েছে — এই ফাইল দিয়েই রিস্টোর করা যাবে।</div>');
}
function backupCsv() {
    if (!backupRequireAdmin()) return;
    var lines = ['# Smart Clinic ERP Backup — ' + todayStamp(), '# রিস্টোর শুধু JSON ব্যাকআপ দিয়ে হয়'];
    BACKUP_SECTIONS.forEach(function (s) {
        var rows = s.single ? [backupSafeRows(s)] : backupSafeRows(s);
        lines.push('');
        lines.push('# Section: ' + s.key + ' (' + s.label + ')');
        if (!rows.length) { lines.push('# (খালি)'); return; }
        var flat = rows.map(backupFlatRow);
        var cols = [];
        flat.forEach(function (r) { Object.keys(r).forEach(function (k) { if (cols.indexOf(k) === -1) cols.push(k); }); });
        lines.push(cols.map(csvCell).join(','));
        flat.forEach(function (r) { lines.push(cols.map(function (c) { return csvCell(r[c] == null ? '' : r[c]); }).join(',')); });
    });
    downloadBlobFile('clinic-backup-' + todayStamp() + '.csv', new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
    backupAlert('<div class="alert alert-success py-2 small">✓ CSV ব্যাকআপ নামানো হয়েছে — সব তথ্য এক ফাইলে আছে। CSV দিয়ে রিস্টোর হয় না, রিস্টোরের জন্য JSON ব্যাকআপ নিন।</div>');
}
var __xlsxLoading = null;
function ensureXlsx() {
    if (window.XLSX) return Promise.resolve(window.XLSX);
    if (__xlsxLoading) return __xlsxLoading;
    __xlsxLoading = new Promise(function (resolve, reject) {
        var sc = document.createElement('script');
        sc.src = 'https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js';
        sc.onload = function () { resolve(window.XLSX || null); };
        sc.onerror = function () { reject(new Error('xlsx-load-failed')); };
        document.head.appendChild(sc);
        setTimeout(function () { if (!window.XLSX) reject(new Error('xlsx-load-timeout')); }, 20000);
    });
    __xlsxLoading.catch(function () { __xlsxLoading = null; });
    return __xlsxLoading;
}
async function backupExcel() {
    if (!backupRequireAdmin()) return;
    backupAlert('<div class="alert alert-info py-2 small">Excel তৈরি হচ্ছে…</div>');
    var XLSX;
    try { XLSX = await ensureXlsx(); } catch (e) { XLSX = null; }
    if (!XLSX) {
        backupAlert('<div class="alert alert-danger py-2 small">✕ Excel লাইব্রেরি লোড হয়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন, অথবা JSON/CSV ব্যাকআপ নিন।</div>');
        return;
    }
    var wb = XLSX.utils.book_new();
    BACKUP_SECTIONS.forEach(function (s) {
        var rows = s.single ? [backupSafeRows(s)] : backupSafeRows(s);
        var flat = rows.map(backupFlatRow);
        var ws = XLSX.utils.json_to_sheet(flat.length ? flat : [{}]);
        XLSX.utils.book_append_sheet(wb, ws, s.sheet);
    });
    XLSX.writeFile(wb, 'clinic-backup-' + todayStamp() + '.xlsx');
    backupAlert('<div class="alert alert-success py-2 small">✓ Excel ব্যাকআপ নামানো হয়েছে — প্রতি তথ্যের জন্য আলাদা শিট আছে। Excel দিয়ে রিস্টোর হয় না, রিস্টোরের জন্য JSON ব্যাকআপ নিন।</div>');
}
var __restoreData = null;
var __restoreRunning = false;
function onRestoreFilePicked(input) {
    var file = input && input.files && input.files[0];
    if (input) input.value = '';
    if (!file) return;
    if (!backupRequireAdmin()) return;
    if (file.size > 5 * 1024 * 1024) {
        backupAlert('<div class="alert alert-danger py-2 small">✕ ফাইলটি অনেক বড় (৫ MB-এর বেশি) — সঠিক ব্যাকআপ ফাইল দিন।</div>');
        return;
    }
    var reader = new FileReader();
    reader.onload = function () {
        var parsed, errMsg = '';
        try { parsed = JSON.parse(reader.result); } catch (e) { errMsg = 'ফাইলটি সঠিক JSON নয়।'; }
        if (!errMsg) errMsg = validateBackupData(parsed);
        if (errMsg) {
            backupAlert('<div class="alert alert-danger py-2 small">✕ ' + errMsg + ' কোনো ডাটা বদলানো হয়নি।</div>');
            return;
        }
        __restoreData = parsed;
        openRestoreModal(parsed);
    };
    reader.onerror = function () {
        backupAlert('<div class="alert alert-danger py-2 small">✕ ফাইলটি পড়া যায়নি — আবার চেষ্টা করুন।</div>');
    };
    reader.readAsText(file);
}
function validateBackupData(obj) {
    if (!obj || typeof obj !== 'object' || Array.isArray(obj)) return 'ফাইলটি সঠিক ব্যাকআপ ফরম্যাট নয়।';
    if (obj.app !== 'smart-clinic-erp') return 'এটি Smart Clinic-এর ব্যাকআপ ফাইল নয়।';
    if (!obj.sections || typeof obj.sections !== 'object') return 'ব্যাকআপে তথ্যের অংশ (sections) পাওয়া যায়নি।';
    var problems = [];
    BACKUP_SECTIONS.forEach(function (s) {
        var v = obj.sections[s.key];
        if (v === undefined) { if (s.key === 'prescriptions' || s.key === 'salaryPayments') return; problems.push(s.label); return; }
        if (s.single) { if (!v || typeof v !== 'object' || Array.isArray(v)) problems.push(s.label + ' (ভুল ধরন)'); return; }
        if (!Array.isArray(v)) { problems.push(s.label + ' (ভুল ধরন)'); return; }
        if (v.length > 5000) { problems.push(s.label + ' (অনেক বড়)'); return; }
        for (var i = 0; i < v.length; i++) { if (!v[i] || typeof v[i] !== 'object' || Array.isArray(v[i])) { problems.push(s.label + ' (ভুল তথ্য)'); break; } }
    });
    if (problems.length) return 'ব্যাকআপ ফাইলে সমস্যা আছে: ' + problems.join(', ') + '।';
    var badMeds = (obj.sections.medicines || []).filter(function (m) { return typeof m.name !== 'string' || !m.name.trim(); });
    if (badMeds.length) return 'ওষুধের তালিকায় নাম ছাড়া তথ্য আছে।';
    return '';
}
function openRestoreModal(parsed) {
    var modal = document.getElementById('restore-modal');
    var info = document.getElementById('restore-file-info');
    var errDiv = document.getElementById('restore-error');
    var pinInput = document.getElementById('restore-pin');
    if (errDiv) errDiv.innerHTML = '';
    if (pinInput) pinInput.value = '';
    if (info) {
        var parts = BACKUP_SECTIONS.map(function (s) {
            var v = parsed.sections[s.key];
            return s.label + ': ' + (s.single ? 1 : (v ? v.length : 0));
        });
        info.innerHTML = '<strong>ব্যাকআপের তারিখ:</strong> ' + (parsed.exportedAt || '—') + '<br>' + parts.join(' • ');
    }
    if (modal) modal.style.display = 'flex';
    if (pinInput) pinInput.focus();
}
function cancelRestore() {
    var modal = document.getElementById('restore-modal');
    var errDiv = document.getElementById('restore-error');
    var pinInput = document.getElementById('restore-pin');
    if (modal) modal.style.display = 'none';
    if (errDiv) errDiv.innerHTML = '';
    if (pinInput) pinInput.value = '';
    __restoreData = null;
}
function applyBackupSections(sections) {
    BACKUP_SECTIONS.forEach(function (s) {
        var v = sections[s.key];
        if (s.single) { s.set(v); return; }
        var arr = Array.isArray(v) ? v.slice() : [];
        if (s.key === 'medicines') arr.forEach(normalizeMedicine);
        if (s.key === 'doctors') {
            arr.forEach(function (d) {
                if (!d) return;
                var cur = doctors.find(function (x) { return x && x.id === d.id; });
                if (cur && cur.password) d.password = cur.password;
                else delete d.password;
            });
        }
        s.set(arr);
    });
}
async function erpVerifyRestored(sections) {
    try {
        var r = await fetch('api.php?action=load', { cache: 'no-store' });
        var j = await r.json();
        if (!j || j.status !== 'success' || !j.state) return false;
        var ok = true;
        BACKUP_SECTIONS.forEach(function (s) {
            if (s.single) return;
            var raw = j.state[s.lsKey];
            if (typeof raw !== 'string') { ok = false; return; }
            var arr;
            try { arr = JSON.parse(raw); } catch (e) { ok = false; return; }
            if (!Array.isArray(arr) || arr.length !== (sections[s.key] || []).length) ok = false;
        });
        return ok;
    } catch (e) { return false; }
}
// ---- v5.3.2: রিস্টোরের একমাত্র সার্ভার সেভ — একবার চেষ্টা, ব্যর্থ হলে একবার পুনরায় (কখনো throw করে না) ----
async function erpRestoreSaveOnce(state) {
    try {
        var r = await fetch('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(state) });
        var j = await r.json();
        return (j && j.status === 'success') ? j : null;
    } catch (e) { return null; }
}
async function confirmRestore(e) {
    if (e) e.preventDefault();
    if (__restoreRunning) return;
    if (currentUserRole !== 'admin') return;
    var pinInput = document.getElementById('restore-pin');
    var pin = pinInput ? pinInput.value : '';
    var errDiv = document.getElementById('restore-error');
    function showErr(html) { if (errDiv) errDiv.innerHTML = html; }
    if (!pin) return;
    if (!__restoreData) { showErr('<div class="alert alert-danger py-2 small">✕ ব্যাকআপ ফাইল পাওয়া যায়নি — আবার ফাইল দিন।</div>'); return; }
    // v5.3.17: অ্যাডমিন পাসওয়ার্ড সার্ভারে যাচাই হয় (login) — ব্রাউজারে hash মেলানো হয় না।
    var loginOk = false;
    try {
        var lr0 = await fetch('api.php?action=login', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ department: 'admin', name: 'admin', password: pin }) });
        var lj0 = await lr0.json();
        loginOk = !!(lj0 && lj0.status === 'success');
    } catch (e2) { loginOk = false; }
    if (!loginOk) {
        showErr('<div class="alert alert-danger py-2 small">✕ অ্যাডমিন পাসওয়ার্ড সঠিক নয় — কোনো ডাটা বদলানো হয়নি। আবার চেষ্টা করুন।</div>');
        if (pinInput) { pinInput.value = ''; pinInput.focus(); }
        return;
    }
    __restoreRunning = true;
    if (errDiv) errDiv.innerHTML = '';
    var resetDone = false;
    var appliedLocal = false;
    try {
        // শুরুতে বাকি থাকা বাসি সেভ বাতিল (আগের মতো) — তবে আসল race ধাপ ৩-এর saveState()-এ, তাই সেখানেও বাতিল করা হবে
        if (window.__erpCancelPending) window.__erpCancelPending();
        // ধাপ ১: সার্ভার থেকে বর্তমান প্রজন্ম জেনে পাসওয়ার্ড সংরক্ষণ (এখানে ব্যর্থ হলে এখনো কিছু বদলায়নি)
        var j1 = null;
        try {
            var r1 = await fetch('api.php?action=load', { cache: 'no-store' });
            j1 = await r1.json();
        } catch (e1) { j1 = null; }
        if (!j1 || j1.status !== 'success') {
            showErr('<div class="alert alert-danger py-2 small">✕ ধাপ ১: সার্ভার থেকে তথ্য পাওয়া যায়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন। কোনো ডাটা বদলানো হয়নি।</div>');
            __restoreRunning = false;
            return;
        }
        // v5.3.19: লোডের জবাব থেকে gen বসানো হতো (state না বসিয়ে) — তুলে
        // দেওয়া হয়েছে। gen শুধু রিসেটের জবাব (ধাপ ২) থেকে নেওয়া হয়,
        // স্পষ্ট সেভের (ধাপ ৪) সাথে। (v5.3.17: পাসওয়ার্ড আর সেভ দিয়ে
        // পাঠানো হয় না — লগইনেই যাচাই হয়ে গেছে।)
        // ধাপ ২: সার্ভারে পুরনো ডাটা রিসেট (PIN দিয়ে) — সার্ভার না মানলে ভুল PIN, নেটওয়ার্ক ছিঁড়লে অনিশ্চিত
        var j2 = null;
        try {
            var r2 = await fetch('api.php?action=reset', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ password: pin }) });
            j2 = await r2.json();
        } catch (e2a) { j2 = null; }
        if (j2 === null) {
            showErr('<div class="alert alert-danger py-2 small">✕ ধাপ ২: সার্ভারের সাথে যোগাযোগ হয়নি — রিসেট হয়েছে কি না নিশ্চিত নয়, ইন্টারনেট চেক করে আবার চেষ্টা করুন।</div>');
            __restoreRunning = false;
            return;
        }
        if (!j2 || j2.status !== 'success') {
            showErr('<div class="alert alert-danger py-2 small">✕ অ্যাডমিন পাসওয়ার্ড সঠিক নয় — কোনো ডাটা বদলানো হয়নি।</div>');
            if (pinInput) { pinInput.value = ''; pinInput.focus(); }
            __restoreRunning = false;
            return;
        }
        if (j2.gen) window.__erpGen = j2.gen;
        resetDone = true;
        var resetAt = String(Date.now());
        try { localStorage.setItem('erp_reset_at', resetAt); } catch (e1) {}
        // ধাপ ৩: ব্যাকআপ লোকালে বসানো, তারপর saveState()-এর নতুন বিলম্বিত সিঙ্ক বাতিল — ধাপ ৪-এর স্পষ্ট সেভই হবে একমাত্র সার্ভার লেখা
        applyBackupSections(__restoreData.sections);
        saveState();
        appliedLocal = true;
        if (window.__erpCancelPending) window.__erpCancelPending();
        // ধাপ ৪: একমাত্র স্পষ্ট সেভ — ব্যর্থ হলে ৬০০ মি.সে. পরে একবার আবার চেষ্টা, তারপর যাচাইয়ের সিদ্ধান্ত
        var state = {};
        BACKUP_SECTIONS.forEach(function (s) {
            state[s.lsKey] = JSON.stringify(__restoreData.sections[s.key] === undefined ? (s.single ? {} : []) : __restoreData.sections[s.key]);
        });
        state.erp_reset_at = resetAt;
        if (window.__erpGen) state.erp_reset_gen = window.__erpGen;
        var saved = await erpRestoreSaveOnce(state);
        if (!saved) {
            await new Promise(function (res) { setTimeout(res, 600); });
            saved = await erpRestoreSaveOnce(state);
        }
        // ধাপ ৫: যাচাই-ই সিদ্ধান্ত নেবে — মাঝের সেভ ব্যর্থ হলেও যাচাই পাস করলে সফল
        var ok = await erpVerifyRestored(__restoreData.sections);
        if (ok) {
            backupAlert('<div class="alert alert-success py-2 small">✓ ব্যাকআপ রিস্টোর হয়েছে।</div>');
            setTimeout(function () { location.reload(); }, 700);
            return;
        }
        showErr('<div class="alert alert-danger py-2 small">✕ সার্ভারে রিস্টোর যাচাই হয়নি — এই ব্রাউজারে রিস্টোর করা ডাটা আছে, কিন্তু সার্ভারে নিশ্চিত করা যায়নি। ইন্টারনেট চেক করে <button type="button" class="btn btn-sm btn-outline-danger ms-1" onclick="confirmRestore(event)">আবার চেষ্টা করুন</button></div>');
        __restoreRunning = false;
    } catch (e2) {
        if (resetDone || appliedLocal) {
            showErr('<div class="alert alert-danger py-2 small">✕ রিস্টোরের সময় সার্ভারের সাথে যোগাযোগ বিচ্ছিন্ন হয়েছে — এই ব্রাউজারে রিস্টোর করা ডাটা আছে, সার্ভারে যাচাই হয়নি। ইন্টারনেট চেক করে <button type="button" class="btn btn-sm btn-outline-danger ms-1" onclick="confirmRestore(event)">আবার চেষ্টা করুন</button></div>');
        } else {
            showErr('<div class="alert alert-danger py-2 small">✕ সার্ভারের সাথে যোগাযোগ হয়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন।</div>');
        }
        __restoreRunning = false;
    }
}
// v5.3.7 (ex-v5.3.5): PIN দেখা + পরিবর্তন (Password & Roles ট্যাব)।
// PIN শুধু SHA-256 হ্যাশ হিসেবে রাখা হয় — প্লেইন PIN কোথাও সেভ করা হয় না।
// চোখ 👁️ চাপলে হ্যাশের সাথে 0000–9999 মিলিয়ে আসল ৪ সংখ্যার PIN বের করা হয়
// (PIN ৪ সংখ্যার বলেই এটা সম্ভব; হ্যাশের ফরম্যাট বদলানো হয়নি)।
// ৪ সংখ্যার সংখ্যা-PIN না হলে (যেমন ডাক্তারের পুরনো 'doc1') দেখানো যায় না।
// v5.3.17: পাসওয়ার্ড আর কোথাও দেখানো যায় না — সার্ভারে hash থাকে, ব্রাউজারে
// আসে না। পুরনো erpRevealPin (৪ সংখ্যার PIN brute-force) মুছে ফেলা হয়েছে।
// v5.3.17: অ্যাডমিন নিজের পাসওয়ার্ড বদলায় (বর্তমান পাসওয়ার্ড লাগে) —
// api.php?action=change-password। রোল-PIN বদলানোর ব্যবস্থা আর নেই।
async function erpSaveAdminPassword() {
    var al = document.getElementById('password-save-alert');
    function err(msg) { if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ' + msg + '</div>'; }
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') { err('শুধু অ্যাডমিন পাসওয়ার্ড পরিবর্তন করতে পারে।'); return; }
    var curEl = document.getElementById('pin-cur-admin');
    var newEl = document.getElementById('pin-new-admin');
    var conEl = document.getElementById('pin-confirm-admin');
    var cur = curEl ? (curEl.value || '').trim() : '';
    var np = newEl ? (newEl.value || '').trim() : '';
    var cp = conEl ? (conEl.value || '').trim() : '';
    if (!cur) { err('বর্তমান অ্যাডমিন পাসওয়ার্ড দিন।'); return; }
    if (!np) { err('নতুন পাসওয়ার্ড দিন।'); return; }
    if (np.length < 6) { err('নতুন পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।'); return; }
    if (np !== cp) { err('নতুন পাসওয়ার্ড দুইবার একই হয়নি — আবার দিন।'); return; }
    var j = null;
    try {
        var r = await fetch('api.php?action=change-password', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ currentPassword: cur, newPassword: np }) });
        j = await r.json();
    } catch (e) { j = null; }
    if (!j || j.status !== 'success') {
        err((j && j.message) ? j.message : 'সার্ভারের সাথে যোগাযোগ হয়নি — আবার চেষ্টা করুন।');
        return;
    }
    if (curEl) curEl.value = ''; if (newEl) newEl.value = ''; if (conEl) conEl.value = '';
    if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ অ্যাডমিন পাসওয়ার্ড আপডেট হয়েছে।</div>';
    erpAddAuditLog('পাসওয়ার্ড পরিবর্তন', 'অ্যাডমিন');
    saveState();
}

// ---- v5.3.17: ব্যবহারকারী ব্যবস্থাপনা (শুধু অ্যাডমিন) ----
var erpDeptLabels = { admin: 'অ্যাডমিন', doctor: 'ডাক্তার', lab: 'ল্যাব', pharmacy: 'ফার্মেসি', reception: 'রিসেপশন' };
function renderUserManagement() {
    var body = document.getElementById('erp-users-body');
    if (!body) return;
    var list = (typeof erpUsers !== 'undefined' && Array.isArray(erpUsers)) ? erpUsers : [];
    var staff = list.filter(function (u) { return u && (u.department || '') !== 'admin'; });
    if (!staff.length) {
        body.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-2">এখনো কোনো ব্যবহারকারী যোগ হয়নি — নিচের ফরম থেকে যোগ করুন।</td></tr>';
        return;
    }
    body.innerHTML = staff.map(function (u) {
        var locked = u.locked ? ' <span class="badge bg-warning text-dark">🔒 লক</span>' : '';
        var activeBadge = u.active ? '<span class="badge bg-success">সক্রিয়</span>' : '<span class="badge bg-secondary">নিষ্ক্রিয়</span>';
        var toggleBtn = u.active
            ? '<button type="button" class="btn btn-sm btn-outline-danger py-0" onclick="erpSetUserActive(this, \'' + u.id + '\', false)">নিষ্ক্রিয় করুন</button>'
            : '<button type="button" class="btn btn-sm btn-outline-success py-0" onclick="erpSetUserActive(this, \'' + u.id + '\', true)">সক্রিয় করুন</button>';
        return '<tr><td><strong>' + String(u.name || '') + '</strong>' + locked + '</td>'
            + '<td>' + (erpDeptLabels[u.department] || u.department || '') + '</td>'
            + '<td>' + activeBadge + '</td>'
            + '<td class="text-end"><div class="d-flex gap-1 justify-content-end flex-wrap">'
            + '<button type="button" class="btn btn-sm btn-outline-primary py-0" onclick="erpShowUserResetForm(\'' + u.id + '\')">পাসওয়ার্ড রিসেট</button>'
            + toggleBtn + '</div>'
            + '<div id="user-reset-' + u.id + '" class="mt-2" style="display:none;"></div></td></tr>';
    }).join('');
}
async function erpAddUser() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var al = document.getElementById('user-manage-alert');
    function err(msg) { if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ' + msg + '</div>'; }
    var nameEl = document.getElementById('new-user-name');
    var deptEl = document.getElementById('new-user-dept');
    var passEl = document.getElementById('new-user-password');
    var name = nameEl ? (nameEl.value || '').trim() : '';
    var dept = deptEl ? deptEl.value : '';
    var pw = passEl ? (passEl.value || '').trim() : '';
    if (!name) { err('নাম দিন।'); return; }
    if (!dept) { err('ডিপার্টমেন্ট বেছে নিন।'); return; }
    if (!pw || pw.length < 6) { err('পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।'); return; }
    var j = null;
    try {
        var r = await fetch('api.php?action=add-user', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ name: name, department: dept, password: pw }) });
        j = await r.json();
    } catch (e) { j = null; }
    if (!j || j.status !== 'success') {
        err((j && j.message) ? j.message : 'সার্ভারের সাথে যোগাযোগ হয়নি — আবার চেষ্টা করুন।');
        return;
    }
    if (nameEl) nameEl.value = ''; if (passEl) passEl.value = '';
    if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ "' + name + '" যোগ হয়েছে — তাকে তার পাসওয়ার্ড জানিয়ে দিন।</div>';
    erpAddAuditLog('ব্যবহারকারী যোগ', name + ' (' + (erpDeptLabels[dept] || dept) + ')');
    saveState();
    if (window.erpLoadFromServer) window.erpLoadFromServer();
}
async function erpSetUserActive(btn, userId, active) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    // দুই ধাপে নিশ্চিত: প্রথম চাপে "নিশ্চিত?" দেখায়, দ্বিতীয় চাপে কাজ হয়।
    if (btn && btn.getAttribute('data-confirm') !== '1') {
        btn.setAttribute('data-confirm', '1');
        btn.innerText = 'নিশ্চিত?';
        setTimeout(function () { if (btn) { btn.removeAttribute('data-confirm'); renderUserManagement(); } }, 4000);
        return;
    }
    var j = null;
    try {
        var r = await fetch('api.php?action=set-user-active', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ userId: userId, active: active }) });
        j = await r.json();
    } catch (e) { j = null; }
    var al = document.getElementById('user-manage-alert');
    if (!j || j.status !== 'success') {
        if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ' + ((j && j.message) ? j.message : 'সার্ভারের সাথে যোগাযোগ হয়নি।') + '</div>';
        return;
    }
    var u = (erpUsers || []).find(function (x) { return String(x.id) === String(userId); });
    erpAddAuditLog(active ? 'ব্যবহারকারী সক্রিয়' : 'ব্যবহারকারী নিষ্ক্রিয়', (u ? u.name : userId) + (u ? ' (' + (erpDeptLabels[u.department] || u.department) + ')' : ''));
    saveState();
    if (window.erpLoadFromServer) window.erpLoadFromServer();
}
function erpShowUserResetForm(userId) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var box = document.getElementById('user-reset-' + userId);
    if (!box) return;
    box.innerHTML = '<div class="d-flex gap-1"><input type="password" id="user-reset-pw-' + userId + '" class="form-control form-control-sm fw-bold text-center" placeholder="নতুন পাসওয়ার্ড (কমপক্ষে ৬ অক্ষর)" autocomplete="new-password">'
        + '<button type="button" class="btn btn-sm btn-primary py-0" onclick="erpResetUserPassword(\'' + userId + '\')">✓ সেভ</button>'
        + '<button type="button" class="btn btn-sm btn-outline-secondary py-0" onclick="erpCancelUserResetForm(\'' + userId + '\')">বাতিল</button></div>'
        + '<small class="text-muted d-block mt-1">নতুন পাসওয়ার্ড তাকে জানিয়ে দিন — প্রথম লগইনের পর নিজে বদলে নেবে।</small>';
    box.style.display = 'block';
}
function erpCancelUserResetForm(userId) {
    var box = document.getElementById('user-reset-' + userId);
    if (box) { box.innerHTML = ''; box.style.display = 'none'; }
}
async function erpResetUserPassword(userId) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var al = document.getElementById('user-manage-alert');
    function err(msg) { if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ' + msg + '</div>'; }
    var pwEl = document.getElementById('user-reset-pw-' + userId);
    var np = pwEl ? (pwEl.value || '').trim() : '';
    if (!np || np.length < 6) { err('নতুন পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে।'); return; }
    var j = null;
    try {
        var r = await fetch('api.php?action=reset-user-password', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ userId: userId, newPassword: np }) });
        j = await r.json();
    } catch (e) { j = null; }
    if (!j || j.status !== 'success') {
        err((j && j.message) ? j.message : 'সার্ভারের সাথে যোগাযোগ হয়নি — আবার চেষ্টা করুন।');
        return;
    }
    erpCancelUserResetForm(userId);
    var u = (erpUsers || []).find(function (x) { return String(x.id) === String(userId); });
    if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ পাসওয়ার্ড রিসেট হয়েছে — নতুন পাসওয়ার্ড তাকে জানিয়ে দিন।</div>';
    erpAddAuditLog('পাসওয়ার্ড রিসেট', (u ? u.name : userId));
    saveState();
}

let patients = JSON.parse(localStorage.getItem('erp_v15_patients')) || erpSeedOrEmpty([
    { date: '2026-11-19', serial: 'IPD-01', uid: 'P-10421', name: 'Md. Rafiqul Islam', phone: '01711223344', age: 42, gender: 'Male', blood: 'B+', doctor: 'Dr. Mahmudul Hasan (MBBS, FCPS)', room: 'Cabin-101 (AC)', bedId: 101, status: 'Admitted', bookingType: 'Cabin Admit', invoice: 'INV-101', method: 'Cash', paid: 1000 },
    { date: '2026-11-19', serial: 'OPD-02', uid: 'P-10422', name: 'Kamrul Hasan', phone: '01819887766', age: 31, gender: 'Male', blood: 'O+', doctor: 'Dr. Mahmudul Hasan (MBBS, FCPS)', room: 'OPD ভিজিট', bedId: null, status: 'OPD', bookingType: 'Walk-in', invoice: 'INV-102', method: 'Cash', paid: 700 },
    { date: '2026-11-19', serial: 'IPD-03', uid: 'P-10423', name: 'Fatema Begum', phone: '01912345678', age: 29, gender: 'Female', blood: 'A+', doctor: 'Dr. Nusrat Jahan (MBBS, DGO)', room: 'Cabin-201 (Non-AC)', bedId: 201, status: 'Admitted', bookingType: 'Cabin Admit', invoice: 'INV-103', method: 'bKash', paid: 500 },
    { date: '2026-11-18', serial: 'IPD-04', uid: 'P-10424', name: 'Abdul Karim', phone: '01611554433', age: 55, gender: 'Male', blood: 'B+', doctor: 'Dr. Saiful Islam (MBBS, MS)', room: 'Cabin-301 (AC)', bedId: 301, status: 'Admitted', bookingType: 'Cabin Admit', invoice: 'INV-104', method: 'Nagad', paid: 1500 },
    { date: '2026-11-19', serial: 'PHN-05', uid: 'P-10425', name: 'Shahidul Alam', phone: '01755667788', age: 48, gender: 'Male', blood: 'A+', doctor: 'Dr. Mahmudul Hasan (MBBS, FCPS)', room: 'ফোন সিরিয়াল', bedId: null, status: 'Phone Booked', bookingType: 'Phone', invoice: 'INV-105', method: 'Phone Booking (Pay at Counter)', paid: 0, visitFeeDue: 700 }
]);

let dischargedHistory = JSON.parse(localStorage.getItem('erp_v15_discharged')) || erpSeedOrEmpty([
    { disNo: 'DIS-801', patient: 'Salma Khatun', cabin: 'Cabin-401 (AC)', days: 3, totalCleared: 7500, method: 'Cash', date: '2026-11-18' }
]);

let doctorPayouts = JSON.parse(localStorage.getItem('erp_v15_doc_payouts')) || erpSeedOrEmpty([
    { date: '2026-11-19', voucher: 'DOC-901', doctor: 'Dr. Mahmudul Hasan (MBBS, FCPS)', patientCount: 20, amount: 10000, method: 'Cash', note: '২০ জন রোগীর কমিশন' },
    { date: '2026-11-19', voucher: 'DOC-902', doctor: 'Dr. Nusrat Jahan (MBBS, DGO)', patientCount: 15, amount: 7500, method: 'bKash', note: '১৫ জন রোগীর কমিশন' }
]);

let staffMembers = JSON.parse(localStorage.getItem('erp_v16_staff_salaries')) || erpSeedOrEmpty([
    { id: 1, name: 'সিস্টার রাহিমা আক্তার', role: 'সিনিয়র নার্স', salary: 12000, paid: 6000, date: '2026-11-19' },
    { id: 2, name: 'মোঃ তানভীর হোসেন', role: 'ল্যাব টেকনিশিয়ান', salary: 10000, paid: 5000, date: '2026-11-19' },
    { id: 3, name: 'শারমিন সুলতানা', role: 'রিসেপশনিস্ট', salary: 8500, paid: 4000, date: '2026-11-19' },
    { id: 4, name: 'মোঃ জাহিদুল ইসলাম', role: 'ফার্মাসিস্ট', salary: 9500, paid: 0, date: '2026-11-19' }
]);

let otherExpenses = JSON.parse(localStorage.getItem('erp_v16_other_expenses')) || erpSeedOrEmpty([
    { id: 1, date: '2026-11-19', voucher: 'EXP-101', category: 'বিদ্যুৎ, গ্যাস ও জেনারেটর বিল', note: 'জেনারেটর ফুয়েল ও বিদ্যুৎ বিল', amount: 2500 },
    { id: 2, date: '2026-11-19', voucher: 'EXP-102', category: 'ল্যাব রিএজেন্ট ও মেশিনারি প্রজেক্ট', note: 'CBC ও ব্লাড সুগার স্ট্রিপ ক্রয়', amount: 1850 }
]);

// v5.3.26: ব্যয়ের নিজের খাত (অ্যাডমিন-শুধু) — [{name}]। সার্ভারে erp_v15_expense_categories।
let expenseCategories = JSON.parse(localStorage.getItem('erp_v15_expense_categories')) || erpSeedOrEmpty([]);

// v5.3.27: বেতনের নিজের পদ (অ্যাডমিন-শুধু) — [{name}]। সার্ভারে erp_v15_salary_positions।
let salaryPositions = JSON.parse(localStorage.getItem('erp_v15_salary_positions')) || erpSeedOrEmpty([]);

// v5.3.30: প্যাথোলজি (LIS) ফরম্যাট — ৫৩টি টেস্ট (আগের ১১টি + ফাইলের ৪২টি নতুন)।
// নতুন টেস্টের ফি সাভার-স্ট্যান্ডার্ড শুরুর দাম (ব্যবহারকারী ঠিক করে দিয়েছেন) —
// অ্যাডমিন টেস্ট তালিকা থেকে পরে যেকোনো দাম বদলাতে পারে। CBC-র ১৪টি প্যারামিটার
// ফাইলে ছিল না — স্ট্যান্ডার্ড রেফারেন্স রেঞ্জ বসানো হয়েছে, অ্যাডমিন ফরম্যাট
// এডিট থেকে শোধরাতে পারে। Lipase-র নরমাল 13-60 (ফাইলের 28-100 Amylase-র
// কপি-পেস্ট সন্দেহে); Progesterone-র ইউনিট ng/ml (ফাইলে mg/ml লেখা)।
// সার্ভারে পুরনো ক্যাটালগে params না থাকলেও এই seed-ই সোর্স অফ ট্রুথ —
// labTestParams()/labTestDept() id (তারপর নাম) মিলিয়ে এখান থেকে নেয়।
var ERP_LAB_DEPTS = { biochem: 'বায়োকেমিস্ট্রি', hema: 'হেমাটোলজি', sero: 'সেরোলজি', hormone: 'হরমোন ও ইমিউনোলজি', micro: 'মাইক্রোবায়োলজি', urine: 'ইউরিন', semen: 'সিমেন', mt: 'ম্যানটক্স', bloodbank: 'ব্লাড ব্যাংক', imaging: 'ইমেজিং' };
// v5.3.30: বিভাগের ক্রম (ড্রপডাউন optgroup + তালিকার সেকশন হেডারে একই ক্রম)।
var ERP_LAB_DEPT_ORDER = ['biochem', 'hema', 'sero', 'hormone', 'micro', 'urine', 'semen', 'mt', 'bloodbank', 'imaging'];
// v5.3.30: অ্যান্টিবায়োগ্রাম প্যানেল — ৩৯টি অ্যান্টিবায়োটিক (ফাইলের বানান শোধরানো)।
// কোড-কনস্ট্যান্ট মাত্র — সার্ভারে কোনো নতুন key নেই, তাই api.php ছোঁয়া হয়নি।
var ERP_LAB_ANTIBIOTICS = ['Amikacin', 'Ciprofloxacin', 'Norfloxacin', 'Ampicillin', 'Cotrimoxazole', 'Linezolid', 'Amoxiclav', 'Cefoxitin', 'Levofloxacin', 'Azithromycin', 'Colistin', 'Oxacillin', 'Aztreonam', 'Clindamycin', 'Pefloxacin', 'Carbenicillin', 'Doxycycline', 'Penicillin', 'Cefotaxime', 'Fusidic Acid', 'Piperacillin', 'Cefixime', 'Gentamicin', 'Rifampicin', 'Ceftazidime', 'Imipenem', 'Streptomycin', 'Ceftriaxone', 'Methicillin', 'Sulfamethoxazole', 'Cefuroxime', 'Meropenem', 'Tetracycline', 'Cephradine', 'Nalidixic acid', 'Tigecycline', 'Cefepime', 'Nitrofurantoin', 'Vancomycin'];
// v5.3.30: Cross Match নোট (ফাইলের নির্দেশনা — রেজাল্ট নয়, ট্রান্সফিউশন নির্দেশনা)।
var ERP_LAB_CROSSMATCH_NOTE = 'Transfusion rate: first 10 min 5 drops/min, next 10 min 10 drops/min, next 10 min 15 drops/min, then 20-25 drops/min. If reaction occurs: stop transfusion, Inj. Phenarex 1 amp I/M stat, Inj. Dexamin 1 amp I/V stat, call the duty doctor.';
var ERP_LAB_FORMAT_SEED = [
    { id: 1, name: 'CBC with ESR', fee: 600, defaultResult: 'Hb: 14.2 g/dL, WBC: 7,500 /cumm, ESR: 15 mm', dept: 'hema', type: 'table', params: [{ key: 'hb', label: 'Hb', unit: 'g/dL', normal: 'M: 13.0-17.0; F: 12.0-15.0' }, { key: 'tlc', label: 'Total WBC (TLC)', unit: '/cumm', normal: '4000-11000' }, { key: 'neut', label: 'Neutrophil', unit: '%', normal: '40-75' }, { key: 'lymph', label: 'Lymphocyte', unit: '%', normal: '20-45' }, { key: 'mono', label: 'Monocyte', unit: '%', normal: '2-10' }, { key: 'eos', label: 'Eosinophil', unit: '%', normal: '1-6' }, { key: 'baso', label: 'Basophil', unit: '%', normal: '0-1' }, { key: 'rbc', label: 'RBC', unit: 'million/cumm', normal: 'M: 4.5-5.5; F: 3.8-4.8' }, { key: 'hct', label: 'HCT (PCV)', unit: '%', normal: 'M: 38-50; F: 34-44' }, { key: 'mcv', label: 'MCV', unit: 'fL', normal: '80-100' }, { key: 'mch', label: 'MCH', unit: 'pg', normal: '27-34' }, { key: 'mchc', label: 'MCHC', unit: 'g/dL', normal: '32-36' }, { key: 'plt', label: 'Platelet', unit: '/cumm', normal: '150000-450000' }, { key: 'esr', label: 'ESR', unit: 'mm/hr', normal: 'M: 0-15; F: 0-20' }] },
    { id: 2, name: 'RBS (Random Blood Sugar)', fee: 200, defaultResult: '6.4 mmol/L (Normal: 4.4-7.8)', dept: 'biochem', type: 'table', params: [{ key: 'rbs', label: 'RBS', unit: 'mmol/l', normal: '4.4-7.8' }] },
    { id: 3, name: 'FBS & 2HABF', fee: 350, defaultResult: 'FBS: 5.4 mmol/L, 2HABF: 7.1 mmol/L', dept: 'biochem', type: 'table', params: [{ key: 'fbs', label: 'Fasting Blood Sugar', unit: 'mmol/l', normal: '4.2-6.4' }, { key: 'abf', label: '2hrs After Breakfast', unit: 'mmol/l', normal: '4.4-7.8' }] },
    { id: 4, name: 'Lipid Profile (Fasting)', fee: 1000, defaultResult: 'Cholesterol: 185 mg/dL, TG: 140 mg/dL', dept: 'biochem', type: 'table', params: [{ key: 'chol', label: 'S. Cholesterol', unit: 'mg/dl', normal: 'Up to 200' }, { key: 'hdl', label: 'S. HDL Cholesterol', unit: 'mg/dl', normal: 'Up to 40' }, { key: 'ldl', label: 'S. LDL Cholesterol', unit: 'mg/dl', normal: 'Up to 150' }, { key: 'tg', label: 'S. Triglyceride', unit: 'mg/dl', normal: '15-199' }] },
    { id: 5, name: 'Serum Creatinine', fee: 350, defaultResult: '0.9 mg/dL (Normal: 0.6-1.2)', dept: 'biochem', type: 'table', params: [{ key: 'creat', label: 'S. Creatinine', unit: 'mg/dl', normal: 'M: 0.7-1.4; F: 0.7-1.2' }] },
    { id: 6, name: 'SGPT / ALT', fee: 400, defaultResult: '28 U/L (Normal: 10-40)', dept: 'biochem', type: 'table', params: [{ key: 'sgpt', label: 'S. GPT (ALT)', unit: 'U/L', normal: '30-65' }, { key: 'sgot', label: 'S. GOT (AST)', unit: 'U/L', normal: '15-37' }] },
    { id: 7, name: 'Urine R/E', fee: 250, defaultResult: 'Pus Cells: 1-2/HPF, Albumin: Nil', dept: 'urine', type: 'table', params: [{ key: 'color', label: 'Color', unit: '', normal: 'Straw' }, { key: 'appearance', label: 'Appearance', unit: '', normal: 'Clear' }, { key: 'sediment', label: 'Sediment', unit: '', normal: 'Nil' }, { key: 'spgr', label: 'Specific Gravity', unit: '', normal: '—' }, { key: 'reaction', label: 'Reaction', unit: '', normal: 'Acidic' }, { key: 'albumin', label: 'Albumin', unit: '', normal: 'Nil' }, { key: 'sugar', label: 'Sugar', unit: '', normal: 'Nil' }, { key: 'epi', label: 'Epithelial cells', unit: '/HPF', normal: '2-4' }, { key: 'pus', label: 'Pus cells', unit: '/HPF', normal: '1-3' }, { key: 'rbc', label: 'R.B.C', unit: '/HPF', normal: 'Nil' }, { key: 'puscast', label: 'Pus cast', unit: '', normal: 'Nil' }, { key: 'wbccast', label: 'WBC cast', unit: '', normal: 'Nil' }, { key: 'grancast', label: 'Granular cast', unit: '', normal: 'Nil' }, { key: 'cellcast', label: 'Cellular cast', unit: '', normal: 'Nil' }, { key: 'urates', label: 'Urates', unit: '', normal: 'Nil' }, { key: 'caox', label: 'Cal. Oxalate', unit: '', normal: 'Nil' }, { key: 'tripphos', label: 'Triple Phosphate', unit: '', normal: 'Nil' }, { key: 'exphos', label: 'Ex. Phosphate', unit: '', normal: 'Nil' }] },
    { id: 8, name: 'HBsAg Screening', fee: 500, defaultResult: 'Negative (Non-Reactive)', dept: 'sero', type: 'table', params: [{ key: 'hbsag', label: 'HBsAg (ICT)', unit: '', normal: 'Negative' }] },
    { id: 9, name: 'USG of Whole Abdomen', fee: 1200, defaultResult: 'Normal study of liver, GB & kidneys', dept: 'imaging', type: 'table' },
    { id: 10, name: 'Digital X-Ray Chest P/A', fee: 500, defaultResult: 'Both lung fields clear', dept: 'imaging', type: 'table' },
    { id: 11, name: 'ECG 12 Channel', fee: 400, defaultResult: 'Normal Sinus Rhythm', dept: 'imaging', type: 'table' },
    { id: 12, name: 'S. Electrolytes', fee: 800, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'na', label: 'Sodium', unit: 'mmol/l', normal: '135-148' }, { key: 'k', label: 'Potassium', unit: 'mmol/l', normal: '3.5-5.3' }, { key: 'cl', label: 'Chloride', unit: 'mmol/l', normal: '96-108' }] },
    { id: 13, name: 'B. Urea', fee: 300, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'urea', label: 'B. Urea', unit: 'mg/dl', normal: '10-50' }] },
    { id: 14, name: 'S. Bilirubin', fee: 400, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'bili', label: 'S. Bilirubin', unit: 'mg/dl', normal: 'Adult: up to 1.1' }] },
    { id: 15, name: 'S. GOT (AST)', fee: 400, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'got', label: 'S. GOT (AST)', unit: 'U/L', normal: '15-37' }] },
    { id: 16, name: 'Alkaline Phosphatase', fee: 400, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'alp', label: 'Alkaline Phosphatase', unit: 'U/L', normal: '50-136' }] },
    { id: 17, name: 'S. Uric Acid', fee: 400, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'uric', label: 'S. Uric Acid', unit: 'mg/dl', normal: 'M: 3.4-7.0; F: 2.5-6.0' }] },
    { id: 18, name: 'S. Albumin', fee: 400, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'alb', label: 'S. Albumin', unit: 'g/dl', normal: '3.8-5.1' }] },
    { id: 19, name: 'S. Calcium', fee: 500, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'ca', label: 'S. Calcium', unit: 'mg/dl', normal: 'Adult (>12y): 8.4-10.2' }] },
    { id: 20, name: 'S. Amylase', fee: 800, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'amy', label: 'S. Amylase', unit: 'U/L', normal: '28-100' }] },
    { id: 21, name: 'S. Lipase', fee: 800, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'lip', label: 'S. Lipase', unit: 'U/L', normal: '13-60' }] },
    { id: 22, name: 'Albumin Creatinine Ratio (ACR)', fee: 1000, defaultResult: 'Normal Study', dept: 'biochem', type: 'table', params: [{ key: 'microalb', label: 'Microalbumin, Urine', unit: 'mg/l', normal: '<20.0' }, { key: 'ucreat', label: 'Creatinine, Urine', unit: 'g/l', normal: '0.40-0.90' }, { key: 'acr', label: 'Albumin Creatinine Ratio (ACR)', unit: 'mg/g', normal: '<30' }] },
    { id: 23, name: 'Bleeding Time', fee: 200, defaultResult: 'Normal Study', dept: 'hema', type: 'table', params: [{ key: 'bt', label: 'Bleeding Time', unit: 'min sec', normal: '01-07 minutes' }] },
    { id: 24, name: 'Clotting Time', fee: 200, defaultResult: 'Normal Study', dept: 'hema', type: 'table', params: [{ key: 'ct', label: 'Clotting Time', unit: 'min sec', normal: '05-10 minutes' }] },
    { id: 25, name: 'Blood Film (PBF)', fee: 500, defaultResult: 'Normal Study', dept: 'hema', type: 'freetext', params: [{ key: 'rbc', label: 'RBC', unit: '', normal: '' }, { key: 'wbc', label: 'WBC', unit: '', normal: '' }, { key: 'platelet', label: 'Platelet', unit: '', normal: '' }, { key: 'comment', label: 'Comment', unit: '', normal: '' }] },
    { id: 26, name: 'HCV (ICT)', fee: 800, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'hcv', label: 'HCV (ICT)', unit: '', normal: 'Negative' }] },
    { id: 27, name: 'VDRL', fee: 500, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'vdrl', label: 'VDRL', unit: '', normal: 'Non-reactive' }] },
    { id: 28, name: 'ASO Titre', fee: 600, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'aso', label: 'Anti Streptolysin – O (ASO)', unit: 'iu/ml', normal: '<200' }] },
    { id: 29, name: 'RA Factor', fee: 600, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'ra', label: 'Rheumatoid Factor (RA)', unit: 'iu/ml', normal: '<8' }] },
    { id: 30, name: 'CRP', fee: 600, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'crp', label: 'C-Reactive Protein (CRP)', unit: 'mg/L', normal: '<6' }] },
    { id: 31, name: 'Widal Test', fee: 500, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'to', label: 'S. Typhi-O', unit: '', normal: 'Up to 1:80' }, { key: 'th', label: 'S. Typhi-H', unit: '', normal: 'Up to 1:80' }, { key: 'ah', label: 'S. Paratyphi-AH', unit: '', normal: 'Up to 1:80' }, { key: 'bh', label: 'S. Paratyphi-BH', unit: '', normal: 'Up to 1:80' }] },
    { id: 32, name: 'Blood Grouping', fee: 200, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'abo', label: 'Blood Group (ABO)', unit: '', normal: '' }, { key: 'rh', label: 'Rh (D)', unit: '', normal: '' }] },
    { id: 33, name: 'PSA, Total', fee: 1200, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'psa', label: 'PSA, Total', unit: 'ng/ml', normal: '<4.00' }] },
    { id: 34, name: 'Febrile Antigen', fee: 1000, defaultResult: 'Normal Study', dept: 'sero', type: 'table', params: [{ key: 'ox2', label: 'Anti-Rickettsia Ab (OX2)', unit: '', normal: '1:40' }, { key: 'oxk', label: 'Anti-Rickettsia Ab (OXK)', unit: '', normal: '1:40' }, { key: 'ox19', label: 'Anti-Rickettsia Ab (OX19)', unit: '', normal: '1:40' }, { key: 'br_ab', label: 'Anti-Brucella Ab (abortus)', unit: '', normal: '1:40' }, { key: 'br_me', label: 'Anti-Brucella Ab (melitensis)', unit: '', normal: '1:40' }] },
    { id: 35, name: 'T3', fee: 800, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 't3', label: 'T3', unit: 'ng/ml', normal: '0.80-1.90' }] },
    { id: 36, name: 'T4', fee: 800, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 't4', label: 'T4', unit: 'µg/dl', normal: 'M: 4.87-11.72; F: 5.00-13.00' }] },
    { id: 37, name: 'TSH', fee: 800, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'tsh', label: 'TSH', unit: 'µIU/ml', normal: 'Adult (21-54y): 0.46-5.5' }] },
    { id: 38, name: 'FT4', fee: 800, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'ft4', label: 'FT4', unit: 'pmol/L', normal: '8.5-22.5' }] },
    { id: 39, name: 'FSH', fee: 1000, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'fsh', label: 'FSH', unit: 'mIU/ml', normal: 'M: 1.00-14.00' }] },
    { id: 40, name: 'S. Ferritin', fee: 1200, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'ferritin', label: 'S. Ferritin', unit: 'ng/mL', normal: 'M: 32.00-501.00; F: 3.5-223.5' }] },
    { id: 41, name: 'S. Prolactin', fee: 1000, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'prolactin', label: 'S. Prolactin', unit: 'ng/mL', normal: 'M: 0.94-20.94; F: 2.39-25.15' }] },
    { id: 42, name: 'S. IgE', fee: 1000, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'ige', label: 'S. IgE', unit: 'IU/ml', normal: 'Infant: <64' }] },
    { id: 43, name: 'S. Testosterone', fee: 1200, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'testo', label: 'S. Testosterone', unit: 'ng/ml', normal: 'M adult: 2.5-10' }] },
    { id: 44, name: 'S. Progesterone', fee: 1000, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'prog', label: 'S. Progesterone', unit: 'ng/ml', normal: 'M: 0.10-1.00; F Luteal: 4.00-25.00' }] },
    { id: 45, name: 'β-HCG', fee: 1000, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'hcg', label: 'β-HCG', unit: 'mIU/ml', normal: '<10' }] },
    { id: 46, name: 'Vitamin D (25-OH)', fee: 1500, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'vitd', label: 'Vitamin D (25-OH)', unit: 'ng/mL', normal: 'Normal: 20-50' }] },
    { id: 47, name: 'Troponin-I', fee: 1200, defaultResult: 'Normal Study', dept: 'hormone', type: 'table', params: [{ key: 'trop', label: 'Troponin-I', unit: 'ng/ml', normal: '<0.6' }] },
    { id: 48, name: 'Aerobic C & S Pus', fee: 1000, defaultResult: 'Normal Study', dept: 'micro', type: 'antibiogram' },
    { id: 49, name: 'Aerobic C & S Urine', fee: 800, defaultResult: 'Normal Study', dept: 'micro', type: 'antibiogram' },
    { id: 50, name: 'Aerobic C & S Urethral Swab', fee: 1000, defaultResult: 'Normal Study', dept: 'micro', type: 'antibiogram' },
    { id: 51, name: 'Semen Analysis', fee: 800, defaultResult: 'Normal Study', dept: 'semen', type: 'semen', params: [{ key: 'volume', label: 'Volume', unit: '', normal: '' }, { key: 'colour', label: 'Colour', unit: '', normal: '' }, { key: 'odour', label: 'Odour', unit: '', normal: '' }, { key: 'reaction', label: 'Reaction', unit: '', normal: '' }, { key: 'count', label: 'Sperm Count', unit: '', normal: '' }, { key: 'morph', label: 'Morphology', unit: '', normal: '' }, { key: 'active', label: 'Active motile', unit: '', normal: '' }, { key: 'weakly', label: 'Weakly motile', unit: '', normal: '' }, { key: 'nonmotile', label: 'Non motile', unit: '', normal: '' }, { key: 'rbc', label: 'R.B.C', unit: '', normal: '' }, { key: 'pus', label: 'Pus cells', unit: '', normal: '' }, { key: 'epi', label: 'Epithelial cells', unit: '', normal: '' }, { key: 'opinion', label: 'Opinion', unit: '', normal: '' }] },
    { id: 52, name: 'Mantoux Test', fee: 400, defaultResult: 'Normal Study', dept: 'mt', type: 'mt', params: [{ key: 'injdate', label: 'Date of injection', unit: '', normal: '' }, { key: 'dose', label: 'Dose of PPD', unit: 'ml', normal: '0.1 ml' }, { key: 'obsdate', label: 'Date of observation', unit: '', normal: '' }, { key: 'induration', label: 'Induration', unit: 'mm', normal: 'Up to 10 mm' }, { key: 'comment', label: 'Comment', unit: '', normal: '' }] },
    { id: 53, name: 'Cross Match', fee: 500, defaultResult: 'Normal Study', dept: 'bloodbank', type: 'crossmatch', params: [{ key: 'bgroup', label: 'Blood Group', unit: '', normal: '' }, { key: 'cmresult', label: 'Cross Match', unit: '', normal: '' }, { key: 'regno', label: 'Reg No', unit: '', normal: '' }, { key: 'donorno', label: 'Donor No', unit: '', normal: '' }, { key: 'screening', label: 'Donor Screening', unit: '', normal: 'HBsAg, Anti HCV, Syphilis' }] },
];

let labCatalog = JSON.parse(localStorage.getItem('erp_v15_lab_catalog')) || erpSeedOrEmpty(JSON.parse(JSON.stringify(ERP_LAB_FORMAT_SEED)));

let labReports = JSON.parse(localStorage.getItem('erp_v15_labs')) || erpSeedOrEmpty([
    {
        id: 'LAB-501',
        dateTime: '2026-11-19 09:45 AM',
        patient: 'Md. Rafiqul Islam [Cabin-101]',
        patientName: 'Md. Rafiqul Islam',
        refDoc: 'Dr. Mahmudul Hasan (MBBS, FCPS)',
        test: 'CBC with ESR, RBS, Urine R/E',
        result: 'Normal Range',
        fee: 1050,
        method: 'Cabin Due',
        bedId: 101,
        isDue: true,
        items: [
            { name: 'CBC with ESR', res: 'Hb: 14.2 g/dL, WBC: 7,500 /cumm', fee: 600 },
            { name: 'RBS', res: '6.4 mmol/L (Normal: 4.4-7.8)', fee: 200 },
            { name: 'Urine R/E', res: 'Pus Cells: 1-2/HPF, Albumin: Nil', fee: 250 }
        ]
    },
    {
        id: 'LAB-502',
        dateTime: '2026-11-19 11:15 AM',
        patient: 'Fatema Begum',
        patientName: 'Fatema Begum',
        refDoc: 'Dr. Nusrat Jahan (MBBS, DGO)',
        test: 'USG Whole Abdomen, CBC',
        result: 'Completed',
        fee: 1800,
        method: 'bKash',
        bedId: null,
        isDue: false,
        items: [
            { name: 'USG of Whole Abdomen', res: 'Normal study', fee: 1200 },
            { name: 'CBC with ESR', res: 'Hb: 13.5 g/dL, ESR: 18 mm', fee: 600 }
        ]
    }
]);

let medicines = JSON.parse(localStorage.getItem('erp_v15_medicines')) || erpSeedOrEmpty([
    { id: 1, barcode: '89411001', name: 'Napa Extra 500mg', generic: 'Paracetamol + Caffeine', company: 'Beximco Pharma', price: 2.50, stock: 500, expiry: '2028-12-31' },
    { id: 2, barcode: '89411002', name: 'Seclo 20mg', generic: 'Omeprazole', company: 'Square Pharma', price: 6.00, stock: 300, expiry: '2028-06-30' },
    { id: 3, barcode: '89411003', name: 'Sergel 20mg', generic: 'Esomeprazole', company: 'Healthcare Pharma', price: 7.00, stock: 250, expiry: '2028-09-15' },
    { id: 4, barcode: '89411004', name: 'Monas 10mg', generic: 'Montelukast', company: 'ACME Lab', price: 16.00, stock: 120, expiry: '2027-11-20' },
    { id: 5, barcode: '89411005', name: 'Azithrocin 500mg', generic: 'Azithromycin', company: 'Square Pharma', price: 35.00, stock: 50, expiry: '2027-08-10' },
    { id: 6, barcode: '89411006', name: 'Maxpro 20mg', generic: 'Esomeprazole', company: 'Renata Limited', price: 7.00, stock: 220, expiry: '2028-10-15' }
]);

// ---- ওষুধের দামের ঘর (v5.2): পুরনো রেকর্ডে এই ঘরগুলো না থাকলেও চলবে ----
function normalizeMedicine(m) {
    if (!m || typeof m !== 'object') return m;
    m.price = Number(m.price) || 0;
    m.stripsPerBox = Number(m.stripsPerBox) || 0;
    m.pricePerPiece = Number(m.pricePerPiece) || 0;
    m.stock = Number(m.stock) || 0;
    m.lowStockLimit = (m.lowStockLimit === undefined || m.lowStockLimit === null || m.lowStockLimit === '') ? 10 : (Number(m.lowStockLimit) || 0);
    m.company = (m.company || '').toString().trim();
    if (m.barcode == null) m.barcode = '';
    m.boxTotal = (m.stripsPerBox > 0 && m.price > 0) ? +(m.stripsPerBox * m.price).toFixed(2) : (Number(m.boxTotal) || 0);
    return m;
}

// ---- স্টক হিসাব ও সতর্কতা (v5.3): স্টক গোনা হয় পাতায়, দাম প্রতি পাতা ----
function medLowLimit(m) { return normalizeMedicine(m).lowStockLimit; }
function isLowStock(m) { var mm = normalizeMedicine(m); return mm.stock <= mm.lowStockLimit; }
function medStockValue(m) { var mm = normalizeMedicine(m); return +(mm.stock * mm.price).toFixed(2); }
function medCompanyName(m) { var c = (normalizeMedicine(m).company || '').trim(); return c || 'কোম্পানি দেওয়া নেই'; }
function medExpiryStatus(m) {
    if (!m || !m.expiry) return 'ok';
    var today = new Date(); today.setHours(0, 0, 0, 0);
    var ex = new Date(m.expiry + 'T00:00:00');
    if (isNaN(ex.getTime())) return 'ok';
    var diffDays = Math.round((ex - today) / 86400000);
    if (diffDays < 0) return 'expired';
    if (diffDays <= 30) return 'soon';
    return 'ok';
}
function stockCompanies() {
    var seen = {};
    medicines.forEach(function (m) { var c = (normalizeMedicine(m).company || '').trim(); if (c) seen[c] = true; });
    return Object.keys(seen).sort();
}
function invCompanyFilter() {
    var el = document.getElementById('inv-company-filter');
    return el ? (el.value || 'ALL') : 'ALL';
}
function filteredMedicines() {
    var cf = invCompanyFilter();
    if (cf === 'ALL') return medicines.slice();
    return medicines.filter(function (m) { return (normalizeMedicine(m).company || '').trim() === cf; });
}
function lowStockMeds() { return filteredMedicines().filter(isLowStock); }
function stockTotals(list) {
    var t = { types: 0, qty: 0, value: 0, low: 0 };
    (list || medicines).forEach(function (m) {
        var mm = normalizeMedicine(m);
        t.types++; t.qty += mm.stock; t.value += mm.stock * mm.price;
        if (isLowStock(mm)) t.low++;
    });
    t.value = +t.value.toFixed(2);
    return t;
}
function suggestedOrderQty(m) {
    var mm = normalizeMedicine(m);
    return Math.max(mm.lowStockLimit * 2 - mm.stock, 1);
}
function orderQtyFor(m) {
    var mm = normalizeMedicine(m);
    if (window.__orderQty && window.__orderQty[mm.id] != null) return Math.max(1, Number(window.__orderQty[mm.id]) || suggestedOrderQty(mm));
    var el = document.getElementById('order-qty-' + mm.id);
    if (el) return Math.max(1, Number(el.value) || suggestedOrderQty(mm));
    return suggestedOrderQty(mm);
}

// ---- বক্স হিসাব (v5.3): স্টক গোনা হয় পাতায়; বক্স = স্টক ÷ এক বক্সের পাতা ----
// পাতা/বক্স জানা নেই এমন ওষুধ বক্স হিসাবে ধরা হয় না — শুধু মোট পাতায় ধরা হয়।
function stockBoxes(list) {
    var r = { boxes: 0, remStrips: 0, known: 0, unknown: 0, qty: 0 };
    (list || medicines).forEach(function (m) {
        var mm = normalizeMedicine(m);
        r.qty += mm.stock;
        if (mm.stripsPerBox > 0) {
            r.known++;
            r.boxes += Math.floor(mm.stock / mm.stripsPerBox);
            r.remStrips += mm.stock % mm.stripsPerBox;
        } else { r.unknown++; }
    });
    return r;
}
function medBoxText(m) {
    var mm = normalizeMedicine(m);
    if (mm.stripsPerBox <= 0) return '—';
    var b = Math.floor(mm.stock / mm.stripsPerBox), r = mm.stock % mm.stripsPerBox;
    return b + ' বক্স' + (r > 0 ? ' + ' + r + ' পাতা' : '');
}
medicines.forEach(normalizeMedicine);
function medBoxTotal(m) {
    return normalizeMedicine(m).boxTotal;
}
function medPriceBreakdown(m) {
    var mm = normalizeMedicine(m);
    var parts = [];
    if (mm.pricePerPiece > 0) parts.push('১ পিস ৳' + mm.pricePerPiece.toFixed(2));
    if (mm.boxTotal > 0 && mm.stripsPerBox > 0) parts.push('১ বক্স (' + mm.stripsPerBox + ' পাতা) ৳' + mm.boxTotal.toFixed(2));
    return parts.join(' • ');
}
function updateMedBoxTotal() {
    var el = document.getElementById('m-box-total');
    if (!el) return;
    var strips = Number(document.getElementById('m-strips-per-box').value) || 0;
    var perStrip = Number(document.getElementById('m-price').value) || 0;
    el.value = (strips > 0 && perStrip > 0) ? '৳' + (strips * perStrip).toFixed(2) : '—';
}

let posCart = (typeof window !== 'undefined' && window.__ERP_DB_OK__) ? [] : [
    { id: 1, barcode: '89411001', name: 'Napa Extra 500mg', price: 2.50, qty: 10 },
    { id: 2, barcode: '89411002', name: 'Seclo 20mg', price: 6.00, qty: 14 }
];

let pharmacySales = JSON.parse(localStorage.getItem('erp_v15_pharmacy_sales')) || erpSeedOrEmpty([
    {
        bill_no: 'PHARM-201',
        dateTime: '2026-11-19 10:30 AM',
        customer: 'Md. Rafiqul Islam [Cabin-101]',
        patientName: 'Md. Rafiqul Islam',
        method: 'Cabin Due',
        amount: 269,
        bedId: 101,
        isDue: true,
        items: [
            { name: 'Napa Extra 500mg', qty: 10, price: 2.50, sub: 25 },
            { name: 'Seclo 20mg', qty: 14, price: 6.00, sub: 84 },
            { name: 'Monas 10mg', qty: 10, price: 16.00, sub: 160 }
        ]
    },
    {
        bill_no: 'PHARM-202',
        dateTime: '2026-11-19 12:10 PM',
        customer: 'Fatema Begum',
        patientName: 'Fatema Begum',
        method: 'bKash',
        amount: 350,
        bedId: null,
        isDue: false,
        items: [
            { name: 'Sergel 20mg', qty: 20, price: 7.00, sub: 140 },
            { name: 'Azithrocin 500mg', qty: 6, price: 35.00, sub: 210 }
        ]
    }
]);

let rxSerialMedicines = JSON.parse(localStorage.getItem('erp_v15_rx_meds')) || erpSeedOrEmpty([
    { type: 'Tab.', name: 'Napa Extra 500mg', dose: '1+1+1', meal: 'ভরা পেটে', days: '5 Days' },
    { type: 'Cap.', name: 'Seclo 20mg', dose: '1+0+1', meal: 'খালি পেটে', days: '14 Days' },
    { type: 'Tab.', name: 'Monas 10mg', dose: '0+0+1', meal: 'ঘুমানোর আগে', days: '10 Days' }
]);

let prescriptions = JSON.parse(localStorage.getItem('erp_v15_prescriptions')) || [];
let beds = JSON.parse(localStorage.getItem('erp_v15_beds')) || erpSeedOrEmpty([
    { id: 101, floor: '1st Floor', name: 'Cabin-101', type: 'AC Cabin', rate: 2500, status: 'Booked', patient: 'Md. Rafiqul Islam', doctor: 'Dr. Mahmudul Hasan (MBBS, FCPS)', admitDate: '2026-11-19', advancePaid: 1000, medicineDue: 269, medicineItems: ['PHARM-201 (269৳)'], labDue: 1050, labItems: ['LAB-501 (1050৳)'] },
    { id: 102, floor: '1st Floor', name: 'Cabin-102', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 103, floor: '1st Floor', name: 'Cabin-103', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 104, floor: '1st Floor', name: 'Cabin-104', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 201, floor: '2nd Floor', name: 'Cabin-201', type: 'Non-AC Cabin', rate: 1500, status: 'Booked', patient: 'Fatema Begum', doctor: 'Dr. Nusrat Jahan (MBBS, DGO)', admitDate: '2026-11-19', advancePaid: 500, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 202, floor: '2nd Floor', name: 'Cabin-202', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 203, floor: '2nd Floor', name: 'Cabin-203', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 204, floor: '2nd Floor', name: 'Cabin-204', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 301, floor: '3rd Floor', name: 'Cabin-301', type: 'AC Cabin', rate: 2500, status: 'Booked', patient: 'Abdul Karim', doctor: 'Dr. Saiful Islam (MBBS, MS)', admitDate: '2026-11-18', advancePaid: 1500, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 302, floor: '3rd Floor', name: 'Cabin-302', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 303, floor: '3rd Floor', name: 'Cabin-303', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 304, floor: '3rd Floor', name: 'Cabin-304', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 401, floor: '4th Floor', name: 'Cabin-401', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 402, floor: '4th Floor', name: 'Cabin-402', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 403, floor: '4th Floor', name: 'Cabin-403', type: 'ICU Bed', rate: 5000, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 404, floor: '4th Floor', name: 'Cabin-404', type: 'ICU Bed', rate: 5000, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 501, floor: '5th Floor', name: 'Cabin-501', type: 'VIP AC Cabin', rate: 4500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 502, floor: '5th Floor', name: 'Cabin-502', type: 'VIP AC Cabin', rate: 4500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 503, floor: '5th Floor', name: 'Cabin-503', type: 'AC Cabin', rate: 2500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] },
    { id: 504, floor: '5th Floor', name: 'Cabin-504', type: 'Non-AC Cabin', rate: 1500, status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: [] }
]);

let currentViewedLabId = labReports[0]?.id || 'LAB-501';
// v5.3.8: ডান চাপলে প্রিভিউ ফাঁকা থাকে (শুধু দেখা বন্ধ, রেকর্ড মোছা হয় না)।
let labSheetCleared = false;
let currentViewedPharmBillNo = pharmacySales[0]?.bill_no || 'PHARM-201';

function saveState() {
    // v5.3.17: পাসওয়ার্ডের key আর localStorage-এ লেখা হয় না (সার্ভারই রাখে)।
    localStorage.setItem('erp_v16_doctors', JSON.stringify(doctors));
    localStorage.setItem('erp_v15_patients', JSON.stringify(patients));
    localStorage.setItem('erp_v15_discharged', JSON.stringify(dischargedHistory));
    localStorage.setItem('erp_v15_doc_payouts', JSON.stringify(doctorPayouts));
    localStorage.setItem('erp_v16_staff_salaries', JSON.stringify(staffMembers));
    localStorage.setItem('erp_v16_other_expenses', JSON.stringify(otherExpenses));
    localStorage.setItem('erp_v15_expense_categories', JSON.stringify(expenseCategories));
    localStorage.setItem('erp_v15_salary_positions', JSON.stringify(salaryPositions));
    localStorage.setItem('erp_v15_lab_catalog', JSON.stringify(labCatalog));
    localStorage.setItem('erp_v15_settings', JSON.stringify(erpSettings));
    localStorage.setItem('erp_v15_audit_log', JSON.stringify(erpAuditLog));
    localStorage.setItem('erp_v16_users', JSON.stringify(erpUsers));
    localStorage.setItem('erp_v15_labs', JSON.stringify(labReports));
    localStorage.setItem('erp_v15_medicines', JSON.stringify(medicines));
    localStorage.setItem('erp_v15_pharmacy_sales', JSON.stringify(pharmacySales));
    localStorage.setItem('erp_v15_rx_meds', JSON.stringify(rxSerialMedicines));
    localStorage.setItem('erp_v15_prescriptions', JSON.stringify(prescriptions));
    localStorage.setItem('erp_v16_salary_payments', JSON.stringify(salaryPayments));
    localStorage.setItem('erp_v15_beds', JSON.stringify(beds));
    renderAll();
}

function showTab(tabName, navId) {
    // v5.3.17: লগইন ছাড়া কোনো ট্যাব খোলে না।
    if (!currentUserRole) { openRoleLoginModal('admin'); return; }
    if ((tabName === 'dashboard' || tabName === 'expenses' || tabName === 'reports' || tabName === 'passwords') && currentUserRole !== 'admin') {
        openRoleLoginModal('admin');
        return;
    }
    document.querySelectorAll('.tab-section').forEach(el => el.classList.remove('active'));
    document.getElementById('tab-' + tabName).classList.add('active');

    document.querySelectorAll('#sidebar-nav .nav-link').forEach(el => el.classList.remove('active'));
    if (navId && document.getElementById(navId)) document.getElementById(navId).classList.add('active');

    document.querySelectorAll('.mobile-nav a').forEach(el => el.classList.remove('active'));
    const mnav = document.getElementById('mnav-' + tabName);
    if (mnav) mnav.classList.add('active');
    // v5.3.29: রিপোর্ট হাব খুললে সবসময় সাবসেকশনের তালিকা থেকে শুরু হয়।
    if (tabName === 'report-hub' && typeof reportHubSection !== 'undefined') { reportHubSection = null; }
    // v5.3.32: প্যাথোলজি ট্যাব খুললে রিপোর্টের তালিকা তাজা করে নেওয়া হয়।
    if (tabName === 'pathology' && typeof renderPathologyList === 'function') renderPathologyList();
}

function erpNowTime24() {
    const now = new Date();
    return String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
}

function erpFmtTime12(t24) {
    if (!t24) return '';
    if (/am|pm/i.test(t24)) return t24;
    const parts = String(t24).split(':');
    let h = parseInt(parts[0], 10);
    const m = parseInt(parts[1] || '0', 10);
    if (isNaN(h)) return t24;
    const ampm = h >= 12 ? 'PM' : 'AM';
    h = h % 12 || 12;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')} ${ampm}`;
}

function erpCalcStayDuration(admitDate, admitTime, disDate, disTime) {
    const aDate = (admitDate || erpTodayStr()).slice(0, 10);
    const aTime = (admitTime && /^\d{1,2}:\d{2}/.test(admitTime)) ? admitTime.slice(0, 5) : '09:00';
    const dDate = (disDate || erpTodayStr()).slice(0, 10);
    const dTime = (disTime && /^\d{1,2}:\d{2}/.test(disTime)) ? disTime.slice(0, 5) : erpNowTime24();
    const start = new Date(`${aDate}T${aTime}:00`);
    const end = new Date(`${dDate}T${dTime}:00`);
    let diffMs = end.getTime() - start.getTime();
    if (isNaN(diffMs) || diffMs < 0) diffMs = 0;
    const totalMins = Math.floor(diffMs / 60000);
    const days = Math.floor(totalMins / (24 * 60));
    const hours = Math.floor((totalMins % (24 * 60)) / 60);
    const mins = totalMins % 60;
    const parts = [];
    if (days > 0) parts.push(`${days} দিন`);
    if (hours > 0) parts.push(`${hours} ঘণ্টা`);
    if (mins > 0 || parts.length === 0) parts.push(`${mins} মিনিট`);
    const billDays = Math.max(1, Math.ceil(Math.max(1, totalMins) / (24 * 60)));
    return { days, hours, mins, totalMins, billDays, text: parts.join(' ') };
}

function updateDischargeStayDuration(autoUpdateDays) {
    const aDate = document.getElementById('dis-admit-date-raw')?.value || erpTodayStr();
    const aTime = document.getElementById('dis-admit-time-raw')?.value || '09:00';
    const dDate = document.getElementById('dis-date')?.value || erpTodayStr();
    const dTime = document.getElementById('dis-time')?.value || erpNowTime24();
    const dur = erpCalcStayDuration(aDate, aTime, dDate, dTime);
    const viewEl = document.getElementById('dis-stay-duration-view');
    if (viewEl) viewEl.innerText = dur.text;
    if (autoUpdateDays && document.getElementById('dis-days')) {
        document.getElementById('dis-days').value = dur.billDays;
        recalcDischargeBill();
    }
    return dur;
}

// v5.3.20: ডিসচার্জে বাছাই করা রোগী (bed id) — শুধু UI অবস্থা, সার্ভারে যায় না।
let currentDischargeBedId = null;

// v5.3.20: ভর্তি রোগীর তালিকায় বাছাই করা সারিতে হালকা লাল রঙ দেওয়া (আগেরটা উঠিয়ে)।
function erpHighlightDischargeRow(bedId) {
    document.querySelectorAll('#active-ipd-patients-body tr.ipd-row-selected').forEach(function (tr) { tr.classList.remove('ipd-row-selected'); });
    if (bedId === null || bedId === undefined) return;
    const row = document.querySelector('#active-ipd-patients-body tr[data-bed-id="' + bedId + '"]');
    if (row) row.classList.add('ipd-row-selected');
}

function openDischargePanel(bedId, event) {
    if (event) event.stopPropagation();
    const b = beds.find(x => x.id === bedId);
    if (!b || b.status !== 'Booked') return;

    // v5.3.20: একই রোগীর ডিসচার্জ বাটন আবার চাপলে বাছাই উঠে যাবে (টগল)।
    // শুধু বাটন-ক্লিকে (event থাকলে) টগল হয়; ড্রপডাউন বা প্রোগ্রাম থেকে
    // ডাকলে সবসময় বাছাই হয়, কখনো টগল হয় না।
    if (event && currentDischargeBedId === bedId && document.getElementById('payment-clear-discharge-box').style.display !== 'none') {
        closeDischargePanel();
        return;
    }

    currentIpdSubMode = 'list';
    showTab('beds', 'nav-ipdlist');
    document.getElementById('ipd-subview-admit').style.display = 'none';
    document.getElementById('ipd-subview-list').style.display = 'block';
    document.getElementById('btn-ipd-mode-admit').className = 'btn btn-outline-secondary w-100 sub-mode-btn';
    document.getElementById('btn-ipd-mode-list').className = 'btn btn-primary w-100 sub-mode-btn';

    const box = document.getElementById('payment-clear-discharge-box');
    box.style.display = 'block';

    // v5.3.20: বাছাই চিহ্নিত করা — বক্স হালকা লাল, তালিকায় ওই রোগীর সারিও হালকা লাল।
    currentDischargeBedId = bedId;
    box.classList.add('discharge-selected');
    erpHighlightDischargeRow(bedId);

    const selPat = document.getElementById('dis-select-booked-patient');
    if (selPat) {
        const bookedBeds = beds.filter(x => x.status === 'Booked');
        selPat.innerHTML = bookedBeds.map(x =>
            `<option value="${x.id}" ${x.id === b.id ? 'selected' : ''}>${x.patient} — ${x.name} (${x.floor})</option>`
        ).join('');
    }

    document.getElementById('dis-bed-id').value = b.id;
    document.getElementById('dis-patient-name').value = b.patient;
    document.getElementById('dis-cabin-info').value = `${b.floor} - ${b.name} (${b.type})${b.isOt ? ' [OT]' : ''}`;

    const admitDateRaw = b.admitDate || erpTodayStr();
    const admitTimeRaw = b.admitTime || '09:00';
    if (document.getElementById('dis-admit-date-raw')) document.getElementById('dis-admit-date-raw').value = admitDateRaw;
    if (document.getElementById('dis-admit-time-raw')) document.getElementById('dis-admit-time-raw').value = admitTimeRaw;
    if (document.getElementById('dis-admit-datetime-view')) {
        document.getElementById('dis-admit-datetime-view').value = `${erpShowDate(admitDateRaw)} • ${erpFmtTime12(admitTimeRaw)}`;
    }

    var disDateEl = document.getElementById('dis-date');
    if (disDateEl) disDateEl.value = erpTodayStr();
    var disTimeEl = document.getElementById('dis-time');
    if (disTimeEl) disTimeEl.value = erpNowTime24();

    const dur = updateDischargeStayDuration(false);
    document.getElementById('dis-days').value = dur.billDays;
    document.getElementById('dis-rate').value = b.rate;
    document.getElementById('dis-med-due').value = b.medicineDue || 0;
    if (document.getElementById('dis-lab-due')) {
        document.getElementById('dis-lab-due').value = labDueForBed(b.id);
    }
    document.getElementById('dis-extra-fee').value = b.otFee || 0;
    if (document.getElementById('dis-discount')) document.getElementById('dis-discount').value = 0;
    // v5.3.20: পরিশোধযোগ্য খালি (0) থেকে শুরু — আগের রোগীর লেখা টাকা থাকবে না।
    if (document.getElementById('dis-due-amount')) document.getElementById('dis-due-amount').value = 0;
    document.getElementById('dis-advance-paid').value = b.advancePaid || 0;

    const medItemsText = document.getElementById('dis-med-items-text');
    if (medItemsText) {
        medItemsText.innerText = (b.medicineItems && b.medicineItems.length > 0) ? b.medicineItems.join(', ') : 'কোনো বকেয়া নেই';
    }
    const labItemsText = document.getElementById('dis-lab-items-text');
    if (labItemsText) {
        labItemsText.innerText = (b.labItems && b.labItems.length > 0) ? b.labItems.join(', ') : 'কোনো বকেয়া নেই';
    }

    const dueMedLogs = pharmacySales.filter(s => s.bedId === b.id && s.isDue);
    const dueLabLogs = labReports.filter(l => l.bedId === b.id && labMemoDue(l) > 0);
    const logRows = [];

    dueMedLogs.forEach(s => {
        const itemStr = s.items ? s.items.map(i => `${i.name} ×${i.qty}`).join(', ') : s.customer;
        logRows.push(`
            <tr>
                <td><small>${erpShowDate(s.dateTime)}</small></td>
                <td><span class="soft-badge soft-slate">💊 ${s.bill_no}</span></td>
                <td><strong>${b.patient}</strong> (${b.name})</td>
                <td>${itemStr}</td>
                <td class="text-end fw-bold">${s.amount} ৳</td>
            </tr>
        `);
    });

    dueLabLogs.forEach(l => {
        logRows.push(`
            <tr>
                <td><small>${erpShowDate(l.dateTime)}</small></td>
                <td><span class="soft-badge soft-slate">🔬 ${l.id}</span></td>
                <td><strong>${b.patient}</strong> (${b.name})</td>
                <td>${l.test}</td>
                <td class="text-end fw-bold">${labMemoDue(l)} ৳</td>
            </tr>
        `);
    });

    const logBody = document.getElementById('dis-detailed-med-log-body');
    if (logBody) {
        logBody.innerHTML = logRows.length > 0
            ? logRows.join('')
            : `<tr><td colspan="5" class="text-center text-muted py-2">কোনো বকেয়া মেমো নেই</td></tr>`;
    }

    recalcDischargeBill();
    if (event) {
        box.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
}

function closeDischargePanel() {
    // v5.3.20: বাছাইও উঠে যাবে — বক্সের লাল রঙ আর সারির হাইলাইট দুটোই।
    currentDischargeBedId = null;
    const box = document.getElementById('payment-clear-discharge-box');
    if (box) box.classList.remove('discharge-selected');
    erpHighlightDischargeRow(null);
    document.getElementById('payment-clear-discharge-box').style.display = 'none';
}

// v5.3.20: ডিসচার্জ বিলের হিসাব এক জায়গায় — নেট বকেয়া = মোট বিল (গ্রস) − ছাড় − অগ্রিম জমা − পরিশোধযোগ্য।
function erpDischargeBillMath() {
    const days = Number(document.getElementById('dis-days').value) || 1;
    const rate = Number(document.getElementById('dis-rate').value) || 0;
    const cabinRentTotal = days * rate;
    const medDue = Number(document.getElementById('dis-med-due')?.value) || 0;
    const labDue = Number(document.getElementById('dis-lab-due')?.value) || 0;
    const extra = Number(document.getElementById('dis-extra-fee').value) || 0;
    const adv = Number(document.getElementById('dis-advance-paid').value) || 0;
    const gross = cabinRentTotal + medDue + labDue + extra;
    // v5.3.17: ছাড় মোট বিলের বেশি হতে পারে না (H2)।
    const disc = Math.min(Math.max(0, Number(document.getElementById('dis-discount')?.value) || 0), gross);
    // v5.3.22: ডিসচার্জ ছাড়ের সীমা (টাকা) — অ্যাডমিন ছাড়া সবার জন্য।
    const discCap = erpGetMaxDischargeDiscountTk();
    const discOverCap = (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') && disc > discCap + 0.01;
    const payable = Math.max(0, gross - disc - adv);
    const paying = Math.max(0, Number(document.getElementById('dis-due-amount')?.value) || 0);
    const netDue = Math.max(0, payable - paying);
    const overpaid = paying > payable;
    return { days, rate, cabinRentTotal, medDue, labDue, extra, adv, gross, disc, discCap, discOverCap, payable, paying, netDue, overpaid };
}

function recalcDischargeBill() {
    const m = erpDischargeBillMath();
    // NOTE: dis-due-amount (পরিশোধযোগ্য) রিসেপশনিস্টের লেখা — এখানে কখনো বদলানো হয় না;
    // খালি থাকলে 0 ধরা হয়। মোট বিল = গ্রস (ছাড় আলাদা লাইনে বাদ যায়)।
    document.getElementById('dis-total-bill').value = m.gross;

    if (document.getElementById('dis-cabin-rent-total-view')) document.getElementById('dis-cabin-rent-total-view').innerText = m.cabinRentTotal.toLocaleString();
    if (document.getElementById('dis-cabin-calc-formula')) document.getElementById('dis-cabin-calc-formula').innerText = `${m.days} দিন × ${m.rate} ৳`;
    if (document.getElementById('dis-total-bill-view')) document.getElementById('dis-total-bill-view').innerText = m.gross.toLocaleString();
    if (document.getElementById('dis-advance-paid-view')) document.getElementById('dis-advance-paid-view').innerText = m.adv.toLocaleString();
    if (document.getElementById('dis-due-amount-view')) document.getElementById('dis-due-amount-view').innerText = m.netDue.toLocaleString();
    // v5.3.20: নেট বকেয়া ০ হলে সবুজ (পুরো মিটে গেছে), থাকলে লাল।
    const dueWrap = document.getElementById('dis-net-due-wrap');
    if (dueWrap && dueWrap.classList) {
        if (m.netDue > 0) { dueWrap.classList.add('text-danger'); dueWrap.classList.remove('text-success'); }
        else { dueWrap.classList.remove('text-danger'); dueWrap.classList.add('text-success'); }
    }
    // v5.3.20: বকেয়ার চেয়ে বেশি লিখলে লাল সতর্কবার্তা।
    const warn = document.getElementById('dis-overpay-warn');
    if (warn) {
        if (m.overpaid) {
            warn.innerText = `⚠️ বেশি লেখা হয়েছে — বকেয়া ${m.payable.toLocaleString()} ৳, এর বেশি দেওয়া যাবে না।`;
            warn.style.display = 'block';
        } else {
            warn.style.display = 'none';
        }
    }
    // v5.3.22: ছাড় সীমার বেশি লিখলে লাল সতর্কবার্তা (অ্যাডমিন ছাড়া)।
    const capWarn = document.getElementById('dis-disc-cap-warn');
    if (capWarn) {
        if (m.discOverCap) {
            capWarn.innerText = `⚠️ সর্বোচ্চ ছাড় ${m.discCap.toLocaleString()} ৳ — এর বেশি ছাড় দেওয়া যাবে না।`;
            capWarn.style.display = 'block';
        } else {
            capWarn.style.display = 'none';
        }
    }
    // v5.3.27: বকেয়া থাকলে রিলিজ বাটন বন্ধ — বকেয়া ০ হলেই চালু হবে।
    const relBtn = document.getElementById('dis-release-btn');
    if (relBtn) relBtn.disabled = m.netDue > 0;
    const dueBlockWarn = document.getElementById('dis-due-block-warn');
    if (dueBlockWarn) {
        if (m.netDue > 0) {
            dueBlockWarn.innerText = `⚠️ বকেয়া ${m.netDue.toLocaleString()} ৳ থাকায় ডিসচার্জ করা যাবে না — পুরো বিল পরিশোধ করুন।`;
            dueBlockWarn.style.display = 'block';
        } else {
            dueBlockWarn.style.display = 'none';
        }
    }
}

function confirmPaymentClearAndDischarge(e) {
    e.preventDefault();
    const m = erpDischargeBillMath();
    // v5.3.20: বকেয়ার চেয়ে বেশি লিখলে রিলিজ হবে না — বক্সের লাল সতর্কবার্তাই থাকবে।
    if (m.overpaid) {
        recalcDischargeBill();
        return;
    }
    // v5.3.22: ছাড় সীমার বেশি হলে রিলিজ হবে না — বক্সের লাল সতর্কবার্তাই থাকবে।
    if (m.discOverCap) {
        recalcDischargeBill();
        return;
    }
    // v5.3.27: বকেয়া থাকলে ডিসচার্জ করা যাবে না — পুরো বিল পরিশোধ হলেই রিলিজ
    // হবে। (v5.3.20-এর আংশিক-রিলিজ মোডাল তুলে দেওয়া হয়েছে।)
    if (m.netDue > 0) {
        recalcDischargeBill();
        return;
    }
    erpDoDischargeRelease();
}

// v5.3.20: আসল রিলিজের কাজ (আগের confirmPaymentClearAndDischarge-এর বডি — হিসাব/ভাউচার অপরিবর্তিত)।
function erpDoDischargeRelease() {
    const bedId = Number(document.getElementById('dis-bed-id').value);
    const b = beds.find(x => x.id === bedId);
    if (!b) return;
    // সুরক্ষা: মোডাল খোলা থাকতে সংখ্যা বদলে বেশি হয়ে গেলে রিলিজ হবে না।
    if (erpDischargeBillMath().overpaid) {
        recalcDischargeBill();
        return;
    }
    // v5.3.22: সুরক্ষা: ছাড় সীমার বেশি হলে রিলিজ হবে না।
    if (erpDischargeBillMath().discOverCap) {
        recalcDischargeBill();
        return;
    }
    // v5.3.27: সুরক্ষা: বকেয়া থাকলে রিলিজ হবে না।
    if (erpDischargeBillMath().netDue > 0) {
        recalcDischargeBill();
        return;
    }

    const releasedPatientName = b.patient;
    const releasedDoctorName = b.doctor || 'কনসালটেন্ট ডাক্তার';
    const releasedAdmitDate = b.admitDate || erpTodayStr();
    const releasedAdmitTime = b.admitTime || '09:00';
    const releasedCabinLabel = `${FLOOR_BN[b.floor] || b.floor} — ${b.name} (${b.type})`;
    const releasedOtProc = b.isOt ? (b.otProcedure || 'OT Surgery') : '';
    const days = Number(document.getElementById('dis-days').value) || 1;
    const rate = Number(document.getElementById('dis-rate').value) || b.rate || 0;
    const cabinRentTotal = days * rate;
    const medCleared = Number(document.getElementById('dis-med-due')?.value) || 0;
    const labCleared = Number(document.getElementById('dis-lab-due')?.value) || 0;
    const extraFee = Number(document.getElementById('dis-extra-fee')?.value) || 0;
    const advancePaid = Number(document.getElementById('dis-advance-paid')?.value) || b.advancePaid || 0;
    // v5.3.17: মোট বিল সবসময় লাইন আইটেম থেকে হিসাব হয় — হাতে লেখা মোট পড়া হয় না (H2)।
    const discount = Math.min(Math.max(0, Number(document.getElementById('dis-discount')?.value) || 0), cabinRentTotal + medCleared + labCleared + extraFee);
    const totalCleared = Math.max(0, cabinRentTotal + medCleared + labCleared + extraFee - discount);
    const prevDue = Math.max(0, totalCleared - advancePaid);
    const dueCleared = Math.min(Math.max(0, Number(document.getElementById('dis-due-amount').value) || 0), prevDue);
    const balanceAfter = Math.max(0, prevDue - dueCleared);
    const payMethod = document.getElementById('dis-pay-method').value;
    const disNo = 'DIS-' + Math.floor(800 + Math.random() * 199);
    const disDate = (document.getElementById('dis-date') || {}).value || erpTodayStr();
    const disTime = (document.getElementById('dis-time') || {}).value || erpNowTime24();
    const nowDateTime = disDate + ' ' + erpFmtTime12(disTime);
    const stayDur = erpCalcStayDuration(releasedAdmitDate, releasedAdmitTime, disDate, disTime);

    const dueMedsSnapshot = pharmacySales
        .filter(s => s.bedId === bedId && s.isDue)
        .map(s => `${s.bill_no}: ${s.items ? s.items.map(i => `${i.name} ×${i.qty}`).join(', ') : s.customer} (${s.amount}৳)`);

    const dueLabsSnapshot = labReports
        .filter(l => l.bedId === bedId && labMemoDue(l) > 0)
        .map(l => `${l.id}: ${l.test} (${labMemoDue(l)}৳)`);

    dischargedHistory.push({
        disNo,
        patient: releasedPatientName,
        doctor: releasedDoctorName,
        admitDate: releasedAdmitDate,
        admitTime: releasedAdmitTime,
        disTime: disTime,
        stayDuration: stayDur.text,
        cabin: releasedCabinLabel,
        otProcedure: releasedOtProc,
        days,
        rate,
        cabinRentTotal,
        medCleared,
        medDetails: dueMedsSnapshot,
        labCleared,
        labDetails: dueLabsSnapshot,
        extraFee,
        discount,
        advancePaid,
        prevDue,
        paidNow: dueCleared,
        balanceAfter,
        totalCleared,
        method: payMethod,
        date: disDate,
        dateTime: nowDateTime
    });

    pharmacySales.forEach(s => {
        if (s.bedId === bedId && s.isDue) {
            s.isDue = false;
            s.method = `${payMethod} (Cleared)`;
        }
    });

    labReports.forEach(l => {
        if (l.bedId === bedId && l.isDue) {
            l.isDue = false;
            l.paid = l.fee;
            l.method = `${payMethod} (Cleared)`;
        }
    });

    const patRecord = patients.find(p => p.bedId === bedId || p.name === releasedPatientName);
    if (patRecord) {
        patRecord.paid = totalCleared - medCleared - labCleared;
        patRecord.status = 'Discharged';
        patRecord.room = `${b.name} [রিলিজড]`;
        patRecord.bedId = null;
    }

    b.status = 'Free';
    b.patient = 'Available';
    b.doctor = '';
    b.advancePaid = 0;
    b.isOt = false;
    b.otProcedure = '';
    b.otFee = 0;
    b.otDate = '';
    b.medicineDue = 0;
    b.medicineItems = [];
    b.labDue = 0;
    b.labItems = [];

    currentSelectedCabinId = b.id;
    document.getElementById('selected-cabin-id').value = b.id;
    document.getElementById('selected-cabin-display').value = `${b.floor} — ${b.name} (${b.type})`;
    document.getElementById('selected-cabin-badge').innerText = `✓ ${b.floor} - ${b.name}`;
    document.getElementById('ipd-cabin-rate').value = b.rate;

    closeDischargePanel();
    saveState();

    const nextBooked = beds.find(x => x.status === 'Booked');
    if (nextBooked && currentIpdSubMode === 'list') {
        openDischargePanel(nextBooked.id);
    }

    const msgHtml = `<div class="alert alert-success py-2 small d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>✓ <strong>${releasedPatientName}</strong> রিলিজ সম্পন্ন (ভাউচার: <strong>${disNo}</strong> • পরিশোধ: <strong>${dueCleared.toLocaleString()} ৳</strong>)। কেবিন এখন খালি।</span>
        <button type="button" class="btn btn-sm btn-success" onclick="openDischargeVoucherModal('${disNo}')">🖨️ ডিসচার্জ ভাউচার প্রিন্ট</button>
    </div>`;
    document.getElementById('discharge-success-alert').innerHTML = msgHtml;
    document.getElementById('admit-room-alert').innerHTML = msgHtml;

    openDischargeVoucherModal(disNo);
}

function openDischargeVoucherModal(disNo) {
    const d = dischargedHistory.find(x => x.disNo === disNo) || dischargedHistory[dischargedHistory.length - 1];
    if (!d) return;

    const days = Number(d.days) || 1;
    const totalCleared = Number(d.totalCleared) || 0;
    const medCleared = Number(d.medCleared) || 0;
    const labCleared = Number(d.labCleared) || 0;
    const extraFee = Number(d.extraFee) || 0;
    const discount = Number(d.discount) || 0;
    const grossTotal = totalCleared + discount;
    const cabinRentTotal = d.cabinRentTotal !== undefined ? Number(d.cabinRentTotal) : Math.max(0, totalCleared - medCleared - labCleared - extraFee);
    const rate = d.rate !== undefined ? Number(d.rate) : Math.round(cabinRentTotal / days);
    const advancePaid = Number(d.advancePaid) || 0;
    const prevDue = d.prevDue !== undefined ? Number(d.prevDue) : Math.max(0, totalCleared - advancePaid);
    const paidNow = d.paidNow !== undefined ? Number(d.paidNow) : prevDue;
    const balanceAfter = d.balanceAfter !== undefined ? Number(d.balanceAfter) : Math.max(0, prevDue - paidNow);

    document.getElementById('dv-voucher-no').innerText = `ভাউচার নং: ${d.disNo}`;
    document.getElementById('dv-date-time').innerText = `রিলিজ: ${erpShowDate(d.dateTime || d.date)}`;
    document.getElementById('dv-patient-name').innerText = d.patient;
    document.getElementById('dv-doctor-name').innerText = d.doctor || 'কনসালটেন্ট ডাক্তার';
    document.getElementById('dv-cabin-name').innerText = d.cabin;
    const admitTimeStr = d.admitTime ? ` • ${erpFmtTime12(d.admitTime)}` : '';
    document.getElementById('dv-admit-date').innerText = `${erpShowDate(d.admitDate || d.date)}${admitTimeStr}`;
    const stayText = d.stayDuration ? `${days} দিন (${d.stayDuration})` : `${days} দিন`;
    document.getElementById('dv-days-stayed').innerText = stayText;

    const rows = [
        `<tr>
            <td>১</td>
            <td><strong>কেবিন ভাড়া</strong></td>
            <td>${d.cabin} (${days} দিন × ${rate.toLocaleString()} ৳/দিন)</td>
            <td class="text-end fw-bold num-font">${cabinRentTotal.toLocaleString()} ৳</td>
        </tr>`,
        `<tr>
            <td>২</td>
            <td><strong>পূর্বের ফার্মেসি ওষুধ বকেয়া</strong></td>
            <td>${(d.medDetails && d.medDetails.length > 0) ? d.medDetails.join(' | ') : (medCleared > 0 ? 'ভর্তিকালীন বকেয়া ওষুধ বিল' : 'কোনো বকেয়া ওষুধ নেই')}</td>
            <td class="text-end fw-bold num-font">${medCleared.toLocaleString()} ৳</td>
        </tr>`,
        `<tr>
            <td>৩</td>
            <td><strong>পূর্বের ল্যাব টেস্ট বকেয়া</strong></td>
            <td>${(d.labDetails && d.labDetails.length > 0) ? d.labDetails.join(' | ') : (labCleared > 0 ? 'ভর্তিকালীন বকেয়া ল্যাব টেস্ট' : 'কোনো বকেয়া ল্যাব টেস্ট নেই')}</td>
            <td class="text-end fw-bold num-font">${labCleared.toLocaleString()} ৳</td>
        </tr>`
    ];

    if (extraFee > 0) {
        rows.push(`<tr>
            <td>৪</td>
            <td><strong>${d.otProcedure ? '🔪 OT চার্জ / অপারেশন' : 'অন্যান্য / সার্ভিস চার্জ'}</strong></td>
            <td>${d.otProcedure ? d.otProcedure : 'অতিরিক্ত ক্লিনিক্যাল / OT চার্জ'}</td>
            <td class="text-end fw-bold num-font">${extraFee.toLocaleString()} ৳</td>
        </tr>`);
    }

    if (discount > 0) {
        rows.push(`<tr>
            <td>${rows.length + 1}</td>
            <td><strong class="text-success">ছাড় (Discount)</strong></td>
            <td>বিলে ছাড় দেওয়া হয়েছে</td>
            <td class="text-end fw-bold num-font text-success">- ${discount.toLocaleString()} ৳</td>
        </tr>`);
    }

    document.getElementById('dv-items-body').innerHTML = rows.join('');
    document.getElementById('dv-gross-total').innerText = grossTotal.toLocaleString();
    const dvDiscRow = document.getElementById('dv-discount-row');
    if (dvDiscRow) dvDiscRow.style.display = discount > 0 ? '' : 'none';
    if (document.getElementById('dv-discount')) document.getElementById('dv-discount').innerText = discount.toLocaleString();
    document.getElementById('dv-advance-paid').innerText = advancePaid.toLocaleString();
    document.getElementById('dv-prev-due').innerText = prevDue.toLocaleString();
    document.getElementById('dv-pay-method').innerText = d.method || 'Cash';
    document.getElementById('dv-paid-now').innerText = paidNow.toLocaleString();
    document.getElementById('dv-balance-after').innerText = balanceAfter > 0
        ? `${balanceAfter.toLocaleString()} ৳ (অবশিষ্ট বকেয়া)`
        : `0 ৳ (সম্পূর্ণ পরিশোধিত ✓)`;

    document.getElementById('discharge-voucher-modal').style.display = 'flex';
}

function closeDischargeVoucherModal() {
    document.getElementById('discharge-voucher-modal').style.display = 'none';
}

// v5.3.7 (ex-v5.3.4): প্রেসক্রিপশন / ল্যাব রিপোর্ট / ফার্মেসি মেমো প্রিন্টে গ্লোবাল
// লেটারহেড লুকানো হয় — নইলে হাসপাতালের নাম দুইবার ছাপা হতো (লেটারহেড + শিটের নিজের হেডার)।
function printLabReport() {
    document.body.classList.add('printing-lab-report');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-lab-report'); }, 600);
}
// v5.3.9: ল্যাব পেমেন্ট-ক্লিয়ার রসিদ প্রিন্ট — শুধু রসিদটাই ছাপা হয়।
function printLabReceipt() {
    document.body.classList.add('printing-lab-receipt');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-lab-receipt'); }, 600);
}
function printPharmMemo() {
    document.body.classList.add('printing-pharm-memo');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-pharm-memo'); }, 600);
}
function printPrescription() {
    document.body.classList.add('printing-prescription');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-prescription'); }, 600);
}

function printDischargeVoucher() {
    document.body.classList.add('printing-discharge-voucher');
    window.print();
    setTimeout(() => {
        document.body.classList.remove('printing-discharge-voucher');
    }, 300);
}

// ---- v5.3.28: ভর্তি রসিদ (Admission receipt) ----
// ভর্তির সময় দেওয়া টাকার রসিদ: অগ্রিম + অতিরিক্ত চার্জ (ওটি হলে OT চার্জ/প্যাকেজ)
// + মোট পরিশোধ। শুধু সংরক্ষিত ফিল্ড থেকেই বানানো হয় — নতুন ফিল্ড নেই; ভাড়া/দিন
// রসিদে তথ্য হিসেবে দেখানো হয় (সংরক্ষিত b.rate / রোগীর রেকর্ডের রেট নয়)।
// এই রসিদে কোনো পেমেন্ট গেট নেই — ভর্তির সময় অগ্রিম দেওয়ার পরেই হাতে দেওয়া হয়।
function erpAdmissionReceiptDataFromPatient(p) {
    if (!p) return null;
    var isOt = !!p.isOt || p.bookingType === 'OT Patient Admitted' || String(p.serial || '').indexOf('OT-') === 0;
    var adv = Number(p.paid) || 0;
    var extra = isOt ? (Number(p.otFee) || 0) : 0;
    return {
        ref: p.serial || p.invoice || '—',
        name: p.name || '—',
        doctor: p.doctor || '—',
        cabin: p.room || '—',
        admitDate: p.date || '',
        admitTime: '',
        rate: null,
        isOt: isOt,
        otProcedure: p.otProcedure || '',
        otFee: extra,
        advance: adv,
        extra: extra,
        total: adv + extra
    };
}
function erpAdmissionReceiptDataFromBed(b) {
    if (!b) return null;
    var p = (typeof patients !== 'undefined' ? patients : []).find(function (x) { return x && x.bedId === b.id; });
    var d = p ? erpAdmissionReceiptDataFromPatient(p) : null;
    if (d) {
        d.cabin = b.name + (b.type ? ' (' + b.type + ')' : '');
        d.admitDate = b.admitDate || d.admitDate;
        d.admitTime = b.admitTime || '';
        d.rate = (b.rate !== undefined && b.rate !== null) ? Number(b.rate) : d.rate;
        d.doctor = b.doctor || d.doctor;
        d.name = b.patient || d.name;
        d.isOt = !!b.isOt || d.isOt;
        d.otProcedure = b.otProcedure || d.otProcedure;
        d.otFee = b.isOt ? (Number(b.otFee) || 0) : d.otFee;
        d.advance = Number(b.advancePaid) || 0;
        d.extra = d.isOt ? d.otFee : 0;
        d.total = d.advance + d.extra;
        return d;
    }
    var adv2 = Number(b.advancePaid) || 0;
    var extra2 = b.isOt ? (Number(b.otFee) || 0) : 0;
    return {
        ref: '—', name: b.patient || '—', doctor: b.doctor || '—',
        cabin: b.name + (b.type ? ' (' + b.type + ')' : ''),
        admitDate: b.admitDate || '', admitTime: b.admitTime || '',
        rate: (b.rate !== undefined && b.rate !== null) ? Number(b.rate) : null,
        isOt: !!b.isOt, otProcedure: b.otProcedure || '', otFee: extra2,
        advance: adv2, extra: extra2, total: adv2 + extra2
    };
}
function openAdmissionReceiptModal(d) {
    if (!d) return;
    var set = function (id, v) { var el = document.getElementById(id); if (el) el.innerText = v; };
    set('ar-receipt-no', 'রসিদ নং: ' + (d.ref || '—'));
    set('ar-date-time', 'তারিখ: ' + erpShowDate(d.admitDate) + (d.admitTime ? ' • ' + erpFmtTime12(d.admitTime) : ''));
    set('ar-patient-name', d.name);
    set('ar-doctor-name', (d.doctor || '').split('(')[0].trim() || '—');
    set('ar-cabin-name', d.cabin);
    set('ar-admit-date', erpShowDate(d.admitDate) + (d.admitTime ? ' • ' + erpFmtTime12(d.admitTime) : ''));
    set('ar-rate', (d.rate !== null && d.rate !== undefined) ? (Number(d.rate).toLocaleString() + ' ৳') : '—');
    set('ar-serial', d.ref || '—');
    var otRow = document.getElementById('ar-ot-row');
    if (otRow) otRow.style.display = d.isOt ? '' : 'none';
    set('ar-ot-procedure', d.otProcedure || 'OT Surgery');
    set('ar-ot-fee', Number(d.otFee || 0).toLocaleString() + ' ৳');
    set('ar-extra-label', d.isOt ? 'অতিরিক্ত চার্জ (OT চার্জ / প্যাকেজ)' : 'অতিরিক্ত চার্জ');
    set('ar-advance', Number(d.advance || 0).toLocaleString());
    set('ar-extra', Number(d.extra || 0).toLocaleString());
    set('ar-total', Number(d.total || 0).toLocaleString());
    var m = document.getElementById('admission-receipt-modal');
    if (m) m.style.display = 'flex';
}
function closeAdmissionReceiptModal() {
    var m = document.getElementById('admission-receipt-modal');
    if (m) m.style.display = 'none';
}
function printAdmissionReceipt() {
    document.body.classList.add('printing-admission-receipt');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-admission-receipt'); }, 600);
}
function printAdmissionReceiptForBed(bedId) {
    var b = (typeof beds !== 'undefined' ? beds : []).find(function (x) { return x && x.id === bedId; });
    if (!b) return;
    openAdmissionReceiptModal(erpAdmissionReceiptDataFromBed(b));
    printAdmissionReceipt();
}
function printAdmissionReceiptForPatient(uid) {
    var p = (typeof patients !== 'undefined' ? patients : []).find(function (x) { return x && x.uid === uid; });
    if (!p) return;
    openAdmissionReceiptModal(erpAdmissionReceiptDataFromPatient(p));
    printAdmissionReceipt();
}

function onClickVisualCabinCard(bedId, event) {
    if (event) event.stopPropagation();
    const b = beds.find(x => x.id === bedId);
    if (!b) return;

    if (b.status === 'Booked') {
        openDischargePanel(b.id, event);
        return;
    }

    currentSelectedCabinId = b.id;
    document.getElementById('selected-cabin-id').value = b.id;
    document.getElementById('selected-cabin-display').value = `${b.floor} — ${b.name} (${b.type})`;
    document.getElementById('selected-cabin-badge').innerText = `✓ ${b.floor} - ${b.name} (${b.rate}৳)`;
    document.getElementById('ipd-cabin-rate').value = b.rate;
    renderAll();

    const nameInput = document.getElementById('ipd-patient-name');
    nameInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
    setTimeout(() => nameInput.focus(), 200);
}

function setIpdAdmitMode(mode) {
    const typeInp = document.getElementById('ipd-admit-type');
    const btnNorm = document.getElementById('btn-admit-mode-normal');
    const btnOt = document.getElementById('btn-admit-mode-ot');
    const otBox = document.getElementById('ipd-ot-fields-box');
    const subBtn = document.getElementById('btn-ipd-admit-submit');
    const procInp = document.getElementById('ipd-ot-procedure');
    if (typeInp) typeInp.value = mode;
    if (mode === 'ot') {
        if (btnNorm) btnNorm.className = 'btn btn-outline-secondary btn-sm w-100 py-2';
        if (btnOt) btnOt.className = 'btn btn-danger btn-sm w-100 py-2';
        if (otBox) otBox.style.display = 'flex';
        if (subBtn) {
            subBtn.className = 'btn btn-danger btn-sm w-100 py-2';
            subBtn.innerText = '🔪 OT রোগী কেবিন ভর্তি নিশ্চিত করুন (OT Patient Admitted)';
        }
        if (procInp) procInp.required = true;
    } else {
        if (btnNorm) btnNorm.className = 'btn btn-primary btn-sm w-100 py-2';
        if (btnOt) btnOt.className = 'btn btn-outline-secondary btn-sm w-100 py-2';
        if (otBox) otBox.style.display = 'none';
        if (subBtn) {
            subBtn.className = 'btn btn-primary btn-sm w-100 py-2';
            subBtn.innerText = '✓ কেবিন ভর্তি নিশ্চিত করুন';
        }
        if (procInp) procInp.required = false;
    }
}

function confirmVisualCabinAdmission(e) {
    e.preventDefault();
    const cabId = Number(document.getElementById('selected-cabin-id').value);
    const patName = document.getElementById('ipd-patient-name').value.trim();
    const phone = document.getElementById('ipd-patient-phone').value.trim() || '01700000000';
    const age = Number(document.getElementById('ipd-patient-age').value) || 35;
    const docName = document.getElementById('ipd-doctor').value;
    const rate = Number(document.getElementById('ipd-cabin-rate').value) || 1500;
    const advPaid = Number(document.getElementById('ipd-advance-paid').value) || 0;
    const admitMode = document.getElementById('ipd-admit-type')?.value || 'normal';
    const isOt = admitMode === 'ot';
    const otProcedure = isOt ? (document.getElementById('ipd-ot-procedure')?.value.trim() || 'OT Surgery') : '';
    const otDate = isOt ? (document.getElementById('ipd-ot-date')?.value || erpTodayStr()) : '';
    const otFee = isOt ? (Number(document.getElementById('ipd-ot-fee')?.value) || 0) : 0;

    const b = beds.find(x => x.id === cabId);
    if (!b || b.status === 'Booked') {
        document.getElementById('admit-room-alert').innerHTML = `<div class="alert alert-danger py-2 small">নিচের তালিকা থেকে একটি খালি (সবুজ) কেবিন সিলেক্ট করুন।</div>`;
        return;
    }

    b.status = 'Booked';
    b.patient = patName;
    b.doctor = docName;
    b.rate = rate;
    b.admitDate = (document.getElementById('ipd-admit-date') || {}).value || erpTodayStr();
    b.admitTime = erpNowTime24();
    b.advancePaid = advPaid;
    b.isOt = isOt;
    b.otProcedure = otProcedure;
    b.otDate = otDate;
    b.otFee = otFee;
    b.medicineDue = 0;
    b.medicineItems = [];
    b.labDue = 0;
    b.labItems = [];

    const serial = (isOt ? 'OT-' : 'IPD-') + (patients.length + 1);
    const uid = 'P-' + Math.floor(10000 + Math.random() * 90000);
    const roomLabel = isOt ? `${b.name} (${b.type}) • 🔪 OT: ${otProcedure}` : `${b.name} (${b.type})`;

    patients.push({
        date: (document.getElementById('ipd-admit-date') || {}).value || erpTodayStr(),
        serial, uid,
        name: patName,
        phone, age,
        gender: 'Male',
        blood: 'জানা নেই',
        doctor: docName,
        room: roomLabel,
        bedId: b.id,
        status: isOt ? 'OT Admitted' : 'Admitted',
        bookingType: isOt ? 'OT Patient Admitted' : 'Cabin Admit',
        otProcedure,
        otFee,
        invoice: 'INV-' + Math.floor(100 + Math.random() * 900),
        method: 'Cash',
        paid: advPaid
    });

    const nextFree = beds.find(x => x.status === 'Free');
    if (nextFree) {
        currentSelectedCabinId = nextFree.id;
        document.getElementById('selected-cabin-id').value = nextFree.id;
        document.getElementById('selected-cabin-display').value = `${nextFree.floor} — ${nextFree.name} (${nextFree.type})`;
        document.getElementById('selected-cabin-badge').innerText = `✓ ${nextFree.floor} - ${nextFree.name}`;
        document.getElementById('ipd-cabin-rate').value = nextFree.rate;
    }

    saveState();
    document.getElementById('admit-room-alert').innerHTML = isOt
        ? `<div class="alert alert-danger py-2 small">🔪 <strong>OT Patient Admitted: ${patName}</strong> (${otProcedure} • OT চার্জ: ${otFee.toLocaleString()} ৳) কেবিন <strong>${b.name}</strong>-এ ভর্তি হয়েছেন। <button type="button" class="btn btn-sm btn-primary ms-2" onclick="printAdmissionReceiptForBed(${cabId})">🖨️ প্রিন্ট রসিদ</button></div>`
        : `<div class="alert alert-success py-2 small">✓ <strong>${patName}</strong> কেবিন <strong>${b.name}</strong>-এ ভর্তি হয়েছেন (অগ্রিম: ${advPaid} ৳)। <button type="button" class="btn btn-sm btn-primary ms-2" onclick="printAdmissionReceiptForBed(${cabId})">🖨️ প্রিন্ট রসিদ</button></div>`; // v5.3.28: ভর্তির সাফল্য মেসেজেই রসিদ প্রিন্ট
    document.getElementById('ipd-patient-name').value = '';
    document.getElementById('ipd-patient-phone').value = '';
    if (document.getElementById('ipd-ot-procedure')) document.getElementById('ipd-ot-procedure').value = '';
}

function setDocFilterDate(dt) {
    selectedDocDate = dt;
    if (dt !== 'ALL') {
        document.getElementById('doc-filter-date').value = dt;
    }
    document.getElementById('btn-date-today').className = dt === erpTodayStr() ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline-secondary';
    document.getElementById('btn-date-yesterday').className = dt === erpYesterdayStr() ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline-secondary';
    document.getElementById('btn-date-all').className = dt === 'ALL' ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline-secondary';

    document.getElementById('doc-table-date-label').innerText = dt === 'ALL' ? 'সকল তারিখের সম্মিলিত হিসাব' : `তারিখ: ${dt}`;
    renderAll();
}

function getDocPatientsForDate(doc, dt) {
    if (!doc.dateCounts) doc.dateCounts = {};
    if (dt === 'ALL') {
        const regAll = patients.filter(p => p.doctor === doc.name && p.status !== 'Cancelled').length;
        const extraAll = Object.values(doc.dateCounts).reduce((a, b) => a + Number(b), 0);
        return regAll + extraAll;
    } else {
        const regOnDate = patients.filter(p => p.doctor === doc.name && p.status !== 'Cancelled' && (p.date || '2026-11-19') === dt).length;
        const extraOnDate = Number(doc.dateCounts[dt]) || 0;
        return regOnDate + extraOnDate;
    }
}

function updateDocRateField(docId, field, val) {
    // v5.3.17: ডাক্তারের রেট/রোগী সংখ্যা শুধু অ্যাডমিন বদলাতে পারে (C4)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const doc = doctors.find(d => d.id === docId);
    if (!doc) return;
    if (!doc.dateCounts) doc.dateCounts = {};
    const targetDate = selectedDocDate === 'ALL' ? erpTodayStr() : selectedDocDate;
    if (field === 'totalPatients') {
        const regCount = patients.filter(p => p.doctor === doc.name && (p.date || '2026-11-19') === targetDate).length;
        doc.dateCounts[targetDate] = Math.max(0, Number(val) - regCount);
    } else {
        doc[field] = Number(val) || 0;
    }
    saveState();
}

function quickPayDocDue(docId) {
    // v5.3.17: ডাক্তারকে পেমেন্ট শুধু অ্যাডমিন দিতে পারে — নিজের পেমেন্ট নিজে নয় (C4)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const doc = doctors.find(d => d.id === docId);
    if (!doc) return;
    const targetDate = selectedDocDate === 'ALL' ? erpTodayStr() : selectedDocDate;
    const pats = getDocPatientsForDate(doc, selectedDocDate);
    const totalPayable = pats * doc.docShare;
    const paidList = doctorPayouts.filter(x => x.doctor === doc.name && (selectedDocDate === 'ALL' || (x.date || '2026-11-19') === selectedDocDate));
    const alreadyPaid = paidList.reduce((s, x) => s + Number(x.amount), 0);
    const due = totalPayable - alreadyPaid;
    if (due <= 0) return;

    const voucher = 'DOC-' + Math.floor(900 + Math.random() * 99);
    doctorPayouts.push({
        date: targetDate,
        voucher,
        doctor: doc.name,
        patientCount: pats,
        amount: due,
        method: 'Cash',
        note: `${pats} জন রোগী × ${doc.docShare}৳`
    });
    saveState();
}

function addStaffMember(e) {
    e.preventDefault();
    // v5.3.17: স্টাফ যোগ শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const name = document.getElementById('st-name').value.trim();
    const role = document.getElementById('st-role').value;
    const salary = Math.max(0, Number(document.getElementById('st-salary').value) || 0);
    const paid = Math.max(0, Number(document.getElementById('st-paid').value) || 0);
    if (!name) return;

    staffMembers.push({
        id: Date.now(),
        name,
        role,
        salary,
        paid,
        date: (document.getElementById('st-date') || {}).value || erpTodayStr()
    });
    document.getElementById('st-name').value = '';
    document.getElementById('st-salary').value = '';
    document.getElementById('st-paid').value = '0';
    saveState();
}

function updateStaffField(staffId, field, val) {
    // v5.3.17: স্টাফের বেতন/তথ্য এডিট শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const st = staffMembers.find(x => x.id === staffId);
    if (!st) return;
    st[field] = Math.max(0, Number(val) || 0);
    saveState();
}

function payFullStaffSalary(staffId) {
    // v5.3.17: পুরো বেতন দেওয়া শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const st = staffMembers.find(x => x.id === staffId);
    if (!st) return;
    st.paid = st.salary;
    saveState();
}

function deleteStaffMember(staffId) {
    // v5.3.7 (ex-v5.3.4): ডিলিট শুধু অ্যাডমিন করতে পারবে — রিসেপশনসহ অন্য কোনো রোল নয়।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const st0 = staffMembers.find(x => x.id === staffId);
    if (st0) erpAddAuditLog('স্টাফ ডিলিট', st0.name + ' — বেতন ' + (st0.salary || 0) + ' ৳');
    staffMembers = staffMembers.filter(x => x.id !== staffId);
    saveState();
}

// v5.3.25: ডাক্তারের রেফারেন্স গোনা — রোগী / ল্যাব মেমো / প্রেসক্রিপশন / পেমেন্ট ভাউচার।
function erpDoctorRefCount(d) {
    var name = d && d.name;
    var pats = patients.filter(function (p) { return p.doctor === name && p.status !== 'Cancelled'; }).length;
    var memos = labReports.filter(function (l) { return l.refDoc === name; }).length;
    var rxs = prescriptions.filter(function (r) { return r.doctor === name; }).length;
    var pays = doctorPayouts.filter(function (x) { return x.doctor === name; }).length;
    return { patients: pats, memos: memos, prescriptions: rxs, payouts: pays, total: pats + memos + rxs + pays };
}
var erpPendingDeleteDocId = null;
function askDeleteDoctor(docId) {
    // v5.3.25: ডাক্তার মোছা শুধু অ্যাডমিন করতে পারবে।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var d = doctors.find(function (x) { return x.id === docId; });
    if (!d) return;
    var refs = erpDoctorRefCount(d);
    var titleEl = document.getElementById('doc-delete-title');
    var msgEl = document.getElementById('doc-delete-msg');
    var delBtn = document.getElementById('doc-delete-confirm-btn');
    if (refs.total > 0) {
        if (titleEl) titleEl.innerText = '⚠️ ডাক্তার মোছা যাবে না';
        if (msgEl) msgEl.innerHTML = '<div class="alert alert-warning py-2 small">এই ডাক্তারের রেফারেন্স আছে — রোগী ' + refs.patients + ' জন, ল্যাব মেমো ' + refs.memos + 'টি, প্রেসক্রিপশন ' + refs.prescriptions + 'টি, পেমেন্ট ' + refs.payouts + 'টি। রেফারেন্স থাকা ডাক্তার মোছা যায় না।</div>';
        if (delBtn) delBtn.style.display = 'none';
    } else {
        if (titleEl) titleEl.innerText = '🗑️ ডাক্তার মুছুন';
        if (msgEl) msgEl.innerHTML = '<div class="alert alert-warning py-2 small">"<strong>' + d.name + '</strong>" ডাক্তারকে তালিকা থেকে মুছে দেব? এই ডাক্তারের কোনো রোগী বা মেমো নেই।</div>';
        if (delBtn) delBtn.style.display = '';
    }
    erpPendingDeleteDocId = docId;
    var m = document.getElementById('doc-delete-modal');
    if (m) m.style.display = 'flex';
}
function cancelDeleteDoctor() {
    erpPendingDeleteDocId = null;
    var m = document.getElementById('doc-delete-modal');
    if (m) m.style.display = 'none';
}
function confirmDeleteDoctor() {
    // v5.3.25: ডাক্তার মোছা শুধু অ্যাডমিন করতে পারবে (সার্ভারেও 403 — only-added যাচাই)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var docId = erpPendingDeleteDocId;
    if (docId === null || docId === undefined) return;
    var d = doctors.find(function (x) { return x.id === docId; });
    if (!d) { cancelDeleteDoctor(); return; }
    // মুছের আগে আবার রেফারেন্স যাচাই — রেফারেন্স থাকলে মোছা হবে না।
    if (erpDoctorRefCount(d).total > 0) { cancelDeleteDoctor(); return; }
    erpAddAuditLog('ডাক্তার ডিলিট', d.name);
    doctors = doctors.filter(function (x) { return x.id !== docId; });
    saveState();
    cancelDeleteDoctor();
    renderAll();
    var al = document.getElementById('newdoc-alert');
    if (al) al.innerHTML = '<div class="alert alert-warning py-2 small">🗑️ <strong>' + d.name + '</strong> ডাক্তারকে তালিকা থেকে মুছে দেওয়া হয়েছে।</div>';
}

// v5.3.26: ডিসচার্জ বিলের হিসাব — মোট (gross) = totalCleared + discount;
// মোট জমা = অগ্রিম + রিলিজে পরিশোধ; বকেয়া = মোট বিল − মোট জমা (০-এর নিচে নয়);
// ফেরত = মোট জমা − মোট বিল (০-এর নিচে নয়)।
function erpDischargeBillTotals(d) {
    var total = Number(d.totalCleared) || 0;
    var discount = Number(d.discount) || 0;
    var gross = total + discount;
    var advance = Number(d.advancePaid) || 0;
    var paidNow = Number(d.paidNow) || 0;
    var totalPaid = advance + paidNow;
    var due = Math.max(0, total - totalPaid);
    var refund = Math.max(0, totalPaid - total);
    return { gross: gross, total: total, discount: discount, advance: advance, paidNow: paidNow, totalPaid: totalPaid, due: due, refund: refund };
}
// v5.3.26: হিস্ট্রিতে বিলের ছাড় ঠিক করা — শুধু অ্যাডমিন। রোগী পুরো বিল
// পরিশোধ করে ফেললেও অ্যাডমিন পরে আরও ছাড় দিতে পারবে; বেশি জমা ফেরত হিসেবে দেখাবে।
var erpPendingEditDisNo = null;
function askEditDischargeBill(disNo) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var d = dischargedHistory.find(function (x) { return x.disNo === disNo; });
    if (!d) return;
    erpPendingEditDisNo = disNo;
    var t = erpDischargeBillTotals(d);
    var sumEl = document.getElementById('dis-bill-edit-summary');
    if (sumEl) sumEl.innerHTML = '<div class="alert alert-light border py-2 small mb-0">ভাউচার: <strong>' + d.disNo + '</strong> • রোগী: <strong>' + d.patient + '</strong> • কেবিন: ' + (d.cabin || '') + ' • তারিখ: ' + erpShowDate(d.dateTime || d.date) + '</div>';
    var curEl = document.getElementById('dis-bill-edit-current');
    if (curEl) curEl.innerHTML = '<div class="row g-2 text-center">'
        + '<div class="col-4"><div class="border rounded p-1"><small class="text-muted d-block">মোট বিল</small><strong class="num-font">' + t.total.toLocaleString() + ' ৳</strong></div></div>'
        + '<div class="col-4"><div class="border rounded p-1"><small class="text-muted d-block">ছাড়</small><strong class="num-font text-success">' + t.discount.toLocaleString() + ' ৳</strong></div></div>'
        + '<div class="col-4"><div class="border rounded p-1"><small class="text-muted d-block">মোট জমা</small><strong class="num-font">' + t.totalPaid.toLocaleString() + ' ৳</strong></div></div>'
        + '</div>';
    var inp = document.getElementById('dis-bill-edit-discount');
    if (inp) inp.value = t.discount;
    var errEl = document.getElementById('dis-bill-edit-error');
    if (errEl) errEl.innerHTML = '';
    updateDischargeBillEditLive();
    var m = document.getElementById('dis-bill-edit-modal');
    if (m) m.style.display = 'flex';
}
function updateDischargeBillEditLive() {
    var d = dischargedHistory.find(function (x) { return x.disNo === erpPendingEditDisNo; });
    var liveEl = document.getElementById('dis-bill-edit-live');
    if (!d || !liveEl) return;
    var t = erpDischargeBillTotals(d);
    var inp = document.getElementById('dis-bill-edit-discount');
    var nd = inp ? Number(inp.value) : NaN;
    var errEl = document.getElementById('dis-bill-edit-error');
    var err = '';
    if (isNaN(nd)) err = 'ছাড়ের টাকা লিখুন।';
    else if (nd < 0) err = 'ছাড় ০-এর কম হতে পারবে না।';
    else if (nd > t.gross) err = 'ছাড় মোট বিলের (' + t.gross.toLocaleString() + ' ৳) বেশি হতে পারবে না।';
    if (errEl) errEl.innerHTML = err ? '<div class="alert alert-danger py-2 small">' + err + '</div>' : '';
    if (err) { liveEl.innerHTML = ''; return; }
    var newTotal = Math.max(0, t.gross - nd);
    var newDue = Math.max(0, newTotal - t.totalPaid);
    var newRefund = Math.max(0, t.totalPaid - newTotal);
    var line = '<div class="alert alert-info py-2 small mb-0">নতুন মোট বিল: <strong>' + newTotal.toLocaleString() + ' ৳</strong>';
    if (newRefund > 0) line += ' • <span class="text-success fw-bold">↩️ ফেরত দিতে হবে ' + newRefund.toLocaleString() + ' ৳</span>';
    else if (newDue > 0) line += ' • <span class="text-danger fw-bold">বাকি ' + newDue.toLocaleString() + ' ৳</span>';
    else line += ' • <span class="text-success fw-bold">✓ সম্পূর্ণ পরিশোধিত</span>';
    line += '</div>';
    liveEl.innerHTML = line;
}
function cancelEditDischargeBill() {
    erpPendingEditDisNo = null;
    var m = document.getElementById('dis-bill-edit-modal');
    if (m) m.style.display = 'none';
}
function saveEditDischargeBill() {
    // v5.3.26: বিলের ছাড় ঠিক করা শুধু অ্যাডমিন (সার্ভারেও 403 — discharged_edit_forbidden)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var d = dischargedHistory.find(function (x) { return x.disNo === erpPendingEditDisNo; });
    if (!d) { cancelEditDischargeBill(); return; }
    var t = erpDischargeBillTotals(d);
    var inp = document.getElementById('dis-bill-edit-discount');
    var nd = inp ? Number(inp.value) : NaN;
    if (isNaN(nd) || nd < 0 || nd > t.gross) { updateDischargeBillEditLive(); return; }
    var oldDisc = t.discount;
    var oldTotal = t.total;
    var newTotal = Math.max(0, t.gross - nd);
    d.discount = nd;
    d.totalCleared = newTotal;
    // ভাউচারের হিসাব ঠিক রাখতে prevDue-ও নতুন মোট অনুযায়ী বসানো।
    d.prevDue = Math.max(0, newTotal - t.advance);
    d.balanceAfter = Math.max(0, (newTotal - t.advance) - t.paidNow);
    erpAddAuditLog('বিল এডিট', d.disNo + ' • ' + d.patient + ' — ছাড় ' + oldDisc.toLocaleString() + ' ৳ → ' + nd.toLocaleString() + ' ৳, মোট ' + oldTotal.toLocaleString() + ' ৳ → ' + newTotal.toLocaleString() + ' ৳');
    saveState();
    cancelEditDischargeBill();
    renderAll();
}
// v5.3.26: ডিসচার্জ বিল মোছা — শুধু অ্যাডমিন। শুধু dischargedHistory-র
// রেকর্ড মুছে যাবে — রোগী ডিসচার্জ অবস্থাতেই থাকবে, বেড খালিই থাকবে,
// ফার্মেসি/ল্যাবের পরিশোধ করা বকেয়া আবার বকেয়া হবে না।
var erpPendingDeleteDisNo = null;
function askDeleteDischargeBill(disNo) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var d = dischargedHistory.find(function (x) { return x.disNo === disNo; });
    if (!d) return;
    erpPendingDeleteDisNo = disNo;
    var t = erpDischargeBillTotals(d);
    var msgEl = document.getElementById('dis-bill-delete-msg');
    if (msgEl) msgEl.innerHTML = '<div class="alert alert-warning py-2 small">ভাউচার: <strong>' + d.disNo + '</strong> • রোগী: <strong>' + d.patient + '</strong> • কেবিন: ' + (d.cabin || '') + ' • তারিখ: ' + erpShowDate(d.dateTime || d.date) + '<br>মোট বিল: <strong>' + t.total.toLocaleString() + ' ৳</strong> • ছাড়: ' + t.discount.toLocaleString() + ' ৳ • মোট জমা: ' + t.totalPaid.toLocaleString() + ' ৳</div>';
    var m = document.getElementById('dis-bill-delete-modal');
    if (m) m.style.display = 'flex';
}
function cancelDeleteDischargeBill() {
    erpPendingDeleteDisNo = null;
    var m = document.getElementById('dis-bill-delete-modal');
    if (m) m.style.display = 'none';
}
function confirmDeleteDischargeBill() {
    // v5.3.26: ডিসচার্জ বিল মোছা শুধু অ্যাডমিন (সার্ভারেও 403 — discharged_edit_forbidden)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var disNo = erpPendingDeleteDisNo;
    if (!disNo) return;
    var d = dischargedHistory.find(function (x) { return x.disNo === disNo; });
    if (!d) { cancelDeleteDischargeBill(); return; }
    erpAddAuditLog('ডিসচার্জ বিল ডিলিট', d.disNo + ' • ' + d.patient + ' — মোট ' + (Number(d.totalCleared) || 0).toLocaleString() + ' ৳');
    dischargedHistory = dischargedHistory.filter(function (x) { return x.disNo !== disNo; });
    saveState();
    cancelDeleteDischargeBill();
    renderAll();
}
// v5.3.26: ব্যয়ের খাত — দুই ফর্মের নিজের তালিকা (দ্রুত এন্ট্রি ফর্মের নামগুলো সামান্য আলাদা)।
var ERP_EXP_CAT_BUILTIN_ADMIN = ['ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ', 'বিদ্যুৎ, গ্যাস ও জেনারেটর বিল', 'ল্যাব রিএজেন্ট ও মেশিনারি প্রজেক্ট', 'কেবিন সংস্কার ও নতুন প্রজেক্ট', 'ফার্মেসি ওষুধ পাইকারি ক্রয়', 'মার্কেটিং, সাইনবোর্ড ও প্রিন্টিং', 'অফিস খরচ ও আপ্যায়ন', 'অন্যান্য ব্যয়'];
var ERP_EXP_CAT_BUILTIN_QUICK = ['ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ', 'বিদ্যুৎ ও জেনারেটর বিল', 'ল্যাব রিএজেন্ট ও মেশিনারি', 'কেবিন সংস্কার ও প্রজেক্ট খরচ', 'অফিস, প্রিন্টিং ও আপ্যায়ন'];
var ERP_EXP_CAT_EMOJI = {
    'ক্লিনিক ভাড়া ও রক্ষণাবেক্ষণ': '🏢 ',
    'বিদ্যুৎ, গ্যাস ও জেনারেটর বিল': '⚡ ',
    'বিদ্যুৎ ও জেনারেটর বিল': '⚡ ',
    'ল্যাব রিএজেন্ট ও মেশিনারি প্রজেক্ট': '🧪 ',
    'ল্যাব রিএজেন্ট ও মেশিনারি': '🧪 ',
    'কেবিন সংস্কার ও নতুন প্রজেক্ট': '🏗️ ',
    'কেবিন সংস্কার ও প্রজেক্ট খরচ': '🏗️ ',
    'ফার্মেসি ওষুধ পাইকারি ক্রয়': '💊 ',
    'মার্কেটিং, সাইনবোর্ড ও প্রিন্টিং': '📢 ',
    'অফিস খরচ ও আপ্যায়ন': '☕ ',
    'অফিস, প্রিন্টিং ও আপ্যায়ন': '☕ ',
    'অন্যান্য ব্যয়': '📌 '
};
// v5.3.26: দুই ব্যয় ফর্মের ড্রপডাউনে নিজের খাতগুলো যোগ করা (বেছে নেওয়া মান ধরে রেখে)।
function renderExpenseCategoryDropdowns() {
    var customs = (typeof expenseCategories !== 'undefined' && Array.isArray(expenseCategories)) ? expenseCategories : [];
    [['adm-exp-cat', ERP_EXP_CAT_BUILTIN_ADMIN], ['exp-cat', ERP_EXP_CAT_BUILTIN_QUICK]].forEach(function (pair) {
        var sel = document.getElementById(pair[0]);
        if (!sel) return;
        var cur = sel.value;
        var html = '';
        pair[1].forEach(function (name) {
            html += '<option value="' + name + '">' + (ERP_EXP_CAT_EMOJI[name] || '') + name + '</option>';
        });
        customs.forEach(function (c) {
            var name = c && c.name;
            if (!name) return;
            if (pair[1].indexOf(name) !== -1) return;
            html += '<option value="' + name + '">' + name + '</option>';
        });
        sel.innerHTML = html;
        if (cur) {
            var found = false;
            for (var i = 0; i < sel.options.length; i++) { if (sel.options[i].value === cur) { found = true; break; } }
            if (found) sel.value = cur;
        }
    });
    // নিজের খাতের তালিকা (মোছার বাটনসহ — শুধু অ্যাডমিন)।
    var listEl = document.getElementById('adm-exp-cat-custom-list');
    if (listEl) {
        var isAdmin = (typeof currentUserRole !== 'undefined' && currentUserRole === 'admin');
        listEl.innerHTML = customs.map(function (c, idx) {
            var name = c && c.name;
            if (!name) return '';
            return '<span class="badge bg-light text-dark border py-1 px-2">' + name
                + (isAdmin ? ' <button type="button" class="btn btn-sm p-0 ms-1 text-danger" title="খাত মুছুন" onclick="deleteExpenseCategoryAt(' + idx + ')">×</button>' : '')
                + '</span>';
        }).join('');
    }
}
// v5.3.26: ব্যয়ের খাত যোগ করা — শুধু অ্যাডমিন (নাম লাগবে, একই নাম দুইবার নয়, ৬০ অক্ষরের মধ্যে)।
function addExpenseCategory() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var inp = document.getElementById('adm-exp-new-cat');
    var msgEl = document.getElementById('adm-exp-cat-msg');
    var name = inp ? inp.value.trim() : '';
    function catMsg(html) { if (msgEl) msgEl.innerHTML = html; }
    if (!name) { catMsg('<div class="alert alert-warning py-1 small mb-0">খাতের নাম লিখুন।</div>'); return; }
    if (name.length > 60) { catMsg('<div class="alert alert-warning py-1 small mb-0">খাতের নাম ৬০ অক্ষরের মধ্যে হতে হবে।</div>'); return; }
    var all = ERP_EXP_CAT_BUILTIN_ADMIN.concat(ERP_EXP_CAT_BUILTIN_QUICK);
    var exists = all.some(function (n) { return n.toLowerCase() === name.toLowerCase(); })
        || (Array.isArray(expenseCategories) && expenseCategories.some(function (c) { return c && c.name && c.name.toLowerCase() === name.toLowerCase(); }));
    if (exists) { catMsg('<div class="alert alert-warning py-1 small mb-0">"' + name + '" খাতটি আগেই আছে।</div>'); return; }
    if (!Array.isArray(expenseCategories)) expenseCategories = [];
    expenseCategories.push({ name: name });
    erpAddAuditLog('খাত যোগ', name);
    if (inp) inp.value = '';
    catMsg('<div class="alert alert-success py-1 small mb-0">✓ "' + name + '" খাত যোগ হয়েছে — ড্রপডাউনে পাবেন।</div>');
    saveState();
}
// v5.3.26: ব্যয়ের খাত মোছা — শুধু অ্যাডমিন; কোনো ব্যয়ে ব্যবহার হলে মোছা যাবে না।
function erpExpenseCategoryUsed(name) {
    return otherExpenses.some(function (ex) { return ex && ex.category === name; });
}
function deleteExpenseCategoryAt(idx) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var c = Array.isArray(expenseCategories) ? expenseCategories[idx] : null;
    if (c && c.name) deleteExpenseCategory(c.name);
}
function deleteExpenseCategory(name) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var msgEl = document.getElementById('adm-exp-cat-msg');
    function catMsg(html) { if (msgEl) msgEl.innerHTML = html; }
    if (!name) return;
    if (erpExpenseCategoryUsed(name)) {
        var n = otherExpenses.filter(function (ex) { return ex && ex.category === name; }).length;
        catMsg('<div class="alert alert-warning py-1 small mb-0">"' + name + '" খাত মোছা যাবে না — এই খাতে ' + n + 'টি ব্যয় আছে।</div>');
        return;
    }
    expenseCategories = (Array.isArray(expenseCategories) ? expenseCategories : []).filter(function (c) { return !(c && c.name === name); });
    erpAddAuditLog('খাত ডিলিট', name);
    catMsg('<div class="alert alert-warning py-1 small mb-0">🗑️ "' + name + '" খাত মুছে দেওয়া হয়েছে।</div>');
    saveState();
}

// v5.3.27: বেতনের বিল্ট-ইন পদ (স্টাফ ফর্মের ড্রপডাউনে প্রথমে দেখায়)।
var ERP_SALARY_POS_BUILTIN = ['সিনিয়র নার্স', 'ল্যাব টেকনিশিয়ান', 'রিসেপশনিস্ট', 'ফার্মাসিস্ট', 'ম্যানেজার', 'ওয়ার্ড বয় / ক্লিনার'];
// v5.3.27: স্টাফ ফর্মের পদবি ড্রপডাউনে নিজের পদগুলো যোগ করা (বেছে নেওয়া মান ধরে রেখে)।
function renderSalaryPositionDropdown() {
    var sel = document.getElementById('st-role');
    if (!sel) return;
    var cur = sel.value;
    var customs = (typeof salaryPositions !== 'undefined' && Array.isArray(salaryPositions)) ? salaryPositions : [];
    var html = '';
    ERP_SALARY_POS_BUILTIN.forEach(function (name) {
        html += '<option value="' + name + '">' + name + '</option>';
    });
    customs.forEach(function (c) {
        var name = c && c.name;
        if (!name) return;
        if (ERP_SALARY_POS_BUILTIN.indexOf(name) !== -1) return;
        html += '<option value="' + name + '">' + name + '</option>';
    });
    sel.innerHTML = html;
    if (cur) {
        var found = false;
        for (var i = 0; i < sel.options.length; i++) { if (sel.options[i].value === cur) { found = true; break; } }
        if (found) sel.value = cur;
    }
    // নিজের পদের তালিকা (মোছার বাটনসহ — শুধু অ্যাডমিন)।
    var listEl = document.getElementById('st-role-custom-list');
    if (listEl) {
        var isAdmin = (typeof currentUserRole !== 'undefined' && currentUserRole === 'admin');
        listEl.innerHTML = customs.map(function (c, idx) {
            var name = c && c.name;
            if (!name) return '';
            return '<span class="badge bg-light text-dark border py-1 px-2">' + name
                + (isAdmin ? ' <button type="button" class="btn btn-sm p-0 ms-1 text-danger" title="পদ মুছুন" onclick="deleteSalaryPositionAt(' + idx + ')">×</button>' : '')
                + '</span>';
        }).join('');
    }
}
// v5.3.27: বেতনের পদ যোগ করা — শুধু অ্যাডমিন (নাম লাগবে, একই নাম দুইবার নয়, ৬০ অক্ষরের মধ্যে)।
function addSalaryPosition() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var inp = document.getElementById('st-new-role');
    var msgEl = document.getElementById('st-role-msg');
    var name = inp ? inp.value.trim() : '';
    function posMsg(html) { if (msgEl) msgEl.innerHTML = html; }
    if (!name) { posMsg('<div class="alert alert-warning py-1 small mb-0">পদের নাম লিখুন।</div>'); return; }
    if (name.length > 60) { posMsg('<div class="alert alert-warning py-1 small mb-0">পদের নাম ৬০ অক্ষরের মধ্যে হতে হবে।</div>'); return; }
    var exists = ERP_SALARY_POS_BUILTIN.some(function (n) { return n.toLowerCase() === name.toLowerCase(); })
        || (Array.isArray(salaryPositions) && salaryPositions.some(function (c) { return c && c.name && c.name.toLowerCase() === name.toLowerCase(); }));
    if (exists) { posMsg('<div class="alert alert-warning py-1 small mb-0">"' + name + '" পদটি আগেই আছে।</div>'); return; }
    if (!Array.isArray(salaryPositions)) salaryPositions = [];
    salaryPositions.push({ name: name });
    erpAddAuditLog('পদ যোগ', name);
    if (inp) inp.value = '';
    posMsg('<div class="alert alert-success py-1 small mb-0">✓ "' + name + '" পদ যোগ হয়েছে — ড্রপডাউনে পাবেন।</div>');
    saveState();
}
// v5.3.27: বেতনের পদ মোছা — শুধু অ্যাডমিন; কোনো স্টাফে ব্যবহার হলে মোছা যাবে না।
function erpSalaryPositionUsed(name) {
    return (staffMembers || []).some(function (st) { return st && st.role === name; });
}
function deleteSalaryPositionAt(idx) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var c = Array.isArray(salaryPositions) ? salaryPositions[idx] : null;
    if (c && c.name) deleteSalaryPosition(c.name);
}
function deleteSalaryPosition(name) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var msgEl = document.getElementById('st-role-msg');
    function posMsg(html) { if (msgEl) msgEl.innerHTML = html; }
    if (!name) return;
    if (erpSalaryPositionUsed(name)) {
        var n = (staffMembers || []).filter(function (st) { return st && st.role === name; }).length;
        posMsg('<div class="alert alert-warning py-1 small mb-0">"' + name + '" পদ মোছা যাবে না — এই পদে ' + n + ' জন স্টাফ আছে।</div>');
        return;
    }
    salaryPositions = (Array.isArray(salaryPositions) ? salaryPositions : []).filter(function (c) { return !(c && c.name === name); });
    erpAddAuditLog('পদ ডিলিট', name);
    posMsg('<div class="alert alert-warning py-1 small mb-0">🗑️ "' + name + '" পদ মুছে দেওয়া হয়েছে।</div>');
    saveState();
}

function addAdminExpenseFromPanel(e) {
    e.preventDefault();
    // v5.3.17: খরচ যোগ শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const date = document.getElementById('adm-exp-date').value || erpTodayStr();
    const category = document.getElementById('adm-exp-cat').value;
    const note = document.getElementById('adm-exp-note').value.trim() || category;
    const amount = Number(document.getElementById('adm-exp-amount').value) || 0;
    if (amount <= 0) return;

    otherExpenses.push({
        id: Date.now(),
        date,
        voucher: 'EXP-' + Math.floor(110 + Math.random() * 880),
        category,
        note,
        amount,
        method: (document.getElementById('adm-exp-method') || {}).value || 'Cash'
    });
    document.getElementById('adm-exp-note').value = '';
    document.getElementById('adm-exp-amount').value = '';
    saveState();
}

function updateExpenseField(expId, field, val) {
    // v5.3.17: খরচ এডিট শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const ex = otherExpenses.find(x => x.id === expId);
    if (!ex) return;
    if (field === 'amount') {
        ex.amount = Math.max(0, Number(val) || 0);
    } else {
        ex[field] = val;
    }
    saveState();
}

function addClinicGeneralExpense(e) {
    e.preventDefault();
    // v5.3.17: খরচ যোগ শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const category = document.getElementById('exp-cat').value;
    const note = document.getElementById('exp-note').value.trim() || category;
    const amount = Number(document.getElementById('exp-amount').value) || 0;
    if (amount <= 0) return;

    otherExpenses.push({
        id: Date.now(),
        date: (document.getElementById('exp-date') || {}).value || erpTodayStr(),
        voucher: 'EXP-' + Math.floor(110 + Math.random() * 880),
        category,
        note,
        amount,
        method: (document.getElementById('exp-method') || {}).value || 'Cash'
    });
    document.getElementById('exp-note').value = '';
    document.getElementById('exp-amount').value = '';
    const al = document.getElementById('expense-add-alert');
    if (al) {
        al.innerHTML = `<div class="alert alert-success py-1 small">✓ ${category}: ${amount} ৳ যুক্ত হয়েছে।</div>`;
        setTimeout(() => { al.innerHTML = ''; }, 2500);
    }
    saveState();
}

function deleteClinicGeneralExpense(expId) {
    // v5.3.7 (ex-v5.3.4): ডিলিট শুধু অ্যাডমিন করতে পারবে — রিসেপশনসহ অন্য কোনো রোল নয়।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const ex0 = otherExpenses.find(x => x.id === expId);
    if (ex0) erpAddAuditLog('খরচ ডিলিট', (ex0.category || '') + ' — ' + (ex0.amount || 0) + ' ৳');
    otherExpenses = otherExpenses.filter(x => x.id !== expId);
    saveState();
}

function filterFloor(flr) {
    selectedFloorFilter = flr;
    const sel = document.getElementById('floor-dropdown-select');
    if (sel) sel.value = flr;
    const keys = ['ALL', '1st Floor', '2nd Floor', '3rd Floor', '4th Floor', '5th Floor'];
    document.querySelectorAll('#floor-filter-buttons button').forEach((btn, idx) => {
        btn.className = keys[idx] === flr ? 'btn btn-sm btn-primary floor-pill' : 'btn btn-sm btn-outline-secondary floor-pill';
    });
    renderAll();
}

function updateCabinField(bedId, field, value, event) {
    if (event) event.stopPropagation();
    // v5.3.17: কেবিনের রেট/ধরন শুধু অ্যাডমিন বদলাতে পারে (H9)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const b = beds.find(x => x.id === bedId);
    if (!b) return;
    if (field === 'rate') {
        b.rate = Number(value) || 0;
    } else if (field === 'type') {
        b.type = value;
        if (value === 'AC Cabin' && b.rate === 1500) b.rate = 2500;
        if (value === 'Non-AC Cabin' && b.rate === 2500) b.rate = 1500;
    }
    saveState();
}

function updateDocFee() {
    const sel = document.getElementById('p-doctor');
    const customWrap = document.getElementById('p-custom-doctor-wrap');
    const customInp = document.getElementById('p-custom-doctor');
    if (sel && sel.value === '__CUSTOM__') {
        if (customWrap) customWrap.style.display = '';
        if (customInp) customInp.required = true;
        return;
    }
    if (customWrap) customWrap.style.display = 'none';
    if (customInp) customInp.required = false;
    const doc = doctors.find(d => d.name === sel.value);
    if (doc) document.getElementById('p-doc-fee').value = doc.fee;
}

function onLabTestSelect() {
    // তালিকা থেকে ট্যাপ করলেই টেস্টটি নিচের সিলেক্টেড তালিকায় যোগ হয় (আগেরগুলো থাকে)
    const sel = document.getElementById('lab-test-select');
    const id = sel && sel.value ? Number(sel.value) : null;
    if (id && !selectedLabTestIds.includes(id)) selectedLabTestIds.push(id);
    if (sel) sel.value = '';
    calcLabTotal();
    renderLabTestDropdown();
    renderLabResultEntry(); // v5.3.28: প্যারামিটার থাকা টেস্টের রেজাল্ট ঘর
}
function renderSelectedLabTests() {
    // v5.3.26: সিলেক্টেড টেস্ট আর নিচের তালিকায় যোগ হয় না — সরাসরি ডান
    // পাশের প্রিন্ট প্রিভিউতে (সিরিয়াল ১, ২, ৩) দেখানো হয়। পুরনো chips
    // থাকলে খালি করে দেওয়া হয় (কন্টেইনারটি HTML থেকে তুলে দেওয়া হয়েছে)।
    const box = document.getElementById('selected-lab-tests-list');
    if (box) box.innerHTML = '';
}
function removeLabTest(id) {
    selectedLabTestIds = selectedLabTestIds.filter(x => Number(x) !== Number(id));
    calcLabTotal();
    renderLabTestDropdown();
    renderLabResultEntry(); // v5.3.28
}

function clearLabTestSearch() {
    const inp = document.getElementById('lab-test-search-input');
    if (inp) inp.value = '';
    renderLabTestDropdown();
}

function renderLabTestDropdown() {
    const sel = document.getElementById('lab-test-select');
    if (!sel) return;
    const query = (document.getElementById('lab-test-search-input')?.value || '').trim().toLowerCase();

    // v5.3.30: বিভাগ ধরে সেকশন (optgroup) — প্যাথোলজি/ল্যাবে খুললেই বিভাগ দেখা যায়।
    const sortTests = (a, b) => {
        const na = String(a.name || '').toLowerCase();
        const nb = String(b.name || '').toLowerCase();
        if (query) {
            const aStarts = na.startsWith(query);
            const bStarts = nb.startsWith(query);
            if (aStarts && !bStarts) return -1;
            if (!aStarts && bStarts) return 1;
            const aInc = na.includes(query);
            const bInc = nb.includes(query);
            if (aInc && !bInc) return -1;
            if (!aInc && bInc) return 1;
        }
        const aSel = selectedLabTestIds.includes(Number(a.id));
        const bSel = selectedLabTestIds.includes(Number(b.id));
        if (aSel && !bSel) return -1;
        if (!aSel && bSel) return 1;
        return String(a.name || '').localeCompare(String(b.name || ''));
    };
    const deptGroups = {};
    const deptOrder = [];
    labCatalogAll().forEach(t => {
        const d = labTestDept(t) || '';
        if (!deptGroups[d]) { deptGroups[d] = []; deptOrder.push(d); }
        deptGroups[d].push(t);
    });
    deptOrder.sort((a, b) => labCatalogDeptOrderIndex(a) - labCatalogDeptOrderIndex(b));
    const optHtml = deptOrder.map(d => {
        const label = d ? labTestDeptLabel({ dept: d }) : 'অন্যান্য';
        const opts = deptGroups[d].slice().sort(sortTests).map(t => {
            const isMatched = query && String(t.name || '').toLowerCase().includes(query);
            const isSel = selectedLabTestIds.includes(Number(t.id));
            return `<option value="${t.id}">${isMatched ? '🔝 ' : ''}${isSel ? '✓ ' : ''}${t.name} — ${t.fee} ৳</option>`;
        }).join('');
        return `<optgroup label="${label}">${opts}</optgroup>`;
    }).join('');

    sel.innerHTML = `<option value="">-- টেস্ট যোগ করতে নির্বাচন করুন --</option>` + optHtml;

    const badge = document.getElementById('selected-test-count-badge');
    if (badge) badge.innerText = selectedLabTestIds.length ? selectedLabTestIds.length + 'টি সিলেক্টেড' : 'সিলেক্ট হয়নি';
    renderSelectedLabTests();
}

// v5.3.7 (ex-v5.3.4): ল্যাব বকেয়া সবসময় আসল বকেয়া মেমো থেকে হিসাব করা হয় — বেডের
// সংরক্ষিত labDue কাউন্টার আর বিশ্বাস করা হয় না। কাউন্টার শুধু বাড়তো আর
// ডিসচার্জে শূন্য হতো; রিস্টোর/ভর্তির সময় রিসেট না হওয়া/ড্রিফট হলে দেখানো
// বকেয়া ভুল থাকতো, আর ভর্তির সময় পুরনো রোগীর বকেয়া নতুন রোগীর ঘাড়ে যেতো।
function labMemoPaid(l) {
    if (!l) return 0;
    if (l.paid !== undefined && l.paid !== null) return Math.max(0, Number(l.paid) || 0);
    return l.isDue ? 0 : (Number(l.fee) || 0);
}
function labMemoDue(l) {
    if (!l) return 0;
    return Math.max(0, (Number(l.fee) || 0) - labMemoPaid(l));
}
// v5.3.26 (G): রিফান্ড-বাদ কার্যকর পেইড — ফুল রিটার্নে ০, আংশিক রিটার্নে
// (জমা − রিটার্ন)। রিফান্ডে l.paid বদলায় না, শুধু l.fee কমে, তাই এই হিসাব লাগে।
function erpLabEffectivePaid(l) {
    if (!l) return 0;
    const refAmt = Number(l.refundAmount) || 0;
    if (refAmt <= 0) return labMemoPaid(l);
    if (!!l.refunded || Number(l.fee) <= 0) return 0;
    return Math.max(0, labMemoPaid(l) - refAmt);
}
function labDueForBed(bedId) {
    if (bedId === null || bedId === undefined) return 0;
    return labReports.reduce(function (s, l) {
        return (Number(l.bedId) === Number(bedId)) ? s + labMemoDue(l) : s;
    }, 0);
}

// v5.3.12: ছাড় টাকায় বা শতাংশে — শতাংশ মোট বিলের ওপর, নেট কখনো ০-এর নিচে নয়।
function labCalcDiscountAmount(subtotal, discVal, discType) {
    const sub = Math.max(0, Number(subtotal) || 0);
    const val = Math.max(0, Number(discVal) || 0);
    // v5.3.17: ছাড় সর্বোচ্চ সীমার বেশি হতে পারে না (অ্যাডমিনের সেটিংস, ডিফল্ট ১০%)।
    const maxPct = (typeof erpGetMaxDiscountPercent === 'function') ? erpGetMaxDiscountPercent() : 10;
    // v5.3.22: অ্যাডমিন সীমার ঊর্ধ্বে — অ্যাডমিনই সীমা ঠিক করে, তাই তার ছাড়ে ক্যাপ নেই।
    const capPct = (typeof currentUserRole !== 'undefined' && currentUserRole === 'admin') ? 100 : maxPct;
    if (discType === 'pct') {
        const pct = Math.min(100, val, capPct);
        return Math.round(sub * pct / 100);
    }
    return Math.min(val, sub, sub * capPct / 100);
}
// ---- v5.3.17: সর্বোচ্চ ছাড় (%) + অডিট লগ ----
// সেটিংস: erpSettings = { maxDiscountPercent: 10 } — শুধু অ্যাডমিন বদলাতে পারে,
// All Reset-এ মোছা হয় না, ব্যাকআপে থাকে।
function erpGetMaxDiscountPercent() {
    var v = Number((typeof erpSettings !== 'undefined' && erpSettings) ? erpSettings.maxDiscountPercent : 10);
    if (!isFinite(v) || v < 0) v = 10;
    if (v > 100) v = 100;
    return v;
}
function erpDiscountCapAmount(subtotal) {
    return Math.max(0, Number(subtotal) || 0) * erpGetMaxDiscountPercent() / 100;
}
// ল্যাব/ফার্মেসির ছাড় সীমার মধ্যে কি না (Tk ও % — দুই মোডেই)।
function erpDiscountWithinMax(subtotal, discVal, discType) {
    // v5.3.22: অ্যাডমিন সীমার ঊর্ধ্বে — যেকোনো ছাড় দিতে পারে।
    if (typeof currentUserRole !== 'undefined' && currentUserRole === 'admin') return true;
    var sub = Math.max(0, Number(subtotal) || 0);
    var maxPct = erpGetMaxDiscountPercent();
    if (discType === 'pct') return Math.max(0, Number(discVal) || 0) <= maxPct;
    return Math.max(0, Number(discVal) || 0) <= sub * maxPct / 100 + 0.01;
}
function erpDiscountOverMsg() {
    return 'সর্বোচ্চ ' + erpGetMaxDiscountPercent() + '% ছাড় দেওয়া যায়';
}
function erpSaveMaxDiscount() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var inp = document.getElementById('max-discount-input');
    var al = document.getElementById('max-discount-alert');
    var v = inp ? Number(inp.value) : NaN;
    if (!isFinite(v) || v < 0 || v > 100) {
        if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ০ থেকে ১০০-এর মধ্যে সংখ্যা দিন।</div>';
        return;
    }
    erpSettings = Object.assign({}, erpSettings, { maxDiscountPercent: Math.round(v) });
    erpAddAuditLog('সর্বোচ্চ ছাড় পরিবর্তন', Math.round(v) + '%');
    saveState();
    if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ সর্বোচ্চ ছাড় ' + Math.round(v) + '% সেভ হয়েছে — ল্যাব ও ফার্মেসিতে এখনই কার্যকর।</div>';
    if (typeof calcLabTotal === 'function') calcLabTotal();
    if (typeof renderPosCart === 'function') renderPosCart();
}
// v5.3.22: ডিসচার্জের সর্বোচ্চ ছাড় (টাকা) — অ্যাডমিন সেট করে, ডিফল্ট ৫০০ ৳।
function erpGetMaxDischargeDiscountTk() {
    var v = Number((typeof erpSettings !== 'undefined' && erpSettings) ? erpSettings.maxDischargeDiscountTk : 500);
    if (!isFinite(v) || v < 0) v = 500;
    return v;
}
function erpDischargeDiscountWithinMax(disc) {
    if (typeof currentUserRole !== 'undefined' && currentUserRole === 'admin') return true;
    return Math.max(0, Number(disc) || 0) <= erpGetMaxDischargeDiscountTk() + 0.01;
}
function erpSaveMaxDischargeDiscount() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var inp = document.getElementById('max-discharge-discount-input');
    var al = document.getElementById('max-discharge-discount-alert');
    var v = inp ? Number(inp.value) : NaN;
    if (!isFinite(v) || v < 0) {
        if (al) al.innerHTML = '<div class="alert alert-danger py-2 small">✕ ০ বা তার বেশি টাকা দিন।</div>';
        return;
    }
    erpSettings = Object.assign({}, erpSettings, { maxDischargeDiscountTk: Math.round(v) });
    erpAddAuditLog('ডিসচার্জ সর্বোচ্চ ছাড় পরিবর্তন', Math.round(v) + ' ৳');
    saveState();
    if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ ডিসচার্জের সর্বোচ্চ ছাড় ' + Math.round(v) + ' ৳ সেভ হয়েছে।</div>';
}
// অডিট লগ: টাকা-সংক্রান্ত ডিলিট/রিফান্ডের রেকর্ড (শুধু অ্যাডমিন দেখে)।
// v5.3.17: কার্যকলাপের লগ — {সময়, নাম, ডিপার্টমেন্ট, কাজ, বিবরণ}।
// লগইন সফল/ব্যর্থ সার্ভার লেখে (api.php); বাকিগুলো এখান থেকে।
function erpAddAuditLog(action, detail) {
    if (typeof erpAuditLog === 'undefined') return;
    erpAuditLog.unshift({ time: new Date().toISOString(), userName: currentUserName || '', department: currentUserDepartment || currentUserRole || '', action: action, detail: detail || '' });
    if (erpAuditLog.length > 500) erpAuditLog.length = 500;
}
function renderAuditLog() {
    var body = document.getElementById('audit-log-body');
    if (!body) return;
    if (!erpAuditLog || !erpAuditLog.length) {
        body.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-2">কোনো রেকর্ড নেই</td></tr>';
        return;
    }
    body.innerHTML = erpAuditLog.slice(0, 100).map(function (e) {
        return '<tr><td>' + (e.time || '').replace('T', ' ').slice(0, 16) + '</td><td>' + (e.userName || '') + '</td><td>' + (e.department || e.role || '') + '</td><td>' + (e.action || '') + '</td><td>' + (e.detail || e.item || '') + '</td></tr>';
    }).join('');
}
// v5.3.12: এই পেমেন্টের পর কত বাকি থাকবে (কখনো ০-এর নিচে নয়)।
function labRemainingDueAfter(due, amount) {
    return Math.max(0, (Number(due) || 0) - Math.max(0, Number(amount) || 0));
}
// v5.3.12: মেমোর পেমেন্ট হিস্ট্রি (l.payments[] থেকে) — পুরনো মেমোতে
// payments না থাকলে "—" খালি অবস্থা দেখানো হয়।
function labPayHistoryHtml(l) {
    if (!l || !Array.isArray(l.payments) || !l.payments.length) {
        return `<div class="lab-collect-hist-empty">— কোনো পেমেন্ট হিস্ট্রি নেই</div>`;
    }
    return l.payments.map(function (p) {
        return `<div class="lab-collect-hist-row"><span>${erpShowDate(p.dateTime || p.date)} | ${p.method || 'Cash'}</span><strong>${(Number(p.amount) || 0).toLocaleString()}</strong></div>`;
    }).join('');
}
// v5.3.22: মেমোর ছাড় "৩৮০ ৳ (১০%)" আকারে — % মোডে লেখা মান, টাকায় লিখলে মোটের ওপর হিসাব।
function labDiscountPercentOf(l) {
    if (!l) return 0;
    const disc = (l.discount !== undefined && l.discount !== null) ? Number(l.discount) : 0;
    if (!(disc > 0)) return 0;
    if (l.discType === 'pct' && l.discValue !== undefined && l.discValue !== null && Number(l.discValue) > 0) return Math.round(Number(l.discValue) * 10) / 10;
    const sub = (l.subtotal !== undefined && l.subtotal !== null) ? Number(l.subtotal) : ((l.items || []).reduce(function (s, it) { return s + (Number(it.fee) || 0); }, 0) || Number(l.fee) || 0);
    if (!(sub > 0)) return 0;
    return Math.round(disc / sub * 1000) / 10;
}
function labDiscountText(l) {
    const disc = (l && l.discount !== undefined && l.discount !== null) ? Number(l.discount) : 0;
    if (!(disc > 0)) return '';
    const pct = labDiscountPercentOf(l);
    return disc.toLocaleString() + ' ৳' + (pct > 0 ? ' (' + pct + '%)' : '');
}
// v5.3.22: পুরো বাকি বোতাম — এখন দিচ্ছি ঘরে পুরো বাকি বসানো।
function labPayFillFullDue() {
    const l = labReports.find(function (x) { return x.id === currentPayLabId; });
    if (!l) return;
    const amtEl = document.getElementById('lab-pay-amount');
    if (amtEl) amtEl.value = labMemoDue(l);
    updateLabPayRemaining();
}
// v5.3.22: আবার শুরু — এখন দিচ্ছি ঘর ০ করা।
function labPayResetField() {
    const amtEl = document.getElementById('lab-pay-amount');
    if (amtEl) amtEl.value = 0;
    updateLabPayRemaining();
}
// v5.3.12: নতুন পেমেন্ট লিখলেই "বাকি" লাইভ আপডেট হয় — v5.3.22: ০ হলে সবুজ, বেশি লিখলে লাল সতর্কবার্তা।
function updateLabPayRemaining() {
    const l = labReports.find(function (x) { return x.id === currentPayLabId; });
    const remEl = document.getElementById('lab-pay-remaining');
    if (!remEl) return;
    if (!l) { remEl.innerText = '0'; return; }
    const dueAmt = labMemoDue(l);
    const amt = Number(document.getElementById('lab-pay-amount')?.value) || 0;
    const rem = labRemainingDueAfter(dueAmt, amt);
    remEl.innerText = rem.toLocaleString();
    if (remEl.classList) {
        if (rem <= 0) remEl.classList.add('is-zero');
        else remEl.classList.remove('is-zero');
    }
    const warnEl = document.getElementById('lab-pay-overwarn');
    if (warnEl) {
        warnEl.innerHTML = amt > dueAmt
            ? `<div class="alert alert-danger py-2 small">✕ বেশি লেখা হয়েছে — বাকি ${dueAmt.toLocaleString()} ৳, এর বেশি দেওয়া যাবে না।</div>`
            : '';
    }
}
// v5.3.12: Preview — মেমো সেভ করে শিটে দেখানো হয় (আগের তৈরি বোতামের আচরণ)।
function previewLabMemo() {
    createLabMemo({ preventDefault: function () {} });
}
// v5.3.23: সেভ — মেমো সেভ করে, প্রিন্ট খোলে না (Save and print আলাদা করা হয়েছে)।
function saveLabMemoOnly(e) {
    if (e && typeof e.preventDefault === 'function') e.preventDefault();
    createLabMemo(e || { preventDefault: function () {} });
    return false;
}
// v5.3.23: প্রিন্ট — সেভ না করা পরিবর্তন থাকলে আগে সেভ, তারপর প্রিন্ট;
// সেভ করা থাকলে সরাসরি প্রিন্ট; প্রিন্ট করার মতো মেমো না থাকলে সতর্কবার্তা।
// কেবিন রোগীর ক্ষেত্রে শুধু সেভ (কেবিন বিলে যোগ), প্রিন্ট শিটের বোতামে।
function printLabMemo() {
    if (selectedLabTestIds.length > 0) {
        const labId = createLabMemo({ preventDefault: function () {} });
        if (!labId) return;
        if (currentLabSaleMode === 'admitted') return;
        if (typeof printLabReport === 'function') printLabReport();
        return;
    }
    if (!currentViewedLabId) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">প্রিন্ট করার মতো কোনো মেমো নেই — প্রথমে টেস্ট যোগ করে সেভ করুন।</div>`;
        return;
    }
    if (typeof printLabReport === 'function') printLabReport();
}

function calcLabTotal() {
    let subtotal = 0;
    selectedLabTestIds.forEach(id => {
        const t = labCatalogAll().find(x => Number(x.id) === Number(id));
        if (t) subtotal += Number(t.fee) || 0;
    });
    const disc = Number(document.getElementById('lab-disc')?.value) || 0;
    const discType = document.getElementById('lab-disc-type')?.value || 'tk';
    const net = Math.max(0, subtotal - labCalcDiscountAmount(subtotal, disc, discType));
    // v5.3.8: আংশিক পেমেন্ট — জমা ০..নেট বিলের মধ্যে, বাকি লাইভ দেখানো হয়।
    const paidInp = document.getElementById('lab-paid-now');
    let paidNow = Number(paidInp?.value) || 0;
    if (paidNow < 0) paidNow = 0;
    if (paidNow > net) { paidNow = net; if (paidInp) paidInp.value = net; }
    if (document.getElementById('lab-subtotal-view')) document.getElementById('lab-subtotal-view').innerText = subtotal;
    if (document.getElementById('lab-net-view')) document.getElementById('lab-net-view').innerText = net;
    if (document.getElementById('lab-due-view')) document.getElementById('lab-due-view').innerText = Math.max(0, net - paidNow);
    // v5.3.22: ছাড়ের টাকা + শতাংশ পাশে দেখানো (টাকায় লিখলে মোটের ওপর হিসাব)।
    var discViewEl = document.getElementById('lab-disc-view');
    if (discViewEl) {
        var discAmtLive = labCalcDiscountAmount(subtotal, disc, discType);
        var pctLive = discType === 'pct' ? Math.max(0, Number(disc) || 0) : (subtotal > 0 ? Math.round(discAmtLive / subtotal * 1000) / 10 : 0);
        discViewEl.innerText = discAmtLive > 0 ? ('= ' + discAmtLive.toLocaleString() + ' ৳ (' + pctLive + '%)') : '';
    }
    // v5.3.26: ফর্মের হিসাব বদলালেই ড্রাফট প্রিভিউও লাইভ আপডেট হয়।
    if (typeof renderLabA4Sheet === 'function') renderLabA4Sheet();
}

function addCustomLabTest() {
    // v5.3.24: নতুন টেস্ট যোগ — অ্যাডমিন/ল্যাব/রিসেপশন (দাম বদল ও মোছা শুধু অ্যাডমিন)।
    if (!labCatalogCanAdd()) return;
    const name = document.getElementById('custom-test-name').value.trim();
    const fee = Number(document.getElementById('custom-test-fee').value);
    if (!name || !fee || fee <= 0) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ টেস্টের নাম ও সঠিক ফি (০-এর বেশি) লিখুন।</div>`;
        return;
    }
    if (labCatalogAll().some(x => (x.name || '').trim().toLowerCase() === name.toLowerCase())) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ এই নামের টেস্ট আগেই আছে।</div>`;
        return;
    }
    const newId = Date.now();
    labCatalog.unshift({ id: newId, name, fee, defaultResult: 'Normal Study' });
    if (!selectedLabTestIds.includes(newId)) selectedLabTestIds.push(newId);
    document.getElementById('custom-test-name').value = '';
    document.getElementById('custom-test-fee').value = '';
    saveState();
    renderLabTestDropdown();
    calcLabTotal();
    renderLabResultEntry(); // v5.3.28: নতুন টেস্টে প্যারামিটার থাকলে রেজাল্ট ঘর
}

// v5.3.16: টেস্ট ক্যাটালগ পরিচালনা — শুধু অ্যাডমিন। নাম/ফি শুধু ক্যাটালগে
// বদলায়; আগে সেভ হওয়া মেমো নিজের ফি (items[].fee / memo.fee) ধরে রাখে।
function labCatalogManageGuard() {
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return false;
    return true;
}
// v5.3.24: নতুন টেস্ট যোগ করতে পারে অ্যাডমিন/ল্যাব/রিসেপশন; দাম বদল ও
// টেস্ট মোছা শুধু অ্যাডমিনের (labCatalogManageGuard)।
function labCatalogCanAdd() {
    if (typeof currentUserRole === 'undefined') return true;
    return ['admin', 'lab', 'pathology', 'reception'].indexOf(currentUserRole) !== -1;
}
function labCatalogEsc(s) {
    return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}
function labCatalogManageMsg(html) {
    const el = document.getElementById('lab-catalog-manage-alert');
    if (el) el.innerHTML = html;
}
function labCatalogValidFee(raw) {
    if (raw === '' || raw === null || raw === undefined) return null;
    const fee = Number(raw);
    if (isNaN(fee) || fee <= 0) return null;
    return fee;
}
function renderLabCatalogManage() {
    const body = document.getElementById('lab-catalog-manage-body');
    if (!body) return;
    // v5.3.24: দাম বদল ও মোছা শুধু অ্যাডমিন; ল্যাব/রিসেপশন তালিকা দেখে ও
    // নতুন টেস্ট যোগ করে, দাম শুধু লেখা হিসেবে দেখে।
    const isCatalogAdmin = labCatalogManageGuard();
    if (!isCatalogAdmin && !labCatalogCanAdd()) { body.innerHTML = ''; return; }
    // v5.3.30: বিভাগ ধরে সেকশন হেডার — তালিকায় বিভাগ চোখে দেখা যায়।
    const deptGroups = {};
    const deptOrder = [];
    labCatalogAll().forEach(t => {
        const d = labTestDept(t) || '';
        if (!deptGroups[d]) { deptGroups[d] = []; deptOrder.push(d); }
        deptGroups[d].push(t);
    });
    deptOrder.sort((a, b) => labCatalogDeptOrderIndex(a) - labCatalogDeptOrderIndex(b));
    const rowHtml = (t) => {
        if (!isCatalogAdmin) {
            return `<div class="d-flex align-items-center gap-1 py-1 border-bottom">
            <span class="flex-grow-1 small fw-semibold" style="min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${labCatalogEsc(t.name)}</span>
            <span class="small fw-semibold">${Number(t.fee) || 0} ৳</span>
        </div>`;
        }
        const armed = pendingCatalogDeleteId === Number(t.id);
        const pCount = labTestParams(t).length;
        const seedOnly = labCatalogIsSeedOnly(t);
        const delBtn = seedOnly ? '' : `<button type="button" class="btn btn-sm ${armed ? 'btn-danger' : 'btn-outline-danger'} py-0 px-2" onclick="deleteLabCatalogTest(${t.id}, this)" title="টেস্ট মুছুন">${armed ? 'নিশ্চিত?' : '×'}</button>`;
        return `<div class="d-flex align-items-center gap-1 py-1 border-bottom">
            <span class="flex-grow-1 small fw-semibold" style="min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${labCatalogEsc(t.name)}</span>
            <span class="small text-muted" title="${labCatalogEsc(labTestDeptLabel(t))} — ${pCount} প্যারামিটার">${labCatalogEsc(labTestDeptLabel(t))} • ${pCount} প্যারা</span>
            <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="openLisFormatEditor(${t.id})" title="ফরম্যাট এডিট করুন">✏️</button>
            <input type="number" id="lab-catalog-fee-${t.id}" class="form-control form-control-sm" style="width: 90px;" value="${Number(t.fee) || 0}" min="0">
            <span class="small text-muted">৳</span>
            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="saveLabCatalogFee(${t.id})" title="ফি সেভ করুন">✓</button>
            ${delBtn}
        </div>`;
    };
    body.innerHTML = deptOrder.map(d => {
        const label = d ? labTestDeptLabel({ dept: d }) : 'অন্যান্য';
        const rows = deptGroups[d].slice().sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''))).map(rowHtml).join('');
        return `<div class="fw-bold small mt-2 mb-0 text-primary border-bottom pb-1">${labCatalogEsc(label)} <span class="text-muted fw-normal">(${deptGroups[d].length}টি টেস্ট)</span></div>` + rows;
    }).join('') || '<small class="text-muted">কোনো টেস্ট নেই।</small>';
}
let pendingCatalogDeleteId = null;
let pendingCatalogDeleteTimer = null;
function addLabCatalogTest() {
    // v5.3.24: নতুন টেস্ট যোগ — অ্যাডমিন/ল্যাব/রিসেপশন।
    if (!labCatalogCanAdd()) return;
    const nameEl = document.getElementById('lab-catalog-new-name');
    const feeEl = document.getElementById('lab-catalog-new-fee');
    const name = (nameEl?.value || '').trim();
    const fee = labCatalogValidFee(feeEl?.value);
    if (!name) { labCatalogManageMsg('<div class="alert alert-danger py-2 small">✕ টেস্টের নাম লিখুন।</div>'); return; }
    if (fee === null) { labCatalogManageMsg('<div class="alert alert-danger py-2 small">✕ সঠিক ফি (০-এর বেশি) লিখুন।</div>'); return; }
    if (labCatalogAll().some(x => (x.name || '').trim().toLowerCase() === name.toLowerCase())) {
        labCatalogManageMsg('<div class="alert alert-danger py-2 small">✕ এই নামের টেস্ট আগেই আছে।</div>'); return;
    }
    const newId = Date.now();
    labCatalog.unshift({ id: newId, name, fee, defaultResult: 'Normal Study' });
    if (nameEl) nameEl.value = '';
    if (feeEl) feeEl.value = '';
    labCatalogManageMsg('<div class="alert alert-success py-2 small">✓ "' + labCatalogEsc(name) + '" যোগ হয়েছে।</div>');
    saveState();
}
function saveLabCatalogFee(id) {
    if (!labCatalogManageGuard()) return;
    const inp = document.getElementById('lab-catalog-fee-' + id);
    const fee = labCatalogValidFee(inp?.value);
    if (fee === null) { labCatalogManageMsg('<div class="alert alert-danger py-2 small">✕ সঠিক ফি (০-এর বেশি) লিখুন।</div>'); return; }
    let t = labCatalogAll().find(x => Number(x.id) === Number(id));
    if (!t) return;
    t = labCatalogEnsureStored(t);
    var oldFee = t.fee;
    t.fee = fee;
    if (oldFee !== fee) erpAddAuditLog('টেস্টের দাম পরিবর্তন', t.name + ': ' + oldFee + ' ৳ → ' + fee + ' ৳');
    labCatalogManageMsg('<div class="alert alert-success py-2 small">✓ "' + labCatalogEsc(t.name) + '"-এর ফি ' + fee + ' ৳ হয়েছে।</div>');
    saveState();
}
function deleteLabCatalogTest(id, btn) {
    if (!labCatalogManageGuard()) return;
    if (pendingCatalogDeleteId !== Number(id)) {
        pendingCatalogDeleteId = Number(id);
        if (btn) { btn.innerText = 'নিশ্চিত?'; btn.classList.remove('btn-outline-danger'); btn.classList.add('btn-danger'); }
        clearTimeout(pendingCatalogDeleteTimer);
        pendingCatalogDeleteTimer = setTimeout(function () {
            pendingCatalogDeleteId = null;
            renderLabCatalogManage();
        }, 4000);
        return;
    }
    clearTimeout(pendingCatalogDeleteTimer);
    pendingCatalogDeleteId = null;
    const idx = labCatalog.findIndex(x => Number(x.id) === Number(id));
    if (idx === -1) return;
    const removed = labCatalog[idx];
    labCatalog.splice(idx, 1);
    selectedLabTestIds = selectedLabTestIds.filter(x => Number(x) !== Number(id));
    labCatalogManageMsg('<div class="alert alert-success py-2 small">✓ "' + labCatalogEsc(removed.name) + '" তালিকা থেকে মুছে গেছে। পুরনো মেমো অপরিবর্তিত আছে।</div>');
    saveState();
}

// ================= v5.3.28: প্যাথোলজি (LIS) =================
// ফরম্যাট = ক্যাটালগ এন্ট্রিতে dept/type/params। seed-ই সোর্স অফ ট্রুথ;
// সার্ভারে পুরনো ক্যাটালগে params না থাকলে id (তারপর নাম) মিলিয়ে seed থেকে নেওয়া হয়
// — তাই পুরনো ক্যাটালগ/মেমো বদল না করেই কাজ করে, আর অ্যাডমিন সেভ না করা পর্যন্ত
// কোনো অটো-মাইগ্রেশন হয় না (মাইগ্রেশন হলে নন-অ্যাডমিনের পরের সেভ 403 খেত)।
function labTestSeedEntry(t) {
    if (!t) return null;
    const list = (typeof ERP_LAB_FORMAT_SEED !== 'undefined') ? ERP_LAB_FORMAT_SEED : [];
    let byId = null, byName = null;
    for (let i = 0; i < list.length; i++) {
        if (Number(list[i].id) === Number(t.id)) byId = list[i];
        if (String(list[i].name || '').trim().toLowerCase() === String(t.name || '').trim().toLowerCase()) byName = list[i];
    }
    return byId || byName;
}
function labTestParams(t) {
    if (t && Array.isArray(t.params)) return t.params;
    const s = labTestSeedEntry(t);
    return (s && Array.isArray(s.params)) ? s.params : [];
}
function labTestDept(t) {
    if (t && t.dept) return t.dept;
    const s = labTestSeedEntry(t);
    return (s && s.dept) ? s.dept : '';
}
function labTestDeptLabel(t) {
    const d = labTestDept(t);
    if (!d) return 'অন্যান্য';
    return (typeof ERP_LAB_DEPTS !== 'undefined' && ERP_LAB_DEPTS[d]) ? ERP_LAB_DEPTS[d] : d;
}
function labTestType(t) {
    if (t && t.type) return t.type;
    const s = labTestSeedEntry(t);
    return (s && s.type) ? s.type : 'table';
}

// ---- v5.3.30: seed-মার্জ (শুধু পড়ার সময়) ----
// সার্ভারের পুরনো ক্যাটালগে নতুন ৪২টি টেস্ট নেই — তাই তালিকা/খোঁজা সবসময়
// labCatalogAll() দিয়ে: সংরক্ষিত ক্যাটালগ + seed-এ থাকা বাকি টেস্ট (id ও নাম
// মিলিয়ে, সংরক্ষিতটা আগে)। labCatalog ভ্যারিয়েবলে seed-এন্ট্রি কখনো ঢোকানো
// হয় না — ঢোকালে নন-অ্যাডমিনের প্রত্যেক সেভে api.php 403 খেত (নতুন id-তে
// dept/type/params থাকলে format_changed)। তাই seed-এন্ট্রি শুধু দেখা যায়;
// ফি/ফরম্যাট বদলাতে হলে প্রথমে labCatalogEnsureStored() দিয়ে সংরক্ষিত কপি
// বানাতে হয় (শুধু অ্যাডমিন পথ থেকে ডাকা হয়)।
function labCatalogAll() {
    const out = (typeof labCatalog !== 'undefined' && Array.isArray(labCatalog)) ? labCatalog.slice() : [];
    const seenId = {}, seenName = {};
    out.forEach(e => { seenId[Number(e.id)] = true; seenName[String(e.name || '').trim().toLowerCase()] = true; });
    (typeof ERP_LAB_FORMAT_SEED !== 'undefined' ? ERP_LAB_FORMAT_SEED : []).forEach(s => {
        if (seenId[Number(s.id)] || seenName[String(s.name || '').trim().toLowerCase()]) return;
        out.push(JSON.parse(JSON.stringify(s)));
    });
    return out;
}
function labCatalogIsSeedOnly(t) {
    if (!t) return false;
    if (typeof labCatalog === 'undefined' || !Array.isArray(labCatalog)) return true;
    return !labCatalog.some(x => Number(x.id) === Number(t.id));
}
function labCatalogEnsureStored(t) {
    if (!t) return null;
    let stored = (typeof labCatalog !== 'undefined' && Array.isArray(labCatalog)) ? labCatalog.find(x => Number(x.id) === Number(t.id)) : null;
    if (stored) return stored;
    stored = JSON.parse(JSON.stringify(t));
    if (!stored.defaultResult) stored.defaultResult = 'Normal Study';
    labCatalog.unshift(stored);
    return stored;
}
function labCatalogDeptOrderIndex(d) {
    const o = (typeof ERP_LAB_DEPT_ORDER !== 'undefined') ? ERP_LAB_DEPT_ORDER : [];
    const i = o.indexOf(d || '');
    return i === -1 ? o.length : i;
}

// v5.3.28: রেঞ্জ পার্স — পরিষ্কার রেঞ্জেই ফ্ল্যাগ ("15-199", "4.2-6.4", "<30", ">5")।
// "Up to 200", "M: 0.7-1.4; F: 0.7-1.2" বা বয়সভেদে রেঞ্জে ফ্ল্যাগ হয় না।
function erpLabResultFlag(value, normal) {
    const v = parseFloat(String(value == null ? '' : value).replace(',', '.'));
    if (!isFinite(v)) return null;
    const n = String(normal || '').trim();
    if (!n) return null;
    let m = n.match(/^\s*<\s*(\d+(?:[.,]\d+)?)\s*$/);
    if (m) { const hi = parseFloat(m[1].replace(',', '.')); return v >= hi ? 'high' : null; }
    m = n.match(/^\s*>\s*(\d+(?:[.,]\d+)?)\s*$/);
    if (m) { const lo = parseFloat(m[1].replace(',', '.')); return v <= lo ? 'low' : null; }
    m = n.match(/(\d+(?:[.,]\d+)?)\s*[–—-]\s*(\d+(?:[.,]\d+)?)/);
    if (m && n.indexOf(':') === -1 && n.toLowerCase().indexOf('up to') !== 0) {
        const a = parseFloat(m[1].replace(',', '.')), b = parseFloat(m[2].replace(',', '.'));
        if (isFinite(a) && isFinite(b) && b > a) {
            if (v < a) return 'low';
            if (v > b) return 'high';
        }
    }
    return null;
}

// ---- v5.3.28: ল্যাব ফর্মে প্যারামিটার ধরে রেজাল্ট লেখা (ড্রাফট) ----
var labResultDraft = {}; // { testId: { paramKey: value } }
function renderLabResultEntry() {
    const box = document.getElementById('lab-result-entry');
    if (!box) return;
    const tests = (selectedLabTestIds || []).map(id => labCatalogAll().find(x => Number(x.id) === Number(id))).filter(Boolean);
    const withParams = tests.filter(t => labTestParams(t).length > 0);
    const abxTests = tests.filter(t => labTestType(t) === 'antibiogram');
    if (!withParams.length && !abxTests.length) { box.innerHTML = ''; return; }
    box.innerHTML = withParams.map(t => {
        const rows = labTestParams(t).map(p => {
            const val = (labResultDraft[String(t.id)] && labResultDraft[String(t.id)][p.key]) || '';
            return '<div class="d-flex align-items-center gap-1 py-1 border-bottom">'
                + '<span class="small fw-semibold" style="min-width:110px;">' + labCatalogEsc(p.label) + '</span>'
                + '<input type="text" id="lab-res-' + t.id + '-' + p.key + '" class="form-control form-control-sm" style="max-width:110px;" placeholder="' + labCatalogEsc(p.unit || '') + '" value="' + labCatalogEsc(val) + '" oninput="labResultDraftInput(' + t.id + ', \'' + p.key + '\', this.value)">'
                + '<span class="small text-muted">' + labCatalogEsc(p.unit || '') + ' • নরমাল: ' + labCatalogEsc(p.normal || '—') + '</span>'
                + '</div>';
        }).join('');
        return '<div class="border rounded-3 p-2 mb-2 bg-light"><div class="small fw-bold mb-1">🧪 ' + labCatalogEsc(t.name) + ' <span class="text-muted fw-normal">(' + labCatalogEsc(labTestDeptLabel(t)) + ')</span></div>' + rows + '</div>';
    }).join('') + abxTests.map(renderLabAntibiogramEntry).join('');
}
// v5.3.30: অ্যান্টিবায়োগ্রাম এন্ট্রি — organism/colony/incubation + ৩৯টি অ্যান্টিবায়োটিকে S/R/M/-।
function lisAbxSelectHtml(testId, idx, cur) {
    const opts = ['', 'S', 'R', 'M', '-'].map(v => '<option value="' + v + '"' + (v === cur ? ' selected' : '') + '>' + (v === '' ? '—' : v) + '</option>').join('');
    return '<select id="lab-res-' + testId + '-__abx' + idx + '" class="form-select form-select-sm" style="max-width:64px;" onchange="labResultDraftInput(' + testId + ', \'__abx' + idx + '\', this.value)">' + opts + '</select>';
}
function renderLabAntibiogramEntry(t) {
    const d = labResultDraft[String(t.id)] || {};
    const field = (key, label, ph) => '<div class="d-flex align-items-center gap-1 py-1 border-bottom">'
        + '<span class="small fw-semibold" style="min-width:110px;">' + label + '</span>'
        + '<input type="text" id="lab-res-' + t.id + '-' + key + '" class="form-control form-control-sm" placeholder="' + ph + '" value="' + labCatalogEsc(d[key] || '') + '" oninput="labResultDraftInput(' + t.id + ', \'' + key + '\', this.value)">'
        + '</div>';
    const list = (typeof ERP_LAB_ANTIBIOTICS !== 'undefined') ? ERP_LAB_ANTIBIOTICS : [];
    const grid = list.map((a, i) => '<div class="col-4"><div class="d-flex align-items-center gap-1 py-1 border-bottom">'
        + '<span class="small flex-grow-1" style="min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">' + labCatalogEsc(a) + '</span>'
        + lisAbxSelectHtml(t.id, i, d['__abx' + i] || '') + '</div></div>').join('');
    return '<div class="border rounded-3 p-2 mb-2 bg-light"><div class="small fw-bold mb-1">🧪 ' + labCatalogEsc(t.name) + ' <span class="text-muted fw-normal">(' + labCatalogEsc(labTestDeptLabel(t)) + ')</span></div>'
        + field('__org', 'Organism', 'যেমন E. coli')
        + field('__cc', 'Colony Count', 'যেমন >10³ CFU/ml')
        + field('__inc', 'Incubation', 'যেমন 37°C, 48 hrs')
        + '<div class="small fw-bold mt-2 mb-1">অ্যান্টিবায়োগ্রাম (S = Sensitive, R = Resistant, M = Moderate, - = পরীক্ষা হয়নি)</div>'
        + '<div class="row g-1">' + grid + '</div></div>';
}
function labResultDraftInput(testId, key, value) {
    const k = String(testId);
    if (!labResultDraft[k]) labResultDraft[k] = {};
    labResultDraft[k][key] = String(value == null ? '' : value);
}
function lisCollectDraftResults(testId) {
    const out = {};
    const d = labResultDraft[String(testId)] || {};
    Object.keys(d).forEach(k => { if (k.indexOf('__') === 0) return; const v = String(d[k] == null ? '' : d[k]).trim(); if (v !== '') out[k] = v; });
    return out;
}
// v5.3.30: ড্রাফট থেকে অ্যান্টিবায়োগ্রাম (organism/colony/incubation + S/R/M)।
function lisCollectDraftAntibiogram(testId) {
    const d = labResultDraft[String(testId)] || {};
    const org = String(d.__org == null ? '' : d.__org).trim();
    const cc = String(d.__cc == null ? '' : d.__cc).trim();
    const inc = String(d.__inc == null ? '' : d.__inc).trim();
    const abx = {};
    (typeof ERP_LAB_ANTIBIOTICS !== 'undefined' ? ERP_LAB_ANTIBIOTICS : []).forEach((a, i) => {
        const v = String(d['__abx' + i] == null ? '' : d['__abx' + i]).trim();
        if (v !== '') abx[a] = v;
    });
    if (!org && !cc && !inc && !Object.keys(abx).length) return null;
    return { organism: org, colonyCount: cc, incubation: inc, antibiogram: abx };
}

// ---- v5.3.28: ফরম্যাট তৈরি/এডিট (শুধু অ্যাডমিন) ----
var lisFormatEditId = null; // null = নতুন ফরম্যাট; নইলে ওই id-র টেস্ট এডিট
var lisFormatParamRows = []; // [{label, unit, normal}]
function lisFormatIsAdmin() { return (typeof currentUserRole === 'undefined') || currentUserRole === 'admin'; }
function toggleLisFormatEditor(forceClose) {
    if (!lisFormatIsAdmin()) return;
    const ed = document.getElementById('lab-format-editor');
    if (!ed) return;
    const show = forceClose === true ? false : (ed.style.display === 'none');
    if (show) {
        lisFormatEditId = null;
        lisFormatParamRows = [{ label: '', unit: '', normal: '' }];
        renderLisFormatEditor();
        const nm = document.getElementById('lab-format-name'); if (nm) nm.value = '';
        const fe = document.getElementById('lab-format-fee'); if (fe) fe.value = '';
        const dp = document.getElementById('lab-format-dept'); if (dp) dp.value = '';
        const ty = document.getElementById('lab-format-type'); if (ty) ty.value = 'table';
        lisFormatTypeChanged();
    }
    ed.style.display = show ? '' : 'none';
    const btn = document.getElementById('lab-format-toggle-btn');
    if (btn) btn.innerText = show ? '✕ ফরম্যাট এডিটর বন্ধ করুন' : '＋ ফরম্যাট তৈরি করুন';
}
function openLisFormatEditor(id) {
    if (!lisFormatIsAdmin()) return;
    let t = labCatalogAll().find(x => Number(x.id) === Number(id));
    if (!t) return;
    t = labCatalogEnsureStored(t);
    lisFormatEditId = Number(id);
    const ps = labTestParams(t);
    lisFormatParamRows = ps.length ? ps.map(p => ({ label: p.label || '', unit: p.unit || '', normal: p.normal || '' })) : [{ label: '', unit: '', normal: '' }];
    renderLisFormatEditor();
    document.getElementById('lab-format-name').value = t.name || '';
    document.getElementById('lab-format-fee').value = Number(t.fee) || 0;
    document.getElementById('lab-format-dept').value = labTestDept(t) || '';
    const tyEl = document.getElementById('lab-format-type'); if (tyEl) tyEl.value = labTestType(t);
    lisFormatTypeChanged();
    const ed = document.getElementById('lab-format-editor');
    if (ed) ed.style.display = '';
    const btn = document.getElementById('lab-format-toggle-btn');
    if (btn) btn.innerText = '✕ ফরম্যাট এডিটর বন্ধ করুন';
}
function renderLisFormatEditor() {
    const body = document.getElementById('lab-format-params-body');
    if (!body) return;
    body.innerHTML = lisFormatParamRows.map((r, i) => {
        return '<div class="d-flex gap-1 mb-1">'
            + '<input type="text" class="form-control form-control-sm" placeholder="প্যারামিটার নাম" value="' + labCatalogEsc(r.label) + '" oninput="lisFormatParamRows[' + i + '].label = this.value">'
            + '<input type="text" class="form-control form-control-sm" style="max-width:70px;" placeholder="ইউনিট" value="' + labCatalogEsc(r.unit) + '" oninput="lisFormatParamRows[' + i + '].unit = this.value">'
            + '<input type="text" class="form-control form-control-sm" style="max-width:110px;" placeholder="নরমাল ভ্যালু" value="' + labCatalogEsc(r.normal) + '" oninput="lisFormatParamRows[' + i + '].normal = this.value">'
            + '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="lisFormatRemoveParamRow(' + i + ')" title="এই প্যারামিটার সরান">×</button>'
            + '</div>';
    }).join('');
}
function lisFormatAddParamRow() { lisFormatParamRows.push({ label: '', unit: '', normal: '' }); renderLisFormatEditor(); }
function lisFormatRemoveParamRow(i) { if (lisFormatParamRows.length > 1) { lisFormatParamRows.splice(i, 1); renderLisFormatEditor(); } }
function lisFormatMsg(html) { const el = document.getElementById('lab-format-msg'); if (el) el.innerHTML = html; }
// v5.3.30: অ্যান্টিবায়োগ্রামে প্যারামিটার লাগে না (৩৯টি অ্যান্টিবায়োটিক ধ্রুবক) — প্যারামিটার ঘর লুকানো হয়।
function lisFormatTypeChanged() {
    const ty = ((document.getElementById('lab-format-type') || {}).value || 'table');
    const wrap = document.getElementById('lab-format-params-wrap');
    if (wrap) wrap.style.display = (ty === 'antibiogram') ? 'none' : '';
}
function saveLisFormat() {
    if (!lisFormatIsAdmin()) return;
    const name = ((document.getElementById('lab-format-name') || {}).value || '').trim();
    const fee = labCatalogValidFee((document.getElementById('lab-format-fee') || {}).value);
    const dept = ((document.getElementById('lab-format-dept') || {}).value || '').trim();
    const ftype = ((document.getElementById('lab-format-type') || {}).value || 'table').trim() || 'table';
    if (!name) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ ফরম্যাটের নাম লিখুন।</div>'); return; }
    if (fee === null) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ সঠিক ফি (০-এর বেশি) লিখুন।</div>'); return; }
    if (!dept) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ বিভাগ বাছুন।</div>'); return; }
    const params = lisFormatParamRows.map((r, i) => ({
        key: 'p' + (i + 1), label: String(r.label || '').trim(), unit: String(r.unit || '').trim(), normal: String(r.normal || '').trim()
    })).filter(p => p.label !== '');
    if (ftype !== 'antibiogram' && !params.length) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ অন্তত একটি প্যারামিটার দিন।</div>'); return; }
    if (lisFormatEditId === null) {
        if (labCatalogAll().some(x => (x.name || '').trim().toLowerCase() === name.toLowerCase())) {
            lisFormatMsg('<div class="alert alert-danger py-2 small">✕ এই নামের টেস্ট আগেই আছে — তালিকা থেকে ✏️ ফরম্যাট চাপুন।</div>'); return;
        }
        labCatalog.unshift({ id: Date.now(), name: name, fee: fee, defaultResult: 'Normal Study', dept: dept, type: ftype, params: ftype === 'antibiogram' ? [] : params });
        if (typeof erpAddAuditLog === 'function') erpAddAuditLog('ফরম্যাট তৈরি', name + ' (' + (ERP_LAB_DEPTS[dept] || dept) + ', ' + params.length + ' প্যারামিটার)');
        lisFormatMsg('<div class="alert alert-success py-2 small">✓ "' + labCatalogEsc(name) + '" ফরম্যাট তৈরি হয়েছে।</div>');
    } else {
        let t = labCatalogAll().find(x => Number(x.id) === Number(lisFormatEditId));
        if (!t) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ টেস্টটি পাওয়া যায়নি।</div>'); return; }
        t = labCatalogEnsureStored(t);
        if (!t) { lisFormatMsg('<div class="alert alert-danger py-2 small">✕ টেস্টটি পাওয়া যায়নি।</div>'); return; }
        if (name.toLowerCase() !== String(t.name || '').trim().toLowerCase() && labCatalogAll().some(x => Number(x.id) !== Number(t.id) && (x.name || '').trim().toLowerCase() === name.toLowerCase())) {
            lisFormatMsg('<div class="alert alert-danger py-2 small">✕ এই নামের টেস্ট আগেই আছে।</div>'); return;
        }
        t.name = name; t.fee = fee; t.dept = dept; t.type = ftype; t.params = ftype === 'antibiogram' ? [] : params;
        if (typeof erpAddAuditLog === 'function') erpAddAuditLog('ফরম্যাট এডিট', name + ' (' + (ERP_LAB_DEPTS[dept] || dept) + ', ' + params.length + ' প্যারামিটার)');
        lisFormatMsg('<div class="alert alert-success py-2 small">✓ "' + labCatalogEsc(name) + '"-এর ফরম্যাট সেভ হয়েছে।</div>');
    }
    lisFormatEditId = null;
    saveState();
    renderLabTestDropdown();
    calcLabTotal();
}

// ---- v5.3.28: প্যাথোলজি (LIS) রিপোর্ট ভিউ + প্রিন্ট গেট ----
var currentLisLabId = null;
var lisEditMode = false;
function labLisCanEditResults() {
    if (typeof currentUserRole === 'undefined') return true;
    return ['admin', 'lab', 'pathology', 'reception'].indexOf(currentUserRole) !== -1;
}
function lisMemoItems(l) {
    if (l.items && l.items.length) return l.items;
    return [{ name: l.test || '—', res: l.result || '', fee: Number(l.fee) || 0 }];
}
function lisItemCatalog(it) {
    return labCatalogAll().find(x => String(x.name || '').trim().toLowerCase() === String(it.name || '').trim().toLowerCase()) || null;
}
function openLisReportModal(labId) {
    const l = labReports.find(x => x.id === labId);
    if (!l) return;
    currentLisLabId = l.id;
    lisEditMode = false;
    renderLisReportModal();
    document.getElementById('erp-lis-report-modal').style.display = 'flex';
}
function closeLisReportModal() {
    currentLisLabId = null;
    lisEditMode = false;
    const m = document.getElementById('erp-lis-report-modal');
    if (m) m.style.display = 'none';
}
function lisReportBodyHtml(l) {
    const items = lisMemoItems(l);
    const groups = {}; const order = [];
    items.forEach((it, idx) => {
        const cat = lisItemCatalog(it);
        const dept = labTestDept(cat || { name: it.name });
        if (!groups[dept]) { groups[dept] = []; order.push(dept); }
        groups[dept].push({ it: it, idx: idx, cat: cat });
    });
    if (!order.length) return '<div class="text-muted small">কোনো টেস্ট নেই।</div>';
    return order.map(dept => {
        const tableRows = [];
        const blocks = [];
        groups[dept].forEach(g => {
            const type = (g.it.type) ? g.it.type : labTestType(g.cat || { name: g.it.name });
            const params = labTestParams(g.cat || { name: g.it.name });
            const results = (g.it.results && typeof g.it.results === 'object') ? g.it.results : {};
            if (type === 'antibiogram') { blocks.push(lisAbxReportBlock(g)); return; }
            if (type === 'semen' || type === 'mt' || type === 'crossmatch' || type === 'freetext') {
                blocks.push(lisFieldListBlock(g, params, results, type));
                return;
            }
            if (params.length) {
                params.forEach(p => {
                    const val = (results[p.key] !== undefined && results[p.key] !== null) ? String(results[p.key]) : '';
                    const flag = erpLabResultFlag(val, p.normal);
                    let valHtml;
                    if (lisEditMode) {
                        valHtml = '<input type="text" id="lis-edit-' + g.idx + '-' + p.key + '" class="form-control form-control-sm" value="' + labCatalogEsc(val) + '">';
                    } else {
                        valHtml = val === '' ? '<span class="text-muted">—</span>' : (flag ? '<span class="lis-out-range">' + labCatalogEsc(val) + '</span>' : '<strong>' + labCatalogEsc(val) + '</strong>');
                    }
                    tableRows.push('<tr><td>' + labCatalogEsc(p.label) + '</td><td>' + valHtml + '</td><td>' + labCatalogEsc(p.unit || '—') + '</td><td>' + labCatalogEsc(p.normal || '—') + '</td></tr>');
                });
                return;
            }
            // params নেই (ইমেজিং / পুরনো মেমো): এক লাইনে res দেখানো হয়।
            const resVal = (g.it.res !== undefined && g.it.res !== null) ? String(g.it.res) : '';
            const resHtml = lisEditMode
                ? '<input type="text" id="lis-edit-' + g.idx + '-__res" class="form-control form-control-sm" value="' + labCatalogEsc(resVal) + '">'
                : (resVal === '' ? '<span class="text-muted">—</span>' : '<strong>' + labCatalogEsc(resVal) + '</strong>');
            tableRows.push('<tr><td>' + labCatalogEsc(g.it.name) + '</td><td>' + resHtml + '</td><td>—</td><td>—</td></tr>');
        });
        let html = '<h6 class="fw-bold mt-3 mb-1">' + labCatalogEsc(labTestDeptLabel(groups[dept][0].cat || { name: groups[dept][0].it.name })) + '</h6>';
        if (tableRows.length) {
            html += '<table class="table table-bordered table-sm mb-2" style="font-size:13px;"><thead class="table-light"><tr><th>Test</th><th>Result</th><th>Unit</th><th>Normal Value</th></tr></thead><tbody>' + tableRows.join('') + '</tbody></table>';
        }
        return html + blocks.join('');
    }).join('');
}
// v5.3.30: ফিল্ড-তালিকা রিপোর্ট (Semen / Mantoux / Cross Match / ফ্রি-টেক্সট PBF) —
// টেবিল নয়, ফিল্ড: মান আকারে (ফাইলের ফরম্যাটের মতো)। এডিটে একই input id
// (lis-edit-idx-key) বলে saveLisResults-এর params শাখা অপরিবর্তিত চলে।
function lisFieldListBlock(g, params, results, type) {
    const rows = params.map(p => {
        const val = (results[p.key] !== undefined && results[p.key] !== null) ? String(results[p.key]) : '';
        const valHtml = lisEditMode
            ? '<input type="text" id="lis-edit-' + g.idx + '-' + p.key + '" class="form-control form-control-sm" value="' + labCatalogEsc(val) + '">'
            : (val === '' ? '<span class="text-muted">—</span>' : '<strong>' + labCatalogEsc(val) + '</strong>');
        return '<div class="d-flex gap-2 py-1 border-bottom" style="font-size:13px;"><span class="fw-semibold" style="min-width:140px;">' + labCatalogEsc(p.label) + '</span><span class="flex-grow-1">' + valHtml + '</span>' + (p.normal ? '<span class="small text-muted">নরমাল: ' + labCatalogEsc(p.normal) + '</span>' : '') + '</div>';
    }).join('');
    let note = '';
    if (type === 'crossmatch' && typeof ERP_LAB_CROSSMATCH_NOTE !== 'undefined') {
        note = '<div class="small text-muted mt-2">' + labCatalogEsc(ERP_LAB_CROSSMATCH_NOTE) + '</div>';
    }
    return '<div class="border rounded-3 p-2 mb-2 bg-light" style="font-size:13px;"><div class="small fw-bold mb-1">' + labCatalogEsc(g.it.name) + '</div>' + rows + note + '</div>';
}
// v5.3.30: অ্যান্টিবায়োগ্রাম রিপোর্ট — organism/colony/incubation + S/R/M গ্রিড
// (শুধু মান দেওয়া অ্যান্টিবায়োটিক দেখায়)। এডিটে ৩৯টির select + organism ঘর।
function lisAbxReportBlock(g) {
    const it = g.it;
    const org = (it.organism !== undefined && it.organism !== null) ? String(it.organism) : '';
    const cc = (it.colonyCount !== undefined && it.colonyCount !== null) ? String(it.colonyCount) : '';
    const inc = (it.incubation !== undefined && it.incubation !== null) ? String(it.incubation) : '';
    const abx = (it.antibiogram && typeof it.antibiogram === 'object') ? it.antibiogram : {};
    const list = (typeof ERP_LAB_ANTIBIOTICS !== 'undefined') ? ERP_LAB_ANTIBIOTICS : [];
    if (lisEditMode) {
        const inp = (key, label, v) => '<div class="d-flex gap-2 py-1 border-bottom" style="font-size:13px;"><span class="fw-semibold" style="min-width:140px;">' + label + '</span><input type="text" id="lis-edit-' + g.idx + '-' + key + '" class="form-control form-control-sm" value="' + labCatalogEsc(v) + '"></div>';
        const cells = list.map((a, i) => {
            const cur = abx[a] || '';
            const opts = ['', 'S', 'R', 'M', '-'].map(v => '<option value="' + v + '"' + (v === cur ? ' selected' : '') + '>' + (v === '' ? '—' : v) + '</option>').join('');
            return '<div class="col-4"><div class="d-flex align-items-center gap-1 py-1 border-bottom"><span class="small flex-grow-1" style="min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">' + labCatalogEsc(a) + '</span><select id="lis-edit-' + g.idx + '-__abx' + i + '" class="form-select form-select-sm" style="max-width:64px;">' + opts + '</select></div></div>';
        }).join('');
        return '<div class="border rounded-3 p-2 mb-2 bg-light" style="font-size:13px;"><div class="small fw-bold mb-1">' + labCatalogEsc(g.it.name) + '</div>'
            + inp('__org', 'Organism', org) + inp('__cc', 'Colony Count', cc) + inp('__inc', 'Incubation', inc)
            + '<div class="small fw-bold mt-2 mb-1">অ্যান্টিবায়োগ্রাম</div><div class="row g-1">' + cells + '</div></div>';
    }
    const line = (label, v) => (v === '' ? '' : '<div class="py-1 border-bottom" style="font-size:13px;"><span class="fw-semibold">' + label + ':</span> <strong>' + labCatalogEsc(v) + '</strong></div>');
    const entered = list.filter(a => abx[a] !== undefined && abx[a] !== null && String(abx[a]) !== '');
    let grid = '';
    if (entered.length) {
        const rows = [];
        for (let i = 0; i < entered.length; i += 3) {
            rows.push('<tr>' + entered.slice(i, i + 3).map(a => '<td>' + labCatalogEsc(a) + '</td><td class="text-center"><strong>' + labCatalogEsc(String(abx[a])) + '</strong></td>').join('') + '</tr>');
        }
        grid = '<table class="table table-bordered table-sm mt-2 mb-0" style="font-size:13px;"><thead class="table-light"><tr><th>Antibiotic</th><th>Result</th><th>Antibiotic</th><th>Result</th><th>Antibiotic</th><th>Result</th></tr></thead><tbody>' + rows.join('') + '</tbody></table>';
    }
    return '<div class="border rounded-3 p-2 mb-2 bg-light" style="font-size:13px;"><div class="small fw-bold mb-1">' + labCatalogEsc(g.it.name) + '</div>'
        + line('Organism', org) + line('Colony Count', cc) + line('Incubation', inc) + grid + '</div>';
}
function renderLisReportModal() {
    const l = labReports.find(x => x.id === currentLisLabId);
    if (!l) { closeLisReportModal(); return; }
    const dueAmt = labMemoDue(l);
    const paidAmt = labMemoPaid(l);
    document.getElementById('lis-report-no').innerText = 'রিপোর্ট নং: ' + l.id;
    document.getElementById('lis-report-date').innerText = erpShowDate(l.dateTime || l.date);
    document.getElementById('lis-report-patient').innerText = l.patientName || l.patient || '—';
    document.getElementById('lis-report-doctor').innerText = l.refDoc || 'Self';
    // v5.3.30: বিলিং শিটের মতো রোগীর মেটা লাইন — বয়স • ফোন • ঠিকানা (যা আছে শুধু তাই)।
    const lisMetaEl = document.getElementById('lis-report-patient-meta');
    if (lisMetaEl) {
        const metaParts = [];
        if (l.ageGender) metaParts.push(l.ageGender);
        if (l.phone) metaParts.push(l.phone);
        if (l.address) metaParts.push(l.address);
        lisMetaEl.innerText = metaParts.join(' • ');
    }
    document.getElementById('lis-report-memo').innerText = l.id;
    const lisMemoDateEl = document.getElementById('lis-report-memo-date');
    if (lisMemoDateEl) lisMemoDateEl.innerText = erpShowDate(l.dateTime || l.date);
    const lisPayEl = document.getElementById('lis-report-pay');
    lisPayEl.innerText = dueAmt > 0
        ? ('জমা ' + paidAmt.toLocaleString() + '৳ • বাকি ' + dueAmt.toLocaleString() + '৳')
        : ('✓ পেমেন্ট ক্লিয়ার — ' + paidAmt.toLocaleString() + '৳');
    lisPayEl.className = 'badge ' + (dueAmt > 0 ? 'bg-warning text-dark' : 'bg-success');
    const badge = document.getElementById('lis-report-badge');
    if (badge) {
        badge.innerText = dueAmt > 0 ? '🔬 প্যাথোলজি রিপোর্ট — বাকি ' + dueAmt.toLocaleString() + ' ৳' : '🔬 প্যাথোলজি রিপোর্ট';
        badge.className = 'soft-badge ' + (dueAmt > 0 ? 'soft-red' : 'soft-blue');
    }
    // v5.3.28 (সংশোধিত): এই ভিউতে প্রিন্ট নেই — প্রিন্ট শুধু রিসেপশন থেকে (শিটের বাটন)।
    const editBtn = document.getElementById('btn-lis-edit-results');
    const saveBtn = document.getElementById('btn-lis-save-results');
    if (editBtn) { editBtn.style.display = labLisCanEditResults() ? '' : 'none'; editBtn.innerText = lisEditMode ? '✕ এডিট বন্ধ' : '✏️ রেজাল্ট লিখুন'; }
    if (saveBtn) saveBtn.style.display = (lisEditMode && labLisCanEditResults()) ? '' : 'none';
    document.getElementById('lis-report-body').innerHTML = lisReportBodyHtml(l);
}
function toggleLisResultEdit() {
    if (!labLisCanEditResults()) return;
    lisEditMode = !lisEditMode;
    const msg = document.getElementById('lis-edit-msg');
    if (msg) msg.style.display = 'none';
    renderLisReportModal();
}
function saveLisResults() {
    if (!labLisCanEditResults()) return;
    const l = labReports.find(x => x.id === currentLisLabId);
    if (!l || !l.items || !l.items.length) return;
    let changed = false;
    l.items.forEach((it, idx) => {
        const cat = lisItemCatalog(it);
        const type = (it.type) ? it.type : labTestType(cat || { name: it.name });
        if (type === 'antibiogram') {
            const read = (key) => { const el = document.getElementById('lis-edit-' + idx + '-' + key); return el ? String(el.value == null ? '' : el.value).trim() : null; };
            const org = read('__org'), cc = read('__cc'), inc = read('__inc');
            if (org !== null && org !== String(it.organism || '')) { if (org === '') delete it.organism; else it.organism = org; changed = true; }
            if (cc !== null && cc !== String(it.colonyCount || '')) { if (cc === '') delete it.colonyCount; else it.colonyCount = cc; changed = true; }
            if (inc !== null && inc !== String(it.incubation || '')) { if (inc === '') delete it.incubation; else it.incubation = inc; changed = true; }
            const list = (typeof ERP_LAB_ANTIBIOTICS !== 'undefined') ? ERP_LAB_ANTIBIOTICS : [];
            const cur = (it.antibiogram && typeof it.antibiogram === 'object') ? it.antibiogram : {};
            const next = {};
            list.forEach((a, i) => {
                const el = document.getElementById('lis-edit-' + idx + '-__abx' + i);
                if (!el) { if (cur[a] !== undefined) next[a] = cur[a]; return; }
                const v = String(el.value == null ? '' : el.value).trim();
                if (v !== '') next[a] = v;
            });
            if (JSON.stringify(next) !== JSON.stringify(cur)) {
                if (Object.keys(next).length) it.antibiogram = next; else delete it.antibiogram;
                changed = true;
            }
            return;
        }
        const params = labTestParams(cat || { name: it.name });
        if (!it.results || typeof it.results !== 'object') it.results = {};
        if (params.length) {
            params.forEach(p => {
                const inp = document.getElementById('lis-edit-' + idx + '-' + p.key);
                if (!inp) return;
                const v = String(inp.value == null ? '' : inp.value).trim();
                if (v === '') { if (it.results[p.key] !== undefined) { delete it.results[p.key]; changed = true; } }
                else if (it.results[p.key] !== v) { it.results[p.key] = v; changed = true; }
            });
        } else {
            const inpRes = document.getElementById('lis-edit-' + idx + '-__res');
            if (inpRes) {
                const rv = String(inpRes.value == null ? '' : inpRes.value).trim();
                if (it.res !== rv) { it.res = rv; changed = true; }
            }
        }
    });
    if (changed) {
        if (typeof erpAddAuditLog === 'function') erpAddAuditLog('ল্যাব রেজাল্ট লেখা', l.id + ' • ' + (l.patientName || l.patient || ''));
        saveState();
    }
    lisEditMode = false;
    renderLisReportModal();
    const msg = document.getElementById('lis-edit-msg');
    if (msg) { msg.style.display = ''; msg.className = 'alert alert-success py-2 px-3 small mb-3 no-print-zone'; msg.innerText = '✓ রেজাল্ট সেভ হয়েছে।'; }
}
// v5.3.28 (সংশোধিত): রিপোর্ট সম্পূর্ণ কি না — প্যারামিটার থাকা প্রত্যেক টেস্টের
// সব প্যারামিটারে রেজাল্ট লেখা থাকতে হবে; প্যারামিটার নেই এমন টেস্টে res থাকলেই চলে।
function lisReportComplete(l) {
    const items = lisMemoItems(l);
    if (!items.length) return false;
    return items.every(it => {
        const cat = lisItemCatalog(it);
        const type = (it.type) ? it.type : labTestType(cat || { name: it.name });
        if (type === 'antibiogram') {
            const org = String(it.organism == null ? '' : it.organism).trim();
            if (!org) return false;
            if (/no growth/i.test(org)) return true;
            const abx = (it.antibiogram && typeof it.antibiogram === 'object') ? it.antibiogram : {};
            return Object.keys(abx).some(k => abx[k] === 'S' || abx[k] === 'R' || abx[k] === 'M');
        }
        const params = labTestParams(cat || { name: it.name });
        if (!params.length) return String(it.res == null ? '' : it.res).trim() !== '';
        const results = (it.results && typeof it.results === 'object') ? it.results : {};
        return params.every(p => String(results[p.key] == null ? '' : results[p.key]).trim() !== '');
    });
}
function lisPrintCanRole() {
    if (typeof currentUserRole === 'undefined') return true;
    return ['admin', 'reception'].indexOf(currentUserRole) !== -1;
}
function lisSheetPrintMsg(html) {
    const el = document.getElementById('lab-sheet-lis-print-msg');
    if (!el) return;
    if (html) { el.style.display = ''; el.innerHTML = html; }
    else { el.style.display = 'none'; el.innerHTML = ''; }
}
// v5.3.28 (সংশোধিত): LIS রিপোর্ট প্রিন্ট — শুধু রিসেপশন/অ্যাডমিন, শিটের বাটন থেকে।
// প্যাথোলজি/ল্যাব প্রিন্ট করতে পারে না; রিপোর্ট অসম্পূর্ণ হলে বা বাকি থাকলে প্রিন্ট নয়
// (বাটন লুকানো থাকলেও সরাসরি কলে আটকানো হয়)। প্রিন্টের সময় রিপোর্ট মডালটি খুলে
// শুধু শিটটাই ছাপা হয় (printing-lis-report CSS) — বিলিং মেমোর প্রিন্ট অপরিবর্তিত।
function printLisReport(labId) {
    const id = labId || currentLisLabId;
    const l = labReports.find(x => x.id === id);
    if (!l) return;
    if (!lisPrintCanRole()) return;
    if (!lisReportComplete(l)) {
        lisSheetPrintMsg('📋 রিপোর্ট এখনো সম্পূর্ণ নয় — সব টেস্টের রেজাল্ট লেখা হলে প্রিন্ট করা যাবে।');
        return;
    }
    if (labMemoDue(l) > 0) {
        lisSheetPrintMsg('🔒 বকেয়া থাকায় প্রিন্ট করা যাবে না — পুরো পেমেন্ট হলে প্রিন্ট করা যাবে (বাকি ' + labMemoDue(l).toLocaleString() + ' ৳)।');
        return;
    }
    lisSheetPrintMsg('');
    currentLisLabId = l.id;
    lisEditMode = false;
    renderLisReportModal();
    document.getElementById('erp-lis-report-modal').style.display = 'flex';
    document.body.classList.add('printing-lis-report');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-lis-report'); }, 600);
}


// ---- v5.3.28: রিপোর্ট হাব (রিসেপশন + অ্যাডমিন) ----
// সব রিপোর্টের প্রিন্ট এক জায়গায়, রোগীর নাম অনুযায়ী সাজানো।
// অন্তর্ভুক্ত (শুধু যেগুলোর প্রিন্ট আগে থেকেই আছে): ল্যাব বিলিং মেমো, LIS রেজাল্ট
// রিপোর্ট (গেট: সম্পূর্ণ + বকেয়া ০), ল্যাব পেমেন্ট রসিদ, ডিসচার্জ ভাউচার,
// ভর্তি রসিদ, ফার্মেসি বিল, OPD ভাউচার।
// বাদ — অ্যাডমিনের সেনসিটিভ রিপোর্ট (হাবে দেখানোই হয় না, শুধু ছাপা বন্ধ নয়):
// আয়-ব্যয় রিপোর্ট, ডাক্তার হিসাব, ব্যয় ও স্টাফ বেতন, স্যালারি রিপোর্ট,
// স্টক তালিকা, অর্ডার তালিকা, কার্যকলাপের লগ। প্রেসক্রিপশনও বাদ — সংরক্ষিত
// প্রেসক্রিপশন আবার খুলে ছাপানোর পথ অ্যাপে নেই (প্রিন্ট শুধু লাইভ-তৈরি
// প্রিভিউতে); নতুন করে বানানো হয়নি।
var ERP_REPORT_HUB_SENSITIVE_TYPES = ['income-expense', 'doctor-ledger', 'costs-salaries', 'salary-report', 'stock-list', 'order-list', 'audit-log'];
// v5.3.29: রিপোর্ট হাবের সাবসেকশন — প্রতিটি প্রিন্টযোগ্য ধরন ঠিক একটি সাবসেকশনে।
// ম্যাপিং (কোড থেকে যাচাই করা): ল্যাব = ল্যাব বিলিং মেমো + LIS রেজাল্ট রিপোর্ট +
// ল্যাব পেমেন্ট রসিদ; ওটি = ওটি ভর্তি রসিদ (OT Patient Admitted / OT- সিরিয়াল);
// ভর্তি রোগী = কেবিন ভর্তি রসিদ (Cabin Admit / IPD-) + ডিসচার্জ ভাউচার ও বিল;
// অন্যান্য = ফার্মেসি বিল + OPD ভাউচার। ওটির আলাদা কোনো বিল/ভাউচার অ্যাপে নেই
// (OT চার্জ ডিসচার্জ বিলের অংশ) — তাই নতুন কিছু বানানো হয়নি।
var ERP_REPORT_HUB_SECTIONS = [
    { key: 'lab', label: 'ল্যাব রিপোর্ট', icon: '🔬', desc: 'ল্যাব বিলিং মেমো, LIS রেজাল্ট রিপোর্ট ও ল্যাব পেমেন্ট রসিদ', types: ['lab-memo', 'lis-report', 'lab-receipt'] },
    { key: 'ot', label: 'ওটি রিপোর্ট', icon: '🔪', desc: 'ওটি (অপারেশন) ভর্তির রসিদ', types: ['ot-admission'] },
    { key: 'admitted', label: 'ভর্তি রোগীর রিপোর্ট', icon: '🛏️', desc: 'ভর্তির রসিদ, ডিসচার্জ ভাউচার ও বিল', types: ['admission', 'discharge'] },
    { key: 'other', label: 'অন্যান্য রিপোর্ট', icon: '📋', desc: 'ফার্মেসি বিল ও OPD ভাউচার', types: ['pharmacy', 'opd'] },
];
var reportHubSection = null; // null = সাবসেকশনের তালিকা; নইলে ওই সাবসেকশনের টেবিল
function erpReportHubSectionFor(type) {
    for (var i = 0; i < ERP_REPORT_HUB_SECTIONS.length; i++) {
        if (ERP_REPORT_HUB_SECTIONS[i].types.indexOf(type) !== -1) return ERP_REPORT_HUB_SECTIONS[i];
    }
    return null;
}
function setReportHubSection(key) {
    reportHubSection = key || null;
    var s = document.getElementById('report-hub-search');
    if (s) s.value = '';
    renderReportHub();
}
function erpReportHubRows() {
    var rows = [];
    function push(name, type, typeLabel, refId, date, action, blocked, blockMsg) {
        rows.push({ name: name || '—', type: type, typeLabel: typeLabel, refId: refId || '—', date: date || '', action: action, blocked: !!blocked, blockMsg: blockMsg || '' });
    }
    (typeof labReports !== 'undefined' ? labReports : []).forEach(function (l) {
        if (!l) return;
        var nm = l.patient || l.patientName || '—';
        push(nm, 'lab-memo', 'ল্যাব বিলিং মেমো', l.id, l.dateTime || l.date, "erpHubPrintLabMemo('" + l.id + "')");
        var complete = lisReportComplete(l);
        var due = labMemoDue(l);
        var blocked = !complete || due > 0;
        var msg = !complete ? '📋 রিপোর্ট এখনো সম্পূর্ণ নয় — সব টেস্টের রেজাল্ট লেখা হলে প্রিন্ট করা যাবে' : ('🔒 বকেয়া ' + due.toLocaleString() + ' ৳ — পুরো পেমেন্ট হলে প্রিন্ট করা যাবে');
        push(nm, 'lis-report', 'LIS রেজাল্ট রিপোর্ট', l.id, l.dateTime || l.date, "erpHubPrintLis('" + l.id + "')", blocked, msg);
        if (labMemoPaid(l) > 0) push(nm, 'lab-receipt', 'ল্যাব পেমেন্ট রসিদ', l.id, l.dateTime || l.date, "erpHubPrintLabReceipt('" + l.id + "')");
    });
    (typeof dischargedHistory !== 'undefined' ? dischargedHistory : []).forEach(function (d) {
        if (!d) return;
        push(d.patient, 'discharge', 'ডিসচার্জ ভাউচার', d.disNo, d.date, "erpHubPrintDischarge('" + d.disNo + "')");
    });
    (typeof patients !== 'undefined' ? patients : []).forEach(function (p) {
        if (!p) return;
        var isAdmit = p.bookingType === 'Cabin Admit' || p.bookingType === 'OT Patient Admitted' || String(p.serial || '').indexOf('IPD-') === 0 || String(p.serial || '').indexOf('OT-') === 0;
        if (isAdmit) {
            // v5.3.29: OT ভর্তি আলাদা সাবসেকশনে (ওটি রিপোর্ট); কেবিন ভর্তি ভর্তি রোগীর রিপোর্টে।
            var isOt = p.bookingType === 'OT Patient Admitted' || String(p.serial || '').indexOf('OT-') === 0;
            push(p.name, isOt ? 'ot-admission' : 'admission', isOt ? 'ওটি ভর্তি রসিদ' : 'ভর্তি রসিদ', p.serial, p.date, "erpHubPrintAdmission('" + p.uid + "')");
        } else if (p.serial) {
            push(p.name, 'opd', 'OPD ভাউচার', p.serial, p.date, "erpHubPrintOpd('" + p.uid + "')");
        }
    });
    (typeof pharmacySales !== 'undefined' ? pharmacySales : []).forEach(function (s) {
        if (!s) return;
        push(s.patientName || s.customer, 'pharmacy', 'ফার্মেসি বিল', s.bill_no, s.dateTime || s.date, "erpHubPrintPharm('" + s.bill_no + "')");
    });
    // সুরক্ষা: ভবিষ্যতে কেউ সেনসিটিভ ধরন push করলেও হাবে আসবে না।
    rows = rows.filter(function (r) { return ERP_REPORT_HUB_SENSITIVE_TYPES.indexOf(r.type) === -1; });
    rows.sort(function (a, b) {
        var c = String(a.name).localeCompare(String(b.name), 'bn');
        if (c) return c;
        return String(a.date) < String(b.date) ? 1 : (String(a.date) > String(b.date) ? -1 : 0);
    });
    return rows;
}
function renderReportHub() {
    var body = document.getElementById('report-hub-body');
    if (!body) return;
    var all = erpReportHubRows();
    var sectionsEl = document.getElementById('report-hub-sections');
    var wrapEl = document.getElementById('report-hub-table-wrap');
    var countEl = document.getElementById('report-hub-count');
    var titleEl = document.getElementById('report-hub-section-title');
    if (!reportHubSection) {
        // v5.3.29: সাবসেকশনের তালিকা — প্রতিটি কার্ডে ওই ধরনের রিপোর্টের সংখ্যা।
        if (sectionsEl) {
            sectionsEl.style.display = '';
            sectionsEl.innerHTML = ERP_REPORT_HUB_SECTIONS.map(function (s) {
                var n = all.filter(function (r) { return s.types.indexOf(r.type) !== -1; }).length;
                return '<div class="col-12 col-md-6 col-xl-3">' +
                    '<button type="button" class="btn w-100 h-100 text-start p-3 bg-white border rounded-3 shadow-sm" onclick="setReportHubSection(\'' + s.key + '\')">' +
                    '<span class="d-block mb-1"><span class="me-1">' + s.icon + '</span><strong>' + s.label + '</strong></span>' +
                    '<small class="text-muted d-block">' + s.desc + '</small>' +
                    '<span class="soft-badge soft-blue mt-2">' + n + 'টি রিপোর্ট</span>' +
                    '</button></div>';
            }).join('');
        }
        if (wrapEl) wrapEl.style.display = 'none';
        return;
    }
    var sec = null;
    ERP_REPORT_HUB_SECTIONS.forEach(function (s) { if (s.key === reportHubSection) sec = s; });
    if (!sec) { reportHubSection = null; renderReportHub(); return; }
    if (sectionsEl) sectionsEl.style.display = 'none';
    if (wrapEl) wrapEl.style.display = '';
    if (titleEl) titleEl.innerText = sec.icon + ' ' + sec.label;
    var q = ((document.getElementById('report-hub-search') || {}).value || '').trim().toLowerCase();
    var list = all.filter(function (r) { return sec.types.indexOf(r.type) !== -1; });
    if (q) list = list.filter(function (r) { return normName(r.name).indexOf(q) !== -1; });
    if (countEl) countEl.innerText = list.length + 'টি রিপোর্ট';
    if (!list.length) {
        body.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-4">কোনো রিপোর্ট পাওয়া যায়নি।</td></tr>';
        return;
    }
    body.innerHTML = list.map(function (r) {
        var btn = r.blocked
            ? '<button type="button" class="btn btn-sm btn-outline-secondary" disabled title="' + r.blockMsg + '">🔒 প্রিন্ট বন্ধ</button>'
            : '<button type="button" class="btn btn-sm btn-primary" onclick="' + r.action + '">🖨️ প্রিন্ট</button>';
        var note = r.blocked ? '<br><small class="text-danger">' + r.blockMsg + '</small>' : '';
        return '<tr><td><strong>' + r.name + '</strong></td><td><span class="soft-badge soft-slate">' + r.typeLabel + '</span>' + note + '</td><td><small>' + r.refId + '</small></td><td><small>' + erpShowDate(r.date) + '</small></td><td class="text-end">' + btn + '</td></tr>';
    }).join('');
}
// হাব থেকে প্রিন্ট — আগের প্রিন্ট পথই ব্যবহার হয়, নতুন কিছু বানানো হয়নি।
// শিট-ভিত্তিক প্রিন্ট (ল্যাব মেমো / ফার্মেসি বিল) ছাপতে সংশ্লিষ্ট ট্যাবে যেতে হয়,
// কারণ শিট ওই ট্যাবের ভেতরে থাকে (লুকানো ট্যাবের শিট ছাপা যায় না)।
function erpHubPrintLabMemo(labId) { showTab('lab', 'nav-lab'); viewLabReportOnSheet(labId); printLabReport(); }
function erpHubPrintLis(labId) { printLisReport(labId); }
function erpHubPrintLabReceipt(labId) { openLabReceiptModal(labId); printLabReceipt(); }
function erpHubPrintDischarge(disNo) { openDischargeVoucherModal(disNo); printDischargeVoucher(); }
function erpHubPrintAdmission(uid) { printAdmissionReceiptForPatient(uid); }
function erpHubPrintPharm(billNo) { showTab('pharmacy', 'nav-pharmacy'); viewPharmMemoOnSheet(billNo); printPharmMemo(); }
function erpHubPrintOpd(uid) { openOpdVoucherModal(uid); printOpdVoucher(); }
// v5.3.24: ল্যাব থেকেই নতুন ডাক্তার রেফারেন্স যোগ — অ্যাডমিন/ল্যাব/রিসেপশন।
// নাম আবশ্যক; ফি ঐচ্ছিক (না দিলে ০)। একই ডাক্তার তালিকা (Doctor Accounts-ও
// এই তালিকাই দেখে), তাই নতুন নাম সঙ্গে সঙ্গে ড্রপডাউনে আসে।
function addLabRefDoctor() {
    if (typeof currentUserRole !== 'undefined' && ['admin', 'lab', 'pathology', 'reception'].indexOf(currentUserRole) === -1) return;
    const nameEl = document.getElementById('lab-new-doc-name');
    const feeEl = document.getElementById('lab-new-doc-fee');
    const name = (nameEl?.value || '').trim();
    if (!name) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ ডাক্তারের নাম লিখুন।</div>`;
        return;
    }
    if (doctors.some(d => (d.name || '').trim().toLowerCase() === name.toLowerCase())) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ এই নামের ডাক্তার আগেই আছেন।</div>`;
        return;
    }
    const fee = Math.max(0, Number(feeEl?.value) || 0);
    doctors.push({ id: Date.now(), name, spec: '', room: '', fee, docShare: 0, password: null, dateCounts: {} });
    if (nameEl) nameEl.value = '';
    if (feeEl) feeEl.value = '';
    saveState();
    const sel = document.getElementById('lab-ref-doc');
    if (sel) {
        sel.innerHTML = doctors.map(d => `<option value="${String(d.name).replace(/"/g, '&quot;')}">${d.name} (${d.fee}৳)</option>`).join('');
        sel.value = name;
    }
    document.getElementById('lab-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ ডাক্তার "${labCatalogEsc(name)}" যোগ হয়েছে।</div>`;
}

function createLabMemo(e) {
    e.preventDefault();
    const selTests = selectedLabTestIds.map(id => labCatalogAll().find(x => Number(x.id) === Number(id))).filter(Boolean);
    if (!selTests.length) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">অন্তত একটি টেস্ট নির্বাচন করুন।</div>`;
        return null;
    }

    const subtotal = selTests.reduce((s, t) => s + (Number(t.fee) || 0), 0);
    // v5.3.17: ল্যাব রোল ছাড়/জমা দিতে পারে না — শুধু রেজাল্ট/দেখা।
    const isLabRole = (typeof currentUserRole !== 'undefined' && (currentUserRole === 'lab' || currentUserRole === 'pathology'));
    const disc = isLabRole ? 0 : (Number(document.getElementById('lab-disc').value) || 0);
    const discType = document.getElementById('lab-disc-type')?.value || 'tk';
    // v5.3.17: ছাড় সর্বোচ্চ সীমার বেশি হলে মেমো হবে না।
    if (!isLabRole && !erpDiscountWithinMax(subtotal, disc, discType)) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ ${erpDiscountOverMsg()} — ছাড় কমিয়ে আবার চেষ্টা করুন।</div>`;
        return null;
    }
    const discAmt = labCalcDiscountAmount(subtotal, disc, discType);
    const netFee = Math.max(0, subtotal - discAmt);
    // v5.3.8: আংশিক পেমেন্ট — এখন যত দিল (০..নেট বিল), বাকি পরে রিপোর্ট নেওয়ার সময়।
    const paidNow = isLabRole ? 0 : Math.min(Math.max(0, Number(document.getElementById('lab-paid-now')?.value) || 0), netFee);
    const dueAmt = Math.max(0, netFee - paidNow);
    const labId = 'LAB-' + Math.floor(500 + Math.random() * 499);
    const labDate = (document.getElementById('lab-date') || {}).value || erpTodayStr();
    const nowTime = labDate + ' ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    let patDisplay = document.getElementById('lab-patient').value.trim() || 'Walk-in Patient';
    let purePatName = patDisplay;
    let payMethod = document.getElementById('lab-method').value;
    let targetBedId = null;
    let isDueLab = false;

    if (currentLabSaleMode === 'admitted') {
        const selBedId = Number(document.getElementById('lab-admitted-bed-select')?.value);
        const admittedBed = beds.find(b => b.id === selBedId && b.status === 'Booked');
        if (!admittedBed) {
            document.getElementById('lab-alert').innerHTML = `<div class="alert alert-danger py-2 small">ভর্তি রোগী সিলেক্ট করুন।</div>`;
            return null;
        }
        targetBedId = admittedBed.id;
        purePatName = admittedBed.patient;
        patDisplay = `${admittedBed.patient} [${admittedBed.name}]`;
        const payType = document.getElementById('lab-admitted-pay-type')?.value || 'DUE';

        if (payType === 'DUE') {
            isDueLab = dueAmt > 0;
            payMethod = 'Cabin Due';
            admittedBed.labDue = +((admittedBed.labDue || 0) + dueAmt).toFixed(2);
            if (!admittedBed.labItems) admittedBed.labItems = [];
            admittedBed.labItems.push(`${labId}: ${selTests.map(t => t.name).join(', ')} (${dueAmt}৳)`);
        } else {
            isDueLab = dueAmt > 0;
            payMethod = payMethod.includes('Cabin Due') ? 'Cash' : payMethod;
        }
    }

    // v5.3.8: বাকি = নেট বিল − এখন জমা; পুরো দিলে বকেয়া নয় (মাধ্যম যা-ই হোক)।
    if (currentLabSaleMode !== 'admitted') {
        isDueLab = dueAmt > 0;
    }

    labReports.push({
        id: labId,
        date: labDate,
        dateTime: nowTime,
        patient: patDisplay,
        patientName: purePatName,
        refDoc: document.getElementById('lab-ref-doc').value,
        test: selTests.map(t => t.name).join(', '),
        result: selTests[0].defaultResult,
        fee: netFee,
        disc: discAmt,
        discType: discType,
        discValue: disc,
        subtotal,
        discount: discAmt,
        phone: document.getElementById('lab-phone')?.value.trim() || '',
        ageGender: document.getElementById('lab-age-gender')?.value.trim() || '',
        address: document.getElementById('lab-address')?.value.trim() || '',
        bloodGroup: '', // v5.3.24: ল্যাব এন্ট্রিতে ব্লাড গ্রুপের ঘর নেই।
        paid: paidNow,
        method: payMethod,
        bedId: targetBedId,
        isDue: isDueLab,
        // v5.3.28: ফর্মে লেখা প্যারামিটার রেজাল্ট (থাকলে) item.results-এ যায়; res আগের মতোই থাকে।
        items: selTests.map(t => { const it = { name: t.name, res: t.defaultResult, fee: t.fee }; const r = lisCollectDraftResults(t.id); if (Object.keys(r).length) it.results = r; const ty = labTestType(t); if (ty !== 'table') it.type = ty; if (ty === 'antibiogram') { const ab = lisCollectDraftAntibiogram(t.id); if (ab) { it.organism = ab.organism; it.colonyCount = ab.colonyCount; it.incubation = ab.incubation; it.antibiogram = ab.antibiogram; } } return it; })
    });

    labSheetCleared = false;
    currentViewedLabId = labId;
    selectedLabTestIds = [];
    labResultDraft = {}; // v5.3.28: সেভের পর ড্রাফট রেজাল্ট মুছে যায়
    renderLabResultEntry();
    document.getElementById('lab-disc').value = 0;
    const discTypeEl = document.getElementById('lab-disc-type');
    if (discTypeEl) discTypeEl.value = 'tk';
    if (document.getElementById('lab-paid-now')) document.getElementById('lab-paid-now').value = 0;
    if (document.getElementById('lab-test-search-input')) document.getElementById('lab-test-search-input').value = '';
    saveState();
    renderLabTestDropdown();
    calcLabTotal();

    document.getElementById('lab-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ ল্যাব মেমো <strong>${labId}</strong> তৈরি হয়েছে (${netFee} ৳ — জমা ${paidNow}৳, বাকি ${dueAmt}৳)।</div>`;
    const formMemoNo = document.getElementById('lab-form-memo-no');
    if (formMemoNo) formMemoNo.innerText = labId;
    return labId;
}

let labHistoryFilter = 'ALL';
let currentRefundLabId = null;

function setLabHistoryFilter(flt) {
    labHistoryFilter = flt;
    document.querySelectorAll('#lab-history-filter-group button').forEach(btn => {
        const isAct = btn.getAttribute('data-lab-flt') === flt;
        btn.className = isAct ? 'btn btn-primary' : 'btn btn-outline-secondary';
    });
    renderLabHistoryList();
}

function renderLabHistoryList() {
    const container = document.getElementById('lab-reports-body');
    if (!container) return;
    const q = (document.getElementById('lab-history-search')?.value || '').trim().toLowerCase();

    // v5.3.26 (G): হিস্ট্রির সামগ্রিক টোটাল — সব মেমোর (ফিল্টার নয়, আজকের নয়)।
    const totBill = labReports.reduce((s, l) => s + (Number(l.fee) || 0), 0);
    const totPaid = labReports.reduce((s, l) => s + erpLabEffectivePaid(l), 0);
    const totDue = labReports.reduce((s, l) => s + labMemoDue(l), 0);
    const totRefund = labReports.reduce((s, l) => s + (Number(l.refundAmount) || 0), 0);
    const setLabTot = (id, v) => { const el = document.getElementById(id); if (el) el.innerText = v.toLocaleString() + ' ৳'; };
    setLabTot('lab-total-bill-view', totBill);
    setLabTot('lab-total-paid-view', totPaid);
    setLabTot('lab-total-due-view', totDue);
    setLabTot('lab-total-refund-view', totRefund);

    const filtered = labReports.slice().reverse().filter(l => {
        const refAmt = Number(l.refundAmount) || 0;
        if (labHistoryFilter === 'PAID' && (l.isDue || l.refunded)) return false;
        if (labHistoryFilter === 'DUE' && !l.isDue) return false;
        if (labHistoryFilter === 'REFUNDED' && refAmt <= 0) return false;
        if (q) {
            const hay = `${l.id || ''} ${l.patientName || l.patient || ''} ${l.refDoc || ''} ${l.test || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    const cntBadge = document.getElementById('lab-history-count-badge');
    if (cntBadge) cntBadge.innerText = `${filtered.length}টি`;

    if (!filtered.length) {
        container.innerHTML = `<div class="text-center text-muted small py-4 border rounded-3 bg-light">কোনো ল্যাব মেমো পাওয়া যায়নি</div>`;
        return;
    }

    // v5.3.27 (F): তিন কলামের তালিকা — রোগীর নাম | বয়স | মোবাইল; ক্লিকে শিটে মেমো খোলে।
    // বয়স/মোবাইল না থাকলে "—" (কখনো undefined নয়, কলামও ভাঙে না)।
    // বাটনগুলো (ভিউ/বাকি পরিশোধ/রসিদ/রিটার্ন) এখন শিটের ডিটেইল ভিউতে।
    // (v5.3.26 (G)-এর শুধু-নামের তালিকার বদলে।)
    const headHtml = `<div class="lab-history-name-head"><span>রোগীর নাম</span><span>বয়স</span><span>মোবাইল নাম্বার</span></div>`;
    container.innerHTML = headHtml + filtered.map(l => {
        const isActive = l.id === currentViewedLabId;
        const name = (l.patientName || l.patient || 'Walk-in Patient');
        const age = String(l.ageGender || '').trim() || '—';
        const phone = String(l.phone || '').trim() || '—';
        return `<button type="button" class="lab-history-name-row${isActive ? ' active' : ''}" onclick="viewLabReportOnSheet('${l.id}')"><span class="lab-history-name-cell name">${name}</span><span class="lab-history-name-cell age${age === '—' ? ' missing' : ''}">${age}</span><span class="lab-history-name-cell phone${phone === '—' ? ' missing' : ''}">${phone}</span></button>`;
    }).join('');

    // v5.3.9: বাকি লিস্টও সাথে সাথে আপডেট হয়।
    if (typeof renderLabDueList === 'function') renderLabDueList();
}

// v5.3.32: প্যাথোলজি ডিপার্টমেন্ট ট্যাব — শুধু LIS রিপোর্টের তালিকা।
// এখানে মেমো তৈরি, বিলিং/পেমেন্ট, ক্যাটালগ ম্যানেজমেন্ট বা দাম এডিট নেই —
// সেগুলো শুধু ল্যাব ট্যাবে। সারি ক্লিক / "রিপোর্ট দেখুন" → আগের LIS মডাল
// (openLisReportModal); রেজাল্ট লেখা আগের labLisCanEditResults() নিয়মেই চলে।
// পেমেন্ট শুধু তথ্য হিসেবে দেখায় (জমা/বাকি) — কোনো পেমেন্ট বাটন নেই।
// রেজাল্টের অবস্থা আগের lisReportComplete() দিয়েই মাপা হয়। সাজানো:
// অসম্পূর্ণ রিপোর্ট আগে, তারপর নতুন মেমো আগে।
function renderPathologyList() {
    const container = document.getElementById('pathology-reports-body');
    if (!container) return;
    const q = (document.getElementById('pathology-search')?.value || '').trim().toLowerCase();
    const rows = labReports.map((l, i) => ({ l, i })).filter(({ l }) => {
        if (!q) return true;
        const tests = lisMemoItems(l).map(it => it.name || '').join(' ');
        const hay = `${l.id || ''} ${l.patientName || l.patient || ''} ${tests}`.toLowerCase();
        return hay.includes(q);
    });
    rows.sort((a, b) => {
        const ca = lisReportComplete(a.l) ? 1 : 0, cb = lisReportComplete(b.l) ? 1 : 0;
        if (ca !== cb) return ca - cb; // অসম্পূর্ণ রিপোর্ট আগে
        return b.i - a.i; // তারপর নতুন মেমো আগে
    });
    const badge = document.getElementById('pathology-report-count-badge');
    if (badge) badge.innerText = rows.length + 'টি';
    if (!rows.length) {
        container.innerHTML = `<div class="text-center text-muted small py-4 border rounded-3 bg-light">কোনো ল্যাব রিপোর্ট পাওয়া যায়নি</div>`;
        return;
    }
    container.innerHTML = `<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>রোগী</th><th>মেমো নং</th><th>তারিখ</th><th>টেস্ট</th><th>রেজাল্ট</th><th>পেমেন্ট (তথ্য)</th><th></th></tr></thead><tbody>` + rows.map(({ l }) => {
        const complete = lisReportComplete(l);
        const due = labMemoDue(l);
        const paid = erpLabEffectivePaid(l);
        const name = (l.patientName || l.patient || 'Walk-in Patient');
        const tests = lisMemoItems(l).map(it => it.name || '').join(', ');
        const date = erpShowDate(l.dateTime || l.date);
        const payHtml = due > 0
            ? `<span class="soft-badge soft-amber">জমা ${paid.toLocaleString()} ৳ • বাকি ${due.toLocaleString()} ৳</span>`
            : `<span class="soft-badge soft-green">✓ পরিশোধিত</span>`;
        return `<tr style="cursor:pointer;" onclick="openLisReportModal('${l.id}')">`
            + `<td class="fw-semibold">${name}</td>`
            + `<td><span class="soft-badge soft-slate">${l.id}</span></td>`
            + `<td><small>${date}</small></td>`
            + `<td><small>${tests || '—'}</small></td>`
            + `<td>${complete ? '<span class="soft-badge soft-green">✓ সম্পূর্ণ</span>' : '<span class="soft-badge soft-amber">⏳ বাকি</span>'}</td>`
            + `<td>${payHtml}</td>`
            + `<td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="event.stopPropagation(); openLisReportModal('${l.id}')">📋 রিপোর্ট দেখুন</button></td>`
            + `</tr>`;
    }).join('') + `</tbody></table></div>`;
}

function viewLabReportOnSheet(labId) {
    currentViewedLabId = labId;
    labSheetCleared = false;
    // v5.3.26 (E): সেভ করা মেমো দেখতে গেলে অসমাপ্ত ড্রাফট সিলেকশন সরে যায় —
    // না হলে ড্রাফট মোড সেভ করা মেমোর বদলে ড্রাফটই দেখাতো।
    selectedLabTestIds = [];
    labResultDraft = {}; // v5.3.28: ড্রাফট রেজাল্ট ঘরও ফাঁকা হয়
    if (typeof renderLabTestDropdown === 'function') renderLabTestDropdown();
    renderLabResultEntry();
    renderLabA4Sheet();
    renderLabHistoryList();
    // v5.3.26 (G): নামের তালিকা এখন পেজের নিচে — শিটটি উপরে স্ক্রল করে দেখানো হয়।
    const sheetEl = document.getElementById('lab-a4-report-sheet');
    if (sheetEl && typeof sheetEl.scrollIntoView === 'function') sheetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// v5.3.8: প্রিভিউ ফাঁকা করা — শুধু দেখা বন্ধ হয়, রেকর্ড মোছা হয় না।
function clearLabSheetView() {
    const refBtn = document.getElementById('btn-lab-sheet-refund');
    const refBanner = document.getElementById('lab-sheet-refund-banner');
    const payBtn = document.getElementById('btn-lab-sheet-paydue');
    const delHead = document.getElementById('lab-sheet-del-col-head');
    if (refBtn) refBtn.style.display = 'none';
    if (refBanner) refBanner.style.display = 'none';
    if (payBtn) payBtn.style.display = 'none';
    const recBtn2 = document.getElementById('btn-lab-sheet-receipt');
    if (recBtn2) recBtn2.style.display = 'none';
    if (delHead) delHead.style.display = 'none';
    document.getElementById('lab-sheet-memo-no').innerText = 'Memo: —';
    document.getElementById('lab-sheet-patient').innerText = '—';
    const labMetaEl0 = document.getElementById('lab-sheet-patient-meta');
    if (labMetaEl0) labMetaEl0.innerText = '';
    document.getElementById('lab-sheet-doctor').innerText = '—';
    const payEl = document.getElementById('lab-sheet-pay');
    if (payEl) { payEl.innerText = '—'; payEl.className = 'badge bg-secondary'; }
    document.getElementById('lab-sheet-items-body').innerHTML = '<tr><td colspan="4" class="text-center text-muted small py-3">কোনো ল্যাব মেমো দেখানো হচ্ছে না — নতুন মেমো তৈরি করুন।</td></tr>';
    const subRow = document.getElementById('lab-sheet-subtotal-row');
    const discRow = document.getElementById('lab-sheet-discount-row');
    const paidRow = document.getElementById('lab-sheet-paid-row');
    const dueRow = document.getElementById('lab-sheet-due-row');
    const brkRow0 = document.getElementById('lab-sheet-breakdown-row');
    const stampEl0 = document.getElementById('lab-sheet-pay-stamp');
    if (subRow) subRow.style.display = 'none';
    if (discRow) discRow.style.display = 'none';
    if (paidRow) paidRow.style.display = 'none';
    if (dueRow) dueRow.style.display = 'none';
    if (brkRow0) brkRow0.style.display = 'none';
    if (stampEl0) stampEl0.style.display = 'none';
    if (document.getElementById('lab-sheet-total')) document.getElementById('lab-sheet-total').innerText = 0;
}
function clearLabSheetPreview() {
    labSheetCleared = true;
    renderLabA4Sheet();
}
// v5.3.26 (E): লাইভ ড্রাফট মেমো — ফর্মের বর্তমান অবস্থা থেকে তৈরি; সেভ হয় না।
// v5.3.26 (F): ড্রাফটের তারিখ ফর্মের #lab-date থেকে আসে (খালি থাকলে আজকের
// তারিখ) — আজকের তারিখ কখনো জোর করে বসানো হয় না।
function erpLabDraftMemo() {
    if (!selectedLabTestIds.length) return null;
    var selTests = selectedLabTestIds.map(function (id) {
        return labCatalogAll().find(function (x) { return Number(x.id) === Number(id); });
    }).filter(Boolean);
    if (!selTests.length) return null;
    var subtotal = selTests.reduce(function (s, t) { return s + (Number(t.fee) || 0); }, 0);
    var isLabRole = (typeof currentUserRole !== 'undefined' && (currentUserRole === 'lab' || currentUserRole === 'pathology'));
    var disc = isLabRole ? 0 : (Number(document.getElementById('lab-disc')?.value) || 0);
    var discType = document.getElementById('lab-disc-type')?.value || 'tk';
    var discAmt = labCalcDiscountAmount(subtotal, disc, discType);
    var net = Math.max(0, subtotal - discAmt);
    var paid = isLabRole ? 0 : Math.min(Math.max(0, Number(document.getElementById('lab-paid-now')?.value) || 0), net);
    var labDate = (document.getElementById('lab-date') || {}).value || erpTodayStr();
    var patDisplay = (document.getElementById('lab-patient') || {}).value?.trim() || 'Walk-in Patient';
    var refDoc = document.getElementById('lab-ref-doc')?.value || '';
    return {
        _draft: true,
        id: 'DRAFT',
        date: labDate,
        dateTime: labDate,
        patient: patDisplay,
        ageGender: (document.getElementById('lab-age-gender') || {}).value?.trim() || '',
        phone: (document.getElementById('lab-phone') || {}).value?.trim() || '',
        address: (document.getElementById('lab-address') || {}).value?.trim() || '',
        referredDoctor: refDoc,
        refDoc: refDoc, // v5.3.27 (2): ড্রাফটের শিট/প্রিন্টেও রেফার্ড ডাক্তার দেখায় (আগে 'Self' হতো)।
        // v5.3.28: ড্রাফটেও ফর্মের রেজাল্ট থাকে (শিট প্রিভিউতে দেখায় না, সেভে যায়)।
        items: selTests.map(function (t) { var it = { id: t.id, name: t.name, fee: Number(t.fee) || 0 }; var r = lisCollectDraftResults(t.id); if (Object.keys(r).length) it.results = r; var ty = labTestType(t); if (ty !== 'table') it.type = ty; if (ty === 'antibiogram') { var ab = lisCollectDraftAntibiogram(t.id); if (ab) { it.organism = ab.organism; it.colonyCount = ab.colonyCount; it.incubation = ab.incubation; it.antibiogram = ab.antibiogram; } } return it; }),
        subtotal: subtotal,
        discount: discAmt,
        discType: discType,
        fee: net,
        paid: paid,
        isDue: net - paid > 0
    };
}

function renderLabA4Sheet() {
    const refBtn = document.getElementById('btn-lab-sheet-refund');
    const refBanner = document.getElementById('lab-sheet-refund-banner');
    const payBtn = document.getElementById('btn-lab-sheet-paydue');
    // v5.3.26 (E): ড্রাফট মোড — টেস্ট সিলেক্ট থাকলে ফর্মের লাইভ অবস্থা
    // থেকে ড্রাফট মেমো দেখানো হয় (সেভ হয় না); না থাকলে আগের মতো সেভ করা মেমো।
    // v5.3.8: ডান চাপলে প্রিভিউ ফাঁকা থাকে — ড্রাফট না থাকলে নতুন মেমো তৈরি বা
    // হিস্ট্রি থেকে দেখা না পর্যন্ত এখানে কিছু দেখানো হয় না (রেকর্ড মোছা হয় না)।
    var draft = erpLabDraftMemo();
    if (labSheetCleared && !draft) { clearLabSheetView(); return; }
    const l = draft || labReports.find(x => x.id === currentViewedLabId) || labReports[labReports.length - 1];
    if (!l) {
        clearLabSheetView();
        return;
    }
    var isDraft = !!draft;
    if (!isDraft) currentViewedLabId = l.id;
    const refAmt = Number(l.refundAmount) || 0;
    const isFullRef = !!l.refunded || (refAmt > 0 && Number(l.fee) <= 0);
    const isPartRef = refAmt > 0 && Number(l.fee) > 0;

    // v5.3.26 (F): ড্রাফটের তারিখ ফর্মের #lab-date থেকে আসে — আজকের তারিখ বসানো হয় না।
    document.getElementById('lab-sheet-memo-no').innerText = isDraft ? `📝 ড্রাফট | ${erpShowDate(l.dateTime || l.date)}` : `${l.id} | ${erpShowDate(l.dateTime || l.date)}`;
    document.getElementById('lab-sheet-patient').innerText = l.patient;
    // v5.3.12: শিটের রোগীর লাইনে বয়স/লিঙ্গ ও ফোন (থাকলে)।
    // v5.3.24: ব্লাড গ্রুপ আর দেখানো হয় না (ল্যাব এন্ট্রি থেকে তুলে দেওয়া হয়েছে)।
    const labMetaEl = document.getElementById('lab-sheet-patient-meta');
    if (labMetaEl) {
        const metaParts = [];
        if (l.ageGender) metaParts.push(l.ageGender);
        if (l.phone) metaParts.push(l.phone);
        if (l.address) metaParts.push(l.address);
        labMetaEl.innerText = metaParts.join(' • ');
    }
    document.getElementById('lab-sheet-doctor').innerText = l.refDoc || 'Self';
    const payEl = document.getElementById('lab-sheet-pay');
    if (isFullRef) {
        payEl.innerText = `রিটার্নড (−${refAmt} ৳)`;
        payEl.className = 'badge bg-danger';
    } else if (isPartRef) {
        payEl.innerText = `${l.fee} ৳ (রিটার্ন −${refAmt}৳)`;
        payEl.className = 'badge bg-warning text-dark';
    } else {
        // v5.3.8: জমা/বাকি দেখানো হয় (আংশিক পেমেন্ট)।
        const labPaidAmt = labMemoPaid(l);
        const labDueAmt = labMemoDue(l);
        // v5.3.10: পুরো পরিশোধ হলে ব্যাজে স্পষ্ট "পেমেন্ট ক্লিয়ার" লেখা থাকে।
        payEl.innerText = labDueAmt > 0 ? `জমা ${labPaidAmt.toLocaleString()}৳ • বাকি ${labDueAmt.toLocaleString()}৳` : `✓ পেমেন্ট ক্লিয়ার — জমা ${labPaidAmt.toLocaleString()}৳`;
        payEl.className = labDueAmt > 0 ? 'badge bg-danger' : 'badge bg-success';
    }
    document.getElementById('lab-sheet-total').innerText = l.fee;

    if (refBanner) {
        if (refAmt > 0) {
            const orig = Number(l.originalFee) || (Number(l.fee) + refAmt);
            refBanner.style.display = '';
            refBanner.innerHTML = `<strong>💸 টাকা রিটার্ন / রিফান্ড তথ্য:</strong> মোট বিল ছিল <strong>${orig.toLocaleString()} ৳</strong> • রিটার্ন দেওয়া হয়েছে <strong>${refAmt.toLocaleString()} ৳</strong> (${l.refundMethod || l.method || 'Cash'})${l.refundedAt ? ' • সময়: ' + erpShowDate(l.refundedAt) : ''}${l.refundReason ? ' • কারণ: ' + l.refundReason : ''} • <strong>নিট: ${Number(l.fee).toLocaleString()} ৳</strong>`;
        } else {
            refBanner.style.display = 'none';
        }
    }

    if (refBtn) {
        // v5.3.17: রিফান্ড বোতাম শুধু অ্যাডমিন দেখে। v5.3.26: ড্রাফটে রিফান্ড নেই।
        refBtn.style.display = (!isDraft && currentUserRole === 'admin' && !l.isDue && Number(l.fee) > 0) ? '' : 'none';
    }
    // v5.3.8: বাকি থাকলে বাকি-পরিশোধ বোতাম; পেমেন্ট হয়ে গেলে ডিলিট কলাম লুকানো।
    // v5.3.17: ল্যাব রোল Collect-due বোতাম দেখে না।
    if (payBtn) {
        payBtn.style.display = (!isDraft && (currentUserRole !== 'lab' && currentUserRole !== 'pathology') && labMemoDue(l) > 0) ? '' : 'none';
    }
    // v5.3.9: পুরো পরিশোধ হলে রসিদ প্রিন্ট বোতাম দেখানো হয়।
    const recBtn = document.getElementById('btn-lab-sheet-receipt');
    if (recBtn) recBtn.style.display = (!isDraft && labMemoDue(l) <= 0 && labMemoPaid(l) > 0 && !l.refunded) ? '' : 'none';
    // v5.3.28: প্যাথোলজি রিপোর্ট বোতাম — শুধু সেভ করা মেমোতে (ড্রাফটে নয়)।
    const lisBtn = document.getElementById('btn-lab-sheet-lis');
    if (lisBtn) lisBtn.style.display = (!isDraft && l) ? '' : 'none';
    // v5.3.28 (সংশোধিত): LIS রিপোর্ট প্রিন্ট বোতাম — শুধু রিসেপশন/অ্যাডমিন, শুধু
    // সেভ করা মেমোতে, রিপোর্ট সম্পূর্ণ + বাকি ০ হলে। প্যাথোলজি/ল্যাব কখনো দেখে না।
    // বাকি থাকলে বা রিপোর্ট অসম্পূর্ণ হলে বাটন লুকানো + শিটে বার্তা।
    const lisPrintBtn = document.getElementById('btn-lab-sheet-lis-print');
    const lisComplete = (!isDraft && l) ? lisReportComplete(l) : false;
    const lisDueAmt = (!isDraft && l) ? labMemoDue(l) : 0;
    const lisShowPrint = (!isDraft && l && lisComplete && lisDueAmt <= 0 && lisPrintCanRole());
    if (lisPrintBtn) lisPrintBtn.style.display = lisShowPrint ? '' : 'none';
    // বার্তার অবস্থা প্রত্যেক রেন্ডারে ঠিক করা হয় (আগের বার্তা আটকে থাকে না)।
    if (lisShowPrint) {
        lisSheetPrintMsg('');
    } else if (!isDraft && l && lisPrintCanRole() && !lisComplete) {
        lisSheetPrintMsg('📋 রিপোর্ট এখনো সম্পূর্ণ নয় — সব টেস্টের রেজাল্ট লেখা হলে প্রিন্ট করা যাবে।');
    } else if (!isDraft && l && lisPrintCanRole() && lisDueAmt > 0) {
        lisSheetPrintMsg('🔒 বকেয়া থাকায় প্রিন্ট করা যাবে না — পুরো পেমেন্ট হলে প্রিন্ট করা যাবে (বাকি ' + lisDueAmt.toLocaleString() + ' ৳)।');
    } else {
        lisSheetPrintMsg('');
    }
    const labIsPaid = labMemoPaid(l) > 0;
    const delHead = document.getElementById('lab-sheet-del-col-head');
    if (delHead) delHead.style.display = (isDraft || !labIsPaid) ? '' : 'none';

    // v5.3.26: ড্রাফটের সারিতে ✕ চাপলে সিলেক্টেড টেস্ট সরে (removeLabTest) —
    // সেভ করা মেমোর deleteTestFromLabMemo নয়।
    const rows = isDraft
        ? l.items.map((it, idx) => `
            <tr>
                <td>${idx + 1}</td>
                <td><strong>${it.name}</strong></td>
                <td class="text-end fw-bold">${it.fee} ৳</td>
                <td class="no-print-zone"><button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="removeLabTest(${it.id})" title="এই টেস্টটি সরান">🗑️</button></td>
            </tr>
        `).join('')
        : (l.items && l.items.length > 0)
        ? l.items.map((it, idx) => `
            <tr class="${it.refunded ? 'table-danger text-muted' : ''}">
                <td>${idx + 1}</td>
                <td><strong class="${it.refunded ? 'text-decoration-line-through' : ''}">${it.name}</strong>${it.refunded ? ' <span class="soft-badge soft-red ms-1">রিটার্নড</span>' : ''}</td>
                <td class="text-end fw-bold ${it.refunded ? 'text-decoration-line-through' : ''}">${it.fee} ৳</td>
                <td class="no-print-zone">${it.refunded ? '<span class="text-danger small">✕</span>' : (labIsPaid ? '<span class="text-muted small" title="পেমেন্ট হয়ে গেছে — এডিট করা যাবে না">🔒</span>' : `<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="deleteTestFromLabMemo('${l.id}', ${idx})" title="এই টেস্টটি মেমো থেকে মুছে দিন">🗑️</button>`)}</td>
            </tr>
        `).join('')
        : `<tr><td>1</td><td><strong class="${isFullRef ? 'text-decoration-line-through' : ''}">${l.test}</strong>${isFullRef ? ' <span class="soft-badge soft-red ms-1">রিটার্নড</span>' : ''}</td><td class="text-end fw-bold">${l.fee} ৳</td><td class="no-print-zone">${labIsPaid ? '<span class="text-muted small" title="পেমেন্ট হয়ে গেছে — এডিট করা যাবে না">🔒</span>' : `<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="deleteTestFromLabMemo('${l.id}', 0)" title="এই টেস্টটি মেমো থেকে মুছে দিন">🗑️</button>`}</td></tr>`;
    document.getElementById('lab-sheet-items-body').innerHTML = rows;
    // v5.3.7 (ex-v5.3.4): ছাড় থাকলে মোট/ছাড় দেখানো হয় (পুরনো মেমোতে discount না
    // থাকলে আইটেমের যোগফল থেকে বের করা হয়)।
    const labSub = (l.subtotal !== undefined && l.subtotal !== null) ? Number(l.subtotal) : ((l.items || []).reduce(function (s, it) { return s + (Number(it.fee) || 0); }, 0) || Number(l.fee) || 0);
    const labDisc = (l.discount !== undefined && l.discount !== null) ? Number(l.discount) : Math.max(0, labSub - (Number(l.fee) || 0));
    const labSubRow = document.getElementById('lab-sheet-subtotal-row');
    const labDiscRow = document.getElementById('lab-sheet-discount-row');
    if (labSubRow) labSubRow.style.display = labDisc > 0 ? '' : 'none';
    if (labDiscRow) labDiscRow.style.display = labDisc > 0 ? '' : 'none';
    if (document.getElementById('lab-sheet-subtotal')) document.getElementById('lab-sheet-subtotal').innerText = labSub;
    if (document.getElementById('lab-sheet-discount')) document.getElementById('lab-sheet-discount').innerText = labDisc;
    const sheetDiscPctEl = document.getElementById('lab-sheet-discount-pct');
    if (sheetDiscPctEl) sheetDiscPctEl.innerText = labDisc > 0 ? ' (' + labDiscountPercentOf(l) + '%)' : '';
    // v5.3.10: জমা/বাকি সারি সবসময় দেখা যায় (আংশিক পেমেন্ট) — বাকি ০ হলে
    // "বাকি: ০ ৳" সবুজ করে দেখানো হয়, সারি লুকানো হয় না। রিফান্ড মেমোতে
    // আগের মতোই থাকে (বাকি থাকলেই শুধু দেখায়)।
    const labPaidAmt2 = labMemoPaid(l);
    const labDueAmt2 = labMemoDue(l);
    const paidRow = document.getElementById('lab-sheet-paid-row');
    const dueRow = document.getElementById('lab-sheet-due-row');
    const isRefundMemo = isFullRef || isPartRef;
    // v5.3.26: জমা/বাকি সারি সবসময় দেখা যায় — আংশিক পেমেন্টেও পূর্ণ
    // পেমেন্টের মতোই একই সারসংক্ষেপ বাক্স (মোট • জমা • বাকি)।
    if (paidRow) paidRow.style.display = '';
    if (dueRow) {
        dueRow.style.display = '';
        const dueLabel = document.getElementById('lab-sheet-due-label');
        const dueCell = document.getElementById('lab-sheet-due-cell');
        [dueLabel, dueCell].forEach(function (c) { if (!c) return; c.className = 'text-end ' + (labDueAmt2 > 0 ? 'text-danger' : 'text-success'); });
    }
    if (document.getElementById('lab-sheet-paid')) document.getElementById('lab-sheet-paid').innerText = labPaidAmt2;
    if (document.getElementById('lab-sheet-due')) document.getElementById('lab-sheet-due').innerText = labDueAmt2;
    // v5.3.10: পেমেন্ট ভাঙন — অগ্রিম + পরে পরিশোধ (এক লাইনে)।
    const brkRow = document.getElementById('lab-sheet-breakdown-row');
    const brkEl = document.getElementById('lab-sheet-breakdown');
    // v5.3.10: helpers may be absent in older test harnesses — guard them
    // (same typeof pattern v5.3.9 used for openLabReceiptModal); without the
    // helpers the breakdown row simply stays hidden.
    const laterPay = (typeof labPaymentsTotal === 'function') ? labPaymentsTotal(l) : 0;
    const advPay = (typeof labAdvancePaid === 'function') ? labAdvancePaid(l) : labPaidAmt2;
    // v5.3.27 (2): রসিদের মতোই ভাঙন সবসময় — একবারে জমা দিলেও অগ্রিম দেখায়;
    // পরে পরিশোধ থাকলে অগ্রিম + পরিশোধ + শেষ পেমেন্ট (রসিদের শেষ পেমেন্ট সারির মতো)।
    if (brkRow) {
        const lastPay2 = (typeof labLastPayment === 'function') ? labLastPayment(l) : null;
        if (!isRefundMemo && labPaidAmt2 > 0) {
            brkRow.style.display = '';
            if (brkEl) {
                let brkTxt = '';
                if (laterPay > 0) {
                    brkTxt = advPay > 0 ? `অগ্রিম ${advPay.toLocaleString()}৳ + পরিশোধ ${laterPay.toLocaleString()}৳ = জমা ${labPaidAmt2.toLocaleString()}৳` : `পরিশোধ ${laterPay.toLocaleString()}৳ = জমা ${labPaidAmt2.toLocaleString()}৳`;
                } else {
                    brkTxt = `অগ্রিম ${labPaidAmt2.toLocaleString()}৳ = জমা ${labPaidAmt2.toLocaleString()}৳`;
                }
                if (lastPay2) brkTxt += ` • শেষ পেমেন্ট: ${Number(lastPay2.amount).toLocaleString()}৳ (${lastPay2.method || 'Cash'})`;
                brkEl.innerText = brkTxt;
            }
        } else {
            brkRow.style.display = 'none';
        }
    }
    // v5.3.10: পেমেন্ট স্ট্যাটাস স্ট্যাম্প — শিটের ভেতরে, প্রিন্টেও ছাপা হয়
    // (no-print-zone-এ নয়)। ক্লিয়ার হলে সবুজ স্ট্যাম্প, আংশিক জমা থাকলে লাল
    // বাকি-সূচক। কোনো টাকা জমা না হলে স্ট্যাম্প দেখানো হয় না — বাকি সারি ও
    // ব্যাজেই পুরো বিল বাকি দেখা যায়। রিফান্ড মেমোতে রিফান্ড ব্যানারই থাকে।
    const stampEl = document.getElementById('lab-sheet-pay-stamp');
    if (stampEl) {
        if (isRefundMemo || labPaidAmt2 <= 0) {
            stampEl.style.display = 'none';
        } else if (labDueAmt2 <= 0) {
            stampEl.style.display = '';
            stampEl.className = 'alert alert-success py-2 px-3 small mb-3';
            stampEl.innerHTML = `<strong>✓ পেমেন্ট ক্লিয়ার হয়েছে</strong> — মোট ${Number(l.fee).toLocaleString()} ৳ পরিশোধ সম্পূর্ণ • বাকি <strong>০ ৳</strong>`;
        } else {
            stampEl.style.display = '';
            stampEl.className = 'alert alert-danger py-2 px-3 small mb-3';
            stampEl.innerHTML = `<strong>বাকি ${labDueAmt2.toLocaleString()} ৳</strong> — মোট ${Number(l.fee).toLocaleString()} ৳-এর মধ্যে ${labPaidAmt2.toLocaleString()} ৳ জমা হয়েছে`;
        }
    }
}

function openLabRefundModal(labId) {
    // v5.3.17: রিফান্ড শুধু অ্যাডমিন (H1)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const l = labReports.find(x => x.id === labId);
    if (!l) return;
    if (l.isDue) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">⚠️ এটি বকেয়া মেমো (টাকা জমা হয়নি)। সরাসরি টেস্ট ডিলিট/বাতিল করুন।</div>`;
        return;
    }
    const remFee = Number(l.fee) || 0;
    if (remFee <= 0) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-info py-2 small">এই মেমোর সম্পূর্ণ টাকা আগেই রিটার্ন দেওয়া হয়েছে।</div>`;
        return;
    }
    currentRefundLabId = l.id;
    document.getElementById('lab-refund-error').innerHTML = '';
    document.getElementById('lab-refund-summary').innerHTML = `
        <div class="d-flex justify-content-between align-items-center">
            <div><strong>${l.id}</strong> • ${l.patientName || l.patient}</div>
            <span class="soft-badge soft-green">জমা আছে: ${remFee.toLocaleString()} ৳</span>
        </div>
        <div class="text-muted mt-1" style="font-size:12px;">তারিখ: ${erpShowDate(l.dateTime || l.date)} • মাধ্যম: ${l.method || 'Cash'}${l.refundAmount ? ' • পূর্বে রিটার্ন: ' + l.refundAmount + ' ৳' : ''}</div>
    `;

    const items = (l.items && l.items.length)
        ? l.items.map((it, idx) => ({ idx, name: it.name, fee: Number(it.fee) || 0, refunded: !!it.refunded }))
        : [{ idx: 0, name: l.test, fee: remFee, refunded: false }];

    const activeItems = items.filter(it => !it.refunded);
    document.getElementById('lab-refund-tests-list').innerHTML = activeItems.map(it => `
        <label class="d-flex justify-content-between align-items-center py-1 px-1 border-bottom small mb-0" style="cursor:pointer;">
            <span><input type="checkbox" class="form-check-input me-2 lab-refund-chk" data-idx="${it.idx}" data-fee="${it.fee}" checked onchange="recalcLabRefundAmount()"> ${it.name}</span>
            <strong class="num-font">${it.fee.toLocaleString()} ৳</strong>
        </label>
    `).join('') || `<div class="text-muted small py-1">সব টেস্ট রিটার্নড</div>`;

    const amtInput = document.getElementById('lab-refund-amount');
    amtInput.max = remFee;
    amtInput.value = remFee;

    const methodSel = document.getElementById('lab-refund-method');
    const origM = (l.method || 'Cash').trim();
    methodSel.value = ['Cash', 'bKash', 'Nagad', 'Card'].includes(origM) ? origM : 'Cash';
    document.getElementById('lab-refund-reason').value = '';
    document.getElementById('erp-lab-refund-modal').style.display = 'flex';
}

function closeLabRefundModal() {
    currentRefundLabId = null;
    const m = document.getElementById('erp-lab-refund-modal');
    if (m) m.style.display = 'none';
}

// v5.3.8: ল্যাব বাকি পরিশোধ — রিপোর্ট নেওয়ার সময় বাকি টাকা জমা নেওয়া।
let currentPayLabId = null;
function openLabPayDueModal(labId) {
    // v5.3.17: বাকি পরিশোধ (Collect-due) ল্যাব রোল করতে পারে না — রিসেপশন/অ্যাডমিনের কাজ।
    if (typeof currentUserRole !== 'undefined' && (currentUserRole === 'lab' || currentUserRole === 'pathology')) return;
    const l = labReports.find(x => x.id === labId);
    if (!l) return;
    const dueAmt = labMemoDue(l);
    if (dueAmt <= 0) {
        const alertEl0 = document.getElementById('lab-alert');
        if (alertEl0) alertEl0.innerHTML = `<div class="alert alert-info py-2 small">এই মেমোর কোনো বাকি নেই।</div>`;
        return;
    }
    currentPayLabId = l.id;
    const errEl = document.getElementById('lab-pay-error');
    if (errEl) errEl.innerHTML = '';
    const warnEl0 = document.getElementById('lab-pay-overwarn');
    if (warnEl0) warnEl0.innerHTML = '';
    // v5.3.22: ছবির মতো সাজানো — হেডার ব্যাজ, লাল ব্যানার, টেস্ট টেবিল, নেট/জমা/বাকি।
    const netFee = Number(l.fee) || 0;
    const paidAmt = labMemoPaid(l);
    const labSub = (l.subtotal !== undefined && l.subtotal !== null) ? Number(l.subtotal) : ((l.items || []).reduce(function (s, it) { return s + (Number(it.fee) || 0); }, 0) || netFee);
    const discAmt = (l.discount !== undefined && l.discount !== null) ? Number(l.discount) : Math.max(0, labSub - netFee);
    const badgeEl = document.getElementById('lab-pay-badge');
    if (badgeEl) badgeEl.innerText = 'জমা ' + paidAmt.toLocaleString() + ' ৳ • বাকি ' + dueAmt.toLocaleString() + ' ৳';
    const lineEl = document.getElementById('lab-pay-patient-line');
    if (lineEl) lineEl.innerText = 'Patient: ' + (l.patientName || l.patient || '—') + ' • ' + l.id + ' • ' + erpShowDate(l.dateTime || l.date);
    const bannerEl = document.getElementById('lab-pay-banner');
    if (bannerEl) bannerEl.innerText = 'বাকি ' + dueAmt.toLocaleString() + ' ৳ — মোট ' + netFee.toLocaleString() + ' ৳-এর মধ্যে ' + paidAmt.toLocaleString() + ' ৳ জমা হয়েছে';
    const testsEl = document.getElementById('lab-pay-tests-body');
    if (testsEl) {
        testsEl.innerHTML = (l.items && l.items.length)
            ? l.items.map(function (it, idx) { return '<tr><td>' + (idx + 1) + '</td><td>' + it.name + '</td><td class="text-end fw-bold">' + (Number(it.fee) || 0).toLocaleString() + ' ৳</td></tr>'; }).join('')
            : '<tr><td>1</td><td>' + (l.test || '—') + '</td><td class="text-end fw-bold">' + netFee.toLocaleString() + ' ৳</td></tr>';
    }
    const grossRow = document.getElementById('lab-pay-gross-row');
    if (grossRow) grossRow.style.display = discAmt > 0 ? '' : 'none';
    const grossEl = document.getElementById('lab-pay-gross');
    if (grossEl) grossEl.innerText = labSub.toLocaleString();
    const discRow = document.getElementById('lab-pay-disc-row');
    if (discRow) discRow.style.display = discAmt > 0 ? '' : 'none';
    const discEl = document.getElementById('lab-pay-disc');
    if (discEl) discEl.innerText = labDiscountText(l);
    const netEl = document.getElementById('lab-pay-net');
    if (netEl) netEl.innerText = netFee.toLocaleString();
    const payPaidEl = document.getElementById('lab-pay-paid');
    if (payPaidEl) payPaidEl.innerText = paidAmt.toLocaleString();
    const amtInput = document.getElementById('lab-pay-amount');
    if (amtInput) { amtInput.max = dueAmt; amtInput.value = 0; }
    const methodSel = document.getElementById('lab-pay-method');
    const origM = (l.method || 'Cash').trim();
    if (methodSel) methodSel.value = ['Cash', 'bKash', 'Nagad', 'Card'].includes(origM) ? origM : 'Cash';
    updateLabPayRemaining();
    const modalEl = document.getElementById('erp-lab-pay-modal');
    if (modalEl) modalEl.style.display = 'flex';
}
function closeLabPayDueModal() {
    currentPayLabId = null;
    const m = document.getElementById('erp-lab-pay-modal');
    if (m) m.style.display = 'none';
}
function confirmLabPayDue(e) {
    e.preventDefault();
    // v5.3.17: বাকি পরিশোধ ল্যাব রোল করতে পারে না।
    if (typeof currentUserRole !== 'undefined' && (currentUserRole === 'lab' || currentUserRole === 'pathology')) return;
    const l = labReports.find(x => x.id === currentPayLabId);
    if (!l) return;
    const dueAmt = labMemoDue(l);
    const prevPaid = labMemoPaid(l);
    const errDiv = document.getElementById('lab-pay-error');
    const amtEl = document.getElementById('lab-pay-amount');
    const amt = Number(amtEl && amtEl.value) || 0;
    if (amt <= 0 || amt > dueAmt) {
        if (errDiv) errDiv.innerHTML = `<div class="alert alert-danger py-2 small">পরিশোধের টাকা ১ থেকে ${dueAmt.toLocaleString()} ৳-এর মধ্যে হতে হবে।</div>`;
        return;
    }
    const methodEl = document.getElementById('lab-pay-method');
    const method = (methodEl && methodEl.value) || 'Cash';
    const nowTime = erpTodayStr() + ' ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    if (!Array.isArray(l.payments)) l.payments = [];
    l.payments.push({ amount: amt, method: method, date: erpTodayStr(), dateTime: nowTime, collectedBy: currentUserRole || '' });
    l.paid = +(labMemoPaid(l) + amt).toFixed(2);
    erpAddAuditLog('বাকি আদায়', l.id + ' — ' + amt + ' ৳ (' + method + ')');
    if (labMemoDue(l) <= 0) l.isDue = false;
    if (l.bedId) {
        const b = beds.find(x => x.id === l.bedId);
        if (b) b.labDue = Math.max(0, Number(b.labDue || 0) - amt);
    }
    saveState();
    closeLabPayDueModal();
    renderLabA4Sheet();
    renderAll();
    const alertEl = document.getElementById('lab-alert');
    if (alertEl) alertEl.innerHTML = `<div class="alert alert-success py-2 small">✓ মেমো <strong>${l.id}</strong>-তে <strong>${amt.toLocaleString()} ৳</strong> (${method}) জমা হয়েছে। বাকি: <strong>${labMemoDue(l).toLocaleString()} ৳</strong>।</div>`;
    // v5.3.22: প্রত্যেক বাকি পরিশোধের পর রসিদ দেখানো হয় (আংশিক হলেও) — প্রিন্ট বোতাম সহ।
    if (typeof openLabReceiptModal === 'function') { openLabReceiptModal(l.id, { prevPaid: prevPaid }); }
}

// v5.3.9: ল্যাব বাকি লিস্ট ও পেমেন্ট-ক্লিয়ার রসিদ।
function labPaymentsTotal(l) {
    if (!l || !Array.isArray(l.payments)) return 0;
    return l.payments.reduce(function (s, p) { return s + (Number(p.amount) || 0); }, 0);
}
function labAdvancePaid(l) {
    if (!l) return 0;
    return Math.max(0, labMemoPaid(l) - labPaymentsTotal(l));
}
function labLastPayment(l) {
    if (!l || !Array.isArray(l.payments) || !l.payments.length) return null;
    return l.payments[l.payments.length - 1];
}
// v5.3.14: বাকি লিস্টে খোঁজা — নাম / মোবাইল / মেমো নং (LAB-xxx) / কেবিন।
function labDueMatchesSearch(l, q) {
    if (!q) return true;
    const needle = String(q).trim().toLowerCase();
    if (!needle) return true;
    const hay = [(l.patientName || l.patient || ''), (l.phone || ''), (l.id || ''), (l.bedId || '')].join(' ').toLowerCase();
    return hay.indexOf(needle) !== -1;
}
function clearLabDueSearch() {
    const inp = document.getElementById('lab-due-search');
    if (inp) inp.value = '';
    renderLabDueList();
}
function renderLabDueList() {
    const container = document.getElementById('lab-due-list-body');
    if (!container) return;
    const dues = labReports.filter(function (l) { return labMemoDue(l) > 0; }).slice().reverse();
    // v5.3.14: খোঁজা থাকলে শুধু মিলে যাওয়া বাকিগুলো দেখায় (সংখ্যা ও মোট বাকিও মিল অনুযায়ী)।
    const searchEl = document.getElementById('lab-due-search');
    const searchQ = searchEl ? searchEl.value : '';
    const shown = dues.filter(function (l) { return labDueMatchesSearch(l, searchQ); });
    const cntBadge = document.getElementById('lab-due-count-badge');
    if (cntBadge) cntBadge.innerText = shown.length + 'টি';
    const totView = document.getElementById('lab-due-total-view');
    if (totView) totView.innerText = shown.reduce(function (s, l) { return s + labMemoDue(l); }, 0).toLocaleString();
    if (!shown.length) {
        if (searchQ.trim()) {
            container.innerHTML = `<div class="text-center text-muted small py-3 border rounded-3 bg-light">🔍 "${searchQ.trim()}" দিয়ে কিছু পাওয়া যায়নি — অন্য নাম / মোবাইল / মেমো নং লিখে দেখুন<br><button type="button" class="btn btn-sm btn-outline-secondary mt-2" onclick="clearLabDueSearch()">সব দেখুন</button></div>`;
        } else {
            container.innerHTML = `<div class="text-center text-muted small py-3 border rounded-3 bg-light">কোনো বাকি নেই — সব ল্যাব পেমেন্ট ক্লিয়ার ✓</div>`;
        }
        return;
    }
    container.innerHTML = shown.map(function (l) {
        const paidAmt = labMemoPaid(l);
        const dueAmt = labMemoDue(l);
        return `
            <div class="lab-memo-box is-due lab-collect-row" onclick="viewLabReportOnSheet('${l.id}')" style="cursor:pointer;" title="মোট ${Number(l.fee).toLocaleString()}৳ • জমা ${paidAmt.toLocaleString()}৳">
                <div class="d-flex justify-content-between align-items-start gap-2">
                    <div class="min-w-0">
                        <div class="fw-bold small">${l.patientName || l.patient}</div>
                        <div class="small text-muted">${l.id} | ${erpShowDate(l.dateTime || l.date)}</div>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                        <span class="fw-bold num-font text-danger">${dueAmt.toLocaleString()} ৳</span>
                        <button type="button" class="btn btn-sm lab-collect-btn" onclick="event.stopPropagation(); openLabPayDueModal('${l.id}')">Collect</button>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}
let currentReceiptLabId = null;
function openLabReceiptModal(labId, opts) {
    const l = labReports.find(function (x) { return x.id === labId; });
    if (!l) return;
    currentReceiptLabId = l.id;
    const paidAmt = labMemoPaid(l);
    const dueAmt = labMemoDue(l);
    const advAmt = labAdvancePaid(l);
    const lastPay = labLastPayment(l);
    const prevPaidOpt = (opts && typeof opts.prevPaid === 'number') ? opts.prevPaid : null;
    const discAmt = (l.discount !== undefined && l.discount !== null) ? Number(l.discount) : 0;
    const labSub = (l.subtotal !== undefined && l.subtotal !== null) ? Number(l.subtotal) : ((l.items || []).reduce(function (s, it) { return s + (Number(it.fee) || 0); }, 0) || Number(l.fee) || 0);
    document.getElementById('lab-receipt-no').innerText = 'রসিদ নং: ' + l.id;
    // v5.3.22: আংশিক পেমেন্টে ব্যাজ/স্ট্যাম্প "ক্লিয়ার" বলে না — বাকি দেখায়।
    const rBadgeEl = document.getElementById('lab-receipt-badge');
    if (rBadgeEl) {
        rBadgeEl.innerText = dueAmt > 0 ? ('💰 পেমেন্ট জমা হয়েছে — বাকি ' + dueAmt.toLocaleString() + ' ৳') : '✓ পেমেন্ট ক্লিয়ার হয়েছে';
        rBadgeEl.className = 'soft-badge ' + (dueAmt > 0 ? 'soft-blue' : 'soft-green');
    }
    const rStampEl = document.getElementById('lab-receipt-stamp');
    if (rStampEl) rStampEl.innerText = dueAmt > 0 ? ('💰 আংশিক পেমেন্ট — বাকি ' + dueAmt.toLocaleString() + ' ৳') : '✓ পেমেন্ট ক্লিয়ার হয়েছে';
    document.getElementById('lab-receipt-patient').innerText = l.patient || l.patientName || '—';
    document.getElementById('lab-receipt-date').innerText = erpShowDate(l.dateTime || l.date);
    document.getElementById('lab-receipt-doctor').innerText = l.refDoc || 'Self';
    document.getElementById('lab-receipt-memo').innerText = l.id;
    // v5.3.24: রসিদেও রোগীর বয়স ও মোবাইল (থাকলে)।
    document.getElementById('lab-receipt-age').innerText = l.ageGender || '—';
    document.getElementById('lab-receipt-phone').innerText = l.phone || '—';
    // v5.3.26: রসিদে রোগীর ঠিকানা (থাকলে)।
    var rAddrRow = document.getElementById('lab-receipt-address-row');
    if (rAddrRow) rAddrRow.style.display = l.address ? '' : 'none';
    if (document.getElementById('lab-receipt-address')) document.getElementById('lab-receipt-address').innerText = l.address || '—';
    const rows = (l.items && l.items.length)
        ? l.items.map(function (it, idx) { return `<tr><td>${idx + 1}</td><td><strong>${it.name}</strong></td><td class="text-end fw-bold">${Number(it.fee) || 0} ৳</td></tr>`; }).join('')
        : `<tr><td>1</td><td><strong>${l.test || '—'}</strong></td><td class="text-end fw-bold">${Number(l.fee) || 0} ৳</td></tr>`;
    document.getElementById('lab-receipt-items-body').innerHTML = rows;
    document.getElementById('lab-receipt-subtotal').innerText = labSub.toLocaleString();
    const discRow = document.getElementById('lab-receipt-discount-row');
    if (discRow) discRow.style.display = discAmt > 0 ? '' : 'none';
    const rDiscEl = document.getElementById('lab-receipt-discount');
    if (rDiscEl) rDiscEl.innerText = discAmt.toLocaleString();
    const rDiscPctEl = document.getElementById('lab-receipt-discount-pct');
    if (rDiscPctEl) rDiscPctEl.innerText = discAmt > 0 ? ' (' + labDiscountPercentOf(l) + '%)' : '';
    document.getElementById('lab-receipt-total').innerText = (Number(l.fee) || 0).toLocaleString();
    document.getElementById('lab-receipt-advance').innerText = advAmt.toLocaleString();
    const rPrevRow = document.getElementById('lab-receipt-prevpaid-row');
    if (rPrevRow) rPrevRow.style.display = (prevPaidOpt !== null) ? '' : 'none';
    const rPrevEl = document.getElementById('lab-receipt-prevpaid');
    if (rPrevEl) rPrevEl.innerText = (prevPaidOpt !== null ? prevPaidOpt : 0).toLocaleString();
    document.getElementById('lab-receipt-lastpay').innerText = lastPay ? (Number(lastPay.amount).toLocaleString() + ' ৳ (' + (lastPay.method || 'Cash') + ')') : '—';
    document.getElementById('lab-receipt-paid').innerText = paidAmt.toLocaleString();
    document.getElementById('lab-receipt-due').innerText = dueAmt.toLocaleString();
    document.getElementById('erp-lab-receipt-modal').style.display = 'flex';
}
function closeLabReceiptModal() {
    currentReceiptLabId = null;
    const m = document.getElementById('erp-lab-receipt-modal');
    if (m) m.style.display = 'none';
}

function toggleAllLabRefundTests() {
    const chks = Array.from(document.querySelectorAll('.lab-refund-chk'));
    if (!chks.length) return;
    const allChecked = chks.every(c => c.checked);
    chks.forEach(c => { c.checked = !allChecked; });
    recalcLabRefundAmount();
}

function recalcLabRefundAmount() {
    const l = labReports.find(x => x.id === currentRefundLabId);
    if (!l) return;
    const remFee = Number(l.fee) || 0;
    const chks = Array.from(document.querySelectorAll('.lab-refund-chk'));
    const checked = chks.filter(c => c.checked);
    let calc = 0;
    if (checked.length === chks.length) {
        calc = remFee;
    } else {
        calc = checked.reduce((s, c) => s + (Number(c.getAttribute('data-fee')) || 0), 0);
        if (calc > remFee) calc = remFee;
    }
    document.getElementById('lab-refund-amount').value = calc;
}

function confirmLabRefund(e) {
    e.preventDefault();
    // v5.3.17: রিফান্ড শুধু অ্যাডমিন (H1)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const l = labReports.find(x => x.id === currentRefundLabId);
    if (!l) return;
    const remFee = Number(l.fee) || 0;
    const refundAmt = Number(document.getElementById('lab-refund-amount').value) || 0;
    const errDiv = document.getElementById('lab-refund-error');
    if (refundAmt <= 0 || refundAmt > remFee) {
        errDiv.innerHTML = `<div class="alert alert-danger py-2 small">রিটার্ন টাকা ১ থেকে ${remFee.toLocaleString()} ৳-এর মধ্যে হতে হবে।</div>`;
        return;
    }

    const method = document.getElementById('lab-refund-method').value || 'Cash';
    const reason = (document.getElementById('lab-refund-reason').value || '').trim() || 'রোগী টেস্ট বাতিল করেছেন';
    const nowTime = erpTodayStr() + ' ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    const checkedChks = Array.from(document.querySelectorAll('.lab-refund-chk:checked'));
    const checkedIdxs = checkedChks.map(c => Number(c.getAttribute('data-idx')));
    const refundedTestNames = [];

    if (l.originalFee == null) l.originalFee = remFee;
    const isFull = refundAmt >= remFee;

    if (l.items && l.items.length) {
        l.items.forEach((it, idx) => {
            if (isFull || checkedIdxs.includes(idx)) {
                if (!it.refunded) {
                    it.refunded = true;
                    refundedTestNames.push(it.name);
                }
            }
        });
    } else {
        refundedTestNames.push(l.test);
    }

    if (!Array.isArray(l.refunds)) l.refunds = [];
    l.refunds.push({
        amount: refundAmt,
        method: method,
        reason: reason,
        date: erpTodayStr(),
        dateTime: nowTime,
        tests: refundedTestNames
    });

    l.refundAmount = +((Number(l.refundAmount) || 0) + refundAmt).toFixed(2);
    l.fee = +Math.max(0, remFee - refundAmt).toFixed(2);
    l.refunded = (l.fee <= 0 && l.refundAmount > 0);
    l.refundMethod = method;
    l.refundReason = reason;
    l.refundedAt = nowTime;

    erpAddAuditLog('ল্যাব রিফান্ড', l.id + ' — ' + refundAmt + ' ৳ (' + method + ')');
    saveState();
    closeLabRefundModal();
    renderLabA4Sheet();
    renderAll();
    document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">💸 মেমো <strong>${l.id}</strong> থেকে <strong>${refundAmt.toLocaleString()} ৳</strong> (${method}) রিটার্ন করা হয়েছে। নিট বিল: <strong>${l.fee.toLocaleString()} ৳</strong>।</div>`;
}

// মেমো থেকে একটি টেস্ট মুছে ফেলা (v5.3.2 rebase): বিল আবার হিসাব হবে,
// কেবিন-বকেয়া মেমো হলে কেবিনের labDue ও labItems লগও কমবে।
// শেষ টেস্ট মুছলে পুরো মেমো বাতিল হবে।
function deleteTestFromLabMemo(labId, idx) {
    // v5.3.17: মেমো থেকে টেস্ট মুছে বিল কমানো শুধু অ্যাডমিন করতে পারে (H3)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const l = labReports.find(x => x.id === labId);
    if (!l) return;
    // v5.3.8: পেমেন্ট হয়ে গেলে মেমো আর এডিট করা যাবে না।
    if (labMemoPaid(l) > 0) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">⚠️ এই মেমোর পেমেন্ট হয়ে গেছে — আর এডিট করা যাবে না।</div>`;
        return;
    }
    if (!l.items || !l.items.length) {
        if (!confirm(`মেমো ${labId}-টি পুরো বাতিল হবে। নিশ্চিত?`)) return;
        removeLabMemo(labId);
        return;
    }
    const removed = l.items[idx];
    if (!removed) return;
    if (l.items.length === 1) {
        if (!confirm(`"${removed.name}" মুছে দিলে মেমো ${labId}-টি পুরো বাতিল হবে। নিশ্চিত?`)) return;
        removeLabMemo(labId);
        return;
    }
    if (!confirm(`"${removed.name}" টেস্টটি মেমো থেকে মুছে দেব?`)) return;
    const oldFee = Number(l.fee) || 0;
    l.items.splice(idx, 1);
    const newSubtotal = l.items.reduce((s, it) => s + Number(it.fee), 0);
    l.fee = Math.max(0, newSubtotal - (Number(l.disc) || 0));
    l.test = l.items.map(it => it.name).join(', ');
    l.result = l.items[0].res;
    if (l.isDue && l.bedId) {
        const b = beds.find(x => x.id === l.bedId);
        if (b) {
            // v5.3.8: বেডের বকেয়া কমে শুধু বাকির হ্রাসটুকু (আংশিক জমা থাকলে)।
            const dueBefore = Math.max(0, oldFee - labMemoPaid(l));
            const dueAfter = labMemoDue(l);
            b.labDue = Math.max(0, Number(b.labDue || 0) - (dueBefore - dueAfter));
            if (b.labItems) {
                const li = b.labItems.findIndex(x => x.startsWith(labId + ':'));
                if (li >= 0) b.labItems[li] = labId + ': ' + l.items.map(it => it.name).join(', ') + ' (' + l.fee + '৳)';
            }
        }
    }
    saveState();
    renderLabA4Sheet();
    renderAll();
    document.getElementById('lab-alert').innerHTML = `<div class="alert alert-info py-2 small">🗑️ <strong>${removed.name}</strong> মেমো থেকে মুছে দেওয়া হয়েছে। নতুন বিল: <strong>${l.fee} ৳</strong> (বাকি টেস্ট: ${l.items.length}টি)।</div>`;
}

function removeLabMemo(labId) {
    // v5.3.17: ল্যাব মেমো বাতিল শুধু অ্যাডমিন করতে পারে (H3)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const li = labReports.findIndex(x => x.id === labId);
    if (li < 0) return;
    const l = labReports[li];
    // v5.3.8: পেমেন্ট হয়ে গেলে মেমো বাতিল/মোছা যাবে না।
    if (labMemoPaid(l) > 0) {
        document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">⚠️ এই মেমোর পেমেন্ট হয়ে গেছে — বাতিল করা যাবে না।</div>`;
        return;
    }
    if (l.isDue && l.bedId) {
        const b = beds.find(x => x.id === l.bedId);
        if (b) {
            b.labDue = Math.max(0, Number(b.labDue || 0) - labMemoDue(l));
            if (b.labItems) b.labItems = b.labItems.filter(x => !x.startsWith(labId + ':'));
        }
    }
    erpAddAuditLog('ল্যাব মেমো বাতিল', labId + ' — ' + (l.test || '') + ' (' + (Number(l.fee) || 0) + ' ৳)');
    labReports.splice(li, 1);
    currentViewedLabId = labReports.length ? labReports[labReports.length - 1].id : null;
    saveState();
    renderLabA4Sheet();
    renderAll();
    document.getElementById('lab-alert').innerHTML = `<div class="alert alert-warning py-2 small">🗑️ মেমো <strong>${labId}</strong> বাতিল করা হয়েছে (শেষ টেস্টটি মুছে দেওয়া হয়েছে)।</div>`;
}

function getMedPcsPerStrip(m) {
    if (!m) return 10;
    const mm = normalizeMedicine(m);
    if (mm.pcsPerStrip && Number(mm.pcsPerStrip) > 0) return Number(mm.pcsPerStrip);
    if (mm.pricePerPiece > 0 && mm.price > 0) return Math.max(1, Math.round(mm.price / mm.pricePerPiece));
    return 10;
}

function getMedPiecePrice(m) {
    if (!m) return 0;
    const mm = normalizeMedicine(m);
    if (mm.pricePerPiece > 0) return +mm.pricePerPiece.toFixed(2);
    const pps = getMedPcsPerStrip(mm);
    return +(mm.price / pps).toFixed(2);
}

function updatePosLiveStockBadge(med) {
    const infoEl = document.getElementById('pos-live-stock-info');
    if (!infoEl) return;
    if (!med) {
        infoEl.style.display = 'none';
        infoEl.innerHTML = '';
        return;
    }
    const mm = normalizeMedicine(med);
    const pps = getMedPcsPerStrip(mm);
    const pcsPrice = getMedPiecePrice(mm);
    const totalPcs = Math.round(mm.stock * pps);
    const low = isLowStock(mm);
    const out = mm.stock <= 0;
    const badgeCls = out ? 'soft-red' : (low ? 'soft-amber' : 'soft-green');
    const icon = out ? '⛔ স্টক শেষ' : (low ? '⚠️ কম স্টক' : '📦 স্টক আছে');
    infoEl.style.display = '';
    infoEl.innerHTML = `
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 px-2 py-1 rounded-2 bg-white border small">
            <div>
                <span class="soft-badge ${badgeCls}">${icon}: <strong>${Number(mm.stock).toFixed(mm.stock % 1 ? 1 : 0)} পাতা</strong> (${totalPcs.toLocaleString()} পিস)</span>
                <span class="text-muted ms-1">• ১ পাতা = ${pps} পিস</span>
            </div>
            <div class="fw-semibold text-primary">
                ${mm.price.toFixed(2)}৳/পাতা • ${pcsPrice.toFixed(2)}৳/পিস
            </div>
        </div>
    `;
}

function onChangePosSellUnit() {
    const unit = document.getElementById('pos-sell-unit')?.value || 'strip';
    const isPcs = unit === 'pcs';
    const pLbl = document.getElementById('pos-price-label');
    const qLbl = document.getElementById('pos-qty-label');
    if (pLbl) pLbl.innerText = isPcs ? 'দাম (৳/পিস)' : 'দাম (৳/পাতা)';
    if (qLbl) qLbl.innerText = isPcs ? 'সংখ্যা (পিস)' : 'সংখ্যা (পাতা)';

    const typed = (document.getElementById('pos-search-med')?.value || '').trim().toLowerCase();
    const found = medicines.find(m => m.name.toLowerCase() === typed || m.barcode === typed);
    if (found) {
        document.getElementById('pos-unit-price').value = isPcs ? getMedPiecePrice(found) : (Number(found.price) || 0);
        updatePosLiveStockBadge(found);
    }
}

function onTypeSearchMed(val) {
    const clean = val.trim().toLowerCase();
    const sortedMeds = sortWithSearchTop(medicines, clean, m => `${m.name} ${m.generic} ${m.barcode}`);
    const dl = document.getElementById('medicine-datalist');
    if (dl) {
        dl.innerHTML = sortedMeds.map(m => {
            const pps = getMedPcsPerStrip(m);
            const pcsPrice = getMedPiecePrice(m);
            return `<option value="${m.name}">${m.generic} — ${m.price}৳/পাতা (${pcsPrice}৳/পিস) • স্টক: ${m.stock} পাতা (${Math.round(m.stock * pps)} পিস)</option>`;
        }).join('');
    }
    renderMedicineStockTable(clean);

    const found = medicines.find(m => m.name.toLowerCase() === clean || m.barcode === clean);
    if (found) {
        const unit = document.getElementById('pos-sell-unit')?.value || 'strip';
        document.getElementById('pos-unit-price').value = unit === 'pcs' ? getMedPiecePrice(found) : found.price;
        updatePosLiveStockBadge(found);
    } else {
        updatePosLiveStockBadge(null);
    }
}

function renderMedicineStockTable(overrideQuery) {
    const rawQ = overrideQuery !== undefined ? overrideQuery : (document.getElementById('stock-filter-input')?.value || '');
    const medFilter = rawQ.trim().toLowerCase();
    const sortedMeds = sortWithSearchTop(medicines, medFilter, m => `${m.name} ${m.generic} ${m.barcode}`);
    const body = document.getElementById('med-stock-body');
    if (!body) return;
    const isAdmin = currentUserRole === 'admin';
    const head = document.getElementById('med-stock-head');
    if (head) head.innerHTML = '<th>ওষুধ</th><th>দাম</th><th>স্টক</th><th></th>';
    body.innerHTML = sortedMeds.map(m => {
        const isMatch = medFilter && (`${m.name} ${m.generic} ${m.barcode}`).toLowerCase().includes(medFilter);
        const bd = medPriceBreakdown(m);
        const exSt = medExpiryStatus(m);
        const exBadge = exSt === 'expired' ? `<br><span class="soft-badge soft-red">⛔ মেয়াদ শেষ</span>` : (exSt === 'soon' ? `<br><span class="soft-badge soft-amber">⏰ মেয়াদ শেষ হচ্ছে</span>` : '');
        return `
        <tr class="${isMatch ? 'table-warning fw-bold' : ''}">
            <td><strong>${m.name}</strong><br><small class="text-muted">${m.generic}</small>${exBadge}</td>
            <td><span class="fw-bold">${(Number(m.price) || 0).toFixed(2)} ৳</span> <small class="text-muted">/পাতা</small>${bd ? `<br><small class="text-muted">${bd}</small>` : ''}</td>
            <td>${isLowStock(m) ? `<span class="soft-badge soft-red">${m.stock} ⚠️</span>` : `<span class="soft-badge soft-green">${m.stock}</span>`}</td>
            <td class="text-end"><button class="btn btn-sm btn-outline-secondary py-0" onclick="quickAddMedById(${m.id})">+</button>${isAdmin ? ` <button class="btn btn-sm btn-outline-danger py-0" onclick="deleteMedicine(${m.id})" title="এই ওষুধটি স্টক থেকে মুছে দিন">🗑️</button>` : ''}</td>
        </tr>
    `}).join('');
}

// এডমিন শুধু: ভুল এন্ট্রি করা ওষুধ স্টক থেকে মুছে ফেলা (v5.3.2 rebase)
function deleteMedicine(medId) {
    if (currentUserRole !== 'admin') return;
    const idx = medicines.findIndex(m => Number(m.id) === Number(medId));
    if (idx < 0) return;
    const med = medicines[idx];
    if (!confirm(`"${med.name}" ওষুধটি স্টক থেকে মুছে দেব?`)) return;
    erpAddAuditLog('ওষুধ ডিলিট', med.name + ' — স্টক ' + (med.stock || 0) + ' পাতা');
    medicines.splice(idx, 1);
    saveState();
    renderAll();
    const al = document.getElementById('inv-alert');
    if (al) al.innerHTML = `<div class="alert alert-warning py-2 small">🗑️ <strong>${med.name}</strong> স্টক থেকে মুছে দেওয়া হয়েছে।</div>`;
}

// ---- v5.3: স্টক সারাংশ, সম্পূর্ণ তালিকা, অর্ডার লিস্ট, Excel/প্রিন্ট, ক্যামেরা স্ক্যান ----
function renderInventorySummary() {
    var wrap = document.getElementById('inv-summary-row');
    if (!wrap) return;
    var cf = invCompanyFilter();
    var t = stockTotals(filteredMedicines());
    var bx = stockBoxes(filteredMedicines());
    var isAdmin = currentUserRole === 'admin';
    var cfNote = cf !== 'ALL' ? '<br><small class="text-muted">কোম্পানি: ' + cf + '</small>' : '';
    var cards = ''
        + '<div class="col-6 col-lg-3"><div class="kpi-card"><div class="kpi-label">মোট ওষুধ</div><div class="kpi-value num-font">' + t.types + ' টি</div><small class="text-muted">স্টকে আছে' + cfNote + '</small></div></div>'
        + '<div class="col-6 col-lg-3"><div class="kpi-card"><div class="kpi-label">মোট স্টক</div><div class="kpi-value num-font">' + t.qty.toLocaleString() + ' পাতা</div><small class="text-muted">সব ওষুধ মিলিয়ে • ' + bx.boxes.toLocaleString() + ' বক্স আছে' + cfNote + '</small></div></div>'
        + '<div class="col-6 col-lg-3"><div class="kpi-card" style="' + (t.low > 0 ? 'border-color:#fecaca;background:linear-gradient(180deg,#fff 0%,#fef2f2 100%);' : '') + '"><div class="kpi-label' + (t.low > 0 ? ' text-danger fw-bold' : '') + '">⚠️ কম স্টক</div><div class="kpi-value num-font' + (t.low > 0 ? ' text-danger' : '') + '">' + t.low + ' টি</div><small class="text-muted">সতর্ক সীমায় বা নিচে</small></div></div>';
    if (isAdmin) {
        cards += '<div class="col-6 col-lg-3"><div class="kpi-card" style="border-color:#bfdbfe;background:linear-gradient(180deg,#fff 0%,#eff6ff 100%);"><div class="kpi-label text-primary fw-bold">💰 মোট স্টক ভ্যালু</div><div class="kpi-value num-font text-primary">' + t.value.toLocaleString() + ' ৳</div><small class="text-muted">শুধু অ্যাডমিন দেখতে পায়</small></div></div>';
    }
    wrap.innerHTML = cards;
}

function renderFullStockList() {
    var head = document.getElementById('inv-full-list-head');
    var body = document.getElementById('inv-full-list-body');
    if (!head || !body) return;
    var isAdmin = currentUserRole === 'admin';
    var sel = document.getElementById('inv-company-filter');
    if (sel) {
        var cur = sel.value || 'ALL';
        var comps = stockCompanies();
        sel.innerHTML = '<option value="ALL">সব কোম্পানি</option>' + comps.map(function (c) { return '<option value="' + c + '">' + c + '</option>'; }).join('');
        sel.value = comps.indexOf(cur) !== -1 ? cur : 'ALL';
    }
    var q = (document.getElementById('inv-list-search') ? document.getElementById('inv-list-search').value : '').trim().toLowerCase();
    var list = filteredMedicines();
    if (q) list = list.filter(function (m) { return (m.name + ' ' + m.generic + ' ' + m.barcode + ' ' + medCompanyName(m)).toLowerCase().indexOf(q) !== -1; });
    var sorted = sortWithSearchTop(list, q, function (m) { return m.name + ' ' + m.generic + ' ' + m.barcode; });
    head.innerHTML = '<tr><th>#</th><th>ওষুধ</th><th>কোম্পানি</th><th>বারকোড</th><th>পাতা/বক্স</th><th>দাম</th>' + (isAdmin ? '<th class="text-end">স্টক ভ্যালু (৳)</th>' : '') + '<th>স্টক (পাতা)</th><th>মেয়াদ</th><th>অবস্থা</th>' + (isAdmin ? '<th></th>' : '') + '</tr>';
    body.innerHTML = sorted.map(function (m, i) {
        var mm = normalizeMedicine(m);
        var low = isLowStock(mm);
        var exSt = medExpiryStatus(mm);
        var bd = medPriceBreakdown(mm);
        var status = [];
        if (low) status.push('<span class="soft-badge soft-red">⚠️ কম স্টক</span>');
        if (exSt === 'expired') status.push('<span class="soft-badge soft-red">⛔ মেয়াদ শেষ</span>');
        else if (exSt === 'soon') status.push('<span class="soft-badge soft-amber">⏰ মেয়াদ শেষ হচ্ছে</span>');
        if (!status.length) status.push('<span class="soft-badge soft-green">ঠিক আছে</span>');
        return '<tr' + (low ? ' class="table-danger"' : '') + '>'
            + '<td>' + (i + 1) + '</td>'
            + '<td><strong>' + mm.name + '</strong><br><small class="text-muted">' + (mm.generic || '') + '</small></td>'
            + '<td><small>' + medCompanyName(mm) + '</small></td>'
            + '<td><small>' + (mm.barcode || '—') + '</small></td>'
            + '<td>' + (mm.stripsPerBox > 0 ? mm.stripsPerBox + ' পাতা' : '—') + '</td>'
            + '<td><span class="fw-bold">' + mm.price.toFixed(2) + ' ৳</span> <small class="text-muted">/পাতা</small>' + (bd ? '<br><small class="text-muted">' + bd + '</small>' : '') + '</td>'
            + (isAdmin ? '<td class="text-end fw-bold">' + medStockValue(mm).toLocaleString() + ' ৳</td>' : '')
            + '<td>' + (low ? '<span class="soft-badge soft-red">' + mm.stock + '</span>' : '<span class="soft-badge soft-green">' + mm.stock + '</span>') + (mm.stripsPerBox > 0 ? '<br><small class="text-muted">' + medBoxText(mm) + '</small>' : '') + '</td>'
            + '<td><small>' + (mm.expiry || '—') + '</small></td>'
            + '<td>' + status.join(' ') + '</td>'
            + (isAdmin ? '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger py-0" onclick="deleteMedicine(' + mm.id + ')" title="এই ওষুধটি স্টক থেকে মুছে দিন">🗑️</button></td>' : '')
            + '</tr>';
    }).join('') || '<tr><td colspan="' + (isAdmin ? 11 : 9) + '" class="text-center text-muted py-3">কোনো ওষুধ পাওয়া যায়নি</td></tr>';
    var t = stockTotals(list);
    var cnt = document.getElementById('inv-full-list-count');
    if (cnt) cnt.innerText = 'মোট ' + t.types + ' টি ওষুধ • স্টক ' + t.qty.toLocaleString() + ' পাতা • কম স্টক ' + t.low + ' টি';
}

let customOrderItems = JSON.parse(localStorage.getItem('erp_v16_custom_orders') || '[]');
let orderUnitMap = JSON.parse(localStorage.getItem('erp_v16_order_units') || '{}');
let orderDismissedIds = [];

function getCombinedOrderItems() {
    const combined = [];
    const seenKeys = {};

    lowStockMeds().forEach(function (m) {
        if (orderDismissedIds.includes(m.id)) return;
        const mm = normalizeMedicine(m);
        const sug = suggestedOrderQty(mm);
        const curQty = (window.__orderQty && window.__orderQty[mm.id] != null) ? window.__orderQty[mm.id] : sug;
        const unit = orderUnitMap['m_' + mm.id] || (mm.stripsPerBox > 0 ? 'বক্স' : 'পাতা');
        seenKeys[mm.name.toLowerCase()] = true;
        combined.push({
            key: 'm_' + mm.id,
            medId: mm.id,
            isCustom: false,
            name: mm.name,
            generic: mm.generic || '',
            company: medCompanyName(mm),
            barcode: mm.barcode || '—',
            stock: mm.stock,
            qty: curQty,
            unit: unit
        });
    });

    customOrderItems.forEach(function (ci) {
        const med = medicines.find(m => m.name.toLowerCase() === (ci.name || '').toLowerCase());
        combined.push({
            key: 'c_' + ci.id,
            customId: ci.id,
            isCustom: true,
            name: ci.name,
            generic: med ? (med.generic || '') : '',
            company: ci.company || (med ? medCompanyName(med) : '—'),
            barcode: med ? (med.barcode || '—') : '—',
            stock: med ? normalizeMedicine(med).stock : '—',
            qty: Number(ci.qty) || 1,
            unit: ci.unit || 'বক্স'
        });
    });
    return combined;
}

function addManualOrderItem() {
    const nameEl = document.getElementById('order-add-med-name');
    const compEl = document.getElementById('order-add-company');
    const qtyEl = document.getElementById('order-add-qty');
    const unitEl = document.getElementById('order-add-unit');
    const name = (nameEl?.value || '').trim();
    if (!name) return;
    const qty = Math.max(1, Number(qtyEl?.value) || 1);
    const unit = unitEl?.value || 'বক্স';
    const med = medicines.find(m => m.name.toLowerCase() === name.toLowerCase() || m.barcode === name);
    const finalName = med ? med.name : name;
    const company = (compEl?.value || '').trim() || (med ? medCompanyName(med) : '');

    const existing = customOrderItems.find(x => x.name.toLowerCase() === finalName.toLowerCase() && x.unit === unit);
    if (existing) {
        existing.qty = Number(existing.qty || 0) + qty;
    } else {
        customOrderItems.push({ id: Date.now(), name: finalName, company, qty, unit });
    }
    localStorage.setItem('erp_v16_custom_orders', JSON.stringify(customOrderItems));
    if (nameEl) nameEl.value = '';
    if (compEl) compEl.value = '';
    renderOrderList();
}

function updateOrderItemQty(key, val) {
    const qty = Math.max(1, Number(val) || 1);
    if (key.startsWith('c_')) {
        const cid = Number(key.slice(2));
        const it = customOrderItems.find(x => x.id === cid);
        if (it) { it.qty = qty; localStorage.setItem('erp_v16_custom_orders', JSON.stringify(customOrderItems)); }
    } else {
        const mid = Number(key.slice(2));
        window.__orderQty = window.__orderQty || {};
        window.__orderQty[mid] = qty;
    }
}

function updateOrderItemUnit(key, unit) {
    if (key.startsWith('c_')) {
        const cid = Number(key.slice(2));
        const it = customOrderItems.find(x => x.id === cid);
        if (it) { it.unit = unit; localStorage.setItem('erp_v16_custom_orders', JSON.stringify(customOrderItems)); }
    } else {
        orderUnitMap[key] = unit;
        localStorage.setItem('erp_v16_order_units', JSON.stringify(orderUnitMap));
    }
}

function removeOrderItem(key) {
    if (key.startsWith('c_')) {
        const cid = Number(key.slice(2));
        customOrderItems = customOrderItems.filter(x => x.id !== cid);
        localStorage.setItem('erp_v16_custom_orders', JSON.stringify(customOrderItems));
    } else {
        const mid = Number(key.slice(2));
        if (!orderDismissedIds.includes(mid)) orderDismissedIds.push(mid);
    }
    renderOrderList();
}

function renderOrderList() {
    var body = document.getElementById('inv-order-body');
    if (!body) return;
    var list = getCombinedOrderItems();
    body.innerHTML = list.map(function (it, i) {
        return '<tr>'
            + '<td>' + (i + 1) + '</td>'
            + '<td><strong>' + it.name + '</strong>' + (it.generic ? '<br><small class="text-muted">' + it.generic + '</small>' : '') + (it.isCustom ? ' <span class="soft-badge soft-blue">ম্যানুয়াল</span>' : ' <span class="soft-badge soft-red">কম স্টক</span>') + '</td>'
            + '<td><small>' + (it.company || '—') + '</small></td>'
            + '<td><small>' + (it.barcode || '—') + '</small></td>'
            + '<td>' + (it.stock === '—' ? '<span class="text-muted">—</span>' : '<span class="soft-badge soft-slate">' + it.stock + ' পাতা</span>') + '</td>'
            + '<td><input type="number" class="form-control form-control-sm fw-bold text-center" style="width:85px;" value="' + it.qty + '" min="1" onchange="updateOrderItemQty(\'' + it.key + '\', this.value)"></td>'
            + '<td><select class="form-select form-select-sm fw-semibold" style="width:105px;" onchange="updateOrderItemUnit(\'' + it.key + '\', this.value)">'
            + '<option value="বক্স"' + (it.unit === 'বক্স' ? ' selected' : '') + '>📦 বক্স</option>'
            + '<option value="পাতা"' + (it.unit === 'পাতা' ? ' selected' : '') + '>💊 পাতা</option>'
            + '</select></td>'
            + '<td class="text-end no-print-zone"><button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="removeOrderItem(\'' + it.key + '\')" title="অর্ডার তালিকা থেকে সরান">✕</button></td>'
            + '</tr>';
    }).join('') || '<tr><td colspan="8" class="text-center text-muted py-3">অর্ডার লিস্ট খালি — উপরের ফর্ম থেকে যেকোনো ওষুধ বক্স বা পাতা হিসেবে যোগ করুন</td></tr>';
    var cnt = document.getElementById('inv-order-count');
    if (cnt) {
        var cf = invCompanyFilter();
        cnt.innerText = list.length ? 'মোট ' + list.length + ' টি ওষুধ অর্ডার লিস্টে আছে' + (cf !== 'ALL' ? ' — কোম্পানি: ' + cf : '') : 'অর্ডার তালিকায় কোনো ওষুধ নেই।';
    }
}

function renderDashStockValue() {
    var card = document.getElementById('dash-stock-value-card');
    if (!card) return;
    if (currentUserRole !== 'admin') { card.style.display = 'none'; return; }
    card.style.display = '';
    var t = stockTotals(medicines);
    document.getElementById('dash-stock-value').innerText = t.value.toLocaleString();
    document.getElementById('dash-stock-qty').innerText = t.qty.toLocaleString();
    document.getElementById('dash-stock-types').innerText = t.types;
}

function csvCell(v) {
    var str = String(v == null ? '' : v);
    return /[",\n]/.test(str) ? '"' + str.replace(/"/g, '""') + '"' : str;
}
function downloadCsvFile(filename, headers, rows) {
    var lines = [headers.map(csvCell).join(',')].concat(rows.map(function (r) { return r.map(csvCell).join(','); }));
    var blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
}
function todayStamp() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}
function stockListRows() {
    var q = (document.getElementById('inv-list-search') ? document.getElementById('inv-list-search').value : '').trim().toLowerCase();
    var list = filteredMedicines();
    if (q) list = list.filter(function (m) { return (m.name + ' ' + m.generic + ' ' + m.barcode + ' ' + medCompanyName(m)).toLowerCase().indexOf(q) !== -1; });
    return list;
}
function exportStockCsv() {
    var isAdmin = currentUserRole === 'admin';
    var headers = ['ক্রমিক', 'ওষুধের নাম', 'জেনেরিক', 'কোম্পানি', 'বারকোড', 'এক বক্সে পাতা', 'প্রতি পিস (৳)', 'প্রতি পাতা (৳)', 'বক্স মোট (৳)', 'স্টক (পাতা)'];
    if (isAdmin) headers.push('স্টক ভ্যালু (৳)');
    headers.push('মেয়াদ', 'অবস্থা');
    var rows = stockListRows().map(function (m, i) {
        var mm = normalizeMedicine(m);
        var exSt = medExpiryStatus(mm);
        var st = isLowStock(mm) ? 'কম স্টক' : (exSt === 'expired' ? 'মেয়াদ শেষ' : (exSt === 'soon' ? 'মেয়াদ শেষ হচ্ছে' : 'ঠিক আছে'));
        var r = [i + 1, mm.name, mm.generic || '', medCompanyName(mm), mm.barcode || '', mm.stripsPerBox || '', mm.pricePerPiece || '', mm.price, mm.boxTotal || '', mm.stock];
        if (isAdmin) r.push(medStockValue(mm));
        r.push(mm.expiry || '', st);
        return r;
    });
    var cf = invCompanyFilter();
    var fname = cf !== 'ALL' ? 'stock-list-' + cf.replace(/[^A-Za-z0-9]+/g, '-') + '-' + todayStamp() + '.csv' : 'stock-list-' + todayStamp() + '.csv';
    downloadCsvFile(fname, headers, rows);
}
function exportOrderExcel() {
    var headers = ['ক্রমিক', 'ওষুধের নাম', 'কোম্পানি', 'বারকোড', 'বর্তমান স্টক (পাতা)', 'অর্ডার পরিমাণ', 'ইউনিট (বক্স/পাতা)'];
    var list = getCombinedOrderItems();
    var rows = list.map(function (it, i) {
        return [i + 1, it.name, it.company || '', it.barcode || '', it.stock === '—' ? '' : it.stock, it.qty, it.unit];
    });
    var cf = invCompanyFilter();
    var base = cf !== 'ALL' ? 'medicine-order-' + cf.replace(/[^A-Za-z0-9]+/g, '-') + '-' + todayStamp() : 'medicine-order-' + todayStamp();
    if (window.XLSX && window.XLSX.utils) {
        var ws = window.XLSX.utils.aoa_to_sheet([headers].concat(rows));
        var wb = window.XLSX.utils.book_new();
        window.XLSX.utils.book_append_sheet(wb, ws, 'MedicineOrder');
        window.XLSX.writeFile(wb, base + '.xlsx');
        return;
    }
    downloadCsvFile(base + '.csv', headers, rows);
}
function exportOrderCsv() { exportOrderExcel(); }
function stockPrintTableHtml(isOrder) {
    var isAdmin = currentUserRole === 'admin';
    var cf = invCompanyFilter();
    var dateStr = new Date().toLocaleDateString('bn-BD', { day: 'numeric', month: 'long', year: 'numeric' });
    var head = '<div style="display:flex;justify-content:space-between;border-bottom:2px solid #0f172a;padding-bottom:8px;margin-bottom:12px;">'
        + '<div><div style="font-weight:800;font-size:17px;">' + clinicBrand.name + '</div><div style="font-size:12px;color:#475569;">' + clinicBrand.address + ' | ' + clinicBrand.phone + '</div></div>'
        + '<div style="text-align:right;font-size:12px;">তারিখ: ' + dateStr + (cf !== 'ALL' ? '<br>কোম্পানি: ' + cf : '') + '</div></div>';
    if (isOrder) {
        var list = getCombinedOrderItems();
        var rows = list.map(function (it, i) {
            return '<tr><td>' + (i + 1) + '</td><td><strong>' + it.name + '</strong></td><td>' + (it.company || '—') + '</td><td>' + (it.barcode || '—') + '</td><td>' + (it.stock === '—' ? '—' : it.stock + ' পাতা') + '</td><td><strong>' + it.qty + ' ' + it.unit + '</strong></td></tr>';
        }).join('') || '<tr><td colspan="6" style="text-align:center;padding:12px;">অর্ডার লিস্ট খালি</td></tr>';
        return head + '<h5 style="font-weight:800;margin-bottom:10px;">📦 ওষুধ অর্ডার লিস্ট (বক্স / পাতা)</h5>'
            + '<table class="table table-bordered table-sm" style="font-size:13px;"><thead><tr><th>#</th><th>ওষুধ</th><th>কোম্পানি</th><th>বারকোড</th><th>বর্তমান স্টক</th><th>অর্ডার পরিমাণ</th></tr></thead><tbody>' + rows + '</tbody></table>'
            + '<div style="margin-top:18px;font-size:12.5px;">অর্ডার দিয়েছেন: _____________ &nbsp;&nbsp; স্বাক্ষর: _____________</div>';
    }
    var list2 = stockListRows();
    var rows2 = list2.map(function (m, i) {
        var mm = normalizeMedicine(m);
        var exSt = medExpiryStatus(mm);
        var st = isLowStock(mm) ? 'কম স্টক' : (exSt === 'expired' ? 'মেয়াদ শেষ' : (exSt === 'soon' ? 'মেয়াদ শেষ হচ্ছে' : 'ঠিক আছে'));
        return '<tr><td>' + (i + 1) + '</td><td><strong>' + mm.name + '</strong><br><small>' + (mm.generic || '') + '</small></td><td>' + medCompanyName(mm) + '</td><td>' + (mm.barcode || '—') + '</td><td>' + (mm.stripsPerBox > 0 ? mm.stripsPerBox : '—') + '</td><td>' + mm.price.toFixed(2) + ' ৳</td>' + (isAdmin ? '<td><strong>' + medStockValue(mm).toLocaleString() + ' ৳</strong></td>' : '') + '<td>' + mm.stock + '</td><td>' + (mm.expiry || '—') + '</td><td>' + st + '</td></tr>';
    }).join('') || '<tr><td colspan="10" style="text-align:center;padding:12px;">কোনো ওষুধ পাওয়া যায়নি</td></tr>';
    var t = stockTotals(list2);
    var foot = '<div style="margin-top:10px;font-size:13.5px;"><strong>মোট ওষুধ:</strong> ' + t.types + ' টি &nbsp;•&nbsp; <strong>মোট স্টক:</strong> ' + t.qty.toLocaleString() + ' পাতা &nbsp;•&nbsp; <strong>কম স্টক:</strong> ' + t.low + ' টি' + (isAdmin ? ' &nbsp;•&nbsp; <strong>মোট স্টক ভ্যালু:</strong> ' + t.value.toLocaleString() + ' ৳' : '') + '</div>';
    return head + '<h5 style="font-weight:800;margin-bottom:10px;">📋 সব ওষুধের তালিকা</h5>'
        + '<table class="table table-bordered table-sm" style="font-size:13px;"><thead><tr><th>#</th><th>ওষুধ</th><th>কোম্পানি</th><th>বারকোড</th><th>পাতা/বক্স</th><th>দাম /পাতা</th>' + (isAdmin ? '<th>স্টক ভ্যালু (৳)</th>' : '') + '<th>স্টক</th><th>মেয়াদ</th><th>অবস্থা</th></tr></thead><tbody>' + rows2 + '</tbody></table>' + foot;
}
function printStockList() {
    document.getElementById('stock-print-content').innerHTML = stockPrintTableHtml(false);
    document.body.classList.add('printing-stock-list');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-stock-list'); }, 600);
}
function printOrderList() {
    document.getElementById('order-print-content').innerHTML = stockPrintTableHtml(true);
    document.body.classList.add('printing-order-list');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-order-list'); }, 600);
}

// ---- ক্যামেরা বারকোড স্ক্যান (v5.3, html5-qrcode — Skill Matrix-এর মতো) ----
var __barcodeScanner = null, __barcodeScannerRunning = false, __barcodeScanTarget = null;
function openBarcodeScanner(targetId) {
    if (__barcodeScannerRunning) return;
    __barcodeScanTarget = targetId;
    var modal = document.getElementById('barcode-scan-modal');
    var msg = document.getElementById('barcode-scan-msg');
    if (modal) modal.style.display = 'flex';
    if (msg) msg.innerText = 'ক্যামেরা চালু হচ্ছে… বারকোডটি ক্যামেরার সামনে ধরুন।';
    if (!window.Html5Qrcode) {
        if (msg) msg.innerText = 'স্ক্যানার লাইব্রেরি লোড হয়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন। হাতে বারকোড লিখেও সেভ করা যাবে।';
        return;
    }
    try { __barcodeScanner = new Html5Qrcode('barcode-reader'); } catch (e) {
        if (msg) msg.innerText = 'স্ক্যানার খুলতে পারিনি — আবার চেষ্টা করুন।';
        return;
    }
    var config = { fps: 10, qrbox: { width: 250, height: 120 }, formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE, Html5QrcodeSupportedFormats.CODE_128, Html5QrcodeSupportedFormats.CODE_39, Html5QrcodeSupportedFormats.EAN_13, Html5QrcodeSupportedFormats.EAN_8, Html5QrcodeSupportedFormats.UPC_A, Html5QrcodeSupportedFormats.UPC_E] };
    __barcodeScanner.start({ facingMode: 'environment' }, config, function (decodedText) {
        var code = (decodedText || '').trim();
        if (!code) return;
        var target = __barcodeScanTarget;
        closeBarcodeScanner();
        var input = document.getElementById(target);
        if (input) input.value = code;
        if (target === 'stock-scan-input') lookupStockBarcode(code);
        else if (target === 'pos-barcode-input') scanPosBarcode(code);
        else if (target === 'm-barcode') {
            var al = document.getElementById('inv-alert');
            if (al) al.innerHTML = '<div class="alert alert-success py-2 small">✓ বারকোড স্ক্যান হয়েছে: <strong>' + code + '</strong></div>';
        }
    }, function () {}).then(function () { __barcodeScannerRunning = true; }).catch(function () {
        if (msg) msg.innerText = 'ক্যামেরা খুলতে পারিনি — ব্রাউজারে ক্যামেরার অনুমতি দিন। (ক্যামেরা শুধু HTTPS লিংকেই চলবে।) হাতে বারকোড লিখেও সেভ করা যাবে।';
    });
}
function closeBarcodeScanner() {
    var modal = document.getElementById('barcode-scan-modal');
    if (modal) modal.style.display = 'none';
    if (__barcodeScanner && __barcodeScannerRunning) {
        __barcodeScanner.stop().catch(function () {});
        __barcodeScannerRunning = false;
    }
    try { if (__barcodeScanner) __barcodeScanner.clear(); } catch (e) {}
}


function renderPosStockSummary() {
    var el = document.getElementById('pos-stock-summary');
    if (!el) return;
    var b = stockBoxes(medicines);
    var isAdmin = currentUserRole === 'admin';
    var txt = 'মোট ' + b.qty.toLocaleString() + ' পাতা • ' + b.boxes.toLocaleString() + ' বক্স আছে' + (b.remStrips > 0 ? ' + ' + b.remStrips + ' পাতা' : '');
    if (b.unknown > 0) txt += ' <span class="text-muted">(বক্স হিসাব শুধু পাতা/বক্স জানা ওষুধের)</span>';
    if (isAdmin) { var t = stockTotals(medicines); txt += ' • <strong class="text-primary">ভ্যালু ' + t.value.toLocaleString() + ' ৳</strong>'; }
    el.innerHTML = txt;
}

function addSearchedMedToCart() {
    const typedName = document.getElementById('pos-search-med').value.trim();
    const unit = document.getElementById('pos-sell-unit')?.value || 'strip';
    const unitPrice = Number(document.getElementById('pos-unit-price').value) || 1;
    const qty = Number(document.getElementById('pos-qty').value) || 1;

    if (!typedName) return;

    let med = medicines.find(m => m.name.toLowerCase() === typedName.toLowerCase() || m.barcode === typedName);
    if (!med) {
        med = {
            id: Date.now(),
            barcode: '894' + Math.floor(10000 + Math.random() * 90000),
            name: typedName,
            generic: 'Medicine',
            company: 'Pharma',
            price: unit === 'pcs' ? +(unitPrice * 10).toFixed(2) : unitPrice,
            pricePerPiece: unit === 'pcs' ? unitPrice : 0,
            stock: 500,
            expiry: '2028-12-31'
        };
        medicines.push(normalizeMedicine(med));
    }

    const pps = getMedPcsPerStrip(med);
    const existing = posCart.find(c => c.name.toLowerCase() === med.name.toLowerCase() && (c.unit || 'strip') === unit);
    if (existing) {
        existing.qty += qty;
        existing.price = unitPrice;
    } else {
        posCart.push({ id: med.id, barcode: med.barcode, name: med.name, price: unitPrice, qty, unit, pcsPerStrip: pps });
    }

    document.getElementById('pos-search-med').value = '';
    updatePosLiveStockBadge(null);
    saveState();
}

function scanPosBarcode(code) {
    const clean = code.trim();
    if (!clean) return;
    const med = medicines.find(m => m.barcode === clean || m.name.toLowerCase().includes(clean.toLowerCase()));
    if (!med) {
        document.getElementById('pos-search-med').value = clean;
    } else {
        const unit = document.getElementById('pos-sell-unit')?.value || 'strip';
        const pps = getMedPcsPerStrip(med);
        const price = unit === 'pcs' ? getMedPiecePrice(med) : med.price;
        const existing = posCart.find(c => c.id === med.id && (c.unit || 'strip') === unit);
        if (existing) existing.qty += 1;
        else posCart.push({ id: med.id, barcode: med.barcode, name: med.name, price, qty: unit === 'pcs' ? 5 : 1, unit, pcsPerStrip: pps });
        updatePosLiveStockBadge(med);
        renderPosCart();
    }
    document.getElementById('pos-barcode-input').value = '';
}

function simulatePosScan(code) { scanPosBarcode(code); }

function quickAddMedById(medId) {
    const med = medicines.find(m => m.id === medId);
    if (!med) return;
    const unit = document.getElementById('pos-sell-unit')?.value || 'strip';
    const pps = getMedPcsPerStrip(med);
    const price = unit === 'pcs' ? getMedPiecePrice(med) : med.price;
    const existing = posCart.find(c => c.id === med.id && (c.unit || 'strip') === unit);
    if (existing) existing.qty += (unit === 'pcs' ? 5 : 1);
    else posCart.push({ id: med.id, barcode: med.barcode, name: med.name, price, qty: unit === 'pcs' ? 5 : 1, unit, pcsPerStrip: pps });
    updatePosLiveStockBadge(med);
    renderPosCart();
}

function updateCartUnit(idx, newUnit) {
    const item = posCart[idx];
    if (!item) return;
    item.unit = newUnit;
    const med = medicines.find(m => m.id === item.id || m.name.toLowerCase() === item.name.toLowerCase());
    if (med) {
        item.pcsPerStrip = getMedPcsPerStrip(med);
        item.price = newUnit === 'pcs' ? getMedPiecePrice(med) : (Number(med.price) || item.price);
    }
    renderPosCart();
}

function updateCartQty(idx, newQty) {
    const val = Number(newQty);
    if (val <= 0) posCart.splice(idx, 1);
    else posCart[idx].qty = val;
    renderPosCart();
}

function updateCartPrice(idx, newPrice) {
    // v5.3.17: কার্টের দাম ০-এর কম হতে পারে না (H5)।
    const p = Number(newPrice);
    if (!isFinite(p) || p < 0) { renderPosCart(); return; }
    posCart[idx].price = p;
    renderPosCart();
}

function removeCartItem(idx) {
    posCart.splice(idx, 1);
    renderPosCart();
}

function clearPosCart() {
    posCart = [];
    renderPosCart();
}

function renderPosCart() {
    let subtotal = 0;
    document.getElementById('pos-cart-body').innerHTML = posCart.map((c, idx) => {
        const sub = +(c.price * c.qty).toFixed(2);
        subtotal += sub;
        const unit = c.unit || 'strip';
        const med = medicines.find(m => m.id === c.id || m.name.toLowerCase() === c.name.toLowerCase());
        const pps = med ? getMedPcsPerStrip(med) : (c.pcsPerStrip || 10);
        const stockStrips = med ? Number(med.stock) : null;
        const stockPcs = stockStrips !== null ? Math.round(stockStrips * pps) : null;
        const stockBadge = stockStrips !== null
            ? `<div style="font-size:11px;" class="${stockStrips <= 0 ? 'text-danger fw-bold' : (isLowStock(med) ? 'text-warning fw-semibold' : 'text-muted')}">স্টক: ${stockStrips.toFixed(stockStrips % 1 ? 1 : 0)} পাতা (${stockPcs} পিস)</div>`
            : '';
        return `
            <tr>
                <td>${idx + 1}</td>
                <td><strong>${c.name}</strong>${stockBadge}</td>
                <td>
                    <div class="input-group input-group-sm">
                        <input type="number" class="form-control form-control-sm fw-bold text-center px-1" value="${c.qty}" min="1" onchange="updateCartQty(${idx}, this.value)">
                        <select class="form-select form-select-sm px-1" style="max-width:62px;" onchange="updateCartUnit(${idx}, this.value)">
                            <option value="strip" ${unit === 'strip' ? 'selected' : ''}>পাতা</option>
                            <option value="pcs" ${unit === 'pcs' ? 'selected' : ''}>পিস</option>
                        </select>
                    </div>
                </td>
                <td><input type="number" step="0.01" class="form-control form-control-sm text-center" value="${c.price}" onchange="updateCartPrice(${idx}, this.value)"></td>
                <td class="fw-bold">${sub} ৳</td>
                <td class="text-end"><button class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="removeCartItem(${idx})">×</button></td>
            </tr>
        `;
    }).join('') || `<tr><td colspan="6" class="text-center text-muted py-3">তালিকা খালি</td></tr>`;

    // v5.3.17: ছাড় সাবটোটাল ও সর্বোচ্চ সীমার বেশি হতে পারে না।
    const discRaw = Math.max(0, Number(document.getElementById('pos-discount')?.value) || 0);
    const disc = Math.min(discRaw, subtotal, (typeof erpDiscountCapAmount === 'function') ? erpDiscountCapAmount(subtotal) : subtotal);
    const netTotal = Math.max(0, subtotal - disc);
    document.getElementById('pos-item-count').innerText = posCart.length;
    document.getElementById('pos-cart-total').innerText = netTotal.toFixed(2);
}

function checkoutPosCart() {
    if (posCart.length === 0) return;
    let subtotal = 0;
    const summaryItems = [];
    const detailedItems = [];
    posCart.forEach(item => {
        const unit = item.unit || 'strip';
        const med = medicines.find(m => m.id === item.id);
        const pps = med ? getMedPcsPerStrip(med) : (item.pcsPerStrip || 10);
        const price = Math.max(0, Number(item.price) || 0);
        const sub = +(price * item.qty).toFixed(2);
        subtotal += sub;
        const unitLabel = unit === 'pcs' ? 'পিস' : 'পাতা';
        summaryItems.push(`${item.name} x${item.qty} ${unitLabel}`);
        detailedItems.push({ name: item.name, qty: item.qty, unit: unitLabel, price: price, sub });
    });
    // v5.3.17: ছাড় সর্বোচ্চ সীমার বেশি হলে বিক্রি হবে না (স্টক কাটার আগেই যাচাই)।
    const discRaw = Number(document.getElementById('pos-discount')?.value) || 0;
    if (!erpDiscountWithinMax(subtotal, discRaw, 'tk')) {
        document.getElementById('pos-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ ${erpDiscountOverMsg()} — ছাড় কমিয়ে আবার চেষ্টা করুন।</div>`;
        return;
    }
    const disc = Math.max(0, discRaw);
    const netTotal = +Math.max(0, subtotal - disc).toFixed(2);
    // স্টক কাটা (ছাড় যাচাইয়ের পর)।
    posCart.forEach(item => {
        const unit = item.unit || 'strip';
        const med = medicines.find(m => m.id === item.id);
        const pps = med ? getMedPcsPerStrip(med) : (item.pcsPerStrip || 10);
        if (med) {
            const deductStrips = unit === 'pcs' ? +(item.qty / pps).toFixed(2) : item.qty;
            med.stock = +Math.max(0, med.stock - deductStrips).toFixed(2);
        }
    });
    const bill_no = 'PHARM-' + Math.floor(200 + Math.random() * 799);
    const posDate = (document.getElementById('pos-date') || {}).value || erpTodayStr();
    const nowTime = posDate + ' ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    let customerName = document.getElementById('pos-customer').value || 'Walk-in Customer';
    let purePatientName = customerName;
    let payMethod = document.getElementById('pos-method').value;
    let targetBedId = null;
    let isDueSale = false;

    if (currentPosSaleMode === 'admitted') {
        const selBedId = Number(document.getElementById('pos-admitted-bed-select')?.value);
        const admittedBed = beds.find(b => b.id === selBedId && b.status === 'Booked');
        if (!admittedBed) {
            document.getElementById('pos-alert').innerHTML = `<div class="alert alert-danger py-2 small">ভর্তি রোগী নির্বাচন করুন।</div>`;
            return;
        }
        targetBedId = admittedBed.id;
        purePatientName = admittedBed.patient;
        customerName = `${admittedBed.patient} [${admittedBed.name}]`;
        const payType = document.getElementById('pos-admitted-pay-type')?.value || 'DUE';

        if (payType === 'DUE') {
            isDueSale = true;
            payMethod = 'Cabin Due';
            admittedBed.medicineDue = +((admittedBed.medicineDue || 0) + netTotal).toFixed(2);
            if (!admittedBed.medicineItems) admittedBed.medicineItems = [];
            admittedBed.medicineItems.push(`${bill_no}: ${netTotal}৳`);
        } else {
            isDueSale = false;
            payMethod = payMethod.includes('Cabin Due') ? 'Cash' : payMethod;
        }
    }

    pharmacySales.push({
        bill_no,
        date: posDate,
        dateTime: nowTime,
        customer: customerName,
        patientName: purePatientName,
        method: payMethod,
        amount: netTotal,
        subtotal,
        discount: disc,
        bedId: targetBedId,
        isDue: isDueSale,
        items: detailedItems
    });
    currentViewedPharmBillNo = bill_no;
    posCart = [];
    if (document.getElementById('pos-discount')) document.getElementById('pos-discount').value = 0;
    saveState();
    renderPosCart();

    document.getElementById('pos-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ মেমো <strong>${bill_no}</strong> তৈরি হয়েছে (${netTotal} ৳)।</div>`;
}

function viewPharmMemoOnSheet(billNo) {
    currentViewedPharmBillNo = billNo;
    renderPharmA4Sheet();
}

function renderPharmA4Sheet() {
    const s = pharmacySales.find(x => x.bill_no === currentViewedPharmBillNo) || pharmacySales[pharmacySales.length - 1];
    if (!s) return;
    document.getElementById('pharm-sheet-memo-no').innerText = `${s.bill_no} | ${erpShowDate(s.dateTime || s.date)}`;
    document.getElementById('pharm-sheet-customer').innerText = s.patientName || s.customer;
    const mEl = document.getElementById('pharm-sheet-method');
    mEl.innerText = s.isDue ? 'কেবিন বকেয়া' : s.method;
    mEl.className = s.isDue ? 'fw-bold text-danger' : 'fw-bold text-success';
    const bEl = document.getElementById('pharm-sheet-badge');
    bEl.innerText = s.isDue ? 'DUE' : 'PAID';
    bEl.className = s.isDue ? 'badge bg-danger' : 'badge bg-success';
    document.getElementById('pharm-sheet-total').innerText = s.amount;
    const pharmSub = (s.subtotal !== undefined && s.subtotal !== null) ? Number(s.subtotal) : ((s.items || []).reduce(function (a, it) { return a + (Number(it.sub) || 0); }, 0) || Number(s.amount) || 0);
    const pharmDisc = (s.discount !== undefined && s.discount !== null) ? Number(s.discount) : Math.max(0, pharmSub - (Number(s.amount) || 0));
    const pharmSubRow = document.getElementById('pharm-sheet-subtotal-row');
    const pharmDiscRow = document.getElementById('pharm-sheet-discount-row');
    if (pharmSubRow) pharmSubRow.style.display = pharmDisc > 0 ? '' : 'none';
    if (pharmDiscRow) pharmDiscRow.style.display = pharmDisc > 0 ? '' : 'none';
    if (document.getElementById('pharm-sheet-subtotal')) document.getElementById('pharm-sheet-subtotal').innerText = pharmSub;
    if (document.getElementById('pharm-sheet-discount')) document.getElementById('pharm-sheet-discount').innerText = pharmDisc;

    const rows = (s.items && s.items.length > 0)
        ? s.items.map((it, idx) => `
            <tr>
                <td>${idx + 1}</td>
                <td><strong>${it.name}</strong> <small class="text-muted">(${it.qty}${it.unit ? ' ' + it.unit : ''} × ${it.price}৳)</small></td>
                <td class="text-end fw-bold">${it.sub} ৳</td>
            </tr>
        `).join('')
        : `<tr><td>1</td><td><strong>${s.customer}</strong></td><td class="text-end fw-bold">${s.amount} ৳</td></tr>`;
    document.getElementById('pharm-sheet-items-body').innerHTML = rows;
}

function addNewRoomEntry(e) {
    e.preventDefault();
    const floor = document.getElementById('nr-floor').value;
    const name = document.getElementById('nr-name').value.trim();
    const type = document.getElementById('nr-type').value;
    const rate = Number(document.getElementById('nr-rate').value);

    beds.push({
        id: Date.now(),
        floor, name, type, rate,
        status: 'Free', patient: 'Available', doctor: '', admitDate: '', advancePaid: 0, medicineDue: 0, medicineItems: [], labDue: 0, labItems: []
    });
    saveState();
    document.getElementById('room-entry-alert').innerHTML = `<div class="alert alert-success py-1 small">✓ ${name} যুক্ত হয়েছে।</div>`;
    e.target.reset();
}

function lookupStockBarcode(code) {
    const clean = code.trim();
    if (!clean) return;
    const med = medicines.find(m => m.barcode === clean);
    if (med) {
        document.getElementById('scan-stock-alert').innerHTML = `<div class="alert alert-info py-1 small">পাওয়া গেছে: <strong>${med.name}</strong> (স্টক: ${med.stock})</div>`;
    } else {
        document.getElementById('m-barcode').value = clean;
        document.getElementById('scan-stock-alert').innerHTML = `<div class="alert alert-warning py-1 small">নতুন বারকোড ${clean} নিচের ফর্মে বসানো হয়েছে।</div>`;
    }
}

function quickBarcodeStockAdd() {
    const code = document.getElementById('stock-scan-input').value.trim();
    const qty = Number(document.getElementById('stock-scan-qty').value) || 0;
    const unitEl = document.getElementById('stock-scan-unit');
    const unit = unitEl ? unitEl.value : 'strip';
    const med = medicines.find(m => m.barcode === code);
    if (!med) {
        document.getElementById('m-barcode').value = code;
        return;
    }
    let addQty = qty;
    if (unit === 'box') {
        // v5.3.6: বক্সে যোগ — এক বক্সে কয় পাতা জানা না থাকলে কিছু যোগ হবে না।
        const spb = Number(med.stripsPerBox) || 0;
        if (spb <= 0) {
            document.getElementById('scan-stock-alert').innerHTML = `<div class="alert alert-danger py-1 small">⚠ ${med.name}: এই ওষুধের এক বক্সে কয় পাতা জানা নেই — আগে ওষুধের তথ্যে সেট করুন।</div>`;
            return;
        }
        addQty = qty * spb;
    }
    med.stock = Number(med.stock || 0) + addQty;
    saveState();
    const msgText = (unit === 'box') ? `+${qty} বক্স (= ${addQty} পাতা)` : `+${addQty} পাতা`;
    document.getElementById('scan-stock-alert').innerHTML = `<div class="alert alert-success py-1 small">✓ ${med.name}: ${msgText} যোগ হয়েছে (মোট: ${med.stock})।</div>`;
    document.getElementById('stock-scan-input').value = '';
}

function simulateStockScan(code) {
    document.getElementById('stock-scan-input').value = code;
    quickBarcodeStockAdd();
}

function addNewDoctor(e) {
    e.preventDefault();
    // v5.3.17: নতুন ডাক্তার শুধু অ্যাডমিন যোগ করতে পারে; পাসওয়ার্ড থাকে না —
    // অ্যাডমিন Password & Roles থেকে সেট করবে (M3)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const name = document.getElementById('nd-name').value;
    const spec = document.getElementById('nd-spec').value;
    const room = document.getElementById('nd-room').value;
    const fee = Number(document.getElementById('nd-fee').value);
    const docShare = Number(document.getElementById('nd-share').value);

    doctors.push({ id: Date.now(), name, spec, room, fee, docShare, password: null, dateCounts: { [erpTodayStr()]: 0 } });
    saveState();
    document.getElementById('newdoc-alert').innerHTML = `<div class="alert alert-success py-1 small">✓ ${name} যুক্ত হয়েছেন।</div>`;
    e.target.reset();
}

function setOpdBookingMode(mode) {
    document.getElementById('p-booking-mode').value = mode;
    const btnWalk = document.getElementById('btn-opd-walkin');
    const btnPhone = document.getElementById('btn-opd-phone');
    const methodSel = document.getElementById('p-method');
    const submitBtn = document.getElementById('btn-opd-submit');

    if (mode === 'Phone') {
        btnWalk.className = 'btn btn-outline-secondary w-100 py-2';
        btnPhone.className = 'btn btn-primary w-100 py-2';
        methodSel.value = 'Phone Booking (Pay at Counter)';
        submitBtn.innerText = '📞 ফোন সিরিয়াল নিশ্চিত করুন';
    } else {
        btnWalk.className = 'btn btn-primary w-100 py-2';
        btnPhone.className = 'btn btn-outline-secondary w-100 py-2';
        methodSel.value = 'Cash';
        submitBtn.innerText = '✓ সিরিয়াল টোকেন ও মেমো তৈরি করুন';
    }
}

function confirmPhoneSerialArrival(uid) {
    const p = patients.find(x => x.uid === uid);
    if (!p) return;
    const doc = doctors.find(d => d.name === p.doctor);
    const fee = p.visitFeeDue || (doc ? doc.fee : 700);
    p.status = 'OPD';
    p.room = 'OPD ভিজিট';
    p.method = 'Cash';
    p.paid = fee;
    p.visitFeeDue = 0;
    saveState();
    document.getElementById('patient-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ <strong>${p.name}</strong> উপস্থিত — ভিজিট ফি ${fee} ৳ গৃহীত।</div>`;
}

function addSerialRxMedicine() {
    const type = document.getElementById('rx-add-type').value;
    const name = document.getElementById('rx-add-name').value.trim();
    const dose = document.getElementById('rx-add-dose').value;
    const meal = document.getElementById('rx-add-meal').value;
    const days = document.getElementById('rx-add-days').value.trim() || '7 Days';
    if (!name) return;
    rxSerialMedicines.push({ type, name, dose, meal, days });
    document.getElementById('rx-add-name').value = '';
    saveState();
}

function removeSerialRxMedicine(idx) {
    rxSerialMedicines.splice(idx, 1);
    saveState();
}

function renderSerialRxMedicines() {
    const builderBody = document.getElementById('rx-serial-builder-body');
    if (builderBody) {
        builderBody.innerHTML = rxSerialMedicines.map((m, idx) => `
            <tr>
                <td>${idx + 1}</td>
                <td><strong>${m.type} ${m.name}</strong></td>
                <td><span class="soft-badge soft-slate">${m.dose}</span> <small>${m.meal}</small></td>
                <td>${m.days}</td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary py-0 px-1" onclick="removeSerialRxMedicine(${idx})">×</button></td>
            </tr>
        `).join('') || `<tr><td colspan="5" class="text-center text-muted">কোনো ওষুধ নেই</td></tr>`;
    }

    const viewBody = document.getElementById('view-rx-serial-meds-body');
    if (viewBody) {
        viewBody.innerHTML = rxSerialMedicines.map((m, idx) => `
            <tr>
                <td>${idx + 1}</td>
                <td><strong>${m.type} ${m.name}</strong></td>
                <td class="fw-bold">${m.dose}</td>
                <td>${m.meal} — <strong>${m.days}</strong></td>
            </tr>
        `).join('');
    }
    const cntBadge = document.getElementById('view-rx-med-count');
    if (cntBadge) cntBadge.innerText = `${rxSerialMedicines.length} Medicines`;
}


// ---- v5.3.2: মাসিক বেতন (সংরক্ষিত রোস্টার + মাসের রিপোর্ট) ----
// রোস্টার = staffMembers (একবার যোগ করলেই স্থায়ী); পেমেন্ট = salaryPayments (স্টাফ × মাস)
let salaryPayments = JSON.parse(localStorage.getItem('erp_v16_salary_payments')) || [];
function salaryPaymentsFor(staffId, month) {
    return (salaryPayments || []).filter(function (r) { return Number(r.staffId) === Number(staffId) && r.month === month; });
}
// এক মাসের রিপোর্টের সারি: রোস্টারের সব স্টাফ (খুঁজলে/পদবিতে ফিল্টার), পুরনো রেকর্ডে মাস/তারিখ না থাকলেও চলে
// v5.3.18: তৃতীয় আর্গুমেন্ট role — পদবি ফিল্টার (খালি থাকলে সব পদবি)।
function salaryReportRows(month, q, role) {
    var query = String(q || '').trim().toLowerCase();
    var roleF = String(role || '').trim();
    return (staffMembers || []).filter(function (st) {
        if (roleF && String(st.role || '') !== roleF) return false;
        if (!query) return true;
        return String(st.name || '').toLowerCase().indexOf(query) !== -1 || String(st.role || '').toLowerCase().indexOf(query) !== -1;
    }).map(function (st) {
        var pays = salaryPaymentsFor(st.id, month);
        var paid = pays.reduce(function (s, r) { return s + (Number(r.paid) || 0); }, 0);
        var salary = Number(st.salary) || 0;
        var lastDate = '';
        pays.forEach(function (r) { if (r.date && (!lastDate || r.date > lastDate)) lastDate = r.date; });
        var status = (salary > 0 && paid >= salary) ? 'পরিশোধ' : (paid > 0 ? 'আংশিক' : 'বাকি');
        return { staff: st, salary: salary, paid: paid, due: Math.max(0, salary - paid), payDate: lastDate, status: status };
    });
}
function renderSalaryPayStaffOptions() {
    var sel = document.getElementById('sal-pay-staff');
    if (!sel) return;
    var cur = sel.value;
    sel.innerHTML = (staffMembers || []).map(function (st) {
        return '<option value="' + st.id + '">' + st.name + ' — ' + (st.role || '') + ' (' + (Number(st.salary) || 0) + ' ৳)</option>';
    }).join('') || '<option value="">কোনো স্টাফ নেই — আগে স্টাফ যোগ করুন</option>';
    if (cur && (staffMembers || []).some(function (st) { return String(st.id) === String(cur); })) {
        sel.value = cur; // নির্বাচন বদলায়নি — টাকার ঘরে হাত দেওয়া হবে না
    } else if ((staffMembers || []).length) {
        sel.value = String(staffMembers[0].id);
        onSalaryPayStaffChange();
    }
}
// v5.3.18: পদবি ফিল্টারের অপশন — রোস্টারের পদবি থেকে বানানো হয়; রোস্টার বদলালে
// renderSalaryReport() আবার ডাকলেই অপশন আবার বানানো হয় (নির্বাচন ধরে রেখে)।
function renderSalaryRoleFilterOptions() {
    var sel = document.getElementById('salary-report-role');
    if (!sel) return;
    var cur = sel.value;
    var roles = [];
    (staffMembers || []).forEach(function (st) {
        var r = String(st.role || '').trim();
        if (r && roles.indexOf(r) === -1) roles.push(r);
    });
    sel.innerHTML = '<option value="">সব পদবি</option>' + roles.map(function (r) {
        return '<option value="' + r + '">' + r + '</option>';
    }).join('');
    if (cur && roles.indexOf(cur) !== -1) sel.value = cur;
}
function onSalaryPayStaffChange() {
    var sel = document.getElementById('sal-pay-staff');
    var amt = document.getElementById('sal-pay-amount');
    var paid = document.getElementById('sal-pay-paid');
    if (!sel || !amt) return;
    var st = (staffMembers || []).find(function (x) { return String(x.id) === String(sel.value); });
    if (!st) return;
    amt.value = Number(st.salary) || 0;
    if (paid) paid.value = Number(st.salary) || 0;
}
function renderSalaryReport() {
    var month = ((document.getElementById('salary-report-month') || {}).value) || erpTodayStr().slice(0, 7);
    var q = (document.getElementById('salary-report-search') || {}).value || '';
    var roleF = ((document.getElementById('salary-report-role') || {}).value) || '';
    renderSalaryRoleFilterOptions();
    var rows = salaryReportRows(month, q, roleF);
    var isAdmin = (typeof currentUserRole === 'undefined' || currentUserRole === 'admin');
    var body = document.getElementById('salary-report-body');
    if (body) {
        body.innerHTML = rows.map(function (r) {
            var badge = r.status === 'পরিশোধ' ? 'soft-green' : (r.status === 'আংশিক' ? 'soft-amber' : 'soft-red');
            // v5.3.18: বকেয়া সেলে "ফুল" চেকবক্স; বেতন শেষ হলে চেক করা + বন্ধ।
            // অ্যাডমিন ছাড়া কেউ চেকবক্স/ইনপুট/সেভ দেখবে না (শুধু পড়া)।
            var dueCell = r.due > 0
                ? '<span class="soft-badge soft-amber">' + r.due.toLocaleString() + ' ৳</span>' + (isAdmin ? ' <label class="small fw-bold ms-1"><input type="checkbox" class="sal-full-check" data-staff="' + r.staff.id + '" onchange="onSalaryFullCheck(this, ' + r.staff.id + ', ' + r.due + ')"> ফুল</label>' : '')
                : '<span class="soft-badge soft-green">✓ ০</span>' + (isAdmin ? ' <label class="small fw-bold ms-1"><input type="checkbox" checked disabled> ফুল</label>' : '');
            var rowHtml = '<tr><td><strong>' + r.staff.name + '</strong><br><small class="text-muted">' + (r.staff.role || '') + '</small></td>'
                + '<td>' + r.salary.toLocaleString() + ' ৳</td>'
                + '<td>' + r.paid.toLocaleString() + ' ৳</td>'
                + '<td>' + dueCell + '</td>'
                + '<td><small>' + erpShowDate(r.payDate) + '</small></td>'
                + '<td><span class="soft-badge ' + badge + '">' + r.status + '</span></td></tr>';
            // v5.3.18: ডিউ থাকলে সারির নিচেই টাকার ঘর + সেভ — শুধু অ্যাডমিন দেখবে।
            if (r.due > 0 && isAdmin) {
                rowHtml += '<tr class="sal-inline-pay"><td colspan="6"><div class="d-flex flex-wrap gap-2 align-items-center no-print-zone">'
                    + '<input type="number" id="sal-inline-amt-' + r.staff.id + '" class="form-control form-control-sm fw-bold" style="max-width: 180px;" min="0" placeholder="কত টাকা দিলেন">'
                    + '<button type="button" class="btn btn-primary btn-sm fw-bold" onclick="saveInlineSalaryPayment(' + r.staff.id + ')">সেভ</button>'
                    + '<small class="text-muted">বাকি ' + r.due.toLocaleString() + ' ৳</small></div></td></tr>';
            }
            return rowHtml;
        }).join('') || '<tr><td colspan="6" class="text-center text-muted py-2">এই মাসে কোনো স্টাফ পাওয়া যায়নি</td></tr>';
    }
    var tot = function (id, v) { var el = document.getElementById(id); if (el) el.innerText = v.toLocaleString() + ' ৳'; };
    tot('salary-report-total-salary', rows.reduce(function (s, r) { return s + r.salary; }, 0));
    tot('salary-report-total-paid', rows.reduce(function (s, r) { return s + r.paid; }, 0));
    tot('salary-report-total-due', rows.reduce(function (s, r) { return s + r.due; }, 0));
    var badgeEl = document.getElementById('salary-report-count-badge');
    if (badgeEl) badgeEl.innerText = rows.length + ' জন • ' + erpMonthBn(month);
    // v5.3.18: ফিল্টার করা সারির অবস্থা গোনা।
    var sumEl = document.getElementById('salary-report-summary');
    if (sumEl) {
        var cPaid = rows.filter(function (r) { return r.status === 'পরিশোধ'; }).length;
        var cPart = rows.filter(function (r) { return r.status === 'আংশিক'; }).length;
        var cDue = rows.filter(function (r) { return r.status === 'বাকি'; }).length;
        sumEl.innerText = 'পরিশোধ: ' + cPaid + ' জন • আংশিক: ' + cPart + ' জন • বাকি: ' + cDue + ' জন';
    }
    var pays = (salaryPayments || []).filter(function (r) { return r.month === month; }).slice().reverse();
    var payBody = document.getElementById('salary-payments-body');
    if (payBody) {
        payBody.innerHTML = pays.map(function (r) {
            var st = (staffMembers || []).find(function (x) { return Number(x.id) === Number(r.staffId); });
            return '<tr><td><small>' + erpShowDate(r.date) + '</small></td><td><strong>' + (st ? st.name : (r.staffName || '—')) + '</strong></td><td><small>' + (r.method || '—') + '</small></td><td>' + (Number(r.amount) || 0).toLocaleString() + ' ৳</td><td>' + (Number(r.paid) || 0).toLocaleString() + ' ৳</td><td class="text-end no-print-zone">' + (currentUserRole === 'admin' ? '<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="openEditPayment(\'salary\', ' + r.id + ')" title="পেমেন্ট ঠিক করুন">✏️</button> ' : '') + '' + (currentUserRole === 'admin' ? '<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="deleteSalaryPayment(' + r.id + ')" title="মুছুন">×</button>' : '') + '</td></tr>';
        }).join('') || '<tr><td colspan="6" class="text-center text-muted py-2">এই মাসে কোনো পেমেন্ট নেই</td></tr>';
    }
}
function addSalaryPayment(e) {
    if (e) e.preventDefault();
    // v5.3.17: বেতন পেমেন্ট শুধু অ্যাডমিন (H8)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var sel = document.getElementById('sal-pay-staff');
    var staffId = sel ? Number(sel.value) : 0;
    var st = (staffMembers || []).find(function (x) { return Number(x.id) === staffId; });
    var month = (document.getElementById('sal-pay-month') || {}).value || erpTodayStr().slice(0, 7);
    var amount = Math.max(0, Number((document.getElementById('sal-pay-amount') || {}).value) || 0);
    var paid = Math.max(0, Number((document.getElementById('sal-pay-paid') || {}).value) || 0);
    var date = (document.getElementById('sal-pay-date') || {}).value || erpTodayStr();
    var al = document.getElementById('salary-report-alert');
    function salAlert(html) { if (al) al.innerHTML = html; }
    if (!st) { salAlert('<div class="alert alert-danger py-2 small">✕ স্টাফ নির্বাচন করুন।</div>'); return; }
    if (amount <= 0) { salAlert('<div class="alert alert-danger py-2 small">✕ বেতনের পরিমাণ দিন।</div>'); return; }
    salaryPayments.push({ id: Date.now(), staffId: st.id, staffName: st.name, month: month, date: date, amount: amount, paid: paid, method: (document.getElementById('sal-pay-method') || {}).value || 'Cash' });
    var paidEl = document.getElementById('sal-pay-paid');
    if (paidEl) paidEl.value = amount;
    saveState();
    renderSalaryReport();
    salAlert('<div class="alert alert-success py-2 small">✓ ' + st.name + ' — ' + erpMonthBn(month) + ' মাসের বেতন ' + paid.toLocaleString() + ' ৳ দেওয়া হয়েছে।</div>');
}
// v5.3.18: সারির "ফুল" টিক — টাকার ঘরে পুরো ডিউ বসায়/মোছে; টিক দিলেই সেভ হয় না।
function onSalaryFullCheck(cb, staffId, due) {
    var amtEl = document.getElementById('sal-inline-amt-' + staffId);
    if (!amtEl) return;
    amtEl.value = (cb && cb.checked) ? due : '';
}
// v5.3.18: সারির নিচের ঘর থেকে বেতন দেওয়া (ইনলাইন) — শুধু অ্যাডমিন; মাধ্যম Cash।
// তারিখ ফিল্টারের "পেমেন্টের তারিখ" থেকে নেওয়া হয়; পুরনো ফর্মের #sal-pay-date ছোঁয়া হয় না।
function saveInlineSalaryPayment(staffId) {
    // v5.3.17-এর মতো: বেতন পেমেন্ট শুধু অ্যাডমিন।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    var st = (staffMembers || []).find(function (x) { return Number(x.id) === Number(staffId); });
    var al = document.getElementById('salary-report-alert');
    function salAlert(html) { if (al) al.innerHTML = html; }
    if (!st) return;
    var month = ((document.getElementById('salary-report-month') || {}).value) || erpTodayStr().slice(0, 7);
    var date = (document.getElementById('salary-report-pay-date') || {}).value || erpTodayStr();
    var amtEl = document.getElementById('sal-inline-amt-' + staffId);
    var paid = Math.max(0, Number(amtEl ? amtEl.value : 0) || 0);
    if (!paid || paid <= 0) { salAlert('<div class="alert alert-danger py-2 small">✕ কত টাকা দিলেন লিখুন।</div>'); return; }
    var row = salaryReportRows(month, '', '').find(function (r) { return Number(r.staff.id) === Number(staffId); });
    var due = row ? row.due : 0;
    if (paid > due) { salAlert('<div class="alert alert-danger py-2 small">✕ ডিউয়ের বেশি দেওয়া যাবে না।</div>'); return; }
    salaryPayments.push({ id: Date.now(), staffId: st.id, staffName: st.name, month: month, date: date, amount: Number(st.salary) || 0, paid: paid, method: 'Cash' });
    if (typeof erpAddAuditLog === 'function') erpAddAuditLog('বেতন দেওয়া', st.name + ' — ' + paid + ' ৳ (' + month + ')');
    saveState();
    renderSalaryReport();
    salAlert('<div class="alert alert-success py-2 small">✓ ' + st.name + ' — ' + erpMonthBn(month) + ' মাসের বেতন ' + paid.toLocaleString() + ' ৳ দেওয়া হয়েছে।</div>');
}
function deleteSalaryPayment(id) {
    // v5.3.7 (ex-v5.3.4): ডিলিট শুধু অ্যাডমিন করতে পারবে — রিসেপশনসহ অন্য কোনো রোল নয়।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const sp0 = salaryPayments.find(function (r) { return Number(r.id) === Number(id); });
    if (sp0) erpAddAuditLog('বেতন পেমেন্ট ডিলিট', (sp0.staffName || '') + ' — ' + (sp0.paid || 0) + ' ৳ (' + (sp0.month || '') + ')');
    salaryPayments = salaryPayments.filter(function (r) { return Number(r.id) !== Number(id); });
    saveState();
    renderSalaryReport();
}
async function exportSalaryReportExcel() {
    var al = document.getElementById('salary-report-alert');
    function salAlert(html) { if (al) al.innerHTML = html; }
    if (currentUserRole !== 'admin') { salAlert('<div class="alert alert-danger py-2 small">✕ Excel শুধু অ্যাডমিন নামাতে পারবে।</div>'); return; }
    var month = ((document.getElementById('salary-report-month') || {}).value) || erpTodayStr().slice(0, 7);
    var q = (document.getElementById('salary-report-search') || {}).value || '';
    var rows = salaryReportRows(month, q);
    salAlert('<div class="alert alert-info py-2 small">Excel তৈরি হচ্ছে…</div>');
    var XLSX;
    try { XLSX = await ensureXlsx(); } catch (e) { XLSX = null; }
    if (!XLSX) { salAlert('<div class="alert alert-danger py-2 small">✕ Excel লাইব্রেরি লোড হয়নি — ইন্টারনেট চেক করে আবার চেষ্টা করুন।</div>'); return; }
    var flat = rows.map(function (r) {
        return { 'মাস': erpMonthBn(month), 'স্টাফের নাম': r.staff.name, 'পদবি': r.staff.role || '', 'বেতন (৳)': r.salary, 'দেওয়া হয়েছে (৳)': r.paid, 'বকেয়া (৳)': r.due, 'পেমেন্টের তারিখ': r.payDate || '', 'অবস্থা': r.status };
    });
    var wb = XLSX.utils.book_new();
    var ws = XLSX.utils.json_to_sheet(flat.length ? flat : [{}]);
    XLSX.utils.book_append_sheet(wb, ws, 'Salary-' + month);
    XLSX.writeFile(wb, 'salary-report-' + month + '.xlsx');
    salAlert('<div class="alert alert-success py-2 small">✓ মাসিক বেতন রিপোর্ট Excel-এ নামানো হয়েছে।</div>');
}
function salaryPrintTableHtml() {
    var month = ((document.getElementById('salary-report-month') || {}).value) || erpTodayStr().slice(0, 7);
    var q = (document.getElementById('salary-report-search') || {}).value || '';
    var rows = salaryReportRows(month, q);
    var totS = rows.reduce(function (s, r) { return s + r.salary; }, 0);
    var totP = rows.reduce(function (s, r) { return s + r.paid; }, 0);
    var totD = rows.reduce(function (s, r) { return s + r.due; }, 0);
    var brand = (typeof clinicBrand === 'object' && clinicBrand && clinicBrand.name) || 'স্মার্ট ক্লিনিক, ল্যাব ও ফার্মেসি';
    var html = '<h5 style="text-align:center;margin:0 0 4px;">' + brand + '</h5>'
        + '<p style="text-align:center;margin:0 0 12px;">মাসিক বেতন রিপোর্ট — ' + erpMonthBn(month) + '</p>'
        + '<table border="1" cellspacing="0" cellpadding="6" style="width:100%;border-collapse:collapse;font-size:13px;">'
        + '<thead><tr><th>স্টাফের নাম</th><th>পদবি</th><th>বেতন (৳)</th><th>দেওয়া (৳)</th><th>বকেয়া (৳)</th><th>পেমেন্টের তারিখ</th><th>অবস্থা</th></tr></thead><tbody>'
        + rows.map(function (r) {
            return '<tr><td>' + r.staff.name + '</td><td>' + (r.staff.role || '') + '</td><td>' + r.salary.toLocaleString() + '</td><td>' + r.paid.toLocaleString() + '</td><td>' + r.due.toLocaleString() + '</td><td>' + erpShowDate(r.payDate) + '</td><td>' + r.status + '</td></tr>';
        }).join('')
        + '</tbody><tfoot><tr><td colspan="2"><strong>মোট</strong></td><td><strong>' + totS.toLocaleString() + '</strong></td><td><strong>' + totP.toLocaleString() + '</strong></td><td><strong>' + totD.toLocaleString() + '</strong></td><td colspan="2"></td></tr></tfoot></table>';
    return html;
}
function printSalaryReport() {
    var el = document.getElementById('salary-print-content');
    if (el) el.innerHTML = salaryPrintTableHtml();
    document.body.classList.add('printing-salary-report');
    window.print();
    setTimeout(function () { document.body.classList.remove('printing-salary-report'); }, 600);
}

function renderAll() {
    let dailyPatientsCount = 0;
    let dailyVisitCollected = 0;
    let dailyDoctorPayableShare = 0;

    doctors.forEach(d => {
        const patsToday = getDocPatientsForDate(d, erpTodayStr());
        dailyPatientsCount += patsToday;
        dailyVisitCollected += patsToday * d.fee;
        dailyDoctorPayableShare += patsToday * d.docShare;
    });

    const dailyLabIncome = labReports.reduce((s, l) => s + Number(l.fee), 0);
    const dailyPharmIncome = pharmacySales.reduce((s, x) => s + Number(x.amount), 0);
    const dailyCabinIncome = beds.filter(b => b.status === 'Booked').reduce((s, b) => s + Number(b.rate), 0) +
                             dischargedHistory.reduce((s, d) => s + Number(d.totalCleared), 0);
    const totalStaffSalaryPaid = staffMembers.reduce((s, st) => s + Number(st.paid || 0), 0);
    const totalStaffSalaryDue = staffMembers.reduce((s, st) => s + Math.max(0, Number(st.salary || 0) - Number(st.paid || 0)), 0);
    const totalOtherProjectExp = otherExpenses.reduce((s, e) => s + Number(e.amount || 0), 0);

    const periodMultipliers = { daily: 1, weekly: 7, monthly: 30, sixmonths: 180, yearly: 365 };
    const mult = dashboardPeriod === 'custom' ? Math.max(1, customDaysCount) : (periodMultipliers[dashboardPeriod] || 1);
    const staffMonthMult = mult > 31 ? Math.max(1, Math.round(mult / 30)) : 1;

    applyClinicBrandUI();

    const dispPatients = dailyPatientsCount * mult;
    const dispClinicOnly = (dailyVisitCollected + dailyCabinIncome) * mult;
    const dispLabOnly = dailyLabIncome * mult;
    const dispClinicLabCabin = dispClinicOnly + dispLabOnly;
    const dispPharmacy = dailyPharmIncome * mult;
    const dispTotalIncome = dispClinicLabCabin + dispPharmacy;
    const dispDocExpense = dailyDoctorPayableShare * mult;
    const dispStaffExpense = totalStaffSalaryPaid * staffMonthMult;
    const dispOtherExpense = totalOtherProjectExp;
    const dispTotalExpense = dispDocExpense + dispStaffExpense + dispOtherExpense;
    const dispNetProfit = dispTotalIncome - dispTotalExpense;
    const isLoss = dispNetProfit < 0;
    const absNetVal = Math.abs(dispNetProfit).toLocaleString();

    // ৯.৫ ব্যয় ও স্টাফ বেতন প্যানেলের সরাসরি (+) আয় − (−) ব্যয় = (=) লাভ/ক্ষতি আপডেট
    if (document.getElementById('exp-tab-total-inc')) {
        document.getElementById('exp-tab-total-inc').innerText = dispTotalIncome.toLocaleString();
        document.getElementById('exp-tab-total-cost').innerText = dispTotalExpense.toLocaleString();
        document.getElementById('exp-sub-doc').innerText = dispDocExpense.toLocaleString();
        document.getElementById('exp-sub-staff').innerText = dispStaffExpense.toLocaleString();
        document.getElementById('exp-sub-other').innerText = dispOtherExpense.toLocaleString();

        const resBox = document.getElementById('exp-tab-result-box');
        const resTitle = document.getElementById('exp-tab-result-title');
        const resBadge = document.getElementById('exp-tab-result-badge');
        const resVal = document.getElementById('exp-tab-result-val');
        if (isLoss) {
            resBox.style.background = 'var(--rose-soft)';
            resBox.style.borderColor = '#fca5a5';
            resTitle.className = 'small fw-bold text-danger';
            resTitle.innerText = '(=) সরাসরি নিট ক্ষতি (Loss)';
            resBadge.className = 'soft-badge soft-red';
            resBadge.innerText = 'লস / ঘাটতি';
            resVal.className = 'fs-3 fw-bold text-danger num-font';
            resVal.innerText = `−${absNetVal} ৳`;
        } else {
            resBox.style.background = 'var(--emerald-soft)';
            resBox.style.borderColor = '#6ee7b7';
            resTitle.className = 'small fw-bold text-success';
            resTitle.innerText = '(=) সরাসরি নিট লাভ (Profit)';
            resBadge.className = 'soft-badge soft-green';
            resBadge.innerText = 'লাভ';
            resVal.className = 'fs-3 fw-bold text-success num-font';
            resVal.innerText = `+${absNetVal} ৳`;
        }
    }

    // স্টাফ বেতন টেবিল রেন্ডার
    const staffBody = document.getElementById('staff-salary-body');
    if (staffBody) {
        document.getElementById('staff-count-badge').innerText = `${staffMembers.length} জন স্টাফ`;
        document.getElementById('staff-total-paid-foot').innerText = totalStaffSalaryPaid.toLocaleString();
        document.getElementById('staff-total-due-foot').innerText = totalStaffSalaryDue.toLocaleString();
        var staffQ = ((document.getElementById('staff-list-search') || {}).value || '').trim().toLowerCase();
        staffBody.innerHTML = staffMembers.filter(function (st) {
            if (!staffQ) return true;
            return String(st.name || '').toLowerCase().indexOf(staffQ) !== -1 || String(st.role || '').toLowerCase().indexOf(staffQ) !== -1;
        }).map(st => {
            const stDue = Math.max(0, Number(st.salary || 0) - Number(st.paid || 0));
            return `
                <tr class="${stDue === 0 && st.salary > 0 ? 'doc-row-paid' : ''}">
                    <td>
                        <strong>${st.name}</strong><br>
                        <small class="text-muted">${st.role}</small>
                    </td>
                    <td><small>${erpShowDate(st.date)}</small></td>
                    <td>
                        <input type="number" class="form-control form-control-sm fw-semibold text-end" value="${st.salary}" min="0" onchange="updateStaffField(${st.id}, 'salary', this.value)">
                    </td>
                    <td>
                        <input type="number" class="form-control form-control-sm fw-bold text-danger text-end" value="${st.paid}" min="0" onchange="updateStaffField(${st.id}, 'paid', this.value)">
                    </td>
                    <td>
                        ${stDue > 0
                            ? `<span class="soft-badge soft-amber">${stDue.toLocaleString()} ৳</span>`
                            : `<span class="soft-badge soft-green">✓ পরিশোধিত</span>`}
                    </td>
                    <td class="text-end no-print-zone">
                        <div class="d-inline-flex gap-1">
                            ${stDue > 0 ? `<button type="button" class="btn btn-sm btn-outline-success py-0 px-2" onclick="payFullStaffSalary(${st.id})" title="পূর্ণ বেতন পরিশোধ">✓ পূর্ণ</button>` : ''}
                            ${currentUserRole === 'admin' ? `<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="deleteStaffMember(${st.id})" title="মুছুন">×</button>` : ''}
                        </div>
                    </td>
                </tr>
            `;
        }).join('') || `<tr><td colspan="6" class="text-center text-muted py-3">কোনো স্টাফ যুক্ত নেই</td></tr>`;
    }

    // অন্যান্য প্রজেক্ট ও অপারেশন ব্যয়ের টেবিল রেন্ডার
    const admExpBody = document.getElementById('adm-expense-table-body');
    if (admExpBody) {
        document.getElementById('other-exp-count-badge').innerText = `${otherExpenses.length}টি খরচ`;
        document.getElementById('adm-other-exp-foot').innerText = totalOtherProjectExp.toLocaleString();
        admExpBody.innerHTML = otherExpenses.slice().reverse().map(ex => `
            <tr>
                <td>
                    <strong>${ex.category}</strong><br>
                    <small class="text-muted">${ex.voucher} • ${erpShowDate(ex.date)}</small>
                </td>
                <td>
                    <input type="text" class="form-control form-control-sm" value="${ex.note}" onchange="updateExpenseField(${ex.id}, 'note', this.value)">
                </td>
                <td>
                    <select class="form-select form-select-sm fw-semibold" onchange="updateExpenseField(${ex.id}, 'method', this.value)">${erpMethodOptionsHtml(ex.method || '')}</select>
                </td>
                <td>
                    <input type="number" class="form-control form-control-sm fw-bold text-danger text-end" value="${ex.amount}" min="0" onchange="updateExpenseField(${ex.id}, 'amount', this.value)">
                </td>
                <td class="text-end no-print-zone">
                    ${currentUserRole === 'admin' ? `<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="deleteClinicGeneralExpense(${ex.id})" title="মুছুন">×</button>` : ''}
                </td>
            </tr>
        `).join('') || `<tr><td colspan="5" class="text-center text-muted py-3">কোনো খরচ এন্ট্রি নেই</td></tr>`;
    }

    const freeRoomsCount = beds.filter(b => b.status === 'Free').length;
    const bookedRoomsCount = beds.filter(b => b.status === 'Booked').length;

    const pendingDueTotal =
        beds.filter(b => b.status === 'Booked').reduce((s, b) => s + Number(b.medicineDue || 0) + labDueForBed(b.id), 0) +
        patients.filter(p => p.status === 'Phone Booked').reduce((s, p) => s + Number(p.visitFeeDue || 0), 0);

    document.getElementById('stat-patients').innerText = dispPatients.toLocaleString();
    document.getElementById('stat-clinic-income').innerText = dispClinicLabCabin.toLocaleString();
    document.getElementById('stat-pharmacy-income').innerText = dispPharmacy.toLocaleString();
    document.getElementById('stat-doc-expense').innerText = dispTotalExpense.toLocaleString();
    document.getElementById('stat-net-profit').innerText = (isLoss ? '-' : '') + absNetVal;
    document.getElementById('count-free-beds').innerText = freeRoomsCount;
    document.getElementById('count-booked-beds').innerText = bookedRoomsCount;
    // v5.3.26 (G): পুরনো "নিট মোট" ব্যাজ তুলে দেওয়া হয়েছে — নতুন টোটাল কার্ডে দেখায়।
    const labDeptTotEl = document.getElementById('lab-dept-total-view');
    if (labDeptTotEl) labDeptTotEl.innerText = dailyLabIncome.toLocaleString();

    // লাভ নাকি লস — ড্যাশবোর্ড কার্ডের ডায়নামিক কালার ও লেবেল
    const dashProfitCard = document.getElementById('dash-profit-card');
    const dashProfitLabel = document.getElementById('dash-profit-label');
    const dashProfitValWrap = document.getElementById('dash-profit-val-wrap');
    const dashProfitIcon = document.getElementById('dash-profit-icon');
    if (dashProfitCard && dashProfitLabel && dashProfitValWrap && dashProfitIcon) {
        if (isLoss) {
            dashProfitCard.style.borderColor = '#fecaca';
            dashProfitCard.style.background = 'linear-gradient(180deg, #ffffff 0%, #fef2f2 100%)';
            dashProfitLabel.className = 'kpi-label text-danger fw-bold';
            dashProfitLabel.innerText = 'নিট লস / ঘাটতি (Loss)';
            dashProfitValWrap.className = 'kpi-value num-font text-danger';
            dashProfitIcon.style.background = 'var(--rose-soft)';
            dashProfitIcon.style.color = 'var(--rose)';
            dashProfitIcon.innerText = '📉';
        } else {
            dashProfitCard.style.borderColor = '#a7f3d0';
            dashProfitCard.style.background = 'linear-gradient(180deg, #ffffff 0%, #f0fdf4 100%)';
            dashProfitLabel.className = 'kpi-label text-success fw-bold';
            dashProfitLabel.innerText = 'নিট লাভ (Profit)';
            dashProfitValWrap.className = 'kpi-value num-font text-success';
            dashProfitIcon.style.background = 'var(--emerald-soft)';
            dashProfitIcon.style.color = 'var(--emerald)';
            dashProfitIcon.innerText = '📈';
        }
    }

    const topCabinPill = document.getElementById('top-cabin-quick-pill');
    if (topCabinPill) topCabinPill.innerText = `${freeRoomsCount} খালি • ${bookedRoomsCount} ভর্তি`;

    // ড্যাশবোর্ড ভিজ্যুয়াল স্ট্যাকড বার
    const safeInc = Math.max(1, dispTotalIncome);
    const pClinic = Math.round((dispClinicOnly / safeInc) * 100);
    const pLab = Math.round((dispLabOnly / safeInc) * 100);
    const pPharm = Math.max(0, 100 - pClinic - pLab);
    const dashBar = document.getElementById('dash-revenue-bar');
    if (dashBar) {
        dashBar.innerHTML = `
            <div class="stacked-seg" style="width:${pClinic}%; background:#2563eb;" title="ক্লিনিক ও কেবিন: ${pClinic}%"></div>
            <div class="stacked-seg" style="width:${pLab}%; background:#7c3aed;" title="ল্যাব: ${pLab}%"></div>
            <div class="stacked-seg" style="width:${pPharm}%; background:#0d9488;" title="ফার্মেসি: ${pPharm}%"></div>
        `;
    }
    const dashLegend = document.getElementById('dash-revenue-legend');
    if (dashLegend) {
        dashLegend.innerHTML = `
            <div class="col-4"><span style="color:#2563eb;">●</span> ক্লিনিক ও কেবিন<br><strong class="num-font">${dispClinicOnly.toLocaleString()} ৳ (${pClinic}%)</strong></div>
            <div class="col-4"><span style="color:#7c3aed;">●</span> ল্যাব টেস্ট<br><strong class="num-font">${dispLabOnly.toLocaleString()} ৳ (${pLab}%)</strong></div>
            <div class="col-4"><span style="color:#0d9488;">●</span> ফার্মেসি<br><strong class="num-font">${dispPharmacy.toLocaleString()} ৳ (${pPharm}%)</strong></div>
        `;
    }

    // ========== ১০. নতুন আয়-ব্যয় ও লাভ-লস রিপোর্ট রেন্ডার ==========
    const rawMarginPct = dispTotalIncome > 0 ? Math.round((dispNetProfit / dispTotalIncome) * 100) : 0;
    const marginPct = Math.max(0, rawMarginPct);
    if (document.getElementById('rep-total-income')) document.getElementById('rep-total-income').innerText = dispTotalIncome.toLocaleString();
    if (document.getElementById('rep-total-expense')) document.getElementById('rep-total-expense').innerText = dispTotalExpense.toLocaleString();
    if (document.getElementById('rep-net-profit')) document.getElementById('rep-net-profit').innerText = (isLoss ? '-' : '') + absNetVal;
    if (document.getElementById('rep-bottom-net-profit')) document.getElementById('rep-bottom-net-profit').innerText = (isLoss ? '-' : '') + absNetVal;
    if (document.getElementById('rep-pending-due')) document.getElementById('rep-pending-due').innerText = pendingDueTotal.toLocaleString();

    const repProfitCard = document.getElementById('rep-profit-card');
    const repProfitLabel = document.getElementById('rep-profit-label');
    const repProfitValWrap = document.getElementById('rep-profit-val-wrap');
    const repMarginBadge = document.getElementById('rep-profit-margin-badge');
    if (repProfitCard && repProfitLabel && repProfitValWrap && repMarginBadge) {
        if (isLoss) {
            repProfitCard.style.borderTop = '3px solid var(--rose)';
            repProfitCard.style.background = 'linear-gradient(180deg, #ffffff 0%, #fef2f2 100%)';
            repProfitLabel.className = 'kpi-label text-danger fw-bold';
            repProfitLabel.innerText = 'নিট লস / ঘাটতি';
            repProfitValWrap.className = 'kpi-value num-font text-danger';
            repMarginBadge.className = 'soft-badge soft-red';
            repMarginBadge.innerText = `${Math.abs(rawMarginPct)}% লস`;
        } else {
            repProfitCard.style.borderTop = '3px solid var(--emerald)';
            repProfitCard.style.background = 'linear-gradient(180deg, #ffffff 0%, #f0fdf4 100%)';
            repProfitLabel.className = 'kpi-label text-success fw-bold';
            repProfitLabel.innerText = 'নিট লাভ (Net Profit)';
            repProfitValWrap.className = 'kpi-value num-font text-success';
            repMarginBadge.className = 'soft-badge soft-green';
            repMarginBadge.innerText = `${marginPct}% লাভ`;
        }
    }

    const donutRing = document.getElementById('rep-donut-ring');
    if (donutRing) {
        const clampedPct = isLoss ? 0 : Math.min(100, Math.max(0, marginPct));
        donutRing.style.background = `conic-gradient(#10b981 0% ${clampedPct}%, #ef4444 ${clampedPct}% 100%)`;
        const dPctEl = document.getElementById('rep-donut-pct');
        dPctEl.innerText = isLoss ? `${rawMarginPct}%` : `${clampedPct}%`;
        dPctEl.className = isLoss ? 'fs-5 text-danger num-font' : 'fs-5 text-success num-font';
        document.getElementById('rep-legend-profit').innerText = `${(isLoss ? '-' : '') + absNetVal} ৳`;
        document.getElementById('rep-legend-exp').innerText = `${dispTotalExpense.toLocaleString()} ৳`;
    }

    const deptBars = document.getElementById('rep-dept-bars');
    if (deptBars) {
        const depts = [
            { name: 'ক্লিনিক ও কেবিন', val: dispClinicOnly, pct: pClinic, color: '#2563eb' },
            { name: 'প্যাথলজি ল্যাব', val: dispLabOnly, pct: pLab, color: '#7c3aed' },
            { name: 'ফার্মেসি POS', val: dispPharmacy, pct: pPharm, color: '#0d9488' }
        ];
        deptBars.innerHTML = depts.map(d => `
            <div>
                <div class="d-flex justify-content-between small mb-1">
                    <span class="fw-semibold">${d.name}</span>
                    <span class="fw-bold num-font">${d.val.toLocaleString()} ৳ <small class="text-muted">(${d.pct}%)</small></span>
                </div>
                <div class="metric-bar-track">
                    <div class="metric-bar-fill" style="width:${d.pct}%; background:${d.color};"></div>
                </div>
            </div>
        `).join('');

        const topDept = depts.slice().sort((a, b) => b.val - a.val)[0];
        if (topDept && document.getElementById('rep-top-dept-name')) {
            document.getElementById('rep-top-dept-name').innerText = `${topDept.name} (${topDept.pct}%)`;
        }
    }

    // সম্মিলিত আয়ের খতিয়ান (Unified Income Statement)
    const unifiedIncomes = [];
    patients.forEach(p => {
        if (Number(p.paid) > 0) {
            unifiedIncomes.push({
                cat: 'CLINIC',
                src: 'patient',
                srcId: p.uid || p.serial,
                methodKey: p.method || 'Cash',
                badge: '<span class="soft-badge soft-blue">ক্লিনিক</span>',
                ref: `${p.serial} • ${erpShowDate(p.date)}`,
                desc: `<strong>${p.name}</strong> <small class="text-muted">(${p.room || 'OPD'})</small>`,
                method: p.method || 'Cash',
                amount: Number(p.paid)
            });
        }
    });
    dischargedHistory.forEach(d => {
        unifiedIncomes.push({
            cat: 'CLINIC',
            src: 'discharge',
            srcId: d.disNo,
            methodKey: d.method || 'Cash',
            badge: '<span class="soft-badge soft-blue">ডিসচার্জ</span>',
            ref: `${d.disNo} • ${erpShowDate(d.date)}`,
            desc: `<strong>${d.patient}</strong> <small class="text-muted">(${d.cabin}, ${d.days} দিন)</small>`,
            method: d.method || 'Cash',
            amount: Number(d.totalCleared)
        });
    });
    labReports.forEach(l => {
        const refAmt = Number(l.refundAmount) || 0;
        const refTag = refAmt > 0
            ? ` <span class="soft-badge soft-red">রিটার্ন −${refAmt.toLocaleString()}৳</span>`
            : '';
        unifiedIncomes.push({
            cat: 'LAB',
            src: 'lab',
            srcId: l.id,
            methodKey: l.isDue ? 'বকেয়া' : (l.method || 'Cash'),
            badge: `<span class="soft-badge" style="background:var(--violet-soft);color:var(--violet);">ল্যাব</span>`,
            ref: `${l.id}`,
            desc: `<strong>${l.patientName || l.patient}</strong> <small class="text-muted">(${l.test})</small>${refTag}`,
            method: l.isDue ? '<span class="text-danger">বকেয়া</span>' : (l.refunded ? '<span class="text-danger">রিটার্নড</span>' : l.method),
            amount: Number(l.fee)
        });
    });
    pharmacySales.forEach(s => {
        unifiedIncomes.push({
            cat: 'PHARM',
            src: 'pharmacy',
            srcId: s.bill_no,
            methodKey: s.isDue ? 'বকেয়া' : (s.method || 'Cash'),
            badge: `<span class="soft-badge" style="background:var(--teal-soft);color:var(--teal);">ফার্মেসি</span>`,
            ref: `${s.bill_no}`,
            desc: `<strong>${s.patientName || s.customer}</strong>`,
            method: s.isDue ? '<span class="text-danger">বকেয়া</span>' : s.method,
            amount: Number(s.amount)
        });
    });

    const filteredIncomes = unifiedIncomes.filter(item => reportIncomeFilter === 'ALL' || item.cat === reportIncomeFilter).reverse();
    const incSum = filteredIncomes.reduce((s, x) => s + x.amount, 0);
    if (document.getElementById('rep-income-count-label')) {
        document.getElementById('rep-income-count-label').innerText = `${filteredIncomes.length}টি এন্ট্রি`;
    }
    if (document.getElementById('rep-ledger-inc-sum')) {
        document.getElementById('rep-ledger-inc-sum').innerText = incSum.toLocaleString();
    }
    if (document.getElementById('rep-unified-income-body')) {
        document.getElementById('rep-unified-income-body').innerHTML = filteredIncomes.map(it => `
            <tr>
                <td>${it.badge}</td>
                <td><small class="fw-semibold">${it.ref}</small></td>
                <td>${it.desc}</td>
                <td><small>${it.method}</small></td>
                <td class="text-end fw-bold text-success num-font">+${it.amount.toLocaleString()} ৳</td>
                <td class="text-end no-print-zone">${currentUserRole === 'admin' && it.src ? `<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="openEditPayment('${it.src}', '${it.srcId}')" title="পেমেন্ট ঠিক করুন">✏️</button>` : ''}</td>
            </tr>
        `).join('') || `<tr><td colspan="6" class="text-center text-muted py-3">কোনো লেনদেন পাওয়া যায়নি</td></tr>`;
    }
    var incSummaryEl = document.getElementById('rep-income-method-summary');
    if (incSummaryEl) incSummaryEl.innerText = erpMethodSummary(filteredIncomes);

    // সম্মিলিত ব্যয়ের খতিয়ান (Unified Expense Statement)
    const unifiedExpenses = [];
    doctorPayouts.forEach(dp => {
        unifiedExpenses.push({
            voucher: dp.voucher,
            src: 'payout',
            srcId: dp.voucher,
            method: dp.method || 'Cash',
            methodKey: dp.method || 'Cash',
            date: dp.date,
            cat: 'ডাক্তার কমিশন',
            desc: `<strong>👨‍⚕️ ${dp.doctor.split('(')[0].trim()}</strong> <small class="text-muted">(${dp.note})</small>`,
            amount: Number(dp.amount),
            delId: null
        });
    });
    staffMembers.forEach(st => {
        if (Number(st.paid) > 0) {
            unifiedExpenses.push({
                voucher: 'SAL-' + st.id.toString().slice(-3),
                src: 'staff',
                srcId: 'SAL-' + st.id.toString().slice(-3),
                method: '',
                methodKey: 'মাধ্যম ছাড়া',
                date: '',
                cat: 'স্টাফ বেতন',
                desc: `<strong>👥 বেতন: ${st.name}</strong> <small class="text-muted">(${st.role})</small>`,
                amount: Number(st.paid),
                delId: null
            });
        }
    });
    otherExpenses.forEach(ex => {
        unifiedExpenses.push({
            voucher: ex.voucher,
            src: 'expense',
            srcId: ex.id,
            method: ex.method || '',
            methodKey: ex.method || 'মাধ্যম ছাড়া',
            date: ex.date,
            cat: ex.category,
            desc: `<strong>${ex.category}</strong><br><small class="text-muted">${ex.note}</small>`,
            amount: Number(ex.amount),
            delId: ex.id
        });
    });

    const expRev = unifiedExpenses.slice().reverse();
    const expSum = expRev.reduce((s, x) => s + x.amount, 0);
    if (document.getElementById('rep-expense-count-label')) {
        document.getElementById('rep-expense-count-label').innerText = `${expRev.length}টি ভাউচার`;
    }
    if (document.getElementById('rep-ledger-exp-sum')) {
        document.getElementById('rep-ledger-exp-sum').innerText = expSum.toLocaleString();
    }
    if (document.getElementById('rep-unified-expense-body')) {
        document.getElementById('rep-unified-expense-body').innerHTML = expRev.map(ex => `
            <tr>
                <td><span class="soft-badge soft-slate">${ex.voucher}</span><br><small class="text-muted">${erpShowDate(ex.date)}</small></td>
                <td>${ex.desc}</td>
                <td><small>${ex.method || '—'}</small></td>
                <td class="text-end fw-bold text-danger num-font">-${ex.amount.toLocaleString()} ৳</td>
                <td class="text-end no-print-zone">
                    ${currentUserRole === 'admin' && ex.src && ex.src !== 'staff' ? `<button type="button" class="btn btn-sm btn-light border py-0 px-2" onclick="openEditPayment('${ex.src}', '${ex.srcId}')" title="পেমেন্ট ঠিক করুন">✏️</button> ` : ''}${ex.delId && currentUserRole === 'admin' ? `<button type="button" class="btn btn-sm btn-light border py-0 px-1" onclick="deleteClinicGeneralExpense(${ex.delId})" title="মুছুন">×</button>` : ''}
                </td>
            </tr>
        `).join('') || `<tr><td colspan="5" class="text-center text-muted py-3">কোনো ব্যয় ভাউচার নেই</td></tr>`;
    }
    var expSummaryEl = document.getElementById('rep-expense-method-summary');
    if (expSummaryEl) expSummaryEl.innerText = erpMethodSummary(expRev);

    // ড্রপডাউন অপশনস
    const docOptions = doctors.map(d => `<option value="${d.name}">${d.name} (${d.fee}৳)</option>`).join('');
    const pDocEl = document.getElementById('p-doctor');
    const prevPDoc = pDocEl ? pDocEl.value : '';
    if (pDocEl) {
        pDocEl.innerHTML = docOptions + `<option value="__CUSTOM__">✏️ কাস্টম ডাক্তারের নাম লিখুন...</option>`;
        if (prevPDoc && (prevPDoc === '__CUSTOM__' || doctors.some(d => d.name === prevPDoc))) {
            pDocEl.value = prevPDoc;
        }
    }
    document.getElementById('ipd-doctor').innerHTML = docOptions;
    document.getElementById('lab-ref-doc').innerHTML = docOptions;

    document.getElementById('medicine-datalist').innerHTML = medicines.map(m => `<option value="${m.name}">${m.generic} — ${m.price}৳</option>`).join('');
    document.getElementById('patient-datalist').innerHTML = patients.map(p => `<option value="${p.name}">${p.uid} (${p.phone})</option>`).join('');

    // বর্তমানে কেবিনে ভর্তি রোগীদের তালিকা
    const activeBookedBeds = beds.filter(b => b.status === 'Booked');
    document.getElementById('active-ipd-patients-body').innerHTML = activeBookedBeds.map(b => `
        <tr data-bed-id="${b.id}">
            <td><small class="text-muted">${erpShowDate(b.admitDate)}${b.admitTime ? '<br>🕒 ' + erpFmtTime12(b.admitTime) : ''}</small></td>
            <td><strong>${b.name}</strong><br><small class="text-muted">${FLOOR_BN[b.floor] || b.floor}</small></td>
            <td><span class="soft-badge soft-slate">${b.type}</span></td>
            <td><strong>${b.patient}</strong> ${b.isOt ? `<span class="soft-badge soft-red">🔪 OT: ${b.otProcedure || 'Surgery'}</span>` : ''}</td>
            <td><small>${(b.doctor || '').split('(')[0]}</small></td>
            <td class="fw-semibold">${b.rate} ৳</td>
            <td class="fw-bold text-success">${b.advancePaid || 0} ৳</td>
            <td>
                <span class="soft-badge ${(b.medicineDue > 0) ? 'soft-red' : 'soft-slate'}">💊 ${b.medicineDue || 0}৳</span>
                <span class="soft-badge ${(labDueForBed(b.id) > 0) ? 'soft-red' : 'soft-slate'}">🔬 ${labDueForBed(b.id)}৳</span>
                ${b.isOt && b.otFee > 0 ? `<span class="soft-badge soft-amber">🔪 OT ${b.otFee}৳</span>` : ''}
            </td>
            <td class="text-end">
                <div class="d-inline-flex gap-1">
                    <button class="btn btn-sm btn-outline-secondary py-1" onclick="openPosForAdmittedPatient(${b.id}, event)" title="ওষুধ যোগ">💊</button>
                    <button class="btn btn-sm btn-outline-secondary py-1" onclick="openLabForAdmittedPatient(${b.id}, event)" title="ল্যাব যোগ">🔬</button>
                    <button class="btn btn-sm btn-outline-primary py-1" onclick="printAdmissionReceiptForBed(${b.id})" title="ভর্তি রসিদ প্রিন্ট">🖨️</button>
                    <button class="btn btn-sm btn-danger py-1" onclick="openDischargePanel(${b.id}, event)">ডিসচার্জ</button>
                </div>
            </td>
        </tr>
    `).join('') || `<tr><td colspan="9" class="text-center text-muted py-4">বর্তমানে সব কেবিন খালি আছে</td></tr>`;

    // v5.3.20: রেন্ডারের পর বাছাই করা রোগীর সারির হাইলাইট ফিরিয়ে দেওয়া (সারি নতুন করে তৈরি হয়)।
    if (currentDischargeBedId !== null) erpHighlightDischargeRow(currentDischargeBedId);

    populateAdmittedPatientsInPos();
    if (currentPosSaleMode === 'admitted') onSelectAdmittedPatientForPos();
    populateAdmittedPatientsInLab();
    if (currentLabSaleMode === 'admitted') onSelectAdmittedPatientForLab();

    document.getElementById('discharged-patients-history-body').innerHTML = dischargedHistory.slice().reverse().map(d => {
        const paidNowDisp = d.paidNow !== undefined ? Number(d.paidNow) : Number(d.totalCleared || 0);
        // v5.3.20 (বকেয়া দেখানো): রিলিজের সময় বাকি থাকলে হিস্ট্রিতে বকেয়া দেখাবে —
        // ভাউচারের মতোই হিসাব (balanceAfter থাকলে সেটা, না থাকলে মোট − অগ্রিম − নগদ)।
        const totalDisp = Number(d.totalCleared || 0);
        const advDisp = Number(d.advancePaid) || 0;
        const prevDueDisp = d.prevDue !== undefined ? Number(d.prevDue) : Math.max(0, totalDisp - advDisp);
        const paidNowDue = d.paidNow !== undefined ? Number(d.paidNow) : prevDueDisp;
        const dueDisp = d.balanceAfter !== undefined ? Number(d.balanceAfter) : Math.max(0, prevDueDisp - paidNowDue);
        // v5.3.26: বেশি জমা থাকলে ফেরত দেখানো — বকেয়া ০ হলেই (মোট জমা − মোট বিল)।
        const totalPaidDisp = advDisp + paidNowDue;
        const refundDisp = (dueDisp === 0) ? Math.max(0, totalPaidDisp - totalDisp) : 0;
        return `
        <tr>
            <td><span class="soft-badge soft-slate">${d.disNo}</span></td>
            <td><small>${erpShowDate(d.dateTime || d.date)}</small>${d.admitDate ? `<br><small class="text-muted" style="font-size:11px;">ভর্তি: ${erpShowDate(d.admitDate)}${d.admitTime ? ' ' + erpFmtTime12(d.admitTime) : ''}</small>` : ''}</td>
            <td><strong>${d.patient}</strong></td>
            <td>${d.cabin}</td>
            <td>${d.days} দিন${d.stayDuration ? `<br><small class="text-primary">${d.stayDuration}</small>` : ''}</td>
            <td class="fw-semibold num-font">${Number(d.totalCleared || 0).toLocaleString()} ৳</td>
            <td class="fw-bold text-success num-font">${paidNowDisp.toLocaleString()} ৳ <small class="text-muted">(${d.method})</small></td>
            <td class="fw-bold num-font">${dueDisp > 0 ? `<span class="soft-badge soft-red">⚠️ ${dueDisp.toLocaleString()} ৳</span>` : (refundDisp > 0 ? `<span class="soft-badge soft-green">↩️ ফেরত ${refundDisp.toLocaleString()} ৳</span>` : `<span class="text-muted">0 ৳</span>`)}</td>
            <td>${dueDisp > 0 ? `<span class="soft-badge soft-red">⚠️ বাকি</span>` : `<span class="soft-badge soft-green">✓ পরিশোধিত</span>`}</td>
            <td class="text-end">
                <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="openDischargeVoucherModal('${d.disNo}')">🖨️ ভাউচার</button>
                ${(typeof currentUserRole !== 'undefined' && currentUserRole === 'admin') ? `<button type="button" class="btn btn-sm btn-light border py-0 px-2 ms-1" title="বিলের ছাড় ঠিক করুন" onclick="askEditDischargeBill('${d.disNo}')">✏️ এডিট</button> <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2 ms-1" title="ডিসচার্জ বিল মুছুন" onclick="askDeleteDischargeBill('${d.disNo}')">🗑️ ডিলিট</button>` : ''}
            </td>
        </tr>
    `}).join('');

    renderLabTestDropdown();
    renderLabCatalogManage();
    renderExpenseCategoryDropdowns();
    renderSalaryPositionDropdown();
    renderLabA4Sheet();
    renderPharmA4Sheet();
    renderSerialRxMedicines();
    renderUserManagement();
    renderAuditLog();
    // v5.3.17: সর্বোচ্চ ছাড়ের ইনপুটে সেভ করা মান দেখানো।
    if (typeof erpGetMaxDiscountPercent === 'function') {
        var mdInp = document.getElementById('max-discount-input');
        if (mdInp) mdInp.value = erpGetMaxDiscountPercent();
    }
    // v5.3.22: ডিসচার্জ ছাড়ের সীমার ইনপুটেও সেভ করা মান দেখানো।
    if (typeof erpGetMaxDischargeDiscountTk === 'function') {
        var ddInp = document.getElementById('max-discharge-discount-input');
        if (ddInp) ddInp.value = erpGetMaxDischargeDiscountTk();
    }
    if (document.getElementById('history-timeline')) renderPatientHistory();
    if (document.getElementById('report-hub-body')) renderReportHub(); // v5.3.28: রিপোর্ট হাব

    // ডাক্তার কমিশন টেবিল
    let dateFilteredTotalPatients = 0;
    document.getElementById('doc-ledger-body').innerHTML = doctors.map(d => {
        const patsOnDate = getDocPatientsForDate(d, selectedDocDate);
        dateFilteredTotalPatients += patsOnDate;
        const clinicCut = d.fee - d.docShare;
        const totalCollected = patsOnDate * d.fee;
        const docTotalPayable = patsOnDate * d.docShare;
        const paidSoFar = doctorPayouts
            .filter(x => x.doctor === d.name && (selectedDocDate === 'ALL' || (x.date || '2026-11-19') === selectedDocDate))
            .reduce((s, x) => s + Number(x.amount), 0);
        const due = Math.max(0, docTotalPayable - paidSoFar);
        const isFullyPaid = patsOnDate > 0 && due === 0;
        return `
            <tr class="${isFullyPaid ? 'doc-row-paid' : ''}">
                <td>
                    <strong>${d.name}</strong><br>
                    <small class="text-muted">${d.spec} • ${d.room}</small>
                </td>
                <td><input type="number" class="form-control form-control-sm fw-semibold" value="${d.fee}" onchange="updateDocRateField(${d.id}, 'fee', this.value)"></td>
                <td><input type="number" class="form-control form-control-sm fw-semibold" value="${d.docShare}" onchange="updateDocRateField(${d.id}, 'docShare', this.value)"></td>
                <td class="fw-semibold">${clinicCut} ৳</td>
                <td><input type="number" class="form-control form-control-sm fw-bold text-center" value="${patsOnDate}" min="0" onchange="updateDocRateField(${d.id}, 'totalPatients', this.value)"></td>
                <td class="fw-semibold num-font">${totalCollected.toLocaleString()} ৳</td>
                <td class="fw-bold num-font">${docTotalPayable.toLocaleString()} ৳</td>
                <td class="fw-bold text-success num-font">${paidSoFar.toLocaleString()} ৳</td>
                <td class="fw-bold ${due > 0 ? 'text-danger' : 'text-success'} num-font">${due > 0 ? due.toLocaleString() + ' ৳' : '0 ৳'}</td>
                <td class="text-end">
                    ${due > 0
                        ? `<button class="btn btn-sm btn-danger py-1 px-2" onclick="quickPayDocDue(${d.id})">পরিশোধ</button>`
                        : `<span class="soft-badge soft-green">✓ পরিশোধিত</span>`}
                    ${(typeof currentUserRole !== 'undefined' && currentUserRole === 'admin')
                        ? `<button class="btn btn-sm btn-outline-danger py-1 px-2 ms-1" title="ডাক্তার মুছুন" onclick="askDeleteDoctor(${d.id})">🗑️</button>`
                        : ''}
                </td>
            </tr>
        `;
    }).join('');
    document.getElementById('date-total-patients-badge').innerText = `${dateFilteredTotalPatients} জন রোগী`;

    const datePatients = patients.filter(p => selectedDocDate === 'ALL' || (p.date || '2026-11-19') === selectedDocDate);
    document.getElementById('date-wise-doc-patients-body').innerHTML = datePatients.slice().reverse().map(p => `
        <tr>
            <td><small>${erpShowDate(p.date)}</small></td>
            <td><span class="soft-badge soft-slate">${p.serial}</span></td>
            <td><strong>${p.name}</strong></td>
            <td><small>${p.doctor.split('(')[0]}</small></td>
            <td><small class="text-muted">${p.room || 'OPD'}</small></td>
        </tr>
    `).join('') || `<tr><td colspan="5" class="text-center text-muted py-3">কোনো এন্ট্রি নেই</td></tr>`;

    const datePayouts = doctorPayouts.filter(dp => selectedDocDate === 'ALL' || (dp.date || '2026-11-19') === selectedDocDate);
    document.getElementById('doc-payout-history-body').innerHTML = datePayouts.slice().reverse().map(dp => `
        <tr>
            <td><small>${erpShowDate(dp.date)}</small></td>
            <td><span class="soft-badge soft-slate">${dp.voucher}</span></td>
            <td><strong>${dp.doctor.split('(')[0]}</strong></td>
            <td><small class="text-muted">${dp.note}</small></td>
            <td class="text-end fw-bold text-success">${dp.amount.toLocaleString()} ৳</td>
        </tr>
    `).join('');

    const patOptions = patients.slice().reverse().map(p => `<option value="${p.name}|${p.age} Yrs (${p.gender})|${p.doctor}">${p.serial} — ${p.name}</option>`).join('');
    document.getElementById('rx-patient').innerHTML = patOptions;

    // ডাক্তার-ভিত্তিক সিরিয়াল বোর্ড আপডেট
    renderDocWiseSerialBoard();

    // ফোন সিরিয়াল তালিকা
    const phonePatients = patients.filter(p => p.bookingType === 'Phone' || p.serial.startsWith('PHN'));
    const phnActiveCount = phonePatients.filter(p => p.status !== 'Cancelled').length;
    const phnBadge = document.getElementById('phone-serial-count-badge');
    if (phnBadge) phnBadge.innerText = `${phnActiveCount} টি সক্রিয় সিরিয়াল`;
    const phnBody = document.getElementById('phone-serial-list-body');
    if (phnBody) {
        phnBody.innerHTML = phonePatients.slice().reverse().map(p => {
            const isCancelled = p.status === 'Cancelled';
            const refAmt = Number(p.refundAmount) || 0;
            return `
            <tr class="${isCancelled ? 'table-danger text-muted' : ''}">
                <td><small>${erpShowDate(p.date)}</small></td>
                <td><span class="soft-badge ${isCancelled ? 'soft-red' : 'soft-amber'}">📞 ${p.serial}</span></td>
                <td><strong class="${isCancelled ? 'text-decoration-line-through' : ''}">${p.name}</strong></td>
                <td>${p.phone}</td>
                <td><small>${p.doctor.split('(')[0]}</small></td>
                <td>
                    ${isCancelled
                        ? `<span class="soft-badge soft-red">✕ বাতিল${refAmt > 0 ? ' (রিটার্ন ' + refAmt + '৳)' : ''}</span>`
                        : (p.status === 'Phone Booked'
                            ? `<span class="soft-badge soft-red">বকেয়া ${p.visitFeeDue || 700} ৳</span>`
                            : `<span class="soft-badge soft-green">পরিশোধিত (${p.paid}৳)</span>`)}
                </td>
                <td class="text-end">
                    <div class="d-inline-flex gap-1">
                        ${!isCancelled && p.status === 'Phone Booked'
                            ? `<button class="btn btn-sm btn-primary py-0 px-2" onclick="confirmPhoneSerialArrival('${p.uid}')">✓ ফি গ্রহণ</button>`
                            : ''}
                        ${!isCancelled
                            ? `<button class="btn btn-sm btn-outline-danger py-0 px-2" onclick="cancelOrRefundPatientSerial('${p.uid}')" title="সিরিয়াল বাতিল / টাকা ফেরত">${Number(p.paid) > 0 ? '💸 বাতিল ও রিফান্ড' : '✕ বাতিল'}</button>`
                            : ''}
                        <button class="btn btn-sm btn-outline-secondary py-0 px-1" onclick="deletePatientSerial('${p.uid}')" title="তালিকা থেকে মুছে ফেলুন">🗑️</button>
                    </div>
                </td>
            </tr>
        `;
        }).join('') || `<tr><td colspan="7" class="text-center text-muted py-2">কোনো অগ্রিম সিরিয়াল নেই</td></tr>`;
    }

    // সকল রোগীর হিস্ট্রি
    const masterQuery = (document.getElementById('master-patient-search')?.value || '').trim().toLowerCase();
    const sortedMasterPatients = sortWithSearchTop(
        patients.slice().reverse(),
        masterQuery,
        p => `${p.name} ${p.phone} ${p.serial} ${p.uid} ${p.doctor} ${p.room}`
    );

    const masterRowsHtml = sortedMasterPatients.map(p => {
        const isMatched = masterQuery && (`${p.name} ${p.phone} ${p.serial} ${p.uid} ${p.doctor}`).toLowerCase().includes(masterQuery);
        const activeBed = beds.find(b => b.status === 'Booked' && (b.id === p.bedId || b.patient === p.name));
        const patLabs = labReports.filter(l => (l.patientName || l.patient).toLowerCase().includes(p.name.toLowerCase()));
        const patMeds = pharmacySales.filter(s => (s.patientName || s.customer).toLowerCase().includes(p.name.toLowerCase()));
        const isCancelled = p.status === 'Cancelled';
        const refAmt = Number(p.refundAmount) || 0;

        return `
            <tr class="${isCancelled ? 'table-danger text-muted' : (isMatched ? 'table-warning' : '')}">
                <td><span class="soft-badge ${isCancelled ? 'soft-red' : 'soft-slate'}">${p.serial}</span><br><small class="text-muted">${erpShowDate(p.date)}</small></td>
                <td><strong class="${isCancelled ? 'text-decoration-line-through' : ''}">${p.name}</strong>${isCancelled ? ' <span class="soft-badge soft-red">বাতিল</span>' : ''}<br><small class="text-muted">${p.age}Y • ${p.gender} • ${p.blood || 'জানা নেই'}</small></td>
                <td>${p.phone}</td>
                <td><small>${p.doctor.split('(')[0]}</small></td>
                <td><span class="soft-badge ${activeBed ? 'soft-red' : (isCancelled ? 'soft-red' : 'soft-slate')}">${p.room || 'OPD'}</span></td>
                <td>
                    <span class="soft-badge soft-slate">🔬 ${patLabs.length}</span>
                    <span class="soft-badge soft-slate">💊 ${patMeds.length}</span>
                </td>
                <td>
                    <strong class="${isCancelled ? 'text-muted text-decoration-line-through' : 'text-success'}">${p.paid} ৳</strong>
                    ${refAmt > 0 ? `<br><small class="text-danger">রিটার্ন: −${refAmt} ৳</small>` : ''}
                    ${activeBed && ((activeBed.medicineDue || 0) + labDueForBed(activeBed.id) > 0)
                        ? `<br><small class="text-danger">বকেয়া: ${(activeBed.medicineDue || 0) + labDueForBed(activeBed.id)} ৳</small>` : ''}
                </td>
                <td class="text-end">
                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                        <button class="btn btn-sm btn-outline-info py-0 px-2" onclick="openPatientHistory('${p.uid}')">📋 হিস্টোরি</button>
                        ${activeBed
                            ? `<button class="btn btn-sm btn-danger py-0" onclick="openDischargePanel(${activeBed.id}, event)">ডিসচার্জ</button>`
                            : `<button class="btn btn-sm btn-outline-primary py-0 px-2" onclick="openOpdVoucherModal('${p.uid}')">🖨️ ভাউচার</button>
                               ${!isCancelled ? `<button class="btn btn-sm btn-outline-danger py-0 px-2" onclick="cancelOrRefundPatientSerial('${p.uid}')" title="সিরিয়াল বাতিল / টাকা ফেরত">${Number(p.paid) > 0 ? '💸 রিফান্ড' : '✕ বাতিল'}</button>` : ''}
                               <button class="btn btn-sm btn-outline-secondary py-0 px-1" onclick="deletePatientSerial('${p.uid}')" title="মুছে ফেলুন">🗑️</button>`}
                    </div>
                </td>
            </tr>
        `;
    }).join('');

    if (document.getElementById('master-patient-history-body')) {
        document.getElementById('master-patient-history-body').innerHTML = masterRowsHtml;
    }

    // v5.3.21: একীভূত পেশেন্ট হিস্ট্রি (derived view — ভর্তি / ওটি / সিরিয়াল)।
    renderUnifiedPatientHistory();

    // ড্যাশবোর্ডের সাম্প্রতিক রোগী তালিকা
    document.getElementById('recent-patients-body').innerHTML = patients.slice().reverse().slice(0, 8).map(p => {
        const activeBed = beds.find(b => b.status === 'Booked' && (b.id === p.bedId || b.patient === p.name));
        return `
            <tr>
                <td><small class="text-muted">${erpShowDate(p.date)}</small></td>
                <td><span class="soft-badge soft-slate">${p.serial}</span></td>
                <td><strong>${p.name}</strong> <small class="text-muted">(${p.age}Y)</small></td>
                <td><small>${p.doctor.split('(')[0]}</small></td>
                <td><span class="soft-badge ${activeBed ? 'soft-red' : (p.status === 'Phone Booked' ? 'soft-amber' : 'soft-blue')}">${p.room || 'OPD'}</span></td>
                <td class="fw-bold text-success num-font">${p.paid} ৳</td>
                <td class="text-end">
                    ${activeBed
                        ? `<button class="btn btn-sm btn-danger py-0 px-2" onclick="openDischargePanel(${activeBed.id}, event)">ডিসচার্জ</button>`
                        : `<button class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="openOpdVoucherModal('${p.uid}')">🖨️ ভাউচার</button>`}
                </td>
            </tr>
        `;
    }).join('');

    renderLabHistoryList();
    if (document.getElementById('pathology-reports-body')) renderPathologyList(); // v5.3.32

    if (document.getElementById('pharm-sales-history-body')) {
        document.getElementById('pharm-sales-history-body').innerHTML = pharmacySales.slice().reverse().map(s => `
            <tr style="cursor:pointer;" onclick="viewPharmMemoOnSheet('${s.bill_no}')">
                <td><span class="soft-badge ${s.isDue ? 'soft-red' : 'soft-green'}">${s.bill_no}</span></td>
                <td><small>${erpShowDate(s.date || s.dateTime)}</small></td>
                <td><small class="fw-semibold">${s.patientName || s.customer}</small></td>
                <td class="fw-bold">${s.amount} ৳</td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary py-0">ভিউ</button></td>
            </tr>
        `).join('');
    }

    renderMedicineStockTable();
    renderPosStockSummary();
    renderInventorySummary();
    renderFullStockList();
    renderOrderList();
    renderDashStockValue();

    // ক্লিন ও মিনিমাল কেবিন ম্যাপ কার্ডস
    const floorsToShow = selectedFloorFilter === 'ALL' ? ALL_FLOORS : [selectedFloorFilter];
    document.getElementById('floor-wise-visual-container').innerHTML = floorsToShow.map(flr => {
        const floorBeds = beds.filter(b => b.floor === flr);
        const freeCnt = floorBeds.filter(b => b.status === 'Free').length;
        const bookedCnt = floorBeds.filter(b => b.status === 'Booked').length;

        const cardsHtml = floorBeds.map(b => {
            const isSelected = b.id === currentSelectedCabinId && b.status === 'Free';
            const totalDue = (b.medicineDue || 0) + labDueForBed(b.id);
            return `
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="bed-box ${b.status === 'Free' ? 'bed-free' : 'bed-booked'} ${isSelected ? 'bed-selected' : ''}" onclick="onClickVisualCabinCard(${b.id}, event)">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold mb-0">${b.name}</h6>
                        <span class="soft-badge ${b.status === 'Free' ? 'soft-green' : 'soft-red'}">${b.status === 'Free' ? 'খালি' : (b.isOt ? '🔪 OT বুকড' : 'বুকড')}</span>
                    </div>

                    <div class="row g-1 mb-2" onclick="event.stopPropagation()">
                        <div class="col-7">
                            <select class="form-select form-select-sm py-0 px-2" style="font-size:12.5px;" onchange="updateCabinField(${b.id}, 'type', this.value, event)">
                                <option value="AC Cabin" ${b.type === 'AC Cabin' ? 'selected' : ''}>❄️ AC</option>
                                <option value="Non-AC Cabin" ${b.type === 'Non-AC Cabin' ? 'selected' : ''}>🌀 Non-AC</option>
                                <option value="VIP AC Cabin" ${b.type === 'VIP AC Cabin' ? 'selected' : ''}>👑 VIP AC</option>
                                <option value="ICU Bed" ${b.type === 'ICU Bed' ? 'selected' : ''}>🏥 ICU</option>
                                <option value="General Bed" ${b.type === 'General Bed' ? 'selected' : ''}>🛏️ Ward</option>
                            </select>
                        </div>
                        <div class="col-5">
                            <input type="number" class="form-control form-control-sm py-0 px-2 fw-bold text-end" style="font-size:12.5px;" value="${b.rate}" onchange="updateCabinField(${b.id}, 'rate', this.value, event)" title="ভাড়া/দিন">
                        </div>
                    </div>

                    <div class="py-1 mb-2 small">
                        ${b.status === 'Free'
                            ? `<span class="text-muted">${b.rate} ৳ / দিন</span>`
                            : `<div class="fw-bold text-dark text-truncate">👤 ${b.patient}</div>
                               ${b.isOt ? `<div class="text-danger fw-bold text-truncate">🔪 OT: ${b.otProcedure || 'Surgery'} (${b.otFee || 0}৳)</div>` : ''}
                               <small class="text-muted">অগ্রিম: ${b.advancePaid || 0}৳ ${totalDue > 0 ? `• <span class="text-danger fw-bold">বকেয়া: ${totalDue}৳</span>` : ''}</small>`}
                    </div>

                    <button type="button" class="btn btn-sm ${b.status === 'Free' ? (isSelected ? 'btn-primary' : 'btn-success') : 'btn-danger'} w-100 py-1">
                        ${b.status === 'Free' ? (isSelected ? '✓ সিলেক্টেড' : '+ ভর্তি করুন') : '💳 বিল ও ডিসচার্জ'}
                    </button>
                </div>
            </div>
        `}).join('');

        return `
            <div class="floor-section-card">
                <div class="floor-banner">
                    <span class="fw-bold">🏢 ${FLOOR_BN[flr] || flr} <small class="text-muted fw-normal">(${flr})</small></span>
                    <div class="d-flex gap-2">
                        <span class="soft-badge soft-green">খালি ${freeCnt}</span>
                        <span class="soft-badge soft-red">বুকড ${bookedCnt}</span>
                    </div>
                </div>
                <div class="p-3">
                    <div class="row g-3">${cardsHtml}</div>
                </div>
            </div>
        `;
    }).join('');

    renderPosCart();
    renderSalaryPayStaffOptions();
    renderSalaryReport();
}

let selectedWaitlistDoctor = 'ALL';

function setDocWaitlistFilter(docName) {
    selectedWaitlistDoctor = docName;
    renderDocSerialWaitlist();
}

function togglePatientWaitDone(uid) {
    const p = patients.find(x => x.uid === uid);
    if (!p || p.status === 'Cancelled') return;
    p.waitDone = !p.waitDone;
    saveState();
}

function getAllSerialDoctorsForDate(targetDate) {
    const map = {};
    const list = [];
    doctors.forEach(d => {
        map[d.name] = true;
        list.push({ name: d.name, fee: d.fee, isCustom: false });
    });
    patients.forEach(p => {
        if ((p.date || '') === targetDate && p.doctor && !map[p.doctor]) {
            map[p.doctor] = true;
            list.push({ name: p.doctor, fee: Number(p.paid) || Number(p.visitFeeDue) || 0, isCustom: true });
        }
    });
    return list;
}

function renderDocWiseSerialBoard() {
    const board = document.getElementById('doc-wise-serial-board');
    if (!board) return;
    const targetDate = (document.getElementById('p-date') || {}).value || erpTodayStr();
    const dateBadge = document.getElementById('doc-serial-board-date-badge');
    if (dateBadge) dateBadge.innerText = `তারিখ: ${erpShowDate(targetDate)}`;
    const selDoc = (document.getElementById('p-doctor') || {}).value || '';
    const allDocs = getAllSerialDoctorsForDate(targetDate);

    board.innerHTML = allDocs.map(d => {
        const docSerials = patients.filter(p =>
            p.doctor === d.name &&
            (p.date || '') === targetDate &&
            p.bookingType !== 'Cabin Admit'
        );
        const activeCnt = docSerials.filter(p => p.status !== 'Cancelled').length;
        const cancelCnt = docSerials.filter(p => p.status === 'Cancelled').length;
        const nextNo = docSerials.length + 1;
        const isSel = selDoc === d.name || selectedWaitlistDoctor === d.name;
        const shortName = d.name.split('(')[0].trim();
        const dept = (d.name.match(/\(([^)]+)\)/) || [])[1] || (d.isCustom ? 'কাস্টম ডাক্তার' : '');

        return `
            <div class="col-6 col-md-4 col-lg-3">
                <div class="p-2 rounded-3 border h-100 ${isSel ? 'border-primary bg-primary-subtle' : 'bg-light'}" style="cursor:pointer; transition:all .15s;" onclick="selectDoctorFromSerialBoard('${d.name.replace(/'/g, "\\'")}', ${d.isCustom ? 'true' : 'false'})">
                    <div class="d-flex justify-content-between align-items-start gap-1">
                        <div class="min-w-0">
                            <div class="fw-bold small text-truncate" title="${d.name}">${shortName}</div>
                            ${dept ? `<div class="text-muted text-truncate" style="font-size:11px;">${dept}</div>` : ''}
                        </div>
                        <span class="badge ${activeCnt > 0 ? 'bg-primary' : 'bg-secondary'} rounded-pill">${activeCnt}</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center mt-2 pt-1 border-top" style="font-size:11px;">
                        <span class="text-muted">পরবর্তী: <strong class="text-dark">#${nextNo}</strong></span>
                        ${cancelCnt > 0 ? `<span class="text-danger fw-semibold">বাতিল: ${cancelCnt}</span>` : `<span class="text-success">${d.fee ? 'ফি: ' + d.fee + '৳' : 'কাস্টম'}</span>`}
                    </div>
                </div>
            </div>
        `;
    }).join('');

    renderDocSerialWaitlist();
}

function renderDocSerialWaitlist() {
    const pillsEl = document.getElementById('doc-waitlist-pills');
    const contEl = document.getElementById('doc-serial-waitlist-container');
    const cntEl = document.getElementById('doc-waitlist-count-badge');
    if (!pillsEl || !contEl) return;

    const targetDate = (document.getElementById('p-date') || {}).value || erpTodayStr();
    const allDocs = getAllSerialDoctorsForDate(targetDate);
    const dayPatients = patients.filter(p => (p.date || '') === targetDate && p.bookingType !== 'Cabin Admit');

    if (selectedWaitlistDoctor !== 'ALL' && !allDocs.some(d => d.name === selectedWaitlistDoctor)) {
        selectedWaitlistDoctor = 'ALL';
    }

    const activeTotal = dayPatients.filter(p => p.status !== 'Cancelled').length;
    if (cntEl) cntEl.innerText = `${activeTotal} জন সক্রিয়`;

    pillsEl.innerHTML = `<button type="button" class="btn btn-sm ${selectedWaitlistDoctor === 'ALL' ? 'btn-primary' : 'btn-outline-secondary'} py-0 px-2" onclick="setDocWaitlistFilter('ALL')">সব ডাক্তার (${activeTotal})</button>`
        + allDocs.map(d => {
            const cnt = dayPatients.filter(p => p.doctor === d.name && p.status !== 'Cancelled').length;
            const shortName = d.name.split('(')[0].trim();
            const isAct = selectedWaitlistDoctor === d.name;
            return `<button type="button" class="btn btn-sm ${isAct ? 'btn-primary' : 'btn-outline-secondary'} py-0 px-2" onclick="setDocWaitlistFilter('${d.name.replace(/'/g, "\\'")}')">${shortName} (${cnt})</button>`;
        }).join('');

    const docsToRender = selectedWaitlistDoctor === 'ALL'
        ? allDocs.filter(d => dayPatients.some(p => p.doctor === d.name))
        : allDocs.filter(d => d.name === selectedWaitlistDoctor);

    if (!docsToRender.length) {
        contEl.innerHTML = `<div class="text-center text-muted small py-3 border rounded-3 bg-light">এই তারিখে কোনো সিরিয়াল ওয়েটিং লিস্ট নেই</div>`;
        return;
    }

    contEl.innerHTML = docsToRender.map(d => {
        const list = dayPatients
            .filter(p => p.doctor === d.name)
            .slice()
            .sort((a, b) => (Number(a.docSerialNo) || 0) - (Number(b.docSerialNo) || 0));
        const activeCnt = list.filter(p => p.status !== 'Cancelled').length;
        const waitCnt = list.filter(p => p.status !== 'Cancelled' && !p.waitDone).length;

        const rowsHtml = list.map((p, idx) => {
            const isCancelled = p.status === 'Cancelled';
            const isOt = p.bookingType === 'OT Patient Admitted' || (p.serial || '').startsWith('OT-');
            const isPhone = p.bookingType === 'Phone' || (p.serial || '').startsWith('PHN-');
            const serialNum = p.docSerialNo || (idx + 1);
            const typeBadge = isOt
                ? `<span class="soft-badge soft-red">🔪 OT</span>`
                : (isPhone ? `<span class="soft-badge soft-amber">📞 ফোন</span>` : `<span class="soft-badge soft-blue">OPD</span>`);
            const statusBadge = isCancelled
                ? `<span class="soft-badge soft-red">✕ বাতিল</span>`
                : (p.waitDone
                    ? `<span class="soft-badge soft-green">✓ দেখা সম্পন্ন</span>`
                    : `<span class="soft-badge soft-amber">⏳ অপেক্ষমাণ</span>`);
            return `
                <tr class="${isCancelled ? 'table-danger text-muted' : (p.waitDone ? 'table-success' : '')}">
                    <td><span class="badge ${isCancelled ? 'bg-danger' : (p.waitDone ? 'bg-success' : 'bg-primary')} rounded-pill">#${serialNum}</span> <small class="text-muted">${p.serial}</small></td>
                    <td><strong class="${isCancelled ? 'text-decoration-line-through' : ''}">${p.name}</strong> <small class="text-muted">(${p.age || '-'}Y)</small></td>
                    <td><small>${p.phone || '—'}</small></td>
                    <td>${typeBadge}</td>
                    <td>${statusBadge}</td>
                    <td class="text-end">
                        <div class="d-inline-flex gap-1">
                            ${!isCancelled ? `<button type="button" class="btn btn-sm ${p.waitDone ? 'btn-outline-secondary' : 'btn-outline-success'} py-0 px-2" onclick="togglePatientWaitDone('${p.uid}')">${p.waitDone ? '↩ অপেক্ষমাণ' : '✓ সম্পন্ন'}</button>` : ''}
                            ${!isCancelled ? `<button type="button" class="btn btn-sm btn-outline-danger py-0 px-2" onclick="cancelOrRefundPatientSerial('${p.uid}')">${Number(p.paid) > 0 ? '💸 রিফান্ড' : '✕ বাতিল'}</button>` : ''}
                            <button type="button" class="btn btn-sm btn-outline-primary py-0 px-1" onclick="openOpdVoucherModal('${p.uid}')" title="ভাউচার">🖨️</button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('') || `<tr><td colspan="6" class="text-center text-muted py-2">এই ডাক্তারের কোনো সিরিয়াল নেই</td></tr>`;

        return `
            <div class="border rounded-3 overflow-hidden">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 px-3 py-2 bg-light border-bottom">
                    <div>
                        <strong class="text-primary">🩺 ${d.name}</strong>
                        ${d.isCustom ? '<span class="soft-badge soft-amber ms-1">কাস্টম</span>' : ''}
                    </div>
                    <div class="d-flex gap-1">
                        <span class="soft-badge soft-amber">অপেক্ষমাণ: ${waitCnt}</span>
                        <span class="soft-badge soft-blue">মোট সক্রিয়: ${activeCnt}</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0 small">
                        <thead>
                            <tr><th>সিরিয়াল</th><th>রোগী</th><th>মোবাইল</th><th>ধরন</th><th>অবস্থা</th><th class="text-end">অ্যাকশন</th></tr>
                        </thead>
                        <tbody>${rowsHtml}</tbody>
                    </table>
                </div>
            </div>
        `;
    }).join('');
}

function selectDoctorFromSerialBoard(docName, isCustom) {
    const sel = document.getElementById('p-doctor');
    const customWrap = document.getElementById('p-custom-doctor-wrap');
    const customInp = document.getElementById('p-custom-doctor');
    selectedWaitlistDoctor = docName;
    if (sel) {
        if (isCustom || !doctors.some(d => d.name === docName)) {
            sel.value = '__CUSTOM__';
            if (customWrap) customWrap.style.display = '';
            if (customInp) { customInp.required = true; customInp.value = docName; }
        } else {
            sel.value = docName;
            updateDocFee();
        }
        renderDocWiseSerialBoard();
    }
}

function cancelOrRefundPatientSerial(uid) {
    const p = patients.find(x => x.uid === uid);
    if (!p || p.status === 'Cancelled') return;
    const paidAmt = Number(p.paid) || 0;
    const nowTime = erpTodayStr() + ' ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });

    if (paidAmt > 0) {
        // v5.3.17: জমা টাকা ফেরত (রিফান্ড) শুধু অ্যাডমিন দিতে পারে (H4)।
        if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') {
            document.getElementById('patient-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ জমা টাকা ফেরত শুধু অ্যাডমিন দিতে পারে।</div>`;
            return;
        }
        if (!confirm(`রোগী "${p.name}" (টোকেন: ${p.serial})-এর সিরিয়াল বাতিল করে জমা টাকা ${paidAmt.toLocaleString()} ৳ ফেরত (রিফান্ড) দেবেন?`)) return;
        p.originalPaid = paidAmt;
        p.refundAmount = paidAmt;
        p.refundMethod = p.method || 'Cash';
        p.paid = 0;
        p.visitFeeDue = 0;
        p.status = 'Cancelled';
        p.cancelledAt = nowTime;
        saveState();
        erpAddAuditLog('সিরিয়াল রিফান্ড', p.name + ' (' + p.serial + ') — ' + paidAmt + ' ৳');
        document.getElementById('patient-alert').innerHTML = `<div class="alert alert-warning py-2 small">💸 <strong>${p.name}</strong> (${p.serial})-এর সিরিয়াল বাতিল করে <strong>${paidAmt.toLocaleString()} ৳</strong> (${p.refundMethod}) রিফান্ড করা হয়েছে।</div>`;
    } else {
        if (!confirm(`রোগী "${p.name}" (টোকেন: ${p.serial})-এর সিরিয়াল বাতিল করবেন?`)) return;
        p.visitFeeDue = 0;
        p.status = 'Cancelled';
        p.cancelledAt = nowTime;
        saveState();
        document.getElementById('patient-alert').innerHTML = `<div class="alert alert-warning py-2 small">✕ <strong>${p.name}</strong> (${p.serial})-এর সিরিয়াল বাতিল করা হয়েছে।</div>`;
    }
}

function deletePatientSerial(uid) {
    // v5.3.17: সিরিয়াল ডিলিট শুধু অ্যাডমিন করতে পারে (H3)।
    if (typeof currentUserRole !== 'undefined' && currentUserRole !== 'admin') return;
    const idx = patients.findIndex(x => x.uid === uid);
    if (idx < 0) return;
    const p = patients[idx];
    if (!confirm(`রোগী "${p.name}" (${p.serial}) তালিকা থেকে সম্পূর্ণ মুছে ফেলবেন?`)) return;
    erpAddAuditLog('সিরিয়াল ডিলিট', p.name + ' (' + p.serial + ')');
    patients.splice(idx, 1);
    saveState();
    document.getElementById('patient-alert').innerHTML = `<div class="alert alert-secondary py-2 small">🗑️ <strong>${p.name}</strong> (${p.serial}) তালিকা থেকে মুছে ফেলা হয়েছে।</div>`;
}

function addOpdPatient(e) {
    e.preventDefault();
    const visitDate = document.getElementById('p-date').value || erpTodayStr();
    const patName = document.getElementById('p-name').value.trim();
    const bookingMode = document.getElementById('p-booking-mode')?.value || 'Walk-in';
    const isPhoneBooking = bookingMode === 'Phone' || document.getElementById('p-method').value.includes('Phone Booking');
    const rawDocSel = document.getElementById('p-doctor').value;
    const isCustomDoc = rawDocSel === '__CUSTOM__';
    const docName = isCustomDoc
        ? (document.getElementById('p-custom-doctor')?.value || '').trim()
        : rawDocSel;
    if (!docName) {
        document.getElementById('patient-alert').innerHTML = `<div class="alert alert-danger py-2 small">অনুগ্রহ করে ডাক্তারের নাম লিখুন।</div>`;
        return;
    }
    const docDayCount = patients.filter(p =>
        p.doctor === docName &&
        (p.date || '') === visitDate &&
        p.bookingType !== 'Cabin Admit'
    ).length;
    const docSerialNo = docDayCount + 1;
    const serial = (isPhoneBooking ? 'PHN-' : 'OPD-') + docSerialNo;
    const uid = 'P-' + Math.floor(10000 + Math.random() * 90000);
    const invoice = 'INV-' + Math.floor(100 + Math.random() * 900);
    const rawFee = Math.max(0, Number(document.getElementById('p-doc-fee').value) - Number(document.getElementById('p-discount').value));
    const paidNow = isPhoneBooking ? 0 : rawFee;

    patients.push({
        date: visitDate,
        serial, docSerialNo, uid,
        name: patName,
        phone: document.getElementById('p-phone').value,
        age: document.getElementById('p-age').value,
        gender: document.getElementById('p-gender').value,
        blood: document.getElementById('p-blood').value,
        doctor: docName,
        room: isPhoneBooking ? 'ফোন সিরিয়াল' : 'OPD ভিজিট',
        bedId: null,
        status: isPhoneBooking ? 'Phone Booked' : 'OPD',
        bookingType: isPhoneBooking ? 'Phone' : 'Walk-in',
        waitDone: false,
        invoice,
        method: document.getElementById('p-method').value,
        paid: paidNow,
        fee: Number(document.getElementById('p-doc-fee').value) || 0,
        discount: Math.max(0, Number(document.getElementById('p-discount').value) || 0),
        visitFeeDue: isPhoneBooking ? rawFee : 0
    });
    saveState();
    document.getElementById('patient-alert').innerHTML = isPhoneBooking
        ? `<div class="alert alert-warning py-2 small d-flex justify-content-between align-items-center"><span>📞 ফোন সিরিয়াল বুকিং সম্পন্ন — ${docName.split('(')[0].trim()} • সিরিয়াল: <strong>${serial}</strong></span><button type="button" class="btn btn-sm btn-dark py-0" onclick="openOpdVoucherModal('${uid}')">🖨️ টোকেন প্রিন্ট</button></div>`
        : `<div class="alert alert-success py-2 small d-flex justify-content-between align-items-center"><span>✓ রোগী নিবন্ধিত — ${docName.split('(')[0].trim()} • সিরিয়াল: <strong>${serial}</strong> (${paidNow} ৳)</span><button type="button" class="btn btn-sm btn-success py-0" onclick="openOpdVoucherModal('${uid}')">🖨️ ভাউচার প্রিন্ট</button></div>`;
    e.target.reset();
    document.getElementById('p-date').value = visitDate;
    document.getElementById('p-doctor').value = isCustomDoc ? '__CUSTOM__' : docName;
    if (isCustomDoc && document.getElementById('p-custom-doctor')) {
        document.getElementById('p-custom-doctor').value = docName;
    }
    setOpdBookingMode(bookingMode);
    updateDocFee();
    renderDocWiseSerialBoard();
}

function openOpdVoucherModal(uid) {
    const p = patients.find(x => x.uid === uid) || patients[patients.length - 1];
    if (!p) return;
    applyClinicBrandUI();
    document.getElementById('ov-token-no').innerText = `টোকেন: ${p.serial} (${p.uid})`;
    document.getElementById('ov-date').innerText = `তারিখ: ${erpShowDate(p.date)}`;
    document.getElementById('ov-name').innerText = p.name;
    document.getElementById('ov-phone').innerText = p.phone || '-';
    document.getElementById('ov-age').innerText = `${p.age} বছর (${p.gender || 'Male'})`;
    document.getElementById('ov-doctor').innerText = p.doctor;
    document.getElementById('ov-method').innerText = p.method || 'Cash';
    const ovDisc = Number(p.discount) || 0;
    const ovFee = Number(p.fee) || Number(p.paid) || 0;
    const ovDiscRow = document.getElementById('ov-discount-row');
    const ovNetRow = document.getElementById('ov-net-row');
    if (ovDisc > 0) {
        document.getElementById('ov-amount').innerText = ovFee.toLocaleString();
        document.getElementById('ov-discount').innerText = ovDisc.toLocaleString();
        document.getElementById('ov-net-amount').innerText = Number(p.paid || 0).toLocaleString();
        document.getElementById('ov-net-method').innerText = p.method || 'Cash';
        if (ovDiscRow) ovDiscRow.style.display = '';
        if (ovNetRow) ovNetRow.style.display = '';
    } else {
        document.getElementById('ov-amount').innerText = Number(p.paid || 0).toLocaleString();
        if (ovDiscRow) ovDiscRow.style.display = 'none';
        if (ovNetRow) ovNetRow.style.display = 'none';
    }
    const stEl = document.getElementById('ov-status-stamp');
    if (stEl) {
        stEl.innerText = p.status === 'Cancelled'
            ? `✕ বাতিল${p.refundAmount ? ' / রিটার্ন (−' + p.refundAmount + '৳)' : ''}`
            : (p.status === 'Phone Booked' ? `📞 ফোন বুকিং (বকেয়া: ${p.visitFeeDue || 0}৳)` : '✓ পরিশোধিত ভাউচার');
    }
    document.getElementById('opd-voucher-modal').style.display = 'flex';
}

function closeOpdVoucherModal() {
    document.getElementById('opd-voucher-modal').style.display = 'none';
}

function printOpdVoucher() {
    document.body.classList.add('printing-opd-voucher');
    window.print();
    setTimeout(() => {
        document.body.classList.remove('printing-opd-voucher');
    }, 300);
}

function generatePrescription(e) {
    if (e) e.preventDefault();
    const patVal = document.getElementById('rx-patient')?.value || '';
    const patParts = patVal.split('|');
    document.getElementById('view-rx-name').innerText = patParts[0] || 'Patient';
    document.getElementById('view-rx-age').innerText = patParts[1] || '';
    document.getElementById('view-rx-doc').innerText = patParts[2] || 'Dr. Mahmudul Hasan';
    document.getElementById('view-rx-bp').innerText = document.getElementById('rx-bp').value;
    document.getElementById('view-rx-weight').innerText = document.getElementById('rx-weight').value;
    document.getElementById('view-rx-temp').innerText = document.getElementById('rx-temp').value;
    document.getElementById('view-rx-diag').innerText = document.getElementById('rx-diag').value;
    var viewRxDate = document.getElementById('view-rx-date');
    if (viewRxDate) viewRxDate.innerText = erpShowDate((document.getElementById('rx-date') || {}).value || erpTodayStr());
    document.getElementById('view-rx-tests').innerText = document.getElementById('rx-tests').value;
    renderSerialRxMedicines();
    // v5.3: প্রেসক্রিপশন সংরক্ষণ (শুধু ফর্ম সাবমিটে — টাইপ/প্রিভিউতে নয়) — পেশেন্ট হিস্টোরিতে দেখাবে, সার্ভারে সিঙ্ক হয়
    if (e) {
        try {
            var rxName = (patParts[0] || '').trim();
            var rxMedsCopy = (rxSerialMedicines || []).map(function (m) { return { type: m.type, name: m.name, dose: m.dose, meal: m.meal, days: m.days }; });
            if (rxName && rxMedsCopy.length) {
                var rxToday = (document.getElementById('rx-date') || {}).value || erpTodayStr();
                var rxTime = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                var rxRec = {
                    id: 'RX-' + Math.floor(1000 + Math.random() * 9000),
                    date: rxToday, dateTime: rxToday + ' ' + rxTime,
                    patientName: rxName, phone: (patients.find(function (p) { return p.name === rxName; }) || {}).phone || '',
                    age: patParts[1] || '', doctor: patParts[2] || 'Dr. Mahmudul Hasan',
                    bp: document.getElementById('rx-bp').value, weight: document.getElementById('rx-weight').value,
                    temp: document.getElementById('rx-temp').value, diagnosis: document.getElementById('rx-diag').value,
                    tests: document.getElementById('rx-tests').value, medicines: rxMedsCopy
                };
                var lastRx = prescriptions[prescriptions.length - 1];
                var rxKey = function (r) { return JSON.stringify([r.patientName, r.date, r.doctor, r.bp, r.weight, r.temp, r.diagnosis, r.tests, r.medicines]); };
                if (!lastRx || rxKey(lastRx) !== rxKey(rxRec)) { prescriptions.push(rxRec); saveState(); }
            }
        } catch (eRx) {}
    }
}

function addMedicine(e) {
    e.preventDefault();
    const stripsPerBox = Number(document.getElementById('m-strips-per-box').value) || 0;
    const pricePerPiece = Number(document.getElementById('m-price-per-piece').value) || 0;
    const pricePerStrip = Number(document.getElementById('m-price').value) || 0;
    const lowLimitRaw = Number(document.getElementById('m-low-limit').value);
    const barcode = document.getElementById('m-barcode').value.trim();
    const name = document.getElementById('m-name').value.trim();
    const stockQtyRaw = Number(document.getElementById('m-stock').value) || 0;
    const stockUnitEl = document.getElementById('m-stock-unit');
    const stockUnit = stockUnitEl ? stockUnitEl.value : 'strip';
    const expiry = document.getElementById('m-expiry').value;
    const existing = medicines.find(m => (barcode && String(m.barcode || '').trim() === barcode) || String(m.name || '').trim().toLowerCase() === name.toLowerCase());
    // v5.3.17: ওষুধের দাম শুধু অ্যাডমিন ঠিক করতে পারে (H6) — ফার্মেসি শুধু
    // আগের ওষুধের স্টক বাড়াতে পারে, নতুন ওষুধ (দামসহ) যোগ করতে পারে না।
    if (currentUserRole !== 'admin' && currentUserRole !== 'pharmacy') return;
    if (currentUserRole === 'pharmacy' && !existing) {
        document.getElementById('inv-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ নতুন ওষুধ (দামসহ) শুধু অ্যাডমিন যোগ করতে পারে।</div>`;
        return;
    }
    if (pricePerStrip < 0 || pricePerPiece < 0) {
        document.getElementById('inv-alert').innerHTML = `<div class="alert alert-danger py-2 small">✕ দাম ০-এর কম হতে পারে না।</div>`;
        return;
    }
    // v5.3.6: বক্সে দিলে পাতায় রূপান্তর — এক বক্সে কয় পাতা জানা না থাকলে কিছু সেভ হবে না।
    let stockQty = stockQtyRaw;
    let stockConvText = '';
    if (stockUnit === 'box') {
        const spbEff = stripsPerBox > 0 ? stripsPerBox : (existing ? (Number(existing.stripsPerBox) || 0) : 0);
        if (spbEff <= 0) {
            document.getElementById('inv-alert').innerHTML = `<div class="alert alert-danger py-2 small">⚠ এক বক্সে কয় পাতা জানা নেই — "এক বক্সে কয় পাতা" ঘরে সংখ্যা দিন, নয়তো পাতা হিসেবে দিন।</div>`;
            return;
        }
        stockQty = stockQtyRaw * spbEff;
        stockConvText = ` (${stockQtyRaw} বক্স = ${stockQty} পাতা)`;
    }
    if (existing) {
        // একই ওষুধ আগেই আছে — নতুন রো নয়, আগের স্টকের সাথে যোগ হবে।
        // পাতা/বক্স ও সতর্ক-সীমা আগেরটাই থাকবে; মেয়াদ নতুনটা বসবে, দাম বদলাবে শুধু অ্যাডমিন।
        existing.stock = Number(existing.stock || 0) + stockQty;
        if (currentUserRole === 'admin') existing.price = pricePerStrip;
        if (expiry) existing.expiry = expiry;
        normalizeMedicine(existing);
        saveState();
        renderAll();
        document.getElementById('inv-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ ${existing.name}: +${stockQty} পাতা${stockConvText} যোগ হয়েছে (মোট: ${existing.stock})।</div>`;
    } else {
        medicines.push(normalizeMedicine({
            id: Date.now(),
            barcode: barcode,
            name: name,
            generic: document.getElementById('m-generic').value,
            company: document.getElementById('m-company').value,
            price: pricePerStrip,
            stripsPerBox: stripsPerBox,
            pricePerPiece: pricePerPiece,
            boxTotal: (stripsPerBox > 0 && pricePerStrip > 0) ? +(stripsPerBox * pricePerStrip).toFixed(2) : 0,
            stock: stockQty,
            lowStockLimit: (isNaN(lowLimitRaw) ? 10 : lowLimitRaw),
            expiry: expiry
        }));
        saveState();
        renderAll();
        document.getElementById('inv-alert').innerHTML = `<div class="alert alert-success py-2 small">✓ নতুন ওষুধ স্টকে যুক্ত হয়েছে।${stockConvText ? ' (' + stockQtyRaw + ' বক্স = ' + stockQty + ' পাতা)' : ''}</div>`;
    }
    e.target.reset();
    updateMedBoxTotal();
}

// ---- v5.3: পেশেন্ট হিস্টোরি (একজন রোগীর সব রেকর্ড এক জায়গায়, তারিখ অনুযায়ী) ----
// মিলের নিয়ম: ফোন নম্বর থাকলে ফোন দিয়ে মেলে (একই নাম, আলাদা ফোন = আলাদা রোগী);
// ফোন না থাকলে নাম দিয়ে মেলে। সব তথ্য একই erp_* স্টেট থেকে আসে — সার্ভারে সিঙ্ক হয়, অন্য ডিভাইসেও দেখা যায়।
let currentHistoryUid = null;
function normPhone(p) {
    var d = String(p || '').replace(/\D/g, '');
    if (d.length === 13 && d.indexOf('880') === 0) d = '0' + d.slice(3);
    if (d.length === 12 && d.indexOf('88') === 0) d = '0' + d.slice(2);
    return d;
}
function normName(n) { return String(n || '').trim().toLowerCase().replace(/\s+/g, ' '); }
function historyRecordName(r) {
    var n = r.patientName || r.patient || r.customer || '';
    return String(n).replace(/\s*\[[^\]]*\]\s*$/, '').trim();
}
function historyMatch(rec, patient) {
    if (!rec || !patient) return false;
    var rp = normPhone(rec.phone);
    var pp = normPhone(patient.phone);
    if (rp && pp) return rp === pp; // ফোন থাকলে ফোনই চূড়ান্ত — নাম এক হলেও আলাদা ফোন মিলবে না
    if (rp && !pp) return false;
    return !!normName(patient.name) && normName(historyRecordName(rec)) === normName(patient.name);
}
function historyDateStr(s) {
    var m = String(s || '').match(/(\d{4}-\d{2}-\d{2})/);
    return m ? m[1] : '';
}
// ---- v5.3.28: পেশেন্ট হিস্ট্রি গেট ----
// নিয়ম: রোগীর হিস্ট্রি পেশেন্ট হিস্ট্রিতে আসবে শুধু ডিসচার্জ হয়ে "সব কাজ সম্পূর্ণ"
// হলে। "সব কাজ সম্পূর্ণ" = (ক) তার নামে dischargedHistory-তে একটি রেকর্ড আছে +
// (খ) তার কোনো ল্যাব বকেয়া নেই (labMemoDue দিয়ে হিসাব, বকেয়া তালিকার মতোই)।
// দুটো শর্তের একটাও না মিললে তার কিছুই হিস্ট্রিতে আসবে না — সিরিয়াল, ভর্তি,
// ল্যাব, ফার্মেসি, প্রেসক্রিপশন কিছুই না; খোঁজেও পাওয়া যাবে না। সিরিয়াল তালিকা,
// ভর্তি রোগীর তালিকা আর ডিসচার্জ হিস্ট্রি (রিলিজ হওয়া রোগীদের তালিকা) অপরিবর্তিত।
// একই নিয়ম এই ট্যাবের একীভূত টেবিলেও (erpUnifiedHistoryRows) চলে।
// সতর্কতা: শুধু OPD/সিরিয়ালের রোগীর (কখনো ভর্তি হননি) কোনো ডিসচার্জ রেকর্ড
// থাকে না — তাই এই নিয়মে তারাও হিস্ট্রিতে আসবেন না; ইউজার চাইলে সংশোধন করবেন।
function erpHistoryGateMatch(rec, patient) {
    // historyMatch-এর মতো, তবে রোগীর দিকে ফোন না থাকলে (ডিসচার্জ-শুধু সারি)
    // নামেই মিল ধরা হয় — ফোন থাকলে ফোনই চূড়ান্ত।
    var rp = normPhone(rec.phone);
    var pp = normPhone(patient.phone);
    if (rp && pp) return rp === pp;
    return !!normName(patient.name) && normName(historyRecordName(rec)) === normName(patient.name);
}
function erpHistoryGateOpen(patient) {
    if (!patient) return false;
    var dis = (typeof dischargedHistory !== 'undefined' ? dischargedHistory : []) || [];
    var hasDis = dis.some(function (d) { return d && erpHistoryGateMatch({ patientName: d.patient, phone: d.phone }, patient); });
    if (!hasDis) return false;
    var labs = (typeof labReports !== 'undefined' ? labReports : []) || [];
    var due = 0;
    labs.forEach(function (l) { if (l && erpHistoryGateMatch(l, patient)) due += labMemoDue(l); });
    return due <= 0;
}
function patientHistory(patient) {
    if (!patient || !erpHistoryGateOpen(patient)) return []; // v5.3.28: ডিসচার্জ + সব কাজ সম্পূর্ণ না হলে হিস্ট্রি নেই
    var list = [];
    function add(date, type, title, detail, amount) {
        list.push({ date: historyDateStr(date), type: type, title: title, detail: detail || '', amount: (typeof amount === 'number' ? amount : null) });
    }
    patients.forEach(function (p) {
        if (p.uid === patient.uid || historyMatch(p, patient)) add(p.date, 'সিরিয়াল', (p.serial || '') + ' • ' + (p.bookingType || 'ভিজিট'), (p.doctor || '') + ' • ' + (p.room || 'OPD'), Number(p.paid) || 0);
    });
    beds.forEach(function (b) {
        if (b.status === 'Booked' && historyMatch({ patientName: b.patient }, patient)) add(b.admitDate, 'কেবিন ভর্তি', b.name + ' (' + (b.type || '') + ')', 'ডাক্তার: ' + (b.doctor || '—') + ' • অগ্রিম ' + (Number(b.advancePaid) || 0) + ' ৳', Number(b.advancePaid) || 0);
    });
    dischargedHistory.forEach(function (d) {
        if (historyMatch({ patientName: d.patient }, patient)) add(d.date, 'ডিসচার্জ বিল', (d.disNo || '') + ' • ' + (d.cabin || ''), (d.days || 0) + ' দিন • ' + (d.method || ''), Number(d.totalCleared) || 0);
    });
    labReports.forEach(function (l) {
        if (historyMatch(l, patient)) {
            var names = (l.items && l.items.length) ? l.items.map(function (it) { return it.name; }).join(', ') : (l.test || '');
            var refNote = (Number(l.refundAmount) || 0) > 0 ? ' • রিটার্ন: −' + l.refundAmount + '৳' : '';
            add(l.dateTime, 'ল্যাব রিপোর্ট', (l.id || '') + ' • ' + names, 'রেফার: ' + (l.refDoc || '—') + refNote, Number(l.fee) || 0);
        }
    });
    pharmacySales.forEach(function (s) {
        if (historyMatch(s, patient)) {
            var names = (s.items || []).map(function (it) { return it.name + ' ×' + it.qty; }).join(', ');
            add(s.dateTime, 'ফার্মেসি কেনা', (s.bill_no || '') + ' • ' + ((s.items || []).length) + 'টি ওষুধ', names + ' • ' + (s.method || ''), Number(s.amount) || 0);
        }
    });
    (typeof prescriptions !== 'undefined' ? prescriptions : []).forEach(function (r) {
        if (historyMatch(r, patient)) {
            var names = (r.medicines || []).map(function (m) { return m.name; }).join(', ');
            add(r.dateTime || r.date, 'প্রেসক্রিপশন', (r.id || '') + ' • ' + (r.doctor || ''), (r.diagnosis ? 'রোগ: ' + r.diagnosis + ' • ' : '') + names, null);
        }
    });
    list.sort(function (a, b) { return a.date < b.date ? 1 : (a.date > b.date ? -1 : 0); });
    return list;
}
function findHistoryPatients(q) {
    var query = (q || '').trim().toLowerCase();
    if (!query) return [];
    var qPhone = normPhone(query);
    return patients.filter(function (p) {
        return normName(p.name).indexOf(query) !== -1 || (qPhone && normPhone(p.phone).indexOf(qPhone) !== -1) || String(p.serial || '').toLowerCase().indexOf(query) !== -1 || String(p.uid || '').toLowerCase().indexOf(query) !== -1;
    }).filter(function (p) { return erpHistoryGateOpen(p); }).slice(0, 8); // v5.3.28: গেট বন্ধ রোগী খোঁজে আসবে না
}
function openPatientHistory(uid) {
    var p = patients.find(function (x) { return x.uid === uid; });
    if (!p || !erpHistoryGateOpen(p)) return; // v5.3.28
    currentHistoryUid = uid;
    var inp = document.getElementById('history-search-input');
    if (inp) inp.value = p.name;
    showTab('history', 'nav-history');
    renderPatientHistory();
}
function clearHistorySearch() {
    currentHistoryUid = null;
    var inp = document.getElementById('history-search-input');
    if (inp) inp.value = '';
    renderPatientHistory();
}
function renderPatientHistory() {
    var resEl = document.getElementById('history-search-results');
    var cardEl = document.getElementById('history-patient-card');
    var tlEl = document.getElementById('history-timeline');
    if (!resEl || !cardEl || !tlEl) return;
    var q = (document.getElementById('history-search-input') || {}).value || '';
    var matches = findHistoryPatients(q);
    var sel = currentHistoryUid ? patients.find(function (x) { return x.uid === currentHistoryUid; }) : null;
    if (!sel && matches.length === 1) sel = matches[0];
    if (sel && !erpHistoryGateOpen(sel)) sel = null; // v5.3.28: গেট বন্ধ হলে নির্বাচন বাতিল (খোঁজের ফল আগেই গেট-ছাঁকা, তাই একক মিল নিরাপদ)
    resEl.innerHTML = matches.length ? matches.map(function (p) {
        return `<button type="button" class="btn btn-sm ${sel && sel.uid === p.uid ? 'btn-primary' : 'btn-outline-secondary'} me-1 mb-1" onclick="openPatientHistory('${p.uid}')">${p.name} • ${p.phone || 'ফোন নেই'} • ${p.serial}</button>`;
    }).join('') : (q.trim() ? '<small class="text-muted">কোনো রোগী পাওয়া যায়নি — নাম বা মোবাইল নম্বর লিখুন।</small>' : '<small class="text-muted">উপরে নাম বা মোবাইল নম্বর লিখে রোগী খুঁজুন।</small>');
    if (!sel) {
        cardEl.innerHTML = '<small class="text-muted">এখনো কোনো রোগী নির্বাচন করা হয়নি।</small>';
        tlEl.innerHTML = '';
        return;
    }
    var hist = patientHistory(sel);
    var total = hist.reduce(function (s, e) { return s + (e.amount || 0); }, 0);
    cardEl.innerHTML = `<div class="d-flex flex-wrap gap-3 align-items-center"><div><strong class="fs-6">${sel.name}</strong><br><small class="text-muted">${sel.phone || 'ফোন নেই'} • ${sel.age} বছর • ${sel.gender || ''} • ${sel.blood || ''}</small></div><span class="soft-badge soft-blue">${hist.length}টি রেকর্ড</span><span class="soft-badge soft-green">মোট বিল: ${total.toLocaleString()} ৳</span></div>`;
    if (!hist.length) {
        tlEl.innerHTML = '<div class="text-center text-muted py-4">এই রোগীর কোনো হিস্টোরি পাওয়া যায়নি।</div>';
        return;
    }
    tlEl.innerHTML = `<table class="table table-sm align-middle mb-0 small"><thead><tr><th>তারিখ</th><th>ধরন</th><th>বিবরণ</th><th class="text-end">টাকা</th></tr></thead><tbody>` + hist.map(function (e) {
        return `<tr><td><small>${erpShowDate(e.date)}</small></td><td><span class="soft-badge soft-slate">${e.type}</span></td><td><strong>${e.title}</strong><br><small class="text-muted">${e.detail}</small></td><td class="text-end fw-bold">${e.amount === null ? '—' : e.amount.toLocaleString() + ' ৳'}</td></tr>`;
    }).join('') + '</tbody></table>';
}

// ---- v5.3.21: একীভূত পেশেন্ট হিস্ট্রি (সব রোগীর ভর্তি / ওটি / সিরিয়াল — এক টেবিলে) ----
// Derived view: patients + dischargedHistory থেকেই বানানো হয় — আলাদা তালিকা নেই,
// নতুন save নেই, seed নেই। All Reset-এ নিচের তালিকাগুলো খালি হলেই এটা নিজে থেকে খালি হবে।
// OT: PHP অ্যাপেই আসল OT ভর্তি আছে (serial OT-, isOt, otProcedure) — শুধু preview.html-এর
// ডেমো নয়; তাই ওটি রেকর্ড থাকলে ধরন 'ওটি' হিসেবে নিজে থেকে আসবে।
function erpUnifiedNormPhone(v) {
    var d = String(v == null ? '' : v).replace(/[০-৯]/g, function (ch) { return '০১২৩৪৫৬৭৮৯'.indexOf(ch); }).replace(/\D/g, '');
    if (d.length === 13 && d.indexOf('880') === 0) d = '0' + d.slice(3);
    if (d.length === 12 && d.indexOf('88') === 0) d = '0' + d.slice(2);
    return d;
}
function erpDocShortName(doc) {
    return String(doc || '').split('(')[0].trim() || '—';
}
function erpUnifiedCleanRoom(room) {
    return String(room || '').replace(/\s*\[রিলিজড\]\s*$/, '').trim() || '—';
}
// ভর্তি রোগীর সঙ্গে মিলে এমন ডিসচার্জ রেকর্ড (নাম + ভর্তির তারিখ মিললে; না মিললে
// রিলিজড রোগীর একটিমাত্র একই-নামের রেকর্ড থাকলে সেটা)।
function erpFindDischargeFor(p) {
    var list = (typeof dischargedHistory !== 'undefined' ? dischargedHistory : []) || [];
    var i, d;
    for (i = 0; i < list.length; i++) {
        d = list[i];
        if (d && d.patient === p.name && d.admitDate && d.admitDate === p.date) return d;
    }
    if (p.status === 'Discharged') {
        var byName = list.filter(function (x) { return x && x.patient === p.name; });
        if (byName.length === 1) return byName[0];
    }
    return null;
}
function erpUnifiedDetail(p, dis, type) {
    var parts = [];
    if (type === 'ওটি') parts.push('🔪 ' + (p.otProcedure || (dis && dis.otProcedure) || 'OT Surgery'));
    if (type === 'ভর্তি' || type === 'ওটি') {
        parts.push(erpUnifiedCleanRoom(dis ? (dis.cabin || p.room) : p.room));
        if (p.doctor) parts.push('ডা. ' + erpDocShortName(p.doctor));
        if (dis) {
            parts.push('রিলিজ: ' + erpShowDate(dis.date));
            parts.push('বিল ' + Number(dis.totalCleared || 0).toLocaleString() + '৳');
            if (Number(dis.balanceAfter || 0) > 0) parts.push('বকেয়া ' + Number(dis.balanceAfter).toLocaleString() + '৳');
        } else if (p.status === 'Admitted' || p.status === 'OT Admitted') {
            parts.push('ভর্তি আছে');
        }
    } else {
        parts.push('ডা. ' + erpDocShortName(p.doctor));
        if (p.status === 'Phone Booked') parts.push('ফোন সিরিয়াল • ফি বকেয়া ' + (Number(p.visitFeeDue) || 0).toLocaleString() + '৳');
    }
    return parts.join(' • ');
}
function erpUnifiedHistoryRows() {
    var rows = [];
    var usedDis = [];
    var list = (typeof patients !== 'undefined' ? patients : []).slice().reverse();
    list.forEach(function (p) {
        if (!p || p.status === 'Cancelled') return; // বাতিল সিরিয়াল — ডাক্তার দেখা হয়নি, হিস্ট্রিতে আসবে না
        if (!erpHistoryGateOpen(p)) return; // v5.3.28: ডিসচার্জ + সব কাজ সম্পূর্ণ না হলে এই টেবিলেও নয়
        var serial = String(p.serial || '');
        var isOt = !!p.isOt || p.bookingType === 'OT Patient Admitted' || serial.indexOf('OT-') === 0;
        var isAdmit = !isOt && (serial.indexOf('IPD-') === 0 || p.bookingType === 'Cabin Admit' || p.status === 'Admitted' || p.status === 'Discharged');
        var type = isOt ? 'ওটি' : (isAdmit ? 'ভর্তি' : 'সিরিয়াল');
        var dis = (isAdmit || isOt) ? erpFindDischargeFor(p) : null;
        if (dis && usedDis.indexOf(dis) < 0) usedDis.push(dis);
        rows.push({
            date: p.date || '',
            name: p.name || '—',
            serial: p.serial || '—',
            phone: p.phone || '—',
            type: type,
            detail: erpUnifiedDetail(p, dis, type),
            _sort: String(p.date || '')
        });
    });
    // রোগীর রেকর্ড মুছে ফেলা হয়েছে, কিন্তু ডিসচার্জ রেকর্ড আছে — সেটাও হারাবে না
    (typeof dischargedHistory !== 'undefined' ? dischargedHistory : []).forEach(function (d) {
        if (!d || usedDis.indexOf(d) >= 0) return;
        if (!erpHistoryGateOpen({ name: d.patient, phone: d.phone || '' })) return; // v5.3.28: ল্যাব বকেয়া থাকলে ডিসচার্জ-শুধু সারিও নয়
        var detail = [];
        detail.push(erpUnifiedCleanRoom(d.cabin));
        if (d.otProcedure) detail.push('🔪 ' + d.otProcedure);
        if (d.doctor) detail.push('ডা. ' + erpDocShortName(d.doctor));
        detail.push('ভর্তি: ' + erpShowDate(d.admitDate));
        detail.push('রিলিজ: ' + erpShowDate(d.date));
        detail.push('বিল ' + Number(d.totalCleared || 0).toLocaleString() + '৳');
        if (Number(d.balanceAfter || 0) > 0) detail.push('বকেয়া ' + Number(d.balanceAfter).toLocaleString() + '৳');
        rows.push({
            date: d.date || d.admitDate || '',
            name: d.patient || '—',
            serial: '—',
            phone: '—',
            type: d.otProcedure ? 'ওটি' : 'ভর্তি',
            detail: detail.join(' • '),
            _sort: String(d.date || d.admitDate || '')
        });
    });
    // নতুন আগে (একই তারিখে পরে যোগ করা রেকর্ড আগে — অ্যাপের বাকি তালিকার নিয়ম)।
    rows.sort(function (a, b) { return a._sort < b._sort ? 1 : (a._sort > b._sort ? -1 : 0); });
    return rows;
}
function renderUnifiedPatientHistory() {
    var body = document.getElementById('unified-history-body');
    if (!body) return;
    var q = ((document.getElementById('unified-history-search') || {}).value || '');
    var qName = normName(q);
    var qPhone = erpUnifiedNormPhone(q);
    var typeF = ((document.getElementById('unified-history-type-filter') || {}).value || 'ALL');
    var all = erpUnifiedHistoryRows();
    var list = all.filter(function (r) {
        if (typeF !== 'ALL' && r.type !== typeF) return false;
        if (!q.trim()) return true;
        if (qName && normName(r.name).indexOf(qName) !== -1) return true;
        if (qPhone && erpUnifiedNormPhone(r.phone).indexOf(qPhone) !== -1) return true;
        return false;
    });
    var countEl = document.getElementById('unified-history-count');
    if (countEl) countEl.innerText = list.length + ' / ' + all.length + ' জন';
    if (!list.length) {
        body.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">' + (all.length ? 'খোঁজের সঙ্গে মিলে এমন কোনো রেকর্ড নেই।' : 'এখনো কোনো রোগীর রেকর্ড নেই — ডিসচার্জ হয়ে সব কাজ সম্পূর্ণ হলে এখানে নিজে থেকে জমা হবে।') + '</td></tr>';
        return;
    }
    var badge = { 'ভর্তি': 'soft-red', 'সিরিয়াল': 'soft-blue', 'ওটি': 'soft-amber' };
    body.innerHTML = list.map(function (r) {
        return '<tr>'
            + '<td><small>' + erpShowDate(r.date) + '</small></td>'
            + '<td><strong>' + r.name + '</strong></td>'
            + '<td><span class="soft-badge soft-slate">' + r.serial + '</span></td>'
            + '<td>' + r.phone + '</td>'
            + '<td><span class="soft-badge ' + (badge[r.type] || 'soft-slate') + '">' + (r.type === 'ওটি' ? '🔪 ওটি' : r.type) + '</span></td>'
            + '<td><small>' + r.detail + '</small></td>'
            + '</tr>';
    }).join('');
}
// v5.3.21: পুরো তালিকা এক্সেল (CSV, UTF-8 BOM — Excel/WPS-এ বাংলা ঠিক দেখায়)।
// ফিল্টার যাই থাকুক, সবসময় পুরো তালিকাই নামবে।
function exportUnifiedPatientHistoryCsv() {
    var headers = ['তারিখ', 'রোগীর নাম', 'সিরিয়াল/আইপিডি নম্বর', 'মোবাইল নম্বর', 'ধরন', 'বিবরণ'];
    var rows = erpUnifiedHistoryRows().map(function (r) {
        return [erpShowDate(r.date), r.name, r.serial, r.phone, r.type, r.detail];
    });
    downloadCsvFile('patient-history-' + todayStamp() + '.csv', headers, rows);
}

// ---- সার্ভার থেকে নতুন ডেটা টানা (অন্য ডিভাইসে করা পরিবর্তন এই ডিভাইসে আসবে) ----
// v5.3.19: সার্ভারই আসল — লোড হওয়া state সবসময় মানা হয়। আগের wipe-গার্ড
// (erpServerStateLooksWiped / erpLocalListNonEmpty) এখানে আসল ডেটা ফিরিয়ে
// দিত আর ডেমো ডেটা সার্ভারে উঠে যেত — তাই তুলে দেওয়া হয়েছে। আপলোডের
// দিকের গার্ড (erpPayloadWipesAll) আগের মতোই আছে।
function erpApplyServerState(state) {
    if (!state || typeof state !== 'object') return false;
    // v5.3.19: সার্ভারই আসল — সফলভাবে লোড হওয়া state সবসময় মানা হবে,
    // অনেক তালিকা খালি থাকলেও (All Reset-এর পর সেটাই আসল অবস্থা)। আগের
    // wipe-গার্ড এখানে আসল ডেটা ফিরিয়ে দিত আর ডেমো ডেটা সার্ভারে উঠে যেত।
    if (typeof state.erp_reset_gen === 'string') window.__erpGen = state.erp_reset_gen;
    var keys = Object.keys(state);
    if (!keys.length) return false; // সার্ভার খালি — লোকাল ডেটা যেমন আছে তেমনই থাকবে
    var applied = false;
    keys.forEach(function (k) {
        var raw = state[k];
        if (typeof raw !== 'string') return;
        var val;
        try { val = JSON.parse(raw); } catch (e) { return; } // ভাঙা JSON — ওই key বাদ
        // v5.3.17: পাসওয়ার্ডের key সার্ভার আর পাঠায় না; ডাক্তারের পাসওয়ার্ড
        // (hash হলেও) ব্রাউজারে রাখা হয় না — সার্ভারেই থাকে।
        if (k === 'erp_v16_role_passwords') return;
        if (k === 'erp_v16_doctors' && Array.isArray(val)) {
            val.forEach(function (d) { if (d && typeof d.password === 'string' && (/^[0-9a-f]{64}$/.test(d.password) || /^\$2[ayb]\$/.test(d.password))) delete d.password; });
        }
        // v5.3.17: ব্যবহারকারীর হ্যাশ/লক তথ্য ব্রাউজারে রাখা হয় না।
        if (k === 'erp_v16_users' && Array.isArray(val)) {
            val.forEach(function (u) { if (u) { delete u.passwordHash; delete u.failedAttempts; delete u.lockedUntil; } });
        }
        var toStore = raw;
        if (k === 'erp_v16_doctors') toStore = JSON.stringify(val);
        try { localStorage.setItem(k, toStore); } catch (e) {}
        if (k === 'erp_v15_patients') patients = val;
        else if (k === 'erp_v15_discharged') dischargedHistory = val;
        else if (k === 'erp_v15_doc_payouts') doctorPayouts = val;
        else if (k === 'erp_v16_staff_salaries') staffMembers = val;
        else if (k === 'erp_v16_other_expenses') otherExpenses = val;
        else if (k === 'erp_v15_expense_categories') expenseCategories = val;
        else if (k === 'erp_v15_salary_positions') salaryPositions = val;
        else if (k === 'erp_v15_lab_catalog') labCatalog = val;
        else if (k === 'erp_v15_labs') labReports = val;
        else if (k === 'erp_v15_medicines') medicines = val;
        else if (k === 'erp_v15_pharmacy_sales') pharmacySales = val;
        else if (k === 'erp_v15_rx_meds') rxSerialMedicines = val;
        else if (k === 'erp_v15_prescriptions') prescriptions = val;
        else if (k === 'erp_v16_salary_payments') salaryPayments = val;
        else if (k === 'erp_v15_beds') beds = val;
        else if (k === 'erp_v16_doctors') doctors = val;
        else if (k === 'erp_v16_clinic_brand') clinicBrand = val;
        else if (k === 'erp_v15_settings') erpSettings = val || { maxDiscountPercent: 10 };
        else if (k === 'erp_v15_audit_log') erpAuditLog = val || [];
        else if (k === 'erp_v16_users') erpUsers = val || [];
        else return; // অচেনা key — ছোঁয়া হবে না
        applied = true;
    });
    return applied;
}
function erpLoadFromServer() {
    if (!window.__ERP_DB_OK__) return;
    fetch('api.php?action=load', { cache: 'no-store' })
        .then(function (r) { return r.json().then(function (j) { return { status: r.status, body: j }; }); })
        .then(function (res) {
            var j = res.body;
            if (res.status === 401 || (j && j.code === 'unauthorized')) {
                // v5.3.17: সেশন নেই/শেষ — লগইন ছাড়া ডাটা দেখানো হবে না।
                if (window.erpShowLoginAgain) window.erpShowLoginAgain();
                return;
            }
            if (j && j.status === 'success' && j.state) {
                window.__erpRoleSwitchAllowed = true;
                erpApplyServerState(j.state);
                // v5.3.19: প্রথম সফল লোড — সার্ভারের আসল ডেটা বসেছে। এখন
                // থেকে সিঙ্ক করা যাবে; আটকে থাকা সেভ থাকলে এখন পাঠানো হবে।
                window.__erpServerLoaded = true;
                if (window.erpFlushNow) window.erpFlushNow();
                if (typeof j.userName === 'string') currentUserName = j.userName;
                if (typeof j.department === 'string') currentUserDepartment = j.department;
                erpResetIdleTimer();
                var role = j.role || currentUserRole || 'admin';
                if (window.__ERP_GATE__) {
                    window.__ERP_GATE__ = false;
                    try { sessionStorage.setItem('erp_session_unlocked', '1'); } catch (e) {}
                    document.body.classList.remove('erp-locked');
                }
                if (currentUserRole !== role) changeUserRole(role);
                renderAll();
            }
        })
        .catch(function () { /* সার্ভার ডাউন — লোকাল ডেটাই থাকবে */ });
}
// v5.3.17: সেশন শেষ হলে লগইন মোডাল আবার দেখানো (ডাটা না দেখিয়ে)।
function erpShowLoginAgain() {
    window.__erpRoleSwitchAllowed = false;
    currentUserRole = null;
    erpApplyLabNavLabel('admin');
    currentUserName = '';
    currentUserDepartment = '';
    try { sessionStorage.removeItem('erp_session_unlocked'); } catch (e) {}
    window.__ERP_GATE__ = true;
    document.body.classList.add('erp-locked');
    openRoleLoginModal('admin');
}
// ---- প্রথমবারের লগইন গেট: সার্ভার সেশন যাচাই করে তবেই অ্যাপ খোলে ----
function erpMaybeShowGate() {
    var unlocked = false;
    try { unlocked = sessionStorage.getItem('erp_session_unlocked') === '1'; } catch (e) {}
    if (unlocked) {
        // আগের সেশন থাকলে সার্ভারে যাচাই — লোড সফল হলেই অ্যাপ খুলবে।
        erpLoadFromServer();
        return;
    }
    window.__ERP_GATE__ = true;
    document.body.classList.add('erp-locked');
    openRoleLoginModal('admin');
}
erpMaybeShowGate();
erpStartIdleWatch();
// v5.3.17: লগইনের আগে কোনো ডাটা রেন্ডার হয় না — লগইন সফল হলে
// (বা আগের সেশন যাচাই হলে) erpLoadFromServer() ডাটা এনে renderAll() করে।
// অন্য ট্যাবে/ডিভাইসে All Reset হলে এই ট্যাবটিও নিজের পুরনো ডেটা মুছে রিলোড হবে,
// যাতে বাসি ডেটা আর সার্ভারে ফিরে না যায়।
// v5.3.7 (ex-v5.3.3): খালি করা ডাটা আর সেভ করা হবে না — সার্ভারেই রিসেটের
// পরের অবস্থা আছে, রিলোডে সেখান থেকে তাজা ডাটা আসবে। আগের saveState() খালি []
// বিলম্বিত সিঙ্কে (আর pagehide-এর sendBeacon-এ) পাঠিয়ে সার্ভারের সব ডাটা নীরবে
// মুছে ফেলত — এই ট্যাব নতুন gen জেনে থাকলে সার্ভার সেই খালি সেভ মেনে নিত।
window.addEventListener('storage', function (e) {
    if (!e || e.key !== 'erp_reset_at' || !e.newValue) return;
    if (window.__erpLastResetAt === e.newValue) return;
    window.__erpLastResetAt = e.newValue;
    patients = []; dischargedHistory = []; doctorPayouts = [];
    labReports = []; medicines = []; pharmacySales = []; rxSerialMedicines = [];
    doctors = []; staffMembers = []; otherExpenses = []; salaryPayments = [];
    if (typeof erpFreeAllBeds === 'function') erpFreeAllBeds(beds);
    if (window.__erpCancelPending) { try { window.__erpCancelPending(); } catch (err) {} }
    location.reload();
});
</script>
</body>
</html>
