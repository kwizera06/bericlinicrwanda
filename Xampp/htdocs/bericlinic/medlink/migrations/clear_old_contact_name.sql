-- Remove another clinic's name stored as an insurer contact person. Safe to re-run.
UPDATE insurance_companies SET contact_person = '' WHERE contact_person = 'IRAMIRO CLINIC LTD';
