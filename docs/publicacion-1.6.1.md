# Asovec 1.6.1 — Publicación y notas de versión

## Novedades

- Copias SQL autenticadas mediante manifiesto JSON e importación externa entre instalaciones de la misma versión y esquema compatible, tanto MySQL como MariaDB.
- Credencial cifrada temporal para verificar la copia de origen, con código de apertura separado. Se conserva la clave y la configuración técnica del destino; se desactiva el envío de correo, se restablecen los campos de doble factor de usuarios importados y se invalidan sesiones.
- Importación externa web directa y alternativa CLI; copia preventiva autenticada, recuperación automática y recuperación de emergencia. La restauración local continúa disponible.
- Corrección de equivalencias textuales de juegos de caracteres en la comprobación de estructura nativa.
- Mejora de los selectores de archivos y del progreso de subida del actualizador; listados CSV de inscripciones con socios primero y orden por apellidos y nombre.
- Retirada del formato experimental AVP y de la variable experimental de cruce de motores. Sin migraciones ni dependencias nuevas respecto a la base 1.6.0 utilizada.

## Documentación y límites

Véase [copias SQL externas](copias-portables-1.6.1.md), [retirada de AVP](retirada-avp-1.6.1.md) y [actualizador](actualizador.md). Los SQL y sus manifiestos contienen o protegen datos sensibles: custodiarlos en privado. La importación sustituye datos, no los fusiona. Los documentos y adjuntos físicos no se incluyen en el SQL. El doble factor no se incorpora como nueva función. No compartir la credencial junto al código ni publicar copias, claves o `.env` en GitHub.

Validación manual comunicada por el responsable de las pruebas: 217 comprobaciones satisfactorias de los cuestionarios finales, acumuladas en distintas revisiones; no equivalen a 217 pruebas automatizadas independientes. Recuperación automática y de emergencia probadas en MySQL; restauración local CLI en MySQL y web en MariaDB sobre Hostinger. El lanzador web local en macOS presenta una limitación conocida: utilizar CLI. Windows nativo, restauración CLI de MariaDB y recuperación automática ante fallo provocado en MariaDB no cuentan con prueba específica en esta campaña. No se garantiza el comportamiento en cualquier alojamiento ni con cualquier volumen de datos.

## Consolidación y despliegue

1. En el repositorio de desarrollo real, conservar los cambios propios y revisar `git status --short`. Incorporar los archivos del paquete acumulativo definitivo (incluidos `docs/`), sin sustituir el repositorio entero. El actualizador web excluye documentación y pruebas, por lo que su instalación no equivale a consolidar el repositorio.
2. Si el repositorio contiene restos AVP, aplicar exclusivamente la lista de retirada documentada. Revisar `git diff`, `git diff --check`, archivos nuevos y eliminados. No incluir cambios temporales de fallo provocado, archivos privados, copias, credenciales ni datos de pruebas.
3. Ejecutar las simulaciones autónomas descritas en la guía y las pruebas Laravel en una instalación aislada con dependencias de desarrollo y base de datos de pruebas. Revisar los resultados antes de publicar.
4. Commit y push de la versión 1.6.1; revisar la ejecución de GitHub Actions y descargar el ZIP completo del commit definitivo. Usar ese ZIP, no un incremental de desarrollo, para la actualización final de producción. Probar ese mismo ZIP primero en una instalación de pruebas y comprobar versión, diagnóstico, copias, autenticación, socios, cuotas, eventos y contabilidad.
5. Antes de actualizar producción 1.6.0, descargar y custodiar una copia SQL con manifiesto y copia de archivos importantes. Confirmar destino, detener escritores externos y comprobar que no existe recuperación pendiente. Actualizar con el ZIP completo mediante el actualizador habitual. Comprobar versión, acceso, datos, configuración de correo y nueva copia SQL/manifiesto. No realizar una importación externa ni restauración real en producción como simple prueba. Ante error, conservar los registros y no forzar la salida del mantenimiento.

El ZIP acumulativo no es el ZIP oficial de GitHub: este último debe generarse desde el repositorio revisado y publicado.
