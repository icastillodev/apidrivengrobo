<?php
namespace App\Models\Insumo;

use App\Utils\AccountingAudit;

use App\Models\FormDerivacion\FormDerivacionModel;

class InsumoModel {
    private $db;
    public function __construct($db) { $this->db = $db; }

    /**
     * Listado admin de pedidos Insumo por institución.
     *
     * @param array|null $opts limit, offset, filters (q, status, deriv, retiro, origin, idformA, filter_col, sort_key, sort_dir)
     * @return array<int, mixed>|array{rows: array, total: int}
     */
    public function getAllByInstitution($instId, ?array $opts = null) {
        $opts = $opts ?? [];
        $hasWorkflowCols = $this->hasColumn('formularioe', 'EstadoWorkflow')
            && $this->hasColumn('formularioe', 'DerivadoActivo')
            && $this->hasColumn('formularioe', 'IdInstitucionOrigen');
        $hasOwnerTable = $this->hasTable('formulario_owner_actual');

        $workflowSelect = $hasWorkflowCols
            ? "f.EstadoWorkflow, f.DerivadoActivo, f.IdInstitucionOrigen,"
            : "NULL as EstadoWorkflow, 0 as DerivadoActivo, NULL as IdInstitucionOrigen,";
        $originNameSelect = $hasWorkflowCols
            ? "io.NombreInst as InstitucionOrigenNombre,"
            : "NULL as InstitucionOrigenNombre,";
        $ownerSelect = $hasOwnerTable
            ? "foa.IdFormularioDerivacionActiva, COALESCE(foa.IdInstitucionActual, f.IdInstitucion) as IdInstitucionActual, ia.NombreInst as InstitucionActualNombre,"
            : "NULL as IdFormularioDerivacionActiva, f.IdInstitucion as IdInstitucionActual, NULL as InstitucionActualNombre,";
        $originJoin = $hasWorkflowCols
            ? "LEFT JOIN institucion io ON io.IdInstitucion = f.IdInstitucionOrigen"
            : "";
        $ownerJoin = $hasOwnerTable
            ? "LEFT JOIN formulario_owner_actual foa ON foa.idformA = f.idformA"
            : "";
        $currentInstJoin = $hasOwnerTable
            ? "LEFT JOIN institucion ia ON ia.IdInstitucion = COALESCE(foa.IdInstitucionActual, f.IdInstitucion)"
            : "";
        $hasDerivEstadoCols = $this->hasTable('formulario_derivacion') && $this->hasColumn('formulario_derivacion', 'estado_origen');
        $derivEstadoSelect = $hasDerivEstadoCols
            ? ", (SELECT fd2.estado_origen FROM formulario_derivacion fd2 WHERE fd2.idformA = f.idformA ORDER BY fd2.IdFormularioDerivacion DESC LIMIT 1) as estado_origen,
               (SELECT fd2.estado_destino FROM formulario_derivacion fd2 WHERE fd2.idformA = f.idformA ORDER BY fd2.IdFormularioDerivacion DESC LIMIT 1) as estado_destino"
            : "";
        $hasRedCfgCols = $this->hasTable('formulario_derivacion')
            && $this->hasColumn('formulario_derivacion', 'depto_destino')
            && $this->hasColumn('formulario_derivacion', 'tipoA_destino');
        $redCfgJoin = $hasRedCfgCols
            ? "LEFT JOIN formulario_derivacion fdcfg ON fdcfg.idformA = f.idformA AND fdcfg.Activo = 1 AND fdcfg.IdInstitucionDestino = ?"
            : "";
        $deptoExpr = $hasRedCfgCols ? "COALESCE(fdcfg.depto_destino, f.depto)" : "f.depto";
        $tipoExpr = $hasRedCfgCols ? "COALESCE(fdcfg.tipoA_destino, f.tipoA)" : "f.tipoA";

        $whereInst = "f.IdInstitucion = ?";
        $params = [(int)$instId];
        if ($hasOwnerTable) {
            $whereInst = "(COALESCE(foa.IdInstitucionActual, f.IdInstitucion) = ?)";
            $params = [(int)$instId];
            if ($hasWorkflowCols) {
                $whereInst .= " OR (f.IdInstitucionOrigen = ?)";
                $params[] = (int)$instId;
            }
            $whereInst = "(" . $whereInst . ")";
        } elseif ($hasWorkflowCols) {
            $whereInst = "(f.IdInstitucion = ? OR f.IdInstitucionOrigen = ?)";
            $params = [(int)$instId, (int)$instId];
        }
        $derivDestinoClause = '';
        $derivDestinoAndClause = '';
        $derivOrigenClause = '';
        $derivOrigenAndClause = '';
        if ($this->hasTable('formulario_derivacion')) {
            $derivDestinoClause = " OR EXISTS (SELECT 1 FROM formulario_derivacion fd WHERE fd.idformA = f.idformA AND fd.Activo = 1 AND fd.IdInstitucionDestino = ?)";
            $params[] = (int)$instId;
            $derivDestinoAndClause = " OR (t.IdTipoFormulario IS NULL AND EXISTS (SELECT 1 FROM formulario_derivacion fd2 WHERE fd2.idformA = f.idformA AND fd2.Activo = 1 AND fd2.IdInstitucionDestino = ?))";
            $params[] = (int)$instId;

            $hasIdformAOrigen = $this->hasColumn('formulario_derivacion', 'idformAOrigen');
            $fdFormMatch = $hasIdformAOrigen
                ? "(fd.idformA = f.idformA OR fd.idformAOrigen = f.idformA)"
                : "fd.idformA = f.idformA";
            $fd2FormMatch = $hasIdformAOrigen
                ? "(fd2.idformA = f.idformA OR fd2.idformAOrigen = f.idformA)"
                : "fd2.idformA = f.idformA";

            $derivOrigenClause = " OR EXISTS (SELECT 1 FROM formulario_derivacion fd WHERE {$fdFormMatch} AND fd.Activo = 1 AND fd.IdInstitucionOrigen = ?)";
            $params[] = (int)$instId;
            $derivOrigenAndClause = " OR (t.IdTipoFormulario IS NULL AND EXISTS (SELECT 1 FROM formulario_derivacion fd2 WHERE {$fd2FormMatch} AND fd2.Activo = 1 AND fd2.IdInstitucionOrigen = ?))";
            $params[] = (int)$instId;
        }
        $whereInst = "(" . $whereInst . $derivDestinoClause . $derivOrigenClause . ")";

        $legacyCopyExclusion = '';
        if ($this->hasTable('formulario_derivacion') && $this->hasColumn('formulario_derivacion', 'idformAOrigen')) {
            $legacyCopyExclusion = " AND NOT EXISTS (
                SELECT 1
                FROM formulario_derivacion fd_legacy
                WHERE fd_legacy.idformA = f.idformA
                  AND fd_legacy.idformAOrigen IS NOT NULL
                  AND fd_legacy.idformAOrigen <> fd_legacy.idformA
            )";
        }

        $filterAppend = '';
        $filterParams = [];
        if (!empty($opts['filters']) && \is_array($opts['filters'])) {
            $this->applyInsumoAdminListFilters($opts['filters'], (bool)$hasWorkflowCols, $filterAppend, $filterParams);
        }
        $orderBySql = $this->resolveInsumoListOrderBy($opts['filters'] ?? []);

        $sql = "SELECT 
                    f.idformA, f.estado, f.fechainicioA as Inicio, f.fecRetiroA as Retiro,
                    f.aclaracionadm, f.aclaraA as AclaracionUsuario, f.quienvisto, {$deptoExpr} as idDepto,
                    {$workflowSelect}
                    {$originNameSelect}
                    {$ownerSelect}
                    f.IdUsrA as IdInvestigador,
                    p.EmailA as EmailInvestigador, p.CelularA as CelularInvestigador,
                    CONCAT(p.NombreA, ' ', p.ApellidoA) as Investigador,
                    COALESCE(d.NombreDeptoA, pdpto.NombreDeptoA, 'Sin departamento') as Departamento,
                    COALESCE(d_prot.NombreDeptoA, pdpto.NombreDeptoA, 'Sin departamento') as DeptoProtocoloOrigen,
                    o.NombreOrganismoSimple as Organizacion,
                    COALESCE(t.nombreTipo, '—') as TipoNombre,
                    {$tipoExpr} as tipoAId,
                    COALESCE(t.color, '') as colorTipo,
                    pif.idPrecioinsumosformulario,
                    prot.idprotA AS IdProtocolo,
                    prot.nprotA AS NProtocolo,
                    prot.tituloA AS TituloProtocolo,
                    (CASE WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2 ELSE 1 END) as DeptoExternoFlag,
                    (SELECT GROUP_CONCAT(CONCAT(i.NombreInsumo, ' <b>(', fi.cantidad, ' ', i.TipoInsumo, ')</b>') SEPARATOR ', ')
                    FROM forminsumo fi
                    INNER JOIN insumo i ON fi.idInsumo = i.idInsumo
                    WHERE fi.idPrecioinsumosformulario = pif.idPrecioinsumosformulario) as ResumenInsumos
                    {$derivEstadoSelect}
                FROM formularioe f
                {$redCfgJoin}
                INNER JOIN personae p ON f.IdUsrA = p.IdUsrA
                LEFT JOIN tipoformularios t ON {$tipoExpr} = t.IdTipoFormulario
                LEFT JOIN departamentoe d ON {$deptoExpr} = d.iddeptoA
                LEFT JOIN protformr pf ON f.idformA = pf.idformA
                LEFT JOIN protocoloexpe prot ON pf.idprotA = prot.idprotA
                LEFT JOIN protdeptor pd ON prot.idprotA = pd.idprotA
                LEFT JOIN departamentoe d_prot ON prot.departamento = d_prot.iddeptoA
                LEFT JOIN departamentoe pdpto ON pd.iddeptoA = pdpto.iddeptoA
                LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                LEFT JOIN precioinsumosformulario pif ON f.idformA = pif.idformA
                {$ownerJoin}
                {$currentInstJoin}
                {$originJoin}
                WHERE {$whereInst} {$legacyCopyExclusion} AND (t.categoriaformulario = 'insumos' {$derivDestinoAndClause} {$derivOrigenAndClause})
                {$filterAppend}
                ORDER BY {$orderBySql}";
        $limit = isset($opts['limit']) ? (int)$opts['limit'] : 0;
        $offset = isset($opts['offset']) ? max(0, (int)$opts['offset']) : 0;
        $execParams = $hasRedCfgCols ? array_merge([(int)$instId], $params) : $params;
        $execParams = array_merge($execParams, $filterParams);

        $total = null;
        if ($limit > 0) {
            $countSql = "SELECT COUNT(DISTINCT f.idformA) AS __cnt
                FROM formularioe f
                {$redCfgJoin}
                LEFT JOIN tipoformularios t ON {$tipoExpr} = t.IdTipoFormulario
                {$ownerJoin}
                {$originJoin}
                " . ($filterAppend ? "
                INNER JOIN personae p ON f.IdUsrA = p.IdUsrA
                LEFT JOIN departamentoe d ON {$deptoExpr} = d.iddeptoA
                LEFT JOIN protformr pf ON f.idformA = pf.idformA
                LEFT JOIN protocoloexpe prot ON pf.idprotA = prot.idprotA
                LEFT JOIN protdeptor pd ON prot.idprotA = pd.idprotA
                LEFT JOIN departamentoe d_prot ON prot.departamento = d_prot.iddeptoA
                LEFT JOIN departamentoe pdpto ON pd.iddeptoA = pdpto.iddeptoA
                LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                LEFT JOIN precioinsumosformulario pif ON f.idformA = pif.idformA
                " : "") . "
                WHERE {$whereInst} {$legacyCopyExclusion} AND (t.categoriaformulario = 'insumos' {$derivDestinoAndClause} {$derivOrigenAndClause})
                {$filterAppend}";
            $stmtCnt = $this->db->prepare($countSql);
            $stmtCnt->execute($execParams);
            $total = (int)($stmtCnt->fetch(\PDO::FETCH_ASSOC)['__cnt'] ?? 0);
            $sql .= ' LIMIT ' . min(10000, $limit) . ' OFFSET ' . $offset;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($execParams);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if ($limit > 0 && $total !== null) {
            return ['rows' => $rows, 'total' => $total];
        }

        return $rows;
    }

    private function applyInsumoAdminListFilters(array $filters, bool $hasWorkflowCols, string &$append, array &$params): void {
        $idExact = isset($filters['idformA']) ? (int)$filters['idformA'] : 0;
        if ($idExact > 0) {
            $append .= ' AND f.idformA = ?';
            $params[] = $idExact;
            return;
        }

        if ($hasWorkflowCols) {
            $deriv = $filters['deriv'] ?? 'all';
            if ($deriv === 'derived') {
                $append .= ' AND COALESCE(f.DerivadoActivo, 0) = 1';
            } elseif ($deriv === 'local') {
                $append .= ' AND COALESCE(f.DerivadoActivo, 0) <> 1';
            }
        }

        $status = trim((string)($filters['status'] ?? 'all'));
        if ($status !== '' && strcasecmp($status, 'all') !== 0) {
            if (strcasecmp($status, 'sin estado') === 0) {
                $append .= " AND (f.estado IS NULL OR TRIM(f.estado) = '' OR LOWER(TRIM(f.estado)) = 'sin estado')";
            } else {
                $append .= ' AND LOWER(TRIM(COALESCE(f.estado, \'\'))) = LOWER(?)';
                $params[] = $status;
            }
        }

        $retiro = trim((string)($filters['retiro'] ?? ''));
        if ($retiro !== '') {
            $append .= ' AND DATE(f.fecRetiroA) = ?';
            $params[] = $retiro;
        }

        $origin = trim((string)($filters['origin'] ?? ''));
        if ($origin !== '' && strpos($origin, 'origin::') === 0 && $hasWorkflowCols) {
            $name = trim(substr($origin, strlen('origin::')));
            if ($name !== '') {
                $append .= ' AND TRIM(COALESCE(io.NombreInst, \'\')) = ?';
                $params[] = $name;
            }
        }

        $q = trim((string)($filters['q'] ?? ''));
        $col = trim((string)($filters['filter_col'] ?? 'all'));
        if ($q === '') {
            return;
        }
        $like = '%' . $q . '%';
        if ($col === 'all' || strpos((string)$col, 'origin::') === 0) {
            $append .= " AND (
                CAST(f.idformA AS CHAR) LIKE ? OR
                CONCAT(COALESCE(p.NombreA,''), ' ', COALESCE(p.ApellidoA,'')) LIKE ? OR
                COALESCE(d.NombreDeptoA, pdpto.NombreDeptoA, 'Sin departamento') LIKE ? OR
                COALESCE(prot.nprotA,'') LIKE ? OR
                EXISTS (
                    SELECT 1 FROM forminsumo fi
                    INNER JOIN insumo i ON fi.idInsumo = i.idInsumo
                    WHERE fi.idPrecioinsumosformulario = pif.idPrecioinsumosformulario
                      AND CONCAT(COALESCE(i.NombreInsumo,''), ' ', COALESCE(CAST(fi.cantidad AS CHAR),''), ' ', COALESCE(i.TipoInsumo,'')) LIKE ?
                )
            )";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            return;
        }

        $map = [
            'idformA' => 'CAST(f.idformA AS CHAR)',
            'IdInvestigador' => 'CAST(f.IdUsrA AS CHAR)',
            'Investigador' => 'CONCAT(COALESCE(p.NombreA,\'\'), \' \', COALESCE(p.ApellidoA,\'\'))',
            'Departamento' => 'COALESCE(d.NombreDeptoA, pdpto.NombreDeptoA, \'Sin departamento\')',
        ];
        $expr = $map[$col] ?? null;
        if ($expr === null) {
            $append .= " AND CONCAT(COALESCE(p.NombreA,''),' ',COALESCE(p.ApellidoA,'')) LIKE ?";
            $params[] = $like;
            return;
        }
        $append .= " AND ({$expr}) LIKE ?";
        $params[] = $like;
    }

    private function resolveInsumoListOrderBy(array $filters): string {
        $key = $filters['sort_key'] ?? 'idformA';
        $dir = strtoupper((string)($filters['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $deptoExt = '(CASE WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2 ELSE 1 END)';
        $map = [
            'idformA' => 'f.idformA',
            'Investigador' => 'p.ApellidoA',
            'NProtocolo' => 'prot.nprotA',
            'Departamento' => 'COALESCE(d.NombreDeptoA, pdpto.NombreDeptoA)',
            'DeptoExternoFlag' => $deptoExt,
            'TipoNombre' => 't.nombreTipo',
            'ResumenInsumos' => 'f.idformA',
            'Inicio' => 'f.fechainicioA',
            'Retiro' => 'f.fecRetiroA',
            'Aclaracion' => 'f.aclaracionadm',
            'estado' => 'f.estado',
        ];
        $col = $map[$key] ?? 'f.idformA';
        return "{$col} {$dir}, f.idformA DESC";
    }

    /** Nombres de institución de origen distintos (dropdown de filtro admin) sin cargar el listado completo. */
    public function getOrigenLabelsForInsumoForms($instId) {
        $instId = (int)$instId;
        $sql = "SELECT DISTINCT TRIM(io.NombreInst) AS n
                FROM formularioe f
                INNER JOIN tipoformularios tf ON f.tipoA = tf.IdTipoFormulario AND tf.IdInstitucion = f.IdInstitucion
                LEFT JOIN institucion io ON io.IdInstitucion = f.IdInstitucionOrigen
                WHERE f.IdInstitucion = ?
                  AND tf.categoriaformulario = 'insumos'
                  AND io.NombreInst IS NOT NULL AND TRIM(io.NombreInst) <> ''
                ORDER BY n ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        $out = [];
        while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            if (!empty($r['n'])) {
                $out[] = $r['n'];
            }
        }
        return $out;
    }

    private function hasTable(string $tableName): bool {
        try {
            $stmt = $this->db->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$tableName]);
            return (bool)$stmt->fetch(\PDO::FETCH_NUM);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function hasColumn(string $tableName, string $columnName): bool {
        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `{$tableName}` LIKE ?");
            $stmt->execute([$columnName]);
            return (bool)$stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function isDestinationWithActiveDerivation(int $idformA, int $instId): bool {
        if ($idformA <= 0 || $instId <= 0 || !$this->hasTable('formulario_derivacion')) {
            return false;
        }
        $sql = "SELECT 1
                FROM formulario_derivacion
                WHERE idformA = ?
                  AND Activo = 1
                  AND IdInstitucionDestino = ?
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idformA, $instId]);
        return (bool)$stmt->fetchColumn();
    }

    private function hasActiveFormDerivation(int $idformA): bool {
        if ($idformA <= 0 || !$this->hasTable('formulario_derivacion')) {
            return false;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM formulario_derivacion WHERE idformA = ? AND Activo = 1 LIMIT 1");
        $stmt->execute([$idformA]);
        return (bool)$stmt->fetchColumn();
    }

        public function getInsumosDetails($idPrecioInsumo) {
            $sql = "SELECT fi.idInsumo, fi.cantidad, i.NombreInsumo, i.TipoInsumo
                    FROM forminsumo fi
                    INNER JOIN insumo i ON fi.idInsumo = i.idInsumo
                    WHERE fi.idPrecioinsumosformulario = ?";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$idPrecioInsumo]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }

public function updateStatus($data) {
        $id = (int)($data['idformA'] ?? 0);
        if (!$id) return false;
        $instId = (int)($data['instId'] ?? 0);
        if ($instId > 0) {
            FormDerivacionModel::assertInstitutionCanMutate($this->db, $id, $instId);
        }

        $formDerivModel = new \App\Models\FormDerivacion\FormDerivacionModel($this->db);
        $deriv = $instId > 0 ? $formDerivModel->getDerivationByFormAndInst($id, $instId) : null;
        $isDerived = $deriv !== null;

        if ($isDerived && !empty($deriv['is_destination'])) {
            $cfg = $formDerivModel->checkDestinoConfigCompleta($id, $instId, 'Insumos');
            if (!$cfg['completa']) {
                throw new \Exception('Actualizar formulario para la aplicación: faltan ' . implode(', ', $cfg['faltantes']) . '. Complete los datos antes de cambiar el estado.');
            }
        }

        $this->db->beginTransaction();
        try {
            $sql = "UPDATE formularioe SET estado = ?, aclaracionadm = ?, quienvisto = ? WHERE idformA = ?";
            $this->db->prepare($sql)->execute([
                $data['estado'], $data['aclaracionadm'], $data['userName'], $id
            ]);

            // For derived forms: update estado_origen or estado_destino in formulario_derivacion
            if ($isDerived && $this->hasTable('formulario_derivacion') && $this->hasColumn('formulario_derivacion', 'estado_origen')) {
                $idDeriv = (int)($deriv['IdFormularioDerivacion'] ?? 0);
                if ($idDeriv > 0) {
                    if (!empty($deriv['is_origin'])) {
                        $this->db->prepare("UPDATE formulario_derivacion SET estado_origen = ? WHERE IdFormularioDerivacion = ?")->execute([$data['estado'], $idDeriv]);
                    }
                    if (!empty($deriv['is_destination'])) {
                        $this->db->prepare("UPDATE formulario_derivacion SET estado_destino = ? WHERE IdFormularioDerivacion = ?")->execute([$data['estado'], $idDeriv]);
                    }
                }
            }

            \App\Utils\Auditoria::log($this->db, 'UPDATE_STATUS', 'formularioe', "Cambió estado de Pedido de Insumos #{$id} a: {$data['estado']}");
            $this->db->commit();
            return true;
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
        public function getInsumosCatalog($instId) {
            $sql = "SELECT idInsumo, NombreInsumo, TipoInsumo 
                    FROM insumo 
                    WHERE IdInstitucion = ? 
                    ORDER BY NombreInsumo ASC";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$instId]);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }
        /**
 * Obtiene la lista de departamentos para los selectores del modal
 */
public function getDepartments($instId) {
    $sql = "SELECT iddeptoA, NombreDeptoA FROM departamentoe WHERE IdInstitucion = ? ORDER BY NombreDeptoA ASC";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$instId]);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}

public function getAvailableTypes($instId) {
    $sql = "SELECT IdTipoFormulario, nombreTipo, color
            FROM tipoformularios
            WHERE IdInstitucion = ?
              AND categoriaformulario = 'insumos'
            ORDER BY nombreTipo ASC";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([(int)$instId]);
    return $stmt->fetchAll(\PDO::FETCH_ASSOC);
}
public function updateFullInsumo($data) {
        if (!empty($data['instId']) && !empty($data['idformA'])) {
            FormDerivacionModel::assertInstitutionCanMutate($this->db, (int)$data['idformA'], (int)$data['instId']);
        }
        $this->db->beginTransaction(); 
        try {
            $idForm = (int)$data['idformA'];
            $instIdRequest = (int)($data['instId'] ?? 0);
            $oldProtStmt = $this->db->prepare("SELECT idprotA FROM protformr WHERE idformA = ? LIMIT 1");
            $oldProtStmt->execute([$idForm]);
            $oldProt = $oldProtStmt->fetchColumn();
            $oldFormStmt = $this->db->prepare("SELECT fechainicioA, fecRetiroA FROM formularioe WHERE idformA = ? LIMIT 1");
            $oldFormStmt->execute([$idForm]);
            $oldForm = $oldFormStmt->fetch(\PDO::FETCH_ASSOC) ?: [];
            $isDerivedDestination = ($instIdRequest > 0 && $this->isDestinationWithActiveDerivation($idForm, $instIdRequest));
            $auditInst = $instIdRequest ?: (int) AccountingAudit::value($this->db, 'SELECT IdInstitucion FROM formularioe WHERE idformA = ?', [$idForm]);
            $auditEnabled = $auditInst > 0 && (!$isDerivedDestination || $this->hasTable('facturacion_formulario_derivado'));
            $auditBefore = $auditEnabled ? AccountingAudit::form($this->db, $auditInst, (int) $idForm, 'insumos', $isDerivedDestination, true) : null;
            $oldItemRows = [];
            if ($isDerivedDestination) {
                $oldItemsStmt = $this->db->prepare("SELECT IdForminsumo, cantidad FROM forminsumo WHERE idPrecioinsumosformulario = ? ORDER BY IdForminsumo ASC");
                $oldItemsStmt->execute([$data['idPrecioinsumosformulario']]);
                $oldItemRows = $oldItemsStmt->fetchAll(\PDO::FETCH_ASSOC);
            }

            if ($isDerivedDestination
                && $this->hasTable('formulario_derivacion')
                && $this->hasColumn('formulario_derivacion', 'depto_destino')
                && $this->hasColumn('formulario_derivacion', 'tipoA_destino')) {
                $stmtDerivCfg = $this->db->prepare("SELECT IdFormularioDerivacion FROM formulario_derivacion WHERE idformA = ? AND Activo = 1 AND IdInstitucionDestino = ? LIMIT 1");
                $stmtDerivCfg->execute([$idForm, $instIdRequest]);
                $idDerivCfg = (int)($stmtDerivCfg->fetchColumn() ?: 0);
                if ($idDerivCfg <= 0) {
                    throw new \Exception("No se encontró derivación activa para guardar configuración de red.");
                }
                $tipoDestino = !empty($data['tipoA']) ? (int)$data['tipoA'] : null;
                if (!$tipoDestino) {
                    throw new \Exception("Debe seleccionar tipo de pedido para la institución destino.");
                }
                $stTipo = $this->db->prepare("SELECT 1 FROM tipoformularios WHERE IdTipoFormulario = ? AND IdInstitucion = ? AND categoriaformulario = 'insumos' LIMIT 1");
                $stTipo->execute([$tipoDestino, $instIdRequest]);
                if (!$stTipo->fetchColumn()) {
                    throw new \Exception("El tipo seleccionado no pertenece a la institución destino.");
                }
                $deptoDestino = !empty($data['depto']) ? (int)$data['depto'] : null;
                if ($deptoDestino !== null && $this->hasColumn('departamentoe', 'IdInstitucion')) {
                    $stDepto = $this->db->prepare("SELECT 1 FROM departamentoe WHERE iddeptoA = ? AND IdInstitucion = ? LIMIT 1");
                    $stDepto->execute([$deptoDestino, $instIdRequest]);
                    if (!$stDepto->fetchColumn()) {
                        throw new \Exception("El departamento seleccionado no pertenece a la institución destino.");
                    }
                }
                $this->db->prepare("UPDATE formulario_derivacion
                                    SET tipoA_destino = ?, depto_destino = ?, FechaConfigDestino = NOW(), IdUsrConfigDestino = ?
                                    WHERE IdFormularioDerivacion = ?")
                    ->execute([
                        $tipoDestino,
                        $deptoDestino,
                        !empty($data['userId']) ? (int)$data['userId'] : null,
                        $idDerivCfg
                    ]);
            } else {
                $sqlF = "UPDATE formularioe SET depto = ?, fechainicioA = ?, fecRetiroA = ? WHERE idformA = ?";
                $this->db->prepare($sqlF)->execute([
                    $data['depto'],
                    $isDerivedDestination ? ($oldForm['fechainicioA'] ?? $data['fechainicioA']) : $data['fechainicioA'],
                    $isDerivedDestination ? ($oldForm['fecRetiroA'] ?? $data['fecRetiroA']) : $data['fecRetiroA'],
                    $data['idformA']
                ]);
            }

            $idPrecio = $data['idPrecioinsumosformulario'];
            $items = $data['items'] ?? [];
            $nuevoTotal = 0;
            if ($isDerivedDestination && !empty($oldItemRows) && count($items) !== count($oldItemRows)) {
                throw new \Exception("En un formulario derivado no se puede cambiar la cantidad de líneas de insumos.");
            }

            $this->db->prepare("DELETE FROM forminsumo WHERE idPrecioinsumosformulario = ?")->execute([$idPrecio]);

            foreach ($items as $idx => $item) {
                $cantidadItem = $item['cantidad'];
                if ($isDerivedDestination && isset($oldItemRows[$idx]['cantidad'])) {
                    // En derivado destino, las cantidades quedan fijas.
                    $cantidadItem = (float)$oldItemRows[$idx]['cantidad'];
                }
                $stmtP = $this->db->prepare("SELECT PrecioInsumo FROM insumo WHERE idInsumo = ?");
                $stmtP->execute([$item['idInsumo']]);
                $precioCatalogo = $stmtP->fetchColumn() ?: 0;

                $subtotal = $precioCatalogo * $cantidadItem;
                $nuevoTotal += $subtotal;

                $sqlI = "INSERT INTO forminsumo (idPrecioinsumosformulario, idInsumo, cantidad, PrecioMomentoInsumo) VALUES (?, ?, ?, ?)";
                $this->db->prepare($sqlI)->execute([$idPrecio, $item['idInsumo'], $cantidadItem, $precioCatalogo]);
            }

            if ($isDerivedDestination) {
                // Formulario derivado en destino: NO sobrescribir precioinsumosformulario (original del cliente).
                // Solo actualizar facturacion_formulario_derivado (factura proveedor→cliente).
                $stmtDeriv = $this->db->prepare("SELECT IdFormularioDerivacion FROM formulario_derivacion WHERE idformA = ? AND Activo = 1 AND IdInstitucionDestino = ? LIMIT 1");
                $stmtDeriv->execute([$idForm, $instIdRequest]);
                $idDeriv = $stmtDeriv->fetchColumn();
                if ($idDeriv && $this->hasTable('facturacion_formulario_derivado')) {
                    $this->db->prepare("UPDATE facturacion_formulario_derivado SET monto_total = ? WHERE IdFormularioDerivacion = ? AND IdInstitucionCobradora = ?")
                        ->execute([$nuevoTotal, $idDeriv, $instIdRequest]);
                }
            } else {
                $this->db->prepare("UPDATE precioinsumosformulario SET preciototal = ? WHERE idPrecioinsumosformulario = ?")
                    ->execute([$nuevoTotal, $idPrecio]);
            }

            // Asociar / actualizar protocolo si se envió idProt (solo para insumos por protocolo)
            if (!empty($data['idProt'])) {
                $idProt = (int)$data['idProt'];
                if ($this->hasActiveFormDerivation($idForm)) {
                    $oldProtNorm = ($oldProt === null || $oldProt === '') ? null : (int)$oldProt;
                    if ($oldProtNorm !== null && $idProt !== $oldProtNorm) {
                        throw new \Exception("En un formulario derivado no se puede cambiar el protocolo.");
                    }
                    $idProt = $oldProtNorm ?? $idProt;
                }

                // Eliminamos vínculos previos y dejamos uno único
                $this->db->prepare("DELETE FROM protformr WHERE idformA = ?")->execute([$idForm]);
                $this->db->prepare("INSERT INTO protformr (idprotA, idformA) VALUES (?, ?)")->execute([$idProt, $idForm]);
            }

            \App\Utils\Auditoria::log($this->db, 'UPDATE_FULL', 'formularioe', "Modificación Administrativa de Pedido Insumos #{$data['idformA']}");
            
            if ($auditEnabled) {
                AccountingAudit::formChange($this->db, $auditInst, (int) $idForm, 'insumos', $isDerivedDestination, $auditBefore);
            }
            $this->db->commit();
            return true;
        } catch (\Exception $e) {
            $this->db->rollBack(); 
            throw $e;
        }
    }
/**
 * Guarda la notificación en la entidad correcta
 */
public function saveNotification($data) {
    $sql = "INSERT INTO notificacioncorreo 
            (TipoNotificacion, NotaNotificacion, fecha, ID, IdInstitucion, estado) 
            VALUES (?, ?, NOW(), ?, ?, ?)";
    $stmt = $this->db->prepare($sql);
    return $stmt->execute([
        'insumos',                // TipoNotificacion
        $data['mensaje'],         // NotaNotificacion
        $data['idformA'],         // ID (id del formulario)
        $data['instId'],          // IdInstitucion
        $data['estado']           // estado actual del pedido
    ]);
}
public function getLastNotification($idformA) {
    $sql = "SELECT NotaNotificacion, estado, DATE_FORMAT(fecha, '%d/%m/%Y %H:%i') as fecha 
            FROM notificacioncorreo 
            WHERE ID = ? AND TipoNotificacion = 'insumos' 
            ORDER BY IdNotificacionesCorreo DESC LIMIT 1";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$idformA]);
    return $stmt->fetch(\PDO::FETCH_ASSOC);
}
/**
 * Obtiene un resumen de texto de los insumos para el cuerpo del correo
 */
public function getInsumosResumenText($idformA) {
    $sql = "SELECT i.NombreInsumo, fi.cantidad, i.TipoInsumo
            FROM forminsumo fi
            INNER JOIN precioinsumosformulario pif ON fi.idPrecioinsumosformulario = pif.idPrecioinsumosformulario
            INNER JOIN insumo i ON fi.idInsumo = i.idInsumo
            WHERE pif.idformA = ?";
    $stmt = $this->db->prepare($sql);
    $stmt->execute([$idformA]);
    $items = $stmt->fetchAll(\PDO::FETCH_ASSOC);

    $resumen = "";
    foreach ($items as $item) {
        $resumen .= "• " . $item['NombreInsumo'] . " (" . $item['cantidad'] . " " . $item['TipoInsumo'] . ")<br>";
    }
    return $resumen ?: "No se registraron productos en este pedido.";
}

    /** Idioma preferido del destinatario por email (para correos en su idioma) */
    public function getIdiomaByEmail($email) {
        $stmt = $this->db->prepare("SELECT COALESCE(NULLIF(TRIM(idioma_preferido), ''), 'es') as lang FROM personae WHERE EmailA = ? LIMIT 1");
        $stmt->execute([$email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $row['lang'] : null;
    }
}