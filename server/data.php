<?php
/**
 * data.php — JSON feed for the dashboard.
 * GET params:
 *   range = 10m | 30m | 1h | 6h | 12h | 24h (default 1h)
 *   host  = optional host filter; otherwise returns all hosts grouped
 *   server_id = optional server_id filter (e.g. 'mac' or 'evo-x3')
 *
 * Response shape:
 * {
 *   "range_hours": 1,
 *   "now": 1700000000,
 *   "servers": { "mac": { ... }, "evo-x3": { ... } },   // keyed by server_id
 *   "hosts":   { ... },                                  // legacy: keyed by host name
 *   "requests": [ { ts, ip, method, endpoint, duration_ms, status }, ... ]
 * }
 *
 * For backward compat, `hosts` is still populated. New dashboards should
 * iterate `servers` instead — it preserves the server_id grouping even if
 * two servers happen to share a hostname.
 */
require_once __DIR__ . '/config.php';
mm_require_api_access();   // Browser-Session, gemerktes Gerät oder Geräteschlüssel

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Solar power: values ≤ 2W are parasitic draw from the meter itself → show as 0
function solarThreshold($w) {
    return ($w !== null && $w <= 2.0) ? 0.0 : $w;
}

$rangeMap = ['10m' => 0.167, '30m' => 0.5, '1h' => 1, '6h' => 6, '12h' => 12, '24h' => 24];
$rangeKey = $_GET['range'] ?? '1h';
$cleanup = ($_GET['cleanup'] ?? '') === '1';  // Nur explizit '1', nicht isset()
$hours    = $rangeMap[$rangeKey] ?? 1;
$host     = isset($_GET['host']) ? trim((string)$_GET['host']) : null;
$serverId = isset($_GET['server_id']) ? trim((string)$_GET['server_id']) : null;
$cutoff   = time() - $hours * 3600;

// ── Maintenance: delete stale hosts ──────────────────────────────
// SICHERHEIT: Nur POST + Session (nicht API-Key), sonst CSRF-Risiko
if ($cleanup) {
    mm_require_session();  // Nur Browser-Session, kein Geräteschlüssel
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_response(405, ['error' => 'method_not_allowed', 'message' => 'Cleanup nur per POST']);
    }
    $pdo = db();  // Verwende zentrale DB-Verbindung (config.php)
    $stmt = $pdo->prepare("DELETE FROM metrics WHERE host != 'BigMac'");
    $stmt->execute();
    $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    echo json_encode(['ok' => true, 'deleted' => $stmt->rowCount(), 'hosts' => $pdo->query("SELECT DISTINCT host FROM metrics")->fetchAll(PDO::FETCH_COLUMN)]);
    exit;
}

$pdo = db();
$hosts = [];
$servers = [];

// ── Build server list to query ───────────────────────────────────────────
// Always include all servers from the registry, even if no data yet.
$serverIdsToQuery = [];
if ($serverId !== null) {
    $serverIdsToQuery[] = $serverId;
} else {
    $serverIdsToQuery = array_keys(SERVERS);
}

// Also discover any server_ids in the DB not in the registry (forward compat)
// SICHERHEIT: LIMIT 20 um Response-DoS zu verhindern
$dbServerIds = $pdo->query("SELECT DISTINCT server_id FROM metrics WHERE server_id IS NOT NULL LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
foreach ($dbServerIds as $sid) {
    if (!in_array($sid, $serverIdsToQuery, true)) {
        $serverIdsToQuery[] = $sid;
    }
}

// Fleet Ingest (WP5): registrierte Fremngeräte (Apple, LM Studio, ...) —
// werden NACH dem metrics-Loop aus device_metrics bedient.
$ingestIds = [];
try {
    // 1.2.0: gekoppelte Geräte (auth_devices), die generische Metriken liefern
    mm_auth_db();
    $ingestRows = $pdo->query("SELECT d.id, d.name, d.platform AS os FROM auth_devices d
                               WHERE d.revoked = 0
                                 AND EXISTS (SELECT 1 FROM device_metrics m WHERE m.device_id = d.id)")
                      ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($ingestRows as $d) {
        $ingestIds[$d['id']] = $d;
    }
} catch (Throwable $e) { /* devices-Tabelle (noch) nicht vorhanden */ }

// ── Per-server data ──────────────────────────────────────────────────────
foreach ($serverIdsToQuery as $sid) {
    $cfg = SERVERS[$sid] ?? ['id' => $sid, 'name' => $sid, 'host' => $sid, 'os' => '', 'icon' => '', 'color' => '#8b949e'];
    $h = $cfg['host'];

    // Latest row for this server
    $latestStmt = $pdo->prepare("
        SELECT ts, host, server_id, cpu, gpu, ram_percent, ram_used_gb, ram_total_gb,
               vram_used_gb, vram_total_gb, ollama, gpu_temp, tokens_per_second,
               shelly_power, ollama_tps, lm_studio_tps,
               ollama_req_count, ollama_req_dur_ms, lms_req_count, lms_req_dur_ms,
               halogen_kv_pool_used, halogen_kv_pool_total, halogen_kv_pool_pct, halogen_tps,
               halogen_prefill_tps, halogen_decode_tps, halogen_requests_total, brain,
               egpu_percent, egpu_vram_used_mb, egpu_vram_total_mb, egpu_watt, gaming_pc_watt,
               nvidia_alive, nvidia_kv_pct, nvidia_kv_tokens, nvidia_decode_tps, nvidia_prompt_tps, nvidia_requests_busy,
               gpu_watt, egpu_temp, nvidia_draft_acc, nvidia_ctx_total, nvidia_recent
        FROM metrics WHERE server_id = :sid ORDER BY ts DESC LIMIT 1
    ");
    $latestStmt->execute([':sid' => $sid]);
    $latest = $latestStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    // Fallback: if no rows with server_id, try by host name (legacy data)
    if (!$latest) {
        $latestStmt2 = $pdo->prepare("
            SELECT ts, host, server_id, cpu, gpu, ram_percent, ram_used_gb, ram_total_gb,
                   vram_used_gb, vram_total_gb, ollama, gpu_temp, tokens_per_second,
                   shelly_power, ollama_tps, lm_studio_tps,
                   ollama_req_count, ollama_req_dur_ms, lms_req_count, lms_req_dur_ms,
                   halogen_kv_pool_used, halogen_kv_pool_total, halogen_kv_pool_pct, halogen_tps,
                   halogen_prefill_tps, halogen_decode_tps, halogen_requests_total, brain,
                   egpu_percent, egpu_vram_used_mb, egpu_vram_total_mb, egpu_watt, gaming_pc_watt,
                   nvidia_alive, nvidia_kv_pct, nvidia_kv_tokens, nvidia_decode_tps, nvidia_prompt_tps, nvidia_requests_busy,
                   gpu_watt, egpu_temp, nvidia_draft_acc, nvidia_ctx_total, nvidia_recent
            FROM metrics WHERE host = :h ORDER BY ts DESC LIMIT 1
        ");
        $latestStmt2->execute([':h' => $h]);
        $latest = $latestStmt2->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // Time series
    $seriesStmt = $pdo->prepare("
        SELECT ts, cpu, gpu, ram_percent AS ram, shelly_power,
               vram_used_gb, vram_total_gb,
               tokens_per_second AS ollama_tps,
               lm_studio_tps,
               ollama_req_count, ollama_req_dur_ms, lms_req_count, lms_req_dur_ms,
               halogen_kv_pool_pct,
               halogen_prefill_tps, halogen_decode_tps, halogen_requests_total, brain,
               egpu_percent, egpu_watt, gaming_pc_watt
        FROM metrics WHERE server_id = :sid AND ts >= :c ORDER BY ts ASC
    ");
    $seriesStmt->execute([':sid' => $sid, ':c' => $cutoff]);
    $rows = $seriesStmt->fetchAll(PDO::FETCH_ASSOC);

    // Fallback to host-based series if empty
    if (count($rows) === 0) {
        $seriesStmt2 = $pdo->prepare("
            SELECT ts, cpu, gpu, ram_percent AS ram, shelly_power, vram_used_gb, vram_total_gb,
                   tokens_per_second AS ollama_tps,
                   lm_studio_tps,
                   ollama_req_count, ollama_req_dur_ms, lms_req_count, lms_req_dur_ms,
                   halogen_kv_pool_pct,
                   halogen_prefill_tps, halogen_decode_tps, halogen_requests_total, brain,
                   egpu_percent, egpu_watt, gaming_pc_watt
            FROM metrics WHERE host = :h AND ts >= :c ORDER BY ts ASC
        ");
        $seriesStmt2->execute([':h' => $h, ':c' => $cutoff]);
        $rows = $seriesStmt2->fetchAll(PDO::FETCH_ASSOC);
    }

    $maxPoints = 360;
    if (count($rows) > $maxPoints) {
        $bucket = (int)ceil(count($rows) / $maxPoints);
        $grouped = [];
        foreach (array_chunk($rows, $bucket) as $chunk) {
            $n = count($chunk);
            $tsMid = $chunk[(int)floor($n / 2)]['ts'];
            $spVals = array_filter(array_column($chunk, 'shelly_power'), fn($v) => $v !== null);
            $spAvg  = count($spVals) > 0 ? solarThreshold(round(array_sum($spVals) / count($spVals), 1)) : null;
            // eGPU/Gaming-PC: Mittelwerte pro Bucket (nur nicht-null Werte)
            $avgFn = function ($chunk, $key) {
                $vals = array_filter(array_column($chunk, $key), fn($v) => $v !== null && $v !== '');
                return count($vals) > 0 ? round(array_sum($vals) / count($vals), 1) : null;
            };
            $grouped[] = [
                'ts'           => (int)$tsMid,
                'cpu'          => round(array_sum(array_column($chunk, 'cpu')) / $n, 1),
                'gpu'          => round(array_sum(array_column($chunk, 'gpu')) / $n, 1),
                'ram'          => round(array_sum(array_column($chunk, 'ram')) / $n, 1),
                'shelly_power' => $spAvg,
                'ollama_tps'   => null,
                'lm_studio_tps' => null,
                'ollama_req_count'  => null,
                'ollama_req_dur_ms' => null,
                'lms_req_count'    => null,
                'lms_req_dur_ms'  => null,
                'kv_pool_pct'   => null,
                'halogen_prefill_tps' => null,
                'halogen_decode_tps'  => null,
                'halogen_requests_total' => null,
                'egpu_percent'    => $avgFn($chunk, 'egpu_percent'),
                'egpu_watt'       => $avgFn($chunk, 'egpu_watt'),
                'gaming_pc_watt'  => $avgFn($chunk, 'gaming_pc_watt'),
            ];
            // Carry TPS + req counts from the most recent row in this chunk that actually has a value.
            // If the last row is null (probe hasn't run yet in this bucket window),
            // walk backward to find the last known good value — don't discard valid data.
            $last = &$grouped[count($grouped) - 1];
            for ($i = count($chunk) - 1; $i >= 0; $i--) {
                $row = $chunk[$i];
                if ($last['ollama_tps'] === null && ($row['ollama_tps'] ?? null) !== null && $row['ollama_tps'] !== '') {
                    $last['ollama_tps'] = (float)$row['ollama_tps'];
                }
                if ($last['lm_studio_tps'] === null && ($row['lm_studio_tps'] ?? null) !== null && $row['lm_studio_tps'] !== '') {
                    $last['lm_studio_tps'] = (float)$row['lm_studio_tps'];
                }
                if ($last['kv_pool_pct'] === null && ($row['halogen_kv_pool_pct'] ?? null) !== null) {
                    $last['kv_pool_pct'] = (float)$row['halogen_kv_pool_pct'];
                }
                if ($last['halogen_prefill_tps'] === null && ($row['halogen_prefill_tps'] ?? null) !== null && $row['halogen_prefill_tps'] !== '') {
                    $last['halogen_prefill_tps'] = (float)$row['halogen_prefill_tps'];
                }
                if ($last['halogen_decode_tps'] === null && ($row['halogen_decode_tps'] ?? null) !== null && $row['halogen_decode_tps'] !== '') {
                    $last['halogen_decode_tps'] = (float)$row['halogen_decode_tps'];
                }
                if ($last['halogen_requests_total'] === null && ($row['halogen_requests_total'] ?? null) !== null && $row['halogen_requests_total'] !== '') {
                    $last['halogen_requests_total'] = (int)$row['halogen_requests_total'];
                }
                if ($last['ollama_tps'] !== null && $last['lm_studio_tps'] !== null && $last['kv_pool_pct'] !== null) {
                    break;  // all found, stop searching
                }
            }
        }
        $rows = $grouped;
    } else {
        $rows = array_map(fn($r) => [
            'ts'  => (int)$r['ts'],
            'cpu' => (float)$r['cpu'],
            'gpu' => (float)$r['gpu'],
            'ram' => (float)$r['ram'],
            'vram_used_gb'  => isset($r['vram_used_gb'])  ? (float)$r['vram_used_gb']  : null,
            'vram_total_gb' => isset($r['vram_total_gb']) ? (float)$r['vram_total_gb'] : null,
            'shelly_power' => $r['shelly_power'] !== null ? solarThreshold((float)$r['shelly_power']) : null,
            'ollama_tps'    => $r['ollama_tps']    !== null && $r['ollama_tps'] !== '' ? (float)$r['ollama_tps']    : null,
            'lm_studio_tps' => $r['lm_studio_tps'] !== null && $r['lm_studio_tps'] !== '' ? (float)$r['lm_studio_tps'] : null,
            'kv_pool_pct'   => $r['halogen_kv_pool_pct'] !== null ? (float)$r['halogen_kv_pool_pct'] : null,
            'halogen_tps'   => isset($r['halogen_tps']) && $r['halogen_tps'] !== null ? (float)$r['halogen_tps'] : null,
            'halogen_prefill_tps' => isset($r['halogen_prefill_tps']) && $r['halogen_prefill_tps'] !== null && $r['halogen_prefill_tps'] !== '' ? (float)$r['halogen_prefill_tps'] : null,
            'halogen_decode_tps'  => isset($r['halogen_decode_tps']) && $r['halogen_decode_tps'] !== null && $r['halogen_decode_tps'] !== '' ? (float)$r['halogen_decode_tps'] : null,
            'halogen_requests_total' => isset($r['halogen_requests_total']) && $r['halogen_requests_total'] !== null && $r['halogen_requests_total'] !== '' ? (int)$r['halogen_requests_total'] : null,
            'egpu_percent'    => isset($r['egpu_percent'])   && $r['egpu_percent']   !== null ? (float)$r['egpu_percent']   : null,
            'egpu_watt'       => isset($r['egpu_watt'])      && $r['egpu_watt']      !== null ? (float)$r['egpu_watt']      : null,
            'gaming_pc_watt'  => isset($r['gaming_pc_watt']) && $r['gaming_pc_watt'] !== null ? (float)$r['gaming_pc_watt'] : null,
        ], $rows);
    }

    $serverData = [
        'id'      => $sid,
        'name'    => $cfg['name'],
        'host'    => $cfg['host'],
        'os'      => $cfg['os'],
        'icon'    => $cfg['icon'],
        'color'   => $cfg['color'],
        'latest'  => $latest ? [
            'ts'           => (int)$latest['ts'],
            'cpu'          => (float)$latest['cpu'],
            'gpu'          => (float)$latest['gpu'],
            'ram_percent'  => (float)$latest['ram_percent'],
            'ram_used_gb'  => $latest['ram_used_gb']  ? (float)$latest['ram_used_gb']  : null,
            'ram_total_gb' => $latest['ram_total_gb'] ? (float)$latest['ram_total_gb'] : null,
            'vram_used_gb'  => $latest['vram_used_gb']  ? (float)$latest['vram_used_gb']  : null,
            'vram_total_gb' => $latest['vram_total_gb'] ? (float)$latest['vram_total_gb'] : null,
            'gpu_temp'     => isset($latest['gpu_temp']) && $latest['gpu_temp'] !== null ? (int)$latest['gpu_temp'] : null,
            'gpu_watt'     => isset($latest['gpu_watt']) && $latest['gpu_watt'] !== null ? (float)$latest['gpu_watt'] : null,
            'tokens_per_second' => $latest['tokens_per_second'] !== null ? (float)$latest['tokens_per_second'] : null,
            'ollama_tps'    => $latest['ollama_tps']    !== null ? (float)$latest['ollama_tps']    : null,
            'lm_studio_tps' => $latest['lm_studio_tps'] !== null ? (float)$latest['lm_studio_tps'] : null,
            'ollama_req_count'  => isset($latest['ollama_req_count'])  && $latest['ollama_req_count']  !== null ? (int)$latest['ollama_req_count']  : null,
            'ollama_req_dur_ms' => isset($latest['ollama_req_dur_ms']) && $latest['ollama_req_dur_ms'] !== null ? (int)$latest['ollama_req_dur_ms'] : null,
            'lms_req_count'     => isset($latest['lms_req_count'])     && $latest['lms_req_count']     !== null ? (int)$latest['lms_req_count']     : null,
            'lms_req_dur_ms'    => isset($latest['lms_req_dur_ms'])    && $latest['lms_req_dur_ms']    !== null ? (int)$latest['lms_req_dur_ms']    : null,
            'ollama'       => $latest['ollama'] ? json_decode($latest['ollama'], true) : null,
            'shelly_power' => $latest['shelly_power'] !== null ? solarThreshold((float)$latest['shelly_power']) : null,
            'halogen_kv_pool_used'  => $latest['halogen_kv_pool_used']  !== null ? (int)$latest['halogen_kv_pool_used']  : null,
            'halogen_kv_pool_total' => $latest['halogen_kv_pool_total'] !== null ? (int)$latest['halogen_kv_pool_total'] : null,
            'halogen_kv_pool_pct'   => $latest['halogen_kv_pool_pct']   !== null ? (float)$latest['halogen_kv_pool_pct']   : null,
            'halogen_tps'           => isset($latest['halogen_tps']) && $latest['halogen_tps']   !== null ? (float)$latest['halogen_tps']   : null,
            'halogen_prefill_tps'   => isset($latest['halogen_prefill_tps']) && $latest['halogen_prefill_tps'] !== null ? (float)$latest['halogen_prefill_tps'] : null,
            'halogen_decode_tps'    => isset($latest['halogen_decode_tps']) && $latest['halogen_decode_tps'] !== null ? (float)$latest['halogen_decode_tps'] : null,
            'halogen_requests_total' => isset($latest['halogen_requests_total']) && $latest['halogen_requests_total'] !== null ? (int)$latest['halogen_requests_total'] : null,
            'brain' => !empty($latest['brain']) ? json_decode($latest['brain'], true) : null,
            'egpu_percent'      => isset($latest['egpu_percent'])      && $latest['egpu_percent']      !== null ? (float)$latest['egpu_percent']      : null,
            'egpu_vram_used_mb' => isset($latest['egpu_vram_used_mb']) && $latest['egpu_vram_used_mb'] !== null ? (float)$latest['egpu_vram_used_mb'] : null,
            'egpu_vram_total_mb'=> isset($latest['egpu_vram_total_mb'])&& $latest['egpu_vram_total_mb']!== null ? (float)$latest['egpu_vram_total_mb'] : null,
            'egpu_watt'         => isset($latest['egpu_watt'])         && $latest['egpu_watt']         !== null ? (float)$latest['egpu_watt']         : null,
            'egpu_temp'         => isset($latest['egpu_temp'])         && $latest['egpu_temp']         !== null ? (int)$latest['egpu_temp']         : null,
            'gaming_pc_watt'    => isset($latest['gaming_pc_watt'])    && $latest['gaming_pc_watt']    !== null ? (float)$latest['gaming_pc_watt']    : null,
            'nvidia_alive'        => isset($latest['nvidia_alive'])        && $latest['nvidia_alive']        !== null ? (int)$latest['nvidia_alive'] : null,
            'nvidia_kv_pct'       => isset($latest['nvidia_kv_pct'])       && $latest['nvidia_kv_pct']       !== null ? (float)$latest['nvidia_kv_pct'] : null,
            'nvidia_kv_tokens'    => isset($latest['nvidia_kv_tokens'])    && $latest['nvidia_kv_tokens']    !== null ? (int)$latest['nvidia_kv_tokens'] : null,
            'nvidia_decode_tps'   => isset($latest['nvidia_decode_tps'])   && $latest['nvidia_decode_tps']   !== null ? (float)$latest['nvidia_decode_tps'] : null,
            'nvidia_prompt_tps'   => isset($latest['nvidia_prompt_tps'])   && $latest['nvidia_prompt_tps']   !== null ? (float)$latest['nvidia_prompt_tps'] : null,
            'nvidia_requests_busy'=> isset($latest['nvidia_requests_busy'])&& $latest['nvidia_requests_busy']!== null ? (int)$latest['nvidia_requests_busy'] : null,
            'nvidia_draft_acc'    => isset($latest['nvidia_draft_acc'])    && $latest['nvidia_draft_acc']    !== null ? (float)$latest['nvidia_draft_acc'] : null,
            'nvidia_ctx_total'    => isset($latest['nvidia_ctx_total'])    && $latest['nvidia_ctx_total']    !== null ? (int)$latest['nvidia_ctx_total'] : null,
            'nvidia_recent'       => !empty($latest['nvidia_recent']) ? (json_decode($latest['nvidia_recent'], true) ?: []) : [],
        ] : null,
        'series'  => $rows,
    ];

    // 1.2.1: letzte echte Decode-Messung (Engine im Leerlauf zeigt sonst 0)
    if ($serverData['latest'] !== null) {
        // SICHERHEIT: Whitelist für erlaubte Spalten (verhindert SQL-Injection)
        $allowedCols = ['halogen_decode_tps', 'nvidia_decode_tps'];
        foreach (['halogen_decode_tps' => 'halogen_decode_last', 'nvidia_decode_tps' => 'nvidia_decode_last'] as $col => $key) {
            if (!in_array($col, $allowedCols, true)) continue;  // Whitelist-Check
            try {
                $st = $pdo->prepare("SELECT ts, $col AS v FROM metrics
                                     WHERE server_id = :sid AND ts >= :c AND $col > 0.5
                                     ORDER BY ts DESC LIMIT 1");
                $st->execute([':sid' => $sid, ':c' => time() - 3600]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                $serverData['latest'][$key] = $row ? ['v' => round((float)$row['v'], 1), 'ts' => (int)$row['ts']] : null;
            } catch (Throwable $e) {
                $serverData['latest'][$key] = null;
            }
        }
    }
    $servers[$sid] = $serverData;

    // Also populate legacy `hosts` map (keyed by hostname)
    $hosts[$h] = [
        'latest' => $serverData['latest'],
        'series' => $serverData['series'],
    ];
}

// ── Fleet Ingest-Geräte (WP5): latest + series aus device_metrics ──────
// SICHERHEIT: Whitelist für erlaubte Keys (verhindert dass Geräte Response-Felder überschreiben)
$allowedIngestKeys = ['cpu', 'gpu', 'ram_percent', 'ram_used_gb', 'ram_total_gb', 
                      'vram_used_gb', 'vram_total_gb', 'gpu_temp', 'gpu_watt',
                      'tokens_per_second', 'ollama_tps', 'lm_studio_tps',
                      'ollama_req_count', 'ollama_req_dur_ms', 'lms_req_count', 'lms_req_dur_ms',
                      'halogen_kv_pool_used', 'halogen_kv_pool_total', 'halogen_kv_pool_pct',
                      'halogen_tps', 'halogen_prefill_tps', 'halogen_decode_tps', 'halogen_requests_total',
                      'egpu_percent', 'egpu_vram_used_mb', 'egpu_vram_total_mb', 'egpu_watt', 'egpu_temp',
                      'gaming_pc_watt', 'nvidia_alive', 'nvidia_kv_pct', 'nvidia_kv_tokens',
                      'nvidia_decode_tps', 'nvidia_prompt_tps', 'nvidia_requests_busy',
                      'nvidia_draft_acc', 'nvidia_ctx_total', 'nvidia_recent', 'brain'];

foreach ($ingestIds as $did => $d) {
    if ($serverId !== null && $serverId !== $did) continue;
    $st = $pdo->prepare('SELECT ts, metrics FROM device_metrics WHERE device_id = ? ORDER BY ts DESC LIMIT 1');
    $st->execute([$did]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $latestM = $row ? json_decode($row['metrics'], true) : null;
    // Whitelist: nur erlaubte Keys übernehmen
    if ($latestM !== null) {
        $latestM = array_intersect_key($latestM, array_flip($allowedIngestKeys));
    }
    $st2 = $pdo->prepare('SELECT ts, metrics FROM device_metrics WHERE device_id = ? AND ts >= ? ORDER BY ts ASC');
    $st2->execute([$did, $cutoff]);
    $series = [];
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $m = json_decode($r['metrics'], true) ?: [];
        // Whitelist: nur erlaubte Keys übernehmen
        $m = array_intersect_key($m, array_flip($allowedIngestKeys));
        $series[] = array_merge(['ts' => (int)$r['ts']], $m);
    }
    $servers[$did] = [
        'id'     => $did,
        'name'   => $d['name'] !== '' ? $d['name'] : $did,
        'host'   => $did,
        'os'     => $d['os'],
        'icon'   => '',
        'color'  => '#76b900',
        'ingest' => true,
        'latest' => $latestM !== null ? array_merge(['ts' => (int)$row['ts']], $latestM) : null,
        'series' => $series,
    ];
}

// ── Ollama Request Log ───────────────────────────────────────────────────
// SICHERHEIT: IPs nur für Session-Nutzer (nicht für API-Key/Gast-PIN)
$reqStmt = $pdo->prepare("
    SELECT ts, ip, method, endpoint, duration_ms, status
    FROM   requests
    WHERE  ts >= :cutoff
    ORDER BY ts ASC
");
$reqStmt->execute([':cutoff' => $cutoff]);
$requestsRaw = $reqStmt->fetchAll();

// IPs nur für Browser-Session zeigen, nicht für Geräte-Schlüssel
$showIPs = (mm_api_access() === 'session');
$requests = array_map(fn($r) => [
    'ts'          => (int)    $r['ts'],
    'ip'          => $showIPs ? $r['ip'] : null,
    'method'      =>          $r['method'],
    'endpoint'    =>          $r['endpoint'],
    'duration_ms' => (float)  $r['duration_ms'],
    'status'      => (int)    $r['status'],
], $requestsRaw);

echo json_encode([
    'range_hours' => $hours,
    'now'         => time(),
    'servers'     => $servers,
    'hosts'       => $hosts,  // legacy compat
    'requests'    => $requests,
], JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP);
