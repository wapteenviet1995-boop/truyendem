<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/login-rate-limit.php';

$next = (string)($_POST['next'] ?? $_GET['next'] ?? 'account.php');
if (!preg_match('~^(?!/)(?!.*(?:^|/)\\.\\.(?:/|$))(?!.*//)[A-Za-z0-9_./-]+(?:\\?[A-Za-z0-9_=&%-]*)?$~D', $next)) {
    $next = 'account.php';
}
if (!empty($_SESSION['member_id'])) { header('Location: ' . $next); exit; }
if (empty($_SESSION['member_csrf'])) $_SESSION['member_csrf'] = bin2hex(random_bytes(32));
$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $csrf = (string)($_POST['csrf'] ?? '');
    if (!hash_equals($_SESSION['member_csrf'], $csrf)) {
        $error = 'Phiên đăng nhập đã hết hạn. Hãy tải lại trang và thử lại.';
    } else {
        $ipWait = td_login_limit_check('member-login-ip', 'all', 10, 900);
        if ($ipWait > 0) {
            $error = 'Bạn đã thử đăng nhập quá nhiều lần. Vui lòng chờ khoảng 15 phút rồi thử lại.';
        } else {
            $stmt = $pdo->prepare('SELECT id,display_name,email,password_hash FROM members WHERE email=? AND is_active=1 LIMIT 1');
            $stmt->execute([$email]);
            $member = $stmt->fetch();
            if ($member && password_verify($password, $member['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['member_id'] = (int)$member['id'];
                $_SESSION['member_name'] = $member['display_name'];
                $_SESSION['member_csrf'] = bin2hex(random_bytes(32));
                if (password_needs_rehash((string)$member['password_hash'], PASSWORD_DEFAULT)) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE members SET password_hash=? WHERE id=?')->execute([$newHash, $member['id']]);
                }
                $pdo->prepare('UPDATE members SET last_login_at=NOW() WHERE id=?')->execute([$member['id']]);
                header('Location: ' . $next);
                exit;
            }
            $ipWait = td_login_limit_fail('member-login-ip', 'all', 10, 900);
            $error = ($ipWait > 0)
                ? 'Bạn đã thử sai quá nhiều lần. Tài khoản tạm khóa đăng nhập trong khoảng 15 phút.'
                : 'Email hoặc mật khẩu không chính xác.';
        }
    }
}
?>
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Đăng nhập | Truyện Đêm</title><link rel="stylesheet" href="css/style.css?v=member1"><link rel="stylesheet" href="/css/member-auth.css?v=20261122-light1"><link rel="stylesheet" href="/css/truyenhub-theme.css?v=20261113-1"><link rel="stylesheet" href="/css/site-matte-black.css?v=20261114-matte1">
</head>
<body class="member-page">
<?php require __DIR__ . '/includes/header.php'; ?>
<main class="member-wrap"><section class="member-panel"><div class="member-symbol">☾</div><h1>Chào mừng trở lại</h1><p class="member-lead">Đăng nhập để tiếp tục hành trình cùng những vì sao.</p>
<?php if ($error): ?><p class="member-error" role="alert"><?= e($error) ?></p><?php endif; ?>
<form method="post" class="member-form">
<input type="hidden" name="csrf" value="<?= e($_SESSION['member_csrf']) ?>">
<input type="hidden" name="next" value="<?= e($next) ?>">
<label>Email<input type="email" name="email" autocomplete="email" value="<?= e($email) ?>" required></label>
<label>Mật khẩu<input type="password" name="password" autocomplete="current-password" required></label>
<button class="member-submit" type="submit">Đăng nhập</button>
</form><p class="member-switch">Chưa có tài khoản? <a href="register.php">Đăng ký ngay</a></p>
</section></main><?php require __DIR__ . '/includes/footer.php'; ?>
</body></html>
