<?php
declare(strict_types=1);

namespace App\Models\User;

use App\Models\Services\MailService;
use App\Utils\Auditoria;
use PDO;

final class AdminPasswordReset
{
    public const DEFAULT_PASSWORD = '12345678';
    public const PREFIX = 'grobo-reset-v2:';
    public const PREVIOUS = 'grobo-reset-v1:';

    public function __construct(private PDO $db, private ?MailService $mailer = null) {}

    public function issue(array $session, int $id, array $request, bool $global): array
    {
        $actor = (int)($session['userId'] ?? 0);
        $role = (int)($session['role'] ?? 0);
        $inst = (int)($session['instId'] ?? 0);
        if ($actor <= 0 || $actor === $id || !in_array($role, [1, 2], true)
            || ($global ? $role !== 1 : $inst <= 0)) {
            throw new \DomainException('forbidden', 403);
        }
        // Una ficha anterior a este cambio solo pedía un enlace. No resetear por accidente.
        if ($id <= 0 || ($request['action'] ?? null) !== 'set_password'
            || !is_bool($request['sendEmail'] ?? null)) {
            throw new \DomainException('reload', 400);
        }
        $model = new UserModel($this->db);
        $account = $model->adminResetTarget($actor, $role, $global ? null : $inst, $id);
        if (!$account || !self::canReset($role, (int)$account['targetRole'])) {
            throw new \DomainException('forbidden', 403);
        }
        $email = trim((string)$account['EmailA']);
        if (($request['username'] ?? null) !== $account['UsrA']
            || ($request['sendEmail'] && ($request['email'] ?? null) !== $email)) {
            throw new \DomainException('reload', 409);
        }
        $password = self::DEFAULT_PASSWORD;
        $verifier = password_hash($password, PASSWORD_BCRYPT);
        if (!$model->writeAdminReset($account, $actor, $role, $verifier)) {
            throw new \DomainException('reload', 409);
        }

        $delivery = 'skipped';
        if ($request['sendEmail']) {
            $delivery = 'invalid';
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $delivery = 'failed';
                try {
                    $mail = $this->mailer ?? new MailService();
                    $site = htmlspecialchars((string)$account['NombreInst'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $login = htmlspecialchars((string)$account['UsrA'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $shownPassword = htmlspecialchars($password, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $body = "<div style='font:16px/1.5 Arial,sans-serif;color:#23352d;max-width:520px'>"
                        . "<p>La administración de <strong>{$site}</strong> restableció tu contraseña de GROBO.</p>"
                        . "<div style='padding:16px 20px;background:#f1f7f3;border-left:4px solid #176344;overflow-wrap:anywhere'>"
                        . "Usuario <strong>{$login}</strong><br>"
                        . "Contraseña <strong style='font-family:monospace'>{$shownPassword}</strong></div>"
                        . "<p>Ya podés ingresar con estos datos. Si querés, podés cambiar la contraseña desde Mi perfil.</p>"
                        . "<p>Si no solicitaste el cambio, contactá a tu institución.</p></div>";
                    if ($mail->executeSend($email, 'GROBO | Restablecimiento de contraseña', $body)) {
                        $delivery = 'sent';
                    } elseif ($mail->getLastSendIssue() === 'MAIL-LIMIT') {
                        $delivery = 'limited';
                    }
                } catch (\Throwable $e) {
                    // El cambio ya se guardó. La ficha muestra la contraseña aunque falle el aviso.
                    $delivery = 'failed';
                }
            }
        }
        Auditoria::logManual($this->db, $actor, 'RECOVERY_ADMIN', 'usuarioe',
            "Clave restablecida para usuario ID {$id}, sede " . (int)$account['IdInstitucion'] . ", correo {$delivery}");
        return [
            'status' => 'success', 'reset' => true, 'userId' => $id,
            'username' => $account['UsrA'], 'password' => $password,
            'emailSent' => $delivery === 'sent', 'delivery' => $delivery,
        ];
    }

    private static function canReset(int $role, int $target): bool
    {
        return in_array($target, $role === 1 ? [2, 3, 4, 5, 6] : [3, 4, 5, 6], true);
    }

    /** Compatibilidad con enlaces y códigos existentes. No se emiten nuevos. */
    private static function boundSecret(array $account, int $expires, string $pass, string $token): string
    {
        return hash('sha256', implode(':', [(int)$account['IdUsrA'], (int)$account['IdInstitucion'],
            (int)($account['targetRole'] ?? $account['role']), $expires, $pass, $token]));
    }

    public static function verify(string $stored, string $pass, array $change, array $account): string
    {
        $parts = explode(':', $stored, 3);
        // Conservar exclusivamente hasta su vencimiento los correos ya enviados con el formato anterior.
        $legacy = str_starts_with($stored, self::PREVIOUS);
        if (count($parts) !== 3 || (!$legacy && !str_starts_with($stored, self::PREFIX)) || $pass !== self::DEFAULT_PASSWORD) {
            return 'credenciales_incorrectas';
        }
        if ((int)$parts[1] <= time()) return 'reset_expired';
        if (!$change) return $legacy ? 'reset_required' : 'reset_link_required';
        $token = $change[$legacy ? 'code' : 'token'] ?? null;
        if (!is_string($token)) return 'reset_invalid';
        if ($legacy) $token = strtoupper(trim($token));
        if (!preg_match($legacy ? '/^[A-F0-9]{12}$/D' : '/^[a-f0-9]{64}$/D', $token) || !password_verify(
            self::boundSecret($account, (int)$parts[1], $pass, $token), $parts[2]
        )) {
            return 'reset_invalid';
        }
        $new = $change['newPassword'] ?? null;
        if (!is_string($new) || strlen(trim($new)) < 8 || strlen($new) > 72
            || str_contains($new, "\0") || trim($new) === self::DEFAULT_PASSWORD || strcasecmp(trim($new), $token) === 0) {
            return 'reset_weak';
        }
        return 'verified';
    }
}
