-- Uniquement pour la base de démo locale et jetable, après installation des modules RH.
-- N'ajoute aucun droit à un compte préexistant.
START TRANSACTION;
INSERT INTO llx_user (entity,login,firstname,lastname,statut,admin,employee,api_key)
SELECT 1, 'demo-approver-115','Approbation','Démo',1,0,1,'demo-approver-115-key'
WHERE EXISTS (SELECT 1 FROM llx_user WHERE rowid=1 AND api_key='demo-mcp-key-123')
AND NOT EXISTS (SELECT 1 FROM llx_user WHERE login='demo-approver-115' OR api_key='demo-approver-115-key');
SET @new_user = IF(ROW_COUNT() = 1, LAST_INSERT_ID(), 0);
INSERT INTO llx_user_rights (entity, fk_user, fk_id)
SELECT 1,@new_user,id FROM llx_rights_def WHERE @new_user > 0 AND
((module = 'mcpserver' AND perms = 'use') OR (module = 'holiday' AND perms IN ('read','approve'))
OR (module = 'expensereport' AND perms IN ('lire','approve')));
COMMIT;
SELECT rowid AS approver_id FROM llx_user WHERE login='demo-approver-115' AND api_key='demo-approver-115-key';
