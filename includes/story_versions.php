<?php
declare(strict_types=1);

/** Check whether the optional history table has been installed. */
function sv_table_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $q = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='story_versions' LIMIT 1");
        $ready = (bool)$q->fetchColumn();
    } catch (Throwable $ignored) { $ready = false; }
    return $ready;
}

/**
 * Snapshots owned story content before edits. Requires story_versions migration.
 */
function sv_snapshot(PDO $pdo, int $storyId, int $memberId): array {
    $q = $pdo->prepare('SELECT id,member_id,title,category,description,cover_url,story_kind,story_type,short_content FROM stories WHERE id=? AND member_id=? LIMIT 1');
    $q->execute([$storyId, $memberId]);
    $story = $q->fetch(PDO::FETCH_ASSOC);
    if (!$story) throw new RuntimeException('Không tìm thấy tác phẩm của bạn.');

    $cq = $pdo->prepare('SELECT chapter_number,title,content,is_locked,unlock_price,status FROM chapters WHERE story_id=? ORDER BY chapter_number,id');
    $cq->execute([$storyId]);
    $chapters = $cq->fetchAll(PDO::FETCH_ASSOC);

    $tracks = [];
    try {
        $tq = $pdo->prepare('SELECT chapter_id,title,audio_url,source_type,duration_seconds,track_order,status FROM audio_tracks WHERE story_id=? ORDER BY track_order,id');
        $tq->execute([$storyId]);
        $tracks = $tq->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ignored) {
        // Older installations may not have the audio table.
    }

    return ['story'=>$story, 'chapters'=>$chapters, 'audio_tracks'=>$tracks];
}

function sv_capture(PDO $pdo, int $storyId, int $memberId, string $label='Tự động lưu'): void {
    if (!sv_table_ready($pdo)) return; // Keep editing/autosave working until the SQL migration is run.
    $snapshot = sv_snapshot($pdo, $storyId, $memberId);
    $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) throw new RuntimeException('Không thể tạo bản sao nội dung.');
    $hash = hash('sha256', $json);
    $last = $pdo->prepare('SELECT content_hash FROM story_versions WHERE story_id=? AND member_id=? ORDER BY id DESC LIMIT 1');
    $last->execute([$storyId, $memberId]);
    if (hash_equals((string)$last->fetchColumn(), $hash)) return;

    $ins = $pdo->prepare('INSERT INTO story_versions(story_id,member_id,version_label,snapshot_json,content_hash,created_at) VALUES(?,?,?,?,?,NOW())');
    $ins->execute([$storyId,$memberId,mb_substr($label,0,120),$json,$hash]);
    $pdo->prepare('DELETE FROM story_versions WHERE story_id=? AND member_id=? AND id NOT IN (SELECT id FROM (SELECT id FROM story_versions WHERE story_id=? AND member_id=? ORDER BY id DESC LIMIT 20) keep_versions)')
        ->execute([$storyId,$memberId,$storyId,$memberId]);
}

function sv_restore(PDO $pdo, int $versionId, int $storyId, int $memberId): void {
    $q = $pdo->prepare('SELECT snapshot_json FROM story_versions WHERE id=? AND story_id=? AND member_id=? LIMIT 1');
    $q->execute([$versionId,$storyId,$memberId]);
    $json = $q->fetchColumn();
    if (!is_string($json) || $json==='') throw new RuntimeException('Không tìm thấy phiên bản này.');
    $data = json_decode($json, true);
    if (!is_array($data) || !is_array($data['story']??null) || !is_array($data['chapters']??null)) throw new RuntimeException('Dữ liệu phiên bản không hợp lệ.');

    // Preserve the live state as a new version before replacing it.
    sv_capture($pdo,$storyId,$memberId,'Trước khi khôi phục');
    $s = $data['story'];
    $pdo->prepare("UPDATE stories SET title=?,category=?,description=?,cover_url=?,short_content=?,status='draft',updated_at=NOW() WHERE id=? AND member_id=?")
        ->execute([(string)$s['title'],(string)$s['category'],(string)$s['description'],(string)($s['cover_url']??''),$s['short_content']??null,$storyId,$memberId]);

    // Keep existing chapter IDs so related unlock/history records are not orphaned.
    $findChapter = $pdo->prepare('SELECT id FROM chapters WHERE story_id=? AND chapter_number=? ORDER BY id LIMIT 1');
    $updateChapter = $pdo->prepare("UPDATE chapters SET title=?,content=?,is_locked=?,unlock_price=?,status='draft' WHERE id=? AND story_id=?");
    $insertChapter = $pdo->prepare("INSERT INTO chapters(story_id,chapter_number,title,content,is_locked,unlock_price,status) VALUES(?,?,?,?,?,?,'draft')");
    $restoredNumbers = [];
    foreach ($data['chapters'] as $chapter) {
        if (!is_array($chapter)) continue;
        $number = (int)$chapter['chapter_number'];
        $restoredNumbers[] = $number;
        $findChapter->execute([$storyId,$number]);
        $existingId = (int)$findChapter->fetchColumn();
        if ($existingId > 0) {
            $updateChapter->execute([(string)$chapter['title'],(string)$chapter['content'],(int)$chapter['is_locked'],(int)$chapter['unlock_price'],$existingId,$storyId]);
        } else {
            $insertChapter->execute([$storyId,$number,(string)$chapter['title'],(string)$chapter['content'],(int)$chapter['is_locked'],(int)$chapter['unlock_price']]);
        }
    }
    // Chapters created after the selected version are kept for safety but remain unpublished.
    if ($restoredNumbers) {
        $placeholders = implode(',', array_fill(0,count($restoredNumbers),'?'));
        $pdo->prepare("UPDATE chapters SET status='draft' WHERE story_id=? AND chapter_number NOT IN ($placeholders)")->execute(array_merge([$storyId],$restoredNumbers));
    } else {
        $pdo->prepare("UPDATE chapters SET status='draft' WHERE story_id=?")->execute([$storyId]);
    }
    // Restore audio metadata by track order without deleting uploaded files or changing row IDs.
    if (isset($data['audio_tracks']) && is_array($data['audio_tracks'])) {
        try {
            $findTrack = $pdo->prepare('SELECT id FROM audio_tracks WHERE story_id=? AND track_order=? ORDER BY id LIMIT 1');
            $updateTrack = $pdo->prepare("UPDATE audio_tracks SET title=?,audio_url=?,source_type=?,duration_seconds=?,status='draft' WHERE id=? AND story_id=?");
            $insertTrack = $pdo->prepare("INSERT INTO audio_tracks(story_id,chapter_id,title,audio_url,source_type,duration_seconds,track_order,status) VALUES(?,NULL,?,?,?,?,?,'draft')");
            $restoredOrders = [];
            foreach ($data['audio_tracks'] as $track) {
                if (!is_array($track)) continue;
                $order = (int)$track['track_order'];
                $restoredOrders[] = $order;
                $findTrack->execute([$storyId,$order]);
                $existingTrackId = (int)$findTrack->fetchColumn();
                if ($existingTrackId > 0) {
                    $updateTrack->execute([(string)$track['title'],(string)$track['audio_url'],(string)$track['source_type'],(int)$track['duration_seconds'],$existingTrackId,$storyId]);
                } else {
                    $insertTrack->execute([$storyId,(string)$track['title'],(string)$track['audio_url'],(string)$track['source_type'],(int)$track['duration_seconds'],$order]);
                }
            }
            if ($restoredOrders) {
                $placeholders = implode(',', array_fill(0,count($restoredOrders),'?'));
                $pdo->prepare("UPDATE audio_tracks SET status='draft' WHERE story_id=? AND track_order NOT IN ($placeholders)")->execute(array_merge([$storyId],$restoredOrders));
            } else {
                $pdo->prepare("UPDATE audio_tracks SET status='draft' WHERE story_id=?")->execute([$storyId]);
            }
        } catch (Throwable $ignored) {
            // Text and chapter restoration must still work if the audio table is unavailable.
        }
    }
    $pdo->prepare("DELETE FROM story_moderation_reviews WHERE target_type='story' AND target_id=?")->execute([$storyId]);
}
