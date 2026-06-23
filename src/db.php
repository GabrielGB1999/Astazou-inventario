<?php
// Conexión a SQLite y creación/migración del esquema.
// La base vive FUERA del código, en /data (volumen Docker).

define('DB_PATH', getenv('DB_PATH') ?: '/data/inventario.db');
define('FOTOS_DIR', getenv('FOTOS_DIR') ?: '/data/fotos');

function db() {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . DB_PATH);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
    }
    return $pdo;
}

function init_db() {
    if (!is_dir(FOTOS_DIR)) { @mkdir(FOTOS_DIR, 0775, true); }
    $pdo = db();

    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (clave TEXT PRIMARY KEY, valor TEXT)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
        id INTEGER PRIMARY KEY,
        usuario TEXT UNIQUE NOT NULL,
        nombre TEXT NOT NULL,
        pass_hash TEXT NOT NULL,
        rol TEXT NOT NULL DEFAULT 'alumno_carga',
        creado_por INTEGER
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS capitulos (
        id INTEGER PRIMARY KEY, num TEXT UNIQUE NOT NULL, nombre TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS secciones (
        id INTEGER PRIMARY KEY, codigo TEXT UNIQUE NOT NULL, nombre TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS estanterias (
        id INTEGER PRIMARY KEY, nombre TEXT UNIQUE NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS motores (
        id INTEGER PRIMARY KEY, nombre TEXT UNIQUE NOT NULL)");

    $pdo->exec("CREATE TABLE IF NOT EXISTS piezas (
        id INTEGER PRIMARY KEY,
        uid TEXT UNIQUE,
        designacion TEXT NOT NULL, num_parte TEXT,
        seccion TEXT, figura TEXT, pagina TEXT,
        ubic_tipo TEXT DEFAULT 'estanteria',
        estanteria TEXT, estante TEXT, caja TEXT, ubic_motor TEXT,
        cantidad INTEGER DEFAULT 1, estado TEXT, motor TEXT, observaciones TEXT,
        foto TEXT,
        cargado_por TEXT, cargado_fecha TEXT,
        editado_por TEXT, editado_fecha TEXT
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_seccion ON piezas(seccion)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_np ON piezas(num_parte)");

    // historial real de acciones (cargó / editó / movió / eliminó)
    $pdo->exec("CREATE TABLE IF NOT EXISTS movimientos (
        id INTEGER PRIMARY KEY,
        pieza_id INTEGER,
        designacion TEXT,
        accion TEXT,
        quien TEXT,
        cuando TEXT,
        detalle TEXT
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mov_pieza ON movimientos(pieza_id)");

    // ¿Ya migramos antes? La marca evita que la migración vuelva a tocar roles nuevos.
    $ver = $pdo->query("SELECT valor FROM meta WHERE clave='schema'")->fetch();
    if (!$ver) {
        migrar_v1($pdo);
        $pdo->prepare("INSERT OR REPLACE INTO meta (clave,valor) VALUES ('schema','3')")->execute();
    } else {
        migrar_v3($pdo, $ver['valor']);
    }

    $n = $pdo->query("SELECT COUNT(*) c FROM usuarios")->fetch()['c'];
    if ($n == 0) { seed($pdo); }

    // semilla de motores la primera vez
    $nm = $pdo->query("SELECT COUNT(*) c FROM motores")->fetch()['c'];
    if ($nm == 0) {
        $s = $pdo->prepare("INSERT OR IGNORE INTO motores (nombre) VALUES (?)");
        foreach (['Banco de pruebas','Motor didáctico (armado/desarmado)'] as $m) { $s->execute([$m]); }
    }
}

// Migración de v2 (5 roles) a v3 (ubicación unificada + motores + movimientos)
function migrar_v3($pdo, $verActual) {
    if ((int)$verActual >= 3) return;
    $colsP = array_column($pdo->query("PRAGMA table_info(piezas)")->fetchAll(), 'name');
    foreach ([['ubic_tipo','TEXT'],['ubic_motor','TEXT']] as $c) {
        if (!in_array($c[0], $colsP)) { try { $pdo->exec("ALTER TABLE piezas ADD COLUMN {$c[0]} {$c[1]}"); } catch (Exception $e) {} }
    }
    // las piezas viejas que tenían "motor" (destino) pasan a ubicación: si estaba en estantería, queda estantería;
    // si no tenía estantería pero sí motor/destino tipo banco, lo tomamos como ubicación motor.
    try {
        $pdo->exec("UPDATE piezas SET ubic_tipo='estanteria' WHERE ubic_tipo IS NULL OR ubic_tipo=''");
    } catch (Exception $e) {}
    $pdo->prepare("INSERT OR REPLACE INTO meta (clave,valor) VALUES ('schema','3')")->execute();
}

// Agrega columnas nuevas si la base venía de la primera versión.
// IMPORTANTE: solo toca roles ANTIGUOS ('docente'/'alumno'); nunca pisa los nuevos.
function migrar_v1($pdo) {
    $cols = array_column($pdo->query("PRAGMA table_info(usuarios)")->fetchAll(), 'name');
    if (!in_array('creado_por', $cols)) {
        try { $pdo->exec("ALTER TABLE usuarios ADD COLUMN creado_por INTEGER"); } catch (Exception $e) {}
    }
    $colsP = array_column($pdo->query("PRAGMA table_info(piezas)")->fetchAll(), 'name');
    foreach (['cargado_fecha','editado_fecha'] as $c) {
        if (!in_array($c, $colsP)) { try { $pdo->exec("ALTER TABLE piezas ADD COLUMN $c TEXT"); } catch (Exception $e) {} }
    }
    // ¿Hay roles antiguos? Solo entonces migramos, una única vez.
    $viejos = $pdo->query("SELECT COUNT(*) c FROM usuarios WHERE rol IN ('docente','alumno')")->fetch()['c'];
    if ($viejos > 0) {
        try {
            // el docente más antiguo pasa a principal; los demás docentes viejos quedan como docente
            $primer = $pdo->query("SELECT MIN(id) m FROM usuarios WHERE rol='docente'")->fetch()['m'];
            if ($primer) $pdo->prepare("UPDATE usuarios SET rol='docente_principal' WHERE id=?")->execute([$primer]);
            $pdo->exec("UPDATE usuarios SET rol='docente' WHERE rol='docente'"); // los que quedaron 'docente' siguen 'docente'
            $pdo->exec("UPDATE usuarios SET rol='alumno_carga' WHERE rol='alumno'");
        } catch (Exception $e) {}
    }
}

function seed($pdo) {
    $stmt = $pdo->prepare("INSERT INTO usuarios (usuario,nombre,pass_hash,rol,creado_por) VALUES (?,?,?,?,NULL)");
    $stmt->execute(['fran', 'Fran', password_hash('cambiar123', PASSWORD_DEFAULT), 'docente_principal']);

    $caps = [['00','Generalidades'],['26','Protección contra incendios'],['61','Hélices'],
        ['71','Grupo propulsor'],['72','Motor'],['73','Combustible'],['74','Encendido'],
        ['75','Aire'],['76','Mandos'],['77','Control del motor'],['78','Escape'],
        ['80','Arranque'],['82','Inyección de agua']];
    $s = $pdo->prepare("INSERT INTO capitulos (num,nombre) VALUES (?,?)");
    foreach ($caps as $c) { $s->execute($c); }

    $secs = [['72-11','Entrada de aire / Difusor'],['72-21','Compresor'],['72-31','Cámara de combustión'],
        ['72-41','Turbina'],['72-51','Reductor'],['72-61','Cárteres y rodamientos'],
        ['73-11','Bomba de combustible'],['73-21','Distribución de combustible'],
        ['61-21','Hélice — Mandos'],['80-11','Arrancador']];
    $s = $pdo->prepare("INSERT INTO secciones (codigo,nombre) VALUES (?,?)");
    foreach ($secs as $x) { $s->execute($x); }

    $s = $pdo->prepare("INSERT INTO estanterias (nombre) VALUES (?)");
    foreach (['Estantería 1','Estantería 2','Estantería 3'] as $e) { $s->execute([$e]); }
}
