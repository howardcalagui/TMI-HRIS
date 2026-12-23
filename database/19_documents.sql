-- 19_documents.sql — document repository categories (section 8). Safe to run more than once (also applied automatically).
-- document_categories and employee_documents (versions, verification, expiry) are in your original schema.
-- access_level: employee = the employee, HR and Management · hr = the employee and HR · management = HR and Management · restricted = HR only
INSERT IGNORE INTO document_categories (name, access_level) VALUES
 ('Personal Documents','employee'), ('Government IDs','hr'), ('Employment Documents','employee'), ('Contracts','employee'),
 ('Medical Records','restricted'), ('Clearances','hr'), ('Training Certificates','hr'), ('Licenses','employee'),
 ('Performance Evaluations','hr'), ('Disciplinary Records','restricted'), ('Company Issuances','employee'),
 ('Payroll Documents','hr'), ('Separation Documents','hr');
