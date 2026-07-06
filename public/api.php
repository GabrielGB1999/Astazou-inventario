<?php
require __DIR__ . '/../src/db.php';
init_db();

// Margen para fotos grandes (además de lo que fija el Dockerfile)
@set_time_limit(60);
@ini_set('max_execution_time', '60');

session_start();
header('Content-Type: application/json; charset=utf-8');

function out($d,$c=200){ http_response_code($c); echo json_encode($d); exit; }
function body(){ return json_decode(file_get_contents('php://input'), true) ?: []; }
function user(){ return $_SESSION['user'] ?? null; }

/* ---- capacidades por rol ---- */
function rol(){ $u=user(); return $u['rol'] ?? null; }
function puede_cargar(){ return user() !== null; }
function puede_editar(){ return in_array(rol(), ['docente_principal','docente','alumno_lider']); }
function puede_eliminar(){ return in_array(rol(), ['docente_principal','docente']); }
function puede_secciones(){ return in_array(rol(), ['docente_principal','docente','alumno_lider']); }
function puede_capitulos(){ return in_array(rol(), ['docente_principal','docente']); }
function gestiona_cuentas(){ return in_array(rol(), ['docente_principal','docente']); }
function ve_actividad(){ return in_array(rol(), ['docente_principal','docente']); }

function req_login(){ if(!user()) out(['error'=>'No autenticado'],401); }
function req_cap($ok,$msg){ if(!$ok) out(['error'=>$msg],403); }

$a = $_GET['a'] ?? '';
$pdo = db();

switch ($a) {

case 'login': {
    $b=body(); $u=strtolower(trim($b['usuario']??''));
    $st=$pdo->prepare("SELECT * FROM usuarios WHERE usuario=?"); $st->execute([$u]); $r=$st->fetch();
    if(!$r || !password_verify($b['clave']??'', $r['pass_hash'])) out(['error'=>'Usuario o clave incorrectos'],401);
    $_SESSION['user']=['id'=>$r['id'],'usuario'=>$r['usuario'],'nombre'=>$r['nombre'],'rol'=>$r['rol']];
    out(['ok'=>true,'user'=>$_SESSION['user']]);
}
case 'logout': { session_destroy(); out(['ok'=>true]); }
case 'me': { out(['user'=>user()]); }

case 'catalogos': {
    out([
        'capitulos'=>$pdo->query("SELECT num,nombre FROM capitulos ORDER BY num")->fetchAll(),
        'secciones'=>$pdo->query("SELECT codigo,nombre FROM secciones ORDER BY codigo")->fetchAll(),
        'estanterias'=>array_column($pdo->query("SELECT nombre FROM estanterias ORDER BY nombre")->fetchAll(),'nombre'),
        'motores'=>array_column($pdo->query("SELECT nombre FROM motores ORDER BY nombre")->fetchAll(),'nombre'),
        'estados'=>['Servible','Nuevo','A revisar','No servible'],
    ]);
}

case 'piezas': { out(['piezas'=>$pdo->query("SELECT * FROM piezas ORDER BY id DESC")->fetchAll()]); }

case 'historial_pieza': {
    $id=(int)($_GET['id']??0);
    $st=$pdo->prepare("SELECT accion,quien,cuando,detalle FROM movimientos WHERE pieza_id=? ORDER BY id DESC");
    $st->execute([$id]);
    out(['historial'=>$st->fetchAll()]);
}

case 'guardar_pieza': {
    req_login();
    $b=body();
    if(trim($b['designacion']??'')==='') out(['error'=>'Falta la designación'],422);
    $u=user(); $ahora=date('d/m/Y H:i');
    $tipo = ($b['ubic_tipo']??'estanteria')==='motor' ? 'motor' : 'estanteria';
    $est  = $tipo==='estanteria' ? ($b['estanteria']??'') : '';
    $este = $tipo==='estanteria' ? ($b['estante']??'') : '';
    $caja = $tipo==='estanteria' ? ($b['caja']??'') : '';
    $mot  = $tipo==='motor' ? ($b['ubic_motor']??'') : '';

    $foto=$b['foto_actual']??null;
    if(!empty($b['foto_base64'])){ $g=guardar_foto($b['foto_base64']); if($g)$foto=$g; }

    if(!empty($b['id'])){
        req_cap(puede_editar(),'Tu cuenta no puede editar piezas');
        $st=$pdo->prepare("UPDATE piezas SET designacion=?,num_parte=?,seccion=?,figura=?,pagina=?,
            ubic_tipo=?,estanteria=?,estante=?,caja=?,ubic_motor=?,cantidad=?,estado=?,observaciones=?,foto=?,
            editado_por=?,editado_fecha=? WHERE id=?");
        $st->execute([$b['designacion'],$b['num_parte'],$b['seccion'],$b['figura'],$b['pagina'],
            $tipo,$est,$este,$caja,$mot,$b['cantidad'],$b['estado'],
            $b['observaciones'],$foto,$u['nombre'],$ahora,$b['id']]);
        log_mov($pdo,$b['id'],$b['designacion'],'Editó',$u['nombre'],$ahora,'');
        out(['ok'=>true]);
    } else {
        $uid=$b['uid']??bin2hex(random_bytes(8));
        $st=$pdo->prepare("INSERT INTO piezas (uid,designacion,num_parte,seccion,figura,pagina,
            ubic_tipo,estanteria,estante,caja,ubic_motor,cantidad,estado,observaciones,foto,cargado_por,cargado_fecha)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(uid) DO NOTHING");
        $st->execute([$uid,$b['designacion'],$b['num_parte'],$b['seccion'],$b['figura'],$b['pagina'],
            $tipo,$est,$este,$caja,$mot,$b['cantidad'],$b['estado'],
            $b['observaciones'],$foto,$u['nombre'],$ahora]);
        $nid=$pdo->lastInsertId();
        log_mov($pdo,$nid,$b['designacion'],'Cargó',$u['nombre'],$ahora,'');
        out(['ok'=>true,'uid'=>$uid]);
    }
}
case 'borrar_pieza': {
    req_cap(puede_eliminar(),'Solo un docente puede eliminar piezas');
    $b=body(); $u=user();
    $st=$pdo->prepare("SELECT foto,designacion FROM piezas WHERE id=?"); $st->execute([$b['id']]); $r=$st->fetch();
    if($r && $r['foto']) @unlink(FOTOS_DIR.'/'.$r['foto']);
    $pdo->prepare("DELETE FROM piezas WHERE id=?")->execute([$b['id']]);
    log_mov($pdo,$b['id'],$r['designacion']??'','Eliminó',$u['nombre'],date('d/m/Y H:i'),'');
    out(['ok'=>true]);
}

/* mover una o varias piezas a una nueva ubicación */
case 'mover_piezas': {
    req_cap(puede_editar(),'Tu cuenta no puede mover piezas');
    $b=body(); $u=user(); $ahora=date('d/m/Y H:i');
    $ids=$b['ids']??[];
    $tipo=($b['ubic_tipo']??'estanteria')==='motor'?'motor':'estanteria';
    if(!is_array($ids)||!count($ids)) out(['error'=>'No hay piezas seleccionadas'],422);
    $destTxt = $tipo==='motor'
        ? ($b['ubic_motor']??'')
        : trim(($b['estanteria']??'').' '.($b['estante']?'Estante '.$b['estante']:'').' '.($b['caja']?'Caja '.$b['caja']:''));
    foreach($ids as $id){
        $st=$pdo->prepare("SELECT * FROM piezas WHERE id=?"); $st->execute([$id]); $p=$st->fetch();
        if(!$p) continue;
        $origen = $p['ubic_tipo']==='motor' ? $p['ubic_motor']
            : trim($p['estanteria'].' '.($p['estante']?'Estante '.$p['estante']:'').' '.($p['caja']&&$p['caja']!=='—'?'Caja '.$p['caja']:''));
        if($tipo==='estanteria'){
            $up=$pdo->prepare("UPDATE piezas SET ubic_tipo='estanteria',estanteria=?,estante=?,caja=?,ubic_motor='',editado_por=?,editado_fecha=? WHERE id=?");
            $up->execute([$b['estanteria']??'',$b['estante']??'',$b['caja']??'',$u['nombre'],$ahora,$id]);
        } else {
            $up=$pdo->prepare("UPDATE piezas SET ubic_tipo='motor',ubic_motor=?,estanteria='',estante='',caja='',editado_por=?,editado_fecha=? WHERE id=?");
            $up->execute([$b['ubic_motor']??'',$u['nombre'],$ahora,$id]);
        }
        log_mov($pdo,$id,$p['designacion'],'Movió',$u['nombre'],$ahora,'de '.trim($origen).' a '.trim($destTxt));
    }
    out(['ok'=>true,'movidas'=>count($ids)]);
}

/* catálogos: secciones (líder+), capítulos/estanterías/motores (docente+) */
case 'add_seccion': { req_cap(puede_secciones(),'Sin permiso'); $b=body();
    $codigo=trim($b['codigo']??'');
    $cap=explode('-',$codigo)[0];
    $ex=$pdo->prepare("SELECT 1 FROM capitulos WHERE num=?"); $ex->execute([$cap]);
    if(!$ex->fetch()) out(['error'=>'La sección debe pertenecer a un capítulo existente ('.$cap.' no está en el catálogo)'],422);
    $pdo->prepare("INSERT OR IGNORE INTO secciones (codigo,nombre) VALUES (?,?)")->execute([$codigo,trim($b['nombre'])]); out(['ok'=>true]); }
case 'del_seccion': { req_cap(puede_secciones(),'Sin permiso'); $b=body();
    $pdo->prepare("DELETE FROM secciones WHERE codigo=?")->execute([$b['codigo']]); out(['ok'=>true]); }
case 'add_capitulo': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("INSERT OR IGNORE INTO capitulos (num,nombre) VALUES (?,?)")->execute([trim($b['num']),trim($b['nombre'])]); out(['ok'=>true]); }
case 'del_capitulo': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("DELETE FROM capitulos WHERE num=?")->execute([$b['num']]); out(['ok'=>true]); }
case 'add_estanteria': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("INSERT OR IGNORE INTO estanterias (nombre) VALUES (?)")->execute([trim($b['nombre'])]); out(['ok'=>true]); }
case 'del_estanteria': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("DELETE FROM estanterias WHERE nombre=?")->execute([$b['nombre']]); out(['ok'=>true]); }
case 'add_motor': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("INSERT OR IGNORE INTO motores (nombre) VALUES (?)")->execute([trim($b['nombre'])]); out(['ok'=>true]); }
case 'del_motor': { req_cap(puede_capitulos(),'Sin permiso'); $b=body();
    $pdo->prepare("DELETE FROM motores WHERE nombre=?")->execute([$b['nombre']]); out(['ok'=>true]); }

/* cambiar la propia clave */
case 'cambiar_clave': {
    req_login(); $b=body(); $u=user();
    $st=$pdo->prepare("SELECT pass_hash FROM usuarios WHERE id=?"); $st->execute([$u['id']]); $r=$st->fetch();
    if(!$r || !password_verify($b['actual']??'', $r['pass_hash'])) out(['error'=>'La clave actual es incorrecta'],403);
    if(trim($b['nueva']??'')==='') out(['error'=>'La clave nueva no puede estar vacía'],422);
    $pdo->prepare("UPDATE usuarios SET pass_hash=? WHERE id=?")->execute([password_hash($b['nueva'],PASSWORD_DEFAULT),$u['id']]);
    out(['ok'=>true]);
}

/* cuentas: por creador */
case 'usuarios': {
    req_cap(gestiona_cuentas(),'Sin permiso');
    $u=user();
    if($u['rol']==='docente_principal'){
        $rows=$pdo->query("SELECT id,usuario,nombre,rol,creado_por FROM usuarios ORDER BY rol,nombre")->fetchAll();
    } else {
        $st=$pdo->prepare("SELECT id,usuario,nombre,rol,creado_por FROM usuarios WHERE creado_por=? ORDER BY rol,nombre");
        $st->execute([$u['id']]); $rows=$st->fetchAll();
    }
    // nombres de creadores para mostrar
    $nombres=[]; foreach($pdo->query("SELECT id,nombre FROM usuarios")->fetchAll() as $x){ $nombres[$x['id']]=$x['nombre']; }
    out(['usuarios'=>$rows,'nombres'=>$nombres,'mi_id'=>$u['id'],'mi_rol'=>$u['rol']]);
}
case 'crear_cuenta': {
    req_cap(gestiona_cuentas(),'Sin permiso');
    $u=user(); $b=body();
    $rolN=$b['rol']??'alumno_carga';
    $permitidos = $u['rol']==='docente_principal'
        ? ['docente','alumno_lider','alumno_carga']
        : ['alumno_lider','alumno_carga'];
    if(!in_array($rolN,$permitidos)) out(['error'=>'No podés crear ese tipo de cuenta'],403);
    $usr=strtolower(trim($b['usuario']??''));
    if($usr==='' || trim($b['nombre']??'')==='' || trim($b['clave']??'')==='') out(['error'=>'Faltan datos'],422);
    try {
        $pdo->prepare("INSERT INTO usuarios (usuario,nombre,pass_hash,rol,creado_por) VALUES (?,?,?,?,?)")
            ->execute([$usr,trim($b['nombre']),password_hash($b['clave'],PASSWORD_DEFAULT),$rolN,$u['id']]);
    } catch (Exception $e){ out(['error'=>'Ya existe ese usuario'],409); }
    out(['ok'=>true]);
}
case 'borrar_usuario': {
    req_cap(gestiona_cuentas(),'Sin permiso');
    $u=user(); $b=body();
    if($b['id']==$u['id']) out(['error'=>'No podés borrarte a vos mismo'],422);
    $st=$pdo->prepare("SELECT creado_por FROM usuarios WHERE id=?"); $st->execute([$b['id']]); $r=$st->fetch();
    if(!$r) out(['error'=>'No existe'],404);
    if($u['rol']!=='docente_principal' && $r['creado_por']!=$u['id'])
        out(['error'=>'Solo podés gestionar las cuentas que creaste vos'],403);
    $pdo->prepare("DELETE FROM usuarios WHERE id=?")->execute([$b['id']]);
    out(['ok'=>true]);
}

/* actividad: principal ve todo; docente ve solo sus alumnos. Usa el historial real. */
case 'actividad': {
    req_cap(ve_actividad(),'Sin permiso');
    $u=user();
    if($u['rol']==='docente_principal'){
        $permitidos=null;
    } else {
        $st=$pdo->prepare("SELECT nombre FROM usuarios WHERE creado_por=?"); $st->execute([$u['id']]);
        $permitidos=array_column($st->fetchAll(),'nombre');
        $permitidos[]=$u['nombre'];
    }
    $movs=$pdo->query("SELECT pieza_id,designacion,accion,quien,cuando,detalle FROM movimientos ORDER BY id DESC")->fetchAll();
    // estadísticas de carga por persona (piezas que figuran cargadas por cada uno)
    $piezas=$pdo->query("SELECT designacion,cargado_por,num_parte,seccion,estanteria,ubic_tipo,ubic_motor,foto FROM piezas")->fetchAll();
    out(['movimientos'=>$movs,'piezas'=>$piezas,'permitidos'=>$permitidos]);
}

default: out(['error'=>'Acción no reconocida'],404);
}

// registra una acción en el historial
function log_mov($pdo,$piezaId,$desig,$accion,$quien,$cuando,$detalle){
    try {
        $pdo->prepare("INSERT INTO movimientos (pieza_id,designacion,accion,quien,cuando,detalle) VALUES (?,?,?,?,?,?)")
            ->execute([$piezaId,$desig,$accion,$quien,$cuando,$detalle]);
    } catch (Exception $e) {}
}

function guardar_foto($base64){
    if(preg_match('/^data:image\/(\w+);base64,/',$base64)) $base64=substr($base64,strpos($base64,',')+1);
    $datos=base64_decode($base64); if($datos===false) return null;
    $src=@imagecreatefromstring($datos); if(!$src) return null;
    $w=imagesx($src); $h=imagesy($src); $max=1200;
    if($w>$max||$h>$max){
        $ratio=min($max/$w,$max/$h); $nw=(int)($w*$ratio); $nh=(int)($h*$ratio);
        $dst=imagecreatetruecolor($nw,$nh); imagecopyresampled($dst,$src,0,0,0,0,$nw,$nh,$w,$h);
        imagedestroy($src); $src=$dst;
    }
    $nombre='pieza_'.date('Ymd_His').'_'.bin2hex(random_bytes(3)).'.jpg';
    imagejpeg($src,FOTOS_DIR.'/'.$nombre,80); imagedestroy($src);
    return $nombre;
}
