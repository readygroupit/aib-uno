-- Documenti letti dall'IA (App\Documents\DocumentAnalyzer): quando, cosi' ogni file si legge una volta sola.
-- Rilanciabile: aggiunge la colonna solo se manca.
SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents' AND COLUMN_NAME = 'analyzed_at') = 0, 'ALTER TABLE `documents` ADD COLUMN `analyzed_at` DATETIME NULL AFTER `local_path`', 'DO 0') INTO @add_doc_analyzed;
PREPARE add_doc_analyzed FROM @add_doc_analyzed;
EXECUTE add_doc_analyzed;
DEALLOCATE PREPARE add_doc_analyzed;
