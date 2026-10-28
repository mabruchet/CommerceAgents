-- The `model` and `cost` columns of `agent_message` and the `agent_model` table
-- created here belonged to the LLM layer the module no longer has: the core
-- keeps the model, the tokens and the cost in its own journal. 0.5.0.sql drops
-- them; they are no longer created, because every update file is replayed on
-- each update and a column added here would have to be dropped again there.
SET FOREIGN_KEY_CHECKS = 0;
SET FOREIGN_KEY_CHECKS = 1;
