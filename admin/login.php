<?php
require __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/login-rate-limit.php';
if (!empty($_SESSION['blog_admin_id'])) { header('Location: index.php'); exit; }
if (empty($_SESSION['admin_login_csrf'])) { $_SESSION['admin_login_csrf'] = bin2hex(random_bytes(32)); }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['admin_login_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang.';
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $ipWait = td_login_limit_check('admin-login-ip', 'all', 8, 900);
        $accountWait = td_login_limit_check('admin-login-account', $username, 5, 900);
        if ($ipWait > 0 || $accountWait > 0) {
            $error = 'Đã có quá nhiều lần đăng nhập không thành công. Vui lòng thử lại sau khoảng 15 phút.';
        } else {
            $q = $pdo->prepare('SELECT id,username,password_hash,display_name,role,is_active FROM blog_admins WHERE username=? LIMIT 1');
            $q->execute([$username]);
            $admin = $q->fetch();
            if ($admin && (int)$admin['is_active'] === 1 && password_verify((string)($_POST['password'] ?? ''), $admin['password_hash'])) {
                td_login_limit_clear('admin-login-ip', 'all');
                td_login_limit_clear('admin-login-account', $username);
                session_regenerate_id(true);
                $_SESSION['blog_admin_id'] = (int)$admin['id'];
                $_SESSION['blog_admin_name'] = $admin['display_name'] ?: $admin['username'];
                $_SESSION['blog_admin_role'] = $admin['role'] ?? 'admin';
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                unset($_SESSION['admin_login_csrf']);
                header('Location: index.php'); exit;
            }
            $ipWait = td_login_limit_fail('admin-login-ip', 'all', 8, 900);
            $accountWait = td_login_limit_fail('admin-login-account', $username, 5, 900);
            $error = ($ipWait > 0 || $accountWait > 0)
                ? 'Đã vượt số lần thử. Tạm khóa đăng nhập khoảng 15 phút.'
                : 'Tên đăng nhập hoặc mật khẩu không đúng.';
        }
    }
}
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Đăng nhập quản trị</title><link rel="stylesheet" href="../css/style.css"><link rel="stylesheet" href="../css/admin-white.css?v=20261114-white1">
<link rel="stylesheet" href="../css/admin-cms.css?v=20261121-cms1">
</head><body class="admin-theme"><main class="admin-wrap"><section class="admin-panel"><h1>Quản trị blog</h1><?php if($error): ?><p class="admin-error"><?= e($error) ?></p><?php endif; ?><form method="post"><input type="hidden" name="csrf" value="<?= e($_SESSION['admin_login_csrf']) ?>"><label>Tên đăng nhập<input name="username" required autocomplete="username"></label><label>Mật khẩu<input type="password" name="password" required autocomplete="current-password"></label><button class="go" type="submit">Đăng nhập</button></form><p><a href="../blog.php">Về blog</a></p></section></main></body></html>
