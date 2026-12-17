SET @add_recycle_state = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{{prefix}}tenant_admin' AND COLUMN_NAME='disable_before_recycle'), 'SELECT 1', 'ALTER TABLE `{{prefix}}tenant_admin` ADD COLUMN `disable_before_recycle` tinyint(1) unsigned DEFAULT NULL');
PREPARE recycle_state FROM @add_recycle_state;
EXECUTE recycle_state;
DEALLOCATE PREPARE recycle_state;
