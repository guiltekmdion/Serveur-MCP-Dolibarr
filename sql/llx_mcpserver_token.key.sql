ALTER TABLE llx_mcpserver_token ADD INDEX idx_mcpserver_grant (entity, client_id, fk_user);
ALTER TABLE llx_mcpserver_token ADD INDEX idx_mcpserver_family (family);
ALTER TABLE llx_mcpserver_token ADD INDEX idx_mcpserver_expiry (expires_at);
