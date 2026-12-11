<?php
// Dev-server router (Apache uses the .htaccess files instead):
//   C:\xampp\php\php.exe -d upload_max_filesize=8M -d post_max_size=32M -S localhost:8000 router.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rawurldecode($path);
if (preg_match('#(^/api/(config|engine|test_db)\.php$)|(^/database/)|(^/clear_db\.php$)|(^/router\.php$)|(\.sql$)|(\.md$)|(^/\.)|(^/backend/)#i', $path)) { http_response_code(404); echo 'Not found'; return true; }
if (preg_match('#^/uploads/#', $path) && !preg_match('#\.(jpe?g|png)$#i', $path)) { http_response_code(404); echo 'Not found'; return true; }
return false;   // let the built-in server serve the file / run the script

