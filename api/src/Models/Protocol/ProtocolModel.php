<?php
namespace App\Models\Protocol;

use PDO;
use Exception;
use App\Utils\BackblazeB2;
use App\Utils\Auditoria;

class ProtocolModel {
    private $db;

    /** @var bool|null */
    private $protocoloexpeHasPermiteAnestesicos = null;

    public function __construct($db) {
        $this->db = $db;
    }

    private function hasColumn(string $tableName, string $columnName): bool {
        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `{$tableName}` LIKE ?");
            $stmt->execute([$columnName]);

            return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function hasTable(string $tableName): bool {
        try {
            $stmt = $this->db->prepare("SHOW TABLES LIKE ?");
            $stmt->execute([$tableName]);

            return (bool)$stmt->fetch(PDO::FETCH_NUM);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function protocoloexpeHasPermiteAnestesicos(): bool {
        if ($this->protocoloexpeHasPermiteAnestesicos === null) {
            $this->protocoloexpeHasPermiteAnestesicos = $this->hasColumn('protocoloexpe', 'PermiteAnestesicos');
        }

        return $this->protocoloexpeHasPermiteAnestesicos;
    }

    /** Columnas base `protocoloexpe` — `docs/database.sql` + `PermiteAnestesicos` opcional (sin `pe.*` / `p.*`). */
    private function sqlSelectProtocoloexpeBasePrefixed(string $alias = 'pe'): string {
        $base = 'idprotA, tituloA, nprotA, InvestigadorACargA, CantidadAniA, FechaIniProtA, FechaFinProtA, especie, '
            . 'protocoloexpe, departamento, tipoprotocolo, encargaprot, severidad, IdUsrA, IdInstitucion, variasInst';
        if ($this->protocoloexpeHasPermiteAnestesicos()) {
            $base .= ', PermiteAnestesicos';
        }
        $parts = array_map('trim', explode(',', $base));

        return $alias . '.' . implode(', ' . $alias . '.', $parts);
    }

    private function hasLocalSolicitudByProtocol($idprotA): bool {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 1");
        $stmt->execute([(int)$idprotA]);
        return ((int)$stmt->fetchColumn()) > 0;
    }

    private function isManualProtocolFromInstitution($idprotA, $instId): bool {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM protocoloexpe WHERE idprotA = ? AND IdInstitucion = ?");
        $stmt->execute([(int)$idprotA, (int)$instId]);
        if (((int)$stmt->fetchColumn()) <= 0) return false;
        return !$this->hasLocalSolicitudByProtocol($idprotA);
    }

    /** Animales ya descontados del cupo (pedidos no suspendidos). */
    public function getAnimalesComprometidos($idprotA): int {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(s.totalA), 0)
             FROM protformr pf
             JOIN formularioe f ON pf.idformA = f.idformA
             JOIN sexoe s ON f.idformA = s.idformA
             WHERE pf.idprotA = ?
               AND (f.estado IS NULL OR LOWER(TRIM(f.estado)) <> 'suspendido')"
        );
        $stmt->execute([(int)$idprotA]);
        return (int)$stmt->fetchColumn();
    }

    public function getByInstitution($instId) {
        $peCols = $this->sqlSelectProtocoloexpeBasePrefixed('pe');
        $hasDeriv = $this->hasTable('formulario_derivacion');
        $hasAloj = $this->hasTable('alojamiento');
        $alojCountExpr = $hasAloj
            ? "(SELECT COUNT(*) FROM alojamiento aUso WHERE aUso.idprotA = pe.idprotA) as AlojamientosCount,"
            : "0 as AlojamientosCount,";

        // Flag para el front: el protocolo es de otra institución pero tiene un
        // formulario derivado (entrante) hacia esta institución.
        $derivSelect = $hasDeriv
            ? "(CASE WHEN pe.IdInstitucion <> ? AND EXISTS (
                        SELECT 1
                        FROM protformr pfrDerivSel
                        INNER JOIN formulario_derivacion fdDerivSel ON fdDerivSel.idformA = pfrDerivSel.idformA
                        WHERE pfrDerivSel.idprotA = pe.idprotA
                          AND fdDerivSel.Activo = 1
                          AND fdDerivSel.IdInstitucionDestino = ?
                    ) THEN 1 ELSE 0 END) as EsDerivadoEntrante,"
            : "0 as EsDerivadoEntrante,";

        // Rama WHERE: incluir protocolos con un formulario derivado (entrante) a esta institución.
        $derivWhere = $hasDeriv
            ? "OR EXISTS (
                    SELECT 1
                    FROM protformr pfrDeriv
                    INNER JOIN formulario_derivacion fdDeriv ON fdDeriv.idformA = pfrDeriv.idformA
                    WHERE pfrDeriv.idprotA = pe.idprotA
                      AND fdDeriv.Activo = 1
                      AND fdDeriv.IdInstitucionDestino = ?
                )"
            : "";

        $sql = "SELECT DISTINCT
                    {$derivSelect}
                    {$peCols}, 
                    pe.CantidadAniA as SaldoAnimales, 
                    pe.encargaprot as RespProt, 
                    pe.FechaFinProtA as Vencimiento,
                    pe.protocoloexpe as IsExterno,
                    pe.departamento as DeptoOriginal,
                    COALESCE(pr.IdUsrA, pe.IdUsrA) as IdUsrEditable,
                    COALESCE(pr.iddeptoA, pe.departamento) as DeptoEditable,
                    COALESCE(pr.idtipoprotocolo, pe.tipoprotocolo) as TipoEditable,
                    COALESCE(pr.IdSeveridadTipo, pe.severidad) as SeveridadEditable,
                    
                    (SELECT COALESCE(SUM(s.totalA), 0)
                     FROM protformr pf
                     JOIN formularioe f ON pf.idformA = f.idformA
                     JOIN sexoe s ON f.idformA = s.idformA
                     WHERE pf.idprotA = pe.idprotA
                       AND f.estado = 'Entregado') as AnimalesUsados,

                    (SELECT COALESCE(SUM(s.totalA), 0)
                     FROM protformr pf
                     JOIN formularioe f ON pf.idformA = f.idformA
                     JOIN sexoe s ON f.idformA = s.idformA
                     WHERE pf.idprotA = pe.idprotA
                       AND (f.estado IS NULL OR LOWER(TRIM(f.estado)) <> 'suspendido')) as AnimalesComprometidos,


                    CONCAT('(', COALESCE(u.UsrA, ''), ') ', COALESCE(p.NombreA, ''), ' ', COALESCE(p.ApellidoA, ''), ' (ID:', COALESCE(pr.IdUsrA, pe.IdUsrA), ')') as ResponsableFormat,
                    CONCAT('(', COALESCE(u_src.UsrA, ''), ') ', COALESCE(p_src.NombreA, ''), ' ', COALESCE(p_src.ApellidoA, ''), ' (ID:', pe.IdUsrA, ')') as ResponsableOrigenFormat,
                    
                    (SELECT CONCAT(d.NombreDeptoA, IF(o.NombreOrganismoSimple IS NOT NULL, CONCAT(' - [', o.NombreOrganismoSimple, ']'), ''))
                     FROM departamentoe d
                     LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                     WHERE d.iddeptoA = COALESCE(
                        pr.iddeptoA,
                        (SELECT pd.iddeptoA FROM protdeptor pd WHERE pd.idprotA = pe.idprotA LIMIT 1),
                        pe.departamento
                     )
                     LIMIT 1) as DeptoFormat,

                    (SELECT CONCAT(d0.NombreDeptoA, IF(o0.NombreOrganismoSimple IS NOT NULL, CONCAT(' - [', o0.NombreOrganismoSimple, ']'), ''))
                     FROM departamentoe d0
                     LEFT JOIN organismoe o0 ON d0.organismopertenece = o0.IdOrganismo
                     WHERE d0.iddeptoA = COALESCE(
                        (SELECT pd0.iddeptoA FROM protdeptor pd0 WHERE pd0.idprotA = pe.idprotA LIMIT 1),
                        pe.departamento
                     )
                     LIMIT 1) as DeptoOrigenFormat,

                    (SELECT CONCAT(d2.NombreDeptoA, IF(o2.NombreOrganismoSimple IS NOT NULL, CONCAT(' (', o2.NombreOrganismoSimple, ')'), ''))
                     FROM departamentoe d2 
                     LEFT JOIN organismoe o2 ON d2.organismopertenece = o2.IdOrganismo
                     WHERE d2.iddeptoA = pe.departamento LIMIT 1) as DeptoProtocoloFormat,

                    COALESCE(tp_red.NombreTipoprotocolo, tp.NombreTipoprotocolo) as TipoNombre, 
                    COALESCE(ts_red.NombreSeveridad, ts.NombreSeveridad) as SeveridadNombre,
                    tp.NombreTipoprotocolo as TipoNombreOrigen,
                    ts.NombreSeveridad as SeveridadNombreOrigen,

                    (
                        SELECT 
                            CASE 
                                WHEN d.externodepto = 2 OR (d.externodepto IS NULL AND o.externoorganismo = 2) THEN 2
                                ELSE 1
                            END
                        FROM protdeptor pd2
                        JOIN departamentoe d ON pd2.iddeptoA = d.iddeptoA
                        LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                        WHERE pd2.idprotA = pe.idprotA
                        LIMIT 1
                    ) AS DeptoExternoFlag,

                    COALESCE(
                        (SELECT GROUP_CONCAT(eRed.EspeNombreA SEPARATOR ', ')
                         FROM protocoloexpered_especies preRed
                         JOIN especiee eRed ON preRed.idespA = eRed.idespA
                         WHERE preRed.IdProtocoloExpRed = pr.IdProtocoloExpRed),
                        (SELECT GROUP_CONCAT(e.EspeNombreA SEPARATOR ', ') 
                         FROM protesper pre 
                         JOIN especiee e ON pre.idespA = e.idespA 
                         WHERE pre.idprotA = pe.idprotA),
                        pe.especie
                    ) as EspeciesList,
                    COALESCE(
                        (SELECT GROUP_CONCAT(eo.EspeNombreA SEPARATOR ', ') 
                         FROM protesper preo
                         JOIN especiee eo ON preo.idespA = eo.idespA
                         WHERE preo.idprotA = pe.idprotA),
                        pe.especie
                    ) as EspeciesOrigenList,

                    i_orig.NombreInst as InstitucionOrigen,

                    (SELECT COUNT(DISTINCT srCount.IdInstitucion)
                     FROM solicitudprotocolo srCount
                     WHERE srCount.idprotA = pe.idprotA
                       AND srCount.TipoPedido = 2
                       AND srCount.Aprobado = 1
                       AND srCount.IdInstitucion IS NOT NULL) as RedAprobadaCount,

                    (SELECT GROUP_CONCAT(DISTINCT iRed.NombreInst ORDER BY iRed.NombreInst SEPARATOR ' | ')
                     FROM solicitudprotocolo srNames
                     JOIN institucion iRed ON iRed.IdInstitucion = srNames.IdInstitucion
                     WHERE srNames.idprotA = pe.idprotA
                       AND srNames.TipoPedido = 2
                       AND srNames.Aprobado = 1
                       AND srNames.IdInstitucion IS NOT NULL) as RedAprobadaInstituciones,

                    CASE
                        WHEN pe.IdInstitucion = ? THEN NULL
                        WHEN pr.IdProtocoloExpRed IS NULL THEN 0
                        WHEN pr.IdUsrA IS NULL OR pr.iddeptoA IS NULL OR pr.idtipoprotocolo IS NULL OR pr.IdSeveridadTipo IS NULL THEN 0
                        WHEN (SELECT COUNT(*) FROM protocoloexpered_especies prs WHERE prs.IdProtocoloExpRed = pr.IdProtocoloExpRed) <= 0 THEN 0
                        ELSE 1
                    END as RedConfigCompleta,

                    CASE 
                        WHEN EXISTS (
                            SELECT 1 FROM solicitudprotocolo sp2
                            WHERE sp2.idprotA = pe.idprotA
                              AND sp2.TipoPedido = 2
                              AND sp2.Aprobado = 1
                              AND sp2.IdInstitucion = ?
                        ) THEN 'RED'
                        ELSE 'PROPIO'
                    END as TipoAprobacion,

                    CASE 
                        WHEN EXISTS (
                            SELECT 1 FROM solicitudprotocolo sp3
                            WHERE sp3.idprotA = pe.idprotA
                              AND sp3.TipoPedido = 1
                        ) THEN 1
                        ELSE 0
                    END as TieneSolicitudLocal,

                    (SELECT s4.idSolicitudProtocolo
                     FROM solicitudprotocolo s4
                     WHERE s4.idprotA = pe.idprotA
                       AND s4.TipoPedido = 1
                       AND s4.Aprobado = 1
                     ORDER BY s4.idSolicitudProtocolo DESC
                     LIMIT 1) as IdSolicitudLocalAprobada,

                    (SELECT COUNT(*) FROM protformr pfUso WHERE pfUso.idprotA = pe.idprotA) as FormulariosCount,
                    {$alojCountExpr}
                    (SELECT COUNT(*) FROM solicitudprotocolo srUso WHERE srUso.idprotA = pe.idprotA AND srUso.TipoPedido = 2) as RedSolicitudesCount

                FROM protocoloexpe pe
                LEFT JOIN personae p_src ON pe.IdUsrA = p_src.IdUsrA
                LEFT JOIN usuarioe u_src ON p_src.IdUsrA = u_src.IdUsrA
                LEFT JOIN protocoloexpered pr ON pr.idprotA = pe.idprotA AND pr.IdInstitucion = ?
                LEFT JOIN personae p ON p.IdUsrA = COALESCE(pr.IdUsrA, pe.IdUsrA)
                LEFT JOIN usuarioe u ON u.IdUsrA = COALESCE(pr.IdUsrA, pe.IdUsrA)
                LEFT JOIN tipoprotocolo tp ON pe.tipoprotocolo = tp.idtipoprotocolo
                LEFT JOIN tipoprotocolo tp_red ON pr.idtipoprotocolo = tp_red.idtipoprotocolo
                LEFT JOIN tiposeveridad ts ON pe.severidad = ts.IdSeveridadTipo
                LEFT JOIN tiposeveridad ts_red ON pr.IdSeveridadTipo = ts_red.IdSeveridadTipo
                LEFT JOIN institucion i_orig ON pe.IdInstitucion = i_orig.IdInstitucion

                WHERE (
                    -- Propios: manuales o solicitudes locales aprobadas
                    (
                        pe.IdInstitucion = ?
                        AND (
                            NOT EXISTS (
                                SELECT 1
                                FROM solicitudprotocolo spLocal
                                WHERE spLocal.idprotA = pe.idprotA
                                  AND spLocal.TipoPedido = 1
                            )
                            OR EXISTS (
                                SELECT 1
                                FROM solicitudprotocolo spLocalOk
                                WHERE spLocalOk.idprotA = pe.idprotA
                                  AND spLocalOk.TipoPedido = 1
                                  AND spLocalOk.Aprobado = 1
                            )
                        )
                    )
                    OR
                    -- Red: solo asignados a esta institución y con solicitud de red aprobada
                    (
                        EXISTS (
                            SELECT 1 FROM protinstr pi
                            WHERE pi.idprotA = pe.idprotA
                              AND pi.IdInstitucion = ?
                        )
                        AND pe.IdInstitucion <> ?
                        AND (
                            -- Manual en red (sin solicitudes de red registradas)
                            NOT EXISTS (
                                SELECT 1
                                FROM solicitudprotocolo spRedOwn
                                WHERE spRedOwn.idprotA = pe.idprotA
                                  AND spRedOwn.TipoPedido = 2
                            )
                            OR
                            -- Solicitud de red aprobada para esta institución
                            EXISTS (
                                SELECT 1
                                FROM solicitudprotocolo spRedOk
                                WHERE spRedOk.idprotA = pe.idprotA
                                  AND spRedOk.TipoPedido = 2
                                  AND spRedOk.IdInstitucion = ?
                                  AND spRedOk.Aprobado = 1
                            )
                        )
                    )
                    {$derivWhere}
                )
                ORDER BY pe.idprotA DESC";

        // Params base del SELECT/JOIN/WHERE (7 placeholders fijos):
        //  1) RedConfigCompleta CASE, 2) TipoAprobacion CASE, 3) JOIN protocoloexpered,
        //  4) WHERE propios, 5) WHERE red pi, 6) WHERE red pe<>, 7) WHERE red spRedOk.
        $params = [$instId, $instId, $instId, $instId, $instId, $instId, $instId];

        if ($hasDeriv) {
            // Placeholders del SELECT EsDerivadoEntrante (2) van primero por posición.
            array_unshift($params, $instId, $instId);
            // Placeholder de la rama WHERE de derivación entrante.
            $params[] = $instId;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        // El total es una suma exacta de dos valores ya devueltos. Evita
        // repetir el subquery SUM() una vez más por cada protocolo.
        foreach ($rows as &$row) {
            $row['AnimalesTotales'] = (int)($row['AnimalesComprometidos'] ?? 0)
                + (int)($row['SaldoAnimales'] ?? 0);
        }
        unset($row);
        return $rows;
    }

    public function getFormData($instId) {
        // Usuarios
        $sqlUsers = "SELECT u.IdUsrA,
                            COALESCE(p.ApellidoA, '') as ApellidoA,
                            COALESCE(p.NombreA, '') as NombreA,
                            u.UsrA
                     FROM usuarioe u
                     LEFT JOIN personae p ON p.IdUsrA = u.IdUsrA
                     WHERE u.IdInstitucion = ?
                     ORDER BY p.ApellidoA ASC, p.NombreA ASC, u.UsrA ASC";
        $stmtUser = $this->db->prepare($sqlUsers);
        $stmtUser->execute([$instId]);
        $users = $stmtUser->fetchAll(PDO::FETCH_ASSOC);

        // Deptos
        $sqlDeptos = "SELECT d.iddeptoA, d.NombreDeptoA, o.NombreOrganismoSimple as OrgName
                      FROM departamentoe d
                      LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo
                      WHERE d.IdInstitucion = ?
                      ORDER BY d.NombreDeptoA ASC";
        $stmtDepto = $this->db->prepare($sqlDeptos);
        $stmtDepto->execute([$instId]);
        $depts = $stmtDepto->fetchAll(PDO::FETCH_ASSOC);

        $stmtEsp = $this->db->prepare("SELECT idespA, EspeNombreA FROM especiee WHERE IdInstitucion = ?");
        $stmtEsp->execute([$instId]);
        $species = $stmtEsp->fetchAll(PDO::FETCH_ASSOC);

        $stmtSev = $this->db->query("SELECT IdSeveridadTipo, NombreSeveridad FROM tiposeveridad");
        $severities = $stmtSev->fetchAll(PDO::FETCH_ASSOC);

        $stmtTipos = $this->db->prepare("SELECT idtipoprotocolo, NombreTipoprotocolo FROM tipoprotocolo WHERE IdInstitucion = ?");
        $stmtTipos->execute([$instId]);
        $types = $stmtTipos->fetchAll(PDO::FETCH_ASSOC);

        $stmtInst = $this->db->prepare("SELECT otrosceuas, NombreCompletoInst, DependenciaInstitucion FROM institucion WHERE IdInstitucion = ?");
        $stmtInst->execute([$instId]);
        $instConfig = $stmtInst->fetch(PDO::FETCH_ASSOC);

        return [
            'users' => $users,
            'species' => $species,
            'severities' => $severities,
            'types' => $types,
            'depts' => $depts,
            'otrosceuas_enabled' => ($instConfig && $instConfig['otrosceuas'] != 2),
            'NombreCompletoInst' => $instConfig['NombreCompletoInst'] ?? 'Institución',
            'has_network' => !empty($instConfig['DependenciaInstitucion'])
        ];
    }

    public function getPendingRequestsCount($instId) {
        $sql = "SELECT COUNT(DISTINCT s.idSolicitudProtocolo) as count
                FROM solicitudprotocolo s
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                LEFT JOIN protinstr pi ON p.idprotA = pi.idprotA
                WHERE s.Aprobado = 3
                  AND (
                    (s.TipoPedido = 1 AND p.IdInstitucion = ?)
                    OR
                    (s.TipoPedido = 2 AND (
                        s.IdInstitucion = ?
                        OR (s.IdInstitucion IS NULL AND pi.IdInstitucion = ?)
                    ))
                  )";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId, $instId, $instId]);
        return $stmt->fetchColumn();
    }

    public function getProtocolSpecies($idprotA, $instId = null) {
        $idprotA = (int)$idprotA;
        $instId = (int)$instId;

        if ($idprotA <= 0) return [];

        if ($instId > 0) {
            $stmtOwner = $this->db->prepare("SELECT IdInstitucion FROM protocoloexpe WHERE idprotA = ? LIMIT 1");
            $stmtOwner->execute([$idprotA]);
            $ownerInst = (int)$stmtOwner->fetchColumn();

            if ($ownerInst > 0 && $ownerInst !== $instId) {
                $sqlRed = "SELECT e.idespA, e.EspeNombreA
                           FROM protocoloexpered pr
                           JOIN protocoloexpered_especies pre ON pre.IdProtocoloExpRed = pr.IdProtocoloExpRed
                           JOIN especiee e ON pre.idespA = e.idespA
                           WHERE pr.idprotA = ? AND pr.IdInstitucion = ?
                           ORDER BY e.EspeNombreA ASC";
                $stmtRed = $this->db->prepare($sqlRed);
                $stmtRed->execute([$idprotA, $instId]);
                return $stmtRed->fetchAll(PDO::FETCH_ASSOC);
            }
        }

        $sql = "SELECT e.idespA, e.EspeNombreA
                FROM protesper pe
                INNER JOIN especiee e ON pe.idespA = e.idespA
                WHERE pe.idprotA = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idprotA]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function ensureRedConfigForInstitution($idprotA, $instId) {
        $idprotA = (int)$idprotA;
        $instId = (int)$instId;
        if ($idprotA <= 0 || $instId <= 0) return;

        $stmtChk = $this->db->prepare("SELECT IdProtocoloExpRed
                                       FROM protocoloexpered
                                       WHERE idprotA = ? AND IdInstitucion = ?
                                       LIMIT 1");
        $stmtChk->execute([$idprotA, $instId]);
        $exists = (int)$stmtChk->fetchColumn();
        if ($exists > 0) return;

        $stmtSrc = $this->db->prepare("SELECT IdUsrA FROM protocoloexpe WHERE idprotA = ? LIMIT 1");
        $stmtSrc->execute([$idprotA]);
        $idUsrA = $stmtSrc->fetchColumn();
        $idUsrA = ($idUsrA !== false && $idUsrA !== null) ? (int)$idUsrA : null;

        $stmtIns = $this->db->prepare("INSERT INTO protocoloexpered
                                       (idprotA, IdInstitucion, IdUsrA, iddeptoA, idtipoprotocolo, IdSeveridadTipo, FechaCreado, FechaActualizado)
                                       VALUES (?, ?, ?, NULL, NULL, NULL, NOW(), NOW())");
        $stmtIns->execute([$idprotA, $instId, $idUsrA]);
    }

    public function saveRedInstitutionConfig($idprotA, $instId, array $data) {
        $idprotA = (int)$idprotA;
        $instId = (int)$instId;
        if ($idprotA <= 0 || $instId <= 0) {
            throw new Exception('Parámetros inválidos.');
        }

        $stmtAccess = $this->db->prepare("SELECT p.idprotA
                                          FROM protocoloexpe p
                                          INNER JOIN protinstr pi ON pi.idprotA = p.idprotA
                                          INNER JOIN solicitudprotocolo sr
                                              ON sr.idprotA = p.idprotA
                                             AND sr.TipoPedido = 2
                                             AND sr.Aprobado = 1
                                             AND sr.IdInstitucion = pi.IdInstitucion
                                          WHERE p.idprotA = ?
                                            AND p.IdInstitucion <> ?
                                            AND pi.IdInstitucion = ?
                                          LIMIT 1");
        $stmtAccess->execute([$idprotA, $instId, $instId]);
        if (!$stmtAccess->fetchColumn()) {
            throw new Exception('No autorizado para editar la configuración de red de este protocolo.');
        }

        $this->ensureRedConfigForInstitution($idprotA, $instId);

        $stmtGet = $this->db->prepare("SELECT IdProtocoloExpRed
                                       FROM protocoloexpered
                                       WHERE idprotA = ? AND IdInstitucion = ?
                                       LIMIT 1");
        $stmtGet->execute([$idprotA, $instId]);
        $idProtRed = (int)$stmtGet->fetchColumn();
        if ($idProtRed <= 0) {
            throw new Exception('No se pudo crear la configuración local de red.');
        }

        $idUsrA = isset($data['IdUsrA']) && $data['IdUsrA'] !== '' ? (int)$data['IdUsrA'] : null;
        $iddeptoA = isset($data['departamento']) && $data['departamento'] !== '' ? (int)$data['departamento'] : null;
        $idtipo = isset($data['tipoprotocolo']) && $data['tipoprotocolo'] !== '' ? (int)$data['tipoprotocolo'] : null;
        $idsev = isset($data['severidad']) && $data['severidad'] !== '' ? (int)$data['severidad'] : null;

        $stmtUpd = $this->db->prepare("UPDATE protocoloexpered
                                       SET IdUsrA = ?, iddeptoA = ?, idtipoprotocolo = ?, IdSeveridadTipo = ?, FechaActualizado = NOW()
                                       WHERE IdProtocoloExpRed = ?");
        $stmtUpd->execute([$idUsrA, $iddeptoA, $idtipo, $idsev, $idProtRed]);

        $this->db->prepare("DELETE FROM protocoloexpered_especies WHERE IdProtocoloExpRed = ?")->execute([$idProtRed]);

        if (isset($data['especies']) && is_array($data['especies'])) {
            $unique = [];
            foreach ($data['especies'] as $esp) {
                $eid = (int)$esp;
                if ($eid > 0) $unique[$eid] = true;
            }
            if (!empty($unique)) {
                $insEsp = $this->db->prepare("INSERT INTO protocoloexpered_especies (IdProtocoloExpRed, idespA) VALUES (?, ?)");
                foreach (array_keys($unique) as $eid) {
                    $insEsp->execute([$idProtRed, $eid]);
                }
            }
        }
    }

    public function getAttachmentsByProtocol($idprotA, $instId) {
        if ($this->isManualProtocolFromInstitution($idprotA, $instId)) {
            $sqlManual = "SELECT
                            a.IdProtocoloAdjunto as IdManualAdjuntoProtocolo,
                            a.nombre_original,
                            a.file_key,
                            a.tipoadjunto,
                            'manual' as source
                          FROM protocoloexpeadjuntos a
                          WHERE a.idprotA = ?
                          ORDER BY a.tipoadjunto ASC, a.IdProtocoloAdjunto ASC";
            $stmtManual = $this->db->prepare($sqlManual);
            $stmtManual->execute([(int)$idprotA]);
            return $stmtManual->fetchAll(PDO::FETCH_ASSOC);
        }

        $sql = "SELECT DISTINCT
                    a.Id_adjuntos_protocolos,
                    a.nombre_original,
                    a.file_key,
                    a.tipoadjunto,
                    'solicitud' as source
                FROM solicitudadjuntosprotocolos a
                JOIN solicitudprotocolo s ON a.IdSolicitudProtocolo = s.idSolicitudProtocolo
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                LEFT JOIN protinstr pi ON p.idprotA = pi.idprotA
                WHERE p.idprotA = ?
                  AND s.idSolicitudProtocolo = (
                    SELECT MAX(s2.idSolicitudProtocolo)
                    FROM solicitudprotocolo s2
                    WHERE s2.idprotA = p.idprotA
                      AND s2.TipoPedido = s.TipoPedido
                  )
                  AND (
                    (p.IdInstitucion = ? AND s.TipoPedido = 1 AND s.Aprobado = 1)
                    OR
                    (pi.IdInstitucion = ? AND p.IdInstitucion <> ? AND s.TipoPedido = 2 AND s.Aprobado = 1 AND s.IdInstitucion = ?)
                  )
                ORDER BY a.tipoadjunto ASC, a.Id_adjuntos_protocolos ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idprotA, $instId, $instId, $instId, $instId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getManualAttachmentById($attId, $instId) {
        $sql = "SELECT a.IdProtocoloAdjunto, a.idprotA, a.nombre_original, a.file_key
                FROM protocoloexpeadjuntos a
                JOIN protocoloexpe p ON p.idprotA = a.idprotA
                WHERE a.IdProtocoloAdjunto = ?
                  AND p.IdInstitucion = ?
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([(int)$attId, (int)$instId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        if ($this->hasLocalSolicitudByProtocol((int)$row['idprotA'])) return null;
        return $row;
    }

    public function deleteManualAttachment($attId, $instId) {
        $att = $this->getManualAttachmentById((int)$attId, (int)$instId);
        if (!$att) {
            throw new Exception('Adjunto manual no encontrado.');
        }

        $fileKey = trim((string)($att['file_key'] ?? ''));
        if ($fileKey !== '') {
            $b2 = new BackblazeB2('PROTOCOLOS');
            $b2->deleteFileByKey($fileKey);
        }

        $stmt = $this->db->prepare("DELETE FROM protocoloexpeadjuntos WHERE IdProtocoloAdjunto = ?");
        $stmt->execute([(int)$attId]);
        return true;
    }

    public function saveManualAttachments($idprotA, $instId, array $files): void {
        $idprotA = (int)$idprotA;
        $instId = (int)$instId;
        if ($idprotA <= 0 || $instId <= 0) return;

        $allowedSlots = ['adjunto1' => 1, 'adjunto2' => 2, 'adjunto3' => 3];
        $hasIncoming = false;
        foreach (array_keys($allowedSlots) as $slot) {
            if (isset($files[$slot]) && (int)($files[$slot]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $hasIncoming = true;
                break;
            }
        }
        if (!$hasIncoming) return;

        if (!$this->isManualProtocolFromInstitution($idprotA, $instId)) {
            throw new Exception('Los adjuntos solo se permiten en protocolos manuales sin solicitud.');
        }

        $b2 = new BackblazeB2('PROTOCOLOS');
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if (!$finfo) {
            throw new Exception('No se pudo validar tipo de archivo.');
        }

        try {
            foreach ($allowedSlots as $slotName => $tipoAdjunto) {
                if (!isset($files[$slotName])) continue;
                $file = $files[$slotName];
                $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) continue;
                if ($err !== UPLOAD_ERR_OK) {
                    throw new Exception('Error al subir archivo en ' . $slotName . '.');
                }

                $tmp = (string)($file['tmp_name'] ?? '');
                $origName = trim((string)($file['name'] ?? 'archivo.pdf'));
                $size = (int)($file['size'] ?? 0);
                $mime = (string)finfo_file($finfo, $tmp);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $badType = ($mime !== 'application/pdf' || $ext !== 'pdf');
                $badSize = ($size <= 0 || $size > (5 * 1024 * 1024));
                if ($badType && $badSize) {
                    throw new Exception('El adjunto debe ser PDF y no superar 5MB.');
                }
                if ($badType) {
                    throw new Exception('Solo se permiten archivos PDF en adjuntos de protocolo.');
                }
                if ($badSize) {
                    throw new Exception('Cada adjunto debe ser PDF y no superar 5MB.');
                }

                $safeBase = preg_replace('/[^\w\.\-]+/u', '_', $origName);
                if (!preg_match('/\.pdf$/i', $safeBase)) $safeBase .= '.pdf';
                if ($safeBase === '' || $safeBase === '.pdf') $safeBase = 'adjunto.pdf';

                $fileKey = 'protocolos/manuales/' . $instId . '/prot_' . $idprotA . '/tipo_' . $tipoAdjunto . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.pdf';

                $stmtPrev = $this->db->prepare("SELECT IdProtocoloAdjunto, file_key FROM protocoloexpeadjuntos WHERE idprotA = ? AND tipoadjunto = ? LIMIT 1");
                $stmtPrev->execute([$idprotA, $tipoAdjunto]);
                $prev = $stmtPrev->fetch(PDO::FETCH_ASSOC);
                $prevKey = trim((string)($prev['file_key'] ?? ''));

                $b2->uploadFile($tmp, $fileKey, 'application/pdf');

                if ($prev && !empty($prev['IdProtocoloAdjunto'])) {
                    $stmtUpd = $this->db->prepare("UPDATE protocoloexpeadjuntos
                                                   SET nombre_original = ?, file_key = ?, mime_type = 'application/pdf', size_bytes = ?, FechaActualizado = NOW()
                                                   WHERE IdProtocoloAdjunto = ?");
                    $stmtUpd->execute([$safeBase, $fileKey, $size, (int)$prev['IdProtocoloAdjunto']]);
                } else {
                    $stmtIns = $this->db->prepare("INSERT INTO protocoloexpeadjuntos
                                                   (idprotA, tipoadjunto, nombre_original, file_key, mime_type, size_bytes, FechaCreado, FechaActualizado)
                                                   VALUES (?, ?, ?, ?, 'application/pdf', ?, NOW(), NOW())");
                    $stmtIns->execute([$idprotA, $tipoAdjunto, $safeBase, $fileKey, $size]);
                }

                if ($prevKey !== '' && $prevKey !== $fileKey) {
                    $b2->deleteFileByKey($prevKey);
                }
            }
        } finally {
            finfo_close($finfo);
        }
    }

    public function getNetworkStatusByProtocol($idprotA, $instId, bool $incluirCupo = false) {
        $idprotA = (int)$idprotA;
        $instId = (int)$instId;
        if ($idprotA <= 0 || $instId <= 0) {
            throw new Exception('Parámetros inválidos.');
        }

        $stmtProt = $this->db->prepare("SELECT p.idprotA, p.IdInstitucion
                                        FROM protocoloexpe p
                                        LEFT JOIN protinstr pi ON pi.idprotA = p.idprotA
                                        WHERE p.idprotA = ?
                                          AND (p.IdInstitucion = ? OR pi.IdInstitucion = ?)
                                        LIMIT 1");
        $stmtProt->execute([$idprotA, $instId, $instId]);
        $prot = $stmtProt->fetch(PDO::FETCH_ASSOC);
        if (!$prot) {
            throw new Exception('No autorizado para ver estado de red de este protocolo.');
        }

        $ownerInstId = (int)$prot['IdInstitucion'];

        $stmtDep = $this->db->prepare("SELECT DependenciaInstitucion FROM institucion WHERE IdInstitucion = ? LIMIT 1");
        $stmtDep->execute([$instId]);
        $dep = $stmtDep->fetchColumn();
        if (!$dep) return [];

        $stmtInst = $this->db->prepare("SELECT IdInstitucion, NombreInst
                                        FROM institucion
                                        WHERE DependenciaInstitucion = ?
                                          AND Activo = 1
                                        ORDER BY CASE WHEN IdInstitucion = ? THEN 0 ELSE 1 END, NombreInst ASC");
        $stmtInst->execute([$dep, $instId]);
        $instituciones = $stmtInst->fetchAll(PDO::FETCH_ASSOC);

        $stmtLocal = $this->db->prepare("SELECT Aprobado
                                         FROM solicitudprotocolo
                                         WHERE idprotA = ? AND TipoPedido = 1
                                         ORDER BY IdSolicitudProtocolo DESC
                                         LIMIT 1");
        $stmtLocal->execute([$idprotA]);
        $localStatus = $stmtLocal->fetchColumn();
        $localStatus = ($localStatus === false || $localStatus === null) ? 1 : (int)$localStatus;

        $stmtReq = $this->db->prepare("SELECT IdInstitucion, Aprobado, IdSolicitudProtocolo
                                       FROM solicitudprotocolo
                                       WHERE idprotA = ? AND TipoPedido = 2 AND IdInstitucion IS NOT NULL
                                       ORDER BY IdSolicitudProtocolo DESC");
        $stmtReq->execute([$idprotA]);
        $reqRows = $stmtReq->fetchAll(PDO::FETCH_ASSOC);
        $mapByInst = [];
        foreach ($reqRows as $row) {
            $iid = (int)$row['IdInstitucion'];
            if ($iid <= 0 || isset($mapByInst[$iid])) continue;
            $mapByInst[$iid] = (int)$row['Aprobado'];
        }

        $stmtGlobal = $this->db->prepare("SELECT Aprobado
                                          FROM solicitudprotocolo
                                          WHERE idprotA = ? AND TipoPedido = 2 AND (IdInstitucion IS NULL OR IdInstitucion = 0)
                                          ORDER BY IdSolicitudProtocolo DESC
                                          LIMIT 1");
        $stmtGlobal->execute([$idprotA]);
        $globalStatus = $stmtGlobal->fetchColumn();
        $globalStatus = ($globalStatus === false || $globalStatus === null) ? null : (int)$globalStatus;

        $stmtTargets = $this->db->prepare("SELECT IdInstitucion FROM protinstr WHERE idprotA = ?");
        $stmtTargets->execute([$idprotA]);
        $targets = array_map('intval', $stmtTargets->fetchAll(PDO::FETCH_COLUMN));
        $targetMap = array_fill_keys($targets, true);

        // Solo cantidades por sede de la red ya autorizada, sin datos de terceros.
        $cupos = [];
        if ($incluirCupo) {
            $consulta = $this->db->prepare("SELECT f.IdInstitucion,
                       SUM(CASE WHEN f.estado = 'Entregado' THEN s.totalA ELSE 0 END) AS entregados,
                       SUM(s.totalA) AS comprometidos
                FROM protformr pf
                JOIN formularioe f ON f.idformA = pf.idformA
                JOIN sexoe s ON s.idformA = f.idformA
                WHERE pf.idprotA = ?
                  AND (f.estado IS NULL OR LOWER(TRIM(f.estado)) <> 'suspendido')
                GROUP BY f.IdInstitucion");
            $consulta->execute([$idprotA]);
            foreach ($consulta->fetchAll(PDO::FETCH_ASSOC) as $fila) {
                $entregados = (int)$fila['entregados'];
                $cupos[(int)$fila['IdInstitucion']] = [
                    'entregados' => $entregados,
                    'tramite' => max(0, (int)$fila['comprometidos'] - $entregados)
                ];
            }
        }

        $result = [];
        foreach ($instituciones as $inst) {
            $iid = (int)$inst['IdInstitucion'];
            $isOwner = ($iid === $ownerInstId);
            $status = 0;

            if ($isOwner) {
                $status = $localStatus;
            } elseif (isset($mapByInst[$iid])) {
                $status = (int)$mapByInst[$iid];
            } elseif (isset($targetMap[$iid]) && $globalStatus !== null) {
                $status = (int)$globalStatus;
            } else {
                $status = 0;
            }

            $result[] = [
                'IdInstitucion' => $iid,
                'NombreInst' => $inst['NombreInst'],
                'esPropietaria' => $isOwner ? 1 : 0,
                'cupoSede' => $incluirCupo && ($isOwner || isset($targetMap[$iid]))
                    ? ($cupos[$iid] ?? ['entregados' => 0, 'tramite' => 0]) : null,
                'estado' => $status
            ];
        }

        return $result;
    }

    public function getProtocolosValidos($instId) {
        // Trae los protocolos de la institución que NO estén rechazados (2) ni pendientes (3) en la tabla solicitud.
        // Si no existen en la tabla solicitud (LEFT JOIN es NULL), significa que fueron manuales y están aprobados.
        $pCols = $this->sqlSelectProtocoloexpeBasePrefixed('p');
        $sql = "
            SELECT {$pCols}, 
                   COALESCE(CONCAT(u.NombreA, ' ', u.ApellidoA), p.InvestigadorACargA) as InvestigadorACargA
            FROM protocoloexpe p
            LEFT JOIN personae u ON p.IdUsrA = u.IdUsrA
            LEFT JOIN solicitud s ON p.idprotA = s.idprotA
            WHERE p.IdInstitucion = ? 
            AND (s.id_solicitud IS NULL OR s.estado NOT IN (2, 3))
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Formularios, alojamientos y envíos de red ligados al protocolo. */
    private function getProtocolUsageCounts(int $idprotA): array {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM protformr WHERE idprotA = ?");
        $stmt->execute([$idprotA]);
        $forms = (int)$stmt->fetchColumn();

        $aloj = 0;
        if ($this->hasTable('alojamiento')) {
            $stmtA = $this->db->prepare("SELECT COUNT(*) FROM alojamiento WHERE idprotA = ?");
            $stmtA->execute([$idprotA]);
            $aloj = (int)$stmtA->fetchColumn();
        }

        $stmtR = $this->db->prepare("SELECT COUNT(*) FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 2");
        $stmtR->execute([$idprotA]);
        $red = (int)$stmtR->fetchColumn();

        return ['forms' => $forms, 'alojamientos' => $aloj, 'red' => $red];
    }

    public function deleteManualProtocol($idprotA, $instId, $userId, $plainPassword, $role) {
        $role = (int)$role;
        if (!in_array($role, [1, 2, 4], true)) {
            throw new Exception('No tienes permisos para borrar protocolos.');
        }
        if (trim((string)$plainPassword) === '') {
            throw new Exception('Debes ingresar tu contraseña para confirmar el borrado.');
        }

        $stmtOwn = $this->db->prepare("SELECT idprotA, tituloA, nprotA FROM protocoloexpe WHERE idprotA = ? AND IdInstitucion = ?");
        $stmtOwn->execute([$idprotA, $instId]);
        $prot = $stmtOwn->fetch(PDO::FETCH_ASSOC);
        if (!$prot) {
            throw new Exception('El protocolo no pertenece a esta institución o no existe.');
        }

        $stmtPwd = $this->db->prepare("SELECT password_secure FROM usuarioe WHERE IdUsrA = ? LIMIT 1");
        $stmtPwd->execute([$userId]);
        $hash = (string)$stmtPwd->fetchColumn();
        if ($hash === '' || !password_verify($plainPassword, $hash)) {
            throw new Exception('La contraseña ingresada no es válida.');
        }

        $usage = $this->getProtocolUsageCounts((int)$idprotA);
        if ($usage['forms'] > 0 || $usage['alojamientos'] > 0) {
            throw new Exception('No se puede eliminar: este protocolo tiene formularios o alojamientos asociados.');
        }

        // Los protocolos originados en una solicitud de investigador se rechazan;
        // no se deben borrar por la ruta reservada a altas manuales de administración.
        $checkRequest = $this->db->prepare(
            'SELECT 1 FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 1 LIMIT 1'
        );
        $checkRequest->execute([(int)$idprotA]);
        if ($checkRequest->fetchColumn()) {
            throw new Exception('Este protocolo fue solicitado por un usuario: utiliza Rechazar solicitud.');
        }

        $this->db->beginTransaction();
        try {
            // Si hubiese solicitudes con adjuntos colgantes para este protocolo, se limpian de B2.
            $stmtFiles = $this->db->prepare("SELECT a.file_key
                                             FROM solicitudadjuntosprotocolos a
                                             JOIN solicitudprotocolo s ON a.IdSolicitudProtocolo = s.idSolicitudProtocolo
                                             WHERE s.idprotA = ?");
            $stmtFiles->execute([$idprotA]);
            $fileRows = $stmtFiles->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($fileRows)) {
                $b2 = new BackblazeB2('PROTOCOLOS');
                foreach ($fileRows as $row) {
                    $key = trim((string)($row['file_key'] ?? ''));
                    if ($key !== '') {
                        $b2->deleteFileByKey($key);
                    }
                }
            }

            // Limpiar adjuntos manuales del protocolo (B2 + BD).
            $stmtManualFiles = $this->db->prepare("SELECT file_key FROM protocoloexpeadjuntos WHERE idprotA = ?");
            $stmtManualFiles->execute([$idprotA]);
            $manualRows = $stmtManualFiles->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($manualRows)) {
                $b2 = isset($b2) ? $b2 : new BackblazeB2('PROTOCOLOS');
                foreach ($manualRows as $row) {
                    $key = trim((string)($row['file_key'] ?? ''));
                    if ($key !== '') {
                        $b2->deleteFileByKey($key);
                    }
                }
                $this->db->prepare("DELETE FROM protocoloexpeadjuntos WHERE idprotA = ?")->execute([$idprotA]);
            }

            $stmtSolIds = $this->db->prepare("SELECT idSolicitudProtocolo FROM solicitudprotocolo WHERE idprotA = ?");
            $stmtSolIds->execute([$idprotA]);
            $solIds = array_map('intval', array_column($stmtSolIds->fetchAll(PDO::FETCH_ASSOC), 'idSolicitudProtocolo'));
            if (!empty($solIds)) {
                $ph = implode(',', array_fill(0, count($solIds), '?'));
                $stmtDelAdj = $this->db->prepare("DELETE FROM solicitudadjuntosprotocolos WHERE IdSolicitudProtocolo IN ($ph)");
                $stmtDelAdj->execute($solIds);
            }

            $this->db->prepare("DELETE FROM solicitudprotocolo WHERE idprotA = ?")->execute([$idprotA]);
            if ($this->hasTable('protocoloexpered')) {
                if ($this->hasTable('protocoloexpered_especies')) {
                    $this->db->prepare(
                        "DELETE pre FROM protocoloexpered_especies pre
                         INNER JOIN protocoloexpered pr ON pr.IdProtocoloExpRed = pre.IdProtocoloExpRed
                         WHERE pr.idprotA = ?"
                    )->execute([$idprotA]);
                }
                $this->db->prepare("DELETE FROM protocoloexpered WHERE idprotA = ?")->execute([$idprotA]);
            }
            $this->db->prepare("DELETE FROM protinstr WHERE idprotA = ?")->execute([$idprotA]);
            $this->db->prepare("DELETE FROM protesper WHERE idprotA = ?")->execute([$idprotA]);
            $this->db->prepare("DELETE FROM protdeptor WHERE idprotA = ?")->execute([$idprotA]);
            $this->db->prepare("DELETE FROM protocoloexpe WHERE idprotA = ? AND IdInstitucion = ?")->execute([$idprotA, $instId]);

            $this->db->commit();
            $nprot = trim((string)($prot['nprotA'] ?? ''));
            $titulo = trim((string)($prot['tituloA'] ?? ''));
            $label = trim(($nprot !== '' ? $nprot . ' — ' : '') . ($titulo !== '' ? $titulo : ('ID ' . $idprotA)));
            return ['deleted' => true, 'titulo' => $label, 'nprotA' => $nprot];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public function rejectApprovedSolicitudProtocol($idprotA, $instId, $reason) {
        $reason = trim((string)$reason);
        if ($reason === '') {
            throw new Exception('Debes escribir el motivo del rechazo.');
        }

        $sql = "SELECT s.idSolicitudProtocolo, s.idprotA, p.tituloA, i.NombreInst as InstName,
                       pers.EmailA as Email,
                       COALESCE(CONCAT(pers.NombreA, ' ', pers.ApellidoA), u.UsrA) as NombreUser,
                       COALESCE(NULLIF(TRIM(pers.idioma_preferido), ''), 'es') as lang
                FROM solicitudprotocolo s
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                LEFT JOIN institucion i ON p.IdInstitucion = i.IdInstitucion
                LEFT JOIN usuarioe u ON p.IdUsrA = u.IdUsrA
                LEFT JOIN personae pers ON p.IdUsrA = pers.IdUsrA
                WHERE s.idprotA = ?
                  AND p.IdInstitucion = ?
                  AND s.TipoPedido = 1
                  AND s.Aprobado IN (1, 3)
                ORDER BY s.idSolicitudProtocolo DESC
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idprotA, $instId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new Exception('No existe una solicitud local pendiente o aprobada para rechazar en este protocolo.');
        }

        // No rechazar una solicitud ya utilizada: los pedidos y alojamientos son
        // registros científicos/contables que deben conservar su protocolo.
        $usage = $this->getProtocolUsageCounts((int) $idprotA);
        if ($usage['forms'] > 0 || $usage['alojamientos'] > 0) {
            throw new Exception('No se puede rechazar: el protocolo tiene formularios o alojamientos vinculados en la red.');
        }

        // Al rechazar: mantener solicitud/protocolo, pero limpiar adjuntos (B2 + BD).
        $stmtAtt = $this->db->prepare("SELECT Id_adjuntos_protocolos, file_key
                                       FROM solicitudadjuntosprotocolos
                                       WHERE IdSolicitudProtocolo = ?");
        $stmtAtt->execute([(int)$row['idSolicitudProtocolo']]);
        $attachments = $stmtAtt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($attachments)) {
            $b2 = new BackblazeB2('PROTOCOLOS');
            foreach ($attachments as $att) {
                $key = trim((string)($att['file_key'] ?? ''));
                if ($key !== '') {
                    $b2->deleteFileByKey($key);
                }
            }
            $this->db->prepare("DELETE FROM solicitudadjuntosprotocolos WHERE IdSolicitudProtocolo = ?")
                ->execute([(int)$row['idSolicitudProtocolo']]);
        }

        $stmtUpd = $this->db->prepare("UPDATE solicitudprotocolo
                                       SET Aprobado = 2, DetalleAdm = ?, FechaAprobado = NOW()
                                       WHERE idSolicitudProtocolo = ?");
        $stmtUpd->execute([$reason, $row['idSolicitudProtocolo']]);

        return [
            'idSolicitud' => (int)$row['idSolicitudProtocolo'],
            'Email'       => $row['Email'] ?? '',
            'NombreUser'  => $row['NombreUser'] ?? '',
            'tituloA'     => $row['tituloA'] ?? '',
            'InstName'    => $row['InstName'] ?? 'Institución',
            'lang'        => $row['lang'] ?? 'es'
        ];
    }

    /**
     * Transmite un protocolo a instituciones de la red (admin origen).
     * Crea solicitudprotocolo TipoPedido=2, Aprobado=3 (pendiente) y registra en protinstr.
     */
    public function transmitToNetwork($idprotA, $instOrigen, array $targets)
    {
        $idprotA = (int)$idprotA;
        $instOrigen = (int)$instOrigen;
        if ($idprotA <= 0 || $instOrigen <= 0) {
            throw new Exception('Parámetros inválidos para transmisión.');
        }

        $stmt = $this->db->prepare("SELECT idprotA FROM protocoloexpe WHERE idprotA = ? AND IdInstitucion = ? LIMIT 1");
        $stmt->execute([$idprotA, $instOrigen]);
        if (!$stmt->fetchColumn()) {
            throw new Exception('El protocolo no pertenece a su institución o no existe.');
        }

        $targets = array_unique(array_filter(array_map('intval', $targets)));
        $targets = array_filter($targets, fn($t) => $t > 0 && $t !== $instOrigen);
        if (empty($targets)) {
            throw new Exception('Debe seleccionar al menos una institución destino distinta a la actual.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare("UPDATE protocoloexpe SET variasInst = 2 WHERE idprotA = ?")->execute([$idprotA]);

            $insTarget = $this->db->prepare("INSERT INTO protinstr (idprotA, IdInstitucion) VALUES (?, ?)");
            $chkTarget = $this->db->prepare("SELECT COUNT(*) FROM protinstr WHERE idprotA = ? AND IdInstitucion = ?");
            $insReq = $this->db->prepare("INSERT INTO solicitudprotocolo (idprotA, Aprobado, TipoPedido, IdInstitucion) VALUES (?, 3, 2, ?)");
            $chkPending = $this->db->prepare("SELECT COUNT(*) FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 2 AND IdInstitucion = ? AND Aprobado = 3");

            foreach ($targets as $t) {
                $chkTarget->execute([$idprotA, $t]);
                if ((int)$chkTarget->fetchColumn() === 0) {
                    $insTarget->execute([$idprotA, $t]);
                }
                $chkPending->execute([$idprotA, $t]);
                if ((int)$chkPending->fetchColumn() === 0) {
                    $insReq->execute([$idprotA, $t]);
                }
            }

            Auditoria::log($this->db, 'NETWORK_TRANSMIT', 'protinstr', "Admin transmitió protocolo ID: {$idprotA} a instituciones de red");
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}