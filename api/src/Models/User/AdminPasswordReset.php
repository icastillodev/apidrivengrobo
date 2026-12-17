<?php
declare(strict_types=1);

namespace App\Models\User;

use App\Models\Services\MailService;
use App\Utils\Auditoria;
use PDO;

final class AdminPasswordReset
{
    public const TEMPORARY = '12345678';
    public const PREFIX = 'grobo-reset-v1:';
    private const MINUTES = 30;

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
        if ($id <= 0 || ($request['action'] ?? null) !== 'temporary'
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
        // El verificador NO es un hash utilizable por el login normal. Ni la clave
        // compartida ni el código por separado son credenciales de sesión.
        $code = strtoupper(bin2hex(random_bytes(6)));
        $expires = time() + self::MINUTES * 60;
        $secret = self::boundSecret($account, $expires, self::TEMPORARY, $code);
        $verifier = self::PREFIX . $expires . ':' . password_hash($secret, PASSWORD_BCRYPT);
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
                    $password = self::TEMPORARY;
                    $body = "<div style='font:16px/1.5 Arial,sans-serif;color:#23352d;max-width:520px'>"
                        . "<p>La administración de <strong>{$site}</strong> restableció tu contraseña de GROBO.</p>"
                        . "<div style='padding:16px 20px;background:#f1f7f3;border-left:4px solid #176344;overflow-wrap:anywhere'>"
                        . "Usuario <strong>{$login}</strong><br>"
                        . "Contraseña <strong>{$password}</strong></div>"
                        . "<p>Ingresá con esos datos. Cuando GROBO te lo pida, escribí este código de un solo uso y elegí una nueva contraseña.</p>"
                        . "<p style='font-size:24px;letter-spacing:2px'><strong>{$code}</strong></p>"
                        . "<p>El código vence en " . self::MINUTES . " minutos. No compartas estos datos. Si no solicitaste el cambio, contactá a tu institución.</p></div>";
                    if ($mail->executeSend($email, 'GROBO | Código para cambiar tu clave', $body)) {
                        $delivery = 'sent';
                    } elseif ($mail->getLastSendIssue() === 'MAIL-LIMIT') {
                        $delivery = 'limited';
                    }
                } catch (\Throwable $e) {
                    // La clave ya cambió. Un fallo de correo no deja al titular sin código.
                    $delivery = 'failed';
                }
            }
        }
        Auditoria::logManual($this->db, $actor, 'RECOVERY_ADMIN', 'usuarioe',
            "Clave temporal emitida para usuario ID {$id}, sede " . (int)$account['IdInstitucion'] . ", correo {$delivery}");
        $out = [
            'status' => 'success', 'reset' => true, 'userId' => $id,
            'temporaryPassword' => self::TEMPORARY, 'expiresAt' => $expires,
            'emailSent' => $delivery === 'sent', 'delivery' => $delivery,
        ];
        if (!$out['emailSent']) $out['oneTimeCode'] = $code;
        return $out;
    }

    private static function canReset(int $role, int $target): bool
    {
        return in_array($target, $role === 1 ? [2, 3, 4, 5, 6] : [3, 4, 5, 6], true);
    }

    /** Un cambio de sede o de privilegios exige emitir un código nuevo. */
    private static function boundSecret(array $account, int $expires, string $pass, string $code): string
    {
        return hash('sha256', implode(':', [(int)$account['IdUsrA'], (int)$account['IdInstitucion'],
            (int)($account['targetRole'] ?? $account['role']), $expires, $pass, $code]));
    }

    public static function verify(string $stored, string $pass, array $change, array $account): string
    {
        $parts = explode(':', $stored, 3);
        if (count($parts) !== 3 || $parts[0] . ':' !== self::PREFIX || $pass !== self::TEMPORARY) {
            return 'credenciales_incorrectas';
        }
        if ((int)$parts[1] <= time()) return 'reset_expired';
        if (!$change) return 'reset_required';
        $code = is_string($change['code'] ?? null) ? strtoupper(trim($change['code'])) : '';
        if (!preg_match('/^[A-F0-9]{12}$/D', $code) || !password_verify(
            self::boundSecret($account, (int)$parts[1], $pass, $code), $parts[2]
        )) {
            return 'reset_invalid';
        }
        $new = $change['newPassword'] ?? null;
        if (!is_string($new) || strlen(trim($new)) < 8 || strlen($new) > 72
            || str_contains($new, "\0") || trim($new) === self::TEMPORARY || strtoupper(trim($new)) === $code) {
            return 'reset_weak';
        }
        return 'verified';
    }
}
