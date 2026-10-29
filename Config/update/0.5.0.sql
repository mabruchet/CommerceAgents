-- 0.5.0: the module reaches the AI models through the AI layer of the core. What
-- its own LLM layer stored has no reader left: the model catalogue, the model and
-- provider chosen per agent, and the tokens, model and cost of each message. The
-- journal of the core only records the calls made through it, after the upgrade:
-- the tokens, model and cost stored before 0.5.0 are deleted here and are not
-- copied anywhere (export `agent_message` first to keep them). Provider keys and budgets kept in
-- `module_config` are not touched here: `commerceagents:migrate-ai-settings` moves
-- them. `agent_definition.monthly_budget_usd` stays until that command has carried it.
-- Replayable: every statement checks before it drops.
--
-- Writes also reach the core: the proposals of the agents are approvals of the AI tool registry, decided in the
-- back office. `auto_apply` had no reader left and contradicted that. An agent acts for the administrator who
-- saved it (`acting_admin_id`); the agents that exist keep NULL, nobody is guessed, and a NULL agent is offered
-- no tool of the registry until an administrator saves it again.
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `agent_model`;

-- MySQL has no `DROP COLUMN IF EXISTS` nor `ADD COLUMN IF NOT EXISTS` (MariaDB only): each change is run when
-- the column is there, or missing, as information_schema says (a prepared statement, so the file needs no DELIMITER).

-- Deletes the token, model and cost history of the messages written before 0.5.0: it is not in the journal of the core.
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_message' AND `COLUMN_NAME` = 'tokens_in'),
    'ALTER TABLE `agent_message` DROP COLUMN `tokens_in`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_message' AND `COLUMN_NAME` = 'tokens_out'),
    'ALTER TABLE `agent_message` DROP COLUMN `tokens_out`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_message' AND `COLUMN_NAME` = 'model'),
    'ALTER TABLE `agent_message` DROP COLUMN `model`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_message' AND `COLUMN_NAME` = 'cost'),
    'ALTER TABLE `agent_message` DROP COLUMN `cost`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_definition' AND `COLUMN_NAME` = 'provider'),
    'ALTER TABLE `agent_definition` DROP COLUMN `provider`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_definition' AND `COLUMN_NAME` = 'model'),
    'ALTER TABLE `agent_definition` DROP COLUMN `model`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_definition' AND `COLUMN_NAME` = 'auto_apply'),
    'ALTER TABLE `agent_definition` DROP COLUMN `auto_apply`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_definition' AND `COLUMN_NAME` = 'acting_admin_id'),
    'ALTER TABLE `agent_definition` ADD COLUMN `acting_admin_id` INTEGER NULL AFTER `preset_code`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

-- Neither has `ADD CONSTRAINT IF NOT EXISTS` for foreign keys: the statement is only run when the constraint is missing.
SET @commerceagents_fk = IF(
    EXISTS (
        SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS`
        WHERE `CONSTRAINT_SCHEMA` = DATABASE()
          AND `TABLE_NAME` = 'agent_definition'
          AND `CONSTRAINT_NAME` = 'fk_agent_definition_acting_admin'
    ),
    'DO 0',
    'ALTER TABLE `agent_definition` ADD CONSTRAINT `fk_agent_definition_acting_admin` FOREIGN KEY (`acting_admin_id`) REFERENCES `admin` (`id`) ON DELETE SET NULL'
);
PREPARE `commerceagents_fk_statement` FROM @commerceagents_fk;
EXECUTE `commerceagents_fk_statement`;
DEALLOCATE PREPARE `commerceagents_fk_statement`;

-- The approved review replies point at the approval of the core that allowed them (no foreign key: the core
-- purges its old approvals). `staged_change_id` keeps the replies approved before.
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_review_reply' AND `COLUMN_NAME` = 'approval_id'),
    'ALTER TABLE `agent_review_reply` ADD COLUMN `approval_id` INTEGER NULL AFTER `staged_change_id`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

-- `agent_staged_change` stays as the read-only history of what was decided before 0.5.0. What was still waiting
-- can no longer be approved anywhere: it is closed, with the note `migrated`.
UPDATE `agent_staged_change` SET `status` = 'rejected', `error` = 'migrated' WHERE `status` = 'pending';

-- The capability `marketing.write` no longer exists: a visitor's newsletter opt-in is a scenario of the module, not
-- something an agent is granted. Rows that still carry it are dropped.
DELETE FROM `agent_capability` WHERE `capability` = 'marketing.write';

SET FOREIGN_KEY_CHECKS = 1;
