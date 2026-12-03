# Historial contable institucional

La pantalla lista un movimiento por fila, ordenado por fecha y hora. Las personas no forman un listado. El responsable figura en la fila, y el titular de la cuenta, cuando corresponde, solamente en el detalle.

- Los ajustes nuevos registran al autor y al perfil con el que actuó. Solo los operadores habilitados de Facturación pueden modificar importes. Contador conserva acceso de lectura y las solicitudes de investigadores no son ajustes. No se asigna retroactivamente un perfil a los movimientos antiguos.
- Los ingresos, retiros, pagos y devoluciones se leen de `historialpago`. El débito de billetera que paga un pedido no genera una segunda fila.
- Los importes registrados o actualizados en pedidos y facturación derivada, las anulaciones de facturación derivada, los cambios de monto de alojamientos y los cambios de tarifas se guardan en `bitacora` bajo la acción `MOVIMIENTO_CONTABLE` y un ámbito institucional exacto `contable:<id>`. Se guardan en la transacción de la operación. La diferencia entre valores anterior y nuevo es un cambio de importe, no una entrada/salida de dinero.
- Para fijar el total de un alojamiento se registran los importes visibles antes y después. Si no había un total manual, el anterior es el cálculo de Facturación capturado durante la operación. Se anotan también cambios del origen del importe y del reparto manual entre tramos.
- Solo se recuperan las notas previas de cambios de precio de alojamiento cuando la institución está explícita o se puede identificar por el ID del tramo. Si no se guardó el importe anterior, queda como «No registrado». No se leen accesos, cambios de usuarios ni actividad general.
- IDs `P-` son pagos/saldos, `M-` son movimientos contables estructurados y `H-` son notas recuperadas. Buscar por el ID completo evita confundir números de movimientos, historias y tramos.
- La exportación usa el mismo filtro y alcance institucional, sin limitarse a la página visible. Los endpoints conservan su respuesta anterior para consumidores que no solicitan `movements=1`.
- No hay migración de datos. El orden recomendado de despliegue es backend y luego frontend.

Pruebas de referencia: `tests/qa_accounting_movements_20261203.php` (SQLite y MySQL aislado) y `tests/qa_facturacion_rutas_20261203.mjs` (navegador, tabla, paginación, filtros y exportación).
