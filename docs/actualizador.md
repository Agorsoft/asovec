# Actualizador de Asovec

## Instalación inicial de esta mejora

Este parche debe instalarse por SSH, Git o el gestor de archivos. No lo cargue en el actualizador anterior: su `rsync --delete` puede eliminar los archivos que no estén en el ZIP. No requiere migraciones ni dependencias nuevas. Ejecute `php artisan optimize:clear` con el PHP de la aplicación después de copiar los archivos.

## Requisitos

Instalación existente operativa de Laravel en un único servidor Linux/Unix o macOS, PHP CLI de la misma rama mayor/menor que el PHP que ejecuta la aplicación, extensión ZIP, `proc_open`, acceso de escritura al código y a storage, espacio para el paquete y respaldos, y `APP_MAINTENANCE_DRIVER=file`. Para migrar se necesita un respaldo de la BD: `mariadb-dump` o `mysqldump` para MySQL/MariaDB, `pg_dump` para PostgreSQL, o SQLite con `VACUUM INTO`. Composer 2 se necesita si cambian las dependencias o no son válidas. Las instalaciones distribuidas, Windows, conexiones de BD separadas de lectura/escritura o alojamientos que impidan ejecutar procesos necesitan un procedimiento de despliegue específico.

Asegure que `storage`, `vendor`, `.env` y el código no sean accesibles desde ningún dominio. El document root debe ser `public`. En un proyecto anidado dentro del public_html de otro dominio hay que protegerlo también desde ese dominio. Preferiblemente sitúe todo el código fuera de cualquier raíz web. Configure `LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK=local` para que las subidas temporales no estén en el disco público. Utilice HTTPS y paquetes procedentes exclusivamente de un repositorio de confianza; un paquete contiene código ejecutable. Conserve una copia externa verificada de los archivos y BD. Detenga los workers y tareas programadas que puedan escribir en la BD durante una actualización.

## Configuración opcional

No es necesario configurar rutas si la detección automática funciona. Si el servidor utiliza rutas especiales, añada al `.env` valores absolutos, por ejemplo en Hostinger (verificar rutas reales):

```dotenv
UPDATE_PHP_BINARY=/opt/alt/php85/usr/bin/php
UPDATE_COMPOSER_BINARY=/usr/local/bin/composer2
```

La versión de PHP CLI debe coincidir con la web. Composer debe ser un script PHP o PHAR de Composer 2 ejecutable mediante ese PHP, no un lanzador shell. Se detectan las rutas del PHP actual, PATH y ubicaciones habituales en Hostinger/CloudLinux, cPanel, Plesk y Homebrew. El proceso establece HOME, COMPOSER_HOME y PATH; se antepone el directorio del PHP seleccionado a PATH y se invoca PHP directamente, sin crear ejecutables ni enlaces en storage. Antes de ejecutar Composer se comprueba que los scripts que invocan `php` por nombre resuelven un PHP CLI de la rama correcta. Si no es así se detiene la actualización antes de modificar archivos; configure una ruta adecuada o instale las dependencias mediante SSH. Scripts que utilicen rutas absolutas a otro PHP requieren corrección propia. La configuración de Composer vive en `storage/app/updates/composer-home`; si existen dependencias privadas, configure las credenciales allí por un canal seguro.

Tras modificar `.env`: `php artisan config:clear` con el PHP correcto.

## Paquetes y ejecución

- ZIP completo de GitHub (con o sin carpeta exterior) o ZIP parcial de archivos de aplicación. Se utiliza copia incremental para ambos. No se eliminan automáticamente archivos ausentes; si una versión necesita retirar código obsoleto, realice esa retirada explícitamente durante un despliegue controlado.
- Se preservan `.env*`, `.git`, `storage`, `node_modules`, `vendor` (se administra exclusivamente mediante Composer), bases SQLite, `public/storage`, `public/hot`, cachés generadas y el `public/.htaccess` existente. Los archivos fuera de las rutas de aplicación permitidas, como documentación y configuración de GitHub, no se instalan. Los recursos frontend deben venir compilados en `public/build`; no se ejecuta NPM.
- Se admiten ZIP de hasta 256 MiB y hasta 2 GiB descomprimidos, sujetos además a los límites del alojamiento y de Livewire. TAR.GZ queda deshabilitado. Se rechazan rutas relativas peligrosas, enlaces simbólicos en archivos ZIP y conflictos con enlaces en el destino. SHA256 opcional se verifica tanto para URL HTTPS como para archivo local. Un SHA256 obtenido del mismo origen no sustituye la verificación de confianza del paquete.
- Desde menú Actualizar: cargar ZIP o indicar una URL HTTPS. El modo mantenimiento puede devolver 503 mientras trabaja; consultar el log después. En servidores con límites HTTP/colas, es preferible usar SSH para paquetes grandes:

```bash
/ruta/php artisan app:update /ruta/privada/actualizacion.zip
```

No se debe iniciar una segunda actualización mientras haya una en curso. El proceso usa un bloqueo de archivo local. `--no-migrate` solo es para despliegues coordinados manualmente; no omitir migraciones necesarias. `--no-composer` no permite instalar si se detecta que Composer es necesario.

## Respaldos y recuperación

Antes de aplicar el ZIP se activa el mantenimiento. Se exige un respaldo no vacío y exitoso de la base de datos si se van a ejecutar migraciones. Se guardan los archivos sustituidos y un diario de los archivos nuevos. Si se ejecuta Composer se conserva también una copia de vendor y se registran recursos públicos y cachés. El comando usa Artisan en un proceso nuevo y verifica los códigos de salida. No ignora un fallo de migraciones.

Los logs y copias están en `storage/app/updates/runs/run_<id>/`. `last-success.json` registra el último paquete aplicado (identificador, fecha, hash y número de archivos, no una versión semántica). Se conservan por defecto tres ejecuciones exitosas; las fallidas deben conservarse hasta resolverlas y luego limpiarse manualmente, igual que los ZIP de subida antiguos. Compruebe periódicamente cuota y espacio de disco.

Si falla antes de migrar, se intenta restaurar archivos, retirar los nuevos y restaurar vendor; se reabre la aplicación si la recuperación termina correctamente. Si una migración llegó a iniciarse, se conserva el estado y la copia para revisión manual y se mantiene el modo mantenimiento. No se importa automáticamente un dump sobre una BD posiblemente modificada: un DDL puede haber hecho commit parcial y la restauración completa debe hacerse de forma coordinada con el código. Tampoco se garantiza recuperación automática si el sistema mata abruptamente el proceso, hay falta de espacio o scripts externos escriben fuera de las rutas respaldadas. Revise `journal.json` y `log.txt` antes de recuperar. No ejecute `artisan up` hasta que código y esquema sean coherentes.

## Verificación recomendada

Ejecute `php artisan test --compact tests/Unit/AppUpdaterSafetyTest.php`. En una instalación de pruebas con BD independiente: pruebe un ZIP parcial inocuo, un ZIP completo, una actualización con migraciones, un ZIP de checksum erróneo y un fallo controlado anterior a la migración. Confirme que se conservan `.env`, `.git`, archivos ajenos al ZIP y los documentos. Compruebe los registros y la copia de BD. No despliegue en producción hasta validar estas pruebas en el alojamiento real.

## Corrección 06: DBngin y paquetes idénticos

Se buscan clientes de respaldo también en DBngin, Homebrew (incluidas fórmulas versionadas), MySQL oficial y MAMP. Si hay varias versiones, configure explícitamente el cliente compatible con el servidor de BD. Ejemplo para DBngin MySQL 8.4.2:

```dotenv
UPDATE_MYSQLDUMP_BINARY=/Users/Shared/DBngin/mysql/8.4.2/bin/mysqldump
```

Para PostgreSQL puede fijarse `UPDATE_PG_DUMP_BINARY`. Una ruta explícita inválida detiene el proceso. Se comprueba `--version` antes del mantenimiento; el respaldo efectivo sigue realizándose después de entrar en mantenimiento. Los archivos idénticos por SHA256 se omiten. Si no quedan archivos distintos, las dependencias son válidas y el repositorio de migraciones no tiene pendientes, el comando termina con éxito sin mantenimiento ni respaldo. Si hay cambios o migraciones pendientes se conserva la obligación de respaldo antes de instalar/migrar. El servicio DatabaseBackupBinary resuelve ejecutables; no es aún un servicio completo de exportación/restauración.
