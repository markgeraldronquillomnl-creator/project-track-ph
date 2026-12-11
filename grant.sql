-- Least-privilege account for the app (run once as root). Matches the user created in database/schema.sql.
-- The app only reads and writes rows; it never needs CREATE/ALTER/DROP/GRANT. Run migrations as root.
CREATE USER IF NOT EXISTS 'ptrack_user'@'localhost' IDENTIFIED BY 'ptrack_secure_pass';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'ptrack_user'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON projecttrack_ph.* TO 'ptrack_user'@'localhost';
-- clear_db.php (CLI only) needs TRUNCATE: run it with a root connection, not this account.
FLUSH PRIVILEGES;
