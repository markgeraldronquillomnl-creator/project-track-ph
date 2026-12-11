<?php
/*  Demo data: four sample projects with milestones, weekly updates, risks and photos.
    Command line only:   php database/seed_demo.php
    Safe to run on an empty database. It refuses to run if projects already exist (wipe first with clear_db.php).
    The photos must already be in uploads/ (seed_*.jpg). Everything here is made-up sample data. */
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/api/config.php';
require dirname(__DIR__) . '/api/engine.php';
$db = new PDO(DSN, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
if ((int)$db->query('SELECT COUNT(*) FROM projects')->fetchColumn() > 0) { fwrite(STDERR, "Projects already exist. Run clear_db.php first.\n"); exit(1); }

$u = fn(string ...$f) => implode(',', array_map(fn($x) => "uploads/seed_$x.jpg", $f));
foreach (['cityhall_render', 'cityhall_footing_pour', 'cityhall_foundation', 'cityhall_concrete', 'cityhall_conduits', 'brgyhall_walls', 'brgyhall_roof', 'brgyhall_ceiling', 'brgyhall_floor', 'brgyhall_painting', 'drain_excavation', 'drain_pipes', 'court_render'] as $n)
  if (!is_file(dirname(__DIR__) . "/uploads/seed_$n.jpg")) { fwrite(STDERR, "Missing photo uploads/seed_$n.jpg\n"); exit(1); }

$P = [
  // ---- 1. City hall: ongoing, running behind ----
  [
    'p' => ['New City Hall Building', 'DPWH', 'Bulacan', 'Malolos', 'Malolos City Hall compound, Paseo del Congreso, Malolos', 14.843857, 120.811145, '2026-02-02', '2027-08-31', 85000000, 'ongoing',
            'Four-storey city hall with a council chamber, a public service hall and a plaza. Replaces the old building.'],
    'photos' => [['cityhall_render', 'planned', "Architect's render of the new city hall"], ['cityhall_foundation', 'progress', 'Footing columns and rebar before the pour'], ['cityhall_concrete', 'progress', 'Concrete pour for the first-floor slab']],
    'ms' => [
      ['Site clearing and excavation', 'completed', '2026-03-13', '2026-03-10', 'Old structures cleared and the site excavated.', null],
      ['Foundation and footings', 'completed', '2026-06-30', '2026-07-14', 'Footings poured and cured. Two weeks late because of typhoon rain.', $u('cityhall_footing_pour')],
      ['Structural frame, floors 1 to 2', 'completed', '2026-10-15', '2026-11-06', 'Columns, beams and slabs for the first two floors.', $u('cityhall_concrete')],
      ['Electrical and plumbing rough-in', 'pending', '2026-11-30', null, 'Conduits and pipes inside the walls and slabs. Still ongoing.', $u('cityhall_conduits')],
      ['Upper floors, roof and facade', 'pending', '2027-03-31', null, 'Floors 3 to 4, roof structure and the glass facade.', null],
      ['Interior finishing', 'pending', '2027-06-15', null, 'Ceilings, flooring, painting and fixtures.', null],
      ['Plaza and landscaping', 'pending', '2027-08-05', null, 'Public plaza, drainage and lighting.', null],
      ['Final inspection and turnover', 'pending', '2027-08-31', null, 'Inspection and handover to the city government.', null],
    ],
    'up' => [
      ['2026-02-23', 'Mobilization done. Site fence and temporary offices built.'], ['2026-03-23', 'Excavation finished. Soil test results received.'],
      ['2026-04-20', 'Rebar cages for footings started.'], ['2026-05-18', 'Footing formworks 60 percent done.'], ['2026-06-15', 'Rain slowed the pouring of footings.'],
      ['2026-07-13', 'Footings poured and curing.'], ['2026-08-10', 'Columns for the ground floor started. A typhoon stopped work for 4 days.'],
      ['2026-09-07', 'Ground floor columns and beams done.'], ['2026-10-05', 'Second floor slab formworks ready.'], ['2026-11-02', 'Second floor slab poured. Frame complete up to floor 2.'],
      ['2026-11-30', 'Electrical conduits being installed on the ground floor. Supplier delay on pipes.'], ['2026-12-07', 'Plumbing rough-in 40 percent done.'],
    ],
    'risk' => [
      ['Steel bar delivery delayed', 'high', '2026-09-14', 'The supplier moved the delivery by three weeks. Floor 2 work may slip.', null],
      ['Typhoon work stoppage', 'completed', '2026-08-20', 'Work stopped for 4 days. Resolved after the weather cleared.', null],
      ['Deeper footing needed in part of the site', 'completed', '2026-04-10', 'Soil test showed soft ground at one corner. The design was revised.', null],
    ],
  ],
  // ---- 2. Barangay hall: completed one month late ----
  [
    'p' => ['Barangay Hall Construction', 'DPWH', 'Bulacan', 'Baliuag', 'Barangay Poblacion, Baliuag', 14.955508, 120.902055, '2026-01-12', '2026-09-30', 3000000, 'completed',
            'Two-room barangay hall with a waiting area and a records room. Planned for September 30. Turned over on October 30.'],
    'photos' => [['brgyhall_walls', 'progress', 'Hollow block walls going up'], ['brgyhall_roof', 'progress', 'Roof framing on top of the finished walls'], ['brgyhall_painting', 'completed', 'Exterior painting before turnover']],
    'ms' => [
      ['Site clearing and footings', 'completed', '2026-02-28', '2026-02-26', 'Lot cleared and footings poured.', null],
      ['Masonry walls', 'completed', '2026-05-15', '2026-05-29', 'Hollow block walls and window openings.', $u('brgyhall_walls')],
      ['Roof framing and roofing', 'completed', '2026-07-15', '2026-08-10', 'Late steel delivery pushed this step back.', $u('brgyhall_roof')],
      ['Ceiling and electrical works', 'completed', '2026-08-31', '2026-09-24', 'Ceiling frames, wiring and lights.', $u('brgyhall_ceiling')],
      ['Flooring and painting', 'completed', '2026-09-15', '2026-10-22', 'Self-leveling floor and two coats of paint.', $u('brgyhall_floor', 'brgyhall_painting')],
      ['Final inspection and turnover', 'completed', '2026-09-30', '2026-10-30', 'Inspection passed. Keys turned over to the barangay.', null],
    ],
    'up' => [
      ['2026-01-26', 'Site cleared and surveyed.'], ['2026-02-23', 'Footing excavation done.'], ['2026-03-23', 'Columns finished.'], ['2026-04-20', 'Hollow blocks 70 percent done.'],
      ['2026-05-18', 'Walls nearly done. Waiting for the steel for the roof.'], ['2026-06-15', 'Rain slowed work.'], ['2026-07-13', 'Roof framing started after the steel arrived.'],
      ['2026-08-10', 'Roofing sheets installed.'], ['2026-09-07', 'Ceiling frames and wiring in progress.'], ['2026-10-05', 'Plastering and flooring in progress.'],
      ['2026-10-19', 'Painting almost done.'], ['2026-10-30', 'Final inspection passed. Turned over to the barangay.'],
    ],
    'risk' => [
      ['Late steel bar delivery', 'completed', '2026-05-04', 'The supplier was three weeks late, so roof framing could not start on time. Resolved when the steel arrived.', null],
      ['Heavy rain in June', 'completed', '2026-06-10', 'Rain stopped work for 8 days.', null],
      ['Material price increase', 'completed', '2026-03-02', 'Cement and steel rose about 5 percent.', null],
    ],
  ],
  // ---- 3. Drainage and water line: ongoing, on track ----
  [
    'p' => ['Barangay Drainage and Water Line', 'DPWH', 'Bulacan', 'Baliuag', 'Sabang Barangay Hall area, A. Mabini Street, Sabang, Baliuag', 14.965273, 120.909781, '2026-09-01', '2027-02-28', 6200000, 'ongoing',
            'New drainage channel and water pipe along the main barangay road to stop the yearly flooding.'],
    'photos' => [['drain_excavation', 'progress', 'Trench excavation along the road'], ['drain_pipes', 'progress', 'Pipes laid in the trench']],
    'ms' => [
      ['Survey and staking', 'completed', '2026-09-15', '2026-09-14', 'Route surveyed and marked.', null],
      ['Trench excavation', 'completed', '2026-10-31', '2026-10-28', 'Trench dug along the full route.', $u('drain_excavation')],
      ['Pipe laying', 'completed', '2026-12-10', '2026-12-05', 'Drain and water pipes laid. Finished a few days early.', $u('drain_pipes')],
      ['Manholes, backfill and road restoration', 'pending', '2027-01-31', null, 'Manholes, backfilling and repaving.', null],
      ['Testing and turnover', 'pending', '2027-02-28', null, 'Water pressure test and handover.', null],
    ],
    'up' => [
      ['2026-09-14', 'Survey done. Utility owners informed.'], ['2026-09-28', 'Excavation started at the north end.'], ['2026-10-12', 'First 300 m of trench dug.'],
      ['2026-10-26', 'Trench complete. Pipe delivery received.'], ['2026-11-09', 'Pipe laying started. Rain flooded part of the trench for 2 days.'],
      ['2026-11-23', 'Half of the pipes laid.'], ['2026-12-07', 'All pipes laid. Pressure test planned for January.'],
    ],
    'risk' => [
      ['Underground cable found on the route', 'completed', '2026-10-15', 'A power cable crossed the trench. The route was shifted by 2 m. Resolved.', null],
      ['Rain flooding in the trench', 'completed', '2026-11-12', 'Pumps were used for two days. Resolved.', null],
    ],
  ],
  // ---- 4. Covered court: planned ----
  [
    'p' => ['Barangay Covered Court with Garden Roof', 'DPWH', 'Bulacan', 'Baliuag', 'Barangay Tangos, Baliuag', 14.987731, 120.896458, '2027-02-01', '2027-07-31', 7800000, 'planned',
            'Covered basketball court with a garden roof, bleachers and a small stage. Starts in February 2027.'],
    'photos' => [['court_render', 'planned', "Architect's render of the covered court"]],
    'ms' => [
      ['Site preparation', 'pending', '2027-02-28', null, 'Clearing, leveling and staking.', null],
      ['Foundation and columns', 'pending', '2027-04-15', null, 'Footings and steel columns.', null],
      ['Roof frame and garden roof', 'pending', '2027-06-15', null, 'Steel roof frame, roof deck and planters.', null],
      ['Court floor, bleachers and stage', 'pending', '2027-07-15', null, 'Concrete floor, markings, bleachers and stage.', null],
      ['Final inspection and turnover', 'pending', '2027-07-31', null, 'Inspection and handover.', null],
    ],
    'up' => [], 'risk' => [],
  ],
];

$insP = $db->prepare('INSERT INTO projects(name,agency,province,municipality,location,latitude,longitude,start_date,end_date,budget,status,description) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
$insM = $db->prepare('INSERT INTO milestones(project_id,title,status,expected_date,actual_date,description,proof_image_url) VALUES(?,?,?,?,?,?,?)');
$insU = $db->prepare('INSERT INTO project_updates(project_id,report_date,progress,description) VALUES(?,?,0,?)');   // progress is counted by the engine
$insR = $db->prepare('INSERT INTO risk_logs(project_id,severity,title,reported_date,description,proof_image_url) VALUES(?,?,?,?,?,?)');
$insF = $db->prepare('INSERT INTO project_photos(project_id,url,caption,kind) VALUES(?,?,?,?)');

$db->beginTransaction();
foreach ($P as $x) {
  $insP->execute($x['p']); $pid = (int)$db->lastInsertId();
  foreach ($x['photos'] as [$f, $kind, $cap]) $insF->execute([$pid, "uploads/seed_$f.jpg", $cap, $kind]);
  foreach ($x['ms'] as [$t, $st, $exp, $act, $desc, $proof]) $insM->execute([$pid, $t, $st, "$exp 17:00:00", $act ? "$act 16:00:00" : null, $desc, $proof]);
  foreach ($x['up'] as [$d, $desc]) $insU->execute([$pid, $d, $desc]);
  foreach ($x['risk'] as [$t, $sv, $d, $desc, $proof]) $insR->execute([$pid, $sv, $t, "$d 09:00:00", $desc, $proof]);
  echo "Added: {$x['p'][0]}\n";
}
$db->commit();

auto_delay_milestones($db);                       // late pending milestones become 'delayed' and get a risk log
$r = run_analytics($db, 'seed');                  // progress, scores, predictions, anomalies
echo "Analytics: {$r['analyzed']} analyzed, {$r['skipped_no_reports']} skipped (no weekly updates).\n";
