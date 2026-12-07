# Asovec 1.6.0 — Mejoras funcionales y diagnóstico

Actualización incremental sobre 1.5.1, repositorio de referencia `73a8bfdc049031d93387f40c1662770c4f53d84a`. No instalar los dos paquetes experimentales anteriores de 1.6.0. Si ya se instalaron, esta actualización incremental **no** elimina sus archivos: se requiere una revisión aparte.

## Reincorporación de socios

Un socio de baja se reactiva al crear una cuota pagada vigente o al pasar una cuota vigente de otro estado a Pagada. Conserva número, fecha de alta y registros históricos. Se borra `left_at`; si faltan número o fecha de alta, se aplica la lógica de alta ya existente. Los no socios no se activan por este mecanismo. Las cuotas pendientes, pasadas o futuras, la mera edición de una cuota pagada y su cancelación no reactivan a un socio de baja. Se conserva la lógica anterior de cobertura para socios activos y pendientes.

El formulario muestra un aviso cuando se selecciona un socio de baja. La actualización no repara automáticamente bajas con cuotas previamente pagadas: regularice el estado manualmente sin repetir el cobro. La contabilización y la numeración de recibos no cambian.

## Diagnóstico

Configuración → Diagnóstico del entorno → Ejecutar diagnóstico. Solo administradores (`is_admin`). No se crea ninguna copia, no se escribe en la base de datos ni se arranca una restauración. Se realizan consultas de lectura, comprobaciones de permisos y ejecuciones acotadas de los clientes configurados (PHP CLI, Composer, versión del volcado y consulta de identidad SQL). No se muestran contraseñas, clave de firma, rutas de ejecutables ni errores nativos. Los resultados son una instantánea del proceso web, no una certificación de compatibilidad.

- Aplicación: PHP, extensiones de producción de las dependencias actuales, sistema operativo, servidor web, HTTPS y conexión SQL.
- Límites: permisos aparentes, espacio disponible (puede diferir de la cuota contratada), límites PHP de memoria, subida y tiempos.
- Actualizador: `proc_open`, PHP CLI de la misma rama que PHP web, Composer 2, ZIP y mantenimiento por archivos. Composer puede no ser necesario en una actualización sin cambios de dependencias. El actualizador ejecuta sus propias comprobaciones antes de modificar archivos.
- Copias/restauración: conexión nativa admitida, ejecutable de volcado, identidad de destino, estructura compatible, disponibilidad de la clave local, funciones de bloqueo, requisitos del lanzador web, configuración de sesiones y colas. El diagnóstico no prueba permisos completos de volcado/restauración, el lanzamiento independiente, el acceso concurrente ni la capacidad de disco real para una operación concreta. Tampoco detecta todas las tareas externas. Las comprobaciones de seguridad de las operaciones siguen siendo obligatorias.

## Portabilidad: auditoría y límites

No se exige Hostinger, Valet ni DBngin. Se utilizan `PATH`, directorios estándar y candidatos opcionales de distintos proveedores. Se amplía la detección de PHP CLI de restauración (también rutas versionadas en PATH, cPanel y Plesk). Las rutas configurables son `UPDATE_PHP_BINARY`, `UPDATE_COMPOSER_BINARY`, `UPDATE_MYSQLDUMP_BINARY` y `BACKUP_MYSQL_BINARY`. No establecerlas si la detección funciona. Usar rutas absolutas a ejecutables de confianza; ninguna entrada del diagnóstico permite ejecutar comandos arbitrarios.

- Las dependencias bloqueadas requieren PHP >= 8.4; usar una versión de PHP compatible con todo el `composer.lock`, preferentemente 8.4/8.5 en los entornos actuales. Extensiones y controladores PDO según base de datos.
- Servidor web compatible con Laravel, raíz pública correctamente configurada y HTTPS en producción. La detección HTTPS depende también de la configuración de proxies.
- Copia/restauración manual actual: MySQL/MariaDB, conexión individual sin prefijos ni opciones especiales, estructura admitida y clientes nativos compatibles. El soporte de conexiones con opciones especiales (por ejemplo ciertos TLS), otros motores o volcados de distintos motores requiere trabajo adicional. No se relajan las validaciones para aceptar conexiones no comprobadas.
- Restauración web: entorno Unix compatible con `/bin/sh`, `nohup`, `proc_open`, archivos privados y bloqueos compartidos entre PHP web y CLI, mantenimiento por archivos, sesiones locales y colas sync/database detenidas. El actualizador también depende del mantenimiento local, procesos nativos y permisos de archivos. Los scripts actuales de Composer de las fuentes PDF contienen herramientas de shell Unix (`make`, `rm`, `find`). No se han cambiado para evitar afectar la generación de documentos. Windows nativo, hosting restringido y arquitecturas distribuidas no están validados. El diagnóstico permite detectar varios de estos límites sin cambiar la configuración.
- El disco público y los archivos subidos no se incluyen en las copias SQL actuales. No se exportan ni importan copias de otra instalación en 1.6.0.

## Compatibilidad y alcance

Sin migraciones ni cambios en Composer/Vite. Las copias autenticadas 1.5.0 y 1.5.1 de la misma instalación son admisibles desde 1.6.0 si pasan las comprobaciones originales de firma, estructura, migraciones y destino. No se admiten SQL externos ni copias no autenticadas. Se conservan las exportaciones CSV existentes de Eventos y Contabilidad y la importación inicial de socios. No se agrega intercambio selectivo de socios/cuotas.

La versión 1.6.1 se reserva para exportar e importar copias portables de base de datos en otras instalaciones, con verificación de origen, claves, compatibilidad y sustitución del destino. La 1.6.2 ampliará el mecanismo a archivos de la asociación y recuperación integral, en origen y destino, manteniendo la configuración técnica local y evitando arrastrar sesiones y trabajos pendientes. Ambas pendientes de implementación y pruebas.

## Validación

Instalar primero en una instalación de pruebas independiente. Crear y descargar una copia y su manifiesto 1.5.1 antes de actualizar. Ejecutar el diagnóstico y comprobar modo claro/oscuro y acceso restringido. Probar un socio de baja ficticio con una cuota vigente pendiente, cobrarla y comprobar estado Activo, número y fecha de alta conservados, fecha de baja vacía, un solo ingreso y recibo original. Probar también el alta directa con cuota pagada, pago de periodo anterior/futuro, edición de cuota previamente pagada y cancelación conforme a las reglas actuales. Verificar y descargar copias 1.5.1 y 1.6.0. No volver a cobrar cuotas ya registradas para regularizar estados.

Desde un entorno local de pruebas con dependencias de desarrollo y base de datos desechable (nunca producción):

```sh
php tests/Support/restore-flow-simulation.php
php artisan test --compact tests/Feature/QuotaReactivationTest.php tests/Feature/QuotaResourcesTest.php tests/Feature/EnvironmentDiagnosticsTest.php tests/Feature/DatabaseRestoreWebTest.php tests/Feature/DatabaseBackupTest.php
```

La simulación no usa una base real. La sintaxis PHP y la simulación se verificaron durante la preparación del paquete; las pruebas Laravel/Filament y la prueba real en el servidor quedan pendientes. Copiar este documento manualmente al repositorio: el actualizador excluye `docs/`.
