# Instalar Asovec 1.6.1

Este procedimiento es para **instalaciones nuevas**, no para actualizar ni restaurar una instalación existente. El instalador CLI prepara Laravel; el asistente web sigue realizando la conexión a la base de datos, las migraciones y la creación del administrador.

## Requisitos

- Linux o macOS, PHP CLI y PHP web 8.4 o 8.5, con las extensiones requeridas por `composer.lock` y `pdo_mysql`.
- Composer 2, acceso a las dependencias y permisos de escritura en el proyecto, `storage` y `bootstrap/cache`. No ejecutar como root salvo necesidad justificada del administrador del sistema.
- MySQL o MariaDB y una base de datos vacía, con un usuario autorizado sobre ella.
- Dominio con HTTPS y raíz documental en `public/`. Antes de abrir el wizard en un servidor público, restringir el acceso al administrador mediante el servidor web (por IP o autenticación temporal), hasta finalizar la instalación. No exponer `.env`, `vendor` ni la raíz del proyecto.
- Node.js compatible con el proyecto y npm únicamente si faltan recursos frontend compilados o se solicita recompilarlos. El ZIP revisado incluye el manifiesto y todos sus recursos, por lo que la preparación normal no necesita Node.js. Node 22 actualizado es una opción coherente con el entorno CI del proyecto.

## Instalación

1. Descargar el ZIP oficial de Asovec y descomprimirlo en un directorio nuevo. Incluir los archivos ocultos, especialmente `.env.example`.
2. Crear una base de datos vacía. No reutilizar la base de otra instalación.
3. Abrir la terminal en la raíz del proyecto y ejecutar:

   ```sh
   php install.php
   ```

4. Cuando aparezca `PREPARACIÓN COMPLETADA`, abrir el dominio por HTTPS. El wizard permitirá introducir la conexión a MySQL/MariaDB y crear el administrador. No ejecutar `migrate` ni `db:seed` manualmente.
5. Completar la configuración de la asociación y comprobar el acceso. Retirar la restricción temporal de acceso cuando se haya completado correctamente el wizard. Conservar una copia privada y segura del `.env`.

El instalador crea `.env` con permisos restrictivos y una clave aleatoria de 32 bytes en formato Laravel. El wizard conserva la responsabilidad de establecer la URL efectiva y las credenciales de base de datos. No modifica una clave existente. Verificar que PHP web puede leer `.env` y escribir en los directorios requeridos; en hosting compartido normalmente se ejecuta con el mismo usuario. No usar `chmod 777`.

## Opciones

- `php install.php --help`: muestra la ayuda.
- `php install.php --build-assets`: recompila los recursos incluso si ya existen. Requiere Node y npm; es apropiado si se duda de que los recursos incluidos correspondan al código. La comprobación del manifiesto detecta archivos ausentes, no demuestra que los recursos estén actualizados.
- `php install.php --resume`: reintenta una preparación interrumpida únicamente si `.env` declara `APP_INSTALLED=false`, contiene una clave válida y coincide exactamente con `.env.example` salvo por esa clave. Si el wizard ya modificó el archivo, se rechaza la reanudación automática. No altera el `.env` existente. No usar en una instalación que haya tenido datos o cuyo estado sea incierto. Si el wizard ya empezó y falló, revisar primero el estado de la base de datos; no borrar nada automáticamente.
- `php install.php --composer=/ruta/composer.phar`: usa un Composer alternativo. También admite un archivo PHP de Composer sin extensión `.phar`. El instalador lo ejecuta con el mismo PHP CLI que lo inició, aunque el PHP predeterminado del servidor sea distinto. Detecta `composer`, `composer2` y `composer.phar`; los envoltorios de shell no se admiten: indicar el archivo PHP/PHAR real.

El código de Asovec 1.6.1 revisado (commit `57b8638`) utiliza `livewire/flux`, no Flux Pro; no necesita credenciales de Flux Pro. Si en futuras versiones Composer necesita acceso a paquetes privados, configurar sus credenciales mediante el mecanismo habitual de Composer; no incorporar contraseñas ni tokens al repositorio. El instalador conserva los scripts oficiales de Composer, incluidos los de recursos PDF; no utiliza `composer update` ni ignora requisitos de plataforma. Si aparecen avisos de fuentes PDF, comprobar posteriormente la generación de documentos.

## En un servidor

El procedimiento es el mismo por SSH. Si el hosting tiene varias versiones de PHP, utilizar el ejecutable CLI correspondiente a la versión web. El instalador ejecuta Composer con ese mismo PHP y antepone su directorio al PATH de los procesos hijos. Por ejemplo, en Hostinger con PHP 8.5:

```sh
/opt/alt/php85/usr/bin/php install.php --composer=/usr/local/bin/composer2
```

Si una preparación nueva quedó interrumpida tras crear `.env`, añadir `--resume` al comando. La configuración de dominio, permisos, HTTPS, base de datos, credenciales de Composer y tareas programadas depende del proveedor. El instalador no realiza esas tareas ni cambia la configuración del servidor. Para una distribución sin Node, publicar recursos compilados que correspondan exactamente a la versión del código.

Windows nativo no está validado; los scripts actuales de Composer incluyen comandos Unix. Esta edición se limita a Linux y macOS. WSL requiere su propio entorno Linux y no se ha probado.

## Seguridad y resolución de errores

Si el wizard falla después de comprobar la conexión, no repetir la instalación a ciegas: el controlador actual escribe APP_INSTALLED=true antes de ejecutar migraciones y crear el administrador. Revisar primero el estado de la base de datos y del .env. No ejecutar dos instaladores a la vez ni abrir el wizard mientras se prepara el proyecto. El archivo `install.php` no es una ruta web: se limita a CLI y debe quedar fuera de `public/`. Si detecta una instalación existente, mantenimiento o restauración pendiente, se detiene. No sustituir `.env`, no regenerar `APP_KEY` en una instalación existente y no borrar bases de datos para resolver errores.

Ante un fallo, leer el mensaje de la terminal. Si ya se creó `.env`, y se trata inequívocamente de una instalación nueva sin completar, repetir con `--resume` tras resolver la causa. Si falla el navegador, consultar `storage/logs/laravel.log` sin divulgar credenciales. Para actualizar una instalación ya operativa, utilizar el actualizador de Asovec, no este script.
