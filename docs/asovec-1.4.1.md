# Asovec 1.4.1

Base: ZIP asovec-main(2).zip, versión 1.4.0.

## Eventos
- Por defecto se muestran inscripciones pendientes y confirmadas; el filtro Estado permite consultar canceladas o todas.
- Totales de base, recargo, bonificación y total; para ventas especiales también unidades por tarifa. El total se calcula con las columnas físicas, no con el atributo virtual total_amount.
- Exportar inscripciones activas (cabecera de página): todas las no canceladas.
- Exportar listado filtrado (tabla): respeta búsqueda y filtros, incluso canceladas si se seleccionan expresamente. Los totales son de los registros exportados, no necesariamente cobros.
- CSV UTF-8 BOM, punto y coma, importes con coma decimal y punto de miles, sin símbolo de moneda.

## Contabilidad
- Filtros inmediatos y origen dependiente: tipo de cuota y periodo real (inicio y fin), evento o venta con movimientos. Al cambiar origen se limpian detalles anteriores.
- Fecha contable, ingreso/gasto y método de pago independientes.
- Se conservan las transacciones principales; los hijos no se duplican en totales. El filtro «Contiene partida de» incluye devoluciones y filtra movimientos completos, no aísla el importe de la partida. Los totales son de movimientos completos. El desglose sigue visible en la tabla.
- Ingresos, gastos y saldo neto en tabla y CSV, con formato español. Búsqueda por recibo.

## Instalación
- Instalar ZIP incremental sobre 1.4.0 mediante actualizador, primero en local. Sin migraciones, cambios de Composer ni compilación CSS.
- Copiar manualmente .github/workflows/tests.yml y este documento al proyecto local: el actualizador excluye .github y docs. Revisar si ya se hizo el cambio de CI antes de copiar.
- GitHub CI: PHP 8.4/8.5, fail-fast false. No cambia composer.lock. El problema de atestación de Mago no está resuelto; no se deshabilita su verificación.
- Ejecutar `php artisan test --compact tests/Feature/AccountingFiltersTest.php tests/Feature/TransactionResourcesTest.php tests/Feature/EventRegistrationResourcesTest.php` (base de datos de pruebas aislada).
- Comprobar filtros, paginación, totales, exportación y devoluciones con Valet antes de desplegar.
