<?php
declare(strict_types=1);

// Run in the isolated database fixture only. No GROBO configuration is loaded.
require __DIR__ . '/../api/autoload.php';

use App\Models\Billing\BillingModel;

if (getenv('GROBO_QA_PROTOCOL_PAYER') !== 'isolated-fixture') {
    throw new RuntimeException('Run only in the isolated MySQL fixture');
}
$db = new PDO('mysql:host=127.0.0.1;dbname=grobo_payer_fixture;charset=utf8mb4', 'root',
    (string) getenv('GROBO_QA_PROTOCOL_PAYER_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($db->query('SHOW TABLES')->fetchColumn()) {
    throw new RuntimeException('Fixture database must be empty');
}

foreach ([
    'CREATE TABLE formularioe (idformA INT PRIMARY KEY, IdUsrA INT, IdInstitucion INT, tipoA INT)',
    'CREATE TABLE protformr (idformA INT, idprotA INT, KEY by_form (idformA))',
    'CREATE TABLE protocoloexpe (idprotA INT PRIMARY KEY, IdUsrA INT, IdInstitucion INT)',
    'CREATE TABLE tipoformularios (IdTipoFormulario INT PRIMARY KEY, exento INT)',
    'CREATE TABLE institucion (IdInstitucion INT PRIMARY KEY, NombreInst VARCHAR(60))',
    'CREATE TABLE personae (IdUsrA INT PRIMARY KEY, NombreA VARCHAR(60), ApellidoA VARCHAR(60))',
    'CREATE TABLE precioformulario (idformA INT PRIMARY KEY, precioformulario DECIMAL(12,2), totalpago DECIMAL(12,2))',
    'CREATE TABLE precioinsumosformulario (idPrecioinsumosformulario INT PRIMARY KEY, idformA INT UNIQUE, preciototal DECIMAL(12,2), totalpago DECIMAL(12,2))',
    'CREATE TABLE insumo (idInsumo INT PRIMARY KEY, NombreInsumo VARCHAR(60), TipoInsumo VARCHAR(20))',
    'CREATE TABLE forminsumo (IdForminsumo INT PRIMARY KEY, idPrecioinsumosformulario INT, IdInsumo INT, cantidad INT, PrecioMomentoInsumo DECIMAL(12,2))',
    'CREATE TABLE dinero (IdUsrA INT, IdInstitucion INT, SaldoDinero DECIMAL(12,2), PRIMARY KEY (IdUsrA, IdInstitucion))',
    'CREATE TABLE historialpago (IdHistoPago INT PRIMARY KEY AUTO_INCREMENT, IdUsrAAdmin INT, Monto DECIMAL(12,2), IdUsrA INT, IdFormA INT, fecha DATETIME, TipoHistorial VARCHAR(50), IdInstitucion INT, CHECK (IdFormA <> 110))',
    'CREATE TABLE bitacora (id_usuario INT, accion VARCHAR(50), tabla_afectada VARCHAR(50), detalle TEXT, fecha_hora DATETIME)',
    'CREATE TABLE formulario_derivacion (IdFormularioDerivacion INT PRIMARY KEY, idformA INT, idformAOrigen INT, IdInstitucionOrigen INT, IdInstitucionDestino INT, Activo INT)',
    'CREATE TABLE facturacion_formulario_derivado (IdFacturacionFormularioDerivado INT PRIMARY KEY, IdFormularioDerivacion INT, idformA INT, IdInstitucionCobradora INT, IdUsrSolicitante INT, monto_total DECIMAL(12,2), monto_pagado DECIMAL(12,2), estado_cobro INT)',
] as $sql) {
    $db->exec($sql);
}
$db->exec("INSERT INTO personae VALUES (41,'Titular','Prueba'),(52,'Solicitante','Prueba'),(70,'Otro titular','Prueba')");
$db->exec("INSERT INTO institucion VALUES (4,'Origen ficticio'),(6,'Destino ficticio')");
$db->exec('INSERT INTO tipoformularios VALUES (1,2),(2,1)');
$db->exec('INSERT INTO dinero VALUES (41,4,764),(41,6,900),(70,4,25),(52,6,600)');
$db->exec('INSERT INTO protocoloexpe VALUES (1,41,4),(2,70,4),(3,NULL,4)');
$db->exec('INSERT INTO formularioe VALUES (100,52,4,1),(101,52,4,1),(102,52,4,1),(103,52,4,1),
    (104,52,6,1),(105,52,4,1),(106,52,4,2),(107,70,4,1),(108,52,4,1),(109,52,4,1),(110,52,4,1),
    (111,52,4,1),(112,52,4,1),(200,52,4,1),(201,52,6,1)');
$db->exec('INSERT INTO protformr VALUES (100,1),(101,1),(102,1),(103,3),(105,1),(105,2),(106,1),
    (108,2),(109,1),(110,1),(111,99),(112,1),(200,1),(201,2)');
$db->exec('INSERT INTO precioformulario VALUES (100,462,0),(101,80,30),(103,80,0),(104,80,0),
    (105,80,0),(106,80,0),(107,25,0),(108,80,0),(109,200,0),(110,80,0),(111,80,0),(112,80,0),(200,100,0)');
$db->exec('INSERT INTO precioinsumosformulario VALUES (1,102,99,0)');
$db->exec("INSERT INTO insumo VALUES (1,'Material ficticio','un.')");
$db->exec('INSERT INTO forminsumo VALUES (1,1,1,1,99)');
$db->exec("INSERT INTO historialpago (IdUsrAAdmin,Monto,IdUsrA,IdFormA,fecha,TipoHistorial,IdInstitucion)
    VALUES (91,30,52,101,NOW(),'PAGO_INDIVIDUAL',4)");
$db->exec('INSERT INTO formulario_derivacion VALUES (1,201,200,4,6,1),(2,200,200,4,6,1)');
$db->exec('INSERT INTO facturacion_formulario_derivado VALUES (1,1,201,6,52,60,0,1),(2,2,200,6,52,60,0,1)');

$model = new BillingModel($db);
$wallet = static fn (int $usr, int $inst = 4): float => (float) $model->getSaldoByInvestigador($usr, $inst);
$paid = static fn (int $id): float => (float) $db->query('SELECT totalpago FROM precioformulario WHERE idformA = ' . $id)->fetchColumn();
$history = static fn (int $id): array|false => $db->query('SELECT IdUsrA,IdUsrAAdmin,IdInstitucion,TipoHistorial,Monto FROM historialpago
    WHERE IdFormA = ' . $id . ' ORDER BY IdHistoPago DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);

function assertPayer(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function payerDenied(callable $call, string $expected): void {
    try { $call(); }
    catch (Throwable $e) {
        if (str_contains($e->getMessage(), $expected)) return;
        throw $e;
    }
    throw new RuntimeException('Expected rejection: ' . $expected);
}

$model->procesarAjustePago(100, 462, 'PAGAR', 91, 4);
assertPayer($wallet(41) === 302.0 && $wallet(41, 6) === 900.0 && $wallet(52) === 0.0 && $paid(100) === 462.0, 'Pay 462 from the holder wallet of 764');
$event = $history(100);
assertPayer((int) $event['IdUsrA'] === 41 && (int) $event['IdUsrAAdmin'] === 91 && (int) $event['IdInstitucion'] === 4, 'History identifies the holder, actor and institution');
$model->procesarAjustePago(100, 462, 'QUITAR', 91, 4);
assertPayer($wallet(41) === 764.0 && $paid(100) === 0.0 && $history(100)['TipoHistorial'] === 'DEVOLUCION', 'Refund to the same wallet');
payerDenied(fn () => $model->procesarAjustePago(101, 30, 'QUITAR', 91, 4), 'otra billetera');
assertPayer($wallet(41) === 764.0 && $paid(101) === 30.0, 'Legacy payment from another wallet is not reassigned');
$model->procesarAjustePago(101, 40, 'PAGAR', 91, 4);
$model->procesarAjustePago(101, 40, 'QUITAR', 91, 4);
assertPayer($wallet(41) === 764.0 && $paid(101) === 30.0, 'Holder portion of a mixed ledger remains refundable');

assertPayer((float)$model->getInsumoDetailById(102, 4)['saldoInv'] === 764.0, 'Supply detail displays the protocol holder balance');
$model->procesarAjustePagoInsumo(102, 99, 'PAGAR', 91, 4);
assertPayer($wallet(41) === 665.0 && $history(102)['TipoHistorial'] === 'PAGO_INS_INDIV', 'Protocol supplies use the holder too');
$model->procesarAjustePagoInsumo(102, 99, 'QUITAR', 91, 4);
assertPayer($wallet(41) === 764.0 && $history(102)['TipoHistorial'] === 'DEVOLUCION_INS_INDIV', 'Supply refund matches the payer');
$model->procesarAjustePago(107, 25, 'PAGAR', 91, 4);
assertPayer($wallet(70) === 0.0 && $paid(107) === 25.0 && (int)$history(107)['IdUsrA'] === 70, 'Only a genuinely standalone order uses the requester');

payerDenied(fn () => $model->procesarAjustePago(103, 10, 'PAGAR', 91, 4), 'titular de cobro definido');
payerDenied(fn () => $model->procesarAjustePago(105, 10, 'PAGAR', 91, 4), 'titular de cobro definido');
payerDenied(fn () => $model->procesarAjustePago(111, 10, 'PAGAR', 91, 4), 'titular de cobro definido');
payerDenied(fn () => $model->procesarAjustePago(104, 10, 'PAGAR', 91, 4), 'no pertenece');
payerDenied(fn () => $model->procesarAjustePago(106, 10, 'PAGAR', 91, 4), 'exento');
payerDenied(fn () => $model->procesarAjustePago(108, 10, 'PAGAR', 91, 4), 'Saldo insuficiente');
payerDenied(fn () => $model->procesarAjustePago(112, 100, 'PAGAR', 91, 4), 'supera la deuda');
payerDenied(fn () => $model->procesarAjustePago(110, 10, 'PAGAR', 91, 4), 'Check constraint');
assertPayer($wallet(41) === 764.0 && $paid(110) === 0.0 && $history(110) === false, 'Rollback restores the wallet and payment when history cannot be saved');

payerDenied(fn () => $model->procesarAjustePago(200, 60, 'PAGAR', 91, 4), 'recibió la derivación');
// The existing derived path uses the signed session actor for its audit log.
$secret = str_repeat('grobo-fixture-protocol-payer-', 2);
putenv('JWT_SECRET=' . $secret);
$enc = static fn ($raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
$token = $enc('{"alg":"HS256"}') . '.' . $enc('{"userId":91,"role":4,"instId":6}');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token . '.' . $enc(hash_hmac('sha256', $token, $secret, true));
$model->procesarAjustePago(201, 60, 'PAGAR', 91, 6);
assertPayer($wallet(41, 6) === 840.0 && $wallet(41) === 764.0 && $wallet(52, 6) === 600.0
    && (int)$history(201)['IdUsrA'] === 41 && $history(201)['TipoHistorial'] === 'PAGO_INDIVIDUAL_DERIV', 'Derived order uses original holder in the billing institution');

echo "OK: protocol payer, exact debit and refund, requesters, tenancy, supplies, derived orders, historical attribution, and rollback.\n";
