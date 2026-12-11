-- Project Track PH – AI & Analytics module. Import in phpMyAdmin (XAMPP).
CREATE DATABASE IF NOT EXISTS projecttrack_ph CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'ptrack_user'@'localhost' IDENTIFIED BY 'ptrack_secure_pass';
GRANT SELECT, INSERT, UPDATE, DELETE ON projecttrack_ph.* TO 'ptrack_user'@'localhost';
FLUSH PRIVILEGES;
USE projecttrack_ph;
-- ===== SOURCE TABLES (placeholders for the other groups' modules) =====
-- If the main system already has equivalents, DROP these and adjust the queries in api/engine.php instead.
CREATE TABLE IF NOT EXISTS projects(
 id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, agency VARCHAR(80),
 start_date DATE NOT NULL, end_date DATE NOT NULL, budget DECIMAL(15,2) NULL);
CREATE TABLE IF NOT EXISTS milestones(
 id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, title VARCHAR(200),
 status ENUM('completed','delayed','pending','overdue') NOT NULL,
 FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS risk_logs(
 id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, severity ENUM('H','M','L') NOT NULL, title VARCHAR(200),
 FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS project_updates(   -- weekly progress/budget snapshots
 id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, report_date DATE NOT NULL,
 progress DECIMAL(5,2) NOT NULL, used_budget DECIMAL(15,2) NULL, UNIQUE(project_id,report_date),
 FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);

-- ===== ANALYTICS TABLES (owned by this module) =====
CREATE TABLE IF NOT EXISTS analytics_config(k VARCHAR(40) PRIMARY KEY, v VARCHAR(255) NOT NULL);
CREATE TABLE IF NOT EXISTS analytics_runs(
 id INT AUTO_INCREMENT PRIMARY KEY, run_at DATETIME DEFAULT CURRENT_TIMESTAMP, projects_analyzed INT DEFAULT 0, triggered_by VARCHAR(40));
CREATE TABLE IF NOT EXISTS analytics_results(   -- one row per project per run = analytics history
 id INT AUTO_INCREMENT PRIMARY KEY, run_id INT NOT NULL, project_id INT NOT NULL, risk_score TINYINT NOT NULL, risk_level VARCHAR(10) NOT NULL,
 predicted_delay_days INT NULL, progress DECIMAL(5,2), expected_progress DECIMAL(5,2), progress_variance DECIMAL(6,1),
 budget_deviation DECIMAL(6,1) NULL, anomaly_count INT DEFAULT 0, performance_status VARCHAR(20),
 factors TEXT, insights TEXT, generated_at DATETIME NOT NULL, INDEX(project_id,generated_at),
 FOREIGN KEY(run_id) REFERENCES analytics_runs(id) ON DELETE CASCADE, FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS predictions(
 id INT AUTO_INCREMENT PRIMARY KEY, run_id INT NOT NULL, project_id INT NOT NULL, predicted_delay_days INT NULL, status VARCHAR(100),
 r2 DECIMAL(5,3) NULL, points INT, model_type VARCHAR(40) DEFAULT 'linear_regression', generated_at DATETIME NOT NULL,
 FOREIGN KEY(run_id) REFERENCES analytics_runs(id) ON DELETE CASCADE, FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS anomalies(
 id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, anomaly_type VARCHAR(60) NOT NULL, description TEXT, severity VARCHAR(10),
 status ENUM('open','acknowledged','resolved','cleared') DEFAULT 'open', detected_at DATETIME NOT NULL, UNIQUE(project_id,anomaly_type),
 FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);
CREATE TABLE IF NOT EXISTS analytics_alerts(
 id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, alert_type VARCHAR(60) NOT NULL, message TEXT, severity VARCHAR(10),
 status ENUM('new','read','dismissed','cleared') DEFAULT 'new', created_at DATETIME NOT NULL, UNIQUE(project_id,alert_type),
 FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE);

-- ===== SAMPLE DATA (development only) =====
INSERT INTO analytics_config(k,v) VALUES('as_of_date','2026-10-01') ON DUPLICATE KEY UPDATE v=v;  -- clear in Settings to use today's date
INSERT INTO projects(id,name,agency,start_date,end_date,budget) VALUES
(1,'Construction of Municipal Health Center','DOH','2026-03-01','2026-11-30',10000000),
(2,'Barangay Road Concreting – Phase 1','DPWH','2026-06-01','2027-01-31',6000000),
(3,'Elementary School Building, Phase 2','DepEd','2026-01-15','2026-09-15',15000000),
(4,'Public Market Rehabilitation','LGU','2026-04-01','2026-12-15',12000000),
(5,'Flood Control Drainage System','DPWH','2026-02-01','2026-10-31',20000000),
(6,'Solar Street Lighting Program','LGU','2026-07-01','2027-02-28',4500000),
(7,'Water Supply Line Extension','DPWH','2026-02-01','2026-09-20',7500000),
(8,'Community Health Clinic (new – incomplete data)','DOH','2026-08-15','2027-03-31',NULL)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO project_updates(project_id,report_date,progress,used_budget) VALUES
(1,'2026-09-03',30,6.6e6),(1,'2026-09-10',34,7.0e6),(1,'2026-09-17',37,7.5e6),(1,'2026-09-24',40,7.9e6),(1,'2026-10-01',42,8.2e6),
(2,'2026-09-03',37,2.1e6),(2,'2026-09-10',40,2.3e6),(2,'2026-09-17',43,2.5e6),(2,'2026-09-24',46,2.7e6),(2,'2026-10-01',49,2.9e6),
(3,'2026-09-03',80,13.3e6),(3,'2026-09-10',82,13.7e6),(3,'2026-09-17',84,14.0e6),(3,'2026-09-24',86,14.3e6),(3,'2026-10-01',88,14.6e6),
(4,'2026-09-03',60,6.3e6),(4,'2026-09-10',62,6.5e6),(4,'2026-09-17',64,6.7e6),(4,'2026-09-24',66,6.9e6),(4,'2026-10-01',68,7.1e6),
(5,'2026-09-03',55,14e6),(5,'2026-09-10',55,14.8e6),(5,'2026-09-17',55,15.4e6),(5,'2026-09-24',55,16e6),(5,'2026-10-01',55,16.5e6),
(6,'2026-09-03',28,1.1e6),(6,'2026-09-10',31,1.3e6),(6,'2026-09-17',35,1.5e6),(6,'2026-09-24',38,1.6e6),(6,'2026-10-01',40,1.7e6),
(7,'2026-09-03',90,7.0e6),(7,'2026-09-10',94,7.1e6),(7,'2026-09-17',97,7.2e6),(7,'2026-09-24',99,7.3e6),(7,'2026-10-01',100,7.3e6),
(8,'2026-09-24',6,NULL),(8,'2026-10-01',12,NULL)
ON DUPLICATE KEY UPDATE progress=VALUES(progress), used_budget=VALUES(used_budget);

INSERT INTO risk_logs(project_id,severity,title) VALUES
(1,'H','Contractor manpower shortage'),(1,'H','Material delivery delays'),(1,'M','Permit renewal pending'),(2,'L','Minor weather exposure'),
(3,'H','Structural revision requested'),(3,'M','Supplier price change'),
(5,'H','Right-of-way dispute'),(5,'H','Equipment breakdown'),(5,'H','Contractor work stoppage'),(5,'M','Flooding of site');

INSERT INTO milestones(project_id,title,status)
SELECT s.p,CONCAT(s.st,' milestone ',q.n),s.st FROM (
 SELECT 1 p,'completed' st,4 c UNION ALL SELECT 1,'delayed',3 UNION ALL SELECT 1,'pending',3
 UNION ALL SELECT 2,'completed',4 UNION ALL SELECT 2,'pending',4
 UNION ALL SELECT 3,'completed',9 UNION ALL SELECT 3,'delayed',2 UNION ALL SELECT 3,'overdue',1
 UNION ALL SELECT 4,'completed',6 UNION ALL SELECT 4,'pending',3
 UNION ALL SELECT 5,'completed',4 UNION ALL SELECT 5,'delayed',4 UNION ALL SELECT 5,'pending',2
 UNION ALL SELECT 6,'completed',2 UNION ALL SELECT 6,'pending',4
 UNION ALL SELECT 7,'completed',7 UNION ALL SELECT 8,'pending',5) s
JOIN (SELECT 1 n UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) q ON q.n<=s.c;
