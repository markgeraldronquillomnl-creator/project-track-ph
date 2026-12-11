<?php
/*  Project Track PH – REST API.
    Public (read):   ?action=results | projects | project_detail&id=N | portfolio | dashboard
    Public (write):  POST ?action=report_submit   (honeypot + rate limit + MIME-checked photos)
    Auth:            POST login | logout | GET me
    Admin (session + CSRF header): run, config, history, alerts, alert_status, anomalies, anomaly_status, runs,
                     rec_list/rec_save/rec_delete (&t=projects|milestones|risk_logs|project_updates),
                     photo_add, photo_delete, reports, report_update
    Every write recomputes analytics for the affected project, so public data is always fresh. */
ini_set('display_errors', '0');          // warnings must never corrupt the JSON body
require __DIR__ . '/config.php';
require __DIR__ . '/engine.php';
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

function out($d, int $c = 200) { http_response_code($c); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR); exit; }

try {
  $db = new PDO(DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) {
  error_log($e->getMessage());
  out(['error' => 'Database connection failed. Check XAMPP MySQL and api/config.php.'], 500);
}

// ===== helpers =====
function base_url(): string {
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $dir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))), '/');
  return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}
/** "uploads/a.jpg,uploads/b.png" -> full working URLs. Only files under uploads/ are ever exposed. */
function img_urls($csv): array {
  if ($csv === null || $csv === '') return [];
  $o = [];
  foreach (explode(',', (string)$csv) as $p) {
    $p = ltrim(trim($p), '/');
    if ($p !== '' && preg_match('#^uploads/[A-Za-z0-9_.-]+\.(jpg|jpeg|png)$#i', $p)) $o[] = base_url() . '/' . $p;
  }
  return $o;
}
function fl($v) { return $v === null ? null : (float)$v; }

/** Validate + store uploaded images from $_FILES[$field] (single or multiple). JPG/PNG only, max 3 MB each, random names. */
function save_uploads(string $field, int $max = 5): array {
  if (empty($_FILES[$field])) return [];
  $f = $_FILES[$field]; $files = [];
  if (is_array($f['name'])) { foreach ($f['name'] as $i => $nm) $files[] = ['name' => $nm, 'tmp' => $f['tmp_name'][$i], 'err' => $f['error'][$i], 'size' => $f['size'][$i]]; }
  else $files[] = ['name' => $f['name'], 'tmp' => $f['tmp_name'], 'err' => $f['error'], 'size' => $f['size']];
  $files = array_values(array_filter($files, fn($x) => $x['err'] !== UPLOAD_ERR_NO_FILE && $x['name'] !== ''));
  if (count($files) > $max) out(['error' => "You can upload at most $max photos at a time."], 422);
  $fi = new finfo(FILEINFO_MIME_TYPE); $ok = [];
  foreach ($files as $x) {
    if ($x['err'] === UPLOAD_ERR_INI_SIZE || $x['err'] === UPLOAD_ERR_FORM_SIZE) out(['error' => 'Photo is too large (max 3 MB).'], 422);
    if ($x['err'] !== UPLOAD_ERR_OK) out(['error' => 'Photo upload failed. Please try again.'], 400);
    if ($x['size'] > 3145728) out(['error' => 'Photo must be 3 MB or smaller.'], 422);
    if (!is_uploaded_file($x['tmp'])) out(['error' => 'Invalid upload.'], 400);
    $mime = $fi->file($x['tmp']);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true) || @getimagesize($x['tmp']) === false) out(['error' => 'Only JPG or PNG photos are allowed.'], 422);
    $ok[] = ['tmp' => $x['tmp'], 'ext' => $mime === 'image/jpeg' ? '.jpg' : '.png'];
  }
  $dir = dirname(__DIR__) . '/uploads';
  if (!is_dir($dir)) @mkdir($dir, 0775, true);
  if (!is_dir($dir) || !is_writable($dir)) out(['error' => 'The uploads folder is missing or not writable. Check folder permissions.'], 500);
  $saved = [];
  foreach ($ok as $x) {
    $rel = 'uploads/' . bin2hex(random_bytes(12)) . $x['ext'];
    if (!@move_uploaded_file($x['tmp'], dirname(__DIR__) . '/' . $rel) && !@copy($x['tmp'], dirname(__DIR__) . '/' . $rel)) {
      foreach ($saved as $s) @unlink(dirname(__DIR__) . '/' . $s);
      out(['error' => 'The server could not write the photo to the uploads folder. Check folder permissions (on Windows: allow php.exe through Controlled Folder Access, or run the site from outside Documents/OneDrive).'], 500);
    }
    $saved[] = $rel;
  }
  return $saved;
}

advance_planned($db);
auto_delay_milestones($db);

$a = $_GET['action'] ?? '';
$is_multipart = isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'multipart/form-data') !== false;
$in = $is_multipart ? $_POST : (json_decode(file_get_contents('php://input'), true) ?: []);

// ===== Authentication =====
if ($a === 'login') {
  // accept either {user,pass} (JSON) or {username,password} (FormData from admin panel)
  $tryUser = (string)($in['user'] ?? $in['username'] ?? '');
  $tryPass = (string)($in['pass'] ?? $in['password'] ?? '');
  if (hash_equals(ADMIN_USER, $tryUser) && password_verify($tryPass, ADMIN_PASS_HASH)) {
    session_regenerate_id(true);
    $_SESSION['u'] = ADMIN_USER; $_SESSION['csrf'] = bin2hex(random_bytes(16));
    out(['user' => ADMIN_USER, 'csrf' => $_SESSION['csrf']]);
  }
  sleep(1); out(['error' => 'Incorrect username or password.'], 401);
}
if ($a === 'logout') { session_destroy(); out(['ok' => 1]); }
$auth = isset($_SESSION['u']);
// session_check: used by admin panel on load to test whether session is still alive
if ($a === 'me' || $a === 'session_check') {
  $auth ? out(['user' => $_SESSION['u'], 'csrf' => $_SESSION['csrf']]) : out(['error' => 'Not signed in.'], 401);
}

const PUBLIC_ACTIONS = ['projects', 'dashboard', 'results', 'project_detail', 'portfolio'];
if (!$auth && !(PUBLIC_READ && in_array($a, PUBLIC_ACTIONS, true)) && $a !== 'report_submit') out(['error' => 'Sign in required.'], 401);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a !== 'report_submit' && !hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CSRF'] ?? '')) out(['error' => 'Invalid request token.'], 403);
if ($_SERVER['REQUEST_METHOD'] === 'GET') session_write_close();   // do not serialise parallel read requests

// ===== Record entry (CRUD) – allowed tables/columns. Types: s=required text, o=short optional text (80), t=long optional text (1000),
//       d=date, dt=datetime, p=project id, m=money, x=percent, array=enum =====
const REC = [
  'projects' => ['name' => 's', 'agency' => 'o', 'province' => 'o', 'municipality' => 'o', 'location' => 't', 'latitude' => 'lat', 'longitude' => 'lng', 'status' => ['planned', 'ongoing', 'completed'], 'start_date' => 'd', 'end_date' => 'd', 'budget' => 'm', 'description' => 't'],
  'milestones' => ['project_id' => 'p', 'title' => 's', 'status' => ['pending', 'completed', 'delayed', 'overdue'], 'expected_date' => 'dt', 'description' => 't'],
  'risk_logs' => ['project_id' => 'p', 'title' => 's', 'severity' => ['low', 'medium', 'high', 'critical', 'completed', 'L', 'M', 'H'], 'reported_date' => 'dt', 'description' => 't'],
  'project_updates' => ['project_id' => 'p', 'report_date' => 'd', 'description' => 't'],
];
function clean(array $spec, array $in): array {
  $o = [];
  foreach ($spec as $k => $t) {
    $v = $in[$k] ?? null; if (is_string($v)) $v = trim($v);
    $n = str_replace('_', ' ', $k);
    if (is_array($t)) { if (!in_array($v, $t, true)) out(['error' => "Invalid $n."], 422); }
    elseif ($t === 's') { if ($v === '' || $v === null || mb_strlen($v) > 200) out(['error' => "$n is required (max 200 characters)."], 422); }
    elseif ($t === 'o') { $v = ($v === '' || $v === null) ? null : $v; if ($v !== null && mb_strlen($v) > 80) out(['error' => "$n is too long (max 80)."], 422); }
    elseif ($t === 't') { $v = ($v === '' || $v === null) ? null : $v; if ($v !== null && mb_strlen($v) > 1000) out(['error' => "$n is too long (max 1000 characters)."], 422); }
    elseif ($t === 'd') { if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) out(['error' => "$n must be a valid date."], 422); }
    elseif ($t === 'dt') {
      if ($v === '' || $v === null) $v = null;
      elseif (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/', (string)$v)) out(['error' => "$n must be a valid date or datetime."], 422);
      else $v = str_replace('T', ' ', $v);
    }
    elseif ($t === 'p') { if (!ctype_digit((string)$v) || (int)$v < 1) out(['error' => 'Please select a project.'], 422); $v = (int)$v; }
    elseif ($t === 'm') { if ($v === '' || $v === null) $v = null; elseif (!is_numeric($v) || $v < 0 || $v > 1e13) out(['error' => "$n must be a positive number."], 422); }
    elseif ($t === 'lat' || $t === 'lng') { $lim = $t === 'lat' ? 90 : 180; if ($v === '' || $v === null) $v = null; elseif (!is_numeric($v) || abs((float)$v) > $lim) out(['error' => "$n must be a number between -$lim and $lim."], 422); }
    elseif ($t === 'x') { if (!is_numeric($v) || $v < 0 || $v > 100) out(['error' => 'Progress must be between 0 and 100.'], 422); }
    $o[$k] = $v;
  }
  return $o;
}

// ===== public payload builders =====
function card_rows(PDO $db, ?int $id = null): array {
  $sql = "SELECT p.id project_id,p.name,p.agency,p.province,p.municipality,p.location,p.latitude,p.longitude,p.description,p.budget,p.start_date,p.end_date,p.status lifecycle,
      r.risk_score health_score,r.risk_level,r.predicted_delay_days,r.progress,r.expected_progress,r.progress_variance,r.anomaly_count,r.performance_status,r.confidence,r.generated_at,
      (SELECT COUNT(*) FROM milestones WHERE project_id=p.id) ms_total,
      (SELECT COUNT(*) FROM milestones WHERE project_id=p.id AND status='completed') ms_done,
      (SELECT COUNT(*) FROM milestones WHERE project_id=p.id AND status IN ('delayed','overdue')) ms_late,
      (SELECT MAX(report_date) FROM project_updates WHERE project_id=p.id) last_update,
      (SELECT COUNT(*) FROM project_updates WHERE project_id=p.id) update_count,
      (SELECT url FROM project_photos WHERE project_id=p.id ORDER BY id DESC LIMIT 1) cover,
      (SELECT COUNT(*) FROM project_photos WHERE project_id=p.id) photo_count,
      (SELECT COUNT(*) FROM citizen_reports WHERE project_id=p.id) rep_total,
      (SELECT COUNT(*) FROM citizen_reports WHERE project_id=p.id AND status='verified') rep_verified
    FROM projects p LEFT JOIN analytics_results r ON r.id=(SELECT MAX(id) FROM analytics_results WHERE project_id=p.id)"
    . ($id ? ' WHERE p.id=?' : '') . ' ORDER BY p.id DESC';
  $q = $db->prepare($sql); $q->execute($id ? [$id] : []); $rows = $q->fetchAll();
  $spark = [];
  $allPhotos = [];
  $upList = [];
  foreach ($db->query('SELECT project_id,url FROM project_photos ORDER BY id ASC') as $r) {
    foreach (img_urls($r['url']) as $u) $allPhotos[$r['project_id']][] = $u;
  }
  foreach ($db->query('SELECT project_id,report_date,progress,description,proof_image_url FROM project_updates ORDER BY project_id,report_date ASC,id ASC') as $r) {
    $pid = (int)$r['project_id'];
    $spark[$pid][] = (float)$r['progress'];
    $upList[$pid][] = [
      'report_date' => $r['report_date'],
      'progress' => (float)$r['progress'],
      'description' => $r['description'] ?? null,
    ];
    foreach (img_urls($r['proof_image_url'] ?? null) as $u) $allPhotos[$pid][] = $u;
  }
  foreach ($db->query('SELECT project_id,proof_image_url FROM milestones WHERE proof_image_url IS NOT NULL ORDER BY id ASC') as $r) {
    foreach (img_urls($r['proof_image_url']) as $u) $allPhotos[$r['project_id']][] = $u;
  }
  $o = [];
  foreach ($rows as $r) {
    $pid = (int)$r['project_id'];
    $pPhotos = array_values(array_unique($allPhotos[$pid] ?? []));
    $coverUrl = $pPhotos ? end($pPhotos) : (img_urls($r['cover'])[0] ?? null);
    $planned = $r['lifecycle'] === 'planned'; $has = $r['health_score'] !== null && !$planned;
    $budgetVal = fl($r['budget']);
    $o[] = [
      'project_id' => $pid, 'name' => $r['name'], 'agency' => $r['agency'], 'province' => $r['province'], 'municipality' => $r['municipality'],
      'location' => $r['location'], 'latitude' => fl($r['latitude']), 'longitude' => fl($r['longitude']),
      'description' => $r['description'], 'budget' => $budgetVal, 'start_date' => $r['start_date'], 'end_date' => $r['end_date'], 'lifecycle' => $r['lifecycle'],
      'has_data' => $has, 'health_score' => $has ? (int)$r['health_score'] : null, 'risk_score' => $has ? (int)$r['health_score'] : null,
      'risk_level' => $has ? $r['risk_level'] : null, 'performance_status' => $planned ? 'PLANNED' : ($has ? $r['performance_status'] : null),
      'progress' => $has ? fl($r['progress']) : null, 'expected_progress' => $has ? fl($r['expected_progress']) : null, 'progress_variance' => $has ? fl($r['progress_variance']) : null,
      'predicted_delay_days' => $has && $r['predicted_delay_days'] !== null ? (int)$r['predicted_delay_days'] : null, 'confidence' => $has ? $r['confidence'] : null,
      'anomaly_count' => $has ? (int)$r['anomaly_count'] : 0, 'generated_at' => $r['generated_at'], 'last_update' => $r['last_update'], 'update_count' => (int)$r['update_count'], 'ms_total' => (int)$r['ms_total'], 'ms_done' => (int)$r['ms_done'], 'ms_late' => (int)$r['ms_late'],
      'cover' => $coverUrl, 'photo_count' => count($pPhotos), 'rep_total' => (int)$r['rep_total'], 'rep_verified' => (int)$r['rep_verified'],
      'spark' => array_slice($spark[$pid] ?? [], -8),
      'recent_updates' => array_reverse(array_slice($upList[$pid] ?? [], -3)),
    ];
  }
  return $o;
}

function portfolio(PDO $db): array {
  $cards = card_rows($db); $c = cfg($db);
  $scored = array_values(array_filter($cards, fn($x) => $x['lifecycle'] !== 'planned' && $x['has_data']));
  $life = ['planned' => 0, 'ongoing' => 0, 'completed' => 0]; foreach ($cards as $x) $life[$x['lifecycle']]++;
  $ontrack = count(array_filter($scored, fn($x) => in_array($x['performance_status'], ['COMPLETED', 'ON-TRACK'], true)));
  $dist = ['LOW' => 0, 'MEDIUM' => 0, 'HIGH' => 0, 'CRITICAL' => 0]; foreach ($scored as $x) if (isset($dist[$x['risk_level']])) $dist[$x['risk_level']]++;
  $delays = array_values(array_filter(array_column($scored, 'predicted_delay_days'), fn($d) => $d !== null));
  $group = function (string $key) use ($scored, $cards) {
    $g = [];
    foreach ($cards as $x) { $k = $x[$key] ?: '—'; $g[$k] ??= ['name' => $k, 'count' => 0, 'budget' => 0.0, 'health' => [], 'at_risk' => 0]; $g[$k]['count']++; $g[$k]['budget'] += $x['budget'] ?? 0;
      if ($x['lifecycle'] !== 'planned' && $x['has_data']) { $g[$k]['health'][] = $x['health_score']; if (in_array($x['risk_level'], ['HIGH', 'CRITICAL'], true)) $g[$k]['at_risk']++; } }
    $o = []; foreach ($g as $r) { $o[] = ['name' => $r['name'], 'count' => $r['count'], 'budget' => $r['budget'], 'avg_health' => $r['health'] ? round(array_sum($r['health']) / count($r['health']), 1) : null, 'at_risk' => $r['at_risk']]; }
    usort($o, fn($x, $y) => $y['count'] <=> $x['count']); return $o;
  };
  usort($scored, fn($x, $y) => $x['health_score'] <=> $y['health_score']);
  $ups = array_filter(array_column($cards, 'generated_at'));
  return [
    'total_projects' => count($cards), 'lifecycle' => $life, 'total_budget' => array_sum(array_map(fn($x) => $x['budget'] ?? 0, $cards)),
    'budget_missing' => count(array_filter($cards, fn($x) => $x['budget'] === null)),
    'scored' => count($scored), 'on_track' => $ontrack, 'on_track_pct' => $scored ? round($ontrack / count($scored) * 100, 1) : null,
    'avg_health' => $scored ? round(array_sum(array_column($scored, 'health_score')) / count($scored), 1) : null,
    'avg_progress' => $scored ? round(array_sum(array_column($scored, 'progress')) / count($scored), 1) : null,
    'avg_delay' => $delays ? round(array_sum($delays) / count($delays), 1) : null, 'delayed_count' => count(array_filter($delays, fn($d) => $d > 0)),
    'levels' => $dist, 'top_risk' => array_slice(array_values(array_filter($scored, fn($x) => in_array($x['risk_level'], ['MEDIUM', 'HIGH', 'CRITICAL'], true))), 0, 5),
    'by_agency' => $group('agency'), 'by_province' => $group('province'),
    'as_of' => $c['as_of_date'] !== '' ? $c['as_of_date'] : date('Y-m-d'), 'as_of_fixed' => $c['as_of_date'] !== '', 'last_computed' => $ups ? max($ups) : null,
    'model' => ['weights' => ['progress' => $c['w_progress'], 'timeline' => $c['w_timeline'], 'milestone' => $c['w_milestone'], 'risk' => $c['w_risk']],
                'thresholds' => ['medium' => $c['t_medium'], 'high' => $c['t_high'], 'critical' => $c['t_critical']]],
  ];
}

function project_detail(PDO $db, int $id): array {
  $cards = card_rows($db, $id); if (!$cards) out(['error' => 'Project not found'], 404);
  $card = $cards[0];
  $q = $db->prepare('SELECT * FROM analytics_results WHERE project_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$id]); $r = $q->fetch();
  $analytics = null;
  if ($r && $card['lifecycle'] !== 'planned') {
    $analytics = $card + [
      'factors' => json_decode($r['factors'] ?? '{}', true) ?: new stdClass, 'factor_details' => json_decode($r['factor_details'] ?? '[]', true) ?: [],
      'insights' => ['en' => json_decode($r['insights'] ?? '[]', true) ?: [], 'fil' => json_decode($r['insights_fil'] ?? '[]', true) ?: json_decode($r['insights'] ?? '[]', true)],
    ];
  }
  $q = $db->prepare('SELECT predicted_delay_days,status,r2,points,confidence,projected_finish,generated_at FROM predictions WHERE project_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$id]); $pr = $q->fetch();
  $pred = null;
  if ($pr && $card['lifecycle'] !== 'planned') {
    $txt = pred_text($pr['status'], $pr['predicted_delay_days'] === null ? null : (int)$pr['predicted_delay_days']);
    $pred = ['delay' => $pr['predicted_delay_days'] === null ? null : (int)$pr['predicted_delay_days'], 'code' => $pr['status'], 'text' => $txt, 'r2' => fl($pr['r2']), 'points' => (int)$pr['points'], 'confidence' => $pr['confidence'], 'projected_finish' => $pr['projected_finish']];
  }
  $q = $db->prepare('SELECT id,report_date,progress,description,proof_image_url FROM project_updates WHERE project_id=? ORDER BY report_date ASC,id ASC'); $q->execute([$id]);
  $updates = [];
  foreach ($q->fetchAll() as $u) {
    $updates[] = [
      'id' => (int)$u['id'],
      'report_date' => $u['report_date'],
      'progress' => (float)$u['progress'],
      'description' => $u['description'] ?? null,
      'proofs' => img_urls($u['proof_image_url']),
    ];
  }
  $q = $db->prepare('SELECT report_date date,health_score health,progress,expected_progress expected FROM project_risk_history WHERE project_id=? ORDER BY report_date'); $q->execute([$id]);
  $hist = array_map(fn($h) => ['date' => $h['date'], 'health' => (int)$h['health'], 'progress' => (float)$h['progress'], 'expected' => fl($h['expected'])], $q->fetchAll());
  $q = $db->prepare('SELECT anomaly_type,description,description_fil,severity,detected_at,status FROM anomalies WHERE project_id=? ORDER BY detected_at DESC'); $q->execute([$id]); $anomalies = $q->fetchAll();
  $q = $db->prepare('SELECT title,status,expected_date,actual_date,description,proof_image_url FROM milestones WHERE project_id=? ORDER BY COALESCE(expected_date,\'9999-12-31\'),id'); $q->execute([$id]);
  $ms = array_map(fn($m) => ['title' => $m['title'], 'status' => $m['status'], 'expected_date' => $m['expected_date'], 'actual_date' => $m['actual_date'], 'description' => $m['description'], 'proofs' => img_urls($m['proof_image_url'])], $q->fetchAll());
  $q = $db->prepare('SELECT title,severity,reported_date,description,proof_image_url FROM risk_logs WHERE project_id=? ORDER BY reported_date DESC,id DESC'); $q->execute([$id]);
  $risks = array_map(fn($m) => ['title' => $m['title'], 'severity' => $m['severity'], 'reported_date' => $m['reported_date'], 'description' => $m['description'], 'proofs' => img_urls($m['proof_image_url'])], $q->fetchAll());
  $q = $db->prepare('SELECT url,caption,kind,created_at FROM project_photos WHERE project_id=? ORDER BY created_at,id'); $q->execute([$id]);
  $photos = array_map(fn($p) => ['url' => img_urls($p['url'])[0] ?? null, 'caption' => $p['caption'], 'kind' => $p['kind'], 'date' => $p['created_at']], $q->fetchAll());
  foreach ($updates as $u) foreach ($u['proofs'] as $url) $photos[] = ['url' => $url, 'caption' => 'Update (' . $u['report_date'] . ')', 'kind' => 'progress', 'date' => $u['report_date']];
  foreach ($ms as $m) foreach ($m['proofs'] as $url) $photos[] = ['url' => $url, 'caption' => $m['title'], 'kind' => $m['status'] === 'completed' ? 'completed' : 'progress', 'date' => $m['expected_date']];
  $photos = array_values(array_filter($photos, fn($p) => $p['url']));
  $q = $db->prepare("SELECT id,category,message,photo_path,created_at FROM citizen_reports WHERE project_id=? AND status='verified' ORDER BY id DESC"); $q->execute([$id]);
  $reports = array_map(fn($r) => ['id' => (int)$r['id'], 'category' => $r['category'], 'message' => $r['message'], 'photos' => img_urls($r['photo_path']), 'created_at' => $r['created_at']], $q->fetchAll());
  return ['project' => $card, 'analytics' => $analytics, 'prediction' => $pred, 'updates' => $updates, 'risk_history' => $hist, 'milestones' => $ms, 'risks' => $risks,
          'anomalies' => $card['lifecycle'] === 'planned' ? [] : $anomalies, 'photos' => $photos, 'citizen_reports' => $reports];
}

function proof_merge(PDO $db, string $tbl, int $id, array $new): ?string {
  $old = null;
  if ($id) { $q = $db->prepare("SELECT proof_image_url FROM $tbl WHERE id=?"); $q->execute([$id]); $old = $q->fetchColumn() ?: null; }
  $all = array_filter(array_merge($old ? explode(',', $old) : [], $new));
  return $all ? implode(',', $all) : null;
}
function add_project_photos(PDO $db, int $pid, array $in, array $files): void {
  $kind = in_array($in['photo_kind'] ?? '', ['planned', 'progress', 'completed'], true) ? $in['photo_kind'] : 'progress';
  $cap = trim((string)($in['photo_caption'] ?? '')); if (mb_strlen($cap) > 200) out(['error' => 'Photo caption is too long (max 200).'], 422);
  $s = $db->prepare('INSERT INTO project_photos(project_id,url,caption,kind) VALUES(?,?,?,?)');
  foreach ($files as $u) $s->execute([$pid, $u, $cap === '' ? null : $cap, $kind]);
}
function setStatus(PDO $db, string $tbl, array $allowed, array $in) {
  if (!in_array($in['status'] ?? '', $allowed, true)) out(['error' => 'Invalid status.'], 422);
  $db->prepare("UPDATE $tbl SET status=? WHERE id=?")->execute([$in['status'], (int)($in['id'] ?? 0)]);
  out(['ok' => 1]);
}

try {
  switch ($a) {
    // ===== public =====
    case 'results': case 'projects': out(card_rows($db));
    case 'project_detail': out(project_detail($db, (int)($_GET['id'] ?? 0)));
    case 'portfolio': out(portfolio($db));
    case 'dashboard':
      $P = portfolio($db); $cards = card_rows($db);
      $sc = array_values(array_filter($cards, fn($x) => $x['lifecycle'] !== 'planned' && $x['has_data']));
      out(['kpis' => [
          'analyzed' => count($sc), 'planned' => $P['lifecycle']['planned'],
          'at_risk' => count(array_filter($sc, fn($x) => in_array($x['risk_level'], ['HIGH', 'CRITICAL'], true) || in_array($x['performance_status'], ['DELAYED', 'AT-RISK'], true))),
          'delayed' => count(array_filter($sc, fn($x) => in_array($x['performance_status'], ['DELAYED', 'AT-RISK'], true))),
          'avg_health' => $P['avg_health'], 'avg_progress' => $P['avg_progress'], 'predicted_delays' => $P['delayed_count'],
          'anomalies' => (int)$db->query("SELECT COUNT(*) FROM anomalies WHERE status IN ('open','acknowledged')")->fetchColumn()],
        'levels' => $P['levels'], 'top' => $P['top_risk'], 'portfolio' => $P,
        'last_run' => $db->query('SELECT * FROM analytics_runs ORDER BY id DESC LIMIT 1')->fetch() ?: null]);

    case 'report_submit':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required'], 405);
      if (!empty($_POST['website'])) out(['ok' => 1]);                    // honeypot: silently accept bots
      $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; $now = time();
      $db->prepare('INSERT INTO report_limits(ip_address,last_request_time) VALUES(?,?) ON DUPLICATE KEY UPDATE request_count=IF(last_request_time<?-3600,1,request_count+1),last_request_time=?')->execute([$ip, $now, $now, $now]);
      $r = $db->prepare('SELECT request_count FROM report_limits WHERE ip_address=?'); $r->execute([$ip]);
      if ($r->fetchColumn() > 5) out(['error' => 'Too many reports. Please try again in an hour.'], 429);
      $pid = (int)($_POST['project_id'] ?? 0); $cat = $_POST['category'] ?? ''; $msg = trim($_POST['message'] ?? ''); $con = trim($_POST['contact'] ?? '');
      if (!in_array($cat, ['delay', 'quality', 'budget', 'safety', 'other'], true)) out(['error' => 'Invalid category'], 422);
      if ($msg === '' || mb_strlen($msg) > 1000) out(['error' => 'Message must be 1-1000 characters'], 422);
      if (mb_strlen($con) > 120) out(['error' => 'Contact too long'], 422);
      $chk = $db->prepare('SELECT id FROM projects WHERE id=?'); $chk->execute([$pid]);
      if (!$chk->fetchColumn()) out(['error' => 'Project not found'], 404);
      $photos = save_uploads('photo', 3);
      $db->prepare('INSERT INTO citizen_reports(project_id,category,message,contact,photo_path) VALUES(?,?,?,?,?)')->execute([$pid, $cat, $msg, $con ?: null, $photos ? implode(',', $photos) : null]);
      out(['ok' => 1]);

    // ===== admin: citizen reports =====
    case 'reports':
      $pid = (int)($_GET['project_id'] ?? 0); $st = $_GET['status'] ?? '';
      $sql = 'SELECT c.*,p.name project FROM citizen_reports c JOIN projects p ON p.id=c.project_id WHERE 1=1'; $p = [];
      if ($pid) { $sql .= ' AND c.project_id=?'; $p[] = $pid; } if ($st) { $sql .= ' AND c.status=?'; $p[] = $st; }
      $q = $db->prepare($sql . ' ORDER BY c.id DESC LIMIT 500'); $q->execute($p);
      out(array_map(function ($r) { $r['photos'] = img_urls($r['photo_path']); return $r; }, $q->fetchAll()));
    case 'report_update':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required'], 405);
      if (!in_array($in['status'] ?? '', ['new', 'under_review', 'verified', 'rejected', 'resolved'], true)) out(['error' => 'Invalid status'], 422);
      $rid = (int)($in['id'] ?? 0);
      $q = $db->prepare('SELECT project_id FROM citizen_reports WHERE id=?'); $q->execute([$rid]); $pid = $q->fetchColumn();
      if (!$pid) out(['error' => 'Report not found'], 404);
      $db->prepare('UPDATE citizen_reports SET status=?,admin_note=? WHERE id=?')->execute([$in['status'], ($in['admin_note'] ?? null) ?: null, $rid]);
      recompute_project($db, (int)$pid, 'auto:citizen-report');
      out(['ok' => 1]);

    // ===== admin: analytics =====
    case 'history':
      $s = $db->prepare('SELECT risk_score health_score,progress,generated_at FROM analytics_results WHERE project_id=? ORDER BY id DESC LIMIT 30');
      $s->execute([(int)($_GET['project_id'] ?? 0)]); out(array_reverse($s->fetchAll()));
    case 'anomalies':
      out($db->query("SELECT a.*,p.name FROM anomalies a JOIN projects p ON p.id=a.project_id ORDER BY a.status='cleared',FIELD(a.severity,'HIGH','MEDIUM','LOW'),a.detected_at DESC")->fetchAll());
    case 'anomaly_status': setStatus($db, 'anomalies', ['open', 'acknowledged', 'resolved'], $in);
    case 'alerts':
      out($db->query("SELECT a.*,p.name FROM analytics_alerts a JOIN projects p ON p.id=a.project_id ORDER BY a.status='cleared',FIELD(a.severity,'CRITICAL','HIGH','MEDIUM','LOW'),a.created_at DESC")->fetchAll());
    case 'alert_status': setStatus($db, 'analytics_alerts', ['new', 'read', 'dismissed'], $in);
    case 'runs': out($db->query('SELECT * FROM analytics_runs ORDER BY id DESC LIMIT 30')->fetchAll());
    case 'run':
      advance_planned($db);
      auto_delay_milestones($db);
      out(run_analytics($db, $_SESSION['u'] ?? 'admin'));
    case 'config':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(cfg($db));
      $n = [];
      foreach (DEF as $k => $d) {
        $v = $in[$k] ?? $d;
        if ($k === 'as_of_date') {
          $v = trim((string)$v);
          if ($v !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/', $v) || !strtotime($v)))
            out(['error' => 'As-of date must be a valid date/time (YYYY-MM-DD or YYYY-MM-DD HH:MM) or empty.'], 422);
          $v = str_replace('T', ' ', $v);
        } elseif (!is_numeric($v) || $v < 0 || $v > 100) out(['error' => "Invalid value for $k (0-100)."], 422);
        $n[$k] = $v;
      }
      if (abs($n['w_progress'] + $n['w_timeline'] + $n['w_milestone'] + $n['w_risk'] - 100) > 0.01) out(['error' => 'Risk weights must total 100.'], 422);
      if (!($n['t_medium'] < $n['t_high'] && $n['t_high'] < $n['t_critical'])) out(['error' => 'Thresholds must increase: Medium < High < Critical.'], 422);
      $s = $db->prepare('INSERT INTO analytics_config(k,v) VALUES(?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)');
      foreach ($n as $k => $v) $s->execute([$k, (string)$v]);
      advance_planned($db);
      auto_delay_milestones($db);
      $rc = run_analytics($db, 'settings')['analyzed'];
      $late = (int)$db->query("SELECT COUNT(*) FROM milestones WHERE status IN ('delayed','overdue')")->fetchColumn();
      $lateP = (int)$db->query("SELECT COUNT(DISTINCT project_id) FROM milestones WHERE status IN ('delayed','overdue')")->fetchColumn();
      out(['ok' => 1, 'recomputed' => $rc, 'as_of_date' => $n['as_of_date'], 'late_milestones' => $late, 'late_projects' => $lateP]);

    // ===== admin: project photos =====
    case 'photo_add':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required'], 405);
      $pid = (int)($in['project_id'] ?? 0); $chk = $db->prepare('SELECT id FROM projects WHERE id=?'); $chk->execute([$pid]);
      if (!$chk->fetchColumn()) out(['error' => 'Project not found'], 404);
      $files = save_uploads('photos', 8); if (!$files) out(['error' => 'Choose at least one photo.'], 422);
      add_project_photos($db, $pid, $in, $files); out(['ok' => 1, 'added' => count($files)]);
    case 'photo_delete':
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required'], 405);
      $q = $db->prepare('SELECT url FROM project_photos WHERE id=?'); $q->execute([(int)($in['id'] ?? 0)]); $u = $q->fetchColumn();
      if ($u) { $db->prepare('DELETE FROM project_photos WHERE id=?')->execute([(int)$in['id']]); if (preg_match('#^uploads/[A-Za-z0-9_.-]+$#', $u)) @unlink(dirname(__DIR__) . '/' . $u); }
      out(['ok' => 1]);

    // ===== admin: CRUD =====
    case 'rec_list': case 'rec_save': case 'rec_delete':
      $t = $_GET['t'] ?? '';
      if (!isset(REC[$t])) out(['error' => "Unknown record type '$t'"], 422);
      if ($a === 'rec_list') {
        $pid = (int)($_GET['project_id'] ?? 0);
        if ($t === 'projects') {
          $rows = $db->query("SELECT p.*, (SELECT COUNT(*) FROM milestones WHERE project_id=p.id) ms_total, (SELECT COUNT(*) FROM milestones WHERE project_id=p.id AND status='completed') ms_done FROM projects p ORDER BY p.id DESC")->fetchAll();
          $ph = []; foreach ($db->query('SELECT id,project_id,url,caption,kind FROM project_photos ORDER BY id') as $r) $ph[$r['project_id']][] = ['id' => (int)$r['id'], 'url' => img_urls($r['url'])[0] ?? null, 'caption' => $r['caption'], 'kind' => $r['kind']];
          foreach ($rows as &$r) {
            $r['photos'] = $ph[$r['id']] ?? [];
          }
          out($rows);
        }
        if ($t === 'project_updates') {
          $q = $db->prepare("SELECT t.*,p.name project FROM project_updates t JOIN projects p ON p.id=t.project_id" . ($pid ? ' WHERE t.project_id=?' : '') . ' ORDER BY t.project_id,t.report_date ASC,t.id ASC LIMIT 500');
          $q->execute($pid ? [$pid] : []);
          $raw = $q->fetchAll();
          foreach ($raw as &$r) {
            $r['proofs'] = img_urls($r['proof_image_url']);
          }
          unset($r);
          usort($raw, fn($a, $b) => strcmp($b['report_date'], $a['report_date']) ?: ($b['id'] <=> $a['id']));
          out($raw);
        }
        $q = $db->prepare("SELECT t.*,p.name project FROM $t t JOIN projects p ON p.id=t.project_id" . ($pid ? ' WHERE t.project_id=?' : '') . ' ORDER BY t.id DESC LIMIT 500');
        $q->execute($pid ? [$pid] : []);
        out(array_map(function ($r) { if (array_key_exists('proof_image_url', $r)) $r['proofs'] = img_urls($r['proof_image_url']); return $r; }, $q->fetchAll()));
      }
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(['error' => 'POST required.'], 405);
      if ($a === 'rec_delete') {
        $rid = (int)($in['id'] ?? 0); $pid = null;
        if ($t === 'milestones') {
          $q = $db->prepare('SELECT project_id,title FROM milestones WHERE id=?'); $q->execute([$rid]);
          if ($msRow = $q->fetch()) {
            $pid = (int)$msRow['project_id'];
            $db->prepare('DELETE FROM risk_logs WHERE project_id=? AND title=?')->execute([$pid, 'Delayed Milestone: ' . $msRow['title']]);
          }
        } elseif ($t !== 'projects') {
          $q = $db->prepare("SELECT project_id FROM $t WHERE id=?"); $q->execute([$rid]); $pid = $q->fetchColumn();
        }
        $db->prepare("DELETE FROM $t WHERE id=?")->execute([$rid]);
        if ($pid) recompute_project($db, (int)$pid, "auto:$t-delete");
        out(['ok' => 1]);
      }
      // rec_save
      if ($t === 'projects' && !isset($in['status'])) $in['status'] = 'ongoing';
      $d = clean(REC[$t], $in); $id = (int)($in['id'] ?? 0);
      if ($t === 'project_updates') $d['progress'] = ms_progress($db, (int)$d['project_id'], $d['report_date']);   // counted from milestones, never typed
      if ($t === 'projects' && $d['end_date'] < $d['start_date']) out(['error' => 'End date must not be before the start date.'], 422);
      $proofs = $t === 'projects' ? [] : save_uploads('proof_image', 5);
      $photos = $t === 'projects' ? save_uploads('photos', 8) : [];
      if ($proofs) $d['proof_image_url'] = proof_merge($db, $t, $id, $proofs);
      $nowDt = now_dt(cfg($db));
      if ($t === 'risk_logs' && $d['reported_date'] === null) $d['reported_date'] = $nowDt;
      if ($t === 'milestones') {
        $old = null;
        if ($id) { $q = $db->prepare('SELECT project_id,title,status,expected_date,actual_date FROM milestones WHERE id=?'); $q->execute([$id]); $old = $q->fetch(); }
        if ($old) {
          $d['project_id'] = (int)$old['project_id'];
          if (!empty($old['expected_date'])) {
            $d['expected_date'] = $old['expected_date']; // Locked once set
          }
          if ($old['title'] !== $d['title']) {
            $db->prepare('UPDATE risk_logs SET title=? WHERE project_id=? AND title=?')
               ->execute(['Delayed Milestone: ' . $d['title'], $d['project_id'], 'Delayed Milestone: ' . $old['title']]);
          }
        }
        $d['status'] = $d['status'] === 'completed' ? 'completed' : 'pending';   // Delayed is decided by auto_delay_milestones(), never typed
        if ($d['status'] === 'completed') {
          $d['actual_date'] = ($old && $old['status'] === 'completed' && !empty($old['actual_date'])) ? $old['actual_date'] : $nowDt;
        } else {
          $d['actual_date'] = null;
        }
      }
      try {
        if ($id) { $db->prepare("UPDATE $t SET " . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?')->execute(array_merge(array_values($d), [$id])); }
        else { $db->prepare("INSERT INTO $t(" . implode(',', array_keys($d)) . ') VALUES(' . implode(',', array_fill(0, count($d), '?')) . ')')->execute(array_values($d)); $id = (int)$db->lastInsertId(); }
      } catch (PDOException $e) {
        foreach (array_merge($proofs, $photos) as $f) @unlink(dirname(__DIR__) . '/' . $f);
        if ($e->getCode() === '23000') out(['error' => 'That record already exists (e.g. a report for the same date) or the project no longer exists.'], 409);
        throw $e;
      }
      if ($t === 'projects') { if ($photos) add_project_photos($db, $id, $in, $photos); $pid = $id; } else $pid = (int)$d['project_id'];
      auto_delay_milestones($db);
      recompute_project($db, $pid, "auto:$t");
      out(['ok' => 1, 'id' => $id]);

    default: out(['error' => 'Unknown action.'], 404);
  }
} catch (Throwable $e) {
  error_log($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
  if ($db->inTransaction()) $db->rollBack();
  out(['error' => 'Something went wrong on the server. Please try again.'], 500);
}
