<?php
declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Billing\BillingModel;
use App\Models\Billing\BillingTotalUndoModel;
use App\Utils\AccountingAudit;
use App\Utils\AlojamientoCobro;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class BillingTotalUndoService
{
    private const KINDS = ['ALOJ', 'ANIMAL', 'REACTIVO', 'INSUMO'];
    private const VERSION = 1;
    private BillingTotalUndoModel $undo;

    public function __construct(private PDO $db, private BillingModel $billing)
    {
        $this->undo = new BillingTotalUndoModel($db);
    }

    private function validate(string $kind, int $inst, int $id, int $actor): void
    {
        if (!in_array($kind, self::KINDS, true) || min($inst, $id, $actor) < 1) {
            throw new InvalidArgumentException('billing_fijar_invalido');
        }
    }

    private function type(string $kind): string
    {
        return $kind === 'ALOJ' ? 'alojamiento' : 'pedido';
    }

    private function stateMatches(string $kind, ?array $state): bool
    {
        if (!$state || $kind === 'ALOJ') {
            return $state !== null;
        }
        $category = strtolower((string) $state['form']['categoriaformulario']);
        $actual = str_contains($category, 'insumo') ? 'INSUMO'
            : (str_contains($category, 'reactiv') ? 'REACTIVO' : (str_contains($category, 'animal') ? 'ANIMAL' : ''));
        return $actual === $kind && (int) $state['form']['exento'] !== 1;
    }

    private function prices(string $kind, array $state): array
    {
        $price = static fn ($raw) => $raw === null ? null : (string) $raw;
        $header = $state['header'] ?? null;
        return [
            'header' => $header === null ? null : [(int) $header['id'], $price($header['price'])],
            'parts' => $kind === 'ALOJ'
                ? array_map(static fn ($r) => [(int) $r['IdAlojamiento'], $price($r['cuentaapagar'])], $state['segments'])
                : array_map(static fn ($r) => [(int) $r['id'], $price($r['price'])], $state['lines']),
        ];
    }

    private function fingerprint(array $state): string
    {
        return hash('sha256', json_encode($state, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    private function display(string $kind, array $prices): array
    {
        if ($kind === 'ALOJ') {
            $sum = array_sum(array_column($prices['parts'], 1));
            return $sum > 0 ? ['mode' => 'fixed', 'total' => $sum] : ['mode' => 'automatic', 'total' => null];
        }
        $value = $prices['header'][1] ?? null;
        return $value === null
            ? ['mode' => $kind === 'INSUMO' ? 'automatic' : 'unset', 'total' => null]
            : ['mode' => 'fixed', 'total' => (float) $value];
    }

    private function visibleTotal(string $kind, int $inst, array $state, array $display, string $date): ?float
    {
        if ($display['total'] !== null) {
            return (float) $display['total'];
        }
        if ($kind === 'ALOJ') {
            return AlojamientoCobro::resumenFacturable($this->db, $inst, $state['segments'], $date)['total'];
        }
        if ($kind === 'INSUMO') {
            return round(array_sum(array_map(static fn ($line) => (float) $line['cantidad'] * (float) $line['price'], $state['lines'])), 2);
        }
        return null;
    }

    public function save(string $kind, int $inst, int $id, int $actor, float $total): void
    {
        $this->validate($kind, $inst, $id, $actor);
        if (!is_finite($total) || $total < 0) {
            throw new InvalidArgumentException('billing_fijar_invalido');
        }
        AccountingAudit::transaction($this->db, function () use ($kind, $inst, $id, $actor, $total) {
            $before = $this->undo->state($kind, $inst, $id, true);
            if (!$this->stateMatches($kind, $before)) {
                $error = (int) ($before['form']['exento'] ?? 0) === 1 ? 'billing_fijar_exento'
                    : ($kind === 'ALOJ' ? 'billing_fijar_aloj_no_encontrado' : 'billing_fijar_form_no_encontrado');
                throw new RuntimeException($error);
            }
            $previous = $this->prices($kind, $before);
            $revision = $this->undo->paymentRevision($kind, $inst, $id);
            $capture = function () use ($kind, $inst, $id, $previous, $revision): ?array {
                $after = $this->undo->state($kind, $inst, $id, true);
                if (!$this->stateMatches($kind, $after)) {
                    throw new RuntimeException('billing_undo_unavailable');
                }
                if ($previous === $this->prices($kind, $after)) {
                    return null;
                }
                return [
                    'version' => self::VERSION, 'kind' => $kind, 'previous' => $previous,
                    'expected' => $this->fingerprint($after), 'payment' => $revision,
                ];
            };
            if ($kind === 'ALOJ') {
                $this->billing->updateAlojamientoCuentaTotalPorHistoria($id, $total, $inst, $actor, $capture);
            } elseif ($kind === 'INSUMO') {
                $this->billing->updateInsumoPedidoPrecioTotal($id, $total, $inst, $actor, $capture);
            } else {
                $this->billing->updateFormularioPrecioTotal($id, $total, $inst, $actor, $capture);
            }
        });
    }

    private function candidate(string $kind, int $inst, int $id, int $actor): ?array
    {
        $event = $this->undo->latestChange($this->type($kind), $inst, $id);
        if (!$event || (int) $event['id_usuario'] !== $actor) {
            return null;
        }
        $record = json_decode($event['detalle'], true);
        $snapshot = $record['total_undo'] ?? null;
        if (($record['operation'] ?? null) !== 'CAMBIO_PRECIO'
            || ($record['reference_type'] ?? null) !== $this->type($kind) || ($record['reference'] ?? null) !== $id
            || ($snapshot['version'] ?? null) !== self::VERSION || ($snapshot['kind'] ?? null) !== $kind
            || !is_array($snapshot['previous'] ?? null) || !is_string($snapshot['expected'] ?? null)
            || !is_int($snapshot['payment'] ?? null)) {
            return null;
        }
        return [...$snapshot, 'id' => (int) $event['id_bitacora']];
    }

    private function review(string $kind, int $inst, int $id, ?array $state, array $change): bool
    {
        if (!$this->stateMatches($kind, $state) || !hash_equals($change['expected'], $this->fingerprint($state))
            || $this->undo->paymentRevision($kind, $inst, $id) !== $change['payment']) {
            return false;
        }
        return $kind === 'ALOJ'
            ? !$this->undo->housingSegmentChanged($inst, $id, $change['id'])
            : $this->billing->isLocalTotalRestorable($id, $inst, $kind === 'INSUMO');
    }

    public function availability(string $kind, int $inst, int $id, int $actor): ?array
    {
        $this->validate($kind, $inst, $id, $actor);
        $change = $this->candidate($kind, $inst, $id, $actor);
        if (!$change) {
            return null;
        }
        $state = $this->undo->state($kind, $inst, $id);
        if (!$this->review($kind, $inst, $id, $state, $change)) {
            return null;
        }
        return [
            'change_id' => $change['id'],
            'before' => $this->display($kind, $change['previous']),
            'after' => $this->display($kind, $this->prices($kind, $state)),
        ];
    }

    public function revert(string $kind, int $inst, int $id, int $actor, int $changeId): void
    {
        $this->validate($kind, $inst, $id, $actor);
        AccountingAudit::transaction($this->db, function () use ($kind, $inst, $id, $actor, $changeId) {
            $state = $this->undo->state($kind, $inst, $id, true);
            $change = $this->candidate($kind, $inst, $id, $actor);
            if (!$change || $change['id'] !== $changeId || !$this->review($kind, $inst, $id, $state, $change)) {
                throw new RuntimeException('billing_undo_unavailable');
            }
            $current = $this->prices($kind, $state);
            $restored = $change['previous'];
            $now = $this->display($kind, $current);
            $then = $this->display($kind, $restored);
            $this->undo->restore($kind, $inst, $id, $state, $restored);
            $after = $this->undo->state($kind, $inst, $id, true);
            if (!$this->stateMatches($kind, $after) || $this->prices($kind, $after) !== $restored) {
                throw new RuntimeException('billing_undo_unavailable');
            }
            $date = date('Y-m-d');
            $totalBefore = $this->visibleTotal($kind, $inst, $state, $now, $date);
            $totalAfter = $this->visibleTotal($kind, $inst, $after, $then, $date);
            $paid = $kind === 'ALOJ' ? max(array_column($after['segments'], 'totalpago')) : ($after['header']['totalpago'] ?? 0);
            if ((float) $paid > round((float) $totalAfter, 2) + 0.000001) {
                throw new RuntimeException('billing_fijar_menor_pagado');
            }
            $details = [['field' => 'Movimiento original', 'before' => null, 'after' => 'M-' . $changeId]];
            if ($now['mode'] !== $then['mode']) {
                $labels = ['fixed' => 'Fijado', 'automatic' => 'Automático', 'unset' => 'Sin total guardado'];
                $details[] = ['field' => 'Modo del total', 'before' => $labels[$now['mode']], 'after' => $labels[$then['mode']]];
            }
            AccountingAudit::change($this->db, $inst, $actor, 'REVERSION_PRECIO', $this->type($kind), $id,
                $kind === 'ALOJ' ? 'Se deshizo el cambio de total del alojamiento' : 'Se deshizo el cambio de total del pedido',
                $totalBefore, $totalAfter, (int) ($state['form']['IdUsrA'] ?? $state['segments'][0]['IdUsrA'] ?? 0) ?: null,
                $details);
        });
    }
}
