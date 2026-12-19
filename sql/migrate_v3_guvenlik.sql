-- v3 security patch: old report passwords were stored in the database as plain text.
-- Run once RIGHT AFTER uploading the new version and BEFORE approving a new report.
-- Note: passwords of old reports are no longer shown in the panel; request the report again if needed.
UPDATE reports SET file_password = NULL;
