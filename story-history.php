<?php
declare(strict_types=1);

/*
 * Keep this page diagnosable on shared hosting where display_errors is disabled.
 * Buffer output so a fatal error does not leave the visitor with a completely blank page.
 */
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', '0');
register_shutdown_function(static function (): void {
    $lastError = error_get_last();
    if (!$lastError || !in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    error_log('[TruyenDem story-history] ' . ($lastError['message'] ?? 'Fatal error') . ' in ' . ($lastError['file'] ?? 'unknown') . ':' . ($lastError['line'] ?? 0));
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="vi"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Lịch sử phiên bản</title><body style="margin:0;background:#100e15;color:#eee;font:16px system-ui;padding:24px;line-height:1.6"><main style="max-width:620px;margin:8vh auto;background:#1b1722;border:1px solid #49385b;border-radius:16px;padding:22px"><h2>Chưa thể mở lịch sử phiên bản</h2><p>Máy chủ đang gặp lỗi khi tải trang này. Nội dung truyện của bạn không bị xóa.</p><p>Hãy quay lại trang chỉnh sửa và thử lại sau. Đội ngũ kỹ thuật có thể kiểm tra chi tiết lỗi trong nhật ký PHP của máy chủ.</p><p><a style="color:#c9a7f3" href="submit_story.php">Quay lại thư viện bài viết</a></p></main></body></html>';
});
require __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/story_versions.php';
if(empty($_SESSION['member_id'])){header('Location: login.php?next='.rawurlencode('story-history.php?id='.(int)($_GET['id']??0)));exit;}
$memberId=(int)$_SESSION['member_id'];
$storyId=(int)($_GET['id']??$_POST['story_id']??0);
if($storyId<1){http_response_code(404);exit('Không tìm thấy tác phẩm.');}
if(empty($_SESSION['member_csrf']))$_SESSION['member_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['member_csrf'];$error='';
function shv_h($value):string{return htmlspecialchars((string)($value??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$storyQ=$pdo->prepare('SELECT id,title,story_kind,story_type,status FROM stories WHERE id=? AND member_id=? LIMIT 1');
$storyQ->execute([$storyId,$memberId]);$story=$storyQ->fetch(PDO::FETCH_ASSOC);
if(!$story){http_response_code(404);exit('Tác phẩm không tồn tại hoặc không thuộc tài khoản của bạn.');}
$historyReady=sv_table_ready($pdo);

// Existing published stories predate version history and therefore have no snapshots.
// Create a safe baseline snapshot the first time their owner opens this page.
if ($historyReady) {
    try {
        $countQ = $pdo->prepare('SELECT COUNT(*) FROM story_versions WHERE story_id=? AND member_id=?');
        $countQ->execute([$storyId, $memberId]);
        if ((int)$countQ->fetchColumn() === 0) {
            sv_capture($pdo, $storyId, $memberId, 'Bản lưu đầu tiên');
        }
    } catch (Throwable $e) {
        error_log('[TruyenDem story-history snapshot] ' . $e->getMessage());
        $error = 'Chưa thể tạo bản lưu ban đầu. Trang vẫn có thể mở, nhưng cần kiểm tra cấu trúc dữ liệu lịch sử.';
    }
}
if($_SERVER['REQUEST_METHOD']==='POST' && $historyReady){
 if(!hash_equals($csrf,(string)($_POST['csrf']??''))){$error='Phiên bảo mật đã hết hạn. Hãy tải lại trang.';}
 elseif((string)($_POST['action']??'')==='restore'){
  $versionId=(int)($_POST['version_id']??0);
  try{
   $pdo->beginTransaction();
   $lock=$pdo->prepare('SELECT id FROM stories WHERE id=? AND member_id=? FOR UPDATE');$lock->execute([$storyId,$memberId]);
   if(!$lock->fetchColumn())throw new RuntimeException('Không tìm thấy tác phẩm.');
   sv_restore($pdo,$versionId,$storyId,$memberId);
   $pdo->commit();
   header('Location: story-history.php?id='.$storyId.'&restored=1');exit;
  }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error='Chưa thể khôi phục phiên bản. Vui lòng thử lại.';}
 }
}
if(isset($_GET['restored']))$notice='Đã khôi phục nội dung. Tác phẩm được chuyển về bản nháp để bạn kiểm tra trước khi gửi duyệt lại.';
$versions=[];
if($historyReady){$list=$pdo->prepare('SELECT id,version_label,created_at FROM story_versions WHERE story_id=? AND member_id=? ORDER BY id DESC LIMIT 20');$list->execute([$storyId,$memberId]);$versions=$list->fetchAll(PDO::FETCH_ASSOC);}
$selectedId=(int)($_GET['version']??($versions[0]['id']??0));$selected=null;
if($historyReady && $selectedId>0){$vq=$pdo->prepare('SELECT snapshot_json FROM story_versions WHERE id=? AND story_id=? AND member_id=? LIMIT 1');$vq->execute([$selectedId,$storyId,$memberId]);$raw=$vq->fetchColumn();if(is_string($raw))$selected=json_decode($raw,true);}
?><!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Lịch sử phiên bản | Truyện Đêm"><link rel="stylesheet" href="css/style.css"><link rel="stylesheet" href="/css/truyenhub-theme.css"><link rel="stylesheet" href="/css/site-matte-black.css"><link rel="stylesheet" href="/css/member-edit-story.css"><style>
.history-wrap{max-width:1000px;margin:24px auto;padding:0 14px 70px}.history-panel{background:#15131d;border:1px solid #393047;border-radius:16px;padding:18px;margin:16px 0;color:#eee}.history-panel h1,.history-panel h2{color:#f5edff;margin-top:0}.history-layout{display:grid;grid-template-columns:minmax(220px,300px) 1fr;gap:16px}.history-list a{display:block;padding:12px;border:1px solid #393047;border-radius:10px;margin:8px 0;color:#eee;text-decoration:none}.history-list a.active{border-color:#b18be8;background:#251d30}.history-list small{display:block;color:#aaa;margin-top:5px}.history-content{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.75;max-height:480px;overflow:auto;background:#0d0b12;border:1px solid #393047;border-radius:10px;padding:14px}.history-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:14px}.history-btn{border:0;border-radius:9px;padding:11px 15px;background:#b18be8;color:#171020;font-weight:800;text-decoration:none;cursor:pointer}.history-muted{color:#aaa}.history-notice{padding:12px;border-radius:10px;background:#1c3027;color:#c9f2d8}.history-error{padding:12px;border-radius:10px;background:#3b2029;color:#ffd1da}
@media(max-width:700px){.history-layout{grid-template-columns:1fr}.history-panel{padding:14px}.history-btn{width:100%;box-sizing:border-box;text-align:center}}
</style></head><body class="story-site"><?php require __DIR__.'/includes/header.php';?>
<main class="history-wrap"><section class="member-edit-hero"><div><span class="member-edit-kicker">KHÔNG GIAN SÁNG TÁC · AN TOÀN NỘI DUNG</span><h1>Lịch sử phiên bản</h1><p><?=shv_h($story['title'])?> · Tối đa 20 phiên bản gần nhất.</p></div><a class="member-edit-back" href="edit_story.php?id=<?=$storyId?>">← Quay lại chỉnh sửa</a></section>
<?php if(!$historyReady):?><p class="history-error">Cần cài đặt bảng lịch sử phiên bản trước khi sử dụng. Vào phpMyAdmin, chọn đúng database và chạy nội dung file <strong>database/migrations/20261201_story_versions.sql</strong> trong kho GitHub.</p><?php endif;?><?php if(isset($notice)):?><p class="history-notice"><?=shv_h($notice)?></p><?php endif;?><?php if($error!==''):?><p class="history-error"><?=shv_h($error)?></p><?php endif;?>
<section class="history-panel"><div class="history-layout"><aside class="history-list"><h2>Các lần lưu</h2><?php if(!$versions):?><p class="history-muted">Chưa có phiên bản nào. Hệ thống sẽ tạo bản lưu khi nội dung được thay đổi.</p><?php else:foreach($versions as $v):?><a class="<?=$selectedId===(int)$v['id']?'active':''?>" href="story-history.php?id=<?=$storyId?>&version=<?=(int)$v['id']?>"><strong><?=shv_h($v['version_label'])?></strong><small><?=shv_h(date('d/m/Y H:i:s',strtotime($v['created_at'])))?></small></a><?php endforeach;endif;?></aside>
<div><h2>Xem nội dung đã lưu</h2><?php if(!$selected):?><p class="history-muted">Chọn một phiên bản ở danh sách để xem nội dung.</p><?php else:$snapStory=$selected['story']??[];$snapChapters=$selected['chapters']??[];?><h3><?=shv_h($snapStory['title']??'Bản lưu')?></h3><p class="history-muted"><?=shv_h($snapStory['category']??'')?> · <?=count($snapChapters)?> chương</p><?php if(!empty($snapStory['description'])):?><h3>Mô tả</h3><div class="history-content"><?=shv_h($snapStory['description'])?></div><?php endif;?><?php if(!empty($snapStory['short_content'])):?><h3>Nội dung truyện</h3><div class="history-content"><?=shv_h($snapStory['short_content'])?></div><?php endif;?><?php foreach($snapChapters as $index=>$chapter):?><h3>Chương <?=((int)($chapter['chapter_number']??($index+1)))?> · <?=shv_h($chapter['title']??'')?></h3><div class="history-content"><?=shv_h($chapter['content']??'')?></div><?php endforeach;?>
<div class="history-actions"><form method="post" onsubmit="return confirm('Khôi phục phiên bản này? Nội dung hiện tại sẽ được lưu thành một phiên bản khác và tác phẩm chuyển về bản nháp.');"><input type="hidden" name="csrf" value="<?=shv_h($csrf)?>"><input type="hidden" name="action" value="restore"><input type="hidden" name="story_id" value="<?=$storyId?>"><input type="hidden" name="version_id" value="<?=$selectedId?>"><button class="history-btn" type="submit">↶ Khôi phục phiên bản này</button></form></div><?php endif;?></div></div></section></main><?php require __DIR__.'/includes/footer.php';?></body></html>
