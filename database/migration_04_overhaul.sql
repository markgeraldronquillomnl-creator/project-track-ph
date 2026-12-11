-- Project Track PH – migration 04 (lifecycle, photos, real analytics history).
-- Safe to run more than once (MariaDB 10.0.2+ / XAMPP). Run in phpMyAdmin or:
--   C:\xampp\mysql\bin\mysql.exe -u root < database\migration_04_overhaul.sql
USE projecttrack_ph;

-- ---- tables that earlier migrations created (no-op when they already exist) ----
CREATE TABLE IF NOT EXISTS report_limits (
  ip_address VARCHAR(45) NOT NULL, last_request_time INT UNSIGNED NOT NULL, request_count INT NOT NULL DEFAULT 1,
  PRIMARY KEY (ip_address)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS citizen_reports (
  id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL,
  category ENUM('delay','quality','budget','safety','other') NOT NULL, message TEXT NOT NULL,
  contact VARCHAR(120) NULL, photo_path TEXT NULL,
  status ENUM('new','under_review','verified','rejected','resolved') NOT NULL DEFAULT 'new', admin_note TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- projects: location, lifecycle status, description ----
ALTER TABLE projects ADD COLUMN IF NOT EXISTS province VARCHAR(80) NULL AFTER agency;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS municipality VARCHAR(80) NULL AFTER province;
ALTER TABLE projects ADD COLUMN IF NOT EXISTS status ENUM('planned','ongoing','completed') NOT NULL DEFAULT 'ongoing';
ALTER TABLE projects ADD COLUMN IF NOT EXISTS description TEXT NULL;

-- ---- proof images: several comma-separated URLs need more than varchar(255) ----
ALTER TABLE milestones ADD COLUMN IF NOT EXISTS expected_date DATETIME NULL;
ALTER TABLE milestones ADD COLUMN IF NOT EXISTS actual_date DATETIME NULL;
ALTER TABLE milestones ADD COLUMN IF NOT EXISTS description TEXT NULL;
ALTER TABLE milestones ADD COLUMN IF NOT EXISTS proof_image_url TEXT NULL;
ALTER TABLE milestones MODIFY proof_image_url TEXT NULL;
ALTER TABLE risk_logs ADD COLUMN IF NOT EXISTS reported_date DATETIME NULL DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE risk_logs ADD COLUMN IF NOT EXISTS description TEXT NULL;
ALTER TABLE risk_logs ADD COLUMN IF NOT EXISTS proof_image_url TEXT NULL;
ALTER TABLE risk_logs MODIFY proof_image_url TEXT NULL;
ALTER TABLE risk_logs MODIFY severity VARCHAR(16) NOT NULL DEFAULT 'M';
ALTER TABLE project_updates ADD COLUMN IF NOT EXISTS proof_image_url TEXT NULL;
ALTER TABLE project_updates MODIFY proof_image_url TEXT NULL;
ALTER TABLE citizen_reports MODIFY photo_path TEXT NULL;

-- ---- project photo gallery (planned -> progress -> completed) ----
CREATE TABLE IF NOT EXISTS project_photos (
  id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, url VARCHAR(255) NOT NULL, caption VARCHAR(200) NULL,
  kind ENUM('planned','progress','completed') NOT NULL DEFAULT 'progress', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX(project_id, created_at),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- analytics: real per-report health history + richer results ----
CREATE TABLE IF NOT EXISTS project_risk_history (
  id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, report_date DATE NOT NULL, health_score TINYINT NOT NULL,
  progress DECIMAL(5,2) NOT NULL, expected_progress DECIMAL(5,2) NULL, computed_at DATETIME NOT NULL,
  UNIQUE KEY uq_hist (project_id, report_date),
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE analytics_results ADD COLUMN IF NOT EXISTS used_budget DECIMAL(15,2) NULL;
ALTER TABLE analytics_results ADD COLUMN IF NOT EXISTS budget_utilization DECIMAL(6,1) NULL;
ALTER TABLE analytics_results ADD COLUMN IF NOT EXISTS confidence VARCHAR(10) NULL;
ALTER TABLE analytics_results ADD COLUMN IF NOT EXISTS insights_fil TEXT NULL;
ALTER TABLE analytics_results ADD COLUMN IF NOT EXISTS factor_details TEXT NULL;
ALTER TABLE analytics_results MODIFY expected_progress DECIMAL(5,2) NULL;
ALTER TABLE analytics_results MODIFY progress_variance DECIMAL(6,1) NULL;
ALTER TABLE predictions ADD COLUMN IF NOT EXISTS confidence VARCHAR(10) NULL;
ALTER TABLE predictions ADD COLUMN IF NOT EXISTS projected_finish DATE NULL;
ALTER TABLE predictions MODIFY status VARCHAR(100) NULL;
ALTER TABLE anomalies ADD COLUMN IF NOT EXISTS description_fil TEXT NULL;
ALTER TABLE analytics_alerts ADD COLUMN IF NOT EXISTS message_fil TEXT NULL;
CREATE INDEX IF NOT EXISTS idx_results_project_id ON analytics_results (project_id, id);
CREATE INDEX IF NOT EXISTS idx_predictions_project_id ON predictions (project_id, id);

-- ---- data fixes ----
-- A frozen "as-of date" made the public site analyse a day in the past, so new entries never showed up.
-- Removing it makes analytics use today's date (it can be re-set in Admin > Settings for demos).
DELETE FROM analytics_config WHERE k='as_of_date';
-- Health score is now "higher = better"; labels are LOW / MEDIUM / HIGH / CRITICAL concern (was GOOD / WARNING / CRITICAL).
UPDATE analytics_results SET risk_level = CASE WHEN risk_score > 75 THEN 'LOW' WHEN risk_score > 50 THEN 'MEDIUM'
  WHEN risk_score > 25 THEN 'HIGH' ELSE 'CRITICAL' END;

