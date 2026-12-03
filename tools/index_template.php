<?php
// ===================================================================
//  স্মার্ট ক্লিনিক ERP — মেইন ফাইল (Hostinger / XAMPP)
//  ডিজাইন ও সব ফিচার Netlify ভার্সনের (smart-clinic-erp-bd.netlify.app) হুবহু কপি।
//  পার্থক্য শুধু একটাই: সব ডেটা MySQL ডাটাবেসে সেভ হয়, তাই PC ও মোবাইলে একই ডেটা দেখা যায়।
//  ⚠️ এই ফাইল সরাসরি এডিট করবেন না — tools/build_index.ps1 দিয়ে তৈরি হয়।
// ===================================================================
require_once 'config.php';
header('Cache-Control: no-store, no-cache, must-revalidate');

$erp_state = new stdClass();
if ($pdo) {
    $erp_state = [];
    foreach ($pdo->query("SELECT state_key, state_value FROM app_state")->fetchAll() as $r) {
        $erp_state[$r['state_key']] = $r['state_value'];
    }
    if (!$erp_state) $erp_state = new stdClass();
}
?>
<!--ERP_HTML_START-->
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
        badge('⚠️ ডাটাবেস কানেক্ট হয়নি — config.php চেক করুন (ডেটা শুধু এই ব্রাউজারে থাকবে)', '#dc2626');
        return;
    }

    var server = window.__ERP_STATE__ || {};
    // ১. সার্ভারের ডেটা দিয়ে ব্রাউজারের ডেটা মিলিয়ে নেওয়া (সার্ভারই আসল)
    for (var i = ls.length - 1; i >= 0; i--) {
        var k = ls.key(i);
        if (k && k.indexOf('erp_') === 0 && !Object.prototype.hasOwnProperty.call(server, k)) ls.removeItem(k);
    }
    Object.keys(server).forEach(function (k) { ls.setItem(k, server[k]); });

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

    function flush(useBeacon) {
        var keys = Object.keys(pending);
        if (!keys.length) return;
        var sent = pending; pending = {};
        var body = JSON.stringify(sent);
        if (useBeacon === true && navigator.sendBeacon) {
            navigator.sendBeacon('api.php?action=save', new Blob([body], { type: 'application/json' }));
            return;
        }
        fetch('api.php?action=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: body, keepalive: body.length < 60000 })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (j.status !== 'success') throw new Error(j.message || 'save failed');
                badge('', '#059669');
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
})();
</script>
