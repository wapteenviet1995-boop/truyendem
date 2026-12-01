<?php
declare(strict_types=1);
require __DIR__ . '/../includes/db.php';

if (empty($_SESSION['blog_admin_id'])) { header('Location: login.php'); exit; }
if (($_SESSION['blog_admin_role'] ?? 'admin') !== 'admin') {
    http_response_code(403);
    exit('Khu vực này chỉ dành cho quản trị viên.');
}
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

function admin_message_h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$error = '';
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Phiên quản trị đã hết hạn. Hãy tải lại trang.';
    } elseif (($_POST['action'] ?? '') === 'delete') {
        $messageId = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$messageId || $messageId < 1) {
            $error = 'Tin nhắn không hợp lệ.';
        } else {
            $delete = $pdo->prepare('DELETE FROM member_messages WHERE id=?');
            $delete->execute([$messageId]);
            if ($delete->rowCount() > 0) {
                header('Location: messages.php?deleted=1');
                exit;
            }
            $error = 'Tin nhắn không tồn tại hoặc đã được xóa.';
        }
    }
}
if (isset($_GET['deleted'])) $notice = 'Đã xóa tin nhắn thành công.';

$search = trim((string)($_GET['q'] ?? ''));
$where = '';
$params = [];
if ($search !== '') {
    $where = 'WHERE m.message LIKE ? OR sender.display_name LIKE ? OR recipient.display_name LIKE ? OR CAST(m.id AS CHAR)=?';
    $params = ['%' . $search . '%', '%' . $search . '%', '%' . $search . '%', $search];
}
$count = $pdo->prepare('SELECT COUNT(*) FROM member_messages m JOIN members sender ON sender.id=m.sender_id JOIN members recipient ON recipient.id=m.recipient_id ' . $where);
$count->execute($params);
$total = (int)$count->fetchColumn();
$perPage = 25;
$totalPages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $perPage;
$list = $pdo->prepare('SELECT m.id,m.message,m.created_at,sender.display_name AS sender_name,recipient.display_name AS recipient_name FROM member_messages m JOIN members sender ON sender.id=m.sender_id JOIN members recipient ON recipient.id=m.recipient_id ' . $where . ' ORDER BY m.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset);
$list->execute($params);
$messages = $list->fetchAll();
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Quản lý tin nhắn | Truyện Đêm CMS</title>
<link rel="stylesheet" href="../css/style.css">
<link rel="stylesheet" href="../css/admin-white.css?v=20261114-white1">
<link rel="stylesheet" href="../css/admin-cms.css?v=20261121-cms1">
<style>
.message-admin-wrap{max-width:1180px;margin:26px auto;padding:0 18px 40px}
.message-admin-panel{background:#fff;border:1px solid #e6eaf0;border-radius:16px;padding:22px;box-shadow:0 5px 22px rgba(20,30,50,.04)}
.message-admin-head{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap}
.message-admin-head h1{margin:0;color:#172033;font-size:24px}
.message-admin-muted{color:#7c8798;font-size:13px}
.message-admin-search{display:flex;gap:8px;margin:18px 0;flex-wrap:wrap}
.message-admin-search input{flex:1;min-width:180px;padding:11px 13px;border:1px solid #dce2eb;border-radius:9px}
.message-admin-search button,.message-admin-delete{border:0;border-radius:9px;padding:10px 14px;font-weight:700;cursor:pointer}
.message-admin-search button{background:#263b72;color:#fff}
.message-admin-table{width:100%;border-collapse:collapse}
.message-admin-table th,.message-admin-table td{padding:12px 10px;border-bottom:1px solid #edf0f4;text-align:left;vertical-align:top;font-size:13px}
.message-admin-table th{color:#647087;background:#f7f8fb}
.message-admin-body{min-width:180px;max-width:470px;white-space:pre-wrap;overflow-wrap:anywhere;color:#283347}
.message-admin-delete{background:#fff0f1;color:#b42335}
.message-admin-alert{padding:11px 14px;border-radius:9px;margin:14px 0;font-size:13px}
.message-admin-success{background:#eaf8ef;color:#176b37}.message-admin-error{background:#fff0f0;color:#a3212d}
.message-admin-pages{display:flex;gap:8px;align-items:center;margin-top:18px;flex-wrap:wrap}
.message-admin-pages a{padding:7px 11px;border:1px solid #dce2eb;border-radius:8px;text-decoration:none;color:#34415b}
@media(max-width:650px){.message-admin-panel{padding:14px}.message-admin-table th:nth-child(1),.message-admin-table td:nth-child(1){display:none}.message-admin-table th,.message-admin-table td{padding:9px 6px}.message-admin-body{min-width:120px}}
</style>
</head>
<body class="admin-theme">
<?php require __DIR__ . '/_nav.php'; ?>
<main class="message-admin-wrap">
<section class="message-admin-panel">
<div class="message-admin-head"><div><h1>Quản lý tin nhắn</h1><p class="message-admin-muted">Xem và xóa tin nhắn riêng khi cần xử lý vi phạm.</p></div><strong><?= number_format($total) ?> tin nhắn</strong></div>
<?php if ($notice): ?><p class="message-admin-alert message-admin-success"><?= admin_message_h($notice) ?></p><?php endif; ?>
<?php if ($error): ?><p class="message-admin-alert message-admin-error"><?= admin_message_h($error) ?></p><?php endif; ?>
<form class="message-admin-search" method="get">
<input type="search" name="q" value="<?= admin_message_h($search) ?>" placeholder="Tìm nội dung, người gửi, người nhận hoặc ID">
<button type="submit">Tìm kiếm</button>
<?php if ($search !== ''): ?><a href="messages.php">Xóa tìm kiếm</a><?php endif; ?>
</form>
<div style="overflow-x:auto">
<table class="message-admin-table">
<thead><tr><th>ID</th><th>Người gửi</th><th>Người nhận</th><th>Nội dung</th><th>Thời gian</th><th>Thao tác</th></tr></thead>
<tbody>
<?php if (!$messages): ?><tr><td colspan="6" class="message-admin-muted">Không có tin nhắn phù hợp.</td></tr><?php else: foreach ($messages as $message): ?>
<tr>
<td>#<?= (int)$message['id'] ?></td>
<td><?= admin_message_h($message['sender_name']) ?></td>
<td><?= admin_message_h($message['recipient_name']) ?></td>
<td><div class="message-admin-body"><?= admin_message_h($message['message']) ?></div></td>
<td><?= admin_message_h(date('d/m/Y H:i', strtotime((string)$message['created_at']))) ?></td>
<td><form method="post" onsubmit="return confirm('Bạn chắc chắn muốn xóa tin nhắn #<?= (int)$message['id'] ?>? Thao tác này không thể hoàn tác.');"><input type="hidden" name="csrf" value="<?= admin_message_h($_SESSION['csrf']) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="message_id" value="<?= (int)$message['id'] ?>"><button class="message-admin-delete" type="submit">Xóa</button></form></td>
</tr>
<?php endforeach; endif; ?>
</tbody>
</table>
</div>
<?php if ($totalPages > 1): ?><nav class="message-admin-pages" aria-label="Phân trang">
<?php if ($page > 1): ?><a href="?q=<?= rawurlencode($search) ?>&page=<?= $page - 1 ?>">← Trước</a><?php endif; ?>
<span>Trang <?= $page ?> / <?= $totalPages ?></span>
<?php if ($page < $totalPages): ?><a href="?q=<?= rawurlencode($search) ?>&page=<?= $page + 1 ?>">Sau →</a><?php endif; ?>
</nav><?php endif; ?>
</section>
</main>
</body>
</html>
