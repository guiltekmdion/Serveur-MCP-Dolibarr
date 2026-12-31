CREATE TABLE llx_mcpserver_client (
  client_id CHAR(32) NOT NULL PRIMARY KEY,
  entity INTEGER NOT NULL,
  label VARCHAR(100) NOT NULL,
  redirect_uri VARCHAR(1024) NOT NULL,
  secret_hash VARCHAR(255) NOT NULL,
  cipher_key VARCHAR(1024) NOT NULL
) ENGINE=innodb;
