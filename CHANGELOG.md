# Historial de cambios de AsoVec

## 1.8.0

### Navegación y presentación

- Menú lateral reorganizado en Inicio, Socios y cuotas, Eventos y ventas, Contabilidad, Comunicaciones, Documentación, Configuración y Administración del sistema. Se conserva Actualizar en el menú de usuario.
- Comportamiento de acordeón: al abrir un grupo se cierran los demás; al navegar se conserva visible el grupo de la página activa. Los controles internos de subnavegación mantienen su comportamiento.
- Selector de archivos de licencia con presentación coherente con las copias de seguridad.

### Licencias de uso

- Activación independiente por dominio exacto e identificador de instalación, con licencias temporales o permanentes firmadas digitalmente mediante Ed25519. Validación local sin servicio de licencias externo; la clave privada de emisión no está incluida en AsoVec.
- Pantalla de administración del estado de licencia, solicitud de datos de activación, carga del archivo `.avlic` o del código recibido, aviso de caducidad próxima y renovación o sustitución por una licencia permanente.
- Los archivos de licencia, identidad y control temporal se guardan bajo permisos privados. Se detectan firmas manipuladas, dominio o instalación incorrectos, vencimientos y retrocesos relevantes del reloj observados localmente.
- Control de acceso en servidor para los módulos, documentos, comunicaciones y acciones Livewire, sin borrar datos cuando no hay licencia válida. El administrador del sistema conserva activación, copias, diagnóstico y actualización; los demás usuarios no pueden acceder a la recuperación administrativa.
- El instalador comprueba Sodium y el dominio antes de preparar datos. Después de crear el administrador y antes de configurar la asociación se activa la licencia. El control local no garantiza protección absoluta ante modificaciones deliberadas del código o reloj; no existe revocación remota.

### Actualización y recuperación

- Se mantienen las 28 migraciones de 1.7.0; no se modifica el esquema de datos ni se actualizan las versiones bloqueadas de las dependencias. Se declara Sodium como requisito obligatorio de PHP.
- Las copias portables de datos no incluyen la licencia ni el identificador de instalación. El actualizador y las restauraciones conservan los archivos de licencia del destino.
- Se admite explícitamente el paso de copias de 1.7.0 a 1.8.0 cuando la firma y las comprobaciones de estructura, migraciones y destino son correctas; no se admite el sentido inverso.

### Validaciones

- Comprobados en el entorno de desarrollo: navegación, emisión y activación temporal y permanente, control de acceso, revocación del acceso tras caducidad de una sesión Livewire abierta, recuperación administrativa sin licencia y copia completa sin archivos de licencia.
- Las pruebas específicas de la fase de requisitos y copias superaron 42 pruebas y 211 aserciones; una prueba histórica del instalador sigue omitida porque requiere una sesión HTTP completa. La validación final de distribución incluye instalación nueva, actualización real y comprobación de recuperación en destinos independientes.

## 1.7.0

**Validación funcional y de datos: 25 de diciembre de 2026.**

### Inscripciones y eventos

- Invitaciones gratuitas para socios, acompañantes y no socios. Conservan la tarifa exenta, el autor de la invitación y, opcionalmente, un motivo; el total exigible es cero, sin generar cobros ni devoluciones ficticios.
- Justificantes, fichas, totales y exportaciones adaptados para distinguir las invitaciones. Las inscripciones anteriores conservan sus datos económicos.
- Alta desde la relación de inscripciones de la ficha del evento, con evento preseleccionado y bloqueado, retorno a su ficha y comprobación de permisos, estado y plazo en servidor.
- Orden visual más coherente de las acciones en fichas, listados y relaciones; corrección de la disponibilidad de justificantes de cuotas conforme al estado y a la correspondencia contable.

### Comunicaciones

- Preparación individual de mensajes de WhatsApp desde socios y no socios, con normalización del teléfono, permiso específico y comprobación del consentimiento.
- Comunicación contextual desde cuotas e inscripciones, con acceso independiente a los documentos permitidos. Los PDF se descargan o consultan por separado: no se adjuntan automáticamente ni se exponen mediante enlaces públicos.
- Centro de comunicaciones con búsqueda, filtros de socios, cuotas e inscripciones, selección limitada a 50 destinatarios, mensaje común y revisión individual de mensajes personalizados.
- Apertura de conversaciones en otra pestaña mediante enlaces temporales, vinculados a la sesión y al usuario, con nueva comprobación de permisos, consentimiento y destinatario.
- Plantillas permanentes en Configuración → Plantillas → Plantillas de WhatsApp, con consulta, creación, edición, duplicación, archivo y reactivación, permisos diferenciados y variables de personalización. Se mantienen los ejemplos rápidos y se ofrecen solo las plantillas activas para cargar en el centro.
- El envío final es manual en WhatsApp, destinatario a destinatario. No hay envío automático, confirmación de entrega ni integración con una API de mensajería de pago.

### Privacidad y mantenimiento

- Una referencia obsoleta de fotografía no bloquea la edición del socio ni la sustitución por una fotografía privada nueva. Se conserva la referencia si se editan otros datos, y no se modifica la protección contra rutas manipuladas.
- Dos migraciones nuevas sobre las 26 de 1.6.2: datos de invitación en inscripciones y tabla de plantillas de WhatsApp.
- Esquema portable actualizado. Las nuevas copias incluyen las plantillas activas y archivadas. Las copias de esquemas anteriores requieren una versión de código y estructura compatible.

### Validaciones

- PHP 8.5.3 con MySQL 8.4.2 y PHP 8.4.3 con MariaDB 12.3.4: migración desde datos ficticios de la revisión anterior, conservación del historial contable, copia autenticada y restauración en cada motor; huellas del esquema portable y de migraciones coincidentes.
- Pruebas visuales de los flujos funcionales de invitaciones, acciones y comunicaciones en instalación SQLite aislada.
- Regresión antes de cambiar el número de versión y recompilar los recursos: **823 pruebas superadas, 1 omitida, 3.775 aserciones**. La prueba omitida es la conocida del instalador. Laravel Pint: 428 archivos correctos.
- Antes de poner en producción, verificar el paquete de distribución final, una instalación nueva y el recorrido de actualización desde 1.6.2.

## 1.6.2

**Validación de la versión: 22 de diciembre de 2026.**

Actualización de amplio alcance respecto a 1.6.1, resultado de la auditoría funcional y técnica de socios, cuotas, eventos, inscripciones, venta directa, contabilidad, documentación, privacidad, copias de seguridad, compatibilidad de motores y actualizador. Refuerza la integridad de los datos económicos tanto en los formularios como en los modelos, transacciones y restricciones de base de datos.

### Socios, no socios y datos bancarios

- Normalización de nombres y apellidos en mayúsculas desde el modelo, además de la presentación y validación de formularios.
- Revisión de formularios, fichas, listados y acciones de socios y no socios, con reorganización de campos y presentación homogénea de datos personales, de contacto, bancarios y SEPA.
- Flujo explícito para convertir un no socio en socio, preservando la identidad y las relaciones de la persona.
- Numeración automática de socios protegida mediante bloqueos transaccionales y sincronización con el mayor número existente; validación de límites y tratamiento de numeraciones históricas.
- Protección del contador de socios y de recibos en configuración: los campos de contador dejan de editarse libremente una vez establecida la asociación; el alta inicial permite definir los valores de partida.
- Protección del historial de cuotas e inscripciones frente a la eliminación de personas que lo tengan asociado.
- Control de modificaciones concurrentes de estado y bajas: no dar de baja automáticamente si hay cuotas pendientes con movimientos económicos que requieren revisión; cancelaciones de cuotas pendientes coherentes con el historial.
- Revisión de la importación de socios y los importes de cuotas asociados, con validación de importes y asistencia de numeración.
- Nuevo componente común de IBAN, con normalización, validación y formato legible en los formularios y fichas de socios y asociación.
- Gestión privada de fotografías: carga y captura en el formulario, presentación y descarga autorizadas desde la ficha; almacenamiento fuera del directorio público. Los registros de versiones antiguas disponen de un diagnóstico y traslado explícito mediante `asovec:photos-private`.

### Cuotas, tarifas y recibos

- Revisión de los flujos de alta, edición, cobro, aviso de pendiente, cancelación y consulta de cuotas en sus recursos y en las fichas de socio.
- Identidad del socio y datos históricos de las cuotas protegidos contra cambios incompatibles con el estado o los movimientos ya contabilizados.
- Importe determinado por el tipo de cuota, con distinción entre método habitual del socio y método de pago efectivamente registrado para la cuota.
- Validación de importes con un máximo de dos decimales, límites de almacenamiento y valor mínimo positivo para las cuotas y sus tarifas.
- Creación de nuevas cuotas con la tarifa vigente en el momento de la operación. Al modificar una tarifa, actualización de cuotas pendientes o vencidas sin movimientos asociados; conservación del importe histórico de cuotas pagadas, canceladas o vinculadas a movimientos.
- Bloqueos y comprobaciones contra cambios simultáneos de tarifas, cobros, cancelaciones, generación de cuotas y cambios del socio; detección de datos de formulario desactualizados.
- Restricción de periodos activos duplicados para un mismo socio; las cuotas canceladas conservan su historial y no bloquean la nueva cuota correspondiente cuando procede.
- Protección de cuotas con movimientos económicos frente a borrados y cambios retrospectivos; validación de transiciones de estado y prevención de ingresos repetidos. Una cuota cancelada no se cobra ni se reactiva modificando su estado: se crea una nueva según corresponda.
- Revisión de fechas de referencia, vencimientos, cobertura pagada vigente y estados del socio, así como del indicador de cuotas en el escritorio.
- Filtro por estados, con cuotas canceladas ocultas por defecto y opción de consultar todas.
- Comprobación de correspondencia entre cuota y movimiento de cobro/devolución antes de ofrecer recibos o justificantes; revisión de avisos de cuotas pendientes y de la numeración de recibos.

### Eventos, inscripciones y venta directa

- Revisión de formularios, estados y acciones de eventos; cancelación mediante una acción explícita en la ficha que registra el motivo, en lugar de tratarla como una edición ordinaria del estado.
- Protección frente al borrado de eventos o ventas especiales con historial de inscripciones, y frente al cambio de tipo de evento cuando ya existen inscripciones.
- Normalización del nombre del evento y protección de la generación concurrente de sus códigos mediante una tabla de bloqueos.
- Validación de precios, bonificaciones y recargos, incluidos los límites de dos decimales y bonificaciones que no excedan el precio base; detección de cambios concurrentes de tarifas.
- Revisión de búsquedas y selección de inscritos y socios patrocinadores, pantallas de inscripción y venta directa, fichas y listados relacionados.
- Conservación de los datos originales de una inscripción existente. Para alterar su identidad o sus datos originales, utilizar el procedimiento de cancelación y nueva inscripción, en lugar de alterar el historial.
- Validación de transiciones de estado, confirmaciones, cancelaciones, cobros y devoluciones; no confirmar registros cancelados ni generar ingresos duplicados. Bloqueos de las operaciones económicas y del evento para evitar condiciones de carrera.
- Cálculo de importes de registros y ventas en céntimos, con validaciones de valores, cantidades, descuentos, recargos, totales y desbordamientos.
- Filtro de inscripciones activas por defecto, con opción de ver todas y consultar el historial cancelado.
- Revisión de recibos de inscripción y devolución A4/A5, fechas, datos del patrocinador y correspondencia con los movimientos contables realmente registrados.

### Contabilidad y numeraciones

- Protección de referencias y claves foráneas que conservan el historial contable de socios, cuotas, eventos e inscripciones; rechazo del borrado de movimientos protegidos o de movimientos que conservan partidas relacionadas.
- Restricciones de unicidad para números de inscripción, recibos de cuotas y recibos manuales según su ámbito; protección de los contadores compartidos y de su correspondencia con las numeraciones históricas.
- Restricciones de unicidad para movimientos automáticos principales y secundarios. Controles transaccionales complementarios en los modelos y servicios para evitar dobles cobros o partidas duplicadas incluso ante operaciones concurrentes.
- Validación de importes manuales y automáticos, límites y decimales, con cálculos monetarios normalizados para evitar incoherencias entre totales, bonificaciones y recargos.
- Revisión de formularios de alta y edición, detalle, filtros, búsqueda y listado de movimientos, y de la asignación automática de numeración.
- Nuevos justificantes de transacción en PDF: A4 completo y copias A5 para la asociación y el interesado, con layout compartido y autorización de acceso.
- Servicios de desglose, relaciones y justificación de transacciones; enlace entre movimientos principales y partidas relacionadas en las fichas y acciones de impresión desde el listado.
- Validación de correspondencia de recibos con ingresos y devoluciones efectivamente contabilizados; protección del historial frente a operaciones de interfaz y de modelo que lo dejen inconsistente.

### Asociación, calendario y zona horaria

- Nuevo servicio central `AssociationClock` para fechas y horas de negocio. Laravel mantiene UTC internamente y las conexiones MySQL/MariaDB utilizan sesión UTC.
- Configuración `ASSOCIATION_TIMEZONE` en el entorno de instalación, con `Europe/Madrid` en `.env.example`, y opción `timezone` por asociación que prevalece si se especifica.
- Uso de la zona local en fechas de cuotas, cobros, inscripciones, documentos, mandatos, periodos y estados de los socios y eventos.
- Reprogramación de tareas diarias según la hora local de la asociación, con comprobación periódica y protección de ejecución repetida por día local; control de bloqueos durante restauraciones.
- Actualización de los métodos de pago, valores iniciales y presentación de los datos bancarios y fiscales de la asociación. Protección de los contadores y de la máscara de recibos históricos.
- Protección de la contraseña de correo en la configuración: ocultación y conservación de la contraseña ya guardada cuando el campo se deja vacío al editar.

### Acceso, privacidad, documentación y presentación

- Revisión de la autorización de usuarios y administradores, permisos de roles y acceso individual a recursos, tablas y relaciones; controles adicionales para páginas de impresión y generación de documentos.
- Restricción de la inscripción pública de usuarios y pruebas de acceso a recursos; controles de autorización en las rutas de descarga y generación PDF.
- Fotografías servidas mediante controlador autorizado y recurso privado; el disco `member_photos` no publica URLs directas al almacenamiento. Nuevas instalaciones guardan las imágenes directamente en privado.
- Revisión de plantillas de documentos y generación en función de su contexto, incluida la obligatoriedad de elegir una cuota cuando la plantilla necesita sus datos; nuevos servicios de contexto y variables de fechas.
- Revisión de etiquetas, consentimientos, mandatos SEPA y recibos; control de accesos y errores de generación.
- Páginas de error propias para códigos 403, 404, 419, 500 y 503; actualización de la ayuda integrada.

### Copias de seguridad y restauración

- Compatibilidad mejorada entre MySQL y MariaDB, incluida la identificación del motor real y selección de la herramienta nativa de copia y del cliente SQL de la familia correcta.
- Actualización del esquema portable y del lector de SQL externo para las nuevas restricciones, columnas generadas y relaciones contables; compatibilidad revisada de juegos de caracteres y collations.
- Verificación de manifiestos, autenticación, huellas y compatibilidad de destino antes de importar; control de jerarquías de movimientos y rechazo de copias externas sin los metadatos de compatibilidad requeridos. Las copias históricas conservan su ruta de restauración local cuando son compatibles con ella.
- Nuevas copias completas ZIP autenticadas que agrupan datos y archivos contemplados por su manifiesto: creación, descarga, verificación, importación y vistas de resultado desde el área administrativa, además de comandos CLI.
- Copias completas cifradas con extensión `.asovec`, mediante un código de recuperación independiente de `APP_KEY`; operaciones de generación, descarga y gestión privada. El código de recuperación debe conservarse por separado.
- Preparación de importación de ZIP, verificación previa y confirmación de restauración; coordinación entre la importación SQL y la publicación de archivos, sin sobrescribir archivos en el flujo de traslado cuando no corresponde.
- Refuerzo de bloqueos, preparación privada y exclusión mutua entre peticiones, copias completas, restauraciones e importaciones. Protección de credenciales de traslado y de los datos que no deben devolverse en formularios de error.
- Revisión de lanzamiento independiente de trabajos de restauración web y de la compatibilidad con entornos de PHP-FPM y alojamiento compartido.

### Actualizador de AsoVec

- Revisión del flujo de actualización por ZIP seleccionado y por URL HTTPS, validación de la huella SHA-256, preparación de una copia privada exacta del paquete y control de origen y tamaño.
- Validación estricta del inventario y estructura ZIP: entradas ambiguas, duplicadas, rutas o tipos conflictivos, archivos especiales, CRC, límites y espacio para extracción. Comprobaciones de los destinos antes de copiar.
- Bloqueos exclusivos con peticiones HTTP y restauraciones; proceso de actualización independiente de la petición web y seguimiento del resultado mediante su registro.
- Detección del PHP CLI adecuado en macOS y alojamiento compartido, coordinación con Composer y elección del ejecutable de respaldo compatible con el motor SQL.
- Copia incremental, respeto de archivos ajenos a un paquete parcial, verificación de versiones y dependencias, respaldo previo, mantenimiento, migraciones y limpieza de cachés. Evita reinstalar dependencias cuando no hay cambios y las versiones instaladas coinciden con `composer.lock`.
- Corrección de permisos: máscara de creación temporal `0022` al instalar el código y ejecutar Composer, restaurando la máscara original después. Evita que la publicación de los recursos CSS, JavaScript y fuentes de Filament herede una máscara privada `0077`; se mantienen privados los archivos de trabajo y respaldos.
- Recursos estáticos de Filament y Vite actualizados e incluidos para que las instalaciones no dependan de una recompilación frontend en el servidor cuando los recursos estén completos.

### Migraciones de base de datos

Se incorporan seis migraciones nuevas, para un total de 26 desde una instalación limpia:

| Migración | Finalidad |
|---|---|
| `2026_12_15_021611_protect_accounting_history_foreign_keys` | Proteger las relaciones del historial contable |
| `2026_12_15_234659_add_accounting_numbering_unique_indexes` | Proteger la numeración mediante índices únicos |
| `2026_12_16_004956_protect_unique_active_quota_periods` | Evitar duplicidad de periodos activos de cuotas |
| `2026_12_16_135222_protect_unique_automatic_accounting_transactions` | Evitar movimientos automáticos duplicados |
| `2026_12_17_130000_create_event_code_locks_table` | Bloqueos de numeración de eventos |
| `2026_12_18_200000_add_timezone_to_associations_table` | Zona horaria configurable por asociación |

Antes de actualizar instalaciones con datos históricos, revisar duplicidades y relaciones que puedan impedir las nuevas restricciones. No eliminar ni renumerar registros contables para forzar una migración sin estudiar su historial.

### Dependencias, desarrollo y validación

- Dependencias bloqueadas actualizadas, con Laravel 13.48.0, Filament 5, Livewire 4 y Flux UI 2; compatibilidad comprobada con PHP 8.4 y 8.5.
- Publicación de los recursos compilados de Vite, componentes y fuentes de Filament correspondientes a la versión. Los recursos fuente y archivos de configuración de desarrollo se conservan en el repositorio.
- Ampliación del conjunto de pruebas de 45 a 99 archivos de pruebas y soporte, incluyendo numeraciones, concurrencia, integridad económica, precisión monetaria, permisos, privacidad, importación, PDF, zona horaria, copias completas y restauración.
- Resultado reproducido en dos Mac: **666 pruebas superadas, 1 omitida, 2.773 aserciones**. La prueba omitida corresponde al fallo de conexión del asistente, que requiere una sesión HTTP completa. Las pruebas ordinarias usan SQLite en memoria; los escenarios independientes de concurrencia y motores se prueban en bases dedicadas.
- Actualización y comprobación funcional en macOS con MySQL y en dos entornos de prueba Hostinger con MariaDB. Comprobación de generación y descarga de copias SQL nativa y portable, ZIP completa y copia cifrada, y verificación de la copia SQL y huellas de los archivos descargados.
- Instalación nueva de principio a fin comprobada con PHP 8.5, MySQL y Valet HTTPS: 26 migraciones, administrador y asociación creados, permisos `600` en `.env`, UTC interno y `Europe/Madrid` efectivo; fotografía nueva almacenada directamente en privado sin traslados.
- La referencia de distribución usada para las pruebas de actualización contenía 495 archivos (sin datos, configuración real ni dependencias). El repositorio se consolidó además con los archivos de desarrollo y la plantilla `.env.example`.

### Consideraciones de actualización y limitaciones conocidas

- La actualización conserva el `.env` de cada instalación. En una instalación anterior, añadir `ASSOCIATION_TIMEZONE` si no existe, limpiar configuración y comprobar la zona efectiva; no cambiar el reloj interno UTC de Laravel.
- Si hay fotografías públicas antiguas, ejecutar primero `php artisan asovec:photos-private` y, tras respaldo y mantenimiento, el traslado con `--apply`. Verificar el diagnóstico posterior. No moverlas a mano.
- En una instalación nueva no se necesitan esos ajustes de migración de fotografías ni una edición manual de `.env` para la zona horaria predeterminada.
- El asistente web conserva la limitación previa de marcar `APP_INSTALLED=true` antes de finalizar migraciones y creación del administrador. Ante una interrupción, revisar el destino en lugar de repetir el asistente a ciegas. El servidor integrado de Laravel sin `--no-reload` puede reiniciarse al escribir `.env`; el recorrido completo se verificó con Valet.
- Las pruebas de actualización incluyeron el paquete corregido de permisos y una actualización real desde un actualizador anterior. La ejecución de una reinstalación real de dependencias desde el propio actualizador corregido no se ha demostrado en un recorrido independiente posterior.
- Consulte [INSTALL.md](INSTALL.md) para requisitos, instalación, actualización, recuperación y precauciones.

## 1.6.1

Versión de referencia anterior a esta auditoría, identificada con la etiqueta Git `v1.6.1` (commit `4c36c56`). Incorporó la corrección de la ejecución de Composer con la versión de PHP del instalador. Se conserva el historial previo en las etiquetas y commits del repositorio; este documento detalla la evolución de 1.6.1 a 1.6.2.
