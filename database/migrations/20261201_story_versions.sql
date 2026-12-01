-- Truyện Đêm: lịch sử phiên bản nội dung tác giả
-- Chạy một lần trong phpMyAdmin trên đúng database website.
CREATE TABLE IF NOT EXISTS story_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  story_id INT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  version_label VARCHAR(120) NOT NULL DEFAULT 'Tự động lưu',
  snapshot_json LONGTEXT NOT NULL,
  content_hash CHAR(64) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_story_versions_owner (story_id, member_id, id),
  KEY idx_story_versions_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
