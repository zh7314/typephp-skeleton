-- mysql80 容器首次初始化种子（utf8mb4 + utf8mb4_general_ci，兼容 5.7/8.0 双代）
CREATE DATABASE IF NOT EXISTS typephp_test
  DEFAULT CHARACTER SET utf8mb4
  DEFAULT COLLATE utf8mb4_general_ci;

USE typephp_test;

CREATE TABLE IF NOT EXISTS admin (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(64) NOT NULL,
  display_name VARCHAR(128) NOT NULL DEFAULT '',
  role VARCHAR(32) NOT NULL DEFAULT 'admin',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_admin_username (username)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_general_ci;

INSERT IGNORE INTO admin (username, display_name, role) VALUES
  ('admin',    '超级管理员', 'super'),
  ('operator', '运维操作员', 'operator'),
  ('auditor',  '审计员',     'auditor'),
  ('readonly', '只读访客',   'viewer');
