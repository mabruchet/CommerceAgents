-- 0.5.0: the module reaches the AI models through the AI layer of the core. What
-- its own LLM layer stored has no reader left: the model catalogue, the model and
-- provider chosen per agent, and the tokens, model and cost of each message (the
-- journal of the core keeps them). Provider keys and budgets kept in
-- `module_config` are not touched here: `commerceagents:migrate-ai-settings` moves
-- them. `agent_definition.monthly_budget_usd` stays until that command has carried it.
-- Replayable: every statement checks before it drops.
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `agent_model`;

ALTER TABLE `agent_message`
    DROP COLUMN IF EXISTS `tokens_in`,
    DROP COLUMN IF EXISTS `tokens_out`,
    DROP COLUMN IF EXISTS `model`,
    DROP COLUMN IF EXISTS `cost`;

ALTER TABLE `agent_definition`
    DROP COLUMN IF EXISTS `provider`,
    DROP COLUMN IF EXISTS `model`;

SET FOREIGN_KEY_CHECKS = 1;
