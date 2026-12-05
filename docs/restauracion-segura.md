# Asovec 1.5.0 — Restauración de copias de base de datos

## Alcance de esta entrega

Primera implementación conservadora, por terminal (Valet o SSH). La página de copias permite descargar SQL y manifiesto, verificar compatibilidad y consultar los comandos. No ejecuta restauraciones desde HTTP ni acepta cargas SQL externas. Mantiene las copias anteriores descargables, pero estas no tienen manifiesto autenticado y no son restaurables por el comando integrado.

Cada copia nueva guarda un SQL y un `.sql.json` privado. El manifiesto registra versión de Asovec, fecha UTC, tamaño, SHA-256, huellas de destino/estructura/migraciones y HMAC con APP_KEY. No contiene la clave ni la contraseña. No es cifrado: ambos archivos, y la clave necesaria para recuperar datos cifrados, se deben proteger por separado. El HMAC protege frente a modificaciones accidentales o no autorizadas por quien no conoce la clave; no protege frente a quien controla el servidor y su configuración. No reescribir ni firmar manualmente copias antiguas.

## Requisitos y límites

- MySQL/MariaDB, conexión simple de una sola instancia, tablas InnoDB. Para restaurar, solo tablas base sin vistas, triggers, procedimientos ni eventos detectados, y tabla `migrations`. La cuenta necesita permisos para ver toda la estructura y realizar dump, DROP/CREATE/INSERT, incluidos objetos y dependencias de Asovec. No se admiten configuraciones especiales (SSL personalizado, prefijos, réplicas, etc.). No se admiten cambios de versión de Asovec, esquema, migraciones, servidor/versión SQL, usuario o configuración de conexión; no es una herramienta de migración entre instalaciones.
- `mysqldump`/`mariadb-dump` y `mysql`/`mariadb` disponibles tanto para el usuario PHP que crea copias como para el usuario CLI. El cliente se busca primero junto al ejecutable de volcado, útil en DBngin, y después en PATH. Si hace falta, configurar `BACKUP_MYSQL_BINARY` con la ruta absoluta. En Mac, comprobar `/Users/Shared/DBngin/mysql/8.4.2/bin/mysql`. Mantener `UPDATE_MYSQLDUMP_BINARY` si ya se usa. Si se modifica `.env`, limpiar caché de configuración antes de entrar en mantenimiento.
- `APP_MAINTENANCE_DRIVER=file`, acceso de terminal y espacio para una copia preventiva adicional. Un único servidor y todos los escritores detenidos. El bloqueo compartido con el actualizador no impide escrituras de otros programas.
- La restauración es no transaccional (DROP/CREATE); un fallo puede dejar una base parcial. Se intenta recuperar la copia previa, pero un fallo de disco, permisos, servidor o proceso puede impedirlo. No se recuperan adjuntos, `.env`, código ni otros sistemas externos. No se revocan automáticamente sesiones, trabajos o notificaciones históricas: revisar colas y sesiones antes de reabrir. No ejecutar el comando en una base compartida por otras aplicaciones.

## Validación inicial obligatoria en una instalación aislada

1. Preparar una instalación de prueba con la misma versión, base de datos distinta, credenciales y APP_KEY propios, sin comunicaciones externas ni trabajadores activos. Crear datos ficticios. No apuntar la prueba a la BD real. Conservar también una copia externa independiente.
2. Crear una copia desde Configuración o `php artisan asovec:backup`. Anotar su nombre exacto y verificar que existe el `.sql.json`. Descargar ambos si se desea.
3. Ejecutar `php artisan asovec:restore NOMBRE.sql --check` (sustituir NOMBRE.sql por el nombre completo del listado). Debe verificar, sin ejecutar el SQL. Comprobar rechazo de una copia antigua y de una copia con bytes alterados (sobre archivos de prueba, sin alterar copias reales).
4. Modificar datos ficticios, detener todos los trabajadores de cola, procesos programados, solicitudes activas, conexiones de escritura y cualquier otro escritor. Ejecutar `php artisan down`. Verificar que la aplicación no admite tráfico y que ningún proceso escribe. No basta con `down` si hay workers o scripts externos activos.
5. Ejecutar `php artisan asovec:restore NOMBRE.sql`. Confirmar destino y escribir exactamente `RESTAURAR nombre_de_la_bd` cuando lo solicite. Se crea otra copia previa, se verifica y se conserva. El proceso importa con un cliente nativo sin `--force`, sin `LOCAL INFILE`, sin reconexión y en modo binario no interactivo. Comprueba después que estructura y migraciones coinciden.
6. Verificar por SQL/Sequel Ace que los registros han vuelto al estado esperado y que existen los ficheros asociados necesarios. Verificar que no existe `storage/app/private/asovec-backups/.restore-pending.json` y revisar el registro `.restore-<id>.json`. El comando deja mantenimiento activo incluso si termina correctamente.
7. Solo tras verificar, ejecutar `php artisan up`, probar la aplicación y comprobar que la cola restaurada no reenvía comunicaciones o ejecuta tareas antiguas. Reiniciar escritores controladamente. Probar también el escenario de recuperación en una instalación descartable antes de producción.

En Hostinger, utilizar `/opt/alt/php85/usr/bin/php artisan ...` en el directorio real de la instalación, con el usuario propietario de la copia. No ejecutar como root. No utilizar directamente el comando sobre datos reales hasta haber verificado el cliente SQL y la restauración de prueba en ese entorno.

## Interrupción o error

Si falla la importación o la comprobación posterior, se intenta reimportar la copia preventiva. Si se completó el rollback, el comando informa de fallo de la restauración solicitada. No subir la aplicación hasta revisar. Si se interrumpe el proceso o falla la recuperación, el fichero `.restore-pending.json` queda presente: bloquea HTTP, actualizaciones, creación y eliminación de copias. No borrarlo ni editarlo. Mantener los procesos detenidos, revisar el espacio, conexión y permisos, y ejecutar `php artisan asovec:restore --recover`, que solo acepta la copia preventiva autenticada del registro pendiente. No levantar mantenimiento ni alterar la versión/configuración hasta recuperar y verificar. Si tampoco funciona, conservar todos los ficheros y solicitar recuperación manual al proveedor o administrador de BD. El historial privado no contiene errores SQL o contraseñas.

## Restaurar una copia descargada

Esta entrega no implementa importación web ni restauración en otra instalación. Un administrador del sistema puede recolocar **el par original intacto**, generado en esta misma instalación y versión, dentro de `storage/app/private/asovec-backups` con los mismos nombres y permisos 0600, mediante un procedimiento externo controlado sin sobrescribir archivos existentes. Comprobar propietario y usar `--check`. Las copias anteriores a 1.5.0 conservan su valor para recuperación manual externa, pero no se aceptan automáticamente. No subir SQL arbitrarios.

## Pruebas

`php artisan test --compact tests/Unit/DatabaseBackupManifestTest.php tests/Feature/DatabaseRestoreTest.php tests/Feature/DatabaseBackupTest.php tests/Unit/AppUpdaterSafetyTest.php`

También se incluye una simulación independiente, sin dependencias ni conexión real: `php tests/Support/restore-flow-simulation.php`.

Estas pruebas no sustituyen una restauración de MySQL/MariaDB aislada. El paquete no modifica migraciones ni dependencias. Copiar este documento manualmente al repositorio si el actualizador lo excluye.
