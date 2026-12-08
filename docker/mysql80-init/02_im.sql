-- IM demo 持久化表（MySQL 8.0）
-- 仅首次初始化空卷时由 docker-entrypoint-initdb.d 执行；已有库请手工迁移。

CREATE TABLE IF NOT EXISTS typephp_test.im_messages (
  id BIGINT UNSIGNED NOT NULL COMMENT 'snowflake id',
  conversation_id VARCHAR(96) NOT NULL,
  from_uid VARCHAR(64) NOT NULL,
  to_uid VARCHAR(64) NOT NULL DEFAULT '',
  client_msg_id VARCHAR(64) NOT NULL DEFAULT '' COMMENT '客户端幂等键，空表示不使用',
  client_key VARCHAR(64) GENERATED ALWAYS AS (NULLIF(client_msg_id, '')) STORED,
  body TEXT NOT NULL,
  created_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (id),
  KEY idx_conversation_id (conversation_id, id),
  UNIQUE KEY uk_from_client (from_uid, client_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 已有库升级（手工执行一次）：
-- ALTER TABLE typephp_test.im_messages
--   ADD COLUMN client_msg_id VARCHAR(64) NOT NULL DEFAULT '' AFTER to_uid,
--   ADD COLUMN client_key VARCHAR(64) GENERATED ALWAYS AS (NULLIF(client_msg_id, '')) STORED,
--   ADD UNIQUE KEY uk_from_client (from_uid, client_key);

CREATE TABLE IF NOT EXISTS typephp_test.im_read_receipts (
  conversation_id VARCHAR(96) NOT NULL,
  uid VARCHAR(64) NOT NULL,
  last_message_id BIGINT UNSIGNED NOT NULL,
  updated_at INT UNSIGNED NOT NULL,
  PRIMARY KEY (conversation_id, uid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
