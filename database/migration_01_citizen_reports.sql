CREATE TABLE IF NOT EXISTS report_limits (
  ip_address VARCHAR(45) NOT NULL,
  last_request_time INT UNSIGNED NOT NULL,
  request_count INT NOT NULL DEFAULT 1,
  PRIMARY KEY (ip_address)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS citizen_reports (
  id INT AUTO_INCREMENT PRIMARY KEY,
  project_id INT NOT NULL,
  category ENUM('delay','quality','budget','safety','other') NOT NULL,
  message TEXT NOT NULL,
  contact VARCHAR(120) NULL,
  photo_path VARCHAR(255) NULL,
  status ENUM('new','under_review','verified','rejected','resolved') NOT NULL DEFAULT 'new',
  admin_note TEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
