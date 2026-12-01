<?php
declare(strict_types=1);

/*
 * Standalone history page: deliberately does not load the global header/footer,
 * so an unrelated navigation include cannot blank this page on shared hosting.
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');

function td_history_escape($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

try {
    require __DIR__ . '/includes/db.php';
    require_once __DIR__ . '/includes/story_versions.php';

    if (empty($_SESSION['member_id'])) {
        header('Location: login.php?next=' . rawurlencode('story-history.php?id=' . (int)($_GET['id'] ?? 0)));
        exit;
    }

    $memberId = (int)$_SESSION['member_id'];
    $storyId = (int)($_GET['id'] ?? $_POST['story_id'] ?? 0);
    if ($storyId < 1) {
        http_response_code(404);
        throw new RuntimeException('Không tìm thấy tác phẩm.');
    }

    $q = $pdo->prepare('SELECT id,title,story_kind,story_type,status FROM stories WHERE id=? AND member_id=? LIMIT 1');
    $q->execute([$storyId, $memberId]);
    $story = $q->fetch(PDO::FETCH_ASSOC);
    if (!$story) {
        http_response_code(404);
        throw new RuntimeException('Tác phẩm không tồn tại hoặc không thuộc tài khoản của bạn.');
    }

    if (empty($_SESSION['member_csrf'])) {
        $_SESSION['member_csrf'] = bin2hex(random_bytes(32));
    }
    $csrf = (string)$_SESSION['member_csrf'];
    $error = '';
    $notice = '';

    $ready = sv_table_ready($pdo);
    if ($ready) {
        // Create a baseline snapshot for older stories that existed before version history.
        $count = $pdo->prepare('SELECT COUNT(*) FROM story_versions WHERE story_id=? AND member_id=?');
        $count->execute([$storyId, $memberId]);
        if ((int)$count->fetchColumn() === 0) {
            $snapshot = sv_snapshot($pdo, $storyId, $memberId);
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                throw new RuntimeException('Không thể tạo bản lưu từ nội dung hiện tại.');
            }
            $hash = hash('sha256', $json);
            $insert = $pdo->prepare('INSERT INTO story_versions(story_id,member_id,version_label,snapshot_json,content_hash,created_at) VALUES(?,?,?,?,?,NOW())');
            $insert->execute([$storyId, $memberId, 'Bản lưu đầu tiên', $json, $hash]);
        }
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready && (string)($_POST['action'] ?? '') === 'restore') {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            $error = 'Phiên bảo mật đã hết hạn. Hãy tải lại trang.';
        } else {
            $versionId = (int)($_POST['version_id'] ?? 0);
            try {
                $pdo->beginTransaction();
                $lock = $pdo->prepare('SELECT id FROM stories WHERE id=? AND member_id=? FOR UPDATE');
                $lock->execute([$storyId, $memberId]);
                if (!$lock->fetchColumn()) {
                    throw new RuntimeException('Không tìm thấy tác phẩm.');
                }
                sv_restore($pdo, $versionId, $storyId, $memberId);
                $pdo->commit();
                header('Location: story-history.php?id=' . $storyId . '&restored=1');
                exit;
            } catch (Throwable $restoreError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Chưa thể khôi phục phiên bản. Vui lòng thử lại.';
                error_log('[TruyenDem story-history restore] ' . $restoreError->getMessage());
            }
        }
    }

    if (isset($_GET['restored'])) {
        $notice = 'Đã khôi phục nội dung. Tác phẩm được chuyển về bản nháp để bạn kiểm tra trước khi gửi duyệt lại.';
    }

    $versions = [];
    if ($ready) {
        $list = $pdo->prepare('SELECT id,version_label,created_at FROM story_versions WHERE story_id=? AND member_id=? ORDER BY id DESC LIMIT 20');
        $list->execute([$storyId, $memberId]);
        $versions = $list->fetchAll(PDO::FETCH_ASSOC);
    }

    $compareA = (int)($_GET['compare_a'] ?? 0);
    $compareB = (int)($_GET['compare_b'] ?? 0);
    $compareSnapshots = [];
    if ($ready && $compareA > 0 && $compareB > 0 && $compareA !== $compareB) {
        $compareQuery = $pdo->prepare('SELECT id,version_label,created_at,snapshot_json FROM story_versions WHERE id IN (?,?) AND story_id=? AND member_id=?');
        $compareQuery->execute([$compareA, $compareB, $storyId, $memberId]);
        foreach ($compareQuery->fetchAll(PDO::FETCH_ASSOC) as $compareRow) {
            $decoded = json_decode((string)$compareRow['snapshot_json'], true);
            if (is_array($decoded)) $compareSnapshots[(int)$compareRow['id']] = ['meta'=>$compareRow, 'data'=>$decoded];
        }
        if (!isset($compareSnapshots[$compareA], $compareSnapshots[$compareB])) {
            $error = 'Không tìm thấy đủ hai phiên bản để so sánh.';
            $compareSnapshots = [];
        }
    }

    $selectedId = (int)($_GET['version'] ?? ($versions[0]['id'] ?? 0));
    $selected = null;
    if ($ready && $selectedId > 0) {
        $versionQuery = $pdo->prepare('SELECT snapshot_json FROM story_versions WHERE id=? AND story_id=? AND member_id=? LIMIT 1');
        $versionQuery->execute([$selectedId, $storyId, $memberId]);
        $raw = $versionQuery->fetchColumn();
        if (is_string($raw)) $selected = json_decode($raw, true);
    }
} catch (Throwable $pageError) {
    error_log('[TruyenDem story-history page] ' . $pageError->getMessage() . ' in ' . $pageError->getFile() . ':' . $pageError->getLine());
    http_response_code(http_response_code() >= 400 ? http_response_code() : 500);
    $pageMessage = 'Máy chủ gặp lỗi khi tải lịch sử phiên bản. Nội dung truyện không bị xóa. Bạn hãy thử tải lại; nếu vẫn lỗi, gửi ảnh trang này cho mình.';
}
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Lịch sử phiên bản | Truyện Đêm</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#100e15;color:#eee;font:15px/1.65 system-ui,-apple-system,sans-serif}.wrap{max-width:1000px;margin:24px auto;padding:0 14px 60px}.hero,.panel{background:#191621;border:1px solid #393047;border-radius:15px;padding:18px;margin-bottom:16px}.hero h1{margin:0 0 6px;font-size:25px}.muted{color:#aaa}.back,a{color:#d4b8f5}.layout{display:grid;grid-template-columns:minmax(220px,300px) 1fr;gap:16px}.history a{display:block;padding:12px;border:1px solid #393047;border-radius:10px;margin:8px 0;color:#eee;text-decoration:none}.history a.active{border-color:#b18be8;background:#282034}.history small{display:block;color:#aaa}.content{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.75;max-height:480px;overflow:auto;background:#0d0b12;border:1px solid #393047;border-radius:10px;padding:14px}.btn{border:0;border-radius:9px;padding:11px 15px;background:#b18be8;color:#171020;font-weight:800}.notice,.error{padding:12px;border-radius:10px;margin:12px 0}.notice{background:#1c3027;color:#c9f2d8}.error{background:#3b2029;color:#ffd1da}@media(max-width:700px){.layout{grid-template-columns:1fr}.hero,.panel{padding:14px}.btn{width:100%}#version-diff section>div{grid-template-columns:1fr!important}}
</style>
</head>
<body><main class="wrap">
<?php if (isset($pageMessage)): ?>
<section class="panel"><h1>Chưa thể mở lịch sử phiên bản</h1><p><?=td_history_escape($pageMessage)?></p><p><a href="submit_story.php">Quay lại thư viện bài viết</a></p></section>
<?php elseif (isset($story)): ?>
<section class="hero"><h1>Lịch sử phiên bản</h1><div><?=td_history_escape($story['title'])?> · Tối đa 20 phiên bản gần nhất.</div><p><a href="edit_story.php?id=<?=$storyId?>">← Quay lại chỉnh sửa</a></p></section>
<?php if (!$ready): ?><p class="error">Chưa cài đặt bảng lịch sử phiên bản. Hãy chạy migration story_versions trong phpMyAdmin.</p><?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice"><?=td_history_escape($notice)?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="error"><?=td_history_escape($error)?></p><?php endif; ?>
<section class="panel">
<h2>So sánh hai phiên bản</h2>
<p class="muted">Chọn bản cũ và bản mới để xem phần nội dung khác nhau. Dữ liệu gốc không bị thay đổi.</p>
<form method="get" style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
<input type="hidden" name="id" value="<?=$storyId?>">
<label>Bản cũ<select name="compare_a" required style="display:block;width:100%;padding:11px;margin-top:5px;background:#0d0b12;color:#eee;border:1px solid #51445f;border-radius:8px">
<option value="">Chọn phiên bản</option>
<?php foreach ($versions as $v): ?><option value="<?=(int)$v['id']?>" <?=$compareA===(int)$v['id']?'selected':''?>><?=td_history_escape($v['version_label'].' · '.date('d/m/Y H:i',strtotime($v['created_at'])))?></option><?php endforeach; ?>
</select></label>
<label>Bản mới<select name="compare_b" required style="display:block;width:100%;padding:11px;margin-top:5px;background:#0d0b12;color:#eee;border:1px solid #51445f;border-radius:8px">
<option value="">Chọn phiên bản</option>
<?php foreach ($versions as $v): ?><option value="<?=(int)$v['id']?>" <?=$compareB===(int)$v['id']?'selected':''?>><?=td_history_escape($v['version_label'].' · '.date('d/m/Y H:i',strtotime($v['created_at'])))?></option><?php endforeach; ?>
</select></label><button class="btn" type="submit" style="grid-column:1/-1">So sánh phiên bản</button>
</form>
<?php if ($compareSnapshots): ?>
<div class="notice">Đang so sánh: <strong><?=td_history_escape($compareSnapshots[$compareA]['meta']['version_label'])?></strong> → <strong><?=td_history_escape($compareSnapshots[$compareB]['meta']['version_label'])?></strong></div>
<div id="version-diff"></div>
<script type="application/json" id="version-compare-data"><?=json_encode(['old'=>$compareSnapshots[$compareA]['data'],'new'=>$compareSnapshots[$compareB]['data']], JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE)?></script>
<script>
(function(){
 const node=document.getElementById('version-compare-data'),out=document.getElementById('version-diff');
 if(!node||!out)return;
 let data;try{data=JSON.parse(node.textContent)}catch(e){out.textContent='Không đọc được dữ liệu so sánh.';return}
 const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 const sections=[];
 const add=(name,a,b)=>{a=String(a??'');b=String(b??'');if(a!==b)sections.push({name,a,b})};
 const os=data.old.story||{},ns=data.new.story||{};
 add('Tên truyện',os.title,ns.title);add('Mô tả',os.description,ns.description);add('Nội dung truyện ngắn',os.short_content,ns.short_content);
 const chapters=new Map((data.old.chapters||[]).map(x=>[String(x.chapter_number),x]));
 (data.new.chapters||[]).forEach(x=>{const old=chapters.get(String(x.chapter_number))||{};add('Chương '+x.chapter_number+' · Tiêu đề',old.title,x.title);add('Chương '+x.chapter_number+' · Nội dung',old.content,x.content);chapters.delete(String(x.chapter_number))});
 chapters.forEach((x,k)=>add('Chương '+k+' · Đã bị xóa ở bản mới',x.content,''));
 if(!sections.length){out.innerHTML='<p class="muted">Hai phiên bản không có khác biệt ở các trường nội dung chính.</p>';return}
 out.innerHTML=sections.map(s=>'<section style="margin-top:16px"><h3>'+esc(s.name)+'</h3><div style="display:grid;grid-template-columns:1fr 1fr;gap:10px"><div><small style="color:#ff9aa8">BẢN CŨ</small><pre class="content" style="white-space:pre-wrap">'+esc(s.a||'— Trống —')+'</pre></div><div><small style="color:#9be7b1">BẢN MỚI</small><pre class="content" style="white-space:pre-wrap">'+esc(s.b||'— Trống —')+'</pre></div></div></section>').join('');
})();
</script>
<?php endif; ?>
</section>

<section class="panel"><div class="layout"><aside class="history"><h2>Các lần lưu</h2>
<?php if (!$versions): ?><p class="muted">Chưa có phiên bản nào được lưu.</p><?php else: foreach ($versions as $v): ?><a class="<?=$selectedId === (int)$v['id'] ? 'active' : ''?>" href="story-history.php?id=<?=$storyId?>&version=<?=(int)$v['id']?>"><strong><?=td_history_escape($v['version_label'])?></strong><small><?=td_history_escape(date('d/m/Y H:i:s', strtotime($v['created_at'])))?></small></a><?php endforeach; endif; ?>
</aside><div><h2>Xem nội dung đã lưu</h2>
<?php if (!$selected): ?><p class="muted">Chưa có nội dung phiên bản để xem.</p><?php else: $snapStory=$selected['story']??[]; $snapChapters=$selected['chapters']??[]; ?>
<h3><?=td_history_escape($snapStory['title']??'Bản lưu')?></h3><p class="muted"><?=td_history_escape($snapStory['category']??'')?> · <?=count($snapChapters)?> chương</p>
<?php if (!empty($snapStory['description'])): ?><h3>Mô tả</h3><div class="content"><?=td_history_escape($snapStory['description'])?></div><?php endif; ?>
<?php if (!empty($snapStory['short_content'])): ?><h3>Nội dung truyện</h3><div class="content"><?=td_history_escape($snapStory['short_content'])?></div><?php endif; ?>
<?php foreach ($snapChapters as $index=>$chapter): ?><h3>Chương <?=((int)($chapter['chapter_number']??($index+1)))?> · <?=td_history_escape($chapter['title']??'')?></h3><div class="content"><?=td_history_escape($chapter['content']??'')?></div><?php endforeach; ?>
<form method="post" onsubmit="return confirm('Khôi phục phiên bản này? Nội dung hiện tại sẽ được lưu lại trước khi khôi phục và tác phẩm chuyển về bản nháp.');"><input type="hidden" name="csrf" value="<?=td_history_escape($csrf)?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="story_id" value="<?=$storyId?>"><input type="hidden" name="version_id" value="<?=$selectedId?>"><button class="btn" type="submit">↶ Khôi phục phiên bản này</button></form>
<?php endif; ?></div></div></section>
<?php endif; ?>
</main></body></html>
