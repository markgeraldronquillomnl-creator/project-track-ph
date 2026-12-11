ALTER TABLE projects ADD COLUMN province VARCHAR(80) NULL AFTER agency;
ALTER TABLE projects ADD COLUMN municipality VARCHAR(80) NULL AFTER province;
