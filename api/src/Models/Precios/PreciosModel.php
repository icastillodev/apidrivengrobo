<?php
namespace App\Models\Precios;

use App\Utils\AccountingAudit;

use App\Utils\AlojamientoCobro;

class PreciosModel {
    private $db;

    public function __construct($db) { 
        $this->db = $db; 
    }

    public function getInstData($instId) {
        $cols = 'IdInstitucion, tituloprecios, NombreInst, PrecioJornadaTrabajoExp, Logo, LogoEnPdf';
        if (AlojamientoCobro::hasColumn($this->db, 'institucion', 'AlojamientoCobroModo')) {
            $cols .= ', AlojamientoCobroModo';
        }
        $sql = "SELECT {$cols} FROM institucion WHERE IdInstitucion = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return [
                'IdInstitucion' => 0,
                'tituloprecios' => '',
                'NombreInst' => '',
                'PrecioJornadaTrabajoExp' => 0,
                'Logo' => null,
                'LogoEnPdf' => 0,
                'alojamiento_cobro_modo' => AlojamientoCobro::MODO_CONTENIDO,
            ];
        }
        $row['LogoEnPdf'] = isset($row['LogoEnPdf']) ? (int)$row['LogoEnPdf'] : 0;
        $row['alojamiento_cobro_modo'] = AlojamientoCobro::normalizeModo($row['AlojamientoCobroModo'] ?? null);
        unset($row['AlojamientoCobroModo']);
        return $row;
    }

    public function getEspecies($instId) {
        $sql = "SELECT idespA, EspeNombreA, Panimal 
                FROM especiee WHERE IdInstitucion = ? ORDER BY EspeNombreA ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getSubespecies($instId) {
        $sql = "SELECT s.idsubespA, s.idespA, s.SubEspeNombreA, s.Psubanimal, s.Existe 
                FROM subespecie s
                WHERE s.idespA IN (SELECT idespA FROM especiee WHERE IdInstitucion = ?)
                ORDER BY s.SubEspeNombreA ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getTipoAlojamiento($instId) {
        $cols = 't.IdTipoAlojamiento, t.NombreTipoAlojamiento, t.DetalleTipoAlojamiento, t.idespA, t.PrecioXunidad';
        if (AlojamientoCobro::hasColumn($this->db, 'tipoalojamiento', 'PrecioXSujeto')) {
            $cols .= ', t.PrecioXSujeto';
        }
        if (AlojamientoCobro::hasColumn($this->db, 'tipoalojamiento', 'AlojamientoCobroModo')) {
            $cols .= ', t.AlojamientoCobroModo';
        }
        $sql = "SELECT {$cols}
                FROM tipoalojamiento t
                INNER JOIN especiee e ON t.idespA = e.idespA
                WHERE e.IdInstitucion = ? AND t.Habilitado = 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['alojamiento_cobro_modo'] = AlojamientoCobro::normalizeModo($row['AlojamientoCobroModo'] ?? null);
            unset($row['AlojamientoCobroModo']);
        }
        unset($row);
        return $rows;
    }

    public function getServiciosInst($instId) {
        $sql = "SELECT IdServicioInst, NombreServicioInst, MedidaServicioInst, CantidadPorMedidaInst, Precio 
                FROM serviciosinst 
                WHERE IdInstitucion = ? AND Habilitado = 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    // --- MÉTODOS DE INSUMOS RECUPERADOS ---
    public function getInsumos($instId) {
        $sql = "SELECT idInsumo, NombreInsumo, PrecioInsumo, TipoInsumo, CantidadInsumo 
                FROM insumo WHERE IdInstitucion = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getInsumosExp($instId) {
        $sql = "SELECT IdInsumoexp, NombreInsumo, PrecioInsumo, CantidadInsumo, TipoInsumo 
                FROM insumoexperimental WHERE IdInstitucion = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
    // ----------------------------------------

    public function setAlojamientoCobroModo(int $instId, string $modo): bool
    {
        if ($instId <= 0
            || !AlojamientoCobro::instTrazabilidadHabilitada($this->db, $instId)
            || !AlojamientoCobro::hasColumn($this->db, 'institucion', 'AlojamientoCobroModo')) {
            return false;
        }
        return AccountingAudit::transaction($this->db, function () use ($instId, $modo) {
            $this->saveBillingMode($instId, AlojamientoCobro::normalizeModo($modo));
            return true;
        });
    }

    private function saveBillingMode(int $inst, string $mode): void
    {
        $sql = 'SELECT AlojamientoCobroModo AS mode FROM institucion WHERE IdInstitucion = ?';
        $before = AccountingAudit::snapshot($this->db, $sql, [$inst], true);
        $this->db->prepare('UPDATE institucion SET AlojamientoCobroModo = ? WHERE IdInstitucion = ?')->execute([$mode, $inst]);
        $after = AccountingAudit::snapshot($this->db, $sql, [$inst]);
        AccountingAudit::change($this->db, $inst, AccountingAudit::actor(), 'TARIFA_MODO', 'institucion', $inst,
            'Modo de cobro de alojamientos', null, null, null,
            AccountingAudit::differences($before ?? [], $after ?? [], ['mode' => 'Modo de cobro']));
    }

    public function updateTariff($items, $tituloprecios, $instId, ?string $alojamientoCobroModo = null) {
        $this->db->beginTransaction();
        try {
            $this->db->prepare("UPDATE institucion SET tituloprecios = ? WHERE IdInstitucion = ?")
                     ->execute([$tituloprecios, $instId]);

            if ($alojamientoCobroModo !== null
                && AlojamientoCobro::hasColumn($this->db, 'institucion', 'AlojamientoCobroModo')
                && AlojamientoCobro::instTrazabilidadHabilitada($this->db, (int) $instId)) {
                $this->saveBillingMode((int) $instId, AlojamientoCobro::normalizeModo($alojamientoCobroModo));
            }

            foreach ($items as $item) {
                $this->updateTariffItem($item, (int) $instId);
            }

            \App\Utils\Auditoria::log($this->db, 'UPDATE', 'precios_multiples', "Modificó el Tarifario Financiero ($tituloprecios)");
            
            $this->db->commit();
            return true;

        } catch (\Exception $e) {
            $this->db->rollBack();
            throw new \Exception("Error en BD actualizando tarifas: " . $e->getMessage());
        }
    }

    private function updateTariffItem(array $item, int $inst): void
    {
        // Identifiers come from these fixed maps, never from the request.
        $specs = [
            'especie' => ['especiee', 'idespA', 'EspeNombreA', 'Panimal', false, 'Especie'],
            'subespecie' => ['subespecie', 'idsubespA', 'SubEspeNombreA', 'Psubanimal', true, 'Subespecie'],
            'alojamiento' => ['tipoalojamiento', 'IdTipoAlojamiento', 'NombreTipoAlojamiento', 'PrecioXunidad', true, 'Tipo de alojamiento'],
            'servicio' => ['serviciosinst', 'IdServicioInst', 'NombreServicioInst', 'Precio', false, 'Servicio'],
            'insumo' => ['insumo', 'idInsumo', 'NombreInsumo', 'PrecioInsumo', false, 'Insumo'],
            'insumo-exp' => ['insumoexperimental', 'IdInsumoexp', 'NombreInsumo', 'PrecioInsumo', false, 'Insumo experimental'],
        ];
        $type = $item['type'] ?? '';
        $id = (int) ($item['id'] ?? 0);
        if ($id <= 0 || !isset($specs[$type])) {
            return;
        }
        [$table, $key, $name, $priceColumn, $scopedBySpecies, $label] = $specs[$type];
        $price = (float) ($item['precio'] ?? 0);
        $extraColumns = $updates = $fields = [];
        if ($type === 'alojamiento') {
            if (AlojamientoCobro::hasColumn($this->db, $table, 'PrecioXSujeto')) {
                $extraColumns[] = 'c.PrecioXSujeto AS subject_price';
                $updates['PrecioXSujeto'] = $price;
                $fields['subject_price'] = 'Tarifa por sujeto/día';
            }
            if (isset($item['cobro_modo']) && AlojamientoCobro::hasColumn($this->db, $table, 'AlojamientoCobroModo')
                && AlojamientoCobro::instTrazabilidadHabilitada($this->db, $inst)) {
                $extraColumns[] = 'c.AlojamientoCobroModo AS mode';
                $updates['AlojamientoCobroModo'] = AlojamientoCobro::normalizeModo((string) $item['cobro_modo']);
                $fields['mode'] = 'Modo de cobro';
            }
        }
        $join = $scopedBySpecies ? ' INNER JOIN especiee e ON e.idespA = c.idespA' : '';
        $scope = $scopedBySpecies ? 'e.IdInstitucion' : 'c.IdInstitucion';
        $extra = $extraColumns ? ', ' . implode(', ', $extraColumns) : '';
        $sql = "SELECT c.$name AS label, c.$priceColumn AS price$extra FROM $table c$join WHERE c.$key = ? AND $scope = ?";
        $before = AccountingAudit::snapshot($this->db, $sql, [$id, $inst], true);
        if (!$before) {
            return;
        }

        $updates = [$priceColumn => $price] + $updates;
        $set = implode(', ', array_map(static fn ($column) => "$column = ?", array_keys($updates)));
        // The scoped lookup locked the record and its owning species, when applicable.
        $this->db->prepare("UPDATE $table SET $set WHERE $key = ?")->execute([...array_values($updates), $id]);
        $after = AccountingAudit::snapshot($this->db, $sql, [$id, $inst]);
        AccountingAudit::change($this->db, $inst, AccountingAudit::actor(), 'TARIFA_PRECIO', 'tarifario', $id,
            $label . ' · ' . $before['label'], $before['price'], $after['price'], null,
            AccountingAudit::differences($before, $after, $fields));
    }
}