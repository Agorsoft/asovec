# MiAsovec — Gestión de Asociaciones

**Versión: 1.8.0**

AsoVec es una aplicación web para la gestión integral de asociaciones: socios y no socios, cuotas, eventos e inscripciones, ventas directas, contabilidad y documentación.

## Características principales

- **Socios y no socios:** fichas, estados, numeración, importación masiva y conversión de no socio a socio. Fotografías almacenadas de forma privada.
- **Cuotas:** tipos y periodos, cobros, cancelaciones, avisos y recibos PDF, con protección del historial económico.
- **Eventos, inscripciones y venta directa:** tarifas, bonificaciones, recargos, aforo, cobros, devoluciones, justificantes e invitaciones gratuitas con trazabilidad de la tarifa exenta. Alta de inscripciones desde la ficha del evento.
- **Contabilidad:** movimientos manuales y automáticos, relaciones entre partidas, filtros y justificantes PDF A4/A5.
- **Datos bancarios y SEPA:** validación de IBAN, mandatos y documentos descargables.
- **Documentación:** plantillas DOCX, generación PDF, consentimientos y etiquetas postales.
- **Comunicaciones:** preparación de mensajes por WhatsApp desde las fichas, cuotas e inscripciones y un centro de comunicaciones con selección de destinatarios y plantillas reutilizables.
- **Administración:** usuarios, permisos por rol, autenticación de dos factores, configuración horaria de la asociación y licencias temporales o permanentes.
- **Navegación:** menú lateral agrupado por áreas de trabajo y comportamiento de acordeón; mantiene accesible el grupo de la página actual.
- **Mantenimiento:** copias SQL nativas y portables, copias completas ZIP y cifradas, verificaciones y actualizador integrado.

El envío por WhatsApp se realiza manualmente, conversación por conversación, después de revisar el destinatario y el mensaje. AsoVec no usa una API de envío masivo, no envía automáticamente, no confirma la entrega y no adjunta automáticamente documentos privados. Requiere que el operador disponga de acceso a WhatsApp y que el destinatario tenga teléfono válido y consentimiento vigente.

## Requisitos

| Componente | Requisito |
|---|---|
| PHP | 8.4 o 8.5, tanto CLI como web |
| Dependencias PHP | Composer 2 y extensiones exigidas por `composer.lock`, además de `pdo_mysql`; Sodium con Ed25519 obligatorio en CLI y web |
| Base de datos | MySQL o MariaDB; para una instalación nueva, base vacía e independiente |
| Sistema | Linux o macOS |
| Servidor web | Raíz documental `public/`; dominio exacto (no IP ni `localhost`), HTTPS en producción |
| Node.js y npm | Solo para recompilar los recursos frontend; usar una versión compatible con `package-lock.json` (Node 22 actualizado es una opción) |

La validación de Composer comprueba las extensiones declaradas en las dependencias; no sustituye las comprobaciones de las funciones opcionales de AsoVec (por ejemplo, las copias cifradas). Revisar también el diagnóstico del entorno de la aplicación.

## Instalación nueva

Descargar o clonar el repositorio completo en un directorio nuevo, crear una base de datos vacía y ejecutar desde la raíz:

```bash
php install.php
```

El instalador prepara `.env` con una clave propia y permisos restrictivos, instala las dependencias bloqueadas y verifica los recursos frontend. Cuando muestre `PREPARACIÓN COMPLETADA`, abrir el dominio mediante el servidor web, completar el asistente y crear el administrador. A continuación, activar la licencia y configurar la asociación.

No se deben ejecutar migraciones ni cargar seeders manualmente antes del asistente. Tampoco es necesario trasladar fotografías antiguas en una instalación nueva. Por defecto, la zona horaria de la instalación es `Europe/Madrid`, mientras Laravel trabaja internamente en UTC.

Consultar [INSTALL.md](INSTALL.md) para el procedimiento completo y las precauciones del instalador.

## Activación y licencias de uso

En **Administración del sistema → Licencia**, consultar el dominio y el identificador de instalación para solicitar una licencia. Activar el archivo `.avlic` o el código recibido. Se admiten licencias temporales (normalmente 15 días desde la emisión) y permanentes, firmadas digitalmente con Ed25519. La aplicación valida la firma localmente; no requiere un servicio de licencias en Internet.

Sin licencia válida, los módulos de gestión no están disponibles; el administrador del sistema conserva las opciones de activación, diagnóstico, copias y actualización. Los datos no se eliminan. La clave privada de emisión nunca forma parte de la aplicación distribuida. Las copias portables no incluyen la licencia ni la identidad de la instalación. Una restauración conserva la licencia del destino.

El control de activación no impide absolutamente que alguien con acceso a los archivos PHP modifique el código. Conservar los archivos privados de licencias para recuperar la misma instalación y no trasladarlos a otra. Las instrucciones se detallan en [INSTALL.md](INSTALL.md#licencia-y-dominio).

## Actualización de una instalación existente

Usar el actualizador integrado de AsoVec y el paquete de actualización oficial, no el instalador de primera instalación ni el ZIP del código fuente de GitHub como sustituto del paquete preparado para actualizar.

Antes de aplicar la actualización, conservar un respaldo verificado de la base de datos, archivos de la instalación y fotografías. La versión 1.8.0 mantiene las 28 migraciones de 1.7.0. Actualizar desde 1.7.0 y activar una licencia para esa instalación antes de volver a trabajar. Las actualizaciones posteriores conservan la licencia. Las copias de 1.7.0 pueden recuperarse en 1.8.0 si superan las comprobaciones de compatibilidad y autenticidad correspondientes; no se admite el sentido inverso. Los pasos se indican en [INSTALL.md](INSTALL.md#actualizar-una-instalación-existente-a-180).

El historial de la versión se encuentra en [CHANGELOG.md](CHANGELOG.md).

## Desarrollo y pruebas

En una copia dedicada al desarrollo, con su configuración y base de datos propias:

```bash
composer install --no-interaction --prefer-dist
```

Para preparar una base de datos nueva, seguir el flujo del instalador descrito en `INSTALL.md`. Si se modifica el frontend, instalar las dependencias de Node y recompilar con:

```bash
npm ci
npm run build
```

Las pruebas automatizadas utilizan SQLite en memoria. Tras asegurarse de estar en un entorno de desarrollo y sin configuración de producción cacheada:

```bash
php artisan config:clear
env APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= DATABASE_URL= APP_INSTALLED=true php artisan test --compact
```

Las pruebas independientes de concurrencia y compatibilidad de motores requieren sus propios destinos de prueba; no deben ejecutarse sobre una base de datos de una asociación real.

## Comandos útiles

| Comando | Finalidad |
|---|---|
| `php artisan migrate:status` | Consultar las migraciones |
| `php artisan asovec:license:status` | Consultar el estado de licencia sin mostrar el código firmado |
| `php artisan events:update-statuses` | Actualizar estados de eventos |
| `php artisan asovec:backup` | Generar una copia privada SQL |
| `php artisan asovec:restore NOMBRE.sql --check` | Verificar una copia SQL autenticada, sin ejecutar el SQL |
| `php artisan asovec:backup-full --help` | Consultar las opciones de copia completa ZIP |
| `php artisan asovec:backup-full-protect --help` | Consultar las opciones de cifrado de una copia completa |
| `php artisan asovec:backup-full-import --help` | Consultar las opciones de importación de una copia completa |
| `php artisan asovec:photos-private` | Diagnosticar fotografías antiguas pendientes de traslado; sin cambios |
| `php artisan app:update --help` | Consultar las opciones del actualizador |

La restauración, la importación y el traslado de fotografías que modifican datos requieren las precauciones de mantenimiento y respaldo descritas en la aplicación y en la guía de instalación. Para las tareas programadas, configurar el planificador de Laravel de forma apropiada a cada servidor.

## Stack técnico

Laravel 13 (13.48.0 en el conjunto de dependencias de esta versión), Filament 5, Livewire 4, Flux UI 2, Alpine.js, Tailwind CSS 4, Laravel Fortify, dompdf, TCPDF / tc-lib-pdf, PhpWord y Pest 4.

## Licencia

Uso privado. Todos los derechos reservados.
