<?php
declare(strict_types=1);
require __DIR__ . '/../includes/db.php';
if (empty($_SESSION['blog_admin_id'])) { header('Location: login.php'); exit; }
if (($_SESSION['blog_admin_role'] ?? '') !== 'admin') { http_response_code(403); exit('Bạn không có quyền truy cập.'); }
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['csrf'];
function aim_h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); echo json_encode(['error'=>'Phiên làm việc hết hạn. Hãy tải lại trang.'], JSON_UNESCAPED_UNICODE); exit;
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'risk_data') {
            $reads = [];
            $rewards = [];
            $warnings = [];
            try {
                $q = $pdo->query("SELECT e.member_id,m.display_name,e.read_date,COUNT(*) event_count,SUM(e.qualified_at IS NOT NULL) qualified_count,COUNT(DISTINCT e.story_id) story_count,COUNT(DISTINCT e.visitor_key) visitor_count,SUM(e.active_seconds) active_seconds FROM story_read_events e JOIN members m ON m.id=e.member_id WHERE e.member_id IS NOT NULL AND e.read_date>=DATE_SUB(CURDATE(),INTERVAL 14 DAY) GROUP BY e.member_id,m.display_name,e.read_date HAVING event_count>=15 OR qualified_count>=10 OR story_count>=10 ORDER BY event_count DESC LIMIT 60");
                $reads = $q->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $ignored) { $warnings[] = 'Chưa đọc được bảng story_read_events: '.$ignored->getMessage(); }
            try {
                $q = $pdo->query("SELECT w.member_id,m.display_name,DATE(w.created_at) reward_date,COUNT(*) reward_count,SUM(w.amount) xu_total,COUNT(DISTINCT w.reference_id) target_count FROM wallet_transactions w JOIN members m ON m.id=w.member_id WHERE w.type='post_reward' AND w.created_at>=DATE_SUB(NOW(),INTERVAL 14 DAY) GROUP BY w.member_id,m.display_name,DATE(w.created_at) HAVING reward_count>=25 OR xu_total>=125 ORDER BY reward_count DESC LIMIT 60");
                $rewards = $q->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $ignored) { $warnings[] = 'Chưa đọc được lịch sử giao dịch Xu: '.$ignored->getMessage(); }
            echo json_encode(['ok'=>true,'reads'=>$reads,'rewards'=>$rewards,'warnings'=>$warnings], JSON_UNESCAPED_UNICODE); exit;
        }
        if ($action === 'quality_data') {
            $q = $pdo->query("SELECT s.id,s.title,s.category,s.story_kind,s.story_type,s.description,s.short_content,s.created_at,m.display_name FROM stories s LEFT JOIN members m ON m.id=s.member_id WHERE s.member_id IS NOT NULL AND s.status='draft' ORDER BY s.created_at DESC LIMIT 40");
            $items = $q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($items as &$storyItem) $storyItem['target_type'] = 'story';
            unset($storyItem);
            $chapterQ = $pdo->prepare("SELECT chapter_number,title,content FROM chapters WHERE story_id=? AND status='draft' ORDER BY chapter_number ASC LIMIT 10");
            foreach ($items as &$item) {
                $content = trim((string)($item['short_content'] ?? ''));
                if ($content === '') {
                    $chapterQ->execute([(int)$item['id']]);
                    $parts = [];
                    foreach ($chapterQ->fetchAll(PDO::FETCH_ASSOC) as $chapter) {
                        $parts[] = 'Chương '.(int)$chapter['chapter_number'].': '.$chapter['title']."\n".(string)$chapter['content'];
                    }
                    $content = implode("\n\n", $parts);
                }
                $item['content_excerpt'] = mb_substr($content, 0, 6500, 'UTF-8');
                unset($item['short_content']);
            }
            unset($item);
            $pendingChapterQ = $pdo->query("SELECT c.id,c.chapter_number,c.title,c.content,s.title AS story_title,s.category,s.story_kind,s.story_type,s.description,m.display_name FROM chapters c JOIN stories s ON s.id=c.story_id LEFT JOIN members m ON m.id=s.member_id WHERE c.status='draft' AND s.member_id IS NOT NULL AND s.status='published' ORDER BY c.created_at DESC LIMIT 30");
            foreach ($pendingChapterQ->fetchAll(PDO::FETCH_ASSOC) as $chapterItem) {
                $items[] = [
                    'id'=>(int)$chapterItem['id'],
                    'target_type'=>'chapter',
                    'title'=>(string)$chapterItem['story_title'].' — Chương '.(int)$chapterItem['chapter_number'].': '.(string)$chapterItem['title'],
                    'category'=>(string)$chapterItem['category'],
                    'story_kind'=>(string)$chapterItem['story_kind'],
                    'story_type'=>(string)$chapterItem['story_type'],
                    'description'=>(string)$chapterItem['description'],
                    'display_name'=>(string)$chapterItem['display_name'],
                    'content_excerpt'=>mb_substr((string)$chapterItem['content'],0,6500,'UTF-8')
                ];
            }
            $items = array_slice($items, 0, 60);
            echo json_encode(['ok'=>true,'items'=>$items], JSON_UNESCAPED_UNICODE); exit;
        }
        if ($action === 'member_data') {
            $q = $pdo->query("SELECT m.id,m.display_name,m.account_type,m.is_active,m.created_at,m.last_seen_at,COALESCE(ss.story_count,0) story_count,COALESCE(ss.published_count,0) published_count,COALESCE(ss.views_count,0) views_count,COALESCE(ss.likes_count,0) likes_count,COALESCE(w.balance,0) xu_balance,COALESCE(tx.tx_count,0) tx_count,COALESCE(tx.tx_net,0) tx_net FROM members m LEFT JOIN (SELECT member_id,COUNT(*) story_count,SUM(status='published') published_count,SUM(views_count) views_count,SUM(likes_count) likes_count FROM stories GROUP BY member_id) ss ON ss.member_id=m.id LEFT JOIN member_wallets w ON w.member_id=m.id LEFT JOIN (SELECT member_id,COUNT(*) tx_count,SUM(amount) tx_net FROM wallet_transactions WHERE created_at>=DATE_SUB(NOW(),INTERVAL 30 DAY) GROUP BY member_id) tx ON tx.member_id=m.id ORDER BY m.last_seen_at DESC,m.id DESC LIMIT 60");
            echo json_encode(['ok'=>true,'members'=>$q->fetchAll(PDO::FETCH_ASSOC)], JSON_UNESCAPED_UNICODE); exit;
        }
        http_response_code(400); echo json_encode(['error'=>'Yêu cầu không hợp lệ.'], JSON_UNESCAPED_UNICODE); exit;
    } catch (Throwable $e) {
        error_log('TruyenDem AI monitor failed: '.$e->getMessage());
        http_response_code(500); echo json_encode(['error'=>'Không đọc được dữ liệu. Hãy kiểm tra các bảng lượt đọc, xu và thành viên đã được cài đặt.'], JSON_UNESCAPED_UNICODE); exit;
    }
}
?><!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AI giám sát · Truyện Đêm</title>
<link rel="stylesheet" href="../css/style.css"><link rel="stylesheet" href="../css/admin-white.css?v=20261121-layout2"><link rel="stylesheet" href="../css/admin-cms.css?v=20261121-cms1">
<style>
.mon-wrap{max-width:1180px;margin:26px auto;padding:0 16px 45px}.mon-head{margin-bottom:18px}.mon-head h1{margin:0 0 6px;color:#172033}.mon-head p,.mon-muted{color:#718096;line-height:1.6}.mon-card{background:#fff;border:1px solid #e5e9f0;border-radius:16px;padding:18px;margin:14px 0;box-shadow:0 5px 22px #17243a08}.mon-tabs{display:flex;gap:8px;flex-wrap:wrap}.mon-tab,.mon-btn{border:0;border-radius:9px;padding:10px 14px;font-weight:700;cursor:pointer;background:#eeeaf8;color:#4d337c}.mon-tab.active,.mon-btn.primary{background:#7045a0;color:#fff}.mon-panel{display:none}.mon-panel.active{display:block}.mon-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.mon-item{border:1px solid #e5e9f0;border-radius:12px;padding:14px;min-width:0}.mon-item h3{margin:0 0 7px;font-size:16px;color:#202b40}.mon-meta{font-size:13px;color:#748095;line-height:1.6}.mon-flag{display:inline-block;border-radius:20px;padding:4px 8px;background:#fff2dc;color:#895b12;font-size:12px;font-weight:700}.mon-table-wrap{overflow:auto}.mon-table{border-collapse:collapse;width:100%;min-width:760px}.mon-table th,.mon-table td{padding:10px;border-bottom:1px solid #edf0f4;text-align:left;font-size:13px;vertical-align:top}.mon-table th{color:#718096}.mon-result{white-space:pre-wrap;line-height:1.7;background:#f8f9fc;border-radius:10px;padding:13px;margin-top:12px;color:#283449}.mon-error{display:none;color:#a52b35;background:#fff0f1;border:1px solid #f3cdd1;padding:12px;border-radius:10px;margin:12px 0}.mon-empty{padding:18px;text-align:center;color:#748095;background:#f8f9fc;border-radius:10px}.mon-toolbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:10px 0 14px}.mon-status{font-size:13px;color:#718096}@media(max-width:680px){.mon-grid{grid-template-columns:1fr}.mon-card{padding:14px}}
</style></head><body class="admin-theme"><?php include __DIR__.'/_nav.php';?>
<main class="mon-wrap">
<header class="mon-head"><h1>✦ AI giám sát Truyện Đêm</h1><p>Phân tích dữ liệu thật về lượt đọc, xu, chất lượng nội dung và hoạt động thành viên. Công cụ chỉ đọc dữ liệu và đưa cảnh báo; không tự khóa tài khoản, trừ xu hoặc xóa nội dung.</p></header>
<div class="mon-card"><div class="mon-tabs"><button class="mon-tab active" data-tab="risk">🛡 Gian lận xu & lượt đọc</button><button class="mon-tab" data-tab="quality">📚 Chất lượng truyện</button><button class="mon-tab" data-tab="members">👥 Thành viên</button></div></div>
<section class="mon-panel active" id="panel-risk"><div class="mon-card"><h2>Phát hiện hoạt động bất thường</h2><p class="mon-muted">Dữ liệu 14 ngày gần nhất. Hệ thống chỉ đánh dấu ngưỡng cần kiểm tra, không đồng nghĩa thành viên gian lận.</p><div class="mon-toolbar"><button class="mon-btn primary" id="loadRisk">↻ Quét dữ liệu</button><button class="mon-btn" id="analyzeRisk" disabled>✦ AI phân tích dấu hiệu</button><span class="mon-status" id="riskStatus">Chưa quét dữ liệu.</span></div><div class="mon-error" id="riskError"></div><h3>Người đọc có tần suất cao</h3><div class="mon-grid" id="riskReads"></div><h3 style="margin-top:20px">Tài khoản nhận xu thưởng lượt đọc nhiều</h3><div class="mon-grid" id="riskRewards"></div><div class="mon-result" id="riskAI" hidden></div></div></section>
<section class="mon-panel" id="panel-quality"><div class="mon-card"><h2>Kiểm duyệt chất lượng truyện bằng AI</h2><p class="mon-muted">Lấy các truyện/chương bản nháp do thành viên gửi. AI đánh giá cấu trúc, độ rõ ràng, tính nhất quán, dấu hiệu spam và nội dung cần Admin kiểm tra.</p><div class="mon-toolbar"><button class="mon-btn primary" id="loadQuality">↻ Tải nội dung chờ duyệt</button><span class="mon-status" id="qualityStatus">Chưa tải nội dung.</span></div><div class="mon-error" id="qualityError"></div><div class="mon-grid" id="qualityList"></div></div></section>
<section class="mon-panel" id="panel-members"><div class="mon-card"><h2>Phân tích hoạt động thành viên</h2><p class="mon-muted">Tổng hợp hồ sơ, bài viết, lượt xem, yêu thích, số dư xu và giao dịch 30 ngày. Các chỉ số là tín hiệu tham khảo, không tự động gắn nhãn vi phạm.</p><div class="mon-toolbar"><button class="mon-btn primary" id="loadMembers">↻ Tải thống kê thành viên</button><span class="mon-status" id="membersStatus">Chưa tải thống kê.</span></div><div class="mon-error" id="membersError"></div><div class="mon-table-wrap"><table class="mon-table"><thead><tr><th>Thành viên</th><th>Loại tài khoản</th><th>Trạng thái</th><th>Bài viết</th><th>Lượt xem</th><th>Yêu thích</th><th>Số dư Xu</th><th>Giao dịch 30 ngày</th><th>Hoạt động cuối</th></tr></thead><tbody id="membersRows"></tbody></table></div><div class="mon-result" id="membersAI" hidden></div></div></section>
</main>
<script>
(()=> {
const csrf=<?=json_encode($csrf)?>;
const safe=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const post=async(url,values)=>{const body=new URLSearchParams({...values,csrf});const r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body,credentials:'same-origin'});const d=await r.json();if(!r.ok)throw new Error(d.error||'Không thể tải dữ liệu.');return d;};
const ai=async(prompt)=>{const d=await post('ai.php',{action:'generate',task:'custom',prompt});return d.answer||'AI chưa trả về kết quả.';};
const error=(id,msg)=>{const el=document.getElementById(id);el.textContent=msg;el.style.display='block';};
const empty=(el,msg)=>el.innerHTML='<div class="mon-empty">'+safe(msg)+'</div>';
document.querySelectorAll('[data-tab]').forEach(b=>b.addEventListener('click',()=>{document.querySelectorAll('.mon-tab').forEach(x=>x.classList.toggle('active',x===b));document.querySelectorAll('.mon-panel').forEach(x=>x.classList.toggle('active',x.id==='panel-'+b.dataset.tab));}));
document.getElementById('loadRisk').addEventListener('click',async()=>{
 const btn=document.getElementById('loadRisk'),reads=document.getElementById('riskReads'),rewards=document.getElementById('riskRewards');btn.disabled=true;document.getElementById('riskError').style.display='none';document.getElementById('riskStatus').textContent='Đang quét...';
 try{const d=await post(location.href,{action:'risk_data'});window.tdRiskData=d;
 const render=(rows,kind)=>{const target=kind==='read'?reads:rewards;if(!rows.length){empty(target,'Không có trường hợp vượt ngưỡng cảnh báo trong dữ liệu hiện có.');return;}target.innerHTML=rows.map(x=>kind==='read'?'<article class="mon-item"><span class="mon-flag">Cần kiểm tra</span><h3>'+safe(x.display_name)+' · #'+Number(x.member_id)+'</h3><div class="mon-meta">Ngày '+safe(x.read_date)+' · '+Number(x.event_count)+' lượt ghi nhận · '+Number(x.qualified_count)+' lượt hợp lệ · '+Number(x.story_count)+' truyện · '+Number(x.visitor_count)+' mã người đọc · '+Number(x.active_seconds)+' giây hoạt động</div></article>':'<article class="mon-item"><span class="mon-flag">Cần đối soát</span><h3>'+safe(x.display_name)+' · #'+Number(x.member_id)+'</h3><div class="mon-meta">Ngày '+safe(x.reward_date)+' · '+Number(x.reward_count)+' giao dịch thưởng · '+Number(x.xu_total)+' Xu · '+Number(x.target_count)+' nội dung được thưởng</div></article>').join('');};
 render(d.reads,'read');render(d.rewards,'reward');document.getElementById('riskStatus').textContent='Đã quét: '+d.reads.length+' nhóm lượt đọc và '+d.rewards.length+' nhóm nhận xu vượt ngưỡng.'+(d.warnings&&d.warnings.length?' · Cảnh báo dữ liệu: '+d.warnings.join(' | '):'');
 }catch(e){error('riskError',e.message);document.getElementById('riskStatus').textContent='Không quét được.';}finally{btn.disabled=false;}
});
document.getElementById('analyzeRisk').addEventListener('click',async()=>{const b=document.getElementById('analyzeRisk'),out=document.getElementById('riskAI');if(!window.tdRiskData)return;b.disabled=true;out.hidden=false;out.textContent='AI đang đối chiếu dữ liệu...';try{out.textContent=await ai('PHÂN TÍCH DẤU HIỆU GIAN LẬN LƯỢT ĐỌC VÀ XU TRÊN TRUYỆN ĐÊM. Dữ liệu thống kê 14 ngày, được gom theo tài khoản/ngày. Đây chỉ là bộ lọc sơ bộ.\nNhóm lượt đọc vượt ngưỡng: '+JSON.stringify(window.tdRiskData.reads)+'\nNhóm giao dịch thưởng lượt đọc: '+JSON.stringify(window.tdRiskData.rewards)+'\n\nHãy phân tích: 1. Tóm tắt các trường hợp cần ưu tiên; 2. Số liệu nào bất thường và vì sao; 3. Giải thích các khả năng hợp lệ có thể gây ra; 4. Bằng chứng còn thiếu; 5. Các bước Admin nên kiểm tra tiếp theo. Không kết luận gian lận chỉ từ số lượng cao, không đề xuất trừ xu/khóa tài khoản tự động.');}catch(e){out.textContent=e.message;}finally{b.disabled=false;}});
document.getElementById('loadQuality').addEventListener('click',async()=>{
 const btn=document.getElementById('loadQuality'),list=document.getElementById('qualityList');btn.disabled=true;document.getElementById('qualityError').style.display='none';document.getElementById('qualityStatus').textContent='Đang tải...';
 try{const d=await post(location.href,{action:'quality_data'});window.tdQualityItems=d.items||[];if(!d.items.length)empty(list,'Không có bản nháp thành viên đang chờ kiểm tra.');else list.innerHTML=d.items.map((x,index)=>'<article class="mon-item"><h3>'+safe(x.title)+'</h3><div class="mon-meta">ID '+Number(x.id)+' · '+safe(x.category)+' · '+safe(x.story_kind)+' · '+safe(x.story_type)+' · Tác giả: '+safe(x.display_name||'Không rõ')+'</div><p>'+safe(x.description||'Chưa có mô tả')+'</p><button class="mon-btn primary" data-quality="'+index+'">✦ Đánh giá bằng AI</button><div class="mon-result" id="quality-result-'+index+'" hidden></div></article>').join('');document.getElementById('qualityStatus').textContent='Đã tải '+d.items.length+' nội dung bản nháp.';}catch(e){error('qualityError',e.message);document.getElementById('qualityStatus').textContent='Không tải được.';}finally{btn.disabled=false;}
});
document.getElementById('qualityList').addEventListener('click',async ev=>{const b=ev.target.closest('[data-quality]');if(!b)return;const item=(window.tdQualityItems||[])[Number(b.dataset.quality)];if(!item)return;const out=document.getElementById('quality-result-'+b.dataset.quality);b.disabled=true;out.hidden=false;out.textContent='AI đang đánh giá...';try{out.textContent=await ai('ĐÁNH GIÁ CHẤT LƯỢNG NỘI DUNG THẬT TRÊN TRUYỆN ĐÊM.\nID: '+item.id+'\nTiêu đề: '+item.title+'\nThể loại: '+item.category+'\nLoại: '+item.story_kind+' / '+item.story_type+'\nTác giả: '+item.display_name+'\nMô tả: '+item.description+'\nNội dung:\n'+item.content_excerpt+'\n\nHãy trả lời theo mục: 1. Tóm tắt; 2. Điểm mạnh; 3. Vấn đề về cấu trúc/diễn đạt; 4. Dấu hiệu spam, trùng lặp hoặc nội dung cần kiểm tra (chỉ nêu nếu có bằng chứng trong văn bản); 5. Đánh giá chất lượng 1-10 và lý do; 6. Đề xuất Admin: duyệt, yêu cầu chỉnh sửa hoặc kiểm tra thêm. Không khẳng định đạo văn nếu không có văn bản đối chiếu.');}catch(e){out.textContent=e.message;}finally{b.disabled=false;}});
document.getElementById('membersRows').addEventListener('click',async ev=>{const b=ev.target.closest('[data-member]');if(!b)return;const m=(window.tdMembers||[]).find(x=>Number(x.id)===Number(b.dataset.member));if(!m)return;const out=document.getElementById('membersAI');out.hidden=false;b.disabled=true;out.textContent='AI đang phân tích thành viên...';try{out.textContent=await ai('PHÂN TÍCH HOẠT ĐỘNG THÀNH VIÊN TRUYỆN ĐÊM.\nID: '+m.id+'\nTên hiển thị: '+m.display_name+'\nLoại tài khoản: '+m.account_type+'\nTrạng thái hoạt động: '+m.is_active+'\nNgày tạo: '+m.created_at+'\nHoạt động cuối: '+m.last_seen_at+'\nTổng bài viết: '+m.story_count+'; đã xuất bản: '+m.published_count+'; lượt xem: '+m.views_count+'; yêu thích: '+m.likes_count+'\nSố dư Xu: '+m.xu_balance+'; giao dịch 30 ngày: '+m.tx_count+'; Xu ròng giao dịch: '+m.tx_net+'\n\nĐánh giá khách quan: 1. Mức độ hoạt động; 2. Đóng góp nội dung; 3. Điểm tích cực; 4. Dấu hiệu cần kiểm tra nếu số liệu thật sự bất thường; 5. Đề xuất hỗ trợ/phát triển hoặc kiểm tra thêm. Không suy đoán tính cách, không gắn nhãn gian lận nếu không có bằng chứng.');out.scrollIntoView({behavior:'smooth',block:'center'});}catch(e){out.textContent=e.message;}finally{b.disabled=false;}});
document.getElementById('loadMembers').addEventListener('click',async()=>{
 const btn=document.getElementById('loadMembers'),rows=document.getElementById('membersRows');btn.disabled=true;document.getElementById('membersError').style.display='none';document.getElementById('membersStatus').textContent='Đang tải...';
 try{const d=await post(location.href,{action:'member_data'});window.tdMembers=d.members||[];rows.innerHTML=d.members.map(m=>'<tr><td><strong>'+safe(m.display_name)+'</strong><br><small>#'+Number(m.id)+'</small><br><button class="mon-btn" data-member="'+Number(m.id)+'">AI phân tích</button></td><td>'+safe(m.account_type)+'</td><td>'+(Number(m.is_active)===1?'Hoạt động':'Đã khóa')+'</td><td>'+Number(m.published_count)+' / '+Number(m.story_count)+'</td><td>'+Number(m.views_count)+'</td><td>'+Number(m.likes_count)+'</td><td>'+Number(m.xu_balance)+'</td><td>'+Number(m.tx_count)+' giao dịch<br>'+Number(m.tx_net)+' Xu ròng</td><td>'+safe(m.last_seen_at||'Chưa ghi nhận')+'</td></tr>').join('');if(!d.members.length)rows.innerHTML='<tr><td colspan="9">Chưa có dữ liệu thành viên.</td></tr>';document.getElementById('membersStatus').textContent='Đã tải '+d.members.length+' thành viên gần đây.';}catch(e){error('membersError',e.message);document.getElementById('membersStatus').textContent='Không tải được.';}finally{btn.disabled=false;}
});
})();
</script></body></html>