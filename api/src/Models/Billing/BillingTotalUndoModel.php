<?php
declare(strict_types=1);

namespace App\Models\Billing;

use App\Utils\AccountingAudit;
use PDO;

final class BillingTotalUndoModel
{
    public function __construct(private PDO $db) {}

    private function rows(string $sql, array $args, bool $lock = false): array
    {
        if ($lock && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** The snapshot also identifies the unchanged billing context. It is never returned to clients. */
    public function state(string $kind, int $inst, int $id, bool $lock = false): ?array
    {
        if ($kind === 'ALOJ') {
            $segments = $this->rows('SELECT IdAlojamiento, cuentaapagar, totalpago, idprotA, IdUsrA,
                    IdTipoAlojamiento, CantidadCaja, PrecioCajaMomento, fechavisado, hastafecha,
                    finalizado, totaldiasdefinidos
                FROM alojamiento WHERE IdInstitucion = ? AND historia = ?
                ORDER BY fechavisado, IdAlojamiento', [$inst, $id], $lock);
            return $segments ? ['segments' => $segments] : null;
        }

        $form = $this->rows('SELECT f.tipoA, f.IdUsrA, f.estado, f.DerivadoActivo,
                tf.categoriaformulario, tf.exento, tf.descuento
            FROM formularioe f INNER JOIN tipoformularios tf ON tf.IdTipoFormulario = f.tipoA
            WHERE f.IdInstitucion = ? AND f.idformA = ?', [$inst, $id], $lock)[0] ?? null;
        if (!$form) {
            return null;
        }
        $headers = $kind === 'INSUMO'
            ? $this->rows('SELECT idPrecioinsumosformulario AS id, preciototal AS price, totalpago
                FROM precioinsumosformulario WHERE idformA = ? ORDER BY idPrecioinsumosformulario LIMIT 2', [$id], $lock)
            : $this->rows('SELECT IdPrecioForm AS id, precioformulario AS price, totalpago, precioanimalmomento, fechaIniForm
                FROM precioformulario WHERE idformA = ? ORDER BY IdPrecioForm LIMIT 2', [$id], $lock);
        if (count($headers) > 1 || ($kind === 'INSUMO' && !$headers)) {
            return null;
        }
        $header = $headers[0] ?? null;
        $lines = $kind === 'INSUMO'
            ? $this->rows('SELECT IdForminsumo AS id, IdInsumo, cantidad, PrecioMomentoInsumo AS price
                FROM forminsumo WHERE idPrecioinsumosformulario = ? ORDER BY IdForminsumo', [$header['id']], $lock)
            : [];
        $quantities = $kind === 'INSUMO' ? [] : $this->rows('SELECT idsexoA, machoA, hembraA, indistintoA, totalA, organo
            FROM sexoe WHERE idformA = ? ORDER BY idsexoA', [$id], $lock);
        return ['form' => $form, 'header' => $header, 'lines' => $lines, 'quantities' => $quantities];
    }

    public function latestChange(string $type, int $inst, int $id): ?array
    {
        // AccountingAudit encodes root keys in this order, so target matching is exact.
        return $this->rows('SELECT id_bitacora, id_usuario, detalle FROM bitacora
            WHERE tabla_afectada = ? AND accion = ? AND detalle LIKE ?
            ORDER BY id_bitacora DESC LIMIT 1',
            [AccountingAudit::NAMESPACE . $inst, AccountingAudit::ACTION,
                '%"reference_type":"' . $type . '","reference":' . $id . ',%'])[0] ?? null;
    }

    public function housingSegmentChanged(int $inst, int $history, int $after): bool
    {
        return (bool) $this->rows('SELECT 1 FROM bitacora b
            WHERE b.tabla_afectada = ? AND b.accion = ? AND b.id_bitacora > ?
            AND b.detalle LIKE \'%"reference_type":"tramo",%\'
            AND CAST(JSON_EXTRACT(CASE WHEN JSON_VALID(b.detalle) THEN b.detalle ELSE NULL END,
                \'$.reference\') AS UNSIGNED) IN (
                    SELECT IdAlojamiento FROM alojamiento WHERE IdInstitucion = ? AND historia = ?
                ) LIMIT 1', [AccountingAudit::NAMESPACE . $inst, AccountingAudit::ACTION, $after, $inst, $history]);
    }

    /** A payment followed by a refund can leave the same balance but still invalidate an undo. */
    public function paymentRevision(string $kind, int $inst, int $id): int
    {
        $housingTypes = "('PAGO_ALOJ', 'LIQUIDACION_ALOJ', 'DEVOLUCION_ALOJ')";
        $filter = $kind === 'ALOJ'
            ? "TipoHistorial IN $housingTypes"
            : "TipoHistorial NOT IN $housingTypes AND TipoHistorial <> 'CARGA_SALDO'";
        return (int) ($this->rows("SELECT IdHistoPago FROM historialpago
            WHERE IdInstitucion = ? AND IdFormA = ? AND $filter ORDER BY IdHistoPago DESC LIMIT 1",
            [$inst, $id])[0]['IdHistoPago'] ?? 0);
    }

    public function restore(string $kind, int $inst, int $id, array $current, array $previous): void
    {
        if ($kind === 'ALOJ') {
            $stmt = $this->db->prepare('UPDATE alojamiento SET cuentaapagar = ?
                WHERE IdAlojamiento = ? AND IdInstitucion = ? AND historia = ?');
            foreach ($previous['parts'] as [$segment, $price]) {
                $stmt->execute([$price, $segment, $inst, $id]);
            }
            return;
        }
        if ($kind === 'INSUMO') {
            [$header, $price] = $previous['header'];
            $this->db->prepare('UPDATE precioinsumosformulario SET preciototal = ?
                WHERE idPrecioinsumosformulario = ? AND idformA = ?
                AND EXISTS (SELECT 1 FROM formularioe WHERE idformA = ? AND IdInstitucion = ?)')
                ->execute([$price, $header, $id, $id, $inst]);
            $stmt = $this->db->prepare('UPDATE forminsumo SET PrecioMomentoInsumo = ?
                WHERE idPrecioinsumosformulario = ? AND IdForminsumo = ?
                AND EXISTS (SELECT 1 FROM formularioe WHERE idformA = ? AND IdInstitucion = ?)');
            foreach ($previous['parts'] as [$line, $price]) {
                $stmt->execute([$price, $header, $line, $id, $inst]);
            }
            return;
        }
        $identity = [$current['header']['id'], $id, $id, $inst];
        if ($previous['header'] === null) {
            // The edit created this price row. An empty, unpaid row can go back to not existing.
            $this->db->prepare('DELETE FROM precioformulario WHERE IdPrecioForm = ? AND idformA = ?
                AND COALESCE(totalpago, 0) = 0
                AND EXISTS (SELECT 1 FROM formularioe WHERE idformA = ? AND IdInstitucion = ?)')
                ->execute($identity);
        } else {
            $this->db->prepare('UPDATE precioformulario SET precioformulario = ?
                WHERE IdPrecioForm = ? AND idformA = ?
                AND EXISTS (SELECT 1 FROM formularioe WHERE idformA = ? AND IdInstitucion = ?)')
                ->execute([$previous['header'][1], ...$identity]);
        }
    }
}
