-- Le richieste lette dall'assistente: il progetto a cui si riferiscono e
-- cosa ha capito (perche' urgente, perche' forse extra), da far vedere a chi smista.
ALTER TABLE `client_requests` ADD COLUMN `work_order_id` INT UNSIGNED NULL AFTER `customer_id`;
ALTER TABLE `client_requests` ADD COLUMN `ai_note` TEXT NULL;
