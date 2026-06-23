<?php
// Sirve las fotos guardadas en /data/fotos (fuera del docroot por seguridad).
require __DIR__ . '/../src/db.php';
$f = basename($_GET['f'] ?? '');
$ruta = FOTOS_DIR . '/' . $f;
if ($f === '' || !is_file($ruta)) { http_response_code(404); exit('no encontrada'); }
header('Content-Type: image/jpeg');
header('Cache-Control: max-age=86400');
readfile($ruta);
