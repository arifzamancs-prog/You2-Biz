<?php
/*
 * Admin → one-click login as a staff member (no password): Access Management and Staff List have a
 * Login button in Action. The admin session is kept aside (staff_login_backup) and comes back
 * with "Return to Admin" (user_management/end_staff_login.php).
 * Like Super Admin → Admin Access it has no login side effects: the staff member's last login,
 * attendance and salary runs stay untouched.
 */

// The company admin (not a staff login, not while already working as a staff member).
function staff_login_allowed()
{
    return ($_SESSION['user_role'] ?? '') === 'admin' && empty($_SESSION['staff_login']) && (int)($_SESSION['user_id'] ?? 0) > 0;
}

// Super Admin (working in the company through Admin Access / Live Support) logs in without the
// staff password; the company admin's own login must type it (user, 2026-12-31).
function staff_login_needs_password()
{
    return empty($_SESSION['super_admin_backup']);
}

function staff_login_token()
{
    if (empty($_SESSION['staff_login_csrf'])) $_SESSION['staff_login_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['staff_login_csrf'];
}

// The Login button for one staff login (users.id of the manager account); '' when not allowed.
// It works for an inactive login or staff profile too (user, 2026-12-31); $active only marks it.
function staff_login_button_html($manager_id, $name, $active = true)
{
    $manager_id = (int)$manager_id;
    if ($manager_id <= 0 || !staff_login_allowed()) return '';
    $e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $class = $active ? 'btn-primary' : 'btn-outline-primary';
    $title = 'Login as ' . $name . ($active ? '' : ' (inactive)');
    $need_pass = staff_login_needs_password();
    $submit = $need_pass
        ? 'return staffLoginAskPassword(this,' . json_encode((string)$name) . ');'
        : 'return confirm(' . json_encode('Log in as ' . $name . '?') . ');';
    return ($need_pass ? staff_login_password_script() : '')
        . '<form method="post" action="' . $e(app_path('user_management/staff_login.php')) . '" class="d-inline" onsubmit="' . $e($submit) . '">'
        . '<input type="hidden" name="token" value="' . $e(staff_login_token()) . '">'
        . '<input type="hidden" name="manager_id" value="' . $manager_id . '">'
        . ($need_pass ? '<input type="hidden" name="staff_password" value="">' : '')
        . '<button type="submit" class="btn btn-sm ' . $class . '" title="' . $e($title) . '" aria-label="' . $e($title) . '"><i class="fas fa-sign-in-alt"></i></button></form>';
}

// Once per page: a small password box for the company admin's Login button.
function staff_login_password_script()
{
    static $done = false;
    if ($done) return '';
    $done = true;
    return <<<'HTML'
<script>
function staffLoginAskPassword(form, name){
    if (form.dataset.passOk === '1') return true;
    var old = document.getElementById('staff-login-pass-box'); if (old) old.remove();
    var box = document.createElement('div');
    box.id = 'staff-login-pass-box';
    box.style.cssText = 'position:fixed;inset:0;z-index:20000;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center';
    box.innerHTML = '<div style="background:#fff;border-radius:6px;padding:18px;width:340px;max-width:92vw;box-shadow:0 8px 30px rgba(0,0,0,.3)">'
        + '<div style="font-weight:600;margin-bottom:10px"></div>'
        + '<input type="password" class="form-control" placeholder="Staff password" autocomplete="new-password">'
        + '<div class="text-danger small mt-1" style="min-height:18px"></div>'
        + '<div style="text-align:right;margin-top:12px"><button type="button" class="btn btn-secondary btn-sm mr-2">Cancel</button><button type="button" class="btn btn-primary btn-sm">Login</button></div></div>';
    box.querySelector('div div').textContent = 'Log in as ' + name;
    var input = box.querySelector('input');
    var btns = box.querySelectorAll('button');
    var close = function(){ box.remove(); };
    var msg = box.querySelector('.text-danger');
    var go = function(){
        if (input.value === '') { input.focus(); return; }
        form.querySelector('[name=staff_password]').value = input.value;
        var data = new FormData(form);
        data.append('check_only', '1');
        btns[1].disabled = true; msg.textContent = '';
        fetch(form.action, {method:'POST', body:data, credentials:'same-origin'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (res && res.ok) { form.dataset.passOk = '1'; close(); form.submit(); return; }
                msg.textContent = (res && res.message) || 'Wrong password.';
                btns[1].disabled = false; input.select();
            })
            .catch(function(){ msg.textContent = 'Could not check the password. Reload the page and try again.'; btns[1].disabled = false; });
    };
    btns[0].onclick = close;
    btns[1].onclick = go;
    input.addEventListener('keydown', function(ev){ if (ev.key === 'Enter') { ev.preventDefault(); go(); } if (ev.key === 'Escape') close(); });
    box.addEventListener('click', function(ev){ if (ev.target === box) close(); });
    document.body.appendChild(box);
    input.focus();
    return false;
}
</script>
HTML;
}
