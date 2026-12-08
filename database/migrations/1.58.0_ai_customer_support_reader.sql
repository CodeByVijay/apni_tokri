-- Run as a DBA after substituting your database, read-only account and allowed web server host.
-- Create that account separately with your normal secret provisioning workflow.
GRANT SELECT ON apni_tokri.ai_support_public_products TO 'apni_ai_reader'@'localhost';
GRANT SELECT ON apni_tokri.ai_support_public_variants TO 'apni_ai_reader'@'localhost';
GRANT SELECT ON apni_tokri.ai_support_public_knowledge TO 'apni_ai_reader'@'localhost';
GRANT SELECT ON apni_tokri.ai_support_public_delivery TO 'apni_ai_reader'@'localhost';
GRANT SELECT ON apni_tokri.ai_support_public_policies TO 'apni_ai_reader'@'localhost';
GRANT SELECT ON apni_tokri.ai_support_public_offers TO 'apni_ai_reader'@'localhost';
