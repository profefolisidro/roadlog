# Roadlog · versión PHP para mrkt.alwaysdata.net (español + preciosGNC)

Fork de [stomko11/roadlog](https://github.com/stomko11/roadlog) adaptado para el
hosting de alwaysdata de la cuenta `mrkt`, donde solo hay Apache + PHP (sin panel
para sitios Go/programa). El backend Go original se mantiene intacto en
`backend/`; esta carpeta contiene un **puerto PHP + SQLite** de su API y el
frontend adaptado, desplegado en <https://mrkt.alwaysdata.net/roadlog/> junto
al panel de carburantes <https://mrkt.alwaysdata.net/preciosgnc/>.

## Qué hay aquí

| Ruta | Qué es |
|---|---|
| `app/index.html` | Frontend de Roadlog (generado por `build-front.py` desde `backend/static/index.html`) |
| `app/api/index.php` | Front controller de `/api/...` (router) |
| `app/api/lib.php` | SQLite, esquema, JWT, preferencias, fechas |
| `app/api/handlers.php` | Auth, ajustes, usuarios, vehículos, repostajes, gastos, estaciones, historial, dashboard, `preciosgnc` |
| `app/api/handlers2.php` | Recordatorios, vencimientos, adjuntos, notificaciones, auditoría, backup/restore, CSV, importación, stubs EVCC/passkeys |
| `app/lang/es.json` | Traducción al español (572 claves; claves plurales `{one, other}`) |
| `app/.htaccess` | (en `/roadlog/.htaccess`) reescribe `api/*` a `api/index.php` y sirve la SPA |
| `app/router.php` | Router para desarrollo local con `php -S` |
| `build-front.py` | Aplica los cambios de la versión mrkt al `index.html` upstream |
| `deploy.sh` | rsync a `mrkt:www/` + directorio de datos |
| `smoke-test.py` | Pruebas de humo de la API (local o producción) |

## Cambios sobre Roadlog

- **Móvil con texto 1,5× más grande (presbicia)**: en pantallas ≤899px (el mismo
  corte que el modo móvil automático) la raíz pasa de 16px a 24px, de modo que
  todo el CSS definido en `rem`/`em` crece un 50 %; los controles, recorridos,
  alturas de gráficas y tablas que estaban en `px` se ajustan en la misma
  proporción. Por debajo de 384px las cifras de la ficha del vehículo pasan a
  una columna. Lo genera `build-front.py` (bloque 9) sobre `index.html`.
- **Frontend en español por defecto**: `LANGS` incluye `es` primero y `pickLang()`
  cae en `es` si el idioma del navegador no está soportado.
- **Backend en PHP**: mismos endpoints y mismas formas JSON que el Go
  (`users`, `vehicles`, `fillups`, `expenses`, `user_preferences`, `stations`,
  `reminders`, `attachments`, `cancelar/confirmar recurrentes`, `dashboard`,
  `dashboard/layout`, `history`, `due-soon`, `audit`, `backup/restore`, CSV
  import/export, `notifications`, `autobackup`).
- **Sin passkeys ni EVCC** (no están disponibles en el puerto PHP): los botones
  y secciones correspondientes se ocultan en el frontend; `/api/passkeys*`,
  `/api/evcc*` y `/api/vehicles/:id/ev-stats` responden vacío o error 400.
  `/api/auth/config` devuelve `passkeys:false`.
- **Datos**: SQLite en `~/roadlog-datos/roadlog.db` (fuera de `~/www`,
  `chmod 700`), secreto JWT en `~/roadlog-datos/jwt_secret`, adjuntos en
  `~/roadlog-datos/attachments/`. Nada de esto es accesible por web.
- **Registro**: abierto mientras no exista ningún usuario (como en Roadlog).
  El primer usuario que se registre queda como propietario; después el enlace
  «¿No tienes cuenta? Regístrate» desaparece. Para volver a abrirlo:
  `ALLOW_REGISTRATION=true` en el entorno de PHP o borrar `users` en la BD.
- **Integración preciosGNC**:
  - `GET /api/preciosgnc` (autenticado) resume `~/www/preciosgnc/datos/precios.json`:
    `gnc[]` (precio de cada estación de GNC/BioGNC, ordenado), `hamCrevillente`,
    `gasolina95Min` y las 60 gasolineras de Gasolina 95 más baratas.
  - Tarjeta «precios de hoy» en el panel (GNC HAM Crevillente si está en el
    snapshot, GNC más barato, Gasolina 95 mínima) con enlace al panel.
  - En el formulario de **nuevo repostaje** aparece una ayuda bajo los campos:
    `⛽ GNC HAM Crevillente hoy: 1,824 €/kg usar` (o el más barato) y, para
    gasolina/diésel, `Gasolina 95 mín. provincia: 1,199 €/L usar`; al pulsar
    «usar» rellena precio y gasolinera.
  - Botón ⛽ en la barra superior que abre `/preciosgnc/`.
  - Recíproco: el panel de preciosGNC enlaza a Roadlog en su cabecera.

## Bi-fuel (GNC + Gasolina 95)

- Tipo de vehículo nuevo **`Bifuel`** («Bi-fuel (GNC + Gasolina 95)»): principal GNC, secundario
  Gasolina 95 (pensado para el SEAT León TGI).
- Cada repostaje guarda su combustible en `fillups.fuel_type` (`CNG` o `Petrol`). En el formulario
  de nuevo repostaje aparece un selector **GNC (kg) / Gasolina (L)** que cambia unidades,
  etiquetas, precio recordado de ese combustible y la ayuda de preciosGNC (GNC de HAM Crevillente /
  Gasolina 95 mínima). En edición también se puede cambiar el combustible.
- Las filas vacías antiguas (`fuel_type = ''`) se interpretan como el combustible del vehículo
  (para `Bifuel`, GNC).
- Estadísticas (`/vehicles/:id/stats`): nuevo `byFuel: [{fuelType, fillups, totalSpent,
  totalAmount, totalDistance, avgConsumption}]`; el consumo se calcula por serie de combustible
  (cada repostaje se compara con el anterior del mismo combustible). `avgConsumption` solo trae
  valor si hay un único combustible.
- La gráfica (`/vehicles/:id/chart`) añade `fuelType` y `fuelAmount` por punto y calcula el
  consumo por serie; la ficha muestra una tarjeta de consumo por combustible y gráficas de
  consumo y precio separadas (GNC en kg, Gasolina en L). Historial, recientes y precios por
  gasolinera usan la unidad de cada repostaje.

## Despliegue

```bash
./mrkt/deploy.sh        # rsync app/ -> mrkt:www/ (sin tocar preciosgnc/) y crea ~/roadlog-datos
```

- La app se sirve en **`~/www/roadlog/`** (`https://mrkt.alwaysdata.net/roadlog/`);
  la raíz `~/www/` conserva la portada de alwaysdata y `~/www/preciosgnc/` el
  panel de precios.
- **Subcarpeta**: el frontend define `const BASE = location.pathname.replace(/[^/]*$/,'')`
  (`/` o `/roadlog/`) y todas sus rutas propias pasan por `BASE` (`api`, `lang`,
  iconos, service worker, manifest relativo); el PHP quita el prefijo deducido de
  `SCRIPT_NAME` antes de enrutar y `data_dir()` reconoce `~/www/roadlog` para
  seguir guardando en `~/roadlog-datos` (fuera de la web).
- Para forzar datos limpios: `ssh mrkt 'rm -f ~/roadlog-datos/roadlog.db*'`.

## Desarrollo local

```bash
docker run --rm -d --name roadlog-dev -p 127.0.0.1:8090:8090 \
  -v "$PWD/mrkt:/app" -w /app/app php:8.5-cli php -S 0.0.0.0:8090 router.php
python3 mrkt/smoke-test.py http://127.0.0.1:8090
```

El snapshot de precios para la integración se lee de
`mrkt/preciosgnc/datos/precios.json` (en desarrollo) o se pasa por
`ROADLOG_PRECIOS_JSON`. El directorio de datos se puede cambiar con
`ROADLOG_DATA_DIR`.

Si se edita el frontend, hacerlo en `build-front.py` (no a mano en
`app/index.html`) y regenerar con `python3 mrkt/build-front.py`.

## Pruebas

`smoke-test.py` cubre: registro/login, idioma, ajustes y categorías, vehículos,
repostajes (total automático, estadísticas, consumo, gráfica, prefill), gastos
(recurrente → confirmar → terminar), recordatorios y vencimientos, dashboard
(periodos, bucket diario, totales, layout), CSV y backup/restore, usuarios,
auditoría, notificaciones, autobackup, stubs y `/api/preciosgnc`.
