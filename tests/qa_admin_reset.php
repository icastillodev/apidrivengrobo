<?php
declare(strict_types=1);
// Ejecutar con el socket privado de una instancia de prueba. Solo se usan tablas temporales.
require dirname(__DIR__) . '/api/autoload.php';
use App\Models\Auth\AuthModel;
use App\Models\Auth\AuthService;
use App\Models\Services\MailService;
use App\Models\User\AdminPasswordReset;

function check(bool $ok, string $msg): void { if (!$ok) throw new RuntimeException($msg); }

$socket = getenv('GROBO_TEST_SOCKET');
if (!$socket || !str_starts_with($socket, '/tmp/grobo-qa-')) throw new RuntimeException('Requiere instancia aislada de prueba');
$db = new PDO("mysql:unix_socket=$socket;dbname=test;charset=utf8mb4", get_current_user(), '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
foreach ([
    'institucion' => 'IdInstitucion INT PRIMARY KEY, NombreInst VARCHAR(32), NombreCompletoInst TEXT, DependenciaInstitucion INT, Web TEXT, Logo TEXT',
    'usuarioe' => 'IdUsrA INT PRIMARY KEY, UsrA VARCHAR(60), PassA VARCHAR(40), password_secure VARCHAR(255), confirmado TINYINT, hash_migrated TINYINT, IdInstitucion INT, token_confirmacion VARCHAR(100), two_factor_code VARCHAR(6), two_factor_expires DATETIME',
    'personae' => 'IdUsrA INT PRIMARY KEY, EmailA VARCHAR(100), NombreA TEXT, ApellidoA TEXT',
    'tienetipor' => 'IdUsrA INT, IdTipousrA INT',
    'bitacora' => 'id_usuario INT, accion TEXT, tabla_afectada TEXT, detalle TEXT, fecha_hora DATETIME',
    'actividade' => 'IdUsrA INT, ActivoA INT, UltentradaA DATETIME',
] as $table => $fields) $db->exec("CREATE TEMPORARY TABLE $table ($fields)");
$db->exec("INSERT INTO institucion (IdInstitucion, NombreInst) VALUES (10,'qa'),(20,'otro')");
foreach ([1=>1, 2=>2, 3=>3, 4=>4, 5=>5, 6=>6, 7=>3, 8=>2] as $id=>$role) {
    $inst = $id === 7 ? 20 : 10;
    $active = (int)($id !== 3);
    $db->exec("INSERT INTO usuarioe VALUES ($id,'qa$id',NULL,'previous',$active,1,$inst,'link','000000',NOW())");
    $db->exec("INSERT INTO personae VALUES ($id,'qa$id@example.test','QA','User')");
    $db->exec("INSERT INTO tienetipor VALUES ($id,$role)");
}
$mail = new class extends MailService {
    public int $sent = 0;
    public string $outcome = 'ok';
    public string $body = '';
    public function executeSend($to, $subject, $body, $replyTo = null) {
        check(str_ends_with($to, '@example.test'), 'Solo correo sintético');
        $this->sent++; $this->body = $body;
        if ($this->outcome === 'throw') throw new RuntimeException('Simular fallo SMTP');
        return $this->outcome === 'ok';
    }
};
$service = new AdminPasswordReset($db, $mail);
$regular = new AuthService(new AuthModel($db), $mail);
$reset = function(int $actor, int $id, bool $send = true, bool $global = false, array $override = [], ?int $role = null) use ($service) {
    return $service->issue(['userId'=>$actor, 'role'=>$role ?? $actor, 'instId'=>10], $id,
        $override + ['action'=>'private_link','sendEmail'=>$send,'username'=>"qa$id",'email'=>"qa$id@example.test"], $global);
};
$account = fn() => $db->query('SELECT * FROM usuarioe WHERE IdUsrA=3')->fetch(PDO::FETCH_ASSOC);
foreach ([[2,7],[2,1],[2,8],[2,2],[3,3],[4,3],[5,3],[6,3],[1,1],[1,7],[2,3,true,true],[4,3,true,false,[],2],
          [1,3,true,false,['action'=>'temporary']],[2,3,true,false,['email'=>'changed@example.test']]] as $args) {
    try { $reset(...$args); throw new RuntimeException('Operación indebida: '.json_encode($args)); }
    catch (DomainException $e) { check(in_array($e->getCode(), [400,403,409]),'Error incorrecto'); }
}
check($mail->sent === 0 && $account()['password_secure'] === 'previous', 'Efectos no autorizados');
putenv('FRONT_PUBLIC_ORIGIN=https://qa.test');
$r = $reset(2,3);
check($r['reset'] && $r['emailSent'] && !isset($r['oneTimeCode']) && !isset($r['resetUrl']) && $r['temporaryPassword']==='12345678', 'Pendiente con envío');
check(str_contains($mail->body, 'Usuario <strong>qa3</strong>')
    && str_contains($mail->body, 'Contraseña <strong>' . $r['temporaryPassword'] . '</strong>')
    && !str_contains($mail->body, 'clave temporal') && str_contains($mail->body,'30 minutos')
    && !str_contains($mail->body,'código')
    && preg_match('~https://qa\.test/qa#restablecer=([0-9a-f]{64})&amp;usuario=qa3~',$mail->body,$m) === 1,
    'Correo con usuario, contraseña y botón privado sin código');
$before = $account();
check($before['token_confirmacion']==='link' && !$before['confirmado'] && $before['two_factor_code']===null, 'Conservar activación');
check(!password_verify('12345678',$before['password_secure']), 'Clave pública no canjeable sola');
$login = fn($pass,$change=[]) => $regular->authenticate('qa3',$pass,'qa',10,$change);
$try = fn($token,$new='Password-qa-only') => $login('12345678',['token'=>$token,'newPassword'=>$new]);
check($try(str_repeat('a',64))['code']==='reset_invalid' && !$login('12345678',['newPassword'=>'new-pass-qa'])['status'],'No acepta otro enlace ni la clave sola');
check($login('12345678',['code'=>$m[1],'newPassword'=>'new-pass-qa'])['code']==='reset_invalid', 'No permite el método antiguo en enlaces nuevos');
check($login('12345678')['status']==='reset_link_required' && !$login('wrong')['status'], 'Falta segundo paso');
check($try('wrong')['code']==='reset_invalid' && $try($m[1],'12345678')['code']==='reset_weak', 'Código y contraseña');
$r = $reset(1,3,false);
check($r['delivery']==='skipped' && $mail->sent===1 && !$try($m[1])['status'], 'Reemisión invalida el anterior');
check(!isset($r['oneTimeCode']), 'No hay código en la ficha');
parse_str(parse_url($r['resetUrl'],PHP_URL_FRAGMENT),$args);
$token = $args['restablecer'];
check(strlen($token)===64 && $args['usuario']==='qa3', 'Enlace de la ficha');
$expired = preg_replace('/v2:\d+:/','v2:1:',$account()['password_secure']);
check(AdminPasswordReset::verify($expired,'12345678',[], $account())==='reset_expired','Caducidad');
$snapshot = $account() + ['role'=>3];
$db->exec("UPDATE tienetipor SET IdTipousrA=2 WHERE IdUsrA=3");
check($try($token)['code']==='reset_invalid', 'Cambio de permisos invalida la operación');
$db->exec("UPDATE tienetipor SET IdTipousrA=3 WHERE IdUsrA=3");
check($try($token)['status']==='reset_complete','Cambio con enlace');
check(!(new AuthModel($db))->completeAdminReset($snapshot,'x'), 'Doble escritura');
check(!$try($token)['status'] && !$login('12345678')['status'] && $login('Password-qa-only')['status']===true, 'Un solo uso y login normal');
check(!$account()['confirmado'] && $account()['token_confirmacion']==='link', 'Sin autoactivación');
$db->exec("UPDATE usuarioe SET UsrA='qa&<test>' WHERE IdUsrA=6");
$other = $reset(2,6,true,false,['username'=>'qa&<test>']);
check($other['emailSent'] && str_contains($mail->body, 'qa&amp;&lt;test&gt;')
    && !str_contains($mail->body, 'qa3') && !str_contains($mail->body, $m[1]), 'Usuario escapado y código independiente');
foreach (['fail','throw'] as $failure) {
    $mail->outcome = $failure;
    $r = $reset(2,3);
    check($r['reset'] && !$r['emailSent'] && $r['delivery']==='failed' && str_contains($r['resetUrl'],'#restablecer='), 'Fallo de correo');
}
$db->exec("UPDATE personae SET EmailA=NULL WHERE IdUsrA=3");
$r = $reset(1,3,true,false,['email'=>'']);
check($r['delivery']==='invalid' && isset($r['resetUrl']), 'Falta correo');
check($reset(1,7,false,true)['reset'] && $db->query("SELECT token_confirmacion FROM usuarioe WHERE IdUsrA=7")->fetchColumn()===null,'Global y revocación');
$deadline = time() + 60;
$old = 'ABCDEF123456';
$legacy = 'grobo-reset-v1:' . $deadline . ':' . password_hash(hash('sha256', "3:10:3:$deadline:12345678:$old"), PASSWORD_BCRYPT);
check(AdminPasswordReset::verify($legacy,'12345678',['code'=>$old,'newPassword'=>'test-only-levantada'],$snapshot)==='verified','Compatibilidad con los envíos anteriores');
$log = implode(' ', $db->query('SELECT detalle FROM bitacora')->fetchAll(PDO::FETCH_COLUMN));
check($log && !str_contains($log,$token) && !str_contains($log,$m[1]) && !str_contains($log,'12345678'), 'Auditoría sin secretos');
echo "PASS reset, roles, sedes, correo, caducidad, login, uso único y auditoría\n";
