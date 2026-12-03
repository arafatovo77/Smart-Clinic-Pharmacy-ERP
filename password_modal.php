<!-- 🔑 পাসওয়ার্ড বদলানোর মডাল (স্কিল ম্যাট্রিক্সের মতো) — প্রতিটি পেজে include হয় -->
<div id="pw-modal" class="pw-modal-backdrop" style="display:none">
    <div class="pw-modal-card">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h5 class="fw-bold mb-0">🔑 পাসওয়ার্ড বদলান</h5>
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="closePwModal()">✕</button>
        </div>
        <div id="pw-modal-msg"></div>
        <form onsubmit="submitPwChange(event)">
            <div class="mb-2">
                <label class="form-label small fw-bold">বর্তমান পাসওয়ার্ড</label>
                <input type="password" id="pw-current" class="form-control" required>
            </div>
            <div class="mb-2">
                <label class="form-label small fw-bold">নতুন পাসওয়ার্ড</label>
                <input type="password" id="pw-new" class="form-control" required>
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold">নতুন পাসওয়ার্ড আবার লিখুন</label>
                <input type="password" id="pw-confirm" class="form-control" required>
            </div>
            <button type="submit" class="btn btn-primary w-100 fw-bold">পাসওয়ার্ড বদলান</button>
        </form>
    </div>
</div>
<script>
function openPwModal() {
    document.getElementById('pw-modal-msg').innerHTML = '';
    document.getElementById('pw-current').value = '';
    document.getElementById('pw-new').value = '';
    document.getElementById('pw-confirm').value = '';
    document.getElementById('pw-modal').style.display = 'flex';
    setTimeout(function () { document.getElementById('pw-current').focus(); }, 100);
}
function closePwModal() {
    document.getElementById('pw-modal').style.display = 'none';
}
async function submitPwChange(e) {
    e.preventDefault();
    var msg = document.getElementById('pw-modal-msg');
    var body = new URLSearchParams({
        current: document.getElementById('pw-current').value,
        new_password: document.getElementById('pw-new').value,
        confirm: document.getElementById('pw-confirm').value
    });
    try {
        var r = await fetch('change_password.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body
        });
        var j = await r.json();
        msg.innerHTML = '<div class="alert py-2 ' + (j.ok ? 'alert-success' : 'alert-danger') + '">' + j.msg + '</div>';
        if (j.ok) setTimeout(closePwModal, 1200);
    } catch (err) {
        msg.innerHTML = '<div class="alert alert-danger py-2">❌ সমস্যা হয়েছে, আবার চেষ্টা করুন।</div>';
    }
}
</script>
