<?php
declare(strict_types=1);

namespace App\Utils;

use PDO;

/**
 * Writes business-level accounting changes to the existing append-only bitácora.
 * Payments and wallet movements already live in historialpago and must not be written twice.
 */
final class AccountingAudit
{
    public const ACTION = 'MOVIMIENTO_CONTABLE';
    public const NAMESPACE = 'contable:';
    // Mismos perfiles habilitados para operar en Facturación.
    public const WRITER_ROLES = [1, 2, 4, 5, 6];

    public static function canWrite(array $session): bool
    {
        return (int) ($session['userId'] ?? 0) > 0
            && in_array((int) ($session['role'] ?? 0), self::WRITER_ROLES, true);
    }

    public static function requireWriter(array $session): void
    {
        if (!self::canWrite($session)) {
            throw new \DomainException('Tu perfil no tiene permiso para hacer cambios contables.');
        }
    }

    public static function actor(): ?int
    {
        try {
            return (int) (Auditoria::getDatosSesion()['userId'] ?? 0) ?: null;
        } catch (AuthenticationException $e) {
            return null;
        }
    }

    public static function change(
        PDO $db, int $institution, ?int $actor, string $operation, string $referenceType, int $reference,
        string $concept, $before, $after, ?int $affected = null, array $details = [], ?array $totalUndo = null
    ): void {
        // A normal request can update its calculated estimate without becoming a financial adjustment.
        // An affected account or someone passed by the caller must never become the author.
        try {
            $session = Auditoria::getDatosSesion();
        } catch (AuthenticationException $e) {
            return;
        }
        if (!self::canWrite($session) || (int) ($session['userId'] ?? 0) !== $actor) {
            return;
        }
        if ($institution < 1 || !$db->inTransaction()) {
            throw new \LogicException('El movimiento contable requiere institución y transacción.');
        }
        $before = self::money($before);
        $after = self::money($after);
        if ($before === $after && !$details && $totalUndo === null) {
            return;
        }
        $movement = [
            'operation' => $operation, 'reference_type' => $referenceType, 'reference' => $reference,
            'concept' => $concept, 'before' => $before, 'after' => $after,
            'affected' => $affected, 'details' => $details, 'actor_role' => (int) $session['role'],
        ];
        if ($totalUndo !== null) {
            // Internal restoration data is not projected by AccountingMovementReader.
            $movement['total_undo'] = $totalUndo;
        }
        $json = json_encode($movement, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($totalUndo !== null && strlen($json) > 65535) {
            // Do not save a price that would overflow bitacora.detalle (TEXT).
            throw new \RuntimeException('billing_undo_snapshot_too_large');
        }
        $stmt = $db->prepare('INSERT INTO bitacora (id_usuario, accion, tabla_afectada, detalle, fecha_hora)
                             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)');
        $stmt->execute([$actor, self::ACTION, self::NAMESPACE . $institution, $json]);
    }

    /** Reads what was actually persisted, including rounding by the database. */
    public static function value(PDO $db, string $sql, array $params)
    {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();
        return $value === false ? null : $value;
    }

    private static function money($value): ?string
    {
        return $value !== null ? number_format((float) $value, 4, '.', '') : null;
    }

    /** Use in operations that don't already manage their own transaction. */
    public static function transaction(PDO $db, callable $write)
    {
        if ($db->inTransaction()) {
            return $write();
        }
        $db->beginTransaction();
        try {
            $result = $write();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** Locks and reads the monetary fields for an existing entity before updating it. */
    public static function snapshot(PDO $db, string $sql, array $params, bool $lock = false): ?array
    {
        $stmt = $db->prepare($sql . ($lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function housing(PDO $db, int $inst, int $history, bool $lock = false): array
    {
        if ($lock) {
            $stmt = $db->prepare('SELECT IdAlojamiento FROM alojamiento WHERE historia = ? AND IdInstitucion = ?'
                . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE'));
            $stmt->execute([$history, $inst]);
            $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        return self::snapshot($db, 'SELECT SUM(cuentaapagar) AS total, MAX(totalpago) AS paid,
                MIN(IdUsrA) AS owner, MIN(PrecioCajaMomento) AS low_price, MAX(PrecioCajaMomento) AS high_price
                FROM alojamiento WHERE historia = ? AND IdInstitucion = ?', [$history, $inst]) ?? [];
    }

    public static function form(PDO $db, int $inst, int $form, string $module, bool $derived, bool $lock = false): ?array
    {
        if ($derived) {
            return self::snapshot($db, 'SELECT ff.monto_total AS total, ff.IdUsrSolicitante AS owner
                FROM facturacion_formulario_derivado ff
                INNER JOIN formulario_derivacion d ON ff.IdFormularioDerivacion = d.IdFormularioDerivacion
                WHERE d.idformA = ? AND ff.IdInstitucionCobradora = ? AND d.Activo = 1 LIMIT 1', [$form, $inst], $lock);
        }
        $sql = $module === 'insumos'
            ? 'LEFT JOIN precioinsumosformulario p ON p.idformA = f.idformA'
            : 'LEFT JOIN precioformulario p ON p.idformA = f.idformA';
        $price = $module === 'insumos'
            ? 'COALESCE(p.preciototal, (SELECT SUM(fi.cantidad * fi.PrecioMomentoInsumo) FROM forminsumo fi WHERE fi.idPrecioinsumosformulario = p.idPrecioinsumosformulario))'
            : 'p.precioformulario';
        return self::snapshot($db, "SELECT $price AS total, f.IdUsrA AS owner
            FROM formularioe f $sql WHERE f.idformA = ? AND f.IdInstitucion = ? LIMIT 1", [$form, $inst], $lock);
    }

    public static function formChange(PDO $db, int $inst, int $form, string $module, bool $derived, ?array $before): void
    {
        $after = self::form($db, $inst, $form, $module, $derived);
        $label = ['animales' => 'animales', 'reactivos' => 'reactivos', 'insumos' => 'insumos'][$module];
        self::change($db, $inst, self::actor(), 'CAMBIO_PEDIDO', $derived ? 'derivado' : 'pedido', $form,
            ($derived ? 'Total de la facturación derivada de ' : 'Total del pedido de ') . $label,
            $before['total'] ?? null, $after['total'] ?? null, (int) ($after['owner'] ?? $before['owner'] ?? 0) ?: null);
    }

    public static function differences(array $before, array $after, array $fields): array
    {
        $changes = [];
        foreach ($fields as $key => $label) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            if ($old !== $new && (!is_numeric($old) || !is_numeric($new) || self::money($old) !== self::money($new))) {
                $changes[] = ['field' => $label, 'before' => $old, 'after' => $new];
            }
        }
        return $changes;
    }
}
