CREATE TABLE llx_mcpserver_token (
  digest CHAR(64) NOT NULL PRIMARY KEY,
  entity INTEGER NOT NULL,
  client_id CHAR(32) NOT NULL,
  fk_user INTEGER NOT NULL,
  family CHAR(32) NOT NULL,
  audience CHAR(64) NOT NULL,
  kind VARCHAR(8) NOT NULL,
  can_write SMALLINT NOT NULL,
  expires_at BIGINT NOT NULL,
  consumed SMALLINT NOT NULL DEFAULT 0
) ENGINE=innodb;
