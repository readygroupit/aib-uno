-- "Lavorare le fasi di tutti": segnare fatte, approvare e compilare anche le fasi
-- assegnate ad altri (vedi App\Work\TaskService::canWork()). Senza, ognuno lavora
-- solo le sue fasi e quelle dei progetti di cui e' responsabile.
INSERT INTO permissions (permission_group_id, code, name, description, category, sort_order, status, created_at, created_by)
SELECT g.id, 'work_orders.manage', 'Lavorare le fasi di tutti', 'Segnare fatte, approvare e compilare anche le fasi dei progetti assegnate ad altri.', 'edit', 0, 1, NOW(), 1
FROM permission_groups g WHERE g.code = 'work_orders' AND g.status = 1
  AND NOT EXISTS (SELECT 1 FROM permissions WHERE code = 'work_orders.manage' AND status = 1)
LIMIT 1;
INSERT IGNORE INTO profile_permissions (profile_id, permission_id, status, created_at, created_by)
SELECT pr.id, pe.id, 1, NOW(), 1 FROM profiles pr JOIN permissions pe
WHERE pr.status = 1 AND pe.status = 1 AND pe.code = 'work_orders.manage'
  AND pr.name IN ('Amministratore', 'Direzione', 'Team leader e amministrazione');
