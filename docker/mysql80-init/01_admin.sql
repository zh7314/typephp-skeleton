-- mysql80 容器首次初始化种子（utf8mb4 + utf8mb4_general_ci，兼容 5.7/8.0 双代）
--
-- 说明：`typephp_test.admin` 不是业务表，而是 database / orm 包集成测试的夹具表
-- （见 vendor/typephp-skeleton-core/{database,orm}/tests）。测试会自己插探针数据并清理，
-- 这里的种子行只用来满足 `find(1)` 这类「表里至少有一条」的断言。
-- 必须显式声明连接字符集：官方镜像的 entrypoint 用 `mysql < file` 导入，
-- 容器内 locale 是 POSIX，客户端默认 latin1；不写这一行，文件里的 UTF-8 中文会
-- 被当成 latin1 再转一次 UTF-8，落库变成「é™ˆå·¥」这种双重编码（实测踩过）。
SET NAMES utf8mb4;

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

-- 角色只使用四个既有取值（super / operator / auditor / viewer），不新增未定义枚举；
-- INSERT IGNORE + username 唯一键保证本文件可重复执行。
INSERT IGNORE INTO admin (username, display_name, role, created_at) VALUES
  ('admin',        '超级管理员',     'super',    '2026-11-18 09:00:00'),
  ('root_backup',  '备用超管',       'super',    '2026-11-24 16:20:00'),
  ('operator',     '运维操作员',     'operator', '2026-11-18 09:05:00'),
  ('dba_wang',     '王工（DBA）',    'operator', '2026-11-20 09:12:00'),
  ('dba_chen',     '陈工（DBA）',    'operator', '2026-11-20 09:15:30'),
  ('dba_sun',      '孙工（DBA）',    'operator', '2026-11-25 11:11:11'),
  ('devops_zhang', '张三（运维）',   'operator', '2026-11-22 14:30:00'),
  ('devops_liu',   '刘四（运维）',   'operator', '2026-11-22 14:33:12'),
  ('auditor',      '审计员',         'auditor',  '2026-11-18 09:10:00'),
  ('audit_li',     '李审计',         'auditor',  '2026-11-21 10:02:11'),
  ('audit_zhao',   '赵审计',         'auditor',  '2026-11-21 10:05:44'),
  ('audit_zhou',   '周审计',         'auditor',  '2026-11-26 09:30:00'),
  ('readonly',     '只读访客',       'viewer',   '2026-11-18 09:15:00'),
  ('guest_visitor','访客账号',       'viewer',   '2026-11-23 08:45:00'),
  ('guest_demo',   '演示只读账号',   'viewer',   '2026-11-23 08:47:20'),
  ('viewer_ops',   '外包只读',       'viewer',   '2026-11-27 15:05:05');
