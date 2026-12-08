<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';

function gs_page(string $title, string $message, string $actionHtml = ''): never {
    http_response_code(200);
    $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#17111f"><title>' . $safeTitle . ' · Truyện Đêm</title><link rel="manifest" href="/manifest.webmanifest"><style>body{margin:0;background:#100d16;color:#f7f1fb;font:16px/1.65 system-ui,sans-serif;display:grid;min-height:100vh;place-items:center;padding:20px;box-sizing:border-box}.panel{width:min(100%,560px);background:#1b1623;border:1px solid #40334d;border-radius:20px;padding:26px;box-sizing:border-box}h1{font-size:23px;margin:0 0 12px}.muted{color:#c1b5cc}.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:22px}a{display:inline-block;text-decoration:none;background:#9b70c3;color:white;font-weight:700;padding:11px 16px;border-radius:10px}.secondary{background:#342a3d}</style></head><body><main class="panel"><h1>' . $safeTitle . '</h1><p class="muted">' . $safeMessage . '</p><div class="actions">' . $actionHtml . '</div></main></body></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /submit_story.php');
    exit;
}

if (empty($_SESSION['member_id'])) {
    gs_page('Cần đăng nhập', 'Bạn hãy đăng nhập Truyện Đêm trước, sau đó chia sẻ lại nội dung từ Gemini để hệ thống lưu đúng tài khoản tác giả.', '<a href="/login.php">Đăng nhập</a><a class="secondary" href="/index.php">Về trang chủ</a>');
}

$title = trim((string)($_POST['title'] ?? ''));
$text = trim((string)($_POST['text'] ?? ''));
$url = trim((string)($_POST['url'] ?? ''));
if ($text === '' && $url !== '') $text = $url;
if ($text === '') {
    gs_page('Chưa nhận được nội dung', 'Gemini chưa gửi phần văn bản. Hãy mở câu trả lời có nội dung truyện, chọn Chia sẻ rồi chọn Truyện Đêm.');
}
if (mb_strlen($text, 'UTF-8') > 1500000) {
    gs_page('Nội dung quá dài', 'Nội dung chia sẻ vượt giới hạn 1.500.000 ký tự. Hãy chia truyện thành các phần nhỏ hơn rồi gửi lại.');
}

$lines = preg_split('/\R/u', $text) ?: [];
$firstLine = trim((string)($lines[0] ?? ''));
if ($title === '') {
    $title = $firstLine;
    $title = preg_replace('/^(tiêu đề|tên truyện)\s*[:：-]\s*/iu', '', $title) ?? $title;
    if ($title !== '' && count($lines) > 1) {
        array_shift($lines);
        $text = trim(implode("\n", $lines));
    }
}
if ($title === '') $title = 'Truyện nhận từ Gemini';
$title = mb_substr($title, 0, 220, 'UTF-8');
if ($text === '') $text = $title;

$category = 'Chưa phân loại';
if (preg_match('/(?:thể loại|the loai)\s*[:：-]\s*([^\r\n]{1,100})/iu', $text, $match)) {
    $candidate = trim((string)$match[1]);
    if ($candidate !== '') $category = mb_substr($candidate, 0, 100, 'UTF-8');
}
$description = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, 240, 'UTF-8');
$slugBase = $title;
if (function_exists('iconv')) {
    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slugBase);
    if ($converted !== false) $slugBase = $converted;
}
$slugBase = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $slugBase), '-'));
if ($slugBase === '') $slugBase = 'truyen-gemini';
$slug = $slugBase . '-' . bin2hex(random_bytes(5));
$memberId = (int)$_SESSION['member_id'];
$author = trim((string)($_SESSION['member_name'] ?? 'Thành viên'));

try {
    $pdo->beginTransaction();
    $insert = $pdo->prepare("INSERT INTO stories(title,slug,author,member_id,description,cover_url,category,story_type,status,story_kind,short_content) VALUES(?,?,?,?,?,NULL,?,'text','draft','short',?)");
    $insert->execute([$title, $slug, $author !== '' ? $author : 'Thành viên', $memberId, $description, $category, $text]);
    $storyId = (int)$pdo->lastInsertId();
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Gemini share import failed: ' . $e->getMessage());
    gs_page('Chưa lưu được truyện', 'Máy chủ chưa thể tạo bản nháp. Nội dung vẫn còn trong câu trả lời Gemini; hãy thử chia sẻ lại sau.');
}

$draftUrl = '/submit_story.php?post_mode=short&draft=' . $storyId;
$safeDraftUrl = htmlspecialchars($draftUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
gs_page('Đã nhận truyện!', 'Truyện đã được lưu thành bản nháp trong tài khoản của bạn. Hãy mở bản nháp để kiểm tra tiêu đề, thể loại, dấu câu và nội dung trước khi gửi duyệt.', '<a href="' . $safeDraftUrl . '">Mở bản nháp</a><a class="secondary" href="/submit_story.php?state=draft">Danh sách bản nháp</a>');
