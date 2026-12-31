# Instalar y actualizar AsoVec 1.8.0

## Elegir el procedimiento correcto

- **Instalación nueva:** descargar el código completo (repositorio o archivo de código de la versión), preparar una base de datos vacía y ejecutar `php install.php`. El asistente web realiza las migraciones y crea el administrador; después se activa la licencia antes de configurar la asociación.
- **Actualizar una instalación existente:** utilizar el actualizador de AsoVec y un paquete de actualización de confianza. No utilizar el instalador de primera instalación ni sobrescribir el `.env` existente.
- **Restaurar o trasladar datos:** utilizar las funciones autenticadas de copias de seguridad e importación disponibles en AsoVec. No confundir los ZIP de código con los ZIP de copia completa de datos.

## Requisitos

- Linux o macOS; PHP CLI y PHP web 8.4 o 8.5, con las extensiones declaradas en `composer.lock` y `pdo_mysql`. **Sodium con soporte Ed25519 es obligatorio tanto en PHP CLI como en PHP web.** Comprobar también las extensiones requeridas por las funciones opcionales que se vayan a utilizar, como las copias completas cifradas.
- Composer 2, acceso a las dependencias y permisos de escritura en el proyecto, `storage` y `bootstrap/cache`. No ejecutar como root salvo necesidad justificada del administrador del sistema.
- MySQL o MariaDB y una base de datos vacía para la primera instalación, con un usuario autorizado sobre ella.
- Nombre de dominio (por ejemplo, `miasovec.ejemplo.com` o `asovec.test` en local), con HTTPS en producción y raíz documental en `public/`. No instalar mediante `localhost` ni una dirección IP: no son dominios aptos para la licencia. Antes de abrir el asistente en un servidor público, restringir el acceso al administrador mediante el servidor web (por IP o autenticación temporal) hasta terminar la instalación. No exponer `.env`, `vendor` ni la raíz del proyecto.
- Node.js compatible con el proyecto y npm solo si faltan recursos frontend compilados o se solicita recompilarlos. El código validado incluye el manifiesto y sus recursos; Node 22 actualizado es una opción coherente con el entorno de desarrollo.

## Instalación nueva

1. Descargar el código fuente de la versión desde el repositorio o clonar la etiqueta publicada, en un directorio nuevo. Incluir los archivos ocultos, especialmente `.env.example`, y conservar `install.php`, `composer.lock` y los recursos compilados. No utilizar el paquete incremental de actualización como código de una instalación nueva.
2. Crear una base de datos vacía. No reutilizar la base de otra instalación.
3. Abrir la terminal en la raíz del proyecto y ejecutar con el PHP CLI adecuado:

   ```sh
   umask 022
   php install.php
   ```

4. Cuando aparezca `PREPARACIÓN COMPLETADA`, abrir el dominio por HTTPS. El asistente web permitirá introducir la conexión MySQL/MariaDB y crear el administrador. No ejecutar `migrate` ni `db:seed` manualmente antes del asistente.
5. Iniciar sesión con el administrador creado. En **Administración del sistema → Licencia**, facilitar el dominio y el identificador de instalación al emisor autorizado. Recibir y activar el archivo `.avlic` o el código de licencia. La licencia puede ser temporal (habitualmente 15 días desde su emisión) o permanente.
6. Completar la configuración inicial de la asociación y comprobar el acceso al escritorio. Retirar la restricción temporal de acceso cuando la instalación haya finalizado correctamente.
7. Configurar el planificador de Laravel y los servicios opcionales (correo, copias, etc.) según las necesidades de la asociación y las posibilidades del servidor.

El instalador crea `.env` con permisos restrictivos y una clave aleatoria de 32 bytes en formato Laravel. El asistente web conserva la responsabilidad de establecer la URL efectiva y las credenciales de base de datos. No modifica una clave existente. Verificar que PHP web puede leer `.env` y escribir en los directorios requeridos; en hosting compartido normalmente se ejecuta con el mismo usuario. No usar `chmod 777`.

### Licencia y dominio

La firma digital Ed25519 se comprueba localmente con la clave pública del emisor. AsoVec no necesita conectarse a un servicio de licencias. La clave privada y la herramienta de emisión no forman parte del código distribuido ni deben instalarse en el servidor de AsoVec.

La licencia está vinculada al nombre de dominio exacto y al identificador de instalación. Se presenta la información de solicitud en la pantalla de licencia; no se necesita compartir `.env`, contraseñas ni datos de la asociación. En instalaciones nuevas no se crea la asociación hasta activar una licencia válida. Para comprobar el estado, sin mostrar el código firmado:

```sh
php artisan asovec:license:status
```

La caducidad de las licencias temporales se comprueba con el reloj del sistema en UTC; no depende de la zona horaria de la asociación. Mantener el reloj correcto. Una licencia permanente puede sustituir una temporal del mismo dominio e instalación sin modificar los datos. No hay revocación remota ni garantía absoluta frente a modificaciones deliberadas del código o del sistema local.

Cuando no hay licencia válida, el administrador del sistema conserva el acceso a la activación, diagnóstico, copias y actualizador. Los módulos de gestión quedan bloqueados, incluidos sus accesos directos y las acciones Livewire. El bloqueo no borra los datos. El usuario ordinario debe contactar con su administrador.

Los archivos de la instalación se guardan en `storage/app/asovec-licensing` (directorio `0700`; archivos de licencia `0600`). Conservarlos fuera de la raíz pública y del repositorio. Guardar una copia privada independiente para recuperar **esa misma instalación**. No copiar el identificador a otra instalación ni reponer un marcador temporal antiguo para ampliar el periodo de prueba. En un dominio nuevo se solicita una licencia nueva. No regenerar ni eliminar el identificador para resolver un error de activación.

### Zona horaria y fotografías

La plantilla `.env.example` contiene:

```dotenv
ASSOCIATION_TIMEZONE=Europe/Madrid
```

Laravel y las conexiones SQL trabajan en UTC; las fechas y operaciones de negocio utilizan la zona horaria efectiva de la asociación. En la configuración de la asociación se puede elegir su zona horaria o mantener la de la instalación. Para otras zonas geográficas, utilizar el identificador de zona IANA correspondiente.

Las fotografías nuevas de socios se almacenan en `storage/app/member-photos-private`, fuera del directorio público, y se sirven mediante las rutas autorizadas de la aplicación. No se requiere un traslado de fotografías al instalar desde cero ni un enlace de `public/storage` hacia ese almacenamiento privado. El asistente crea el directorio de almacenamiento público necesario para los restantes recursos; no ejecutar `storage:link` de forma indiscriminada.

### Opciones del instalador CLI

- `php install.php --help`: muestra la ayuda.
- `php install.php --build-assets`: recompila los recursos incluso si ya existen. Requiere Node y npm; es apropiado si se duda de que los recursos incluidos correspondan al código. La comprobación del manifiesto detecta recursos ausentes, pero no demuestra por sí sola que estén actualizados.
- `php install.php --resume`: reintenta una preparación interrumpida únicamente si `.env` declara `APP_INSTALLED=false`, contiene una clave válida y coincide exactamente con `.env.example` salvo por esa clave. Si el asistente web ya modificó el archivo, se rechaza la reanudación automática. No altera el `.env` existente. No usar en una instalación que haya tenido datos o cuyo estado sea incierto.
- `php install.php --composer=/ruta/composer.phar`: usa un Composer alternativo. También admite un archivo PHP de Composer sin extensión `.phar`. El instalador lo ejecuta con el mismo PHP CLI que lo inició, aunque el PHP predeterminado del servidor sea distinto. Detecta `composer`, `composer2` y `composer.phar`; los envoltorios de shell no se admiten: indicar el archivo PHP/PHAR real.

El proyecto utiliza `livewire/flux`, no Flux Pro; no necesita credenciales de Flux Pro. Si en futuras versiones Composer necesita acceso a paquetes privados, configurar sus credenciales mediante el mecanismo habitual de Composer; no incorporar contraseñas ni tokens al repositorio. El instalador conserva los scripts oficiales de Composer, incluidos los de recursos de la aplicación; no utiliza `composer update` ni ignora requisitos de plataforma. Si aparecen avisos de fuentes PDF, comprobar posteriormente la generación de documentos.

### En un servidor

El procedimiento es el mismo por SSH. Si el alojamiento tiene varias versiones de PHP, utilizar el ejecutable CLI correspondiente a la versión web. El instalador ejecuta Composer con ese mismo PHP y antepone su directorio al PATH de los procesos hijos. Por ejemplo, en un entorno Hostinger que disponga de PHP 8.5 y dicho ejecutable de Composer:

```sh
/opt/alt/php85/usr/bin/php install.php --composer=/usr/local/bin/composer2
```

Verificar las rutas reales en cada alojamiento. Si una preparación nueva quedó interrumpida tras crear `.env`, añadir `--resume` únicamente cuando se cumplan las condiciones anteriores. La configuración de dominio, permisos, HTTPS, base de datos, credenciales de Composer y tareas programadas depende del proveedor. El instalador no realiza esas tareas ni cambia la configuración del servidor.

Windows nativo no está validado; los scripts actuales de Composer incluyen comandos Unix. Esta edición se limita a Linux y macOS. WSL requiere su propio entorno Linux y no se ha probado.

### Instalación local de prueba

Usar un directorio, dominio y base de datos distintos de cualquier instalación habitual. Es preferible utilizar Herd o Valet con un dominio local `.test`. Si se utiliza el servidor integrado para pruebas, configurar previamente un nombre de dominio local que resuelva a `127.0.0.1`, por ejemplo `asovec-prueba.test`, y utilizar ese nombre en el navegador (por ejemplo `http://asovec-prueba.test:8126`). Se puede levantar el servidor limitado a la interfaz de bucle local, sin el reinicio automático al modificar `.env`:

```sh
php artisan serve --host=127.0.0.1 --port=8126 --no-reload
```

La opción `--no-reload` evita que la escritura de `.env` por el asistente provoque la interrupción de la petición. El servidor de desarrollo sin esa opción reinició el proceso durante la prueba, dejando las tablas creadas pero no el administrador. No utilizar el servidor integrado de desarrollo como servidor de producción.

Si después de completar el asistente con `--no-reload` vuelve a aparecer la pantalla de instalación, comprobar primero que `APP_INSTALLED=true`, las 28 migraciones están aplicadas y el administrador existe. Si es así, detener el servidor de desarrollo y arrancarlo nuevamente para que recoja la configuración actualizada. No repetir la instalación.

## Actualizar una instalación existente a 1.8.0

El punto de partida recomendado es AsoVec 1.7.0 con sus 28 migraciones aplicadas, recursos públicos accesibles y fotografías privadas verificadas. La 1.8.0 no añade migraciones ni tablas: las licencias se almacenan de forma privada fuera de la base de datos. Si se parte de una versión anterior, actualizar primero a esa referencia y completar las comprobaciones correspondientes; consultar su historial en `CHANGELOG.md`.

### Antes de actualizar

1. Identificar la instalación y su base de datos; confirmar que se está operando en el destino correcto. Comprobar PHP CLI/web, Composer, Sodium con soporte Ed25519 en ambos entornos y disponibilidad de las herramientas de copia del motor SQL usado. Acordar la emisión de la licencia de cada instalación antes de actualizar: al terminar, los módulos de gestión estarán bloqueados hasta activarla.
2. Conservar fuera del directorio público una copia recuperable de los archivos, incluidos `.env`, código, recursos y almacenamiento, y del SQL. Verificar las copias; conservar también la clave `APP_KEY` de la instalación. No enviarla a terceros ni publicarla.
3. Comprobar que la instalación 1.7.0 está íntegra: sin migraciones pendientes, duplicidades contables incompatibles ni relaciones huérfanas. Las anomalías deben resolverse con una revisión del historial, no mediante borrados o renumeraciones automáticos.
4. Confirmar espacio disponible, permisos, ausencia de trabajos o restauraciones pendientes y una ventana de mantenimiento. Si el PHP CLI por defecto no coincide con el PHP web, seleccionar la ruta CLI correcta.
5. Verificar la huella SHA-256 del paquete de actualización frente a la huella publicada por quien lo distribuye. Un ZIP de origen desconocido no debe ejecutarse.

### Actualizador

Utilizar la opción de actualización de AsoVec, por archivo ZIP o URL HTTPS de confianza, con su huella. El actualizador validado realiza copia incremental, respaldo previo, mantenimiento, migraciones y limpieza de cachés; instala las dependencias cuando corresponde. No elimina archivos simplemente porque estén ausentes en un paquete parcial. No forzar que se omitan Composer o migraciones si son necesarios.

Conservar el `.env` y los datos de la instalación. En actualizaciones posteriores a 1.8.0 conservar también `storage/app/asovec-licensing` y verificar el estado de licencia después de actualizar. Las copias y preparaciones privadas tienen permisos restrictivos; los recursos estáticos públicos deben ser legibles para el servidor web. No aplicar permisos recursivos indiscriminados a todo el proyecto. El actualizador de esta versión normaliza temporalmente la máscara de creación durante la instalación de archivos y Composer y restaura la anterior después.

Tras el éxito, comprobar la versión 1.8.0, las 28 migraciones y la conservación de los datos. El administrador debe entrar en Licencia, obtener el dominio y el identificador que muestra la pantalla y solicitar la licencia correspondiente; activarla antes de comprobar el escritorio, CSS/JavaScript, operaciones habituales, PDF y copias. No se debe repetir el instalador ni reimportar la base de datos solo por el bloqueo de licencia.

Comprobar también la agrupación y el comportamiento de acordeón del menú lateral. Generar y verificar una copia nueva después de actualizar. Las funciones incorporadas en 1.7.0 (invitaciones, alta contextual de inscripciones, WhatsApp y sus plantillas, etc.) permanecen disponibles con licencia válida.

Si se detecta un fallo, conservar el diagnóstico y los respaldos y revisar el estado antes de reintentar o restaurar.

### Configuración horaria de una instalación antigua

El actualizador no sobrescribe `.env`. Si no existe todavía `ASSOCIATION_TIMEZONE`, añadirla manualmente en el destino con la zona correspondiente; para España peninsular:

```dotenv
ASSOCIATION_TIMEZONE=Europe/Madrid
```

Si la instalación ya tiene una zona adecuada, conservarla. No configurar `config('app.timezone')` para sustituir el reloj interno UTC. Limpiar la caché y comprobar los tres valores:

```sh
php artisan config:clear
php artisan tinker --execute='dump(config("app.timezone"), config("app.association_timezone"), \App\Services\AssociationClock::timezone());'
```

La zona elegida explícitamente en la asociación prevalece sobre la de la instalación.

### Trasladar las fotografías antiguas

Esta operación solo es necesaria cuando existen fotos de versiones anteriores en `storage/app/public/members/photos` (o en el almacenamiento público previsto por la instalación). No copiar ni mover los archivos a mano: deben actualizarse las referencias y comprobarse los archivos.

Después de realizar y verificar los respaldos y aplicar las migraciones, ejecutar desde la raíz con el PHP correcto:

```sh
php artisan asovec:photos-private
```

Si existen archivos pendientes, revisar el diagnóstico. En una ventana de mantenimiento y sin procesos que escriban datos:

```sh
php artisan down
php artisan asovec:photos-private --apply
php artisan asovec:photos-private
```

Confirmar que no quedan archivos públicos pendientes ni errores; comprobar las fichas y la visualización de fotos. Solo después, reactivar:

```sh
php artisan up
```

El comando de diagnóstico no cambia datos; el modo `--apply` traslada los archivos y actualiza las referencias. Los archivos huérfanos se preservan en almacenamiento privado para revisión. No eliminar manualmente las copias antiguas sin comprobar las referencias y el resultado del traslado.

Desde 1.7.0, en instalaciones nuevas las fotografías se guardan directamente en privado, por lo que este procedimiento de traslado no es necesario. Si una ficha conserva una referencia antigua sin archivo privado válido, el formulario no carga la referencia como una fotografía existente: permite editar otros datos y conserva la referencia hasta sustituirla por una nueva fotografía. No elimina archivos ni migra fotos de forma automática.

## Copias, recuperación y seguridad

- Las copias SQL autenticadas pueden comprobarse sin ejecutar el SQL mediante `php artisan asovec:restore NOMBRE.sql --check`.
- Una copia completa ZIP incluye datos y los archivos contemplados por su manifiesto; no equivale a una copia del código completo, de `.env`, del directorio privado de licencias o de toda la máquina. Las copias portables no incluyen la licencia ni la identidad de instalación: al restaurar se conserva la licencia del destino. Las copias protegidas `.asovec` requieren conservar el código de recuperación en un lugar seguro independiente de la copia.
- Utilizar las funciones de verificación, importación y restauración de AsoVec según el origen, versión y motor. La comprobación de un archivo no equivale a haber probado una restauración completa en un destino independiente.
- No ejecutar SQL de procedencia desconocida ni sobrescribir un destino operativo con pruebas de restauración. Mantener los respaldos y secretos fuera del repositorio y de la raíz pública.
- La 1.8.0 conserva el esquema y las 28 migraciones de 1.7.0. Se admite explícitamente el paso de copias de 1.7.0 a 1.8.0, siempre que se superen las comprobaciones de autenticidad, estructura, migraciones y destino aplicables; no se admite el sentido inverso. Las copias de 1.6.2 y anteriores requieren una versión de código y estructura compatible. Generar y verificar nuevas copias tras actualizar.

## Resolución de errores

Si el asistente web falla después de comprobar la conexión, no repetir la instalación a ciegas: el controlador actual escribe `APP_INSTALLED=true` antes de ejecutar migraciones y crear el administrador. Revisar primero el estado de la base de datos y de `.env`; comprobar si se han creado tablas y el administrador y consultar los registros del servidor y Laravel. Esta limitación permanece en 1.8.0. El asistente comprueba previamente que PHP web dispone de Sodium con soporte Ed25519 y que el dominio es apto para licencia. En una instalación de desarrollo exclusiva y desechable puede prepararse de nuevo un destino vacío después de identificar la causa. No aplicar ese procedimiento a una instalación con datos reales.

No ejecutar dos instaladores a la vez ni abrir el asistente mientras se prepara el proyecto. `install.php` no es una ruta web: se limita a CLI y debe quedar fuera de `public/`. Si detecta una instalación existente, mantenimiento o restauración pendiente, se detiene. No sustituir `.env`, no regenerar `APP_KEY` en una instalación existente y no borrar bases de datos para resolver errores.

Ante un fallo, leer el mensaje de Terminal. Si ya se creó `.env`, se trata inequívocamente de una instalación nueva sin completar y se cumplen las condiciones, repetir con `--resume` tras resolver la causa. Si falla el navegador, consultar los registros sin divulgar credenciales. Para actualizar una instalación ya operativa, utilizar el actualizador de AsoVec, no este script.
