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
        $override + ['action'=>'set_password','sendEmail'=>$send,'username'=>"qa$id",'email'=>"qa$id@example.test"], $global);
};
$account = fn() => $db->query('SELECT * FROM usuarioe WHERE IdUsrA=3')->fetch(PDO::FETCH_ASSOC);
foreach ([[2,7],[2,1],[2,8],[2,2],[3,3],[4,3],[5,3],[6,3],[1,1],[1,7],[2,3,true,true],[4,3,true,false,[],2],
          [1,3,true,false,['action'=>'temporary']],[1,3,true,false,['action'=>'private_link']],[2,3,true,false,['email'=>'changed@example.test']]] as $args) {
    try { $reset(...$args); throw new RuntimeException('Operación indebida: '.json_encode($args)); }
    catch (DomainException $e) { check(in_array($e->getCode(), [400,403,409]),'Error incorrecto'); }
}
check($mail->sent === 0 && $account()['password_secure'] === 'previous', 'Efectos no autorizados');
$login = fn($pass,$change=[]) => $regular->authenticate('qa3',$pass,'qa',10,$change);
$before=$account();
$r = $reset(2,3);
$first=$r['password'];
check($r['reset'] && $r['emailSent'] && $r['username']==='qa3' && $first==='12345678', 'Pendiente con aviso');
foreach (['oneTimeCode','resetUrl','temporaryPassword','expiresAt'] as $obsolete) {
    check(!array_key_exists($obsolete,$r),'Campo inesperado '.$obsolete);
}
check(str_contains($mail->body,'Usuario <strong>qa3</strong>') && str_contains($mail->body, $first)
    && str_contains($mail->body, 'Mi perfil') && !preg_match('/temporal|minutos|código|enlace|href=|vence/i',$mail->body), 'Aviso simple con usuario y contraseña');
$row=$account();
check($row['token_confirmacion']==='link' && !$row['confirmado'] && $row['two_factor_code']===null, 'Conservar activación');
check($row['password_secure']!==$first && password_verify($first,$row['password_secure']), 'Hash habitual');
check(!$login('otra-clave')['status'] && $login($first)['status']===true && $login($first)['status']===true, 'Accesos repetidos sin cambio');
check(!$login($first,['token'=>'invalido','newPassword'=>'test-only-psw'])['status'], 'Enlace anterior rechazado');
$security=(new AuthModel($db))->getSecurityStatus(3);
check(password_verify('12345678',$security['password_secure']), 'El panel reconoce la clave predeterminada');
$stale=$before+['targetRole'=>3,'EmailA'=>'qa3@example.test'];
check(!(new App\Models\User\UserModel($db))->writeAdminReset($stale,2,2,'test-only'), 'Cambio concurrente protegido');
$r=$reset(1,3,false);
$second=$r['password'];
check($r['delivery']==='skipped' && $mail->sent===1 && $second===$first && $row['password_secure']!==$account()['password_secure'] && $login($second)['status']===true, 'Nueva contraseña sin correo');
$profile=new App\Models\User\UserProfileModel($db);
check($profile->verifyCurrentPassword(3,$second), 'Cambio voluntario desde perfil');
$db->prepare('UPDATE usuarioe SET password_secure=? WHERE IdUsrA=3')->execute([password_hash('personal-solo-qa',PASSWORD_BCRYPT)]);
check(!$login('12345678')['status'] && $login('personal-solo-qa')['status']===true, 'La clave del reseteo no es una llave de acceso permanente');
$db->exec("UPDATE usuarioe SET UsrA='qa&<test>' WHERE IdUsrA=6");
$other=$reset(2,6,true,false,['username'=>'qa&<test>']);
check($other['emailSent'] && str_contains($mail->body, 'qa&amp;&lt;test&gt;')
    && !str_contains($mail->body, 'qa3') && str_contains($mail->body,$other['password']), 'Cuenta correcta y escape HTML');
foreach (['fail','throw'] as $failure) {
    $mail->outcome=$failure;
    $r=$reset(2,3);
    check($r['reset'] && !$r['emailSent'] && $r['delivery']==='failed' && $login($r['password'])['status']===true, 'Fallo de correo independiente del cambio');
}
$db->exec("UPDATE personae SET EmailA=NULL WHERE IdUsrA=3");
$r=$reset(1,3,true,false,['email'=>'']);
check($r['delivery']==='invalid' && $login($r['password'])['status']===true, 'Falta correo');
putenv('MAIL_ENABLED=1');
putenv('GROBO_SKIP_EMAIL_AUTH=0');
$mail->outcome='ok';
check($reset(1,8,false,true)['reset'] && $regular->authenticate('qa8','12345678','qa',10)['status']==='2fa_required', 'El segundo factor de administradores se mantiene');
check($reset(1,7,false,true)['reset'] && $db->query("SELECT token_confirmacion FROM usuarioe WHERE IdUsrA=7")->fetchColumn()===null,'Global y revocación');
$snapshot=$account()+['role'=>3];
$deadline = time() + 60;
$old = 'ABCDEF123456';
$legacy = 'grobo-reset-v1:' . $deadline . ':' . password_hash(hash('sha256', "3:10:3:$deadline:12345678:$old"), PASSWORD_BCRYPT);
check(AdminPasswordReset::verify($legacy,'12345678',['code'=>$old,'newPassword'=>'test-only-levantada'],$snapshot)==='verified','Compatibilidad con los envíos anteriores');
$link = str_repeat('a',64);
$v2 = 'grobo-reset-v2:' . $deadline . ':' . password_hash(hash('sha256',"3:10:3:$deadline:12345678:$link"),PASSWORD_BCRYPT);
check(AdminPasswordReset::verify($v2,'12345678',['token'=>$link,'newPassword'=>'test-only-link'],$snapshot)==='verified','Enlaces previos vigentes');
$log = implode(' ', $db->query('SELECT detalle FROM bitacora')->fetchAll(PDO::FETCH_COLUMN));
foreach ([$first,$second,$other['password'],$r['password']] as $pw) check($log && !str_contains($log,$pw),'Auditoría sin secretos');
echo "PASS roles, sedes, aviso, cuenta pendiente, login normal repetido, perfil, concurrencia y auditoría\n";
