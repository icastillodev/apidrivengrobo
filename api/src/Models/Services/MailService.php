<?php
namespace App\Models\Services; 

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

use App\Utils\MailRateLimiter;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

class MailService {
    private $host = '';
    private $user = '';
    private $pass = '';
    private $port = 587;
    private $secure = 'tls'; // tls | ssl | none
    private $fromEmail = 'no-reply@groboapp.com';
    private $fromName = 'GROBO';
    private ?string $lastSendIssue = null;

    public function __construct() {
        // Permite configurar SMTP por entorno (ideal para localhost/Docker) sin romper producción.
        // Si no hay variables, queda el comportamiento actual.
        $envHost = getenv('MAIL_HOST');
        $envPort = getenv('MAIL_PORT');
        $envUser = getenv('MAIL_USER');
        $envPass = getenv('MAIL_PASS');
        $envSecure = getenv('MAIL_SECURE'); // tls | ssl | none
        $envFrom = getenv('MAIL_FROM');
        $envFromName = getenv('MAIL_FROM_NAME');

        if ($envHost !== false && trim($envHost) !== '') $this->host = trim($envHost);
        if ($envPort !== false && is_numeric($envPort)) $this->port = (int)$envPort;
        if ($envUser !== false) $this->user = (string)$envUser;
        if ($envPass !== false) $this->pass = (string)$envPass;
        if ($envSecure !== false && trim($envSecure) !== '') $this->secure = strtolower(trim($envSecure));
        if ($envFrom !== false && trim($envFrom) !== '') $this->fromEmail = trim($envFrom);
        if ($envFromName !== false && trim($envFromName) !== '') $this->fromName = trim($envFromName);
    }

    /**
     * Base URL del front (para enlaces en correos). Lleva a la institución cuando se pasa $slug.
     */
    private function getBaseUrl($slug = null) {
        // Override por entorno (ideal para forzar siempre producción en emails).
        // Ej: FRONT_PUBLIC_ORIGIN=https://app.groboapp.com
        //     MAIL_LINKS_FORCE_PROD=1
        $forceProd = (string) (getenv('MAIL_LINKS_FORCE_PROD') ?: '');
        $forceProd = trim($forceProd) === '1' || strtolower(trim($forceProd)) === 'true';
        $originEnv = getenv('FRONT_PUBLIC_ORIGIN');
        $originEnv = $originEnv !== false ? trim((string) $originEnv) : '';
        if ($originEnv !== '' && preg_match('#^https?://#i', $originEnv)) {
            $base = rtrim($originEnv, '/');
        } else {
            $isLocal = (strpos($_SERVER['HTTP_HOST'] ?? '', 'localhost') !== false || strpos($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1') !== false);
            if ($forceProd) {
                $isLocal = false;
            }
            $protocol = $isLocal ? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') : 'https';
            $host = $_SERVER['HTTP_HOST'] ?? 'app.groboapp.com';
            if ($isLocal) {
                $base = $protocol . '://' . $host . '/URBE-API-DRIVEN/front';
            } else {
                $base = $protocol . '://' . $host;
            }
        }
        if ($slug !== null && $slug !== '') {
            return rtrim($base, '/') . '/' . ltrim($slug, '/');
        }
        return rtrim($base, '/');
    }

    /** URL base del front (público para uso en controladores). */
    public static function getFrontBaseUrl() {
        $forceProd = (string) (getenv('MAIL_LINKS_FORCE_PROD') ?: '');
        $forceProd = trim($forceProd) === '1' || strtolower(trim($forceProd)) === 'true';
        $originEnv = getenv('FRONT_PUBLIC_ORIGIN');
        $originEnv = $originEnv !== false ? trim((string) $originEnv) : '';
        if ($originEnv !== '' && preg_match('#^https?://#i', $originEnv)) {
            return rtrim($originEnv, '/');
        }
        $isLocal = (strpos($_SERVER['HTTP_HOST'] ?? '', 'localhost') !== false || strpos($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1') !== false);
        if ($forceProd) {
            $isLocal = false;
        }
        $protocol = $isLocal ? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') : 'https';
        $host = $_SERVER['HTTP_HOST'] ?? 'app.groboapp.com';
        if ($isLocal) {
            return $protocol . '://' . $host . '/URBE-API-DRIVEN/front';
        }
        return $protocol . '://' . $host;
    }

    private function isLocalHostFront(): bool {
        $forceProd = (string) (getenv('MAIL_LINKS_FORCE_PROD') ?: '');
        $forceProd = trim($forceProd) === '1' || strtolower(trim($forceProd)) === 'true';
        if ($forceProd) {
            return false;
        }
        $h = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

        return strpos($h, 'localhost') !== false || strpos($h, '127.0.0.1') !== false;
    }

    private function getFrontOrigin(): string {
        $originEnv = getenv('FRONT_PUBLIC_ORIGIN');
        $originEnv = $originEnv !== false ? trim((string) $originEnv) : '';
        if ($originEnv !== '' && preg_match('#^https?://#i', $originEnv)) {
            return rtrim($originEnv, '/');
        }
        $isLocal = $this->isLocalHostFront();
        $protocol = $isLocal ? ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') : 'https';
        $host = $_SERVER['HTTP_HOST'] ?? 'app.groboapp.com';

        return $protocol . '://' . $host;
    }

    /**
     * URL absoluta a una pantalla del front (alineado con getCorrectPath / auth.js).
     *
     * @param string $pathQuery ej. "panel/misformularios", "panel/mensajes?alcance=personal&hilo=3"
     */
    public function buildFrontAbsoluteUrl(string $pathQuery): string {
        $origin = $this->getFrontOrigin();
        $isLocal = $this->isLocalHostFront();
        $pathQuery = ltrim(trim($pathQuery), '/');
        $qPos = strpos($pathQuery, '?');
        $pathOnly = $qPos === false ? $pathQuery : substr($pathQuery, 0, $qPos);
        $qs = $qPos === false ? '' : substr($pathQuery, $qPos);
        if ($isLocal) {
            if (preg_match('#^(panel|admin|usuario|superadmin)/(.+)$#i', $pathOnly, $m)) {
                $folder = strtolower($m[1]);
                $rest = $m[2];
                if (!preg_match('/\.html$/i', $rest)) {
                    $rest .= '.html';
                }

                return $origin . '/URBE-API-DRIVEN/front/paginas/' . $folder . '/' . $rest . $qs;
            }

            return $origin . '/URBE-API-DRIVEN/front/' . $pathOnly . $qs;
        }

        return $origin . '/' . $pathOnly . $qs;
    }

    /**
     * Entrada en la sede con ?next=... para que Auth redirija tras el login (misma lógica que QR).
     */
    public function buildInstitutionLoginContinueUrl(?string $instSlug, string $absoluteContinueUrl): string {
        $slug = $instSlug !== null ? strtolower(trim($instSlug)) : '';
        $invalid = ['', 'null', 'undefined', '0', 'superadmin', 'sistema global'];
        if (in_array($slug, $invalid, true)) {
            return $absoluteContinueUrl;
        }

        return rtrim($this->getBaseUrl($slug), '/') . '/?next=' . rawurlencode($absoluteContinueUrl);
    }

    public function sendRegistrationEmail($to, $nombre, $username, $token, $instName, $slug, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['reg_subject'] . " - " . strtoupper($instName);
        $link = $this->getBaseUrl() . "/paginas/confirmar.html?token=$token&inst=$slug";
        
        $body = $this->getTemplate(
            $t['reg_title'],
            $t['reg_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
            " . $t['reg_created'] . " <b>" . htmlspecialchars($instName) . "</b>.<br>
            " . $t['reg_user'] . " <b>" . htmlspecialchars($username) . "</b>.<br><br>
            " . $t['reg_confirm_paragraph'],
            $link, $t['reg_btn'], $instName, $lang
        );

        return $this->executeSend($to, $subject, $body);
    }

    public function sendResetPasswordEmail($to, $nombre, $token, $instName, $slug, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['reset_subject'] . " - " . strtoupper($instName);
        $link = $this->getBaseUrl() . "/paginas/resetear.html?token=$token&inst=$slug";
        
        $body = $this->getTemplate(
            $t['reset_title'],
            $t['reset_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
            " . $t['reset_paragraph'] . " <b>" . htmlspecialchars($instName) . "</b>.<br><br>
            " . $t['reset_paragraph2'],
            $link, $t['reset_btn'], $instName, $lang
        );

        return $this->executeSend($to, $subject, $body);
    }

    /**
     * @param array<int, string> $logins
     */
    public function sendForgotUsernameEmail($to, $nombre, array $logins, $instName, $slug, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['forgot_user_subject'] . ' - ' . strtoupper($instName);
        $slug = is_string($slug) ? trim($slug) : '';
        $loginLink = $slug !== ''
            ? rtrim($this->getBaseUrl($slug), '/') . '/'
            : rtrim($this->getBaseUrl(), '/') . '/index.html';

        $items = '';
        foreach ($logins as $u) {
            $u = trim((string) $u);
            if ($u === '') {
                continue;
            }
            $items .= '<li style="margin:6px 0;font-weight:600;">' . htmlspecialchars($u) . '</li>';
        }
        $listBlock = $items !== ''
            ? '<p style="margin:16px 0 8px;"><b>' . htmlspecialchars($t['forgot_user_list_intro']) . '</b></p><ul style="margin:0 0 16px 20px;padding:0;">' . $items . '</ul>'
            : '';

        $body = $this->getTemplate(
            $t['forgot_user_title'],
            $t['forgot_user_hello'] . ' <b>' . htmlspecialchars($nombre) . '</b>,<br><br>'
            . $t['forgot_user_intro'] . ' <b>' . htmlspecialchars($instName) . '</b>.<br><br>'
            . $listBlock
            . $t['forgot_user_footer'],
            $loginLink,
            $t['forgot_user_btn'],
            $instName,
            $lang
        );

        return $this->executeSend($to, $subject, $body);
    }

    public function getLastSendIssue(): ?string {
        return $this->lastSendIssue;
    }

    private function sendFailed(string $issue): bool {
        $this->lastSendIssue = $issue;
        error_log('MailService: envío no aceptado [' . $issue . ']');
        return false;
    }

public function executeSend($to, $subject, $body, $replyTo = null) {
        $this->lastSendIssue = null;
        // Kill switch: Hostinger u otro SMTP suspendido / mantenimiento.
        // MAIL_ENABLED=0|false|off → no intenta SMTP (evita re-suspensión por reintentos).
        $mailEnabled = getenv('MAIL_ENABLED');
        if ($mailEnabled !== false && $mailEnabled !== '') {
            $v = strtolower(trim((string) $mailEnabled));
            if (in_array($v, ['0', 'false', 'off', 'no'], true)) {
                return $this->sendFailed('MAIL-DISABLED');
            }
        }

        $toAddr = is_string($to) ? trim($to) : '';
        if ($toAddr === '' || !filter_var($toAddr, FILTER_VALIDATE_EMAIL)) {
            return $this->sendFailed('MAIL-ADDRESS');
        }

        if (trim((string) $this->host) === '' || trim((string) $this->pass) === '') {
            return $this->sendFailed('SMTP-CONFIG');
        }

        if (!MailRateLimiter::allowSend('smtp', $toAddr)) {
            return $this->sendFailed('MAIL-LIMIT');
        }

        // PHPMailer limpia su último error al cerrar la sesión. Conservar solo el
        // número de rechazo sobrevive al cierre sin guardar datos del correo.
        $smtp = new class extends SMTP {
            public ?string $rejectionCode = null;

            protected function setError($message, $detail = '', $smtp_code = '', $smtp_code_ex = '') {
                parent::setError($message, $detail, $smtp_code, $smtp_code_ex);
                if (preg_match('/^[45][0-9]{2}$/D', (string) $smtp_code)) {
                    $this->rejectionCode = (string) $smtp_code;
                }
            }
        };
        $mail = new PHPMailer(true);
        $mail->setSMTPInstance($smtp);
        try {
            $mail->isSMTP();
            $mail->Host       = $this->host;
            $hasUser = (isset($this->user) && trim((string)$this->user) !== '');
            $hasPass = (isset($this->pass) && trim((string)$this->pass) !== '');
            $mail->SMTPAuth   = ($hasUser && $hasPass);
            if ($mail->SMTPAuth) {
                $mail->Username   = $this->user;
                $mail->Password   = $this->pass;
            }

            if ($this->secure === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } elseif ($this->secure === 'none') {
                $mail->SMTPSecure = '';
                $mail->SMTPAutoTLS = false;
            } else {
                // default tls (STARTTLS)
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }
            $mail->Port       = $this->port;
            $mail->CharSet    = 'UTF-8';

            // Debug opcional por entorno (solo para diagnosticar en local)
            $debug = getenv('MAIL_DEBUG');
            if ($debug !== false && (string)$debug !== '' && (string)$debug !== '0') {
                $mail->SMTPDebug = 2;
                $mail->Debugoutput = function ($str, $level) {
                    error_log("[MAIL_DEBUG:$level] " . $str);
                };
            }

            $mail->setFrom($this->fromEmail ?: $this->user, $this->fromName ?: 'GROBO');
            if ($replyTo !== null && $replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                $mail->addReplyTo($replyTo);
            }
            $mail->addAddress($toAddr);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $body;

            if ($mail->send()) {
                return true;
            }
        } catch (Exception $e) {
            // No propagar el texto devuelto por el relay ni datos del correo.
        }
        return $this->sendFailed($smtp->rejectionCode === null ? 'SMTP-TRANSPORT' : 'SMTP-' . $smtp->rejectionCode);
    }

public function getTemplate($title, $message, $link = '', $btnText = '', $instName = '', $lang = 'es') {
        $t = MailLang::get($lang);
        $botonHtml = '';
        if (!empty($link) && !empty($btnText)) {
            $botonHtml = "
                <div style='text-align: center; margin: 32px 0 28px;'>
                    <a href=\"$link\" style='background-color: #1a5d3b; color: #fff; padding: 14px 28px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block; font-size: 14px;'>$btnText</a>
                </div>";
        }

        $geckosUrl = 'https://geckos.uy';
        $footerText = htmlspecialchars($t['footer_developed']);

        return "
        <div style='background-color: #f0f2f5; padding: 40px 20px; font-family: \"Segoe UI\", Arial, sans-serif;'>
            <div style='max-width: 580px; margin: 0 auto; background-color: #ffffff; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,0.08);'>
                <div style='background-color: #1a5d3b; padding: 28px 24px; text-align: center;'>
                    <h1 style='color: #fff; margin: 0; font-size: 24px; font-weight: 600;'>GROBO</h1>
                    <p style='color: #a8e6cf; margin: 8px 0 0; font-size: 12px; letter-spacing: 0.5px;'>" . htmlspecialchars($t['subtitle_bioterios']) . ($instName ? ' · ' . htmlspecialchars($instName) : '') . "</p>
                </div>
                <div style='padding: 36px 32px; color: #333;'>
                    <h2 style='color: #1a1a1a; margin: 0 0 20px; font-size: 18px; font-weight: 600;'>$title</h2>
                    <div style='font-size: 15px; line-height: 1.65;'>$message</div>
                    $botonHtml
                </div>
                <div style='background-color: #f8f9fa; padding: 20px 24px; text-align: center; border-top: 1px solid #eee;'>
                    <p style='margin: 0; font-size: 12px; color: #555;'>
                        <a href=\"$geckosUrl\" style='color: #1a5d3b; text-decoration: none; font-weight: 600;'>$footerText</a>
                    </p>
                </div>
            </div>
        </div>";
    }
/**
 * Envía notificación incluyendo el desglose de insumos
 * @param string|null $slug Slug de la institución para enlace (opcional)
 * @param string $lang Idioma del correo (es, en, pt)
 */
public function sendInsumoNotification($to, $nombre, $idformA, $nota, $estado, $insumosHtml, $instName, $slug = null, $lang = 'es') {
    $t = MailLang::get($lang);
    $subject = $t['insumo_subject'] . " #$idformA - " . strtoupper($instName);
    $dest = $this->buildFrontAbsoluteUrl('panel/misformularios');
    $link = $this->buildInstitutionLoginContinueUrl($slug !== null && $slug !== '' ? (string) $slug : null, $dest);

    $mensajeCompleto = "
        " . $t['insumo_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
        " . $t['insumo_updated'] . " <b>#$idformA</b> " . $t['insumo_has_been'] . " <b>" . htmlspecialchars($estado) . "</b>.<br><br>
        <b>" . $t['insumo_detail'] . "</b><br>
        $insumosHtml<br><br>
        <b>" . $t['insumo_observations'] . "</b><br>
        <i>" . htmlspecialchars($nota) . "</i>
    ";

    $body = $this->getTemplate($t['insumo_title'], $mensajeCompleto, $link, $t['insumo_btn'], $instName, $lang);

    return $this->executeSend($to, $subject, $body);
}


/**
     * Envía confirmación de solicitud de Animales Vivos
     * Recibe un array $data con todos los detalles del formulario
     * @param string $lang Idioma del correo (es, en, pt)
     */
public function sendAnimalOrderConfirmation($to, $nombre, $instName, $data, $lang = 'es', $instSlug = null) {
        $t = MailLang::get($lang);
        $subject = $t['animal_subject'] . " #" . $data['id'] . " - " . strtoupper($instName);

        $detalleHtml = "
            " . $t['animal_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
            " . $t['animal_received'] . "<br><br>

            <div style='background-color: #f8f9fa; padding: 15px; border-radius: 6px; border: 1px solid #e9ecef;'>
                <div style='border-bottom: 1px solid #ddd; padding-bottom: 10px; margin-bottom: 10px;'>
                    <h3 style='margin: 0; color: #1a5d3b;'>" . $t['animal_order'] . " #{$data['id']}</h3>
                    <p style='margin: 5px 0 0; color: #555; font-size: 13px;'>" . $t['animal_protocol'] . " <strong>{$data['protocolo']}</strong></p>
                </div>

                <table style='width: 100%; border-collapse: collapse; font-size: 14px; margin-bottom: 15px;'>
                    <tr><td style='padding: 5px 0; color: #666; width: 40%;'>" . $t['animal_species'] . "</td><td style='padding: 5px 0; font-weight: bold;'>{$data['especie']}</td></tr>
                    <tr><td style='padding: 5px 0; color: #666;'>" . $t['animal_cepa'] . "</td><td style='padding: 5px 0; font-weight: bold;'>{$data['cepa']}</td></tr>
                    <tr><td style='padding: 5px 0; color: #666;'>" . $t['animal_details'] . "</td><td style='padding: 5px 0;'>{$data['detalles']}</td></tr>
                </table>

                <div style='background-color: #fff; border: 1px solid #ddd; border-radius: 4px; overflow: hidden; margin-bottom: 15px;'>
                    <table style='width: 100%; text-align: center; border-collapse: collapse;'>
                        <tr style='background-color: #f1f1f1; font-size: 11px; color: #666;'>
                            <th style='padding: 8px;'>" . $t['animal_males'] . "</th>
                            <th style='padding: 8px;'>" . $t['animal_females'] . "</th>
                            <th style='padding: 8px;'>" . $t['animal_indist'] . "</th>
                            <th style='padding: 8px; color: #1a5d3b;'>" . $t['animal_total'] . "</th>
                        </tr>
                        <tr style='font-size: 15px;'>
                            <td style='padding: 10px; border-right: 1px solid #eee;'>{$data['machos']}</td>
                            <td style='padding: 10px; border-right: 1px solid #eee;'>{$data['hembras']}</td>
                            <td style='padding: 10px; border-right: 1px solid #eee;'>{$data['indistintos']}</td>
                            <td style='padding: 10px; font-weight: bold; color: #1a5d3b;'>{$data['total']}</td>
                        </tr>
                    </table>
                </div>

                <p style='margin: 5px 0; font-size: 14px;'><strong>" . $t['animal_fecha_retiro'] . "</strong> {$data['fecha_retiro']}</p>
                
                <div style='background-color: #fff3cd; padding: 10px; font-size: 13px; margin-top: 15px; border-left: 3px solid #ffc107;'>
                    <strong>" . $t['animal_aclaraciones'] . "</strong><br>
                    <i style='color: #555;'>" . ($data['aclaracion'] ? htmlspecialchars($data['aclaracion']) : $t['animal_sin_obs']) . "</i>
                </div>
            </div>
        ";

        $dest = $this->buildFrontAbsoluteUrl('panel/misformularios');
        $cta = $this->buildInstitutionLoginContinueUrl($instSlug !== null && $instSlug !== '' ? (string) $instSlug : null, $dest);
        $body = $this->getTemplate($t['animal_title'], $detalleHtml, $cta, $t['mail_btn_mis_formularios'] ?? $t['animal_title'], $instName, $lang);

        return $this->executeSend($to, $subject, $body);
    }
    /**
     * Envío de confirmación para Reactivos/Insumos
     * @param string $lang Idioma del correo (es, en, pt)
     */
    public function sendReactivoOrderConfirmation($to, $nombre, $instName, $data, $lang = 'es', $instSlug = null) {
        $t = MailLang::get($lang);
        $subject = $t['reactivo_subject'] . " #" . $data['id'] . " - " . strtoupper($instName);

        $detalleHtml = "
            " . $t['reactivo_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
            " . $t['reactivo_received'] . "<br><br>

            <div style='background-color: #f8f9fa; padding: 15px; border-radius: 6px; border: 1px solid #e9ecef;'>
                <div style='border-bottom: 1px solid #ddd; padding-bottom: 10px; margin-bottom: 10px;'>
                    <h3 style='margin: 0; color: #1a5d3b;'>" . $t['animal_order'] . " #{$data['id']}</h3>
                    <p style='margin: 5px 0 0; color: #555; font-size: 13px;'>" . $t['animal_protocol'] . " <strong>{$data['protocolo']}</strong></p>
                </div>

                <table style='width: 100%; border-collapse: collapse; font-size: 14px; margin-bottom: 15px;'>
                    <tr>
                        <td style='padding: 8px; border-bottom: 1px solid #eee; color: #666; width: 40%;'>" . $t['reactivo_insumo'] . "</td>
                        <td style='padding: 8px; border-bottom: 1px solid #eee; font-weight: bold; color: #1a5d3b;'>{$data['insumo']}</td>
                    </tr>
                    <tr>
                        <td style='padding: 8px; border-bottom: 1px solid #eee; color: #666;'>" . $t['reactivo_cantidad'] . "</td>
                        <td style='padding: 8px; border-bottom: 1px solid #eee; font-weight: bold;'>{$data['cantidad']}</td>
                    </tr>
                    <tr>
                        <td style='padding: 8px; border-bottom: 1px solid #eee; color: #666;'>" . $t['reactivo_fecha_retiro'] . "</td>
                        <td style='padding: 8px; border-bottom: 1px solid #eee;'>{$data['fecha_retiro']}</td>
                    </tr>
                </table>
                
                <div style='background-color: #fff3cd; padding: 10px; font-size: 13px; margin-top: 15px; border-left: 3px solid #ffc107;'>
                    <strong>" . $t['animal_aclaraciones'] . "</strong><br>
                    <i style='color: #555;'>" . ($data['aclaracion'] ? htmlspecialchars($data['aclaracion']) : $t['animal_sin_obs']) . "</i>
                </div>
            </div>
        ";

        $dest = $this->buildFrontAbsoluteUrl('panel/misformularios');
        $cta = $this->buildInstitutionLoginContinueUrl($instSlug !== null && $instSlug !== '' ? (string) $instSlug : null, $dest);
        $body = $this->getTemplate($t['reactivo_title'], $detalleHtml, $cta, $t['mail_btn_mis_formularios'] ?? $t['reactivo_title'], $instName, $lang);

        return $this->executeSend($to, $subject, $body);
    }

/**
     * Envía la confirmación profesional para Pedido de Insumos Experimentales
     * @param string|null $slug Slug de la institución para enlace (opcional)
     * @param string $lang Idioma del correo (es, en, pt)
     */
    public function sendInsumoExpOrder($to, $nombre, $instName, $data, $slug = null, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['insumo_exp_subject'] . " #" . $data['id'] . " - " . strtoupper($instName);
        $fecha = date('d/m/Y H:i');

        $itemsHtml = "";
        foreach ($data['items'] as $item) {
            $itemsHtml .= "
            <tr>
                <td style='padding: 8px; border-bottom: 1px solid #eee; color: #333;'>{$item['nombre']}</td>
                <td style='padding: 8px; border-bottom: 1px solid #eee; text-align: center; font-weight: bold;'>{$item['cantidad']}</td>
                <td style='padding: 8px; border-bottom: 1px solid #eee; text-align: center; color: #777; font-size: 11px;'>{$item['unidad']}</td>
            </tr>";
        }

        $dest = $this->buildFrontAbsoluteUrl('panel/misformularios');
        $loginLink = $this->buildInstitutionLoginContinueUrl($slug !== null && $slug !== '' ? (string) $slug : null, $dest);

        $deptoName = $data['deptoName'] ?? $t['insumo_exp_sin_depto'];
        $retiro = $data['fecRetiroA'] ?? $t['insumo_exp_a_coordinar'];

        $mensaje = "
            <p style='margin: 0 0 16px;'>" . $t['insumo_exp_hello'] . " <strong>" . htmlspecialchars($nombre) . "</strong>,</p>
            <p style='margin: 0 0 16px;'>" . $t['insumo_exp_registered'] . " <strong>" . htmlspecialchars($deptoName) . "</strong>.</p>

            <div style='background-color: #f8f9fa; padding: 16px; border-radius: 6px; margin: 20px 0; border: 1px solid #e9ecef;'>
                <p style='margin: 5px 0; font-size: 13px;'><strong>" . $t['insumo_exp_pedido'] . "</strong> #{$data['id']}</p>
                <p style='margin: 5px 0; font-size: 13px;'><strong>" . $t['insumo_exp_fecha'] . "</strong> {$fecha}</p>
                <p style='margin: 5px 0; font-size: 13px;'><strong>" . $t['insumo_exp_retiro'] . "</strong> " . htmlspecialchars($retiro) . "</p>
                " . (!empty($data['aclaraA']) ? "<p style='margin: 5px 0; font-size: 13px;'><strong>" . $t['insumo_exp_nota'] . "</strong> " . htmlspecialchars($data['aclaraA']) . "</p>" : "") . "
            </div>

            <table style='width: 100%; border-collapse: collapse; margin-top: 12px; font-size: 13px;'>
                <thead>
                    <tr style='background-color: #f0f0f0;'>
                        <th style='padding: 8px; text-align: left; color: #444;'>" . $t['insumo_exp_descripcion'] . "</th>
                        <th style='padding: 8px; text-align: center; color: #444;'>" . $t['insumo_exp_cant'] . "</th>
                        <th style='padding: 8px; text-align: center; color: #444;'>" . $t['insumo_exp_unidad'] . "</th>
                    </tr>
                </thead>
                <tbody>
                    $itemsHtml
                </tbody>
            </table>
        ";

        $body = $this->getTemplate($t['insumo_exp_title'], $mensaje, $loginLink, $t['insumo_exp_btn'], $instName, $lang);

        return $this->executeSend($to, $subject, $body);
    }
/**
         * Envía la resolución (Aprobación/Rechazo) de una solicitud de protocolo
         * @param string|null $slug Slug de la institución para enlace (opcional)
         * @param string $lang Idioma del correo (es, en, pt)
         */
        public function sendProtocolDecision($to, $nombre, $tituloProt, $estado, $mensajeAdmin, $instName, $slug = null, $lang = 'es') {
            $t = MailLang::get($lang);
            $isApproved = ($estado == 1);
            $statusText = $isApproved ? $t['protocol_approved'] : $t['protocol_rejected'];
            $color      = $isApproved ? "#1a5d3b" : "#dc3545";
            $bgBadge    = $isApproved ? "#d4edda" : "#f8d7da";
            $icon       = $isApproved ? "✅" : "⚠️";

            $subject = $t['protocol_subject'] . " $statusText - " . strtoupper($instName);

            $htmlContent = "
                " . $t['protocol_hello'] . " <b>" . htmlspecialchars($nombre) . "</b>,<br><br>
                " . $t['protocol_processed'] . " <b>" . htmlspecialchars($instName) . "</b>:<br>
                
                <div style='background-color: #f8f9fa; padding: 15px; border-radius: 6px; margin: 15px 0; border: 1px solid #eee;'>
                    <h3 style='margin: 0; color: #333; font-size: 16px;'>" . htmlspecialchars($tituloProt) . "</h3>
                </div>

                <div style='background-color: $bgBadge; border-left: 5px solid $color; padding: 15px; margin-bottom: 20px;'>
                    <p style='margin: 0; font-size: 12px; color: #555; text-transform: uppercase; font-weight: bold;'>" . $t['protocol_status'] . "</p>
                    <h2 style='margin: 5px 0 0; color: $color; font-size: 20px;'>$icon $statusText</h2>
                </div>
            ";

            if (!empty($mensajeAdmin)) {
                $htmlContent .= "
                <div style='border: 1px solid #ddd; border-radius: 4px; overflow: hidden;'>
                    <div style='background-color: #eee; padding: 8px 15px; font-weight: bold; font-size: 13px; color: #555;'>
                        " . $t['protocol_comments'] . "
                    </div>
                    <div style='padding: 15px; background-color: #fff; color: #333; font-style: italic;'>
                        " . nl2br(htmlspecialchars($mensajeAdmin)) . "
                    </div>
                </div>";
            } else {
                $htmlContent .= "<p style='color: #777; font-size: 13px;'><i>" . $t['protocol_sin_comentarios'] . "</i></p>";
            }

            $dest = $this->buildFrontAbsoluteUrl('panel/misprotocolos');
            $cta = $this->buildInstitutionLoginContinueUrl($slug !== null && $slug !== '' ? (string) $slug : null, $dest);
            $body = $this->getTemplate($t['protocol_title'], $htmlContent, $cta, $t['mail_btn_mis_protocolos'] ?? $t['protocol_title'], $instName, $lang);

            return $this->executeSend($to, $subject, $body);
        }

    /**
     * Envía el código de verificación para eliminación total de usuario (Superadmin).
     */
    public function sendDeleteVerificationCode($to, $adminName, $code, $userLogin, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['delete_code_subject'] . ' - GROBO';
        $msg = $t['delete_code_hello'] . ' <b>' . htmlspecialchars($adminName) . '</b>,<br><br>'
            . $t['delete_code_intro'] . ' <b>' . htmlspecialchars($userLogin) . '</b>.<br><br>'
            . '<p style="font-size: 18px; font-weight: bold; letter-spacing: 4px; color: #1a5d3b;">' . htmlspecialchars($code) . '</p>'
            . '<p style="color: #666;">' . $t['delete_code_code'] . '</p>'
            . '<p style="font-size: 12px; color: #999;">' . $t['delete_code_expires'] . '</p>';
        $body = $this->getTemplate($t['delete_code_title'], $msg, '', '', 'GROBO', $lang);
        return $this->executeSend($to, $subject, $body);
    }

    /**
     * Envía el resumen tras eliminación total de usuario (Superadmin).
     */
    public function sendDeleteSummary($to, $adminName, $deletedUserLogin, $code, $detail, $lang = 'es') {
        $t = MailLang::get($lang);
        $subject = $t['delete_summary_subject'] . ' - GROBO';
        $msg = $t['delete_code_hello'] . ' <b>' . htmlspecialchars($adminName) . '</b>,<br><br>'
            . $t['delete_summary_intro'] . '<br><br>'
            . '<strong>' . $t['delete_summary_user'] . '</strong> ' . htmlspecialchars($deletedUserLogin) . '<br>'
            . '<strong>' . $t['delete_summary_code'] . '</strong> ' . htmlspecialchars($code) . '<br><br>'
            . '<strong>' . $t['delete_summary_detail'] . '</strong><br>' . nl2br(htmlspecialchars($detail));
        $body = $this->getTemplate($t['delete_summary_title'], $msg, '', '', 'GROBO', $lang);
        return $this->executeSend($to, $subject, $body);
    }

    /**
     * Envía el código de verificación para eliminación total de un hilo de mensajería.
     */
    public function sendThreadDeleteVerificationCode(
        string $to,
        string $adminName,
        string $code,
        int $hiloId,
        string $asunto,
        string $instName,
        string $lang = 'es'
    ): bool {
        $t = MailLang::get($lang);
        $subject = ($t['thread_delete_code_subject'] ?? 'Código de verificación - Eliminación de conversación') . ' - GROBO';
        $asunto = trim((string) $asunto);
        $hiloLabel = ($t['thread_delete_code_hilo'] ?? 'Hilo') . ' #' . (int) $hiloId;
        $msg = ($t['delete_code_hello'] ?? 'Hola') . ' <b>' . htmlspecialchars($adminName) . '</b>,<br><br>'
            . ($t['thread_delete_code_intro'] ?? 'Has solicitado la eliminación total de una conversación interna.') . '<br><br>'
            . '<strong>' . htmlspecialchars($hiloLabel) . '</strong><br>'
            . (($asunto !== '') ? ('<strong>' . htmlspecialchars($t['thread_delete_code_asunto'] ?? 'Asunto') . ':</strong> ' . htmlspecialchars($asunto) . '<br>') : '')
            . '<br>'
            . '<p style="font-size: 18px; font-weight: bold; letter-spacing: 4px; color: #1a5d3b;">' . htmlspecialchars($code) . '</p>'
            . '<p style="color: #666;">' . htmlspecialchars($t['delete_code_code'] ?? 'Tu código de verificación es:') . '</p>'
            . '<p style="font-size: 12px; color: #999;">' . htmlspecialchars($t['delete_code_expires'] ?? 'Válido por 10 minutos.') . '</p>';
        $body = $this->getTemplate(($t['thread_delete_code_title'] ?? 'Código de verificación'), $msg, '', '', $instName ?: 'GROBO', $lang);
        return $this->executeSend($to, $subject, $body);
    }

    /**
     * Envía resumen tras eliminación total del hilo.
     */
    public function sendThreadDeleteSummary(
        string $to,
        string $adminName,
        string $code,
        int $hiloId,
        string $asunto,
        string $instName,
        string $lang = 'es'
    ): bool {
        $t = MailLang::get($lang);
        $subject = ($t['thread_delete_summary_subject'] ?? 'Eliminación de conversación confirmada') . ' - GROBO';
        $asunto = trim((string) $asunto);
        $hiloLabel = ($t['thread_delete_code_hilo'] ?? 'Hilo') . ' #' . (int) $hiloId;
        $msg = ($t['delete_code_hello'] ?? 'Hola') . ' <b>' . htmlspecialchars($adminName) . '</b>,<br><br>'
            . ($t['thread_delete_summary_intro'] ?? 'Se eliminó la conversación interna solicitada.') . '<br><br>'
            . '<strong>' . htmlspecialchars($hiloLabel) . '</strong><br>'
            . (($asunto !== '') ? ('<strong>' . htmlspecialchars($t['thread_delete_code_asunto'] ?? 'Asunto') . ':</strong> ' . htmlspecialchars($asunto) . '<br>') : '')
            . '<strong>' . htmlspecialchars($t['thread_delete_summary_code'] ?? 'Código') . ':</strong> ' . htmlspecialchars($code);
        $body = $this->getTemplate(($t['thread_delete_summary_title'] ?? 'Eliminación confirmada'), $msg, '', '', $instName ?: 'GROBO', $lang);
        return $this->executeSend($to, $subject, $body);
    }

    /**
     * Notificación por correo de cada mensaje interno (nuevo hilo o respuesta).
     *
     * @param string $lang es|en|pt
     */
    public function sendInternalMessageNotification(
        string $to,
        string $nombreDest,
        string $asunto,
        string $cuerpoPlano,
        string $instName,
        string $nombreRemitente,
        string $lang = 'es',
        ?string $instSlug = null,
        ?int $hiloId = null,
        bool $esInstitucional = false,
        ?array $mensajeAnterior = null
    ): bool {
        $t = MailLang::get($lang);
        $subject = ($t['msg_int_email_subject'] ?? 'Nuevo mensaje') . ': ' . $asunto . ($instName !== '' ? ' — ' . $instName : '');
        $nombreDestHtml = $nombreDest !== '' ? htmlspecialchars($nombreDest, ENT_QUOTES, 'UTF-8') : '';
        $helloTarget = $nombreDestHtml !== '' ? $nombreDestHtml : htmlspecialchars($to, ENT_QUOTES, 'UTF-8');

        $mensajeCompleto = $t['msg_int_hello'] . ' <b>' . $helloTarget . '</b>,<br><br>'
            . $t['msg_int_intro'] . '<br><br>'
            . '<b>' . htmlspecialchars($t['msg_int_from'], ENT_QUOTES, 'UTF-8') . '</b> '
            . htmlspecialchars($nombreRemitente, ENT_QUOTES, 'UTF-8') . '<br>'
            . '<b>' . htmlspecialchars($t['msg_int_subject_label'], ENT_QUOTES, 'UTF-8') . '</b> '
            . htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8');

        if (!empty($t['msg_int_session_hint'])) {
            $mensajeCompleto .= '<br><br><p style="font-size:13px;color:#666;margin:0;">'
                . htmlspecialchars($t['msg_int_session_hint'], ENT_QUOTES, 'UTF-8') . '</p>';
        }

        $hid = ($hiloId !== null && $hiloId > 0) ? (int) $hiloId : 0;
        if ($esInstitucional) {
            $path = 'panel/mensajes_institucion' . ($hid > 0 ? ('?hilo=' . $hid) : '');
        } else {
            $path = 'panel/mensajes?alcance=personal' . ($hid > 0 ? ('&hilo=' . $hid) : '');
        }
        $abs = $this->buildFrontAbsoluteUrl($path);
        $slugNorm = $instSlug !== null ? strtolower(trim($instSlug)) : '';
        $cta = $this->buildInstitutionLoginContinueUrl($slugNorm !== '' ? $slugNorm : null, $abs);
        $btn = htmlspecialchars($t['msg_int_btn'] ?? 'Mensajes', ENT_QUOTES, 'UTF-8');
        $body = $this->getTemplate($t['msg_int_title'], $mensajeCompleto, $cta, $btn, $instName, $lang);

        return $this->executeSend($to, $subject, $body);
    }

    public function getSupportMailTo(): string
    {
        $e = getenv('SUPPORT_MAIL_TO');
        if ($e !== false && trim((string) $e) !== '') {
            return trim((string) $e);
        }

        return 'soporte@appgrobo.com';
    }

    /** Correo comercial (consultas / presupuestos desde el panel). */
    public function getSalesMailTo(): string
    {
        $e = getenv('SALES_MAIL_TO');
        if ($e !== false && trim((string) $e) !== '') {
            return trim((string) $e);
        }

        return 'ventas@groboapp.com';
    }

    /**
     * Envía consulta de ventas al equipo comercial. Reply-To = correo del usuario.
     *
     * @param string $categoria ej. venta
     */
    public function sendSalesInquiryEmail(
        string $mensajePlano,
        string $userEmail,
        string $userName,
        string $userLogin,
        string $instName,
        string $categoria = 'venta'
    ): bool {
        $to = $this->getSalesMailTo();
        $cat = htmlspecialchars($categoria, ENT_QUOTES, 'UTF-8');
        $subject = '[GROBO · ' . $categoria . '] Consulta desde el panel';
        $instHtml = $instName !== ''
            ? '<p><b>Institución:</b> ' . htmlspecialchars($instName, ENT_QUOTES, 'UTF-8') . '</p>'
            : '';
        $msg = '<p><b>Categoría:</b> ' . $cat . '</p>'
            . '<p><b>Usuario:</b> ' . htmlspecialchars($userName, ENT_QUOTES, 'UTF-8')
            . ' · <code>' . htmlspecialchars($userLogin, ENT_QUOTES, 'UTF-8') . '</code></p>'
            . '<p><b>Correo de contacto (responder a):</b> '
            . htmlspecialchars($userEmail, ENT_QUOTES, 'UTF-8') . '</p>'
            . $instHtml
            . '<div style="background:#f8f9fa;padding:14px;border-radius:6px;border:1px solid #e9ecef;margin-top:12px;">'
            . nl2br(htmlspecialchars($mensajePlano, ENT_QUOTES, 'UTF-8')) . '</div>';

        $body = $this->getTemplate('Consulta comercial GROBO', $msg, 'https://groboapp.com/', 'Ver GROBO en groboapp.com', $instName !== '' ? $instName : 'GROBO', 'es');

        return $this->executeSend($to, $subject, $body, $userEmail);
    }

    /**
     * Notifica a soporte Gecko: ticket nuevo o nueva respuesta del usuario.
     */
    public function sendSupportNotifyGecko(
        int $ticketId,
        string $asunto,
        string $cuerpoPlano,
        string $usuarioNombre,
        string $usuarioLogin,
        string $instName,
        bool $esNuevo
    ): bool {
        $tipo = $esNuevo ? 'Nuevo ticket' : 'Respuesta del usuario';
        $subject = "[GROBO #{$ticketId}] {$tipo}: " . mb_substr($asunto, 0, 120);
        $instHtml = $instName !== '' ? '<p><b>Institución:</b> ' . htmlspecialchars($instName, ENT_QUOTES, 'UTF-8') . '</p>' : '';
        $msg = '<p><b>' . htmlspecialchars($tipo, ENT_QUOTES, 'UTF-8') . '</b> · ID #' . (int) $ticketId . '</p>'
            . '<p><b>Asunto:</b> ' . htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><b>Usuario:</b> ' . htmlspecialchars($usuarioNombre, ENT_QUOTES, 'UTF-8')
            . ' · <code>' . htmlspecialchars($usuarioLogin, ENT_QUOTES, 'UTF-8') . '</code></p>'
            . $instHtml
            . '<div style="background:#f8f9fa;padding:14px;border-radius:6px;border:1px solid #e9ecef;margin-top:12px;">'
            . nl2br(htmlspecialchars($cuerpoPlano, ENT_QUOTES, 'UTF-8')) . '</div>';

        $body = $this->getTemplate('Soporte GROBO', $msg, '', '', 'Gecko', 'es');

        return $this->executeSend($this->getSupportMailTo(), $subject, $body);
    }

    /**
     * Respuesta del equipo Gecko al correo del usuario que abrió el ticket.
     */
    public function sendSupportReplyToUser(
        string $toEmail,
        string $nombreUsuario,
        int $ticketId,
        string $asunto,
        string $cuerpoPlano,
        string $instName,
        string $lang = 'es'
    ): bool {
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $t = MailLang::get($lang);
        $subject = ($t['support_user_reply_subject'] ?? 'Respuesta a su ticket') . " #{$ticketId}";
        $hello = ($t['support_user_reply_hello'] ?? 'Hola') . ' <b>' . htmlspecialchars($nombreUsuario, ENT_QUOTES, 'UTF-8') . '</b>,<br><br>';
        $intro = $t['support_user_reply_intro'] ?? 'El equipo de soporte respondió a su consulta.';
        $asuntoLbl = $t['support_user_reply_ticket_subject'] ?? 'Asunto del ticket';
        $msg = $hello . $intro . '<br><br>'
            . '<p><b>' . htmlspecialchars($asuntoLbl, ENT_QUOTES, 'UTF-8') . ':</b> '
            . htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<div style="background:#f8f9fa;padding:14px;border-radius:6px;border:1px solid #e9ecef;">'
            . nl2br(htmlspecialchars($cuerpoPlano, ENT_QUOTES, 'UTF-8')) . '</div>';

        $body = $this->getTemplate(
            $t['support_user_reply_title'] ?? 'Respuesta de soporte',
            $msg,
            '',
            '',
            $instName !== '' ? $instName : 'GROBO',
            $lang
        );

        return $this->executeSend($toEmail, $subject, $body);
    }
}
