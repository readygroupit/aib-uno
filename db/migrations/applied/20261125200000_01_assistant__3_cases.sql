-- I casi aperti: un cliente su cui piu' segnali (pagamenti, progetti fermi,
-- umore, rinnovo vicino) vanno guardati insieme. Uno per cliente finche' e'
-- aperto; si aggiorna solo quando cambia qualcosa (storia in 'history').
CREATE TABLE IF NOT EXISTS `assistant_cases` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `status` TINYINT NOT NULL DEFAULT 1,
  `customer_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NULL,
  `level` VARCHAR(20) NOT NULL,
  `score` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `signals` TEXT NULL,
  `plan` TEXT NULL,
  `history` TEXT NULL,
  `stage` VARCHAR(20) NOT NULL,
  `opened_at` DATETIME NOT NULL,
  `changed_at` DATETIME NOT NULL,
  `closed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `created_by` INT UNSIGNED NULL,
  `updated_at` DATETIME NULL,
  `updated_by` INT UNSIGNED NULL,
  KEY `idx_assistant_cases_customer` (`customer_id`, `stage`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "Vedere il quadro dell'agenzia": tutti i casi aperti e il resoconto della settimana.
INSERT INTO permission_groups (parent_id, code, name, description, sort_order, status, created_at, created_by)
SELECT 1, 'assistant', 'Agenti', 'Gli agenti dell''assistente', 0, 1, NOW(), 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM permission_groups WHERE code = 'assistant' AND status = 1);
INSERT INTO permissions (permission_group_id, code, name, description, category, sort_order, status, created_at, created_by)
SELECT g.id, 'assistant.overview', 'Vedere il quadro dell''agenzia', 'Tutti i clienti da guardare (non solo i propri), i numeri del mattino e il resoconto della settimana.', 'view', 1, 1, NOW(), 1
FROM permission_groups g WHERE g.code = 'assistant' AND g.status = 1
  AND NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'assistant.overview' AND status = 1);
INSERT IGNORE INTO profile_permissions (profile_id, permission_id, status, created_at, created_by)
SELECT pr.id, pe.id, 1, NOW(), 1 FROM profiles pr JOIN permissions pe
WHERE pr.status = 1 AND pe.status = 1 AND pe.code = 'assistant.overview'
  AND pr.name IN ('Amministratore', 'Direzione');
