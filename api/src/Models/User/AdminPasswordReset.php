<?php
declare(strict_types=1);

namespace App\Models\User;

use App\Models\Services\MailService;
use App\Utils\Auditoria;
use PDO;

final class AdminPasswordReset
{
    public const TEMPORARY = '12345678';
    public const PREFIX = 'grobo-reset-v2:';
    public const PREVIOUS = 'grobo-reset-v1:';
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
        if ($id <= 0 || ($request['action'] ?? null) !== 'private_link'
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
        // El secreto del enlace solo viaja en el fragmento, nunca en la URL de la petición HTTP.
        $token = bin2hex(random_bytes(32));
        $expires = time() + self::MINUTES * 60;
        $secret = self::boundSecret($account, $expires, self::TEMPORARY, $token);
        $origin = rtrim(trim((string)getenv('FRONT_PUBLIC_ORIGIN')), '/');
        if (!preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$~iD', $origin)) {
            $origin = 'https://app.groboapp.com';
        }
        $url = $origin . '/' . rawurlencode(strtolower(trim((string)$account['NombreInst'])))
            . '#restablecer=' . $token . '&usuario=' . rawurlencode((string)$account['UsrA']);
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
                    $href = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $password = self::TEMPORARY;
                    $body = "<div style='font:16px/1.5 Arial,sans-serif;color:#23352d;max-width:520px'>"
                        . "<p>La administración de <strong>{$site}</strong> restableció tu contraseña de GROBO.</p>"
                        . "<div style='padding:16px 20px;background:#f1f7f3;border-left:4px solid #176344;overflow-wrap:anywhere'>"
                        . "Usuario <strong>{$login}</strong><br>"
                        . "Contraseña <strong>{$password}</strong></div>"
                        . "<p>Abrí el enlace privado, ingresá con estos datos y elegí tu nueva contraseña.</p>"
                        . "<p><a href='{$href}' style='display:inline-block;padding:12px 20px;border-radius:6px;background:#176344;color:#fff;font-weight:bold;text-decoration:none'>Ingresar a GROBO</a></p>"
                        . "<p>El enlace se usa una sola vez y vence en " . self::MINUTES . " minutos. No lo compartas. Si no solicitaste el cambio, contactá a tu institución.</p></div>";
                    if ($mail->executeSend($email, 'GROBO | Restablecimiento de contraseña', $body)) {
                        $delivery = 'sent';
                    } elseif ($mail->getLastSendIssue() === 'MAIL-LIMIT') {
                        $delivery = 'limited';
                    }
                } catch (\Throwable $e) {
                    // La clave ya cambió. Si falla el correo, la ficha permite copiar el enlace.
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
        if (!$out['emailSent']) $out['resetUrl'] = $url;
        return $out;
    }

    private static function canReset(int $role, int $target): bool
    {
        return in_array($target, $role === 1 ? [2, 3, 4, 5, 6] : [3, 4, 5, 6], true);
    }

    /** Un cambio de sede o de privilegios exige emitir un enlace nuevo. */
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
        if (count($parts) !== 3 || (!$legacy && !str_starts_with($stored, self::PREFIX)) || $pass !== self::TEMPORARY) {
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
            || str_contains($new, "\0") || trim($new) === self::TEMPORARY || strcasecmp(trim($new), $token) === 0) {
            return 'reset_weak';
        }
        return 'verified';
    }
}
