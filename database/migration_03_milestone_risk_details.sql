USE projecttrack_ph;

ALTER TABLE milestones 
ADD COLUMN expected_date DATETIME NULL AFTER status,
ADD COLUMN actual_date DATETIME NULL AFTER expected_date,
ADD COLUMN description TEXT NULL AFTER actual_date,
ADD COLUMN proof_image_url VARCHAR(255) NULL AFTER description;

ALTER TABLE risk_logs
ADD COLUMN reported_date DATETIME NULL DEFAULT CURRENT_TIMESTAMP AFTER title,
ADD COLUMN description TEXT NULL AFTER reported_date,
ADD COLUMN proof_image_url VARCHAR(255) NULL AFTER description;

ALTER TABLE project_updates
ADD COLUMN proof_image_url VARCHAR(255) NULL AFTER used_budget;
