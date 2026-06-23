# Inventario de Motor Astazou XVI G

Sistema web para catalogar las piezas del motor, con fotos, búsqueda y mucho más.

**Roles (5):**
- **Docente principal**: todo, incluido crear cuentas de docente.
- **Docente**: inventario completo (incluido eliminar) + gestiona las cuentas que él crea.
- **Alumno líder**: carga, edita y mueve piezas, edita secciones (no elimina).
- **Alumno de carga**: solo carga piezas nuevas.
- **Sin cuenta**: solo mira y busca.

**Funciones:**
- Carga liviana: el inventario no se descarga entero al entrar (ahorra datos); aparece al buscar o filtrar.
- Ubicación unificada: cada pieza está en una **estantería** (estante/caja) o **montada en un motor**.
- **Mover** piezas: una o varias a la vez a una ubicación nueva, con registro de quién y cuándo.
- Resumen arriba (total, a revisar, sin foto, incompletas, stock bajo), cada uno como filtro rápido.
- Foto que se achica en el celular antes de subir, ampliable a pantalla completa.
- Lector de código de barras / QR para el número de parte.
- Exportar a Excel (CSV) e imprimir / guardar PDF.
- Historial completo por pieza (cargó / editó / movió) y tablero de actividad por persona.
- Cambio de clave por cada usuario.
- Catálogos editables: capítulos, secciones, estanterías y motores.

Cada pieza queda firmada con quién la cargó, editó o movió.

> Nota: el modo **offline (PWA)** todavía no está incluido; se agrega más adelante si la señal del taller lo justifica.

---

## 1. Qué hay en esta carpeta

```
inventario-app/
├── Dockerfile              # imagen PHP+Apache
├── docker-compose.yml      # cómo se levanta (IP y puerto)
├── public/                 # la web (lo que ve el usuario)
│   ├── index.html
│   ├── api.php
│   └── foto.php
├── src/
│   └── db.php              # base de datos y esquema
├── scripts/
│   └── backup.sh           # copia de seguridad externa
└── datos-inventario/       # SE CREA SOLO: acá viven la base y las fotos
```

> **Lo más importante:** la carpeta `datos-inventario/` (la base `inventario.db`
> y las fotos) es lo único que NO hay que borrar nunca. El código se puede
> actualizar todas las veces que quieras; mientras no toques esa carpeta, los
> datos cargados quedan intactos.

---

## 2. Levantarlo en el servidor (con Docker)

El servidor ya tiene Docker. Copiá esta carpeta al servidor y ejecutá:

```bash
cd inventario-app
docker compose up -d --build
```

Listo. El sistema queda disponible en:

```
http://192.168.10.100:2431
```

(La IP y el puerto ya están configurados en `docker-compose.yml`. Si hay que
cambiarlos, se edita la línea `ports:` de ese archivo.)

Para ver que está corriendo:
```bash
docker ps
```

Para apagarlo / reiniciarlo:
```bash
docker compose down      # apagar
docker compose up -d     # encender
```

---

## 3. Primer ingreso

Hay un usuario docente inicial creado automáticamente:

```
usuario: fran
clave:   cambiar123
```

**Cambiá esa clave apenas entres.** Por ahora, lo más práctico: entrá como
`fran`, creá tu cuenta definitiva y la de los alumnos desde "Administrar
cuentas", y después podemos quitar o cambiar la cuenta inicial.

---

## 4. Actualizar el código sin perder datos

Cuando quieras cambiar el diseño o agregar algo:

1. Reemplazá los archivos de `public/` o `src/` por los nuevos.
2. Volvé a construir:
   ```bash
   docker compose up -d --build
   ```
3. La carpeta `datos-inventario/` NO se toca → todas las piezas y fotos siguen ahí.

---

## 5. Copias de seguridad (backup externo)

El script `scripts/backup.sh` copia la base + las fotos a un destino externo
(otro disco, un USB, o un recurso de red del hangar).

### Configurar el destino
Editá al principio del script la variable `DESTINO`, por ejemplo:
```bash
DESTINO=/mnt/backup-inventario      # otra carpeta o disco del servidor
```

### Probarlo a mano
```bash
cd inventario-app
DESTINO=/mnt/backup-inventario ./scripts/backup.sh
```

### Que corra solo todos los días (ej. 20:00)
```bash
crontab -e
```
y agregar la línea:
```
0 20 * * * cd /ruta/a/inventario-app && DESTINO=/mnt/backup-inventario ./scripts/backup.sh >> /var/log/backup-inventario.log 2>&1
```

El script conserva los últimos 30 backups y borra los más viejos solo.

### Respaldo en repositorio Git (opcional)
Si además querés versionar los backups en un repo Git interno, cloná el repo en
el servidor y pasá su ruta:
```bash
GIT_REPO=/ruta/al/repo DESTINO=/mnt/backup-inventario ./scripts/backup.sh
```

---

## 6. Restaurar un backup

Si algún día se rompe algo y hay que volver atrás:

1. Apagá el sistema: `docker compose down`
2. Reemplazá `datos-inventario/inventario.db` por el backup que quieras
   (o descomprimí el `.tar.gz` correspondiente dentro de `datos-inventario/`).
3. Encendé: `docker compose up -d`

---

## Notas técnicas
- Las fotos se redimensionan a máx. 1200px y se guardan como JPG (~80% calidad)
  para no llenar el disco.
- La base usa modo WAL, apto para varios alumnos cargando a la vez.
- Cada pieza tiene un identificador único (`uid`), lo que deja la puerta abierta
  a la carga offline con sincronización si más adelante hace falta.
