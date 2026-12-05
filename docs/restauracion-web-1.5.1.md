# Asovec 1.5.1 — Restauración desde la administración

## Alcance y requisitos

La página Configuración → Copias de seguridad permite restaurar copias generadas por Asovec que tengan manifiesto autenticado. No se aceptan SQL externos ni copias antiguas sin manifiesto. Las copias 1.5.0 se admiten expresamente en 1.5.1 si coinciden el destino, la firma, SHA-256, estructura y migraciones. No se amplía esa excepción a otras versiones. La restauración es exclusivamente de la base de datos; no recupera documentos, código ni `.env`.

La restauración web está diseñada para un servidor Unix único (PHP web y PHP CLI con la misma rama y acceso al mismo almacenamiento privado), con `APP_MAINTENANCE_DRIVER=file`, `proc_open`, `/bin/sh`, `nohup` y clientes MySQL/MariaDB compatibles. Utiliza `UPDATE_PHP_BINARY` si está configurado. No está validada para Octane, instalaciones de varios nodos, ni servidores con almacenamiento compartido sin bloqueos `flock` fiables. Admite sesiones `database` en la tabla `sessions` de la base restaurada, o `file` en el directorio estándar local. La cola debe ser `sync` o `database` (misma base, tabla `jobs`) sin trabajos pendientes.

**El administrador debe comprobar que no existen escritores externos activos.** Si usa colas en segundo plano, cron externos, phpMyAdmin, otras instalaciones o integraciones que escriben en la misma base, deténgalos antes. En hPanel se pueden deshabilitar temporalmente las tareas Cron que correspondan a esta instalación. El bloqueo interno cubre las peticiones HTTP de Asovec y sus comandos programados conocidos; no puede detener procesos ajenos a la aplicación. No se debe compartir la base con producción.

## Uso habitual

1. Crear y verificar una copia; descargar el SQL y el manifiesto fuera del servidor.
2. En la copia elegida, desplegar **Restaurar esta copia**. Comprobar el nombre de la base, escribir `RESTAURAR nombre_de_base`, introducir la contraseña de administrador y confirmar que no hay procesos externos escribiendo y que se acepta la pérdida de los cambios posteriores a la copia.
3. Pulsar **Confirmar restauración**. No hace falta usar SSH en la ejecución habitual.
4. La página de progreso funciona sin la sesión ni la base de datos, mediante una clave aleatoria de solo lectura (24 horas). No comparta su dirección. Puede recargarla. No se ejecutan operaciones destructivas desde esa página.
5. El proceso CLI independiente espera a que se terminen las peticiones activas, verifica la copia, activa mantenimiento y usa el servicio de restauración 1.5.0, que crea la copia preventiva obligatoria y mantiene un registro de recuperación. Si la importación falla intenta recuperar la copia previa.
6. Si la importación o la recuperación preventiva completan las verificaciones, se invalidan las sesiones y los tokens «recordarme». Se comprueba también que no se han recuperado trabajos pendientes en la cola. Se levanta el mantenimiento y se retira el bloqueo. Inicie sesión de nuevo con las credenciales presentes en la copia y compruebe los datos. Si hubo recuperación preventiva, el estado será «Restauración fallida; copia preventiva recuperada».
7. El historial web muestra los últimos 20 registros y, cuando se dispone de ella, la copia preventiva. Los registros se guardan en archivos privados, no se restauran con la base y no contienen contraseñas ni el token de consulta en claro. No se eliminan automáticamente.

El modo oscuro de la pantalla de gestión utiliza los estilos de Filament. La pantalla independiente de progreso sigue la preferencia claro/oscuro del dispositivo. No precisa recompilar Vite.

## Si el proceso queda bloqueado

No iniciar otra actualización/restauración, borrar marcadores ni ejecutar `artisan up` a ciegas. El acceso permanecerá bloqueado si no se puede garantizar el resultado. Una tarea que no llega a arrancar (por ejemplo, si el alojamiento mata el proceso independiente) puede quedar en estado «Preparando»; la pantalla avisa transcurridos tres minutos. La intervención manual es intencionada.

En Hostinger, desde SSH y **en la carpeta de la instalación correcta**, los comandos se preceden de `/opt/alt/php85/usr/bin/php` si esa es la versión PHP configurada. En Valet, utilizar `php`.

- Comprobar en el directorio privado `storage/app/private/asovec-backups/` si existe `.restore-pending.json`. No modificarlo. Verificar que no queda un proceso SQL/CLI activo. El comando de liberación comprueba también el bloqueo exclusivo.
- Si existe una recuperación pendiente, mantener la aplicación en mantenimiento, resolver primero la causa y ejecutar `php artisan asovec:restore --recover` con su confirmación interactiva. No restaura una copia arbitraria: recupera la copia preventiva registrada. Si falla, no continuar.
- Si no hay recuperación pendiente y el administrador ha comprobado el estado de los datos, ejecutar `php artisan asovec:restore-web --release`. Exige confirmación interactiva `LIBERAR nombre_de_base`, destino idéntico, ausencia de recuperación pendiente y bloqueo exclusivo. Invalida sesiones antiguas y retira el marcador web, pero no ejecuta `artisan up`.
- Ejecutar `php artisan up` únicamente tras confirmar que los datos son correctos, que la liberación ha sido satisfactoria y que no existe ninguna recuperación pendiente. Reactivar las tareas externas solo al final.

Si una copia recupera trabajos pendientes, la comprobación final rechaza ese estado e intenta recuperar la copia preventiva antes de reabrir el acceso. Si tampoco puede completar esa recuperación, requiere intervención del administrador. Tampoco se elimina automáticamente una copia ni se fuerza una salida de mantenimiento.

## Validación en una instalación aislada

Antes de la primera restauración real, compruebe que la instalación de prueba utiliza una base separada de producción. Utilice un registro ficticio sin información personal; cree una copia autenticada, cambie el registro, restaure mediante la página y compruebe que vuelve a su estado original. Compruebe además que existe la copia preventiva, que hay un registro en el historial, que se exige iniciar sesión de nuevo y que se puede crear y descargar otra copia. No provoque fallos deliberados contra datos reales.

Pruebas sin base real: `php tests/Support/restore-flow-simulation.php`. Pruebas Laravel (requieren `vendor` y el entorno de pruebas de SQLite configurado en `phpunit.xml`): `php artisan test --compact tests/Feature/DatabaseRestoreWebTest.php tests/Feature/DatabaseRestoreTest.php tests/Feature/DatabaseBackupTest.php`. La simulación no comprueba el servidor web, el lanzamiento real de Artisan ni MySQL/MariaDB.
