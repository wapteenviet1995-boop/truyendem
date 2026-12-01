<?php
declare(strict_types=1);
require __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/story_versions.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function draft_reply(int $status, array $payload): never {
 http_response_code($status);echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
}
if($_SERVER['REQUEST_METHOD']!=='POST')draft_reply(405,['success'=>false,'message'=>'Phương thức không hợp lệ.']);
if(empty($_SESSION['member_id']))draft_reply(401,['success'=>false,'message'=>'Phiên đăng nhập đã hết hạn.']);
$csrf=(string)($_POST['csrf']??'');
if(empty($_SESSION['member_csrf'])||!hash_equals((string)$_SESSION['member_csrf'],$csrf))draft_reply(403,['success'=>false,'message'=>'Phiên bảo mật đã hết hạn. Hãy tải lại trang.']);
$memberId=(int)$_SESSION['member_id'];
$mode=(string)($_POST['mode']??'');
if(!in_array($mode,['short','serial','audio'],true))draft_reply(400,['success'=>false,'message'=>'Loại bài viết không hợp lệ.']);
$title=trim((string)($_POST['title']??''));
$category=trim((string)($_POST['category']??''))?:'Truyện mới';
$description=trim((string)($_POST['description']??''));
$cover=trim((string)($_POST['cover_url']??''));
$short=trim((string)($_POST['short_content']??''));
$chapterTitle=trim((string)($_POST['chapter_title']??''))?:'Chương 1';
$chapterBody=trim((string)($_POST['chapter_content']??''));
$chapterLocked=!empty($_POST['chapter_locked'])?1:0;
$chapterPrice=$chapterLocked?(int)($_POST['chapter_price']??20):0;
$audioTitle=trim((string)($_POST['audio_title']??''));
$audioUrl=trim((string)($_POST['audio_url']??''));
if(mb_strlen($title)>220||mb_strlen($category)>100||mb_strlen($description)>3000||mb_strlen($chapterTitle)>220||mb_strlen($short)>1500000||mb_strlen($chapterBody)>1500000)draft_reply(422,['success'=>false,'message'=>'Nội dung vượt quá giới hạn cho phép.']);
if($cover!==''&&!filter_var($cover,FILTER_VALIDATE_URL))$cover='';
if($cover!==''&&!in_array(strtolower((string)parse_url($cover,PHP_URL_SCHEME)),['http','https'],true))$cover='';
if($audioUrl!==''&&(!filter_var($audioUrl,FILTER_VALIDATE_URL)||!in_array(strtolower((string)parse_url($audioUrl,PHP_URL_SCHEME)),['http','https'],true)))$audioUrl='';
if($chapterLocked&&($chapterPrice<1||$chapterPrice>100000))$chapterPrice=20;
$storyKind=$mode==='serial'?'serial':'short';
$storyType=$mode==='audio'?'audio':'text';
$slugBase=$title!==''?$title:'ban-nhap';
if(function_exists('iconv')){$converted=@iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$slugBase);if($converted!==false)$slugBase=$converted;}
$slug=strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/','-',$slugBase),'-'));
if($slug==='')$slug='ban-nhap';
$storyId=(int)($_POST['story_id']??0);
$wasExistingDraft=$storyId>0;
try{
 $pdo->beginTransaction();
 if($storyId>0){
  $check=$pdo->prepare("SELECT id FROM stories WHERE id=? AND member_id=? AND status='draft' AND story_kind=? AND story_type=? FOR UPDATE");
  $check->execute([$storyId,$memberId,$storyKind,$storyType]);
  if(!$check->fetchColumn())throw new RuntimeException('Bản nháp không còn thuộc tài khoản của bạn.');
  sv_capture($pdo,$storyId,$memberId,'Trước khi tự động lưu');
  $pdo->prepare("UPDATE stories SET title=?,description=?,cover_url=IF(?='',cover_url,?),category=?,short_content=?,updated_at=NOW() WHERE id=? AND member_id=? AND status='draft'")
   ->execute([$title!==''?$title:'Bản nháp chưa đặt tên',$description,$cover,$cover,$category,$mode==='short'?$short:null,$storyId,$memberId]);
 }else{
  $uniqueSlug=$slug.'-'.bin2hex(random_bytes(5));
  $pdo->prepare("INSERT INTO stories(title,slug,author,member_id,description,cover_url,category,story_type,status,story_kind,short_content) VALUES(?,?,?,?,?,?,?,?, 'draft',?,?)")
   ->execute([$title!==''?$title:'Bản nháp chưa đặt tên',$uniqueSlug,(string)($_SESSION['member_name']??'Thành viên'),$memberId,$description,$cover!==''?$cover:null,$category,$storyType,$storyKind,$mode==='short'?$short:null]);
  $storyId=(int)$pdo->lastInsertId();
 }
 if($mode==='serial'){
  $q=$pdo->prepare('SELECT id FROM chapters WHERE story_id=? ORDER BY chapter_number ASC,id ASC LIMIT 1');$q->execute([$storyId]);$chapterId=(int)$q->fetchColumn();
  if($chapterId>0)$pdo->prepare("UPDATE chapters SET title=?,content=?,is_locked=?,unlock_price=?,status='draft' WHERE id=? AND story_id=?")->execute([$chapterTitle,$chapterBody,$chapterLocked,$chapterPrice,$chapterId,$storyId]);
  else $pdo->prepare("INSERT INTO chapters(story_id,chapter_number,title,content,is_locked,unlock_price,status) VALUES(?,1,?,?,?,?,'draft')")->execute([$storyId,$chapterTitle,$chapterBody,$chapterLocked,$chapterPrice]);
 }
 if($mode==='audio'&&$audioUrl!==''){
  try{
   $q=$pdo->prepare('SELECT id FROM audio_tracks WHERE story_id=? ORDER BY track_order,id LIMIT 1');$q->execute([$storyId]);$trackId=(int)$q->fetchColumn();
   if($trackId>0)$pdo->prepare("UPDATE audio_tracks SET title=?,audio_url=?,source_type='link',status='draft' WHERE id=? AND story_id=?")->execute([$audioTitle!==''?$audioTitle:($title!==''?$title:'Audio'),$audioUrl,$trackId,$storyId]);
   else $pdo->prepare("INSERT INTO audio_tracks(story_id,chapter_id,title,audio_url,source_type,duration_seconds,track_order,status) VALUES(?,NULL,?,?,'link',0,1,'draft')")->execute([$storyId,$audioTitle!==''?$audioTitle:($title!==''?$title:'Audio'),$audioUrl]);
  }catch(Throwable $ignored){/* Audio table may be unavailable on older installations; story text remains saved. */}
 }
 if(!$wasExistingDraft) sv_capture($pdo,$storyId,$memberId,'Bản nháp đầu tiên');
 $pdo->commit();
 draft_reply(200,['success'=>true,'story_id'=>$storyId,'saved_at'=>date(DATE_ATOM)]);
}catch(Throwable $e){
 if($pdo->inTransaction())$pdo->rollBack();
 draft_reply(500,['success'=>false,'message'=>'Máy chủ chưa lưu được bản nháp. Vui lòng thử lại.']);
}
