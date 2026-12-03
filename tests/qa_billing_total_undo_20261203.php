<?php
declare(strict_types=1);

// Run only with the isolated MySQL fixture. Does not load application configuration.
require __DIR__ . '/../api/autoload.php';

use App\Models\Billing\AccountingMovementReader;
use App\Models\Billing\BillingModel;
use App\Services\Billing\BillingTotalUndoService;
use App\Utils\AccountingAudit;

$host = getenv('GROBO_QA_UNDO_HOST');
if (!$host || !preg_match('/^grobo-undo-db-[a-z0-9-]+$/D', $host)) {
    throw new RuntimeException('Missing isolated fixture hostname');
}
$db = new PDO("mysql:host=$host;dbname=grobo_undo_fixture;charset=utf8mb4", 'root', (string) getenv('GROBO_QA_UNDO_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true,
]);
if ($db->query('SHOW TABLES')->fetch()) {
    throw new RuntimeException('This test requires an empty fixture database');
}

function checkUndo(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function denied(callable $action, string $error = 'billing_undo_unavailable'): void {
    try {
        $action();
    } catch (RuntimeException $e) {
        if ($e->getMessage() === $error) return;
        throw $e;
    }
    throw new RuntimeException("Expected $error");
}

function undoTestActor(int $actor): void {
    $key = str_repeat('grobo-isolated-undo-fixture-', 2);
    putenv('JWT_SECRET=' . $key);
    $encode = static fn ($data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    $header = $encode('{"alg":"HS256"}');
    $claims = $encode(json_encode(['userId' => $actor, 'role' => 4, 'instId' => 4, 'exp' => time() + 600]));
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $header . '.' . $claims . '.'
        . $encode(hash_hmac('sha256', $header . '.' . $claims, $key, true));
}

$schema = [
    'CREATE TABLE bitacora (id_bitacora INT AUTO_INCREMENT PRIMARY KEY, id_usuario INT NOT NULL,
        accion VARCHAR(50), tabla_afectada VARCHAR(100), detalle TEXT, fecha_hora DATETIME)',
    'CREATE TABLE historialpago (IdHistoPago INT AUTO_INCREMENT PRIMARY KEY, IdInstitucion INT, IdFormA INT,
        TipoHistorial VARCHAR(40), IdUsrA INT, IdUsrAAdmin INT, Monto DECIMAL(16,2), fecha DATETIME)',
    'CREATE TABLE personae (IdPersonaA INT PRIMARY KEY, IdUsrA INT, NombreA VARCHAR(60), ApellidoA VARCHAR(60))',
    'CREATE TABLE tienetipor (IdUsrA INT, IdTipousrA INT)',
    'CREATE TABLE modulosactivosinst (IdInstitucion INT, IdModulosApp INT, Habilitado INT)',
    'CREATE TABLE modulosapp (IdModulosApp INT, NombreModulo VARCHAR(60))',
    'CREATE TABLE alojamiento (IdAlojamiento INT PRIMARY KEY, IdInstitucion INT, historia INT, IdUsrA INT, idprotA INT,
        IdTipoAlojamiento INT, CantidadCaja INT, PrecioCajaMomento DECIMAL(12,2), fechavisado DATE, hastafecha DATE,
        finalizado INT, totaldiasdefinidos INT, cuentaapagar DECIMAL(12,2), totalpago DECIMAL(12,2),
        KEY aloj_sede_historia (IdInstitucion, historia))',
    'CREATE TABLE formularioe (idformA INT PRIMARY KEY, IdInstitucion INT, tipoA INT, IdUsrA INT, estado VARCHAR(30), DerivadoActivo INT DEFAULT 0)',
    'CREATE TABLE tipoformularios (IdTipoFormulario INT PRIMARY KEY, categoriaformulario VARCHAR(50), exento INT, descuento INT)',
    'CREATE TABLE sexoe (idsexoA INT PRIMARY KEY, idformA INT, machoA INT, hembraA INT, indistintoA INT, totalA INT, organo INT)',
    'CREATE TABLE precioformulario (IdPrecioForm INT AUTO_INCREMENT PRIMARY KEY, idformA INT UNIQUE,
        precioanimalmomento DECIMAL(12,4), precioformulario DECIMAL(12,2), totalpago DECIMAL(12,2), fechaIniForm DATE)',
    'CREATE TABLE precioinsumosformulario (idPrecioinsumosformulario INT PRIMARY KEY, idformA INT UNIQUE,
        preciototal DECIMAL(12,2), totalpago DECIMAL(12,2))',
    'CREATE TABLE forminsumo (IdForminsumo INT PRIMARY KEY, idPrecioinsumosformulario INT,
        IdInsumo INT, cantidad INT, PrecioMomentoInsumo DECIMAL(12,4))',
    'CREATE TABLE formulario_derivacion (idformA INT, Activo INT, IdInstitucionDestino INT)',
];
foreach ($schema as $ddl) $db->exec($ddl);
$db->exec("INSERT INTO tipoformularios VALUES (1,'Animal vivo',2,0),(2,'Otros reactivos biológicos',2,0),(3,'Insumos',2,0)");
$db->exec("INSERT INTO formularioe VALUES (83,4,1,30,'Entregado',0),(84,4,2,31,'Entregado',0),(85,4,3,30,'Entregado',0),
    (86,4,1,30,'Entregado',0),(90,5,1,30,'Entregado',0)");
$db->exec('INSERT INTO sexoe VALUES (20,83,1,3,0,4,0)');
$db->exec("INSERT INTO precioformulario (idformA,precioanimalmomento,precioformulario,totalpago,fechaIniForm)
    VALUES (83,20,100,0,'2026-01-01'),(84,10,250,25,'2026-01-01'),(90,20,750,0,'2026-01-01')");
$db->exec('INSERT INTO precioinsumosformulario VALUES (4,85,NULL,0)');
$db->exec('INSERT INTO forminsumo VALUES (5,4,13,2,12.3456),(6,4,14,4,33.0001)');
$db->exec("INSERT INTO alojamiento VALUES
    (100,4,83,30,10,2,5,43,'2026-01-01',NULL,0,0,0,0),
    (101,4,39,30,10,2,2,43,'2026-01-01','2026-01-31',1,30,22,0),
    (102,4,39,30,10,2,3,43,'2026-01-31',NULL,0,0,78,0),
    (103,5,83,30,10,2,5,43,'2026-01-01',NULL,0,0,1200,0)");
$model = new BillingModel($db);
$service = new BillingTotalUndoService($db, $model);
$price = fn (int $seg) => (float) $db->query("SELECT cuentaapagar FROM alojamiento WHERE IdAlojamiento=$seg")->fetchColumn();
$form = fn (int $id) => $db->query("SELECT precioformulario FROM precioformulario WHERE idformA=$id")->fetchColumn();
$units = fn () => $db->query('SELECT PrecioMomentoInsumo FROM forminsumo ORDER BY IdForminsumo')->fetchAll(PDO::FETCH_COLUMN);
$payment = fn (int $inst, int $id, string $kind) => $db->prepare(
    'INSERT INTO historialpago (IdInstitucion,IdFormA,TipoHistorial) VALUES (?,?,?)')->execute([$inst,$id,$kind]);
$previousEvent = fn (string $kind, int $id, int $actor = 10) => $service->availability($kind, 4, $id, $actor);

undoTestActor(10);
checkUndo($previousEvent('ALOJ', 83) === null, 'No undo before an edit');
$service->save('ALOJ', 4, 83, 10, 40);
$auto = $previousEvent('ALOJ', 83);
checkUndo($price(100) === 40.0 && $auto['before']['mode'] === 'automatic', 'Automatic housing state is retained');
checkUndo($previousEvent('ALOJ', 83, 11) === null && $service->availability('ALOJ', 5, 83, 10) === null, 'Only original actor and institution see it');
denied(fn () => $service->revert('ALOJ', 4, 83, 11, $auto['change_id']));
denied(fn () => $service->revert('ALOJ', 5, 83, 10, $auto['change_id']));
$payment(4,83,'PAGO_INDIVIDUAL'); // same number, unrelated form
$payment(5,83,'PAGO_ALOJ'); // same number, other institution
$service->revert('ALOJ', 4, 83, 10, $auto['change_id']);
checkUndo($price(100) === 0.0 && $price(103) === 1200.0 && $previousEvent('ALOJ', 83) === null, 'Undo restores automatic mode only in its institution');
denied(fn () => $service->revert('ALOJ', 4, 83, 10, $auto['change_id']));
$audit = (new AccountingMovementReader($db))->page(4, ['search' => 'reversion_precio'], 1, 10);
checkUndo($audit['total'] === 1 && (int) $audit['rows'][0]['actor_id'] === 10
    && (float) $audit['rows'][0]['new_amount'] > 40
    && str_contains($audit['rows'][0]['detail'], 'M-' . $auto['change_id'])
    && !str_contains(json_encode($audit), 'total_undo'), 'One audit row links the original and does not expose internal snapshots');

$service->save('ALOJ', 4, 39, 10, 10.11);
$multi = $previousEvent('ALOJ', 39);
$service->revert('ALOJ', 4, 39, 10, $multi['change_id']);
checkUndo($price(101) === 22.0 && $price(102) === 78.0, 'Each prior segment is restored exactly, not reallocated');
$service->save('ALOJ', 4, 39, 10, 45);
$paid = $previousEvent('ALOJ', 39);
$payment(4,39,'PAGO_ALOJ');
$payment(4,39,'DEVOLUCION_ALOJ');
checkUndo($previousEvent('ALOJ', 39) === null, 'Payment and refund invalidate even if net paid is unchanged');
denied(fn () => $service->revert('ALOJ', 4, 39, 10, $paid['change_id']));

$service->save('ALOJ', 4, 83, 10, 40);
$old = $previousEvent('ALOJ', 83);
undoTestActor(11);
$service->save('ALOJ', 4, 83, 11, 50);
$service->save('ALOJ', 4, 83, 11, 40);
denied(fn () => $service->revert('ALOJ', 4, 83, 10, $old['change_id']));
$segment = $previousEvent('ALOJ', 83, 11);
undoTestActor(12);
AccountingAudit::transaction($db, fn () => AccountingAudit::change($db, 4, 12, 'CAMBIO_PRECIO', 'tramo', 100, 'Tarifa del tramo', 44, 43));
checkUndo($previousEvent('ALOJ', 83, 11) === null, 'Later segment edit invalidates undo even if the snapshot matches');
denied(fn () => $service->revert('ALOJ', 4, 83, 11, $segment['change_id']));

undoTestActor(10);
foreach ([['ANIMAL',83,100], ['REACTIVO',84,250], ['ANIMAL',86,null]] as [$kind,$id,$before]) {
    $service->save($kind, 4, $id, 10, 40);
    $change = $previousEvent($kind, $id);
    checkUndo($change !== null && (float) $form($id) === 40.0, 'Editable form has the undo');
    $service->revert($kind, 4, $id, 10, $change['change_id']);
    checkUndo($before === null ? $form($id) === false : (float) $form($id) === (float) $before, 'Exact total or previous absence of price row restored');
}
checkUndo((float) $db->query('SELECT totalpago FROM precioformulario WHERE idformA=84')->fetchColumn() === 25.0, 'Reverting a total leaves prior payments in place');
denied(fn () => $service->save('ANIMAL', 4, 90, 10, 400), 'billing_fijar_form_no_encontrado');
denied(fn () => $service->save('REACTIVO', 4, 83, 10, 10), 'billing_fijar_form_no_encontrado');

$beforeLines = $units();
$service->save('INSUMO', 4, 85, 10, 25);
$supply = $previousEvent('INSUMO', 85);
checkUndo($supply['before']['mode'] === 'automatic' && $units() !== $beforeLines, 'Editing supplies redetermines line prices');
$service->revert('INSUMO', 4, 85, 10, $supply['change_id']);
checkUndo($units() === $beforeLines && $db->query('SELECT preciototal FROM precioinsumosformulario WHERE idformA=85')->fetchColumn() === null, 'Restore exact supply unit prices and nullable header');
$service->save('INSUMO', 4, 85, 10, 17);
$supply = $previousEvent('INSUMO', 85);
$db->exec('INSERT INTO formulario_derivacion VALUES (85,1,4)');
checkUndo($previousEvent('INSUMO', 85) === null, 'Newly derived supply no longer offers undo');
denied(fn () => $service->revert('INSUMO', 4, 85, 10, $supply['change_id']));

$recent = $previousEvent('ANIMAL', 83);
checkUndo($recent === null, 'The last reversal is not another undo');
$service->save('ANIMAL', 4, 83, 10, 32);
$quantityChange = $previousEvent('ANIMAL', 83);
$db->exec('UPDATE sexoe SET totalA=5 WHERE idformA=83');
denied(fn () => $service->revert('ANIMAL', 4, 83, 10, $quantityChange['change_id']));
$db->exec("CREATE TRIGGER fail_price_journal BEFORE INSERT ON bitacora FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture journal unavailable'");
try {
    $service->save('ANIMAL', 4, 83, 10, 31);
    throw new RuntimeException('Expected journal failure');
} catch (PDOException $e) {
    checkUndo((float) $form(83) === 32.0 && !$db->inTransaction(), 'No orphan price when the accounting write fails');
}
checkUndo((int) $db->query('SELECT COUNT(*) FROM historialpago')->fetchColumn() === 4, 'Undo does not add or delete payments');
echo "OK: exact housing, animal, reagent and supply undo, conflicts, audit and transactional rollback.\n";
