<?php
declare(strict_types=1);

// Relay ficticio en loopback. Nunca se conecta a Brevo ni envía a cuentas reales.
if (($argv[1] ?? '') === '--relay') {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), PHP_EOL;
    flush();
    $client = stream_socket_accept($server, 8);
    if (!$client) exit(2);
    stream_set_timeout($client, 8);
    $auth = 0;
    $data = false;
    fwrite($client, "220 localhost synthetic relay\r\n");
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($data) {
            if ($line !== '.') continue;
            $data = false;
            $reply = '250 2.0.0 accepted';
        } elseif ($auth === 1) {
            $auth = 2;
            $reply = '334 UGFzc3dvcmQ6';
        } elseif ($auth === 2) {
            $auth = 0;
            $reply = $argv[2] === 'reject' ? '525 5.7.1 synthetic rejection' : '235 2.7.0 authenticated';
        } elseif (str_starts_with($line, 'EHLO ')) {
            $reply = "250-localhost\r\n250 AUTH LOGIN";
        } elseif ($line === 'AUTH LOGIN') {
            $auth = 1;
            $reply = '334 VXNlcm5hbWU6';
        } elseif ($line === 'DATA') {
            $data = true;
            $reply = '354 send data';
        } elseif ($line === 'QUIT') {
            fwrite($client, "221 closing\r\n");
            break;
        } else {
            $reply = '250 OK';
        }
        fwrite($client, $reply . "\r\n");
    }
    fclose($client);
    fclose($server);
    exit;
}

require_once dirname(__DIR__) . '/api/autoload.php';

use App\Models\Auth\AuthService;
use App\Models\Services\MailService;

final class AuthEmailLimiterStub {
    public static bool $allows = true;
    public static function allowSend(string $origin, ?string $to): bool { return self::$allows; }
}
class_alias(AuthEmailLimiterStub::class, 'App\Utils\MailRateLimiter');

$model = new class {
    public string $mail = 'admin@example.test';
    public ?int $saved = null;
    public int $writes = 0;
    private string $password;
    public function __construct() { $this->password = password_hash('fixture-password', PASSWORD_DEFAULT); }
    public function getInstitucionBySlug($slug): array { return ['IdInstitucion' => 10, 'NombreInst' => 'Sede ficticia']; }
    public function getUserByUsernameForInstitutionLogin($name, $inst): array { return $this->user(2); }
    public function getSuperAdminByUsername($name): array { return $this->user(1); }
    private function user(int $role): array {
        return ['IdUsrA' => 88, 'IdInstitucion' => 10, 'role' => $role, 'EmailA' => $this->mail,
            'Nombre' => 'Admin de prueba', 'password_secure' => $this->password];
    }
    public function save2FACode($id, $code): bool {
        $this->writes++;
        $this->saved = $code;
        return true;
    }
};
$expect = static function (bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
};
$withRelay = static function (string $mode, callable $test) use ($expect): void {
    $process = proc_open([PHP_BINARY, __FILE__, '--relay', $mode], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    $expect(is_resource($process), 'No se pudo iniciar el relay aislado.');
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 8);
    try {
        $port = (int) fgets($pipes[1]);
        $expect($port > 0, 'No se obtuvo un puerto del relay aislado.');
        putenv("MAIL_PORT=$port");
        $test();
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
};
putenv('GROBO_SKIP_EMAIL_AUTH=0');
putenv('MAIL_ENABLED=1');
putenv('MAIL_DEBUG=0');
putenv('MAIL_HOST=127.0.0.1');
putenv('MAIL_SECURE=none');
putenv('MAIL_USER=fixture');
putenv('MAIL_PASS=fixture-not-a-secret');
putenv('MAIL_FROM=sender@example.test');

$service = new AuthService($model);
$login = static fn ($pass = 'fixture-password') => $service->authenticate('fixture', $pass, 'sede');
$withRelay('accept', static function () use ($login, $model, $expect): void {
    $res = $login();
    $expect($res['status'] === '2fa_required' && $res['emailHint'] === 'a***@example.test', 'El correo aceptado abre 2FA con destinatario enmascarado.');
    $expect($model->writes === 1 && $model->saved >= 100000 && $model->saved <= 999999, 'Se guarda un código de seis dígitos.');
});
$active = $model->saved;
$withRelay('reject', static function () use ($login, $model, $active, $expect): void {
    $res = $login();
    $expect($res['status'] === false && $res['delivery_failed'] && $res['code'] === '2fa_email_unavailable', 'No se anuncia un envío rechazado.');
    $expect(str_contains($res['message'], 'SMTP-525') && !str_contains($res['message'], 'synthetic rejection'), 'Se conserva solo el código de rechazo.');
    $expect($model->writes === 1 && $model->saved === $active, 'Un reenvío fallido no pisa el código anterior.');
});
AuthEmailLimiterStub::$allows = false;
$expect($login()['code'] === '2fa_email_rate_limit' && $model->writes === 1, 'El límite de envíos sigue activo.');
$expect($login('wrong-fixture-password')['code'] === 'credenciales_incorrectas' && $model->writes === 1,
    'Una contraseña incorrecta no inicia 2FA.');
$model->mail = 'sin-correo';
$expect($login()['code'] === '2fa_email_invalid' && $model->writes === 1, 'Se avisa cuando no hay un correo válido.');
$model->mail = 'master@example.test';
AuthEmailLimiterStub::$allows = true;
$withRelay('accept', static function () use ($service, $model, $expect): void {
    $res = $service->attemptSuperAdminLogin('fixture', 'fixture-password');
    $expect($res['status'] === '2fa_required' && $res['emailHint'] === 'm***@example.test' && $model->writes === 2,
        'El Panel Maestro usa la misma entrega y exige el segundo factor.');
});
echo "OK: acceso de sede y maestro, aceptación y rechazo SMTP, código previo y límite de envío\n";
