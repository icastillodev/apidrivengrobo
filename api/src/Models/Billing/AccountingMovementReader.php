<?php
declare(strict_types=1);

namespace App\Models\Billing;

use App\Utils\AccountingAudit;
use PDO;
use PDOStatement;

final class AccountingMovementReader
{
    public function __construct(private PDO $db) {}

    private function hasPaymentField(string $field): bool
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return in_array($field, array_column($this->db->query('PRAGMA table_info(historialpago)')->fetchAll(), 'name'), true);
        }
        $stmt = $this->db->prepare('SHOW COLUMNS FROM historialpago LIKE ?');
        $stmt->execute([$field]);
        return (bool) $stmt->fetchColumn();
    }

    private function sources(int $inst): array
    {
        if ($inst <= 0) {
            throw new \InvalidArgumentException('Institución inválida.');
        }
        $transfer = $this->hasPaymentField('IdentificadorTransferencia') ? 'h.IdentificadorTransferencia' : 'NULL';
        $comment = $this->hasPaymentField('Comentario') ? 'h.Comentario' : 'NULL';
        $pdf = $this->hasPaymentField('ComprobantePdfNombre') ? 'h.ComprobantePdfNombre' : 'NULL';
        $payment = "SELECT 'P' AS source, h.IdHistoPago AS movement_id, h.fecha AS event_date,
                     h.IdUsrAAdmin AS actor_id, h.IdUsrA AS affected_id,
                     CASE WHEN h.TipoHistorial = 'CARGA_SALDO' AND CAST(h.Monto AS DECIMAL(18,4)) < 0 THEN 'RETIRO'
                          WHEN h.TipoHistorial = 'CARGA_SALDO' THEN 'INGRESO'
                          WHEN h.TipoHistorial LIKE 'DEVOLUCION%' THEN 'DEVOLUCION'
                          WHEN h.TipoHistorial LIKE 'PAGO%' OR h.TipoHistorial LIKE 'LIQUIDACION%' THEN 'PAGO'
                          ELSE 'OTRO' END AS kind,
                     h.TipoHistorial AS operation,
                     CASE WHEN h.TipoHistorial LIKE '%ALOJ' THEN 'alojamiento'
                          WHEN h.TipoHistorial LIKE '%DERIV' THEN 'derivado' ELSE 'pedido' END AS reference_type,
                     NULLIF(h.IdFormA, 0) AS reference_id, NULL AS concept,
                     h.Monto AS amount, NULL AS previous_amount, NULL AS new_amount,
                     $transfer AS transfer, $comment AS note, $pdf AS receipt, NULL AS detail, NULL AS actor_role
                     FROM historialpago h WHERE h.IdInstitucion = ?";
        // The namespace is an exact match. General audit records (including login) never qualify.
        $json = static fn (string $key): string => "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(b.detalle) THEN b.detalle ELSE NULL END, '$.$key')), 'null')";
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $json = static fn (string $key): string => "JSON_EXTRACT(CASE WHEN JSON_VALID(b.detalle) THEN b.detalle ELSE NULL END, '$.$key')";
        }
        $roles = implode(', ', AccountingAudit::WRITER_ROLES);
        $actorRole = $json('actor_role');
        $operation = $json('operation');
        $changes = "SELECT 'M', b.id_bitacora, b.fecha_hora, b.id_usuario, CAST({$json('affected')} AS UNSIGNED),
                     CASE WHEN {$json('operation')} LIKE 'TARIFA%' THEN 'TARIFA' ELSE 'AJUSTE' END,
                     {$json('operation')}, {$json('reference_type')}, CAST({$json('reference')} AS UNSIGNED),
                     {$json('concept')}, NULL, {$json('before')}, {$json('after')}, NULL, NULL, NULL, {$json('details')}, CAST($actorRole AS UNSIGNED)
                     FROM bitacora b WHERE b.tabla_afectada = ? AND b.accion = ? AND JSON_VALID(b.detalle) = 1
                     AND (
                       CAST($actorRole AS UNSIGNED) IN ($roles)
                       OR ($actorRole IS NULL AND (
                         $operation NOT IN ('IMPORTE_PEDIDO','IMPORTE_DERIVADO','CAMBIO_PEDIDO','ANULACION_DERIVADA','AJUSTE_ALOJAMIENTO')
                         OR EXISTS (SELECT 1 FROM tienetipor r WHERE r.IdUsrA = b.id_usuario AND r.IdTipousrA IN ($roles))
                       ))
                     )";
        $parts = [$payment, $changes];
        $args = [$inst, AccountingAudit::NAMESPACE . $inst, AccountingAudit::ACTION];

        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            // Legacy notes only qualify if their historical institution is explicit,
            // or the immutable segment primary key can be resolved in this institution.
            $parts[] = "SELECT 'H', b.id_bitacora, b.fecha_hora, b.id_usuario, a.IdUsrA,
                         'AJUSTE', 'PRECIO_HISTORICO', 'tramo', a.IdAlojamiento,
                         CONCAT('Precio del tramo de alojamiento #', a.historia), NULL, NULL,
                         TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(b.detalle, ' en tramo ID: ', 1), ' a ', -1)),
                         NULL, NULL, NULL, NULL, NULL
                         FROM bitacora b
                         INNER JOIN alojamiento a ON a.IdAlojamiento = CAST(SUBSTRING_INDEX(b.detalle, ' en tramo ID: ', -1) AS UNSIGNED)
                         WHERE a.IdInstitucion = ? AND b.accion = 'UPDATE' AND b.tabla_afectada = 'alojamiento'
                         AND b.detalle REGEXP '^Ajustó precio a [0-9]+([.][0-9]+)? en tramo ID: [0-9]+$'";
            $parts[] = "SELECT 'H', b.id_bitacora, b.fecha_hora, b.id_usuario, NULL,
                         'AJUSTE', 'PRECIO_HISTORICO', 'alojamiento',
                         CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(b.detalle, ' inst=', 1), 'historia=', -1) AS UNSIGNED),
                         'Total del alojamiento', NULL, NULL,
                         TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(b.detalle, ' (admin ', 1), '→ ', -1)),
                         NULL, NULL, NULL, NULL, NULL
                         FROM bitacora b WHERE b.accion = 'UPDATE' AND b.tabla_afectada = 'alojamiento'
                         AND b.detalle REGEXP '^Fijar total cuenta historia=[0-9]+ inst=[0-9]+ → [0-9]+([.][0-9]+)? [(]admin [0-9]+[)]$'
                         AND CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(b.detalle, ' → ', 1), ' inst=', -1) AS UNSIGNED) = ?";
            array_push($args, $inst, $inst);
        }
        return [implode(' UNION ALL ', $parts), $args];
    }

    private function query(int $inst, array $filters): array
    {
        [$source, $params] = $this->sources($inst);
        // A person can have duplicate profiles from older imports. Do not duplicate a movement.
        $name = static fn (string $col): string => "(SELECT NULLIF(TRIM(CONCAT_WS(' ', p.NombreA, p.ApellidoA)), '')
                         FROM personae p WHERE p.IdUsrA = m.$col AND m.$col > 0 ORDER BY p.IdPersonaA LIMIT 1)";
        $actor = $name('actor_id');
        $affected = $name('affected_id');
        $from = " FROM ($source) m";
        $where = [];
        $kind = (string) ($filters['type'] ?? 'all');
        if ($kind !== 'all') {
            if (!in_array($kind, ['INGRESO', 'RETIRO', 'PAGO', 'DEVOLUCION', 'AJUSTE', 'TARIFA', 'OTRO'], true)) {
                throw new \InvalidArgumentException('Tipo de movimiento inválido.');
            }
            $where[] = 'm.kind = ?';
            $params[] = $kind;
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            if (strlen($search) > 160) {
                throw new \InvalidArgumentException('Búsqueda demasiado larga.');
            }
            if (preg_match('/^([PMH])-([0-9]+)$/iD', $search, $match)) {
                $where[] = 'm.source = ? AND m.movement_id = ?';
                array_push($params, strtoupper($match[1]), (int) $match[2]);
            } elseif (preg_match('/^#?\s*([0-9]+)$/D', $search, $match)) {
                $where[] = '(m.movement_id = ? OR m.reference_id = ? OR m.transfer = ?)';
                array_push($params, (int) $match[1], (int) $match[1], $match[1]);
            } else {
                $escaped = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
                $expressions = ['m.operation', 'm.reference_type', 'm.concept', 'm.note', 'm.transfer', 'm.receipt', 'm.detail', $actor, $affected];
                $where[] = '(' . implode(' OR ', array_map(static fn ($expr) => "COALESCE($expr, '') LIKE ? ESCAPE '!'", $expressions)) . ')';
                array_push($params, ...array_fill(0, count($expressions), $escaped));
            }
        }
        if ($where) {
            $from .= ' WHERE ' . implode(' AND ', $where);
        }
        return [$from, $params, "SELECT m.*, $actor AS actor, $affected AS affected"];
    }

    private function statement(string $sql, array $params): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach ($params as $index => $param) {
            $stmt->bindValue($index + 1, $param, is_int($param) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        return $stmt;
    }

    public function page(int $inst, array $filters, int $page, int $perPage): array
    {
        [$from, $params, $select] = $this->query($inst, $filters);
        $perPage = max(1, min(100, $perPage));
        $total = (int) $this->statement('SELECT COUNT(*)' . $from, $params)->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $rows = $this->statement($select . $from . ' ORDER BY m.event_date DESC, m.source ASC, m.movement_id DESC LIMIT ? OFFSET ?',
            [...$params, $perPage, ($page - 1) * $perPage])->fetchAll(PDO::FETCH_ASSOC);
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage, 'total' => $total];
    }

    public function cursor(int $inst, array $filters): PDOStatement
    {
        [$from, $params, $select] = $this->query($inst, $filters);
        return $this->statement($select . $from . ' ORDER BY m.event_date DESC, m.source ASC, m.movement_id DESC', $params);
    }
}
