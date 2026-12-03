<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/autoload.php';

use App\Models\Billing\AccountingMovementReader;
use App\Models\Billing\BillingModel;
use App\Utils\AccountingAudit;

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Synthetic identity used by this isolated fixture only.
function sessionForQa(int $role, int $user): void {
    $key = str_repeat('qa-fixture-', 4);
    putenv('JWT_SECRET=' . $key);
    $header = rtrim(base64_encode('{"alg":"HS256"}'), '=');
    $payload = rtrim(base64_encode(json_encode(['userId' => $user, 'role' => $role, 'instId' => 4, 'exp' => time() + 600])), '=');
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $header . '.' . $payload, $key, true)), '+/', '-_'), '=');
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $header . '.' . $payload . '.' . $signature;
}

$dsn = getenv('GROBO_TEST_DSN') ?: 'sqlite::memory:';
$mysql = str_starts_with($dsn, 'mysql:');
if ($mysql && !str_contains($dsn, 'dbname=grobo_audit_qa')) {
    throw new RuntimeException('MySQL fixture must use the dedicated QA database.');
}
$db = new PDO($dsn, getenv('GROBO_TEST_USER') ?: null, getenv('GROBO_TEST_PASSWORD') ?: null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
if (!$mysql) {
    $db->sqliteCreateFunction('CONCAT_WS', static fn ($sep, ...$values) => implode($sep, array_filter($values, static fn ($v) => $v !== null)));
    $db->sqliteCreateFunction('NOW', static fn () => date('Y-m-d H:i:s'));
}
$id = $mysql ? 'INT PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY';
$suffix = $mysql ? ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
foreach (['historialpago','bitacora','personae','alojamiento','formularioe','dinero','institucion','insumo','tienetipor','modulosactivosinst','modulosapp'] as $table) {
    $db->exec("DROP TABLE IF EXISTS $table");
}
$db->exec("CREATE TABLE historialpago (IdHistoPago $id, IdUsrAAdmin INT, Monto VARCHAR(30), IdUsrA INT, IdFormA INT,
    fecha DATETIME, TipoHistorial VARCHAR(40), IdInstitucion INT, IdentificadorTransferencia VARCHAR(120), Comentario VARCHAR(255),
    ComprobantePdfNombre VARCHAR(255))$suffix");
$db->exec("CREATE TABLE bitacora (id_bitacora $id, id_usuario INT, accion VARCHAR(50), tabla_afectada VARCHAR(100),
    detalle TEXT, fecha_hora DATETIME)$suffix");
$db->exec("CREATE TABLE personae (IdPersonaA $id, IdUsrA INT, NombreA VARCHAR(60), ApellidoA VARCHAR(80))$suffix");
$db->exec("CREATE TABLE formularioe (idformA INT, IdUsrA INT, IdInstitucion INT)$suffix");
$db->exec("CREATE TABLE dinero (IdDinero $id, IdUsrA INT, IdInstitucion INT, SaldoDinero DECIMAL(18,4))$suffix");
$db->exec("CREATE TABLE alojamiento (IdAlojamiento INT PRIMARY KEY, historia INT, IdInstitucion INT, IdUsrA INT,
    cuentaapagar INT, totalpago DECIMAL(18,2), fechavisado DATE, hastafecha DATE, finalizado INT,
    CantidadCaja INT, PrecioCajaMomento DECIMAL(18,2), IdTipoAlojamiento INT)$suffix");
$db->exec("CREATE TABLE tienetipor (IdUsrA INT, IdTipousrA INT)$suffix");
$db->exec("CREATE TABLE modulosactivosinst (IdInstitucion INT, IdModulosApp INT, Habilitado INT)$suffix");
$db->exec("CREATE TABLE modulosapp (IdModulosApp INT, NombreModulo VARCHAR(60))$suffix");
$db->exec("CREATE TABLE institucion (IdInstitucion INT PRIMARY KEY, tituloprecios VARCHAR(50))$suffix");
$db->exec("CREATE TABLE insumo (idInsumo INT PRIMARY KEY, NombreInsumo VARCHAR(60), PrecioInsumo INT, IdInstitucion INT)$suffix");
$db->exec("INSERT INTO personae VALUES (1, 10, 'Ana', 'Operadora'), (2, 10, 'Duplicado', 'Importado'), (3, 30, 'Luis', 'Pagador')");
$db->exec("INSERT INTO tienetipor VALUES (10,4), (30,3)");
$db->exec("INSERT INTO alojamiento (IdAlojamiento,historia,IdInstitucion,IdUsrA,cuentaapagar,totalpago)
    VALUES (83,39,4,30,240,0), (84,39,4,30,60,0), (99,39,5,30,160,0)");
$db->exec("INSERT INTO alojamiento VALUES (91,78,4,30,NULL,0,'2026-12-01','2026-12-03',1,5,43,1)");
$db->exec("INSERT INTO institucion VALUES (4, 'Tarifas'), (5, 'Otra sede')");
$db->exec("INSERT INTO insumo VALUES (30, 'Sustrato', 10, 4), (31, 'Tarifa externa', 50, 5)");
$db->exec("INSERT INTO historialpago VALUES
    (101, 10, '200.25', 30, 0, '2026-12-02 12:00:00', 'CARGA_SALDO', 4, 'TX-1', 'Depósito', 'test.pdf'),
    (102, 10, '-10', 30, 0, '2026-12-02 13:00:00', 'CARGA_SALDO', 4, NULL, NULL, NULL),
    (103, 10, '24', 30, 39, '2026-12-02 14:00:00', 'PAGO_ALOJ', 4, NULL, 'Abono', NULL),
    (104, 10, '7', 30, 39, '2026-12-02 15:00:00', 'DEVOLUCION_ALOJ', 4, NULL, NULL, NULL),
    (105, 10, '999', 30, 39, '2026-12-02 16:00:00', 'PAGO_ALOJ', 5, NULL, NULL, NULL),
    (106, 0, '15', 30, 14, '2026-12-02 17:00:00', 'TIPO_VIEJO', 4, NULL, NULL, NULL)");
$db->exec("INSERT INTO bitacora VALUES
    (20, 10, 'LOGIN', 'usuarioe', 'Inicio de sesión', '2026-12-03 14:30:00'),
    (21, 10, 'UPDATE', 'alojamiento', 'Ajustó precio a 90 en tramo ID: 83', '2026-12-02 10:00:00'),
    (22, 10, 'UPDATE', 'alojamiento', 'Ajustó precio a 190 en tramo ID: 99', '2026-12-02 10:00:00'),
    (23, 10, 'UPDATE', 'alojamiento', 'Fijar total cuenta historia=88 inst=4 → 300 (admin 10)', '2026-12-02 10:00:00'),
    (24, 10, 'MOVIMIENTO_CONTABLE', 'contable:4', 'dato malformado', '2026-12-09 12:00:00')");

$insert = $db->prepare("INSERT INTO bitacora (id_usuario, accion, tabla_afectada, detalle, fecha_hora)
    VALUES (?, 'MOVIMIENTO_CONTABLE', 'contable:4', ?, '2026-12-02 17:05:00')");
$insert->execute([30, '{"operation":"IMPORTE_PEDIDO","concept":"Solicitud antes del filtro","reference":19}']);
$insert->execute([30, '{"operation":"CAMBIO_PRECIO","concept":"Registro no autorizado","reference":20,"actor_role":3}']);

foreach ([3, 7] as $profile) {
    sessionForQa($profile, 30);
    check(!AccountingAudit::canWrite(\App\Utils\Auditoria::getDatosSesion()), 'researcher and accountant cannot write');
    AccountingAudit::transaction($db, static function () use ($db) {
        AccountingAudit::change($db, 4, 30, 'IMPORTE_PEDIDO', 'pedido', 80, 'Solicitud no contable', null, 99);
        AccountingAudit::change($db, 4, 10, 'CAMBIO_PRECIO', 'tramo', 83, 'Autor no coincide', null, 99);
    });
}
sessionForQa(4, 10);
check(AccountingAudit::canWrite(\App\Utils\Auditoria::getDatosSesion()), 'administrator can write');
AccountingAudit::transaction($db, static function () use ($db) {
    AccountingAudit::change($db, 4, 10, 'CAMBIO_PRECIO', 'tramo', 83, 'Precio que cambió', 90, 240.75, 30,
        [['field' => 'Total del alojamiento', 'before' => 250, 'after' => 330.75]]);
    AccountingAudit::change($db, 4, 10, 'CAMBIO_PRECIO', 'tramo', 83, 'Sin cambios', 7, 7);
    AccountingAudit::change($db, 5, 10, 'TARIFA_PRECIO', 'tarifario', 50, 'Privado de otra institución', 1, 6);
});
try {
    AccountingAudit::transaction($db, static function () use ($db) {
        AccountingAudit::change($db, 4, 10, 'CAMBIO_PRECIO', 'tramo', 83, 'Esto revierte', 1, 2);
        throw new RuntimeException('rollback fixture');
    });
} catch (RuntimeException $e) {
    check($e->getMessage() === 'rollback fixture', 'rollback transaction');
}
$reader = new AccountingMovementReader($db);
$result = $reader->page(4, [], 1, 3);
check($result['total'] === ($mysql ? 8 : 6) && count($result['rows']) === 3 && $result['pages'] >= 2, 'one row per event, pagination and institution isolation');
$single = $reader->page(4, ['search' => 'P-101'], 50, 15);
check($single['total'] === 1 && $single['page'] === 1, 'exact movement search and out of range page');
$deposit = $single['rows'][0];
check($deposit['kind'] === 'INGRESO' && $deposit['actor'] === 'Ana Operadora' && $deposit['affected'] === 'Luis Pagador'
    && $deposit['receipt'] === 'test.pdf' && $deposit['note'] === 'Depósito', 'historic deposit details');
check($reader->page(4, ['type' => 'RETIRO'], 1, 15)['rows'][0]['movement_id'] == 102, 'withdrawal is not a deposit');
check($reader->page(4, ['type' => 'PAGO'], 1, 15)['rows'][0]['reference_type'] === 'alojamiento', 'housing payment');
check($reader->page(4, ['type' => 'DEVOLUCION'], 1, 15)['rows'][0]['movement_id'] == 104, 'refund');
check($reader->page(4, ['type' => 'OTRO'], 1, 15)['rows'][0]['actor'] === null, 'unrecorded actor stays unknown');
check($reader->page(4, ['search' => '%'], 1, 15)['total'] === 0, 'literal wildcard search');
check($reader->page(4, ['search' => 'revierte'], 1, 15)['total'] === 0, 'no history after a rollback');
check($reader->page(4, ['search' => 'Sin cambios'], 1, 15)['total'] === 0, 'no history for no-op');
check($reader->page(4, ['search' => 'otra institución'], 1, 15)['total'] === 0, 'no tenant data leak');
check($reader->page(4, ['search' => 'sesión'], 1, 15)['total'] === 0, 'general activity stays out');
foreach (['Solicitud no contable', 'Autor no coincide', 'Solicitud antes del filtro', 'Registro no autorizado'] as $excluded) {
    check($reader->page(4, ['search' => $excluded], 1, 15)['total'] === 0, 'admin movements only: ' . $excluded);
}
$change = $reader->cursor(4, ['search' => 'Precio que cambió'])->fetch();
check((int) $change['actor_role'] === 4 && (float) $change['previous_amount'] === 90.0 && (float) $change['new_amount'] === 240.75
    && json_decode($change['detail'], true, 512, JSON_THROW_ON_ERROR)[0]['field'] === 'Total del alojamiento', 'before/after and detail in the same CSV selection');
if ($mysql) {
    $legacy = $reader->page(4, ['search' => 'H-21'], 1, 15)['rows'][0];
    check($legacy['previous_amount'] === null && (float) $legacy['new_amount'] === 90.0 && (int) $legacy['reference_id'] === 83, 'legacy segment with only new price');
    check($reader->page(4, ['search' => 'H-22'], 1, 15)['total'] === 0, 'legacy tenant isolation');
    check($reader->page(4, ['search' => 'H-23'], 1, 15)['rows'][0]['new_amount'] == 300, 'legacy fixed housing bill explicitly scoped');

    $model = new BillingModel($db);
    $model->updateBalance(30, 4, 50, 10, 'NEW-TX', 'Carga prueba');
    $current = $reader->page(4, ['search'=>'NEW-TX'], 1, 15);
    check($current['total'] === 1 && (float) $current['rows'][0]['amount'] === 50.0
        && (float) $db->query('SELECT SaldoDinero FROM dinero WHERE IdUsrA=30 AND IdInstitucion=4')->fetchColumn() === 50.0, 'new deposits commit with one history row');
    $model->updateAlojamientoCuentaTotalPorHistoria(39, 450, 4, 10);
    $setTotal = $reader->page(4, ['search'=>'Total del alojamiento'], 1, 15)['rows'][0];
    check((float) $setTotal['previous_amount'] === 300.0 && (float) $setTotal['new_amount'] === 450.0, 'persisted housing total and one audit entry');
    check((int) $db->query('SELECT cuentaapagar FROM alojamiento WHERE IdAlojamiento=99')->fetchColumn() === 160, 'housing outside institution unchanged');
    $model->updateAlojamientoCuentaTotalPorHistoria(78, 40, 4, 10);
    $fromAuto = $reader->page(4, ['search'=>'#78'], 1, 15)['rows'][0];
    $autoDetail = json_decode($fromAuto['detail'], true, 512, JSON_THROW_ON_ERROR);
    check((float) $fromAuto['previous_amount'] === 430.0 && (float) $fromAuto['new_amount'] === 40.0
        && $autoDetail[0]['before'] === 'Cálculo automático' && $autoDetail[0]['after'] === 'Total manual',
        'snapshot takes the real billed amount before replacing an automatic calculation');
    $tariffs = new \App\Models\Precios\PreciosModel($db);
    $tariffs->updateTariff([['type' => 'insumo', 'id' => 30, 'precio' => 17], ['type' => 'insumo', 'id' => 31, 'precio' => 321]], 'Tarifas', 4);
    $rate = $reader->page(4, ['type' => 'TARIFA'], 1, 15);
    check($rate['total'] === 1 && (float) $rate['rows'][0]['previous_amount'] === 10.0
        && (float) $rate['rows'][0]['new_amount'] === 17.0 && (int) $db->query('SELECT PrecioInsumo FROM insumo WHERE idInsumo=31')->fetchColumn() === 50, 'scoped tariff adjustment');
}
try {
    $reader->page(0, [], 1, 15);
    throw new RuntimeException('missing institution accepted');
} catch (InvalidArgumentException $expected) {
}
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
$_GET = ['movements' => '1'];
ob_start();
(new \App\Controllers\BillingController($db))->exportAuditHistoryCsv();
$unauthenticated = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
check(http_response_code() === 401 && $unauthenticated['status'] === 'error', 'export stops after rejecting a missing session');
echo "OK: movements, actor, types, scoped search, CSV, rollback and history (" . ($mysql ? 'MySQL' : 'SQLite') . ").\n";
