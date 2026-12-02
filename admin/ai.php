<?php
declare(strict_types=1);
require __DIR__ . '/../includes/db.php';

if (empty($_SESSION['blog_admin_id'])) { header('Location: login.php'); exit; }
if (($_SESSION['blog_admin_role'] ?? '') !== 'admin') { http_response_code(403); exit('Bạn không có quyền truy cập công cụ AI quản trị.'); }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['csrf'];

// Gemini secret is isolated from the site's database config.
$geminiConfigFile = __DIR__ . '/../includes/gemini.php';
$apiKey = '';
if (is_file($geminiConfigFile)) {
    try {
        $geminiConfig = require $geminiConfigFile;
        if (is_array($geminiConfig)) $apiKey = trim((string)($geminiConfig['api_key'] ?? ''));
    } catch (Throwable $e) {
        error_log('TruyenDem Gemini config could not be loaded: ' . $e->getMessage());
    }
}


// Groq key is stored separately on the hosting server; never commit groq.php.
// Cloudflare Workers AI is used only for image generation; writing remains Gemini/Groq.
$cloudflareAiConfigFile = __DIR__ . '/../includes/cloudflare-ai.php';
$cloudflareAccountId = '';
$cloudflareAiToken = '';
if (is_file($cloudflareAiConfigFile)) {
    try {
        $cloudflareAiConfig = require $cloudflareAiConfigFile;
        if (is_array($cloudflareAiConfig)) {
            $cloudflareAccountId = trim((string)($cloudflareAiConfig['account_id'] ?? ''));
            $cloudflareAiToken = trim((string)($cloudflareAiConfig['api_token'] ?? ''));
        }
    } catch (Throwable $e) {
        error_log('TruyenDem Cloudflare AI config could not be loaded: ' . $e->getMessage());
    }
}

$groqConfigFile = __DIR__ . '/../includes/groq.php';
$groqApiKey = '';
if (is_file($groqConfigFile)) {
    try {
        $groqConfig = require $groqConfigFile;
        if (is_array($groqConfig)) $groqApiKey = trim((string)($groqConfig['api_key'] ?? ''));
    } catch (Throwable $e) {
        error_log('TruyenDem Groq config could not be loaded: ' . $e->getMessage());
    }
}

function ai_story_slug(string $value): string {
    $value = trim(mb_strtolower($value, 'UTF-8'));
    $map = ['à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a','è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e','ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o','ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u','ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','đ'=>'d'];
    $value = strtr($value, $map);
    if (function_exists('iconv')) { $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value); if ($converted !== false) $value = $converted; }
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); echo json_encode(['error'=>'Phiên làm việc hết hạn. Hãy tải lại trang.'], JSON_UNESCAPED_UNICODE); exit;
    }

    $action = (string)($_POST['action'] ?? 'generate');

    // Generate a story cover with Cloudflare Workers AI FLUX.1 schnell and store it locally.
    if ($action === 'generate_cover') {
        if ($cloudflareAccountId === '' || $cloudflareAiToken === '') {
            http_response_code(503);
            echo json_encode(['error'=>'Chưa cấu hình Cloudflare Workers AI. Hãy tạo file includes/cloudflare-ai.php trên hosting với account_id và api_token.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        if ($title === '' || $content === '') {
            http_response_code(422); echo json_encode(['error'=>'Cần có tiêu đề và nội dung truyện trước khi tạo ảnh bìa.'], JSON_UNESCAPED_UNICODE); exit;
        }
        if (mb_strlen($title, 'UTF-8') > 220 || mb_strlen($description, 'UTF-8') > 2000 || mb_strlen($content, 'UTF-8') > 100000) {
            http_response_code(422); echo json_encode(['error'=>'Nội dung truyện vượt giới hạn tạo ảnh.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $now = time();
        $coverHistory = array_values(array_filter((array)($_SESSION['admin_ai_cover_calls'] ?? []), static fn($t) => (int)$t > $now - 3600));
        if (count($coverHistory) >= 10) {
            http_response_code(429); echo json_encode(['error'=>'Đã đạt giới hạn 10 lượt tạo ảnh bìa mỗi giờ. Vui lòng thử lại sau.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $excerpt = mb_substr(preg_replace('/\\s+/u', ' ', strip_tags($content)), 0, 900, 'UTF-8');
        $imagePrompt = "Create a premium cinematic illustrated book-cover background for a Vietnamese story. " .
            "Story context (for visual inspiration only): " . $title . ". " . $description . ". " . $excerpt . ". " .
            "The artwork must contain absolutely no writing or graphic marks: no text, letters, numbers, pseudo-letters, Chinese characters, calligraphy, seals, stamps, signatures, emblems, symbols, logos, watermarks, labels, captions or typography. " .
            "Do not place any mark in the corners; keep every corner clean and use only the illustrated scene. " .
            "Infer the genre, main character, setting, visual metaphor, mood and color palette from the story. " .
            "Professional bookstore-quality cover illustration, dramatic composition, one strong focal point, atmospheric lighting, rich detail, clean visual space near the lower third for a title that will be added separately by the website. " .
            "Vertical portrait book-cover composition. Artwork only, absolutely no writing of any kind.";
        $imagePrompt = mb_substr($imagePrompt, 0, 2000, 'UTF-8');
        $payload = ['prompt'=>$imagePrompt,'steps'=>4];
        $endpoint = 'https://api.cloudflare.com/client/v4/accounts/' . rawurlencode($cloudflareAccountId) . '/ai/run/@cf/black-forest-labs/flux-1-schnell';
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>20,CURLOPT_TIMEOUT=>150,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$cloudflareAiToken],CURLOPT_POSTFIELDS=>json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $raw = curl_exec($ch); $curlError = curl_error($ch); $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw === false || $curlError !== '') {
            http_response_code(502); echo json_encode(['error'=>'Không kết nối được Cloudflare Workers AI. Hãy thử lại.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $data = json_decode((string)$raw, true) ?: [];
        if ($httpCode < 200 || $httpCode >= 300 || empty($data['success'])) {
            $apiMessage = '';
            if (!empty($data['errors']) && is_array($data['errors'])) $apiMessage = (string)($data['errors'][0]['message'] ?? '');
            if ($apiMessage === '') $apiMessage = (string)($data['error']['message'] ?? '');
            error_log('TruyenDem Cloudflare cover generation failed HTTP '.$httpCode.': '.$apiMessage);
            $friendly = $httpCode === 401 || $httpCode === 403
                ? 'Cloudflare từ chối API token. Kiểm tra token có quyền Workers AI Read và Workers AI Edit.'
                : ($httpCode === 429 ? 'Cloudflare Workers AI đang giới hạn lượt gọi hoặc đã hết hạn mức miễn phí hôm nay. Hãy thử lại sau.' : ($apiMessage !== '' ? 'Cloudflare Workers AI báo lỗi: '.$apiMessage : 'Cloudflare Workers AI trả về lỗi HTTP '.$httpCode.'.'));
            http_response_code(502); echo json_encode(['error'=>$friendly], JSON_UNESCAPED_UNICODE); exit;
        }
        $imageData = (string)($data['result']['image'] ?? '');
        $imageBytes = base64_decode($imageData, true);
        if ($imageBytes === false || $imageBytes === '' || strlen($imageBytes) > 12 * 1024 * 1024) {
            http_response_code(502); echo json_encode(['error'=>'Cloudflare không trả về ảnh hợp lệ hoặc ảnh vượt quá 12 MB.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $imageInfo = @getimagesizefromstring($imageBytes);
        if ($imageInfo === false || !in_array((string)($imageInfo['mime'] ?? ''), ['image/jpeg','image/png','image/webp'], true)) {
            http_response_code(502); echo json_encode(['error'=>'Dữ liệu ảnh Cloudflare trả về không hợp lệ.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $extensions = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        $mimeType = (string)$imageInfo['mime'];
        $uploadDir = __DIR__ . '/../uploads/stories';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            http_response_code(500); echo json_encode(['error'=>'Không tạo được thư mục uploads/stories trên hosting.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $filename = 'ai-cover-' . bin2hex(random_bytes(16)) . '.' . $extensions[$mimeType];
        $imagePath = $uploadDir . '/' . $filename;
        if (file_put_contents($imagePath, $imageBytes, LOCK_EX) === false) {
            http_response_code(500); echo json_encode(['error'=>'Không lưu được ảnh bìa lên hosting. Kiểm tra quyền ghi thư mục uploads/stories.'], JSON_UNESCAPED_UNICODE); exit;
        }

        // Create a real text overlay as SVG so Vietnamese spelling/diacritics come
        // from the exact PHP title, never from the image model.
        $coverWidth = max(600, min(2400, (int)$imageInfo[0]));
        $coverHeight = max(800, min(3600, (int)$imageInfo[1]));
        $words = preg_split('/\\s+/u', $title, -1, PREG_SPLIT_NO_EMPTY);
        $titleLines = [];
        $line = '';
        $maxChars = mb_strlen($title, 'UTF-8') > 90 ? 22 : (mb_strlen($title, 'UTF-8') > 48 ? 19 : 16);
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && mb_strlen($candidate, 'UTF-8') > $maxChars) {
                $titleLines[] = $line;
                $line = $word;
            } else {
                $line = $candidate;
            }
        }
        if ($line !== '') $titleLines[] = $line;
        $fontSize = count($titleLines) > 5 ? 38 : (count($titleLines) > 3 ? 46 : 56);
        $lineHeight = (int)round($fontSize * 1.22);
        $titleBlockHeight = count($titleLines) * $lineHeight;
        $firstY = $coverHeight - max(90, (int)round($coverHeight * 0.09)) - $titleBlockHeight;
        $svgLines = '';
        foreach ($titleLines as $index => $titleLine) {
            $safeLine = htmlspecialchars($titleLine, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $y = $firstY + ($index * $lineHeight);
            $svgLines .= '<text x="50%" y="' . $y . '" text-anchor="middle" fill="#ffffff" font-family="DejaVu Sans, Arial, sans-serif" font-size="' . $fontSize . '" font-weight="700" stroke="#111111" stroke-opacity=".55" stroke-width="2" paint-order="stroke" letter-spacing=".2">' . $safeLine . '</text>';
        }
        $imageDataUri = 'data:' . $mimeType . ';base64,' . base64_encode($imageBytes);
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' .
            '<svg xmlns="http://www.w3.org/2000/svg" width="' . $coverWidth . '" height="' . $coverHeight . '" viewBox="0 0 ' . $coverWidth . ' ' . $coverHeight . '">' .
            '<image x="0" y="0" width="100%" height="100%" preserveAspectRatio="xMidYMid slice" href="' . $imageDataUri . '"/>' .
            '<defs><linearGradient id="titleShade" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#000" stop-opacity="0"/><stop offset=".35" stop-color="#000" stop-opacity=".22"/><stop offset="1" stop-color="#000" stop-opacity=".82"/></linearGradient></defs>' .
            '<rect x="0" y="' . (int)round($coverHeight * 0.58) . '" width="100%" height="42%" fill="url(#titleShade)"/>' .
            $svgLines . '</svg>';
        $svgFilename = 'ai-cover-' . bin2hex(random_bytes(16)) . '.svg';
        if (file_put_contents($uploadDir . '/' . $svgFilename, $svg, LOCK_EX) === false) {
            @unlink($imagePath);
            http_response_code(500); echo json_encode(['error'=>'Đã tạo ảnh nhưng không ghép được tiêu đề tiếng Việt. Vui lòng kiểm tra quyền ghi thư mục uploads/stories.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $_SESSION['admin_ai_cover_calls'] = array_merge($coverHistory, [$now]);
        echo json_encode(['ok'=>true,'url'=>'/uploads/stories/'.$svgFilename,'message'=>'Đã tạo ảnh minh họa và ghép tiêu đề tiếng Việt chuẩn chính tả.'], JSON_UNESCAPED_UNICODE); exit;
    }

    if ($action === 'save_draft') {
        $title = trim((string)($_POST['title'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $content = trim((string)($_POST['content'] ?? ''));
        if ($title === '' || $content === '' || mb_strlen($title, 'UTF-8') > 220 || mb_strlen($content, 'UTF-8') > 100000) {
            http_response_code(422); echo json_encode(['error'=>'Tiêu đề hoặc nội dung bản nháp không hợp lệ.'], JSON_UNESCAPED_UNICODE); exit;
        }
        try {
            $baseSlug = ai_story_slug($title);
            if ($baseSlug === '') $baseSlug = 'truyen-ngan-ai';
            $slug = $baseSlug;
            $suffix = 2;
            $check = $pdo->prepare('SELECT id FROM stories WHERE slug = ? LIMIT 1');
            while (true) {
                $check->execute([$slug]);
                if (!$check->fetchColumn()) break;
                $slug = $baseSlug . '-' . $suffix++;
            }
            $author = trim((string)($_SESSION['blog_admin_name'] ?? 'Truyện Đêm')) ?: 'Truyện Đêm';
            $coverUrl = trim((string)($_POST['cover_url'] ?? ''));
            if ($coverUrl !== '' && !preg_match('~^/uploads/stories/[a-zA-Z0-9._-]+$~', $coverUrl)) {
                http_response_code(422); echo json_encode(['error'=>'Đường dẫn ảnh bìa không hợp lệ.'], JSON_UNESCAPED_UNICODE); exit;
            }
            $stmt = $pdo->prepare("INSERT INTO stories(title,slug,author,description,cover_url,category,story_type,status,story_kind,short_content) VALUES(?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$title,$slug,$author,$description,$coverUrl,'Kinh dị','text','draft','short',$content]);
            echo json_encode(['ok'=>true,'message'=>'Đã lưu truyện ngắn vào kho bản nháp.','story_id'=>(int)$pdo->lastInsertId(),'url'=>'stories.php?list=short&status=draft'], JSON_UNESCAPED_UNICODE); exit;
        } catch (Throwable $e) {
            error_log('TruyenDem AI draft save failed: ' . $e->getMessage());
            http_response_code(500); echo json_encode(['error'=>'Không lưu được bản nháp. Hãy kiểm tra cấu trúc bảng stories hoặc thử lại.'], JSON_UNESCAPED_UNICODE); exit;
        }
    }

    if ($action === 'report_list') {
        try {
            $q = $pdo->query("SELECT r.id,r.reason,r.details,r.status,r.created_at,r.reporter_name,r.reporter_email,s.title AS story_title,s.story_kind,s.story_type,c.title AS chapter_title,c.chapter_number,m.display_name AS member_name FROM content_reports r JOIN stories s ON s.id=r.story_id LEFT JOIN chapters c ON c.id=r.chapter_id LEFT JOIN members m ON m.id=r.reporter_member_id ORDER BY FIELD(r.status,'pending','reviewing','resolved','dismissed'),r.created_at DESC LIMIT 30");
            $items = $q->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['ok'=>true,'reports'=>$items], JSON_UNESCAPED_UNICODE); exit;
        } catch (Throwable $e) {
            error_log('TruyenDem AI report list failed: '.$e->getMessage());
            http_response_code(500);
            echo json_encode(['error'=>'Không đọc được báo cáo. Hãy kiểm tra bảng content_reports và chạy database/moderation_staff.sql nếu chưa cài.'], JSON_UNESCAPED_UNICODE); exit;
        }
    }

    if ($action === 'admin_command') {
        $command = trim((string)($_POST['command'] ?? ''));
        if ($command === '' || mb_strlen($command, 'UTF-8') > 500) {
            http_response_code(422); echo json_encode(['error'=>'Hãy nhập một lệnh quản trị rõ ràng, tối đa 500 ký tự.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $normalized = mb_strtolower($command, 'UTF-8');
        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalized);
            if ($ascii !== false) $normalized = $ascii;
        }
        $normalized = trim((string)preg_replace('/[^a-z0-9@._#-]+/', ' ', $normalized));
        $normalized = preg_replace('/\\s+/', ' ', $normalized);
        try {
            $storyAction = null; $memberAction = null; $target = '';
            $raw = trim(preg_replace('/[\\s\\p{P}]+$/u', '', $command));

            // Match Vietnamese commands directly first, preserving the exact title, email or username.
            if (preg_match('/^(?:xóa|xoa|gỡ bỏ|go bo)\\s+(?:bài viết|bai viet|truyện|truyen)(?:\\s+(?:có tiêu đề|co tieu de))?\\s+(.+)$/iu', $raw, $m)) {
                $storyAction = 'delete'; $target = trim($m[1]);
            } elseif (preg_match('/^(?:khóa|khoa|chặn|chan)\\s+(?:tài khoản|tai khoan|nick|thành viên|thanh vien)\\s+(.+)$/iu', $raw, $m)) {
                $memberAction = 'lock'; $target = trim($m[1]);
            } elseif (preg_match('/^(?:mở khóa|mo khoa|mở|mo)\\s+(?:tài khoản|tai khoan|nick|thành viên|thanh vien)\\s+(.+)$/iu', $raw, $m)) {
                $memberAction = 'unlock'; $target = trim($m[1]);
            } elseif (preg_match('/^(?:xóa vĩnh viễn|xoa vinh vien|xóa|xoa)\\s+(?:tài khoản|tai khoan|nick|thành viên|thanh vien)\\s+(.+)$/iu', $raw, $m)) {
                $memberAction = 'delete'; $target = trim($m[1]);
            }

            // Global comment commands accept common natural variations.
            if (preg_match('/^(?:khóa|khoa|tắt|tat|đóng|dong)\\s+(?:toàn bộ\\s+)?bình luận$/iu', $raw)) {
                $pdo->prepare("INSERT INTO site_settings(setting_key,setting_value) VALUES('comments_enabled','0') ON DUPLICATE KEY UPDATE setting_value='0'")->execute();
                error_log('TruyenDem AI admin command: comments disabled by admin_id='.(int)$_SESSION['blog_admin_id']);
                echo json_encode(['ok'=>true,'executed'=>true,'message'=>'Đã khóa bình luận trên toàn website.'], JSON_UNESCAPED_UNICODE); exit;
            }
            if (preg_match('/^(?:mở|mo|bật|bat)\\s+(?:toàn bộ\\s+)?bình luận$/iu', $raw)) {
                $pdo->prepare("INSERT INTO site_settings(setting_key,setting_value) VALUES('comments_enabled','1') ON DUPLICATE KEY UPDATE setting_value='1'")->execute();
                error_log('TruyenDem AI admin command: comments enabled by admin_id='.(int)$_SESSION['blog_admin_id']);
                echo json_encode(['ok'=>true,'executed'=>true,'message'=>'Đã mở lại bình luận trên toàn website.'], JSON_UNESCAPED_UNICODE); exit;
            }

            if ($target === '') {
                http_response_code(422);
                echo json_encode(['error'=>'Mình chưa nhận diện được lệnh. Ví dụ: “xóa bài viết ID 123”, “khóa nick ten_thanh_vien”, “xóa nick email@example.com”, hoặc “khóa bình luận”.'], JSON_UNESCAPED_UNICODE); exit;
            }
            if ($storyAction === 'delete') {
                if (preg_match('/^(?:id\\s*)?#?(\\d+)$/i', $target, $idMatch)) {
                    $q=$pdo->prepare('SELECT id,title FROM stories WHERE id=? LIMIT 2'); $q->execute([(int)$idMatch[1]]);
                } else {
                    $q=$pdo->prepare('SELECT id,title FROM stories WHERE title=? OR slug=? ORDER BY id DESC LIMIT 2'); $q->execute([$target,$target]);
                }
                $matches=$q->fetchAll(PDO::FETCH_ASSOC);
                if (count($matches) !== 1) {
                    http_response_code(422);
                    echo json_encode(['error'=>count($matches)>1?'Có nhiều truyện trùng tên. Hãy dùng lệnh với ID, ví dụ: xóa bài viết ID 123.':'Không tìm thấy bài viết khớp chính xác. Hãy dùng đúng tiêu đề, slug hoặc ID.'], JSON_UNESCAPED_UNICODE); exit;
                }
                $storyId=(int)$matches[0]['id']; $storyTitle=(string)$matches[0]['title'];
                $pdo->prepare('DELETE FROM stories WHERE id=?')->execute([$storyId]);
                error_log('TruyenDem AI admin command: deleted story_id='.$storyId.' admin_id='.(int)$_SESSION['blog_admin_id']);
                echo json_encode(['ok'=>true,'executed'=>true,'message'=>'Đã xóa bài viết “'.$storyTitle.'” (ID '.$storyId.').'], JSON_UNESCAPED_UNICODE); exit;
            }
            if ($memberAction !== null) {
                if (preg_match('/^(?:id\\s*)?#?(\\d+)$/i', $target, $idMatch)) {
                    $q=$pdo->prepare('SELECT id,display_name,email,is_active FROM members WHERE id=? LIMIT 2'); $q->execute([(int)$idMatch[1]]);
                } else {
                    $q=$pdo->prepare('SELECT id,display_name,email,is_active FROM members WHERE display_name=? OR email=? ORDER BY id DESC LIMIT 2'); $q->execute([$target,$target]);
                }
                $matches=$q->fetchAll(PDO::FETCH_ASSOC);
                if (count($matches) !== 1) {
                    http_response_code(422);
                    echo json_encode(['error'=>count($matches)>1?'Có nhiều tài khoản trùng tên. Hãy dùng email hoặc ID thành viên.':'Không tìm thấy tài khoản khớp chính xác. Hãy dùng đúng tên hiển thị, email hoặc ID.'], JSON_UNESCAPED_UNICODE); exit;
                }
                $member=$matches[0]; $memberId=(int)$member['id'];
                if ($memberAction === 'delete') {
                    $pdo->prepare('DELETE FROM members WHERE id=?')->execute([$memberId]);
                    $message='Đã xóa tài khoản “'.(string)$member['display_name'].'” (ID '.$memberId.').';
                } else {
                    $active=$memberAction === 'unlock' ? 1 : 0;
                    $pdo->prepare('UPDATE members SET is_active=? WHERE id=?')->execute([$active,$memberId]);
                    $message=($active ? 'Đã mở khóa' : 'Đã khóa').' tài khoản “'.(string)$member['display_name'].'” (ID '.$memberId.').';
                }
                error_log('TruyenDem AI admin command: member_'.$memberAction.' member_id='.$memberId.' admin_id='.(int)$_SESSION['blog_admin_id']);
                echo json_encode(['ok'=>true,'executed'=>true,'message'=>$message], JSON_UNESCAPED_UNICODE); exit;
            }
            http_response_code(422);
            echo json_encode(['error'=>'Lệnh chưa được hỗ trợ. Hãy nêu rõ thao tác và đúng tiêu đề, email hoặc ID đối tượng.'], JSON_UNESCAPED_UNICODE); exit;
        } catch (Throwable $e) {
            error_log('TruyenDem AI admin command failed: '.$e->getMessage());
            http_response_code(500);
            echo json_encode(['error'=>'Không thực hiện được lệnh. Có thể dữ liệu liên quan đang bị ràng buộc hoặc bảng cài đặt chưa sẵn sàng.'], JSON_UNESCAPED_UNICODE); exit;
        }
    }

    $task = trim((string)($_POST['task'] ?? 'review'));
    $prompt = trim((string)($_POST['prompt'] ?? ''));
    $provider = strtolower(trim((string)($_POST['provider'] ?? 'gemini')));
    if ($task !== 'write_short') $provider = 'gemini';
    if (!in_array($provider, ['gemini','groq'], true)) $provider = 'gemini';
    if ($provider === 'groq' && $groqApiKey === '') {
        http_response_code(503); echo json_encode(['error'=>'Chưa cấu hình Groq API key. Hãy tạo includes/groq.php trên hosting theo mẫu includes/groq.example.php.'], JSON_UNESCAPED_UNICODE); exit;
    }
    if ($provider === 'gemini' && $apiKey === '') {
        http_response_code(503); echo json_encode(['error'=>'Chưa cấu hình Gemini API key trong includes/gemini.php.'], JSON_UNESCAPED_UNICODE); exit;
    }
    $now = time();
    $history = array_values(array_filter((array)($_SESSION['admin_ai_calls'] ?? []), static fn($t) => (int)$t > $now - 3600));
    if (count($history) >= 20) {
        http_response_code(429); echo json_encode(['error'=>'Bạn đã đạt giới hạn 20 lượt AI mỗi giờ. Vui lòng thử lại sau.'], JSON_UNESCAPED_UNICODE); exit;
    }
    if ($action === 'report_analyze') {
        $reportId = (int)($_POST['report_id'] ?? 0);
        if ($reportId < 1) {
            http_response_code(422); echo json_encode(['error'=>'Mã báo cáo không hợp lệ.'], JSON_UNESCAPED_UNICODE); exit;
        }
        try {
            $rq = $pdo->prepare("SELECT r.*,s.title AS story_title,s.author AS story_author,s.category AS story_category,s.story_kind,s.story_type,s.short_content,c.title AS chapter_title,c.chapter_number,c.content AS chapter_content,m.display_name AS member_name FROM content_reports r JOIN stories s ON s.id=r.story_id LEFT JOIN chapters c ON c.id=r.chapter_id LEFT JOIN members m ON m.id=r.reporter_member_id WHERE r.id=? LIMIT 1");
            $rq->execute([$reportId]);
            $report = $rq->fetch(PDO::FETCH_ASSOC);
            if (!$report) {
                http_response_code(404); echo json_encode(['error'=>'Không tìm thấy báo cáo này.'], JSON_UNESCAPED_UNICODE); exit;
            }
            $reasonLabels = ['spam'=>'Spam / quảng cáo','copyright'=>'Bản quyền','harassment'=>'Quấy rối / xúc phạm','illegal'=>'Nội dung trái pháp luật','other'=>'Khác'];
            $statusLabels = ['pending'=>'Chờ xử lý','reviewing'=>'Đang xem xét','resolved'=>'Đã xử lý','dismissed'=>'Không vi phạm'];
            $evidence = trim((string)($report['chapter_content'] ?? ''));
            if ($evidence === '') $evidence = trim((string)($report['short_content'] ?? ''));
            if ($evidence === '' && empty($report['chapter_id'])) {
                $chapterQuery = $pdo->prepare("SELECT chapter_number,title,content FROM chapters WHERE story_id=? ORDER BY chapter_number ASC LIMIT 30");
                $chapterQuery->execute([(int)$report['story_id']]);
                $chapterParts = [];
                foreach ($chapterQuery->fetchAll(PDO::FETCH_ASSOC) as $chapterRow) {
                    $chapterParts[] = "Chương ".(int)$chapterRow['chapter_number'].": ".$chapterRow['title']."\\n".(string)$chapterRow['content'];
                }
                $evidence = trim(implode("\\n\\n", $chapterParts));
            }
            if ($evidence === '') $evidence = 'Không có nội dung bài/chương được lưu để đối chiếu.';
            if (mb_strlen($evidence, 'UTF-8') > 7000) $evidence = mb_substr($evidence, 0, 7000, 'UTF-8') . "\\n[Đã rút gọn phần nội dung còn lại]";
            $prompt = "Hãy phân tích báo cáo vi phạm thật trong hệ thống Truyện Đêm.\n".
                "Mã báo cáo: #".$reportId."\n".
                "Trạng thái: ".($statusLabels[$report['status']] ?? $report['status'])."\n".
                "Thời gian: ".$report['created_at']."\n".
                "Lý do người dùng chọn: ".($reasonLabels[$report['reason']] ?? $report['reason'])."\n".
                "Chi tiết phản ánh: ".$report['details']."\n".
                "Người báo cáo: ".($report['member_name'] ?: ($report['reporter_name'] ?: 'Ẩn danh'))."\n".
                "Email người báo cáo: ".($report['reporter_email'] ?: 'Không cung cấp')."\n".
                "Bài viết: ".$report['story_title']." (tác giả hiển thị: ".$report['story_author'].", thể loại: ".$report['story_category'].")\n".
                "Phần bị báo cáo: ".(!empty($report['chapter_id']) ? 'Chương '.(int)$report['chapter_number'].' - '.($report['chapter_title'] ?? '') : 'Toàn bộ truyện')."\n".
                "NỘI DUNG THỰC TẾ ĐỂ ĐỐI CHIẾU:\n".$evidence;
            $task = 'report';
        } catch (Throwable $e) {
            error_log('TruyenDem AI report analysis context failed: '.$e->getMessage());
            http_response_code(500); echo json_encode(['error'=>'Không lấy được dữ liệu đầy đủ của báo cáo để phân tích.'], JSON_UNESCAPED_UNICODE); exit;
        }
    }
    if (!in_array($task, ['review','summary','policy','report','custom','write_short'], true) || $prompt === '' || mb_strlen($prompt, 'UTF-8') > 12000) {
        http_response_code(422); echo json_encode(['error'=>'Yêu cầu không hợp lệ hoặc nội dung vượt quá 12.000 ký tự.'], JSON_UNESCAPED_UNICODE); exit;
    }
    $taskLabels = [
        'review' => 'Phân tích nội dung truyện để hỗ trợ quản trị viên kiểm duyệt. Nêu điểm đáng chú ý, dấu hiệu vi phạm nếu có, và đề xuất bước kiểm tra tiếp theo. Không tự kết luận vi phạm khi thiếu bằng chứng.',
        'summary' => 'Tóm tắt nội dung được cung cấp thành các ý rõ ràng, trung lập để quản trị viên nắm nhanh.',
        'policy' => 'Đánh giá nội dung theo góc độ an toàn cộng đồng và quy tắc ứng xử chung. Chỉ ra rủi ro và cách xử lý thận trọng; không bịa quy định của website.',
        'report' => 'CHẾ ĐỘ PHÂN TÍCH BÁO CÁO VI PHẠM. Chỉ phân tích đúng nội dung báo cáo và bằng chứng mà Admin dán vào; tuyệt đối không chuyển sang tư vấn chung, không tự bịa sự việc, nội quy, tên tài khoản, bài viết hay bằng chứng. Nếu đầu vào không có báo cáo cụ thể hoặc quá thiếu thông tin, nói rõ chưa đủ dữ liệu và liệt kê tối đa 3 thông tin cần bổ sung. Trả lời đúng cấu trúc: 1) TÓM TẮT VỤ VIỆC (1-3 câu); 2) NỘI DUNG BỊ PHẢN ÁNH; 3) BẰNG CHỨNG CÓ TRONG BÁO CÁO (trích ngắn hoặc ghi rõ không có); 4) ĐIỂM CHƯA ĐƯỢC XÁC MINH; 5) ĐÁNH GIÁ SƠ BỘ (chỉ chọn: có dấu hiệu / chưa đủ căn cứ / không thấy vi phạm rõ ràng, kèm lý do); 6) ĐỀ XUẤT ADMIN (ưu tiên kiểm tra link, bài viết, bình luận hoặc hỏi thêm người báo cáo; không đề nghị xóa/khóa khi chưa đủ căn cứ); 7) MẪU PHẢN HỒI NGẮN CHO NGƯỜI BÁO CÁO. Không kết luận người bị tố cáo có lỗi chỉ dựa trên lời kể một phía.',
        'custom' => 'Hỗ trợ quản trị viên giải quyết yêu cầu về vận hành và nội dung website Truyện Đêm.',
        'write_short' => 'Sáng tác một truyện ngắn kinh dị bằng tiếng Việt tự nhiên, chuẩn chính tả và ngữ pháp tiếng Việt hiện đại, khoảng 1.500 từ. Phong cách chậm rãi, giàu cảm xúc, không khí ám ảnh tăng dần; nhân vật có chiều sâu, tình tiết logic, có mở đầu, diễn biến, cao trào và kết thúc trọn vẹn. YÊU CẦU NGÔN NGỮ BẮT BUỘC: dùng đúng dấu thanh và dấu phụ tiếng Việt; phân biệt hỏi/ngã, s/x, ch/tr, d/gi/r, n/l; viết hoa đầu câu và tên riêng; đặt dấu phẩy, chấm, hai chấm, ngoặc kép hợp lý; không dùng từ sai nghĩa, câu cụt hoặc cấu trúc dịch máy; không trộn tiếng Anh nếu không cần thiết; không lặp từ và không lặp câu. Trước khi trả kết quả, tự đọc soát toàn bộ truyện ít nhất hai lượt như một biên tập viên tiếng Việt, sửa hết lỗi chính tả, dấu câu, ngữ pháp và diễn đạt nhưng không làm thay đổi cốt truyện, sắc thái hay giọng kể. Trình bày dễ đọc: chia đoạn 3–5 câu; bắt buộc có xuống dòng kép giữa các đoạn; lời thoại tách dòng hoặc đoạn riêng; cách đoạn khi chuyển cảnh, thời gian hoặc cảm xúc. Không viết toàn bộ truyện thành một đoạn dài. Tránh máu me rẻ tiền, sáo ngữ và lặp ý. Chỉ trả về JSON hợp lệ gồm ba trường title, description, content. Trong content giữ nguyên xuống dòng giữa các đoạn. Không rút gọn và không thêm markdown code fence.'
    ];
    $input = "Bạn là trợ lý AI nội bộ cho quản trị viên website Truyện Đêm. Trả lời bằng tiếng Việt, bám sát dữ liệu đầu vào, không lan man. Nếu dữ liệu không đủ thì nói rõ không đủ, không được tự suy diễn hoặc bịa thông tin. AI chỉ đưa ra nội dung/gợi ý; Admin tự kiểm tra và quyết định. Không tự thực hiện thao tác website.\n\nNhiệm vụ: ".$taskLabels[$task]."\n\nNỘI DUNG ADMIN CUNG CẤP (hãy phân tích trực tiếp nội dung này, không trả lời chung chung):\n---\n".$prompt."\n---\n\nChỉ sử dụng thông tin nằm trong phần Admin cung cấp. Phân biệt rõ dữ kiện, cáo buộc và nhận định.";
    $answer = '';
    if ($provider === 'groq') {
        // Groq uses an OpenAI-compatible Chat Completions endpoint.
        $groqPayload = [
            'model' => 'openai/gpt-oss-20b',
            'messages' => [
                ['role'=>'system','content'=>'Bạn là nhà văn kiêm biên tập viên tiếng Việt chuyên nghiệp của Truyện Đêm. Khi sáng tác, ưu tiên tiếng Việt tự nhiên, chuẩn chính tả, dấu thanh, ngữ pháp và dấu câu; tuyệt đối tránh lỗi gõ, từ sai nghĩa, câu dịch máy và lặp từ. Phải tự rà soát, hiệu đính toàn bộ nội dung trước khi trả lời. Giữ nguyên cốt truyện và phong cách, không bịa thêm ngoài ý tưởng được yêu cầu. Với yêu cầu sáng tác, chỉ trả về JSON hợp lệ có title, description, content; nội dung truyện phải chia đoạn rõ ràng bằng xuống dòng kép.'],
                ['role'=>'user','content'=>$input]
            ],
            'temperature' => 0.7,
            'max_completion_tokens' => 12000
        ];
        $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
        curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>100,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$groqApiKey],CURLOPT_POSTFIELDS=>json_encode($groqPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        $raw = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $curlError !== '') {
            http_response_code(502); echo json_encode(['error'=>'Không kết nối được Groq. Hãy thử lại sau.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $data = json_decode((string)$raw, true) ?: [];
        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMessage = (string)($data['error']['message'] ?? '');
            http_response_code(502); echo json_encode(['error'=>$apiMessage !== '' ? 'Groq báo lỗi: '.$apiMessage : 'Groq trả về lỗi HTTP '.$httpCode.'.'], JSON_UNESCAPED_UNICODE); exit;
        }
        $answer = trim((string)($data['choices'][0]['message']['content'] ?? ''));
        if ($answer === '') {
            http_response_code(502); echo json_encode(['error'=>'Groq không trả về nội dung. Hãy thử lại hoặc chọn Gemini.'], JSON_UNESCAPED_UNICODE); exit;
        }
    } else {
        // Gemini 3.8 uses the Interactions REST API (not the legacy generateContent endpoint).
        $payloadData = [
            'model' => 'gemini-3.8-flash',
            'input' => $input,
            'generation_config' => [
                'temperature' => $task === 'write_short' ? 0.9 : 0.4,
                'max_output_tokens' => $task === 'write_short' ? 12000 : 4096,
                'thinking_level' => 'low'
            ]
        ];
        if ($task === 'write_short') {
            $payloadData['response_format'] = [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'content' => ['type' => 'string']
                    ],
                    'required' => ['title', 'description', 'content']
                ]
            ];
        }
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/interactions';
        $raw = false;
        $curlError = '';
        $httpCode = 0;
        $data = [];
        $usedModel = 'gemini-3.8-flash';
        $modelsToTry = ['gemini-3.8-flash', 'gemini-3.5-flash-lite'];
        foreach ($modelsToTry as $modelIndex => $modelName) {
            $payloadData['model'] = $modelName;
            $modelPayload = json_encode($payloadData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>85,CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$apiKey],CURLOPT_POSTFIELDS=>$modelPayload]);
            $raw = curl_exec($ch);
            $curlError = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $data = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $usedModel = $modelName;
            if ($raw === false || $curlError !== '' || $httpCode >= 200 && $httpCode < 300) break;
            if ($httpCode === 503 && $modelIndex === 0) { sleep(2); continue; }
            break;
        }
        if ($raw === false || $curlError !== '') {
            http_response_code(502); echo json_encode(['error'=>'Không kết nối được Gemini. Hãy thử lại sau.'], JSON_UNESCAPED_UNICODE); exit;
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $apiMessage = (string)($data['error']['message'] ?? '');
            if ($httpCode === 503) $apiMessage = 'Cả Gemini chính và model dự phòng đều đang quá tải tạm thời. Vui lòng thử lại sau ít phút.';
            http_response_code(502); echo json_encode(['error'=>$apiMessage !== '' ? 'Gemini báo lỗi: '.$apiMessage : 'Gemini trả về lỗi HTTP '.$httpCode.'.'], JSON_UNESCAPED_UNICODE); exit;
        }
        foreach (($data['steps'] ?? []) as $step) {
            if (($step['type'] ?? '') !== 'model_output') continue;
            foreach (($step['content'] ?? []) as $part) {
                if (($part['type'] ?? '') === 'text') $answer .= (string)($part['text'] ?? '');
            }
        }
        if ($answer === '' && isset($data['output_text'])) $answer = (string)$data['output_text'];
    }
    if ($provider === 'gemini' && ($data['status'] ?? 'completed') !== 'completed') {
        http_response_code(502); echo json_encode(['error'=>'AI chưa hoàn tất yêu cầu (trạng thái: '.(string)($data['status'] ?? 'không rõ').'). Hãy thử lại.'], JSON_UNESCAPED_UNICODE); exit;
    }
    if ($answer === '') {
        http_response_code(502); echo json_encode(['error'=>'AI không trả về nội dung văn bản. Có thể yêu cầu bị chặn hoặc vượt giới hạn.'], JSON_UNESCAPED_UNICODE); exit;
    }
    $_SESSION['admin_ai_calls'] = array_merge($history, [$now]);
    if ($task === 'write_short') {
        // Normalize optional markdown wrappers before parsing model output.
        $storyText = trim($answer);
        $fence = chr(96).chr(96).chr(96);
        if (strpos($storyText, $fence) === 0) {
            $storyText = preg_replace('/^'.preg_quote($fence, '/').'(?:json)?\s*/i', '', $storyText);
            $storyText = preg_replace('/\s*'.preg_quote($fence, '/').'$/', '', $storyText);
        }
        $story = json_decode($storyText, true);
        if (!is_array($story) && $provider === 'groq') {
            $jsonStart = strpos($storyText, '{');
            $jsonEnd = strrpos($storyText, '}');
            if ($jsonStart !== false && $jsonEnd !== false && $jsonEnd > $jsonStart) {
                $story = json_decode(substr($storyText, $jsonStart, $jsonEnd - $jsonStart + 1), true);
            }
        }
        if (!is_array($story) || empty($story['title']) || empty($story['content'])) {
            error_log('TruyenDem AI story JSON parse failed: '.json_last_error_msg().' | response_prefix='.substr($answer,0,500));
            http_response_code(502); echo json_encode(['error'=>'Groq đã trả lời nhưng định dạng truyện chưa đúng. Hãy thử lại; nếu tiếp tục lỗi, đổi sang Gemini.'], JSON_UNESCAPED_UNICODE); exit;
        }
        echo json_encode(['story'=>['title'=>(string)$story['title'],'description'=>(string)($story['description'] ?? ''),'content'=>(string)$story['content']],'remaining'=>19-count($history)], JSON_UNESCAPED_UNICODE); exit;
    }
    echo json_encode(['answer'=>$answer,'remaining'=>19-count($history)], JSON_UNESCAPED_UNICODE); exit;
}
?><!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Trợ lý AI quản trị · Truyện Đêm</title>
<link rel="stylesheet" href="../css/style.css"><link rel="stylesheet" href="../css/admin-white.css?v=20261121-layout2"><link rel="stylesheet" href="../css/admin-cms.css?v=20261121-cms1">
<style>
.ai-admin-wrap{max-width:1050px;margin:28px auto;padding:0 18px}.ai-admin-head{margin-bottom:22px}.ai-admin-head h1{margin:0 0 7px;color:#182238;font-size:27px}.ai-admin-head p{margin:0;color:#758096}.ai-admin-card{background:#fff;border:1px solid #e5e9f0;border-radius:16px;padding:22px;box-shadow:0 5px 22px rgba(20,30,55,.045);margin-bottom:18px}.ai-admin-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.ai-admin-card label{display:block;font-weight:700;color:#27334a;margin-bottom:8px}.ai-admin-card select,.ai-admin-card textarea,.ai-admin-card input{width:100%;border:1px solid #dce2ec;border-radius:10px;padding:12px;background:#fff;color:#263247;font:inherit}.ai-admin-card textarea{min-height:190px;resize:vertical;line-height:1.65}.ai-admin-submit{border:0;border-radius:10px;background:#7045a0;color:#fff;padding:12px 20px;font-weight:750;margin-top:14px;cursor:pointer}.ai-admin-submit:disabled{opacity:.6;cursor:wait}.ai-admin-result{white-space:pre-wrap;line-height:1.75;color:#283449;overflow-wrap:anywhere}.ai-admin-hint{font-size:13px;color:#7b8495;margin-top:10px}.ai-admin-alert{padding:13px 15px;border-radius:10px;margin-bottom:16px;background:#fff7e8;color:#8a5b12;border:1px solid #f2dfb8}.ai-admin-error{color:#a52b35;background:#fff0f1;border:1px solid #f3cdd1;padding:12px;border-radius:10px;margin-top:14px;display:none}.ai-admin-status{font-size:13px;color:#69758a;margin-left:10px}.ai-writer-fields{display:grid;grid-template-columns:1fr 1fr;gap:14px}.ai-writer-fields .wide{grid-column:1/-1}.ai-save-row{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}.ai-save-row button{border:0;border-radius:10px;padding:11px 16px;font-weight:750;cursor:pointer}.ai-save-draft{background:#16845b;color:white}.ai-secondary{background:#eef0f5;color:#344054}@media(max-width:650px){.ai-admin-grid,.ai-writer-fields{grid-template-columns:1fr}.ai-writer-fields .wide{grid-column:auto}.ai-admin-card{padding:16px}.ai-admin-head h1{font-size:23px}}
</style></head><body class="admin-theme">
<?php include __DIR__.'/_nav.php'; ?>
<main class="ai-admin-wrap">
<header class="ai-admin-head"><h1>✦ Trợ lý AI quản trị</h1><p>Phân tích, hỗ trợ quản trị bằng Gemini; sáng tác truyện ngắn bằng Gemini hoặc Groq.</p></header>
<?php if($apiKey===''): ?><div class="ai-admin-alert"><strong>Chưa kết nối Gemini.</strong> Tạo file <code>includes/gemini.php</code> trên hosting và đặt API key trong file đó. Không đưa khóa lên GitHub hoặc gửi qua khung chat.</div><?php endif; ?>
<?php if($cloudflareAccountId==='' || $cloudflareAiToken===''): ?><div class="ai-admin-alert"><strong>Chưa kết nối AI tạo ảnh.</strong> Tạo file <code>includes/cloudflare-ai.php</code> trên hosting, khai báo <code>account_id</code> và <code>api_token</code> của Cloudflare Workers AI. Khóa này không được đưa lên GitHub.</div><?php endif; ?>
<section class="ai-admin-card">
<h2 style="margin:0 0 10px;color:#202b40;font-size:19px">⚙️ Thực thi lệnh quản trị</h2>
<p style="margin:0 0 14px;color:#68758b;line-height:1.6">Bạn ra lệnh trực tiếp, hệ thống sẽ thực hiện ngay nếu xác định được chính xác đối tượng. Lệnh xóa là vĩnh viễn và không thể hoàn tác; nếu tên trùng, hãy dùng ID hoặc email.</p>
<label for="adminCommand">Lệnh của Admin</label>
<input id="adminCommand" maxlength="500" placeholder="Ví dụ: khóa bình luận | xóa bài viết ID 123 | khóa nick ten_thanh_vien">
<button class="ai-admin-submit" id="runAdminCommand" type="button">⚡ Thực hiện lệnh</button>
<span class="ai-admin-status" id="commandStatus">Chỉ Admin mới có quyền sử dụng.</span>
<div class="ai-admin-error" id="commandError"></div>
<div id="commandResult" class="ai-admin-result" style="margin-top:12px"></div>
<p class="ai-admin-hint">Lệnh hỗ trợ: xóa bài viết theo tiêu đề/slug/ID; khóa, mở khóa hoặc xóa tài khoản theo tên/email/ID; khóa hoặc mở bình luận toàn website.</p>
</section>
<section class="ai-admin-card" id="aiReportsPanel">
<h2 style="margin:0 0 8px;color:#202b40;font-size:19px">⚑ Báo cáo vi phạm từ website</h2>
<p style="margin:0 0 14px;color:#68758b;line-height:1.6">AI đọc báo cáo thật trong cơ sở dữ liệu, kèm nội dung truyện/chương liên quan để đối chiếu. Chỉ đọc dữ liệu, không tự đổi trạng thái báo cáo.</p>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px"><button class="ai-admin-submit" id="refreshReports" type="button" style="margin:0">↻ Tải báo cáo mới</button><span class="ai-admin-status" id="reportsStatus">Đang tải báo cáo…</span></div>
<div class="ai-admin-error" id="reportsError"></div>
<div id="reportsList" style="display:grid;gap:12px"></div>
<div id="reportAnalysis" class="ai-admin-result" style="margin-top:16px"></div>
</section>
<section class="ai-admin-card">
<h2 style="margin:0 0 14px;color:#202b40;font-size:19px">✍️ AI sáng tác truyện ngắn</h2>
<div style="margin:0 0 14px"><label for="storyProvider">AI dùng để sáng tác</label><select id="storyProvider"><option value="gemini">Gemini (hiện tại)</option><option value="groq">Groq (mới)</option></select><p class="ai-admin-hint">Groq cần cấu hình khóa riêng trong includes/groq.php trên hosting.</p></div>
<div class="ai-writer-fields">
<div><label for="storyTitle">Tên truyện (có thể để trống để AI đặt)</label><input id="storyTitle" maxlength="220" placeholder="Ví dụ: Tiếng Gõ Sau Cánh Cửa"></div>
<div><label for="storyGenre">Thể loại</label><select id="storyGenre"><option>Kinh dị</option></select></div>
<div><label for="storyWords">Độ dài</label><select id="storyWords"><option value="1500">Khoảng 1.500 từ</option></select></div>
<div><label for="storyStyle">Phong cách</label><select id="storyStyle"><option>Chậm rãi, giàu cảm xúc</option></select></div>
<div class="wide"><label for="storyIdea">Ý tưởng / bối cảnh (không bắt buộc)</label><textarea id="storyIdea" style="min-height:90px" maxlength="3000" placeholder="Ví dụ: Một người trở về căn nhà cũ của bà ngoại sau nhiều năm..."></textarea></div>
</div>
<button class="ai-admin-submit" id="writeStory" type="button" <?= ($apiKey==='' && $groqApiKey==='')?'disabled':'' ?>>✦ Sáng tác truyện</button><span class="ai-admin-status" id="writeStatus">Tối đa 20 lượt AI mỗi giờ cho mỗi phiên Admin.</span>
<div class="ai-admin-error" id="writeError"></div>
<div id="storyEditor" hidden style="margin-top:20px">
<label for="generatedTitle">Tiêu đề truyện</label><input id="generatedTitle" maxlength="220">
<label for="generatedDescription" style="margin-top:12px">Mô tả ngắn</label><textarea id="generatedDescription" rows="3" style="min-height:75px"></textarea>
<label for="generatedContent" style="margin-top:12px">Nội dung truyện (có thể chỉnh sửa trước khi lưu)</label><textarea id="generatedContent" style="min-height:420px"></textarea>
<div style="margin-top:16px;padding:14px;border:1px solid #e3e7ef;border-radius:12px;background:#fafbfe">
<label style="margin:0 0 10px">Ảnh bìa truyện do Cloudflare FLUX AI tạo</label>
<input type="hidden" id="generatedCoverUrl" value="">
<img id="generatedCoverPreview" alt="Ảnh bìa truyện do AI tạo" style="display:none;width:180px;max-height:270px;object-fit:cover;border-radius:10px;border:1px solid #e1e5ed;margin:8px 0 12px">
<div class="ai-save-row"><button class="ai-secondary" id="generateStoryCover" type="button">🎨 Tạo ảnh bìa bằng AI</button><span class="ai-admin-status" id="coverStatus">Cloudflare FLUX tạo ảnh riêng theo nội dung truyện.</span></div>
<div class="ai-admin-error" id="coverError"></div>
</div>
<div class="ai-save-row"><button class="ai-save-draft" id="saveStoryDraft" type="button">Lưu truyện + ảnh bìa vào bản nháp</button><button class="ai-secondary" id="copyStory" type="button">Sao chép nội dung</button></div>
<div class="ai-admin-error" id="saveError"></div><p class="ai-admin-hint">Truyện chỉ được lưu ở trạng thái bản nháp. Admin phải tự kiểm tra, chỉnh sửa và xuất bản trong Kho truyện.</p>
</div>
<p class="ai-admin-hint">Gemini/Groq tiếp tục đảm nhiệm sáng tác và phân tích. Riêng ảnh bìa dùng Cloudflare Workers AI FLUX.1 schnell; cấu hình riêng trong includes/cloudflare-ai.php trên hosting. Không tự xuất bản hoặc thay đổi dữ liệu website.</p>
</section>
<section class="ai-admin-card">
<h2 style="margin:0 0 14px;color:#202b40;font-size:18px">Công cụ hỗ trợ quản trị</h2>
<div class="ai-admin-grid"><div><label for="aiTask">Chức năng</label><select id="aiTask"><option value="review">Phân tích truyện / hỗ trợ kiểm duyệt</option><option value="summary">Tóm tắt nội dung</option><option value="policy">Đánh giá an toàn cộng đồng</option><option value="report">Phân tích báo cáo vi phạm</option><option value="custom">Trợ lý quản trị tổng hợp</option></select></div><div><label>Quyền sử dụng</label><div style="padding:12px;border:1px solid #e4e8ef;border-radius:10px;color:#43506a;background:#f8f9fc">Chỉ tài khoản có vai trò Admin</div></div></div>
<div style="margin-top:16px"><label for="aiPrompt">Nội dung cần AI hỗ trợ</label><textarea id="aiPrompt" maxlength="12000" placeholder="Dán nội dung truyện, báo cáo hoặc mô tả vấn đề cần phân tích..."></textarea></div>
<button class="ai-admin-submit" id="aiRun" type="button" <?= $apiKey===''?'disabled':'' ?>>✦ Gửi yêu cầu cho AI</button><span class="ai-admin-status" id="aiStatus">Tối đa 20 lượt mỗi giờ cho mỗi phiên Admin.</span><div class="ai-admin-error" id="aiError"></div>
</section>
<section class="ai-admin-card"><h2 style="margin:0 0 14px;color:#202b40;font-size:18px">Kết quả phân tích</h2><div id="aiResult" class="ai-admin-result">Kết quả sẽ xuất hiện tại đây.</div></section>
</main>
<script>
(()=> {
const csrf=<?=json_encode($csrf)?>;
const post=async(values)=>{const body=new URLSearchParams({...values,csrf});const response=await fetch(location.href,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body,credentials:'same-origin'});const data=await response.json();if(!response.ok)throw new Error(data.error||'Không thể xử lý yêu cầu.');return data;};
const write=document.getElementById('writeStory'),writeError=document.getElementById('writeError'),writeStatus=document.getElementById('writeStatus'),editor=document.getElementById('storyEditor');
const showError=(el,msg)=>{el.textContent=msg;el.style.display='block';};
write?.addEventListener('click',async()=>{write.disabled=true;writeError.style.display='none';const provider=document.getElementById('storyProvider').value;writeStatus.textContent=(provider==='groq'?'Groq':'Gemini')+' đang sáng tác, có thể mất một chút thời gian...';try{const idea='Thể loại: Kinh dị. Độ dài: khoảng 1.500 từ. Phong cách: Chậm rãi, giàu cảm xúc. Tiêu đề mong muốn: '+(document.getElementById('storyTitle').value.trim()||'AI tự đặt tiêu đề phù hợp')+'. Ý tưởng/bối cảnh: '+(document.getElementById('storyIdea').value.trim()||'AI tự xây dựng cốt truyện mới, độc đáo.');const data=await post({action:'generate',task:'write_short',provider,prompt:idea});document.getElementById('generatedTitle').value=data.story.title;document.getElementById('generatedDescription').value=data.story.description;document.getElementById('generatedContent').value=data.story.content;editor.hidden=false;writeStatus.textContent='Đã sáng tác xong · Còn khoảng '+data.remaining+' lượt trong giờ hiện tại.';editor.scrollIntoView({behavior:'smooth',block:'start'});}catch(e){showError(writeError,e.message);writeStatus.textContent='Chưa hoàn thành.';}finally{write.disabled=false;}});
const coverButton=document.getElementById('generateStoryCover'),coverStatus=document.getElementById('coverStatus'),coverError=document.getElementById('coverError'),coverPreview=document.getElementById('generatedCoverPreview'),coverUrlInput=document.getElementById('generatedCoverUrl');
coverButton?.addEventListener('click',async()=>{coverButton.disabled=true;coverError.style.display='none';coverStatus.textContent='Cloudflare FLUX đang tạo ảnh bìa...';try{const data=await post({action:'generate_cover',title:document.getElementById('generatedTitle').value,description:document.getElementById('generatedDescription').value,content:document.getElementById('generatedContent').value});coverUrlInput.value=data.url;coverPreview.src=data.url;coverPreview.style.display='block';coverStatus.textContent='✓ Đã tạo và lưu ảnh bìa lên hosting. Bạn có thể tạo lại nếu muốn.';}catch(e){showError(coverError,e.message);coverStatus.textContent='Chưa tạo được ảnh bìa.';}finally{coverButton.disabled=false;}});
const save=document.getElementById('saveStoryDraft'),saveError=document.getElementById('saveError');
save?.addEventListener('click',async()=>{save.disabled=true;saveError.style.display='none';try{const data=await post({action:'save_draft',title:document.getElementById('generatedTitle').value,description:document.getElementById('generatedDescription').value,content:document.getElementById('generatedContent').value,cover_url:coverUrlInput.value});save.textContent='✓ Đã lưu bản nháp';const link=document.createElement('a');link.href=data.url;link.textContent=' Mở Kho truyện (bản nháp)';link.style.marginLeft='10px';save.parentNode.appendChild(link);}catch(e){showError(saveError,e.message);}finally{save.disabled=false;}});
document.getElementById('copyStory')?.addEventListener('click',async()=>{const text=document.getElementById('generatedContent').value;try{await navigator.clipboard.writeText(text);document.getElementById('copyStory').textContent='✓ Đã sao chép';}catch(e){showError(saveError,'Trình duyệt không cho phép sao chép tự động. Hãy chọn nội dung và sao chép thủ công.');}});
const commandInput=document.getElementById('adminCommand'),commandButton=document.getElementById('runAdminCommand'),commandError=document.getElementById('commandError'),commandResult=document.getElementById('commandResult'),commandStatus=document.getElementById('commandStatus');
commandButton?.addEventListener('click',async()=>{const command=commandInput.value.trim();if(!command){showError(commandError,'Bạn hãy nhập lệnh quản trị.');return;}commandButton.disabled=true;commandError.style.display='none';commandResult.textContent='Đang xử lý lệnh...';try{const data=await post({action:'admin_command',command});commandResult.textContent=data.message||'Đã hoàn tất.';commandStatus.textContent='Đã thực hiện thành công.';commandInput.value='';}catch(e){commandResult.textContent='';showError(commandError,e.message);commandStatus.textContent='Lệnh chưa được thực hiện.';}finally{commandButton.disabled=false;}});
const reportsList=document.getElementById('reportsList'),reportsStatus=document.getElementById('reportsStatus'),reportsError=document.getElementById('reportsError'),reportAnalysis=document.getElementById('reportAnalysis');
const reasonNames={spam:'Spam / quảng cáo',copyright:'Bản quyền',harassment:'Quấy rối / xúc phạm',illegal:'Nội dung trái pháp luật',other:'Khác'};
const statusNames={pending:'Chờ xử lý',reviewing:'Đang xem xét',resolved:'Đã xử lý',dismissed:'Không vi phạm'};
const safeText=(value)=>String(value??'').replace(/[&<>"']/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
const loadReports=async()=>{reportsError.style.display='none';reportsStatus.textContent='Đang tải…';reportsList.textContent='';try{const data=await post({action:'report_list'});if(!data.reports.length){reportsList.textContent='Chưa có báo cáo nào trong hệ thống.';}else{data.reports.forEach(r=>{const card=document.createElement('article');card.style.cssText='border:1px solid #e3e8f0;border-radius:12px;padding:14px;background:#fbfcfe';card.innerHTML='<div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap"><strong>#'+Number(r.id)+' · '+safeText(reasonNames[r.reason]||r.reason)+'</strong><span>'+safeText(statusNames[r.status]||r.status)+'</span></div><h3 style="margin:8px 0 4px;font-size:16px">'+safeText(r.story_title)+'</h3><p style="margin:0 0 8px;color:#6b7588;font-size:13px">'+safeText(r.chapter_title?'Chương '+r.chapter_number+' · '+r.chapter_title:'Toàn bộ truyện')+' · '+safeText(r.created_at)+'</p><p style="margin:0 0 8px;white-space:pre-wrap">'+safeText(r.details)+'</p><p style="margin:0 0 12px;color:#68758b;font-size:13px">Người gửi: '+safeText(r.member_name||r.reporter_name||'Ẩn danh')+'</p><button type="button" class="ai-admin-submit" data-report-id="'+Number(r.id)+'" style="margin:0">✦ Phân tích báo cáo này</button>';reportsList.appendChild(card);});}reportsStatus.textContent='Đã tải '+data.reports.length+' báo cáo gần nhất.';}catch(e){showError(reportsError,e.message);reportsStatus.textContent='Không tải được báo cáo.';}};
document.getElementById('refreshReports')?.addEventListener('click',loadReports);
reportsList?.addEventListener('click',async(event)=>{const button=event.target.closest('[data-report-id]');if(!button)return;button.disabled=true;reportAnalysis.textContent='AI đang đọc báo cáo và nội dung liên quan…';try{const data=await post({action:'report_analyze',report_id:button.dataset.reportId});reportAnalysis.textContent=data.answer||'Không có kết quả.';reportAnalysis.scrollIntoView({behavior:'smooth',block:'start'});}catch(e){reportAnalysis.textContent='';showError(reportsError,e.message);}finally{button.disabled=false;}});
loadReports();
const btn=document.getElementById('aiRun'),prompt=document.getElementById('aiPrompt'),task=document.getElementById('aiTask'),result=document.getElementById('aiResult'),error=document.getElementById('aiError'),status=document.getElementById('aiStatus');
btn?.addEventListener('click',async()=>{if(!prompt.value.trim()){showError(error,'Bạn hãy nhập nội dung cần phân tích.');return;}btn.disabled=true;error.style.display='none';status.textContent='Gemini đang xử lý...';result.textContent='Đang chờ phản hồi từ Gemini…';try{const data=await post({action:'generate',task:task.value,prompt:prompt.value});result.textContent=data.answer;status.textContent='Còn khoảng '+data.remaining+' lượt trong giờ hiện tại.';}catch(e){result.textContent='Chưa có kết quả.';showError(error,e.message);status.textContent='Vui lòng kiểm tra kết nối và thử lại.';}finally{btn.disabled=false;}});
})();
</script></body></html>