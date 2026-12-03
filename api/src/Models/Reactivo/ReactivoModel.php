<?php
namespace App\Models\Reactivo;

use App\Utils\AccountingAudit;
use PDO;
use App\Utils\Auditoria; 
use App\Models\FormDerivacion\FormDerivacionModel;

class ReactivoModel {
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

// ============================================================
    // LÓGICA DE ADMINISTRADOR (BANDEJA DE ENTRADA)
    // ============================================================
    /**
     * Predicado SQL: pedido de reactivos por categoría de tipoformularios o por fila con insumo experimental (reactivo).
     * Evita bandeja vacía si el tipo cambió, el JOIN falla o la categoría tiene variante (ej. tilde).
     *
     * @param string $tAlias alias de tipoformularios en el query (p. ej. "t")
     */
    public static function sqlPredicadoFormularioReactivo(string $tAlias = 't'): string {
        $cn = "LOWER(TRIM({$tAlias}.categoriaformulario))";
        // Cubre variantes con/sin tilde, mayúsculas y textos extendidos en BD.
        $cat = "({$cn} IN ('otros reactivos biologicos', 'otros reactivos biológicos') OR {$cn} LIKE 'otros reactivos bio%')";
        $porInsumo = '(f.reactivo IS NOT NULL AND CAST(f.reactivo AS UNSIGNED) > 0 AND EXISTS ('
            . 'SELECT 1 FROM insumoexperimental ie WHERE ie.IdInsumoexp = f.reactivo AND ie.IdInstitucion = f.IdInstitucion'
            . '))';

        return "({$cat} OR {$porInsumo})";
    }

    /**
     * Listado admin de pedidos Reactivo por institución.
     *
     * @param array|null $opts limit, offset, filters (q, status, deriv, retiro, origin, idformA, filter_col, sort_key, sort_dir)
     * @return array<int, mixed>|array{rows: array, total: int}
     */
    public function getAllByInstitution($instId, $categoryName = null, ?array $opts = null) {
        $opts = $opts ?? [];
        // Segundo parámetro ignorado (compatibilidad); la bandeja usa sqlPredicadoFormularioReactivo().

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
        $ownerJoin = $hasOwnerTable
            ? "LEFT JOIN formulario_owner_actual foa ON foa.idformA = f.idformA"
            : "";
        $currentInstJoin = $hasOwnerTable
            ? "LEFT JOIN institucion ia ON ia.IdInstitucion = COALESCE(foa.IdInstitucionActual, f.IdInstitucion)"
            : "";
        $originJoin = $hasWorkflowCols
            ? "LEFT JOIN institucion io ON io.IdInstitucion = f.IdInstitucionOrigen"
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
        $deptoExpr = $hasRedCfgCols ? "COALESCE(fdcfg.depto_destino, f.depto, pd.iddeptoA)" : "COALESCE(f.depto, pd.iddeptoA)";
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
        // RED: origen y destino deben ver la misma fila (formulario_derivacion), igual que AnimalModel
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
            $this->applyReactivoAdminListFilters($opts['filters'], (bool)$hasWorkflowCols, $filterAppend, $filterParams);
        }
        $orderBySql = $this->resolveReactivoListOrderBy($opts['filters'] ?? []);

        $sql = "SELECT 
                    f.idformA, 
                    f.IdUsrA as IdInvestigador,
                    pf.idprotA, 
                    f.estado, 
                    {$workflowSelect}
                    {$originNameSelect}
                    {$ownerSelect}
                    f.fechainicioA as Inicio, 
                    f.fecRetiroA as Retiro, 
                    f.aclaracionadm as Aclaracion, 
                    CONCAT(p.NombreA, ' ', p.ApellidoA) as Investigador,
                    p.EmailA as EmailInvestigador, 
                    p.CelularA as CelularInvestigador,
                    px.nprotA as NProtocolo, 
                    px.tituloA as TituloProtocolo,  /* 🚀 FIX: Para mostrar el título completo */
                    px.protocoloexpe as EsOtrosCeuas,
                    (CASE WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2 ELSE 1 END) as DeptoExternoFlag,
                    COALESCE(d.NombreDeptoA, 'Sin departamento') as Departamento,
                    COALESCE(d_prot.NombreDeptoA, pd_d.NombreDeptoA, 'Sin departamento') as DeptoProtocoloOrigen,
                    {$deptoExpr} as idDepto,
                    COALESCE(o.NombreOrganismoSimple, '') as Organizacion,
                    COALESCE(t.nombreTipo, '—') as TipoNombre,
                    {$tipoExpr} as tipoAId,
                    COALESCE(t.color, '') as colorTipo,
                    ins.NombreInsumo as Reactivo, 
                    ins.TipoInsumo as Medida,       /* 🚀 FIX: ml, gr, un... */
                    ins.CantidadInsumo as Presentacion, /* 🚀 FIX: 50, 100, 200... */
                    sex.organo as CantidadReactivo, 
                    sex.totalA as AnimalesUsados,
                    f.quienvisto as QuienVio,       /* 🚀 FIX: El nombre del admin */
                    f.reactivo as idinsumoA         /* 🚀 FIX: El ID real para seleccionar en el modal */
                    {$derivEstadoSelect}
                FROM formularioe f
                {$redCfgJoin}
                INNER JOIN personae p ON f.IdUsrA = p.IdUsrA
                LEFT JOIN tipoformularios t ON {$tipoExpr} = t.IdTipoFormulario
                LEFT JOIN protformr pf ON f.idformA = pf.idformA
                {$ownerJoin}
                {$currentInstJoin}
                {$originJoin}
                LEFT JOIN protocoloexpe px ON pf.idprotA = px.idprotA
                LEFT JOIN protdeptor pd ON px.idprotA = pd.idprotA
                LEFT JOIN departamentoe d_prot ON px.departamento = d_prot.iddeptoA
                LEFT JOIN departamentoe pd_d ON pd.iddeptoA = pd_d.iddeptoA
                LEFT JOIN departamentoe d ON {$deptoExpr} = d.iddeptoA
                LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                LEFT JOIN insumoexperimental ins ON f.reactivo = ins.IdInsumoexp
                LEFT JOIN sexoe sex ON f.idformA = sex.idformA
                WHERE {$whereInst} 
                {$legacyCopyExclusion}
                AND (" . self::sqlPredicadoFormularioReactivo('t') . " {$derivDestinoAndClause} {$derivOrigenAndClause})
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
                LEFT JOIN protformr pf ON f.idformA = pf.idformA
                LEFT JOIN protocoloexpe px ON pf.idprotA = px.idprotA
                LEFT JOIN protdeptor pd ON px.idprotA = pd.idprotA
                LEFT JOIN departamentoe d_prot ON px.departamento = d_prot.iddeptoA
                LEFT JOIN departamentoe pd_d ON pd.iddeptoA = pd_d.iddeptoA
                LEFT JOIN departamentoe d ON {$deptoExpr} = d.iddeptoA
                LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                LEFT JOIN insumoexperimental ins ON f.reactivo = ins.IdInsumoexp
                LEFT JOIN sexoe sex ON f.idformA = sex.idformA
                " : "") . "
                WHERE {$whereInst} 
                {$legacyCopyExclusion}
                AND (" . self::sqlPredicadoFormularioReactivo('t') . " {$derivDestinoAndClause} {$derivOrigenAndClause})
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

    private function applyReactivoAdminListFilters(array $filters, bool $hasWorkflowCols, string &$append, array &$params): void {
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
                COALESCE(px.nprotA,'') LIKE ? OR
                COALESCE(px.tituloA,'') LIKE ? OR
                COALESCE(t.nombreTipo,'') LIKE ? OR
                COALESCE(ins.NombreInsumo,'') LIKE ? OR
                COALESCE(f.aclaracionadm,'') LIKE ? OR
                COALESCE(f.quienvisto,'') LIKE ? OR
                COALESCE(CAST(sex.totalA AS CHAR),'') LIKE ?
            )";
            for ($i = 0; $i < 9; $i++) {
                $params[] = $like;
            }
            return;
        }

        $map = [
            'idformA' => 'CAST(f.idformA AS CHAR)',
            'TipoNombre' => 'COALESCE(t.nombreTipo,\'\')',
            'Investigador' => 'CONCAT(COALESCE(p.NombreA,\'\'), \' \', COALESCE(p.ApellidoA,\'\'))',
            'NProtocolo' => 'COALESCE(px.nprotA,\'\')',
            'DeptoExternoFlag' => '(CASE WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2 ELSE 1 END)',
            'Especie' => '\'\'',
            'AnimalesUsados' => 'COALESCE(CAST(sex.totalA AS CHAR),\'\')',
            'Reactivo' => 'COALESCE(ins.NombreInsumo,\'\')',
            'CantidadReactivo' => 'COALESCE(CAST(sex.organo AS CHAR),\'\')',
            'Inicio' => 'COALESCE(f.fechainicioA,\'\')',
            'Retiro' => 'COALESCE(f.fecRetiroA,\'\')',
            'Aclaracion' => 'COALESCE(f.aclaracionadm,\'\')',
            'estado' => 'COALESCE(f.estado,\'\')',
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

    private function resolveReactivoListOrderBy(array $filters): string {
        $key = $filters['sort_key'] ?? 'idformA';
        $dir = strtoupper((string)($filters['sort_dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $deptoExt = '(CASE WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2 ELSE 1 END)';
        $map = [
            'idformA' => 'f.idformA',
            'TipoNombre' => 't.nombreTipo',
            'Investigador' => 'p.ApellidoA',
            'NProtocolo' => 'px.nprotA',
            'DeptoExternoFlag' => $deptoExt,
            'Especie' => 'f.idformA',
            'AnimalesUsados' => 'sex.totalA',
            'Reactivo' => 'ins.NombreInsumo',
            'CantidadReactivo' => 'sex.organo',
            'Inicio' => 'f.fechainicioA',
            'Retiro' => 'f.fecRetiroA',
            'Aclaracion' => 'f.aclaracionadm',
            'estado' => 'f.estado',
        ];
        $col = $map[$key] ?? 'f.idformA';
        return "{$col} {$dir}, f.idformA DESC";
    }

    /** Nombres de institución de origen distintos (dropdown de filtro admin) sin cargar el listado completo. */
    public function getOrigenLabelsForReactivoForms($instId) {
        $instId = (int)$instId;
        $pred = self::sqlPredicadoFormularioReactivo('tf');
        $sql = "SELECT DISTINCT TRIM(io.NombreInst) AS n
                FROM formularioe f
                INNER JOIN tipoformularios tf ON f.tipoA = tf.IdTipoFormulario AND tf.IdInstitucion = f.IdInstitucion
                LEFT JOIN institucion io ON io.IdInstitucion = f.IdInstitucionOrigen
                WHERE f.IdInstitucion = ?
                  AND ({$pred})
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

    private function syncFormularioProtocolo(int $idformA, $idprotA): void {
        $this->db->prepare("DELETE FROM protformr WHERE idformA = ?")->execute([$idformA]);
        $prot = ($idprotA === null || $idprotA === '' || (string)$idprotA === '0') ? 0 : (int)$idprotA;
        if ($prot > 0) {
            $this->db->prepare("INSERT INTO protformr (idprotA, idformA) VALUES (?, ?)")->execute([$prot, $idformA]);
        }
    }

    public function getAvailableInsumos($instId) {
        $sql = "SELECT IdInsumoexp as idInsumo, NombreInsumo, TipoInsumo, CantidadInsumo, PrecioInsumo 
                FROM insumoexperimental 
                WHERE IdInstitucion = ? AND habilitado = 1
                ORDER BY NombreInsumo ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getAvailableProtocols($instId) {
        // Listado: todos los de la institución (y red aprobada) excepto vencidos y saldo de animales agotado (CantidadAniA <= 0).
        $sql = "SELECT DISTINCT p.idprotA, p.nprotA, p.tituloA
                FROM protocoloexpe p
                LEFT JOIN protinstr pi ON pi.idprotA = p.idprotA
                WHERE NOT (p.FechaFinProtA IS NOT NULL AND p.FechaFinProtA < CURDATE())
                  AND NOT (p.CantidadAniA IS NOT NULL AND p.CantidadAniA <= 0)
                  AND (
                    (p.IdInstitucion = ?)
                    OR
                    (
                        pi.IdInstitucion = ?
                        AND p.IdInstitucion <> ?
                        AND EXISTS (
                            SELECT 1 FROM solicitudprotocolo sr
                            WHERE sr.idprotA = p.idprotA
                              AND sr.TipoPedido = 2
                              AND sr.IdInstitucion = ?
                              AND sr.Aprobado = 1
                        )
                    )
                  )
                ORDER BY p.nprotA DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId, $instId, $instId, $instId]);
        $local = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $derivModel = new \App\Models\FormDerivacion\FormDerivacionModel($this->db);
        return $derivModel->mergeProtocolsListWithDerivaciones((int)$instId, $local);
    }

    public function getAvailableTypes($instId) {
        $sql = "SELECT IdTipoFormulario, nombreTipo, color
                FROM tipoformularios
                WHERE IdInstitucion = ?
                  AND (LOWER(TRIM(categoriaformulario)) IN ('otros reactivos biologicos', 'otros reactivos biológicos')
                       OR LOWER(TRIM(categoriaformulario)) LIKE 'otros reactivos bio%')
                ORDER BY nombreTipo ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([(int)$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getLastNotification($idformA) {
        $sql = "SELECT fecha, NotaNotificacion, estado 
                FROM notificacioncorreo 
                WHERE ID = ? 
                ORDER BY IdNotificacionesCorreo DESC LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idformA]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function updateQuickStatus($id, $nuevoEstado, $aclaracion, $user) {
        $instId = func_num_args() >= 5 ? (int)func_get_arg(4) : 0;
        if ($instId > 0) {
            FormDerivacionModel::assertInstitutionCanMutate($this->db, (int)$id, $instId);
        }
        $stmt = $this->db->prepare("SELECT f.estado, s.totalA, pf.idprotA FROM formularioe f LEFT JOIN sexoe s ON f.idformA = s.idformA LEFT JOIN protformr pf ON f.idformA = pf.idformA WHERE f.idformA = ?");
        $stmt->execute([$id]);
        $current = $stmt->fetch(\PDO::FETCH_ASSOC);

        $oldStatus = strtolower(trim($current['estado'] ?? ''));
        $targetStatus = strtolower(trim($nuevoEstado));
        $cantidad = (int)($current['totalA'] ?? 0);
        $idProt = $current['idprotA'];

        $formDerivModel = new FormDerivacionModel($this->db);
        $deriv = $instId > 0 ? $formDerivModel->getDerivationByFormAndInst($id, $instId) : null;
        $isDerived = $deriv !== null;
        $isNewEntregado = ($targetStatus === 'entregado');

        if ($isDerived && !empty($deriv['is_destination'])) {
            $cfg = $formDerivModel->checkDestinoConfigCompleta($id, $instId, 'Otros reactivos biologicos');
            if (!$cfg['completa']) {
                $cfgTilde = $formDerivModel->checkDestinoConfigCompleta($id, $instId, 'Otros reactivos biológicos');
                if ($cfgTilde['completa']) {
                    $cfg = $cfgTilde;
                }
            }
            if (!$cfg['completa']) {
                throw new \Exception('Actualizar formulario para la aplicación: faltan ' . implode(', ', $cfg['faltantes']) . '. Complete los datos antes de cambiar el estado.');
            }
        }

        $this->db->beginTransaction();
        try {
            if ($targetStatus === 'suspendido' && $oldStatus !== 'suspendido' && $idProt) {
                $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA + ? WHERE idprotA = ?")->execute([$cantidad, $idProt]);
            } elseif ($oldStatus === 'suspendido' && $targetStatus !== 'suspendido' && $idProt) {
                $skipDeduct = $isDerived && $isNewEntregado;
                if (!$skipDeduct) {
                    $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA - ? WHERE idprotA = ?")->execute([$cantidad, $idProt]);
                }
            }
            $this->db->prepare("UPDATE formularioe SET estado = ?, aclaracionadm = ?, quienvisto = ? WHERE idformA = ?")->execute([$nuevoEstado, $aclaracion, $user, $id]);

            // For derived forms: update estado_origen or estado_destino in formulario_derivacion
            if ($isDerived && $this->hasTable('formulario_derivacion') && $this->hasColumn('formulario_derivacion', 'estado_origen')) {
                $idDeriv = (int)($deriv['IdFormularioDerivacion'] ?? 0);
                if ($idDeriv > 0) {
                    if (!empty($deriv['is_origin'])) {
                        $this->db->prepare("UPDATE formulario_derivacion SET estado_origen = ? WHERE IdFormularioDerivacion = ?")->execute([$nuevoEstado, $idDeriv]);
                    }
                    if (!empty($deriv['is_destination'])) {
                        $this->db->prepare("UPDATE formulario_derivacion SET estado_destino = ? WHERE IdFormularioDerivacion = ?")->execute([$nuevoEstado, $idDeriv]);
                    }
                }
            }

            Auditoria::log($this->db, 'UPDATE', 'formularioe', "Cambió estado a $nuevoEstado en Reactivo #$id");
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

/**
     * Actualización Completa con Lógica de Stock, Recálculo y Escudo Anti-Errores
     */
    public function updateFull($data) {
        $id = $data['idformA'] ?? null;
        if (!$id) throw new \Exception("ID de formulario no especificado.");
        if (!empty($data['instId'])) {
            FormDerivacionModel::assertInstitutionCanMutate($this->db, (int)$id, (int)$data['instId']);
        }

        $newTotal = (int)($data['totalA'] ?? 0); // Animales descontados
        $newProt = $data['idprotA'] ?? null;
        $instIdRequest = (int)($data['instId'] ?? 0);
        
        // 🚀 FIX ESCUDO: Buscamos el ID del reactivo en las keys que suele mandar JS
        $idInsumoReactivo = $data['reactivo'] ?? $data['idinsumoA'] ?? $data['IdInsumoexp'] ?? null; 
        
        if (empty($idInsumoReactivo)) {
            // Si llega vacío, frenamos todo para no guardar basura
            throw new \Exception("El ID del reactivo llegó vacío. Datos recibidos: " . json_encode($data));
        }

        $nuevaCantidadReactivo = (float)($data['organo'] ?? 0); 

        $stmtOld = $this->db->prepare("
            SELECT 
                f.fechainicioA as oldInicio,
                f.fecRetiroA as oldRetiro,
                f.reactivo as oldReactivo,
                (SELECT organo FROM sexoe WHERE idformA = f.idformA LIMIT 1) as oldOrgano,
                (SELECT totalA FROM sexoe WHERE idformA = f.idformA LIMIT 1) as oldTotal,
                (SELECT idprotA FROM protformr WHERE idformA = f.idformA LIMIT 1) as oldProt
            FROM formularioe f WHERE f.idformA = ?");
        $stmtOld->execute([$id]);
        $old = $stmtOld->fetch(\PDO::FETCH_ASSOC);
        
        $oldTotal = (int)($old['oldTotal'] ?? 0);
        $oldProt = $old['oldProt'];

        $esDerivadoEnDestino = $instIdRequest > 0 && $this->isDestinationWithActiveDerivation((int)$id, $instIdRequest);
        $esRedActiva = $this->hasActiveFormDerivation((int)$id);
        if ($esRedActiva) {
            $oldProtNorm = ($oldProt === null || $oldProt === '') ? null : (int)$oldProt;
            $newProtNorm = ($newProt === null || $newProt === '' || (string)$newProt === '0') ? null : (int)$newProt;
            if ($newProtNorm !== $oldProtNorm) {
                throw new \Exception("En un formulario derivado no se puede cambiar el protocolo.");
            }
            $newProt = $oldProtNorm;
        }
        if ($esDerivadoEnDestino) {
            $data['fechainicioA'] = $old['oldInicio'] ?? ($data['fechainicioA'] ?? null);
            $data['fecRetiroA'] = $old['oldRetiro'] ?? ($data['fecRetiroA'] ?? null);
            $nuevaCantidadReactivo = (float)($old['oldOrgano'] ?? $nuevaCantidadReactivo);
            $newTotal = (int)($old['oldTotal'] ?? $newTotal);
        }

        $this->db->beginTransaction();
        try {
            $auditInst = $instIdRequest ?: (int) AccountingAudit::value($this->db, 'SELECT IdInstitucion FROM formularioe WHERE idformA = ?', [$id]);
            $auditEnabled = $auditInst > 0 && (!$esDerivadoEnDestino || $this->hasTable('facturacion_formulario_derivado'));
            $auditBefore = $auditEnabled ? AccountingAudit::form($this->db, $auditInst, (int) $id, 'reactivos', $esDerivadoEnDestino, true) : null;
            if ($esDerivadoEnDestino
                && $this->hasTable('formulario_derivacion')
                && $this->hasColumn('formulario_derivacion', 'depto_destino')
                && $this->hasColumn('formulario_derivacion', 'tipoA_destino')) {
                $stmtDeriv = $this->db->prepare("SELECT IdFormularioDerivacion FROM formulario_derivacion WHERE idformA = ? AND Activo = 1 AND IdInstitucionDestino = ? LIMIT 1");
                $stmtDeriv->execute([$id, $instIdRequest]);
                $idDeriv = (int)($stmtDeriv->fetchColumn() ?: 0);
                if ($idDeriv <= 0) {
                    throw new \Exception("No se encontró derivación activa para guardar configuración de red.");
                }
                $tipoDestino = !empty($data['tipoA']) ? (int)$data['tipoA'] : null;
                if (!$tipoDestino) {
                    throw new \Exception("Debe seleccionar tipo de pedido para la institución destino.");
                }
                $stTipo = $this->db->prepare("SELECT 1 FROM tipoformularios WHERE IdTipoFormulario = ? AND IdInstitucion = ?
                    AND (LOWER(TRIM(categoriaformulario)) IN ('otros reactivos biologicos', 'otros reactivos biológicos')
                         OR LOWER(TRIM(categoriaformulario)) LIKE 'otros reactivos bio%') LIMIT 1");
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
                        $idDeriv
                    ]);
            } else {
                $this->db->prepare("UPDATE formularioe SET reactivo = ?, fechainicioA = ?, fecRetiroA = ?, depto = ? WHERE idformA = ?")
                        ->execute([$idInsumoReactivo, $data['fechainicioA'], $data['fecRetiroA'], !empty($data['depto']) ? $data['depto'] : null, $id]);
            }
            
            $this->db->prepare("UPDATE sexoe SET organo = ?, totalA = ? WHERE idformA = ?")
                    ->execute([$nuevaCantidadReactivo, $newTotal, $id]);

            // Precio congelado: solo tarifario vigente si cambió el reactivo/insumo; si no, mantener unitario guardado.
            $oldReactivo = $old['oldReactivo'] ?? null;
            $cambioReactivo = ((int)$idInsumoReactivo) !== ((int)($oldReactivo ?? 0));

            if ($cambioReactivo) {
                $stmtPrecio = $this->db->prepare("SELECT PrecioInsumo FROM insumoexperimental WHERE IdInsumoexp = ?");
                $stmtPrecio->execute([$idInsumoReactivo]);
                $nuevoPrecioUnitario = (float)$stmtPrecio->fetchColumn();
            } else {
                $stmtPf = $this->db->prepare("SELECT precioanimalmomento FROM precioformulario WHERE idformA = ? LIMIT 1");
                $stmtPf->execute([$id]);
                $nuevoPrecioUnitario = (float)($stmtPf->fetchColumn() ?: 0);
                if ($nuevoPrecioUnitario <= 0) {
                    $stmtPrecio = $this->db->prepare("SELECT PrecioInsumo FROM insumoexperimental WHERE IdInsumoexp = ?");
                    $stmtPrecio->execute([$idInsumoReactivo]);
                    $nuevoPrecioUnitario = (float)$stmtPrecio->fetchColumn();
                }
            }
            $nuevoCostoTotal = $nuevoPrecioUnitario * $nuevaCantidadReactivo;

            if ($esDerivadoEnDestino) {
                // Formulario derivado en destino: NO sobrescribir precioformulario (original del cliente).
                // Solo actualizar facturacion_formulario_derivado (factura proveedor→cliente).
                $stmtDeriv = $this->db->prepare("SELECT IdFormularioDerivacion FROM formulario_derivacion WHERE idformA = ? AND Activo = 1 AND IdInstitucionDestino = ? LIMIT 1");
                $stmtDeriv->execute([$id, $instIdRequest]);
                $idDeriv = $stmtDeriv->fetchColumn();
                if ($idDeriv && $this->hasTable('facturacion_formulario_derivado')) {
                    $this->db->prepare("UPDATE facturacion_formulario_derivado SET monto_total = ? WHERE IdFormularioDerivacion = ? AND IdInstitucionCobradora = ?")
                        ->execute([$nuevoCostoTotal, $idDeriv, $instIdRequest]);
                }
            } else {
                if ($cambioReactivo) {
                    $this->db->prepare("UPDATE precioformulario SET precioanimalmomento = ?, precioformulario = ?, fechaIniForm = CURDATE() WHERE idformA = ?")
                        ->execute([$nuevoPrecioUnitario, $nuevoCostoTotal, $id]);
                } else {
                    $this->db->prepare("UPDATE precioformulario SET precioformulario = ? WHERE idformA = ?")
                        ->execute([$nuevoCostoTotal, $id]);
                }
            }

            $this->syncFormularioProtocolo((int)$id, $newProt);

            // Devolución y resta de cupos de animales al protocolo (no en destino derivado: cupo ya descontado en origen)
            if (!$esDerivadoEnDestino) {
                if ($oldProt == $newProt) {
                    $diff = $newTotal - $oldTotal;
                    if ($diff != 0 && $newProt) {
                        $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA - ? WHERE idprotA = ?")
                                ->execute([$diff, $newProt]);
                    }
                } else {
                    if ($oldProt) {
                        $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA + ? WHERE idprotA = ?")
                                ->execute([$oldTotal, $oldProt]);
                    }
                    if ($newProt) {
                        $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA - ? WHERE idprotA = ?")
                                ->execute([$newTotal, $newProt]);
                    }
                }
            }

            Auditoria::log($this->db, 'UPDATE_FULL', 'formularioe', "Modificación Admin en Pedido Reactivo #$id");
            
            if ($auditEnabled) {
                AccountingAudit::formChange($this->db, $auditInst, (int) $id, 'reactivos', $esDerivadoEnDestino, $auditBefore);
            }
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    public function getUsageData($idformA) {
        $stmt = $this->db->prepare("SELECT organo, totalA FROM sexoe WHERE idformA = ? LIMIT 1");
        $stmt->execute([$idformA]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: ['organo' => 0, 'totalA' => 0];
    }

    public function saveNotificationAndGetMailDetails($data) {
        $id = $data['idformA'];
        $nota = $data['nota'];
        $instId = $data['instId'];
        $adminId = $data['adminId'];

        $stmtData = $this->db->prepare("SELECT f.estado, pe.EmailA, pe.NombreA, inst.NombreInst FROM formularioe f INNER JOIN personae pe ON f.IdUsrA = pe.IdUsrA INNER JOIN institucion inst ON f.IdInstitucion = inst.IdInstitucion WHERE f.idformA = ?");
        $stmtData->execute([$id]);
        $current = $stmtData->fetch(\PDO::FETCH_ASSOC);
        $estadoActual = $current['estado'] ?? 'Sin estado';

        $this->db->prepare("INSERT INTO notificacioncorreo (TipoNotificacion, NotaNotificacion, fecha, ID, IdInstitucion, estado) VALUES (?, ?, NOW(), ?, ?, ?)")->execute(['Reactivo', $nota, $id, $instId, $estadoActual]);

        $sqlDetails = "SELECT pe.EmailA as email_inv, pe.NombreA as investigador, adm.EmailA as email_admin, f.estado, px.nprotA, ins.NombreInsumo as reactivo, ins.TipoInsumo as medida, sx.organo as cantidad, sx.totalA as animales, inst.NombreInst as institucion
            FROM formularioe f
            INNER JOIN personae pe ON f.IdUsrA = pe.IdUsrA
            INNER JOIN personae adm ON adm.IdUsrA = ?
            INNER JOIN protformr pf ON f.idformA = pf.idformA
            INNER JOIN protocoloexpe px ON pf.idprotA = px.idprotA
            INNER JOIN insumoexperimental ins ON f.reactivo = ins.IdInsumoexp
            INNER JOIN sexoe sx ON f.idformA = sx.idformA
            INNER JOIN institucion inst ON f.IdInstitucion = inst.IdInstitucion
            WHERE f.idformA = ?";
        $stmtDetails = $this->db->prepare($sqlDetails);
        $stmtDetails->execute([$adminId, $id]);
        return $stmtDetails->fetch(\PDO::FETCH_ASSOC);
    }

    // ============================================================
    // LÓGICA DE INVESTIGADOR (FORMULARIO)
    // ============================================================
    public function getInitialData($instId, $userId) {
        $stmtConfig = $this->db->prepare("SELECT otrosceuas, tituloprecios FROM institucion WHERE IdInstitucion = ?");
        $stmtConfig->execute([$instId]);
        $config = $stmtConfig->fetch(PDO::FETCH_ASSOC);

        $stmtUser = $this->db->prepare("SELECT EmailA FROM personae WHERE IdUsrA = ?");
        $stmtUser->execute([$userId]);
        $userEmail = $stmtUser->fetchColumn();

        // Misma regla que getAvailableProtocols: sin vencidos ni cupo de animales agotado (CantidadAniA <= 0).
        $stmtProt = $this->db->prepare("SELECT DISTINCT
                                            p.idprotA, p.nprotA, p.tituloA,
                                            p.IdInstitucion as OwnerInstId,
                                            CASE
                                                WHEN p.IdInstitucion = ? THEN 1
                                                WHEN pr.IdProtocoloExpRed IS NULL THEN 0
                                                WHEN pr.IdUsrA IS NULL OR pr.iddeptoA IS NULL OR pr.idtipoprotocolo IS NULL OR pr.IdSeveridadTipo IS NULL THEN 0
                                                WHEN (SELECT COUNT(*) FROM protocoloexpered_especies prs WHERE prs.IdProtocoloExpRed = pr.IdProtocoloExpRed) <= 0 THEN 0
                                                ELSE 1
                                            END as RedConfigCompleta,
                                            COALESCE(pr.IdUsrA, p.IdUsrA) as IdInvestigador,
                                            COALESCE(CONCAT(per.NombreA, ' ', per.ApellidoA), CONCAT('ID:', COALESCE(pr.IdUsrA, p.IdUsrA))) as Responsable
                                        FROM protocoloexpe p
                                        LEFT JOIN protinstr pi ON pi.idprotA = p.idprotA
                                        LEFT JOIN protocoloexpered pr ON pr.idprotA = p.idprotA AND pr.IdInstitucion = ?
                                        LEFT JOIN personae per ON per.IdUsrA = COALESCE(pr.IdUsrA, p.IdUsrA)
                                        WHERE NOT (p.FechaFinProtA IS NOT NULL AND p.FechaFinProtA < CURDATE())
                                          AND NOT (p.CantidadAniA IS NOT NULL AND p.CantidadAniA <= 0)
                                          AND (
                                            (p.IdInstitucion = ?)
                                            OR
                                            (
                                                pi.IdInstitucion = ?
                                                AND p.IdInstitucion <> ?
                                                AND EXISTS (
                                                    SELECT 1 FROM solicitudprotocolo sr
                                                    WHERE sr.idprotA = p.idprotA
                                                      AND sr.TipoPedido = 2
                                                      AND sr.IdInstitucion = ?
                                                      AND sr.Aprobado = 1
                                                )
                                            )
                                          )
                                        ORDER BY p.nprotA DESC");
        $stmtProt->execute([$instId, $instId, $instId, $instId, $instId, $instId]);

        $stmtIns = $this->db->prepare("SELECT IdInsumoexp, NombreInsumo, PrecioInsumo, CantidadInsumo, TipoInsumo FROM insumoexperimental WHERE IdInstitucion = ? AND habilitado = 1 ORDER BY NombreInsumo ASC");
        $stmtIns->execute([$instId]);

        $stmtType = $this->db->prepare("SELECT IdTipoFormulario FROM tipoformularios WHERE IdInstitucion = ?
                  AND (LOWER(TRIM(categoriaformulario)) IN ('otros reactivos biologicos', 'otros reactivos biológicos')
                       OR LOWER(TRIM(categoriaformulario)) LIKE 'otros reactivos bio%')
                  ORDER BY IdTipoFormulario ASC LIMIT 1");
        $stmtType->execute([$instId]);
        $idTipo = $stmtType->fetchColumn();

        return [
            'config' => $config,
            'user_email' => $userEmail,
            'protocols' => $stmtProt->fetchAll(PDO::FETCH_ASSOC),
            'insumos' => $stmtIns->fetchAll(PDO::FETCH_ASSOC),
            'id_tipo_default' => $idTipo
        ];
    }

    public function getProtocolDetails($protId, $instId = null) {
        $instId = (int)$instId;
        $stmt = $this->db->prepare("SELECT
                                        p.idprotA, p.tituloA, p.nprotA, p.FechaFinProtA,
                                        p.IdInstitucion as OwnerInstId,
                                        CASE
                                            WHEN p.IdInstitucion = ? THEN 1
                                            WHEN pr.IdProtocoloExpRed IS NULL THEN 0
                                            WHEN pr.IdUsrA IS NULL OR pr.iddeptoA IS NULL OR pr.idtipoprotocolo IS NULL OR pr.IdSeveridadTipo IS NULL THEN 0
                                            WHEN (SELECT COUNT(*) FROM protocoloexpered_especies prs WHERE prs.IdProtocoloExpRed = pr.IdProtocoloExpRed) <= 0 THEN 0
                                            ELSE 1
                                        END as RedConfigCompleta,
                                        COALESCE(CONCAT(per.NombreA, ' ', per.ApellidoA), CONCAT('ID:', COALESCE(pr.IdUsrA, p.IdUsrA))) as Responsable,
                                        COALESCE(d.NombreDeptoA, 'Sin departamento') as Depto
                                    FROM protocoloexpe p
                                    LEFT JOIN protocoloexpered pr ON pr.idprotA = p.idprotA AND pr.IdInstitucion = ?
                                    LEFT JOIN personae per ON per.IdUsrA = COALESCE(pr.IdUsrA, p.IdUsrA)
                                    LEFT JOIN protdeptor pd ON p.idprotA = pd.idprotA
                                    LEFT JOIN departamentoe d ON d.iddeptoA = COALESCE(pr.iddeptoA, pd.iddeptoA, p.departamento)
                                    WHERE p.idprotA = ?");
        $stmt->execute([$instId, $instId, $protId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function saveOrder($data) {
        $this->db->beginTransaction();
        try {
            // 1. Traemos SOLO el Nombre y el Precio (Sin controlar stock)
            $stmtStock = $this->db->prepare("SELECT NombreInsumo, PrecioInsumo FROM insumoexperimental WHERE IdInsumoexp = ?");
            $stmtStock->execute([$data['idInsumoExp']]);
            $insumo = $stmtStock->fetch(\PDO::FETCH_ASSOC);

            if (!$insumo) {
                throw new \Exception("El reactivo o insumo seleccionado no existe.");
            }

            $finalDepto = 0;
            if (!empty($data['idprotA'])) {
                $stmtDepto = $this->db->prepare("SELECT COALESCE(pr.iddeptoA, pd.iddeptoA, p.departamento) as iddeptoA
                                                 FROM protocoloexpe p
                                                 LEFT JOIN protocoloexpered pr ON pr.idprotA = p.idprotA AND pr.IdInstitucion = ?
                                                 LEFT JOIN protdeptor pd ON pd.idprotA = p.idprotA
                                                 WHERE p.idprotA = ?
                                                 LIMIT 1");
                $stmtDepto->execute([$data['instId'], $data['idprotA']]);
                $finalDepto = $stmtDepto->fetchColumn() ?: 0;
            }

            // 2. Insertamos el Formulario
            $sqlForm = "INSERT INTO formularioe (tipoA, reactivo, fechainicioA, fecRetiroA, aclaraA, IdUsrA, IdInstitucion, estado, visto, depto, raza, pesoA, edadA) VALUES (?, ?, NOW(), ?, ?, ?, ?, 'Sin estado', 0, ?, ?, ?, ?)";
            $this->db->prepare($sqlForm)->execute([$data['idTipoFormulario'], $data['idInsumoExp'], $data['fecha_retiro'], $data['aclaracion'], $data['userId'], $data['instId'], $finalDepto, $data['raza'], $data['peso'], $data['edad']]);
            $idForm = $this->db->lastInsertId();

            // 3. Insertamos Cantidades (organo = cantidad de reactivo)
            $sqlSex = "INSERT INTO sexoe (idformA, organo, machoA, hembraA, indistintoA, totalA) VALUES (?, ?, ?, ?, ?, ?)";
            $this->db->prepare($sqlSex)->execute([$idForm, $data['cantidad'], $data['macho'], $data['hembra'], $data['indistinto'], $data['totalAnimales']]);

            // 🚀 4. CONGELAMOS EL PRECIO Y GUARDAMOS fechaIniForm
            $precioMomento = (float)($insumo['PrecioInsumo'] ?? 0);
            $cantidadPedida = (float)$data['cantidad'];
            $costoTotal = $precioMomento * $cantidadPedida;

            $sqlPrecio = "INSERT INTO precioformulario (idformA, precioanimalmomento, precioformulario, totalpago, fechaIniForm) VALUES (?, ?, ?, 0, CURDATE())";
            $this->db->prepare($sqlPrecio)->execute([$idForm, $precioMomento, $costoTotal]);

            // 5. Resto de la lógica (Protocolos, Auditoría)
            if (empty($data['is_external']) || $data['is_external'] == 0) {
                $this->db->prepare("INSERT INTO protformr (idformA, idprotA) VALUES (?, ?)")->execute([$idForm, $data['idprotA']]);
                if ($data['totalAnimales'] > 0) {
                    $this->db->prepare("UPDATE protocoloexpe SET CantidadAniA = CantidadAniA - ? WHERE idprotA = ?")->execute([$data['totalAnimales'], $data['idprotA']]);
                }
            }

            // Ya no restamos stock de insumoexperimental.

            Auditoria::log($this->db, 'INSERT', 'formularioe', "Solicitó Reactivo Biológico #$idForm (" . $insumo['NombreInsumo'] . ")");
            
            $auditValue = AccountingAudit::value($this->db, 'SELECT precioformulario FROM precioformulario WHERE idformA = ?', [$idForm]);
            if ((float) $auditValue != 0.0) {
                AccountingAudit::change($this->db, (int) $data['instId'], AccountingAudit::actor(), 'IMPORTE_PEDIDO', 'pedido',
                    (int) $idForm, 'Importe registrado en el nuevo pedido de reactivos', null, $auditValue, (int) $data['userId']);
            }
            $this->db->commit();
            return ['id' => $idForm, 'insumoName' => $insumo['NombreInsumo']];
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    public function getUserAndInstInfo($userId, $instId) {
        $stmt = $this->db->prepare("SELECT p.EmailA, p.NombreA, i.NombreInst, COALESCE(NULLIF(TRIM(p.idioma_preferido), ''), 'es') as idioma_preferido FROM personae p JOIN institucion i ON i.IdInstitucion = ? WHERE p.IdUsrA = ?");
        $stmt->execute([$instId, $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function getDataForTarifario($instId) {
        $stmtInst = $this->db->prepare("SELECT NombreInst, PrecioJornadaTrabajoExp, tituloprecios FROM institucion WHERE IdInstitucion = ?");
        $stmtInst->execute([$instId]);
        $institucion = $stmtInst->fetch(PDO::FETCH_ASSOC);

        $stmtEsp = $this->db->prepare("SELECT idespA, EspeNombreA, Panimal, PalojamientoChica, PalojamientoGrande FROM especiee WHERE IdInstitucion = ? ORDER BY EspeNombreA");
        $stmtEsp->execute([$instId]);

        $stmtSub = $this->db->prepare(
            "SELECT s.idsubespA, s.idespA, s.SubEspeNombreA, s.Psubanimal, s.Existe
             FROM subespecie s
             INNER JOIN especiee e ON e.idespA = s.idespA AND e.IdInstitucion = ?
             WHERE s.Existe != 2
             ORDER BY e.EspeNombreA, s.SubEspeNombreA"
        );
        $stmtSub->execute([$instId]);

        $stmtInsExp = $this->db->prepare("SELECT NombreInsumo, PrecioInsumo, CantidadInsumo, TipoInsumo FROM insumoexperimental WHERE IdInstitucion = ? AND habilitado = 1");
        $stmtInsExp->execute([$instId]);
        
        $stmtIns = $this->db->prepare("SELECT NombreInsumo, PrecioInsumo, CantidadInsumo, TipoInsumo FROM insumo WHERE IdInstitucion = ? AND Existencia = 1");
        $stmtIns->execute([$instId]);

        return [
            'institucion' => $institucion,
            'especies' => $stmtEsp->fetchAll(PDO::FETCH_ASSOC),
            'subespecies' => $stmtSub->fetchAll(PDO::FETCH_ASSOC),
            'insumosExp' => $stmtInsExp->fetchAll(PDO::FETCH_ASSOC),
            'insumos' => $stmtIns->fetchAll(PDO::FETCH_ASSOC)
        ];
    }
}