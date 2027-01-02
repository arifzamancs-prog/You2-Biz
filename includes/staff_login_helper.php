<?php
/*
 * Login as a staff member (user, 2026-12-31):
 *   Super Admin (in the company through Admin Access): a Login button on Access Management and on
 *   the Staff List, one click, no password.
 *   The company admin's own login: the button only on Access Management, one click too; the staff
 *   member's Login ID and password are no longer asked (user, 2027-01-02).
 * The admin session is kept aside (staff_login_backup) and comes back with "Return to Admin"
 * (user_management/end_staff_login.php).
 * Like Super Admin → Admin Access it has no login side effects: the staff member's last login,
 * attendance and salary runs stay untouched.
 */

// The company admin (not a staff login, not while already working as a staff member).
function staff_login_allowed()
{
    return ($_SESSION['user_role'] ?? '') === 'admin' && empty($_SESSION['staff_login']) && (int)($_SESSION['user_id'] ?? 0) > 0;
}

// Neither Super Admin nor the company admin types the staff Login ID / password any more (user,
// 2027-01-02: "admin ke staff er login pass deya lagbe na"). The box (staff_login_password_script)
// stays in the code, unused, in case it is wanted back.
function staff_login_needs_password()
{
    return false;
}

// Super Admin working in the company (Admin Access / Live Support), not the company admin's own login.
function staff_login_is_super_admin()
{
    return !empty($_SESSION['super_admin_backup']);
}

function staff_login_token()
{
    if (empty($_SESSION['staff_login_csrf'])) $_SESSION['staff_login_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['staff_login_csrf'];
}

// The Login button for one staff login (users.id of the manager account); '' when not allowed.
// It works for an inactive login or staff profile too (user, 2026-12-31); $active only marks it.
// $staff_list: the Staff List page, where only the Super Admin gets the button.
function staff_login_button_html($manager_id, $name, $active = true, $staff_list = false)
{
    $manager_id = (int)$manager_id;
    if ($manager_id <= 0 || !staff_login_allowed()) return '';
    // the Staff List shows the button to Super Admin only (user, 2026-12-31)
    if ($staff_list && !staff_login_is_super_admin()) return '';
    $e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    $class = $active ? 'btn-primary' : 'btn-outline-primary';
    $title = 'Login as ' . $name . ($active ? '' : ' (inactive)');
    $need_pass = staff_login_needs_password();
    $submit = $need_pass
        ? 'return staffLoginAskPassword(this,' . json_encode((string)$name) . ');'
        : 'return confirm(' . json_encode('Log in as ' . $name . '?') . ');';
    return ($need_pass ? staff_login_password_script() : '')
        // data-no-ajax: Access Management sends its forms by AJAX (ajax_page_actions.js); this one
        // must open the staff session in the page itself.
        . '<form method="post" action="' . $e(app_path('user_management/staff_login.php')) . '" class="d-inline" data-no-ajax="true" onsubmit="' . $e($submit) . '">'
        . '<input type="hidden" name="token" value="' . $e(staff_login_token()) . '">'
        . '<input type="hidden" name="manager_id" value="' . $manager_id . '">'
        . ($need_pass ? '<input type="hidden" name="staff_username" value=""><input type="hidden" name="staff_password" value="">' : '')
        . '<button type="submit" class="btn btn-sm ' . $class . '" title="' . $e($title) . '" aria-label="' . $e($title) . '"><i class="fas fa-sign-in-alt"></i></button></form>';
}

// Once per page: a small Login ID + password box for the company admin's Login button.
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
        + '<div class="staff-login-pass-title" style="font-weight:600;margin-bottom:10px"></div>'
        + '<input type="text" class="form-control mb-2" placeholder="Staff Login ID" autocomplete="off">'
        + '<input type="password" class="form-control" placeholder="Staff password" autocomplete="new-password">'
        + '<div class="text-danger small mt-1" style="min-height:18px"></div>'
        + '<div style="text-align:right;margin-top:12px"><button type="button" class="btn btn-secondary btn-sm mr-2">Cancel</button><button type="button" class="btn btn-primary btn-sm">Login</button></div></div>';
    // its own class: "div div" was the whole card, and filling it wiped the boxes and buttons
    box.querySelector('.staff-login-pass-title').textContent = 'Log in as ' + name;
    var user = box.querySelectorAll('input')[0], input = box.querySelectorAll('input')[1];
    var btns = box.querySelectorAll('button');
    var close = function(){ box.remove(); };
    var msg = box.querySelector('.text-danger');
    var go = function(){
        if (user.value.trim() === '') { user.focus(); return; }
        if (input.value === '') { input.focus(); return; }
        form.querySelector('[name=staff_username]').value = user.value.trim();
        form.querySelector('[name=staff_password]').value = input.value;
        var data = new FormData(form);
        data.append('check_only', '1');
        btns[1].disabled = true; msg.textContent = '';
        fetch(form.action, {method:'POST', body:data, credentials:'same-origin'})
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (res && res.ok) { form.dataset.passOk = '1'; close(); form.submit(); return; }
                msg.textContent = (res && res.message) || 'Wrong Login ID or password.';
                btns[1].disabled = false; input.select();
            })
            .catch(function(){ msg.textContent = 'Could not check the password. Reload the page and try again.'; btns[1].disabled = false; });
    };
    btns[0].onclick = close;
    btns[1].onclick = go;
    [user, input].forEach(function(field){ field.addEventListener('keydown', function(ev){ if (ev.key === 'Enter') { ev.preventDefault(); go(); } if (ev.key === 'Escape') close(); }); });
    box.addEventListener('click', function(ev){ if (ev.target === box) close(); });
    document.body.appendChild(box);
    user.focus();
    return false;
}
</script>
HTML;
}
