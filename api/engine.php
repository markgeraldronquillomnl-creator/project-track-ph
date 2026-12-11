<?php
/*  Project Track PH – analytics engine.
    Statistical estimation (least-squares regression) + rule-based scoring. Nothing is random and nothing is an accusation:
    every number is derived from rows in the database. */

// ===== Single place for all model constants (admin Settings can override these per install) =====
const DEF = [
  // Penalty weights – must total 100. Health score = 100 - sum of penalties (higher = healthier).
  'w_progress' => 35, 'w_timeline' => 20, 'w_milestone' => 25, 'w_risk' => 20,
  // Concern level thresholds on penalty points (100 - health): MEDIUM >= 25, HIGH >= 50, CRITICAL >= 75.
  't_medium' => 25, 't_high' => 50, 't_critical' => 75,
  // Anomaly rule thresholds
  'a_gap' => 25, 'a_spike' => 10, 'a_jump' => 40, 'a_stale_days' => 30,
  'min_reports' => 3,          // regression needs at least 3 reports (values below 3 are raised to 3)
  'as_of_date' => '',          // empty = today
];
const MAX_DELAY_DAYS = 730;    // predictions are capped at 2 years
const SEV_POINTS = ['H' => 5, 'M' => 3, 'L' => 1, 'critical' => 7, 'high' => 5, 'medium' => 3, 'low' => 1, 'completed' => 0];

function cfg(PDO $db): array {
  $c = DEF;
  foreach ($db->query('SELECT k,v FROM analytics_config') as $r)
    if (array_key_exists($r['k'], $c)) $c[$r['k']] = $r['k'] === 'as_of_date' ? $r['v'] : (float)$r['v'];
  return $c;
}
function cl($x, $a, $b) { return max($a, min($b, $x)); }
function nz($v) { return $v === null ? null : (float)$v; }
function day(string $s): int { return intdiv(strtotime(substr($s, 0, 10) . ' 00:00:00 UTC'), 86400); }
function fmt_day(int $d): string { return gmdate('Y-m-d', $d * 86400); }
function today_day(array $c): int { return $c['as_of_date'] !== '' ? day($c['as_of_date']) : day(date('Y-m-d')); }
function now_dt(array $c): string {
  if ($c['as_of_date'] === '') return date('Y-m-d H:i:s');
  $s = str_replace('T', ' ', trim($c['as_of_date']));
  if (strlen($s) === 10) return $s . ' ' . date('H:i:s');
  if (strlen($s) === 16) return $s . ':00';
  return substr($s, 0, 19);
}
function t2(string $en, string $fil): array { return ['en' => $en, 'fil' => $fil]; }
const LEVELS = ['LOW' => 0, 'MEDIUM' => 1, 'HIGH' => 2, 'CRITICAL' => 3];
function level_of(int $health, array $c): string {
  $pen = 100 - $health;
  return $pen >= $c['t_critical'] ? 'CRITICAL' : ($pen >= $c['t_high'] ? 'HIGH' : ($pen >= $c['t_medium'] ? 'MEDIUM' : 'LOW'));
}

/** Expected progress (0-100) on a date from the planned start/end dates. null = dates missing or invalid. */
function expected_progress(?string $start, ?string $end, int $at): ?float {
  if (!$start || !$end || $start === '0000-00-00' || $end === '0000-00-00') return null;
  $s = day($start); $e = day($end);
  if ($e <= $s) return null;                 // end before/equal start: cannot measure schedule
  if ($at <= $s) return 0.0;                 // not started yet
  if ($at >= $e) return 100.0;
  return round(($at - $s) / ($e - $s) * 100, 2);
}

/** Progress (0-100) = share of milestones completed on or before a date. Nobody types it in. No milestones = 0. */
function ms_progress(PDO $db, int $projectId, string $upTo): float {
  $q = $db->prepare("SELECT COUNT(*) total, SUM(status='completed' AND (actual_date IS NULL OR actual_date <= ?)) done FROM milestones WHERE project_id=?");
  $q->execute([substr($upTo, 0, 10) . ' 23:59:59', $projectId]);
  $r = $q->fetch();
  return (int)$r['total'] > 0 ? round((int)$r['done'] / (int)$r['total'] * 100, 2) : 0.0;
}

/** Health score for one point in time. Penalties are capped by their weight; health is clamped 0-100. */
function score_core(array $p, float $prog, int $at, array $c, int $tot, int $bad, float $riskPts): array {
  $exp = expected_progress($p['start_date'] ?? null, $p['end_date'] ?? null, $at);
  $v = $exp === null ? null : round($prog - $exp, 1);
  $e = (!empty($p['end_date']) && $p['end_date'] !== '0000-00-00') ? day($p['end_date']) : null;
  $over = ($e !== null && $at > $e && $prog < 100) ? $at - $e : 0;
  $f = [
    'progress'  => $v === null ? 0 : cl(-$v / 40, 0, 1) * $c['w_progress'],
    'timeline'  => cl($over / 60, 0, 1) * $c['w_timeline'],
    'milestone' => $tot > 0 ? cl(($bad / $tot) / .4, 0, 1) * $c['w_milestone'] : 0,
    'risk'      => cl($riskPts / 15, 0, 1) * $c['w_risk'],
  ];
  $health = (int)cl(100 - (int)round(array_sum($f)), 0, 100);
  if ($prog >= 100) $health = max(90, $health);
  return ['exp' => $exp, 'v' => $v, 'f' => $f, 'health' => $health, 'over' => $over];
}

/** Human-readable reason (EN + FIL) for every factor. */
function factor_reasons(array $k, array $c, int $tot, int $bad, array $rc): array {
  $out = [];
  $max = ['progress' => 'w_progress', 'timeline' => 'w_timeline', 'milestone' => 'w_milestone', 'risk' => 'w_risk'];
  $why = [];
  $why['progress'] = $k['v'] === null
    ? t2('Planned dates are missing or invalid, so schedule progress cannot be measured.', 'Kulang o mali ang planong petsa kaya hindi masukat ang progreso sa iskedyul.')
    : ($k['v'] < 0 ? t2(sprintf('Work is %d points behind the planned schedule.', round(-$k['v'])), sprintf('Huli ng %d puntos ang trabaho sa planong iskedyul.', round(-$k['v'])))
                   : t2('Work is on or ahead of schedule.', 'Ayon o mas maaga sa iskedyul ang trabaho.'));
  $why['timeline'] = $k['over'] > 0
    ? t2(sprintf('%d days past the planned end date and not finished.', $k['over']), sprintf('Lampas na ng %d araw sa takdang katapusan at hindi pa tapos.', $k['over']))
    : t2('Not past the planned end date.', 'Hindi pa lampas sa takdang katapusan.');
  $why['milestone'] = $tot === 0 ? t2('No milestones recorded.', 'Walang naitalang milestone.')
    : t2(sprintf('%d of %d milestones are delayed or overdue.', $bad, $tot), sprintf('%d sa %d milestone ang huli o lampas na.', $bad, $tot));
  $why['risk'] = t2(sprintf('%d high, %d medium, %d low risks logged.', $rc['H'], $rc['M'], $rc['L']), sprintf('%d mataas, %d katamtaman, %d mababang panganib ang naitala.', $rc['H'], $rc['M'], $rc['L']));
  $names = [
    'progress'  => ['en' => 'Progress Gap',      'fil' => 'Agwat sa Progreso'],
    'timeline'  => ['en' => 'Days Overdue',      'fil' => 'Araw na Lampas sa Takda'],
    'milestone' => ['en' => 'Delayed Milestones','fil' => 'Naantalang Milestone'],
    'risk'      => ['en' => 'Logged Risks',      'fil' => 'Naitalang Panganib'],
  ];
  foreach ($max as $key => $wk) {
    $pts = round($k['f'][$key], 1);
    $out[] = [
      'key' => $key, 'name' => $names[$key]['en'], 'name_fil' => $names[$key]['fil'],
      'points' => $pts, 'score' => $pts, 'max' => (float)$c[$wk],
      'en' => $why[$key]['en'], 'fil' => $why[$key]['fil'],
      'reason' => $why[$key]['en'], 'reason_fil' => $why[$key]['fil'],
    ];
  }
  return $out;
}

/** Ordinary least squares: returns [slope, r2]. */
function regress(array $x, array $y): array {
  $n = count($x); if ($n < 2) return [0.0, 0.0];
  $mx = array_sum($x) / $n; $my = array_sum($y) / $n; $sxy = $sxx = $syy = 0.0;
  foreach ($x as $i => $xi) { $sxy += ($xi - $mx) * ($y[$i] - $my); $sxx += ($xi - $mx) ** 2; $syy += ($y[$i] - $my) ** 2; }
  if ($sxx <= 0) return [0.0, 0.0];
  return [$sxy / $sxx, $syy > 0 ? min(1.0, ($sxy * $sxy) / ($sxx * $syy)) : 1.0];
}

function pred_text(string $code, ?int $delay): array {
  switch ($code) {
    case 'COMPLETED': return t2('Project is complete.', 'Tapos na ang proyekto.');
    case 'ON_SCHEDULE': return t2('On schedule at the current pace.', 'Nasa iskedyul sa kasalukuyang bilis.');
    case 'MINOR_DELAY': return t2("Minor delay (~$delay days).", "Bahagyang pagkaantala (~$delay araw).");
    case 'POTENTIAL_DELAY': return t2("Potential delay (~$delay days).", "Posibleng pagkaantala (~$delay araw).");
    case 'SEVERE_DELAY': return t2("Severe delay (~$delay days, capped at " . MAX_DELAY_DAYS . ").", "Malubhang pagkaantala (~$delay araw, hanggang " . MAX_DELAY_DAYS . " lamang)." );
    case 'STALLED': return t2('Progress is flat – no finish date can be projected.', 'Hindi gumagalaw ang progreso – walang matantiyang petsa ng pagtatapos.');
    case 'DECLINING': return t2('Reported progress is decreasing – no finish date can be projected.', 'Bumababa ang iniulat na progreso – walang matantiyang petsa ng pagtatapos.');
    case 'NO_END_DATE': return t2('No valid planned end date to compare with.', 'Walang wastong takdang petsa ng pagtatapos na maikukumpara.');
    default: return t2('Not enough data for a reliable estimate.', 'Kulang ang datos para sa maaasahang pagtataya.');
  }
}

/** Full analysis of one project at day number $at. Returns null when there are no progress reports. */
function analyze(PDO $db, array $p, array $c, int $at): ?array {
  $id = (int)$p['id'];
  $q = $db->prepare('SELECT id,report_date,progress FROM project_updates WHERE project_id=? ORDER BY report_date ASC,id ASC'); $q->execute([$id]); $U = $q->fetchAll();
  if (!$U) return null;
  // Progress is counted from milestones, never typed in. Each report keeps the value as of its own date.
  $sync = $db->prepare('UPDATE project_updates SET progress=? WHERE id=?');
  foreach ($U as $i => $u) {
    $pg = ms_progress($db, $id, $u['report_date']);
    if ((float)$u['progress'] !== $pg) $sync->execute([$pg, $u['id']]);
    $U[$i]['progress'] = $pg;
  }
  $q = $db->prepare('SELECT status,expected_date FROM milestones WHERE project_id=?'); $q->execute([$id]); $M = $q->fetchAll();
  $q = $db->prepare('SELECT severity,reported_date FROM risk_logs WHERE project_id=?'); $q->execute([$id]); $R = $q->fetchAll();
  $q = $db->prepare("SELECT COUNT(*) FROM citizen_reports WHERE project_id=? AND status='verified'"); $q->execute([$id]); $verified = (int)$q->fetchColumn();

  $n = count($U); $last = $U[$n - 1]; $prog = ms_progress($db, $id, fmt_day($at)); $done = $prog >= 100;
  $tot = count($M); $bad = 0; $overdue = 0;
  foreach ($M as $m) { if (in_array($m['status'], ['delayed', 'overdue'], true)) $bad++; if ($m['status'] === 'overdue') $overdue++; }
  $rc = ['H' => 0, 'M' => 0, 'L' => 0]; $riskPts = 0.0;
  foreach ($R as $r) {
    $sv = $r['severity'] ?? 'L';
    if ($sv === 'completed') continue;
    $bucket = ($sv === 'H' || $sv === 'high' || $sv === 'critical') ? 'H' : (($sv === 'M' || $sv === 'medium') ? 'M' : 'L');
    $rc[$bucket]++;
    $riskPts += SEV_POINTS[$sv] ?? 1;
  }

  // ---- Real historical health: re-score every stored report on its own report date ----
  $hist = []; $P = [];
  foreach ($U as $i => $u) {
    $d = day($u['report_date']); $isLast = ($i === $n - 1);
    $b = 0; foreach ($M as $m) if (in_array($m['status'], ['delayed', 'overdue'], true) && (empty($m['expected_date']) ? $isLast : day($m['expected_date']) <= $d)) $b++;
    $rp = 0.0; foreach ($R as $r) if (($r['severity'] ?? '') !== 'completed' && ($isLast || empty($r['reported_date']) || day($r['reported_date']) <= $d)) $rp += SEV_POINTS[$r['severity']] ?? 0;
    $k = score_core($p, (float)$u['progress'], $d, $c, $tot, $b, $rp);
    $hist[] = ['date' => substr($u['report_date'], 0, 10), 'health' => $k['health'], 'progress' => (float)$u['progress'], 'expected' => $k['exp']];
    $P[] = (float)$u['progress'];
  }
  $cur = score_core($p, $prog, $at, $c, $tot, $bad, $riskPts);
  $lastDay = day($last['report_date']);
  if ($at > $lastDay) $hist[] = ['date' => fmt_day($at), 'health' => $cur['health'], 'progress' => $prog, 'expected' => $cur['exp']];

  // ---- Delay prediction: OLS of progress vs. days with guards ----
  $pred = ['delay' => null, 'code' => 'INSUFFICIENT_DATA', 'r2' => null, 'points' => $n, 'confidence' => null, 'finish' => null, 'capped' => false];
  $minN = max(3, (int)$c['min_reports']);
  if ($done) { $pred['delay'] = 0; $pred['code'] = 'COMPLETED'; }
  elseif ($n >= $minN) {
    $d0 = day($U[0]['report_date']);
    [$b, $r2] = regress(array_map(fn($u) => (float)(day($u['report_date']) - $d0), $U), $P);
    $pred['r2'] = round($r2, 3);
    if ($b <= 0.01) { $pred['code'] = $b < -0.01 ? 'DECLINING' : 'STALLED'; }
    else {
      $fin = $lastDay + (int)ceil((100 - $prog) / $b); $pred['finish'] = fmt_day(min($fin, $lastDay + 36500));
      if (empty($p['end_date']) || $p['end_date'] === '0000-00-00') $pred['code'] = 'NO_END_DATE';
      else {
        $raw = $fin - day($p['end_date']); if ($raw > MAX_DELAY_DAYS) $pred['capped'] = true;
        $d = (int)cl($raw, 0, MAX_DELAY_DAYS); $pred['delay'] = $d;
        $pred['code'] = $raw <= 0 ? 'ON_SCHEDULE' : ($d < 14 ? 'MINOR_DELAY' : ($d <= 90 ? 'POTENTIAL_DELAY' : 'SEVERE_DELAY'));
      }
      $pred['confidence'] = ($r2 >= .85 && $n >= 6) ? 'high' : (($r2 >= .6 && $n >= 4) ? 'medium' : 'low');
    }
  }

  $v = $cur['v'];
  $perf = $done ? 'COMPLETED' : ($v === null ? 'NO-DATA' : ($v > -5 ? 'ON-TRACK' : ($v > -15 ? 'SLIGHTLY-BEHIND' : ($v > -30 ? 'DELAYED' : 'AT-RISK'))));

  // ---- Anomaly rules ----
  $an = [];
  $add = function (string $type, string $sev, array $t) use (&$an) { $an[] = ['type' => $type, 'sev' => $sev, 'text' => $t['en'], 'fil' => $t['fil']]; };
  if (!$done) {
    for ($i = $n - 1; $i > 0; $i--) if ($P[$i] < $P[$i - 1]) {
      $add('Progress Went Backwards', 'HIGH', t2(sprintf('Reported progress dropped from %.0f%% to %.0f%% (%s to %s).', $P[$i - 1], $P[$i], substr($U[$i - 1]['report_date'], 0, 10), substr($U[$i]['report_date'], 0, 10)),
        sprintf('Bumaba ang iniulat na progreso mula %.0f%% tungong %.0f%% (%s hanggang %s).', $P[$i - 1], $P[$i], substr($U[$i - 1]['report_date'], 0, 10), substr($U[$i]['report_date'], 0, 10)))); break; }
    for ($i = $n - 1; $i > 0; $i--) if ($P[$i] - $P[$i - 1] >= $c['a_jump']) {
      $add('Sudden Progress Jump', 'MEDIUM', t2(sprintf('Progress jumped by %.0f points in one report (%s). Worth verifying.', $P[$i] - $P[$i - 1], substr($U[$i]['report_date'], 0, 10)),
        sprintf('Tumaas ng %.0f puntos ang progreso sa isang ulat (%s). Dapat beripikahin.', $P[$i] - $P[$i - 1], substr($U[$i]['report_date'], 0, 10)))); break; }
    if ($at - $lastDay >= $c['a_stale_days'])
      $add('Stale Project', ($at - $lastDay) >= 2 * $c['a_stale_days'] ? 'HIGH' : 'MEDIUM', t2(sprintf('No progress report for %d days (last: %s).', $at - $lastDay, substr($last['report_date'], 0, 10)), sprintf('Walang ulat ng progreso sa loob ng %d araw (huli: %s).', $at - $lastDay, substr($last['report_date'], 0, 10))));
    if ($n >= 4 && $P[$n - 1] - $P[$n - 2] <= 1 && $P[$n - 2] - $P[$n - 3] <= 1 && $P[$n - 3] - $P[$n - 4] <= 1)
      $add('No Progress Anomaly', 'HIGH', t2('Progress changed by 1 point or less across the last 3 reporting periods.', 'Hindi lumampas sa 1 puntos ang pagbabago ng progreso sa huling 3 ulat.'));
    if ($n >= 2 && $hist[$n - 2]['health'] - $hist[$n - 1]['health'] >= $c['a_spike'])
      $add('Risk Spike', $hist[$n - 2]['health'] - $hist[$n - 1]['health'] >= 15 ? 'HIGH' : 'MEDIUM', t2(sprintf('Health score fell from %d to %d in one reporting period.', $hist[$n - 2]['health'], $hist[$n - 1]['health']), sprintf('Bumaba ang health score mula %d tungong %d sa isang ulat.', $hist[$n - 2]['health'], $hist[$n - 1]['health'])));
    if ($v !== null && $v <= -$c['a_gap'])
      $add('Progress Gap Anomaly', $v <= -30 ? 'HIGH' : 'MEDIUM', t2(sprintf('Actual progress is %.0f points below expected.', abs($v)), sprintf('Mas mababa ng %.0f puntos ang aktuwal na progreso kaysa inaasahan.', abs($v))));
    if ($overdue > 0) $add('Overdue Milestones', 'MEDIUM', t2("$overdue milestone(s) are past their due date and not completed.", "$overdue milestone ang lampas na sa takdang petsa at hindi pa tapos."));
  }

  $health = $cur['health']; $lv = level_of($health, $c);

  // ---- Plain-language insights (EN + FIL) ----
  $ins = [];
  if ($done) $ins[] = t2('The project is complete.', 'Tapos na ang proyekto.');
  elseif ($v !== null && $v < -5) {
    $line = sprintf('Work is %d points behind schedule (%d%% done vs. %d%% expected)', round(-$v), round($prog), round($cur['exp']));
    $lf = sprintf('Huli ng %d puntos ang trabaho sa iskedyul (%d%% ang tapos kumpara sa inaasahang %d%%)', round(-$v), round($prog), round($cur['exp']));
    if ($pred['delay'] !== null && $pred['delay'] > 0) { $line .= sprintf('; at this pace it may finish ~%d days late.', $pred['delay']); $lf .= sprintf('; sa bilis na ito, maaaring matapos nang ~%d araw na huli.', $pred['delay']); }
    else { $line .= '.'; $lf .= '.'; }
    $ins[] = t2($line, $lf);
  } elseif ($v !== null) $ins[] = t2('Work is on or ahead of schedule.', 'Ayon o mas maaga sa iskedyul ang trabaho.');
  else $ins[] = t2('The schedule cannot be measured because the planned dates are missing or invalid.', 'Hindi masukat ang iskedyul dahil kulang o mali ang planong petsa.');
  if (!$done) {
    if ($pred['delay'] === 0) $ins[] = t2('At the current pace the project should finish on time.', 'Sa kasalukuyang bilis, matatapos ang proyekto sa takdang oras.');
    elseif ($pred['delay'] === null) { $pt = pred_text($pred['code'], null); $ins[] = $pt; }
    elseif ($v === null || $v >= -5) $ins[] = t2(sprintf('At the current pace it may finish about %d days late.', $pred['delay']), sprintf('Sa kasalukuyang bilis, maaaring matapos nang mga %d araw na huli.', $pred['delay']));
  }
  if ($bad > 0) $ins[] = t2("$bad of $tot milestones are delayed or overdue.", "$bad sa $tot milestone ang huli o lampas na.");
  if ($rc['H'] > 0) $ins[] = t2($rc['H'] . ' high-severity risk(s) are logged.', $rc['H'] . ' mataas na panganib ang naitala.');
  if ($verified > 0) $ins[] = t2("$verified citizen report(s) were verified for this project.", "$verified ulat ng mamamayan ang napatunayan para sa proyektong ito.");
  if (count($an) > 0) $ins[] = t2(count($an) . ' item(s) were flagged for review.', count($an) . ' bagay ang na-flag para suriin.');
  if (count($ins) === 1 && $lv === 'LOW' && !$done) $ins[] = t2('No significant concerns. Progress and milestones are within expected ranges.', 'Walang malaking alalahanin. Nasa inaasahang saklaw ang progreso at milestone.');

  // ---- Alerts ----
  $al = [];
  if ($lv === 'HIGH' || $lv === 'CRITICAL') $al[] = ['type' => 'Project Risk Level', 'sev' => $lv === 'CRITICAL' ? 'CRITICAL' : 'HIGH', 'text' => "Health score $health/100 ($lv). " . $ins[0]['en'], 'fil' => "Health score $health/100 ($lv). " . $ins[0]['fil']];
  if ($pred['delay'] !== null && $pred['delay'] >= 14) $al[] = ['type' => 'Predicted Delay', 'sev' => 'HIGH', 'text' => "About {$pred['delay']} days beyond the planned end date (regression on $n reports, confidence {$pred['confidence']}).", 'fil' => "Mga {$pred['delay']} araw na lampas sa takdang petsa (regression sa $n ulat, tiwala: {$pred['confidence']})."];
  if ($bad >= 3) $al[] = ['type' => 'Milestone Delay', 'sev' => 'MEDIUM', 'text' => "$bad milestones delayed or overdue.", 'fil' => "$bad milestone ang huli o lampas na."];
  foreach ($an as $x) if ($x['sev'] === 'HIGH') $al[] = ['type' => 'Anomaly: ' . $x['type'], 'sev' => 'HIGH', 'text' => $x['text'], 'fil' => $x['fil']];

  return ['cur' => $cur, 'lv' => $lv, 'health' => $health, 'perf' => $perf, 'prog' => $prog, 'done' => $done, 'pred' => $pred, 'hist' => $hist, 'an' => $an, 'al' => $al, 'ins' => $ins,
          'reasons' => factor_reasons($cur, $c, $tot, $bad, $rc)];
}

/** Insert new items, refresh existing ones, mark no-longer-detected items 'cleared' (admin decisions are kept). One row per project+type. */
function sync(PDO $db, string $tbl, string $tc, string $mc, string $fc, string $dc, string $open, int $pid, array $items, string $now): void {
  $types = array_column($items, 'type');
  $sql = "UPDATE $tbl SET status='cleared' WHERE project_id=? AND status NOT IN ('cleared','resolved','dismissed')";
  if ($types) $sql .= " AND $tc NOT IN (" . implode(',', array_fill(0, count($types), '?')) . ')';
  $db->prepare($sql)->execute(array_merge([$pid], $types));
  $ins = $db->prepare("INSERT INTO $tbl(project_id,$tc,$mc,$fc,severity,status,$dc) VALUES(?,?,?,?,?,'$open',?) ON DUPLICATE KEY UPDATE $mc=VALUES($mc),$fc=VALUES($fc),severity=VALUES(severity),status=IF(status='cleared','$open',status)");
  foreach ($items as $x) $ins->execute([$pid, $x['type'], $x['text'], $x['fil'], $x['sev'], $now]);
}

function clear_analytics(PDO $db, int $pid): void {
  foreach (['analytics_results', 'predictions', 'project_risk_history'] as $t) $db->prepare("DELETE FROM $t WHERE project_id=?")->execute([$pid]);
  $db->prepare("UPDATE anomalies SET status='cleared' WHERE project_id=? AND status IN ('open','acknowledged')")->execute([$pid]);
  $db->prepare("UPDATE analytics_alerts SET status='cleared' WHERE project_id=? AND status IN ('new','read')")->execute([$pid]);
}

/** Recompute analytics for ONE project. Called after every write so the public site is never stale. */
function recompute_project(PDO $db, int $id, string $by = 'auto', ?int $runId = null): ?array {
  $c = cfg($db); $at = today_day($c);
  $s = $db->prepare('SELECT * FROM projects WHERE id=?'); $s->execute([$id]); $p = $s->fetch();
  if (!$p) return null;
  $own = !$db->inTransaction(); if ($own) $db->beginTransaction();
  try {
    $now = date('Y-m-d H:i:s');
    if ($p['status'] === 'planned') {
      if (!empty($p['start_date']) && day($p['start_date']) <= $at) { $db->prepare("UPDATE projects SET status='ongoing' WHERE id=?")->execute([$id]); $p['status'] = 'ongoing'; }
      else { clear_analytics($db, $id); if ($own) $db->commit(); return null; }
    }
    $a = analyze($db, $p, $c, $at);
    if (!$a) { clear_analytics($db, $id); if ($own) $db->commit(); return null; }
    if ($runId === null) { $db->prepare('INSERT INTO analytics_runs(projects_analyzed,triggered_by) VALUES(1,?)')->execute([substr($by, 0, 40)]); $runId = (int)$db->lastInsertId(); }
    $q = $db->prepare('SELECT risk_level FROM analytics_results WHERE project_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$id]); $prevLevel = $q->fetchColumn();
    $k = $a['cur'];
    $db->prepare('INSERT INTO analytics_results(run_id,project_id,risk_score,risk_level,predicted_delay_days,progress,expected_progress,progress_variance,budget_deviation,anomaly_count,performance_status,factors,insights,insights_fil,factor_details,used_budget,budget_utilization,confidence,generated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
       ->execute([$runId, $id, $a['health'], $a['lv'], $a['pred']['delay'], $a['prog'], $k['exp'], $k['v'], null, count($a['an']), $a['perf'],
         json_encode(array_map(fn($x) => round($x, 1), $k['f'])), json_encode(array_column($a['ins'], 'en'), JSON_UNESCAPED_UNICODE), json_encode(array_column($a['ins'], 'fil'), JSON_UNESCAPED_UNICODE),
         json_encode($a['reasons'], JSON_UNESCAPED_UNICODE), null, null, $a['pred']['confidence'], $now]);
    $db->prepare('INSERT INTO predictions(run_id,project_id,predicted_delay_days,status,r2,points,confidence,projected_finish,generated_at) VALUES(?,?,?,?,?,?,?,?,?)')
       ->execute([$runId, $id, $a['pred']['delay'], $a['pred']['code'], $a['pred']['r2'], $a['pred']['points'], $a['pred']['confidence'], $a['pred']['finish'], $now]);
    $db->prepare('DELETE FROM project_risk_history WHERE project_id=?')->execute([$id]);
    $hi = $db->prepare('INSERT INTO project_risk_history(project_id,report_date,health_score,progress,expected_progress,computed_at) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE health_score=VALUES(health_score),progress=VALUES(progress),expected_progress=VALUES(expected_progress),computed_at=VALUES(computed_at)');
    foreach ($a['hist'] as $h) $hi->execute([$id, $h['date'], $h['health'], $h['progress'], $h['expected'], $now]);
    sync($db, 'anomalies', 'anomaly_type', 'description', 'description_fil', 'detected_at', 'open', $id, $a['an'], $now);
    sync($db, 'analytics_alerts', 'alert_type', 'message', 'message_fil', 'created_at', 'new', $id, $a['al'], $now);
    if ($prevLevel !== false && isset(LEVELS[$prevLevel]) && LEVELS[$a['lv']] > LEVELS[$prevLevel] && LEVELS[$a['lv']] >= LEVELS['HIGH'])
      $db->prepare("INSERT INTO analytics_alerts(project_id,alert_type,message,message_fil,severity,status,created_at) VALUES(?,?,?,?,?,'new',?) ON DUPLICATE KEY UPDATE message=VALUES(message),message_fil=VALUES(message_fil),severity=VALUES(severity),status='new',created_at=VALUES(created_at)")
         ->execute([$id, 'Risk Level Escalation', "Concern level rose from $prevLevel to {$a['lv']}.", "Tumaas ang antas ng alalahanin mula $prevLevel tungong {$a['lv']}.", $a['lv'] === 'CRITICAL' ? 'CRITICAL' : 'HIGH', $now]);
    if ($a['done'] && $p['status'] === 'ongoing') $db->prepare("UPDATE projects SET status='completed' WHERE id=?")->execute([$id]);
    elseif (!$a['done'] && $p['status'] === 'completed') $db->prepare("UPDATE projects SET status='ongoing' WHERE id=?")->execute([$id]);
    if ($own) $db->commit();
    return ['project_id' => $id, 'health' => $a['health'], 'level' => $a['lv']];
  } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Planned projects become 'ongoing' automatically on their start date (no cron needed). */
function advance_planned(PDO $db): void {
  $c = cfg($db);
  $q = $db->prepare("SELECT id FROM projects WHERE status='planned' AND start_date<=?"); $q->execute([fmt_day(today_day($c))]);
  foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
    $db->prepare("UPDATE projects SET status='ongoing' WHERE id=?")->execute([$id]);
    recompute_project($db, (int)$id, 'auto:start-date');
  }
}

/** Pending milestones past their expected date become 'delayed' (+ auto risk log); completed milestones mark their risk log 'completed'. */
function auto_delay_milestones(PDO $db): void {
  $c = cfg($db);
  $now = now_dt($c);
  $pids = [];
  $q = $db->query("SELECT id,project_id,title,status,expected_date,actual_date,proof_image_url FROM milestones");
  foreach ($q->fetchAll() as $m) {
    $exp = $m['expected_date'];
    $deadline = null;
    if (!empty($exp) && $exp !== '0000-00-00 00:00:00') {
      $deadline = (substr($exp, 11) === '00:00:00' || strlen($exp) === 10)
        ? substr($exp, 0, 10) . ' 23:59:59'
        : $exp;
    }
    $rTitle = 'Delayed Milestone: ' . $m['title'];

    if ($m['status'] === 'pending' && $deadline !== null && $now > $deadline) {
      $db->prepare("UPDATE milestones SET status='delayed' WHERE id=?")->execute([$m['id']]);
      $m['status'] = 'delayed';
      $pids[$m['project_id']] = 1;
    } elseif ($m['status'] === 'delayed' && $deadline !== null && $now <= $deadline) {
      $chk = $db->prepare("SELECT id FROM risk_logs WHERE project_id=? AND title=? AND description LIKE 'Auto-generated:%'");
      $chk->execute([$m['project_id'], $rTitle]);
      if ($chk->fetchColumn()) {
        $db->prepare("UPDATE milestones SET status='pending' WHERE id=?")->execute([$m['id']]);
        $db->prepare("DELETE FROM risk_logs WHERE project_id=? AND title=? AND description LIKE 'Auto-generated:%'")->execute([$m['project_id'], $rTitle]);
        $m['status'] = 'pending';
        $pids[$m['project_id']] = 1;
      }
    }

    if (in_array($m['status'], ['delayed', 'overdue'], true)) {
      $e = $db->prepare('SELECT id,severity FROM risk_logs WHERE project_id=? AND title=? LIMIT 1');
      $e->execute([$m['project_id'], $rTitle]);
      $existing = $e->fetch();
      $expLabel = $exp ? substr($exp, 0, 10) : 'N/A';
      $desc = "Auto-generated: Milestone '{$m['title']}' exceeded its expected date ($expLabel) as of " . substr($now, 0, 16) . " and was marked as " . strtoupper($m['status']) . ".";
      if (!$existing) {
        $db->prepare("INSERT INTO risk_logs(project_id,title,severity,reported_date,description,proof_image_url) VALUES(?,?,'high',?,?,?)")
           ->execute([$m['project_id'], $rTitle, $now, $desc, $m['proof_image_url'] ?: null]);
        $pids[$m['project_id']] = 1;
      } elseif ($existing['severity'] === 'completed') {
        $db->prepare("UPDATE risk_logs SET severity='high',reported_date=?,description=? WHERE id=?")
           ->execute([$now, $desc, $existing['id']]);
        $pids[$m['project_id']] = 1;
      }
    }

    if ($m['status'] === 'completed') {
      $e = $db->prepare("SELECT id,severity FROM risk_logs WHERE project_id=? AND title=? AND severity!='completed'");
      $e->execute([$m['project_id'], $rTitle]);
      if ($row = $e->fetch()) {
        $compDate = substr($m['actual_date'] ?: $now, 0, 16);
        $expLabel = $exp ? substr($exp, 0, 10) : 'N/A';
        $compDesc = "Completed on $compDate: Milestone '{$m['title']}' (expected $expLabel) is now COMPLETED.";
        $db->prepare("UPDATE risk_logs SET severity='completed',description=?,proof_image_url=COALESCE(?,proof_image_url) WHERE id=?")
           ->execute([$compDesc, $m['proof_image_url'] ?: null, $row['id']]);
        $pids[$m['project_id']] = 1;
      }
    }
  }
  foreach (array_keys($pids) as $pid) recompute_project($db, (int)$pid, 'auto:milestone-delay');
}

/** Recompute every project under one analytics run (admin "Run analytics"). */
function run_analytics(PDO $db, string $by): array {
  $db->beginTransaction();
  try {
    $db->prepare('INSERT INTO analytics_runs(projects_analyzed,triggered_by) VALUES(0,?)')->execute([substr($by, 0, 40)]); $rid = (int)$db->lastInsertId();
    $n = $skip = 0;
    foreach ($db->query('SELECT id FROM projects')->fetchAll(PDO::FETCH_COLUMN) as $id) { recompute_project($db, (int)$id, $by, $rid) ? $n++ : $skip++; }
    $db->prepare('UPDATE analytics_runs SET projects_analyzed=? WHERE id=?')->execute([$n, $rid]); $db->commit();
    return ['run_id' => $rid, 'analyzed' => $n, 'skipped_no_reports' => $skip];
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
