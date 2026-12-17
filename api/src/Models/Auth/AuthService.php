<?php
namespace App\Models\Auth;

use App\Models\Services\MailService;
use App\Models\User\AdminPasswordReset;

class AuthService {
    private $model;

    public function __construct($model, private ?MailService $mailer = null) {
        $this->model = $model; 
    }

    /**
     * Emergencia SMTP/Resend: sin 2FA por correo ni bloqueo por mail.
     * GROBO_SKIP_EMAIL_AUTH=1|true|yes|on  — o MAIL_ENABLED=0 (no hay proveedor).
     */
    public static function skipEmailAuth(): bool {
        if (self::envFlagOn('GROBO_SKIP_EMAIL_AUTH')) {
            return true;
        }
        $mailEnabled = getenv('MAIL_ENABLED');
        if ($mailEnabled !== false && $mailEnabled !== '') {
            $v = strtolower(trim((string) $mailEnabled));
            if (in_array($v, ['0', 'false', 'off', 'no'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function envFlagOn(string $name): bool {
        $v = getenv($name);
        if ($v === false || $v === '') {
            return false;
        }
        $v = strtolower(trim((string) $v));
        return in_array($v, ['1', 'true', 'yes', 'on'], true);
    }

    public function validateSlug($slug) {
        return $this->model->getInstitucionBySlug($slug);
    }

public function authenticate($user, $pass, $slug, ?int $clientInstId = null, array $change = []) {
        // 1. Slug debe seguir siendo válido (URL / pantalla de login).
        $instContext = $this->model->getInstitucionBySlug($slug);
        if (!$instContext) {
            return ['status' => false, 'message' => 'Institución no válida'];
        }

        // 2. IdInstitucion que guardó validate-inst (data.id) alinea con usuarioe.IdInstitucion.
        //    Si solo se usa LOWER(NombreInst)=slug puede haber ambigüedad; el id del cliente gana.
        $cid = $clientInstId !== null ? (int) $clientInstId : 0;
        if ($cid > 0) {
            $byClient = $this->model->getInstitucionById($cid);
            if ($byClient) {
                $instContext = $byClient;
            }
        }

        $instId = (int) ($instContext['IdInstitucion'] ?? 0);
        if ($instId <= 0) {
            return ['status' => false, 'message' => 'Institución no válida'];
        }

        $userData = $this->model->getUserByUsernameForInstitutionLogin((string) $user, $instId);
        if (!$userData) {
            return [
                'status' => false,
                'code' => 'usuario_no_en_institucion',
                'message' => 'usuario_no_en_institucion',
            ];
        }

        $stored = (string)($userData['password_secure'] ?? '');
        if (str_starts_with($stored, AdminPasswordReset::PREFIX) || str_starts_with($stored, AdminPasswordReset::PREVIOUS)) {
            if ((int)$userData['IdInstitucion'] !== $instId || (int)$userData['role'] === 1 || !is_string($pass)) {
                return ['status' => false, 'code' => 'credenciales_incorrectas', 'message' => 'Credenciales incorrectas'];
            }
            $state = AdminPasswordReset::verify($stored, $pass, $change, $userData);
            if ($state === 'verified') {
                $hash = password_hash($change['newPassword'], PASSWORD_BCRYPT);
                $state = $this->model->completeAdminReset($userData, $hash) ? 'reset_complete' : 'reset_invalid';
            }
            if (in_array($state, ['reset_link_required', 'reset_required', 'reset_complete'], true)) {
                return ['status' => $state, 'userId' => (int)$userData['IdUsrA']];
            }
            return ['status' => false, 'code' => $state, 'message' => $state === 'reset_expired'
                ? 'El plazo venció. Solicitá otro reseteo.' : 'No se pudo validar el acceso.'];
        }
        if ($change || !password_verify($pass, $stored)) {
            return [
                'status' => false,
                'code' => 'credenciales_incorrectas',
                'message' => 'Credenciales incorrectas',
            ];
        }

        // 3. REGLA MAESTRA: Superadmin (Rol 1)
        // Entra a cualquier sede.
        if ((int)$userData['role'] === 1) {
            $this->model->updateActivityMetadata($userData['IdUsrA']);
            $userData['IdInstitucion'] = $instContext['IdInstitucion']; 
            return $this->handle2FALogic($userData, $instContext['NombreInst']); // Rol 1 SIEMPRE pide 2FA aquí
        }

        // 4. REGLA INSTITUCIONAL ESTRICTA:
        // Aseguramos comparar ENTEROS para evitar error por tipo de dato ("1" vs 1)
        $userInstId = (int)$userData['IdInstitucion'];
        $contextInstId = (int)$instContext['IdInstitucion'];

        if ($userInstId !== $contextInstId) {
            // DEBUG (Opcional: Si sigue fallando, descomenta para ver qué llega)
            // return ['status' => false, 'message' => "Mismatch: User($userInstId) vs Context($contextInstId)"];
            
            return [
                'status' => false, 
                'message' => 'Acceso denegado: Tu cuenta no pertenece a ' . $instContext['NombreInst']
            ];
        }

        // 5. LOGICA 2FA PARA ADMINS DE SEDE (Rol 2)
        if ((int)$userData['role'] === 2) {
            return $this->handle2FALogic($userData, $instContext['NombreInst']);
        }

        // 6. Éxito Directo (Rol 3, 4, etc)
        $this->model->updateActivityMetadata($userData['IdUsrA']);
        return ['status' => true, 'user' => $userData];
    }

public function attemptSuperAdminLogin($user, $pass) {
    $userData = $this->model->getSuperAdminByUsername($user);

    if (!$userData) {
        return ["status" => false, "message" => "Usuario maestro no encontrado (Revise rol=1)"];
    }

    if (password_verify($pass, $userData['password_secure'])) {
        // LOGIN OK -> VAMOS AL 2FA
        return $this->handle2FALogic($userData, "PANEL MAESTRO");
    }

    // Si llega aquí, el hash no coincide
    return ["status" => false, "message" => "Contraseña incorrecta (Verifique hash)"];
}

    /**
     * VERIFICACIÓN FINAL DEL CÓDIGO
     */
    public function verify2FACode($userId, $code) {
        $user = $this->model->verifyAndGetUser2FA($userId, $code);
        if ($user) {
            // Limpiamos el código y actualizamos actividad
            $this->model->clear2FACode($userId);
            $this->model->updateActivityMetadata($userId);
            return $user;
        }
        return false;
    }

    public function classify2FAFailure(int $userId, string $code): string {
        return $this->model->classify2FAFailure($userId, $code);
    }

    // --- HELPER PRIVADO: Manejo de 2FA ---
    private function handle2FALogic($user, $instName) {
        // Temporal: sin correo no se puede completar 2FA → login directo (reactivar quitando GROBO_SKIP_EMAIL_AUTH).
        if (self::skipEmailAuth()) {
            $this->model->clear2FACode((int) $user['IdUsrA']);
            $this->model->updateActivityMetadata($user['IdUsrA']);
            error_log('AuthService: 2FA omitido (GROBO_SKIP_EMAIL_AUTH) userId=' . (int) $user['IdUsrA']);
            return ['status' => true, 'user' => $user];
        }

        $destMail = isset($user['EmailA']) ? trim((string) $user['EmailA']) : '';
        if ($destMail === '' || !filter_var($destMail, FILTER_VALIDATE_EMAIL)) {
            return [
                'status' => false,
                'delivery_failed' => true,
                'code' => '2fa_email_invalid',
                'message' => 'Esta cuenta no tiene un correo válido para recibir el código de acceso. Contactá a soporte para actualizarlo.',
            ];
        }

        $code = random_int(100000, 999999);
        $mail = $this->mailer ?? new MailService();
        $nombre = htmlspecialchars((string) ($user['NombreA'] ?? $user['Nombre'] ?? $user['UsrA'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $institucion = htmlspecialchars((string) $instName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = "
            <div style='background:#f4f4f4; padding:20px; text-align:center; font-family:sans-serif;'>
                <div style='background:white; max-width:400px; margin:0 auto; padding:30px; border-radius:10px; border-top:5px solid #d97706;'>
                    <h2 style='color:#333; margin-top:0;'>CÓDIGO DE SEGURIDAD</h2>
                    <p>Hola <b>$nombre</b>,</p>
                    <p>Se ha solicitado un acceso para <b>$institucion</b>.</p>
                    <div style='font-size:32px; letter-spacing:5px; font-weight:bold; color:#d97706; margin:20px 0; background:#fffbeb; padding:10px;'>$code</div>
                    <p style='color:#999; font-size:12px;'>Este código expira en 10 minutos.</p>
                </div>
            </div>
        ";
        
        if (!$mail->executeSend($destMail, 'Código de Acceso GROBO', $body)) {
            $issue = method_exists($mail, 'getLastSendIssue') ? $mail->getLastSendIssue() : null;
            if ($issue === 'MAIL-LIMIT') {
                return [
                    'status' => false,
                    'delivery_failed' => true,
                    'code' => '2fa_email_rate_limit',
                    'message' => 'Hay demasiadas solicitudes de correo. Esperá unos minutos antes de volver a pedir el código.',
                ];
            }
            $ref = is_string($issue) && preg_match('/^SMTP-(?:[45][0-9]{2}|CONFIG|TRANSPORT)$/D', $issue)
                ? " Referencia $issue." : '';
            return [
                'status' => false,
                'delivery_failed' => true,
                'code' => '2fa_email_unavailable',
                'message' => 'No se pudo enviar el código de acceso. Intentá nuevamente en unos minutos. Si sigue pasando, contactá a soporte.' . $ref,
            ];
        }

        // Un reenvío fallido no pisa un código anterior que todavía puede llegar.
        if (!$this->model->save2FACode($user['IdUsrA'], $code)) {
            return [
                'status' => false,
                'delivery_failed' => true,
                'code' => '2fa_code_unavailable',
                'message' => 'No se pudo preparar el código de acceso. Volvé a intentar.',
            ];
        }

        [$local, $domain] = explode('@', $destMail, 2);
        return [
            'status' => '2fa_required',
            'userId' => $user['IdUsrA'],
            'emailHint' => substr($local, 0, 1) . '***@' . $domain,
        ];
    }
}
