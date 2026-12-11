<?php
/*  DANGER: wipes all project data. Command line only:
        php clear_db.php --yes-delete-everything
    Never reachable from a browser (CLI check + denied by .htaccess / router.php). */
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }
if (!in_array('--yes-delete-everything', $argv ?? [], true)) { fwrite(STDERR, "Refusing to run. Add --yes-delete-everything to confirm.\n"); exit(1); }
require __DIR__ . '/api/config.php';
$db = new PDO(DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['project_photos', 'project_risk_history', 'predictions', 'analytics_results', 'analytics_runs', 'anomalies', 'analytics_alerts', 'citizen_reports', 'report_limits',
          'project_updates', 'risk_logs', 'milestones', 'projects'] as $t) {
  try { $db->exec("TRUNCATE TABLE `$t`"); echo "Cleared $t\n"; } catch (Throwable $e) { echo "Skipped $t\n"; }
}
$db->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "Done.\n";
