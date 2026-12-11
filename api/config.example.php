<?php
// Copy this file to config.php and fill in your own values. config.php is ignored by git on purpose.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }
date_default_timezone_set('Asia/Manila');

const DSN = 'mysql:host=localhost;dbname=projecttrack_ph;charset=utf8mb4';
const DB_USER = 'root';
const DB_PASS = '';

// Admin login. Make a hash with:  php -r "echo password_hash('your-password', PASSWORD_DEFAULT);"
const ADMIN_USER = 'admin';
const ADMIN_PASS_HASH = 'PASTE_YOUR_PASSWORD_HASH_HERE';

// true = visitors can see projects without logging in.
const PUBLIC_READ = true;
