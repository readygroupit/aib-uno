-- Elementi dei servizi (cosa comprende, con il prezzo), vendita "entrambi" (una tantum + canone),
-- commessa e processo di lavoro distinti nelle fasi, da dove arrivano i clienti.
-- Rilanciabile: aggiunge solo le colonne che mancano; salta le tabelle dei pacchetti non installati.
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'offer_type') = 0, 'ALTER TABLE `services` ADD COLUMN `offer_type` VARCHAR(20) NULL AFTER `category`', 'DO 0') INTO @add_services_offer_type;
PREPARE add_services_offer_type FROM @add_services_offer_type;
EXECUTE add_services_offer_type;
DEALLOCATE PREPARE add_services_offer_type;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'services' AND COLUMN_NAME = 'setup_price') = 0, 'ALTER TABLE `services` ADD COLUMN `setup_price` DECIMAL(10,2) NULL AFTER `price`', 'DO 0') INTO @add_services_setup_price;
PREPARE add_services_setup_price FROM @add_services_setup_price;
EXECUTE add_services_setup_price;
DEALLOCATE PREPARE add_services_setup_price;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables' AND COLUMN_NAME = 'price') = 0, 'ALTER TABLE `work_order_type_deliverables` ADD COLUMN `price` DECIMAL(10,2) NULL AFTER `description`', 'DO 0') INTO @add_work_order_type_deliverables_price;
PREPARE add_work_order_type_deliverables_price FROM @add_work_order_type_deliverables_price;
EXECUTE add_work_order_type_deliverables_price;
DEALLOCATE PREPARE add_work_order_type_deliverables_price;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables' AND COLUMN_NAME = 'billing_type') = 0, 'ALTER TABLE `work_order_type_deliverables` ADD COLUMN `billing_type` VARCHAR(20) NULL AFTER `price`', 'DO 0') INTO @add_work_order_type_deliverables_billing_type;
PREPARE add_work_order_type_deliverables_billing_type FROM @add_work_order_type_deliverables_billing_type;
EXECUTE add_work_order_type_deliverables_billing_type;
DEALLOCATE PREPARE add_work_order_type_deliverables_billing_type;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_deliverables' AND COLUMN_NAME = 'is_default') = 0, 'ALTER TABLE `work_order_type_deliverables` ADD COLUMN `is_default` TINYINT(1) NULL AFTER `always_included`', 'DO 0') INTO @add_work_order_type_deliverables_is_default;
PREPARE add_work_order_type_deliverables_is_default FROM @add_work_order_type_deliverables_is_default;
EXECUTE add_work_order_type_deliverables_is_default;
DEALLOCATE PREPARE add_work_order_type_deliverables_is_default;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_steps') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_steps' AND COLUMN_NAME = 'area') = 0, 'ALTER TABLE `work_order_type_steps` ADD COLUMN `area` VARCHAR(20) NULL AFTER `phase`', 'DO 0') INTO @add_work_order_type_steps_area;
PREPARE add_work_order_type_steps_area FROM @add_work_order_type_steps_area;
EXECUTE add_work_order_type_steps_area;
DEALLOCATE PREPARE add_work_order_type_steps_area;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_steps') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_type_steps' AND COLUMN_NAME = 'element_ids') = 0, 'ALTER TABLE `work_order_type_steps` ADD COLUMN `element_ids` VARCHAR(255) NULL AFTER `is_optional`', 'DO 0') INTO @add_work_order_type_steps_element_ids;
PREPARE add_work_order_type_steps_element_ids FROM @add_work_order_type_steps_element_ids;
EXECUTE add_work_order_type_steps_element_ids;
DEALLOCATE PREPARE add_work_order_type_steps_element_ids;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_deliverables') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'work_order_deliverables' AND COLUMN_NAME = 'type_deliverable_id') = 0, 'ALTER TABLE `work_order_deliverables` ADD COLUMN `type_deliverable_id` INT UNSIGNED NULL AFTER `work_order_id`', 'DO 0') INTO @add_work_order_deliverables_type_deliverable_id;
PREPARE add_work_order_deliverables_type_deliverable_id FROM @add_work_order_deliverables_type_deliverable_id;
EXECUTE add_work_order_deliverables_type_deliverable_id;
DEALLOCATE PREPARE add_work_order_deliverables_type_deliverable_id;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_services') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_services' AND COLUMN_NAME = 'element_ids') = 0, 'ALTER TABLE `customer_services` ADD COLUMN `element_ids` VARCHAR(255) NULL AFTER `service_id`', 'DO 0') INTO @add_customer_services_element_ids;
PREPARE add_customer_services_element_ids FROM @add_customer_services_element_ids;
EXECUTE add_customer_services_element_ids;
DEALLOCATE PREPARE add_customer_services_element_ids;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_services') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_services' AND COLUMN_NAME = 'setup_price') = 0, 'ALTER TABLE `customer_services` ADD COLUMN `setup_price` DECIMAL(10,2) NULL AFTER `price`', 'DO 0') INTO @add_customer_services_setup_price;
PREPARE add_customer_services_setup_price FROM @add_customer_services_setup_price;
EXECUTE add_customer_services_setup_price;
DEALLOCATE PREPARE add_customer_services_setup_price;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_lines') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_lines' AND COLUMN_NAME = 'element_ids') = 0, 'ALTER TABLE `quote_lines` ADD COLUMN `element_ids` VARCHAR(255) NULL AFTER `service_id`', 'DO 0') INTO @add_quote_lines_element_ids;
PREPARE add_quote_lines_element_ids FROM @add_quote_lines_element_ids;
EXECUTE add_quote_lines_element_ids;
DEALLOCATE PREPARE add_quote_lines_element_ids;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_lines') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quote_lines' AND COLUMN_NAME = 'setup_price') = 0, 'ALTER TABLE `quote_lines` ADD COLUMN `setup_price` DECIMAL(10,2) NULL AFTER `unit_price`', 'DO 0') INTO @add_quote_lines_setup_price;
PREPARE add_quote_lines_setup_price FROM @add_quote_lines_setup_price;
EXECUTE add_quote_lines_setup_price;
DEALLOCATE PREPARE add_quote_lines_setup_price;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'origin') = 0, 'ALTER TABLE `customers` ADD COLUMN `origin` VARCHAR(40) NULL AFTER `sector`', 'DO 0') INTO @add_customers_origin;
PREPARE add_customers_origin FROM @add_customers_origin;
EXECUTE add_customers_origin;
DEALLOCATE PREPARE add_customers_origin;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'contact_channel') = 0, 'ALTER TABLE `customers` ADD COLUMN `contact_channel` VARCHAR(30) NULL AFTER `origin`', 'DO 0') INTO @add_customers_contact_channel;
PREPARE add_customers_contact_channel FROM @add_customers_contact_channel;
EXECUTE add_customers_contact_channel;
DEALLOCATE PREPARE add_customers_contact_channel;
SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers') = 1 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customers' AND COLUMN_NAME = 'origin_note') = 0, 'ALTER TABLE `customers` ADD COLUMN `origin_note` VARCHAR(255) NULL AFTER `contact_channel`', 'DO 0') INTO @add_customers_origin_note;
PREPARE add_customers_origin_note FROM @add_customers_origin_note;
EXECUTE add_customers_origin_note;
DEALLOCATE PREPARE add_customers_origin_note;
-- Commessa: richiesta, preventivo e consegna. Tutto il resto e' lavoro.
UPDATE work_order_type_steps SET area = CASE WHEN completes_on IS NOT NULL OR phase IN ('Contatto', 'Preventivo') OR kind = 'consegna' THEN 'commessa' ELSE 'lavoro' END WHERE area IS NULL;
-- Le consegne dei progetti gia' aperti si collegano all'elemento del servizio da cui sono nate.
UPDATE work_order_deliverables d
  JOIN work_orders o ON o.id = d.work_order_id
  JOIN work_order_type_deliverables t ON t.work_order_type_id = o.work_order_type_id AND t.label = d.label AND t.status = 1
   SET d.type_deliverable_id = t.id
 WHERE d.type_deliverable_id IS NULL;
