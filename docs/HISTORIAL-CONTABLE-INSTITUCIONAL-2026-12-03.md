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

## Deshacer un cambio de total en Facturación

Los modales de alojamientos, animales, reactivos e insumos muestran **Deshacer** después de guardar un total y al reabrir ese registro si el cambio todavía es reversible. Solo puede hacerlo quien guardó el último cambio, dentro de la misma institución y con permiso de edición.

- El asiento de cambio guarda de forma interna el estado anterior de los importes. Para alojamientos se restaura el valor de cada tramo, incluido el cálculo automático. En insumos se restauran el total y los precios unitarios anteriores de las líneas.
- Se verifica el identificador del cambio y el estado vigente dentro de la transacción. Una edición posterior, un pago o una devolución del mismo registro invalida el cambio anterior. Los cambios guardados sin esta información no ofrecen reversión.
- Se agrega un asiento de reversión enlazado al anterior (`M-…`). No se modifica el histórico, ni se cambia ningún pago o saldo de billetera. No requiere migración.

La prueba `tests/qa_billing_total_undo_20261203.php` usa únicamente una base MySQL aislada con datos ficticios.
