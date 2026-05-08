<?php
/**
 * Dashboard de Telemetría
 * Base de datos: telemetria
 * Tablas: pais, provincia, localidad, estacion, sensor, unidad, estacion_sensor, medicion
 *
 * CONFIGURACIÓN DE BASE DE DATOS — Ajustar según entorno:
 */
$DB_HOST = 'localhost';
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'telemetria';
$DB_PORT = 3306;
 
/* ── Conexión ─────────────────────────────────────────────────────────────── */
$pdo = null;
$db_error = null;
try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};port={$DB_PORT};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER, $DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (PDOException $e) {
    $db_error = $e->getMessage();
}
 
/* ── Parámetros GET ───────────────────────────────────────────────────────── */
$search  = trim($_GET['search']  ?? '');
$sort    = $_GET['sort']    ?? 'pais';
$dir     = ($_GET['dir']    ?? 'asc') === 'desc' ? 'desc' : 'asc';
$filter_unidad = $_GET['unidad'] ?? '';
 
/* ── Consulta principal: tabla jerarquizada ──────────────────────────────── */
$data = [];
$unidades = [];
if ($pdo) {
    /* Unidades para filtro */
    $unidades = $pdo->query("SELECT id, nombre FROM unidad ORDER BY nombre")->fetchAll();
 
    /* Columnas ordenables permitidas */
    $sortable = ['pais','provincia','localidad','estacion','sensor','unidad','valor','fechaHora'];
    $sort_col = in_array($sort, $sortable) ? $sort : 'pais';
 
    $sql = "
        SELECT
            p.nombre        AS pais,
            pr.nombre       AS provincia,
            l.nombre        AS localidad,
            e.nombre        AS estacion,
            e.lat, e.long,
            s.nombre        AS sensor,
            u.nombre        AS unidad,
            u.id            AS unidad_id,
            m.valor,
            m.fechaHora
        FROM estacion e
        JOIN localidad l    ON e.localidad_id  = l.id
        JOIN provincia pr   ON l.provincia_id  = pr.id
        JOIN pais p         ON pr.pais_id      = p.id
        LEFT JOIN estacion_sensor es ON es.estacion_id = e.id
        LEFT JOIN sensor s  ON es.sensor_id    = s.id
        LEFT JOIN unidad u  ON s.unidad_id     = u.id
        LEFT JOIN (
            SELECT estacion_sensor_id, valor, fechaHora
            FROM medicion m1
            WHERE fechaHora = (
                SELECT MAX(m2.fechaHora)
                FROM medicion m2
                WHERE m2.estacion_sensor_id = m1.estacion_sensor_id
            )
        ) m ON m.estacion_sensor_id = es.id
        WHERE 1=1
    ";
    $params = [];
 
    if ($search !== '') {
        $sql .= " AND (p.nombre LIKE :s OR pr.nombre LIKE :s OR l.nombre LIKE :s
                    OR e.nombre LIKE :s OR s.nombre LIKE :s OR u.nombre LIKE :s)";
        $params[':s'] = "%{$search}%";
    }
    if ($filter_unidad !== '') {
        $sql .= " AND u.id = :uid";
        $params[':uid'] = $filter_unidad;
    }
 
    $sql .= " ORDER BY {$sort_col} {$dir}";
 
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll();
 
    /* Sensores en localidades que empiezan con "V" */
    $v_stmt = $pdo->query("
        SELECT DISTINCT
            l.nombre  AS localidad,
            e.nombre  AS estacion,
            s.nombre  AS sensor,
            u.nombre  AS unidad
        FROM localidad l
        JOIN estacion e       ON e.localidad_id = l.id
        JOIN estacion_sensor es ON es.estacion_id = e.id
        JOIN sensor s         ON es.sensor_id = s.id
        JOIN unidad u         ON s.unidad_id = u.id
        WHERE l.nombre LIKE 'V%'
        ORDER BY l.nombre, e.nombre, s.nombre
    ");
    $v_sensors = $v_stmt->fetchAll();
}
 
/* ── Helpers ──────────────────────────────────────────────────────────────── */
function sortLink($col, $label, $sort, $dir, $search, $filter_unidad) {
    $ndDir = ($sort === $col && $dir === 'asc') ? 'desc' : 'asc';
    $arrow = '';
    if ($sort === $col) $arrow = $dir === 'asc' ? ' ▲' : ' ▼';
    $q = http_build_query(['search'=>$search,'sort'=>$col,'dir'=>$ndDir,'unidad'=>$filter_unidad]);
    return "<a href='?{$q}' class='sort-link'>" . htmlspecialchars($label) . $arrow . "</a>";
}
function he($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard Telemetría</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"/>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<style>
:root {
    --bg:       #0d0f14;
    --surface:  #151821;
    --card:     #1c2030;
    --border:   #252a3a;
    --accent:   #3b82f6;
    --accent2:  #10b981;
    --accent3:  #f59e0b;
    --muted:    #4b5563;
    --text:     #e2e8f0;
    --text-dim: #94a3b8;
    --danger:   #ef4444;
    --radius:   12px;
    --shadow:   0 4px 24px rgba(0,0,0,.45);
}
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
 
body {
    background: var(--bg);
    color: var(--text);
    font-family: 'Space Grotesk', sans-serif;
    font-size: 14px;
    min-height: 100vh;
    padding-bottom: 48px;
}
 
/* ── Header ── */
.header {
    background: linear-gradient(135deg, #0f1629 0%, #1a2040 50%, #0d1a30 100%);
    border-bottom: 1px solid var(--border);
    padding: 20px 32px;
    display: flex;
    align-items: center;
    gap: 16px;
    position: sticky;
    top: 0;
    z-index: 100;
    backdrop-filter: blur(12px);
}
.header-icon {
    width: 42px; height: 42px;
    background: linear-gradient(135deg, var(--accent), #6366f1);
    border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 20px;
    flex-shrink: 0;
}
.header-title { font-size: 22px; font-weight: 700; letter-spacing: -.5px; }
.header-sub   { font-size: 12px; color: var(--text-dim); margin-top: 1px; }
.header-right { margin-left: auto; display: flex; align-items: center; gap: 10px; }
.badge {
    background: rgba(59,130,246,.15);
    border: 1px solid rgba(59,130,246,.3);
    color: var(--accent);
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    font-family: 'JetBrains Mono', monospace;
}
 
/* ── Main Layout ── */
.main { padding: 24px 32px; }
.section-label {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    color: var(--text-dim);
    margin-bottom: 12px;
}
 
/* ── Controls Bar ── */
.controls {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 16px 20px;
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
    margin-bottom: 24px;
}
.search-wrap {
    position: relative;
    flex: 1;
    min-width: 200px;
}
.search-wrap::before {
    content: '⌕';
    position: absolute;
    left: 12px; top: 50%;
    transform: translateY(-50%);
    color: var(--muted);
    font-size: 18px;
    pointer-events: none;
}
.search-input {
    width: 100%;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 8px;
    color: var(--text);
    padding: 9px 12px 9px 38px;
    font-family: inherit;
    font-size: 14px;
    outline: none;
    transition: border-color .2s;
}
.search-input:focus { border-color: var(--accent); }
.search-input::placeholder { color: var(--muted); }
 
select.filter-select {
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 8px;
    color: var(--text);
    padding: 9px 14px;
    font-family: inherit;
    font-size: 14px;
    outline: none;
    cursor: pointer;
    transition: border-color .2s;
}
select.filter-select:focus { border-color: var(--accent); }
 
.btn {
    background: var(--accent);
    color: #fff;
    border: none;
    border-radius: 8px;
    padding: 9px 18px;
    font-family: inherit;
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    transition: background .2s, transform .1s;
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.btn:hover  { background: #2563eb; }
.btn:active { transform: scale(.97); }
.btn-ghost {
    background: transparent;
    border: 1px solid var(--border);
    color: var(--text-dim);
}
.btn-ghost:hover { background: var(--surface); border-color: var(--muted); color: var(--text); }
 
/* ── Map ── */
.map-card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    margin-bottom: 24px;
    box-shadow: var(--shadow);
}
.map-header {
    padding: 14px 20px;
    display: flex;
    align-items: center;
    gap: 10px;
    border-bottom: 1px solid var(--border);
    background: var(--surface);
}
.map-header-icon { font-size: 18px; }
.map-title { font-weight: 600; font-size: 15px; }
#map { height: 400px; }
 
/* ── Table ── */
.table-card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    box-shadow: var(--shadow);
    margin-bottom: 24px;
}
.table-header {
    padding: 14px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    border-bottom: 1px solid var(--border);
    background: var(--surface);
}
.table-wrap { overflow-x: auto; }
table { width: 100%; border-collapse: collapse; }
thead th {
    background: rgba(255,255,255,.03);
    padding: 10px 16px;
    text-align: left;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1px;
    text-transform: uppercase;
    color: var(--text-dim);
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
    position: sticky;
    top: 0;
}
.sort-link {
    color: var(--text-dim);
    text-decoration: none;
    display: flex;
    align-items: center;
    gap: 4px;
    transition: color .15s;
}
.sort-link:hover { color: var(--accent); }
tbody tr {
    border-bottom: 1px solid var(--border);
    transition: background .15s;
}
tbody tr:last-child { border-bottom: none; }
tbody tr:hover { background: rgba(59,130,246,.05); }
tbody td {
    padding: 10px 16px;
    color: var(--text);
    vertical-align: middle;
    white-space: nowrap;
}
.td-dim   { color: var(--text-dim); font-size: 12px; }
.td-mono  { font-family: 'JetBrains Mono', monospace; font-size: 13px; }
.pill {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
}
.pill-blue   { background: rgba(59,130,246,.15); color: #60a5fa; border: 1px solid rgba(59,130,246,.2); }
.pill-green  { background: rgba(16,185,129,.15); color: #34d399; border: 1px solid rgba(16,185,129,.2); }
.pill-amber  { background: rgba(245,158,11,.15); color: #fcd34d; border: 1px solid rgba(245,158,11,.2); }
.pill-purple { background: rgba(167,139,250,.15); color: #c4b5fd; border: 1px solid rgba(167,139,250,.2); }
 
/* ── V-sensors section ── */
.v-card {
    background: var(--card);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
    box-shadow: var(--shadow);
}
.v-header {
    padding: 14px 20px;
    display: flex;
    align-items: center;
    gap: 10px;
    border-bottom: 1px solid var(--border);
    background: linear-gradient(90deg, rgba(16,185,129,.1), transparent);
}
.v-title { font-weight: 600; font-size: 15px; }
.v-subtitle { font-size: 12px; color: var(--text-dim); margin-top: 2px; }
 
/* ── Error banner ── */
.error-banner {
    background: rgba(239,68,68,.1);
    border: 1px solid rgba(239,68,68,.3);
    border-radius: var(--radius);
    padding: 16px 20px;
    color: #fca5a5;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 24px;
}
.empty-row td {
    text-align: center;
    padding: 32px;
    color: var(--text-dim);
}
 
/* ── Responsive ── */
@media (max-width: 768px) {
    .main { padding: 16px; }
    .header { padding: 14px 16px; }
    .controls { flex-direction: column; }
    .search-wrap { min-width: 100%; }
    #map { height: 280px; }
}
</style>
</head>
<body>
 
<!-- ═══ HEADER ═══ -->
<div class="header">
    <div class="header-icon">📡</div>
    <div>
        <div class="header-title">Dashboard Telemetría</div>
        <div class="header-sub">Sistema de monitoreo de estaciones y sensores</div>
    </div>
    <div class="header-right">
        <span class="badge">DB: <?= he($DB_NAME) ?></span>
        <?php if (!$pdo): ?>
            <span class="badge" style="background:rgba(239,68,68,.15);border-color:rgba(239,68,68,.3);color:#fca5a5;">⚠ Sin conexión</span>
        <?php else: ?>
            <span class="badge" style="background:rgba(16,185,129,.15);border-color:rgba(16,185,129,.3);color:#34d399;">● Conectado</span>
        <?php endif; ?>
    </div>
</div>
 
<div class="main">
 
<?php if ($db_error): ?>
<div class="error-banner">
    <span style="font-size:20px">⚠️</span>
    <div>
        <strong>Error de conexión a la base de datos</strong>
        <div style="margin-top:4px;font-size:12px;font-family:'JetBrains Mono',monospace;"><?= he($db_error) ?></div>
        <div style="margin-top:8px;font-size:12px;color:#94a3b8;">
            Edite las variables $DB_HOST, $DB_USER, $DB_PASS al inicio del archivo.
        </div>
    </div>
</div>
<?php endif; ?>
 
<!-- ═══ BARRA DE CONTROLES ═══ -->
<div class="section-label">🔍 Búsqueda y Filtros</div>
<form method="GET" class="controls">
    <div class="search-wrap">
        <input type="text" name="search" value="<?= he($search) ?>"
               class="search-input"
               placeholder="Buscar por país, provincia, localidad, estación, sensor...">
    </div>
 
    <select name="unidad" class="filter-select">
        <option value="">Todas las unidades</option>
        <?php foreach ($unidades as $u): ?>
            <option value="<?= he($u['id']) ?>" <?= $filter_unidad == $u['id'] ? 'selected' : '' ?>>
                <?= he($u['nombre']) ?>
            </option>
        <?php endforeach; ?>
    </select>
 
    <input type="hidden" name="sort" value="<?= he($sort) ?>">
    <input type="hidden" name="dir"  value="<?= he($dir)  ?>">
 
    <button type="submit" class="btn">🔎 Filtrar</button>
    <a href="?" class="btn btn-ghost">↺ Limpiar</a>
</form>
 
<!-- ═══ MAPA ═══ -->
<div class="section-label">🗺 Mapa de Estaciones</div>
<div class="map-card">
    <div class="map-header">
        <span class="map-header-icon">📍</span>
        <span class="map-title">Ubicación geográfica de estaciones</span>
        <span class="badge" style="margin-left:auto"><?= count($data) ?> registros</span>
    </div>
    <div id="map"></div>
</div>
 
<!-- ═══ TABLA PRINCIPAL ═══ -->
<div class="section-label">📊 Tabla de Datos — País › Provincia › Localidad › Estación › Sensor</div>
<div class="table-card">
    <div class="table-header">
        <span style="font-weight:600">Registro completo de mediciones</span>
        <span class="badge"><?= count($data) ?> filas</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th><?= sortLink('pais',      'País',        $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('provincia',  'Provincia',   $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('localidad',  'Localidad',   $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('estacion',   'Estación',    $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('sensor',     'Sensor',      $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('unidad',     'Unidad',      $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('valor',      'Valor',       $sort, $dir, $search, $filter_unidad) ?></th>
                    <th><?= sortLink('fechaHora',  'Última Med.', $sort, $dir, $search, $filter_unidad) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($data)): ?>
                <tr class="empty-row"><td colspan="8">Sin resultados para los filtros aplicados.</td></tr>
            <?php else: ?>
                <?php foreach ($data as $row): ?>
                <?php
                    // Color de pill según unidad
                    $nombre_u = $row['unidad'] ?? '';
                    $pill_class = 'pill-blue';
                    if (stripos($nombre_u, 'Amper') !== false) $pill_class = 'pill-amber';
                    elseif (stripos($nombre_u, 'Watt') !== false || stripos($nombre_u, 'Vati') !== false) $pill_class = 'pill-purple';
                    elseif (stripos($nombre_u, 'Volt') !== false) $pill_class = 'pill-green';
                ?>
                <tr>
                    <td><?= he($row['pais']) ?></td>
                    <td class="td-dim"><?= he($row['provincia']) ?></td>
                    <td>
                        <?php if (stripos((string)$row['localidad'], 'V') === 0): ?>
                            <span class="pill pill-green"><?= he($row['localidad']) ?></span>
                        <?php else: ?>
                            <?= he($row['localidad']) ?>
                        <?php endif; ?>
                    </td>
                    <td><?= he($row['estacion']) ?></td>
                    <td class="td-dim"><?= he($row['sensor'] ?? '—') ?></td>
                    <td>
                        <?php if ($row['unidad']): ?>
                            <span class="pill <?= $pill_class ?>"><?= he($row['unidad']) ?></span>
                        <?php else: ?>
                            <span class="td-dim">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="td-mono">
                        <?= $row['valor'] !== null ? he(number_format((float)$row['valor'], 2)) : '<span class="td-dim">—</span>' ?>
                    </td>
                    <td class="td-dim td-mono" style="font-size:12px">
                        <?= $row['fechaHora'] ? he($row['fechaHora']) : '—' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
 
<!-- ═══ SENSORES EN LOCALIDADES "V" ═══ -->
<div class="section-label">📍 Sensores en Localidades que comienzan con "V"</div>
<div class="v-card">
    <div class="v-header">
        <span style="font-size:18px">🏙️</span>
        <div>
            <div class="v-title">Listado de Sensores — Localidades "V"</div>
            <div class="v-subtitle">Villa Ballester · Villa Gesell · Vicente López · Venado Tuerto · Viedma · etc.</div>
        </div>
        <span class="badge" style="margin-left:auto"><?= count($v_sensors ?? []) ?> sensores</span>
    </div>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Localidad</th>
                    <th>Estación</th>
                    <th>Sensor</th>
                    <th>Unidad de medida</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($v_sensors)): ?>
                <tr class="empty-row"><td colspan="4">No se encontraron sensores en localidades "V".</td></tr>
            <?php else: ?>
                <?php foreach ($v_sensors as $vs): ?>
                <tr>
                    <td><span class="pill pill-green"><?= he($vs['localidad']) ?></span></td>
                    <td><?= he($vs['estacion']) ?></td>
                    <td class="td-dim"><?= he($vs['sensor']) ?></td>
                    <td>
                        <?php
                        $pu = 'pill-blue';
                        if (stripos($vs['unidad'], 'Amper') !== false) $pu = 'pill-amber';
                        elseif (stripos($vs['unidad'], 'Watt') !== false || stripos($vs['unidad'], 'Vati') !== false) $pu = 'pill-purple';
                        elseif (stripos($vs['unidad'], 'Volt') !== false) $pu = 'pill-green';
                        ?>
                        <span class="pill <?= $pu ?>"><?= he($vs['unidad']) ?></span>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
 
</div><!-- /main -->
 
<!-- ═══ LEAFLET MAP INIT ═══ -->
<script>
(function() {
    // Datos de estaciones desde PHP (lat/long + info)
    const stations = <?php
        $mapStations = [];
        $seen = [];
        foreach ($data as $row) {
            $key = $row['estacion'];
            if (!isset($seen[$key]) && $row['lat'] && $row['long']) {
                $seen[$key] = true;
                $mapStations[] = [
                    'name'      => $row['estacion'],
                    'lat'       => (float)$row['lat'],
                    'lng'       => (float)$row['long'],
                    'localidad' => $row['localidad'],
                    'provincia' => $row['provincia'],
                    'sensor'    => $row['sensor'] ?? '',
                    'unidad'    => $row['unidad'] ?? '',
                    'valor'     => $row['valor'],
                ];
            }
        }
        echo json_encode($mapStations, JSON_UNESCAPED_UNICODE);
    ?>;
 
    // Fallback demo si no hay datos de DB
    const fallback = [
        {name:'Estación Ballester Centro',lat:-34.5495,lng:-58.555,localidad:'Villa Ballester',provincia:'Buenos Aires',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:236.98},
        {name:'Estación Central CABA',lat:-34.6037,lng:-58.3816,localidad:'CABA',provincia:'CABA',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:234.99},
        {name:'Nodo Villa Gesell Sur',lat:-37.2639,lng:-56.9731,localidad:'Villa Gesell',provincia:'Buenos Aires',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:233.27},
        {name:'Planta Vicente López',lat:-34.5295,lng:-58.4839,localidad:'Vicente López',provincia:'Buenos Aires',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:221.20},
        {name:'Estación Venado Tuerto',lat:-33.7458,lng:-61.9688,localidad:'Venado Tuerto',provincia:'Santa Fe',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:224.00},
        {name:'Central Viedma',lat:-40.8135,lng:-62.9965,localidad:'Viedma',provincia:'Río Negro',sensor:'Sensor de Tensión AC',unidad:'Voltios (V)',valor:235.06},
        {name:'Parque Solar Mendoza',lat:-32.8895,lng:-68.8458,localidad:'Mendoza Capital',provincia:'Mendoza',sensor:'',unidad:'',valor:null},
        {name:'Nodo Salta Centro',lat:-24.7821,lng:-65.4232,localidad:'Salta Capital',provincia:'Salta',sensor:'',unidad:'',valor:null},
    ];
 
    const pts = stations.length ? stations : fallback;
 
    const map = L.map('map', { zoomControl: true });
 
    L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png', {
        attribution: '©OpenStreetMap, ©CartoDB',
        subdomains: 'abcd',
        maxZoom: 18
    }).addTo(map);
 
    const bounds = [];
    pts.forEach(st => {
        const color = st.localidad && st.localidad.startsWith('V') ? '#10b981' : '#3b82f6';
        const marker = L.circleMarker([st.lat, st.lng], {
            radius: 9,
            fillColor: color,
            color: '#fff',
            weight: 2,
            opacity: 1,
            fillOpacity: 0.85
        }).addTo(map);
 
        const valorTxt = st.valor !== null && st.valor !== undefined
            ? `<br><b style="color:#34d399">${parseFloat(st.valor).toFixed(2)}</b> ${st.unidad}`
            : '<br><span style="color:#6b7280">Sin medición</span>';
 
        marker.bindPopup(`
            <div style="font-family:'Space Grotesk',sans-serif;min-width:200px">
                <div style="font-weight:700;font-size:14px;margin-bottom:6px;color:#1d4ed8">${st.name}</div>
                <div style="color:#374151;font-size:12px">
                    📍 ${st.localidad} · ${st.provincia}
                    ${st.sensor ? `<br>🔌 ${st.sensor}${valorTxt}` : ''}
                    <br><span style="color:#9ca3af">Lat: ${st.lat} | Lng: ${st.lng}</span>
                </div>
            </div>
        `, { maxWidth: 260 });
 
        bounds.push([st.lat, st.lng]);
    });
 
    if (bounds.length) {
        map.fitBounds(bounds, { padding: [40, 40] });
    } else {
        map.setView([-35, -63], 5);
    }
})();
</script>
 
</body>
</html>