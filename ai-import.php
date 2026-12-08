<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';

function ai_import_page(string $title, string $message, string $content = '', string $sharedUrl = '', bool $showForm = false): never {
    http_response_code(200);
    $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeMessage = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeContent = htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeUrl = htmlspecialchars($sharedUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $loggedIn = !empty($_SESSION['member_id']);
    $csrf = (string)($_SESSION['member_csrf'] ?? '');
    echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#17111f"><title>' . $safeTitle . ' · Truyện Đêm</title><link rel="manifest" href="/manifest.webmanifest"><style>
    *{box-sizing:border-box}body{margin:0;background:#100d16;color:#f7f1fb;font:16px/1.6 system-ui,sans-serif;min-height:100vh;padding:24px 14px;display:grid;place-items:center}.panel{width:min(100%,720px);background:#1b1623;border:1px solid #40334d;border-radius:20px;padding:24px}h1{font-size:24px;margin:0 0 8px}.muted{color:#c1b5cc;margin:0 0 18px}.field{display:block;margin:14px 0 6px;font-weight:650}input,textarea{width:100%;border:1px solid #51425e;border-radius:11px;background:#100d16;color:#fff;padding:12px;font:inherit}textarea{min-height:300px;resize:vertical}.hint{font-size:13px;color:#b9aabd;margin-top:6px}.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:18px}button,a.btn{border:0;display:inline-block;text-decoration:none;background:#9b70c3;color:white;font-weight:750;padding:11px 16px;border-radius:10px;font:inherit;cursor:pointer}.secondary{background:#342a3d!important;color:#f7f1fb}.notice{padding:12px 14px;border-radius:12px;background:#2c2335;margin:16px 0}.brand{color:#d7b5f1;font-weight:800;text-decoration:none}
    </style></head><body><main class="panel"><a class="brand" href="/index.php">☾ Truyện Đêm</a><h1>' . $safeTitle . '</h1><p class="muted">' . $safeMessage . '</p>';
    if ($showForm) {
        echo '<form method="post" action="/ai-import.php"><label class="field" for="ai-title">Tên truyện (có thể để trống)</label><input id="ai-title" name="title" maxlength="220" placeholder="Ví dụ: Tiếng Gõ Cửa Lúc 3 Giờ Sáng"><label class="field" for="ai-category">Thể loại</label><input id="ai-category" name="category" maxlength="100" placeholder="Kinh dị, tâm lý, tình cảm..."><label class="field" for="ai-content">Nội dung truyện</label><textarea id="ai-content" name="content" required placeholder="Dán toàn bộ nội dung truyện từ ChatGPT, Gemini hoặc ứng dụng AI khác vào đây...">' . $safeContent . '</textarea><div class="hint">Nội dung sẽ được lưu thành bản nháp truyện ngắn. Bạn có thể chỉnh sửa trước khi gửi duyệt.</div>';
        if ($safeUrl !== '') echo '<input type="hidden" name="shared_url" value="' . $safeUrl . '"><div class="notice">Ứng dụng đã chia sẻ một liên kết thay vì văn bản. Hãy mở câu trả lời AI, sao chép phần truyện rồi dán vào ô nội dung.</div>';
        if ($loggedIn) echo '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><div class="actions"><button type="submit">Lưu vào bản nháp</button><a class="btn secondary" href="/submit_story.php?state=draft">Xem bản nháp</a></div>';
        else echo '<div class="notice">Bạn cần đăng nhập để lưu truyện. Hãy sao chép nội dung trước khi đăng nhập.</div><div class="actions"><a class="btn" href="/login.php?next=ai-import.php">Đăng nhập</a><a class="btn secondary" href="/index.php">Trang chủ</a></div>';
        echo '</form>';
    } else {
        echo '<div class="actions"><a class="btn" href="/submit_story.php?state=draft">Mở bản nháp</a><a class="btn secondary" href="/ai-import.php">Nhận truyện khác</a></div>';
    }
    echo '</main></body></html>';
    exit;
}

if (empty($_SESSION['member_csrf'])) $_SESSION['member_csrf'] = bin2hex(random_bytes(32));
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$sharedTitle = trim((string)($_POST['title'] ?? ''));
$sharedText = trim((string)($_POST['text'] ?? ''));
$sharedUrl = trim((string)($_POST['url'] ?? $_POST['shared_url'] ?? ''));
$manualContent = trim((string)($_POST['content'] ?? ''));

if (!$isPost) {
    ai_import_page('Nhận truyện từ AI', 'Dán nội dung từ ChatGPT, Gemini hoặc ứng dụng AI bất kỳ. Nếu ứng dụng hỗ trợ chia sẻ văn bản, bạn cũng có thể dùng nút Chia sẻ để gửi thẳng vào đây.', '', '', true);
}

if (empty($_SESSION['member_id'])) {
    $preserved = $manualContent !== '' ? $manualContent : $sharedText;
    ai_import_page('Cần đăng nhập', 'Nội dung chưa được lưu vì bạn chưa đăng nhập. Hãy sao chép nội dung bên dưới, đăng nhập rồi gửi lại để lưu vào tài khoản.', $preserved, $sharedUrl, true);
}

$isManual = array_key_exists('content', $_POST);
if ($isManual && !hash_equals((string)$_SESSION['member_csrf'], (string)($_POST['csrf'] ?? ''))) {
    ai_import_page('Phiên đã hết hạn', 'Vì lý do bảo mật, biểu mẫu đã hết hạn. Hãy tải lại trang và dán nội dung lại.', $manualContent, $sharedUrl, true);
}
$text = $isManual ? $manualContent : $sharedText;
if ($text === '') {
    ai_import_page('Chưa nhận được văn bản', $sharedUrl !== '' ? 'Ứng dụng đã gửi liên kết cuộc trò chuyện chứ chưa gửi nội dung truyện. Hãy sao chép câu trả lời trong ứng dụng AI và dán vào ô bên dưới.' : 'Chưa có văn bản truyện. Hãy dán nội dung vào ô bên dưới hoặc chia sẻ lại dưới dạng văn bản.', '', $sharedUrl, true);
}
if (mb_strlen($text, 'UTF-8') > 1500000) {
    ai_import_page('Nội dung quá dài', 'Nội dung vượt giới hạn 1.500.000 ký tự. Hãy chia truyện thành các phần nhỏ hơn rồi gửi lại.', $text, '', true);
}

$lines = preg_split('/\R/u', $text) ?: [];
$firstLine = trim((string)($lines[0] ?? ''));
$title = $sharedTitle;
if ($isManual) $title = trim((string)($_POST['title'] ?? ''));
if ($title === '' || preg_match('/^(chatgpt|gemini|shared text|chia sẻ từ chatgpt|chia sẻ từ gemini)$/iu', $title)) {
    if (preg_match('/^(?:tiêu đề|tên truyện)\s*[:：-]\s*(.+)$/iu', $firstLine, $m)) {
        $title = trim((string)$m[1]);
        array_shift($lines);
        $text = trim(implode("\n", $lines));
    } else {
        $title = 'Truyện từ AI';
    }
}
$title = mb_substr($title, 0, 220, 'UTF-8');
$category = trim((string)($_POST['category'] ?? ''));
if ($category === '' && preg_match('/(?:thể loại|the loai)\s*[:：-]\s*([^\r\n]{1,100})/iu', $text, $match)) {
    $category = trim((string)$match[1]);
}
if ($category === '') $category = 'Chưa phân loại';
$category = mb_substr($category, 0, 100, 'UTF-8');
$description = mb_substr(preg_replace('/\s+/u', ' ', $text) ?? $text, 0, 240, 'UTF-8');
$slugBase = $title;
if (function_exists('iconv')) {
    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $slugBase);
    if ($converted !== false) $slugBase = $converted;
}
$slugBase = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $slugBase), '-'));
if ($slugBase === '') $slugBase = 'truyen-tu-ai';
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
    error_log('AI import failed: ' . $e->getMessage());
    ai_import_page('Chưa lưu được truyện', 'Máy chủ chưa thể tạo bản nháp. Nội dung vẫn còn trong ô nhập; hãy thử lưu lại sau.', $text, '', true);
}
$draftUrl = '/submit_story.php?post_mode=short&draft=' . $storyId;
ai_import_page('Đã nhận truyện!', 'Truyện đã được lưu thành bản nháp trong tài khoản của bạn. Hãy mở bản nháp để kiểm tra tiêu đề, thể loại, dấu câu và nội dung trước khi gửi duyệt.');
