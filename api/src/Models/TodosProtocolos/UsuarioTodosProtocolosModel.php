<?php
namespace App\Models\TodosProtocolos;

use PDO;
use Exception;
use App\Utils\BackblazeB2;
use App\Utils\Auditoria;

class UsuarioTodosProtocolosModel {
    private $db;

    public function __construct($db) { $this->db = $db; }

    // --- CONFIGURACIÓN ---
    public function getConfig($instId) {
        $stmtI = $this->db->prepare("SELECT DependenciaInstitucion, NombreCompletoInst FROM institucion WHERE IdInstitucion = ?");
        $stmtI->execute([$instId]);
        $instData = $stmtI->fetch(PDO::FETCH_ASSOC);
        $dep = $instData['DependenciaInstitucion'] ?? null;

        $depts = $this->db->prepare("SELECT iddeptoA, NombreDeptoA FROM departamentoe WHERE IdInstitucion = ? ORDER BY NombreDeptoA"); 
        $depts->execute([$instId]);
        
        $types = $this->db->prepare("SELECT idtipoprotocolo, NombreTipoprotocolo FROM tipoprotocolo WHERE IdInstitucion = ? ORDER BY NombreTipoprotocolo");
        $types->execute([$instId]);

        $sev = $this->db->prepare("SELECT IdSeveridadTipo, NombreSeveridad FROM tiposeveridad WHERE IdInstitucion = ?"); 
        $sev->execute([$instId]);
        
        $esp = $this->db->prepare("SELECT idespA, EspeNombreA FROM especiee WHERE IdInstitucion = ?"); 
        $esp->execute([$instId]);

        $netInsts = [];
        if(!empty($dep)) {
            $stmtN = $this->db->prepare("SELECT IdInstitucion, NombreInst FROM institucion WHERE DependenciaInstitucion = ? AND IdInstitucion != ? AND Activo = 1");
            $stmtN->execute([$dep, $instId]);
            $netInsts = $stmtN->fetchAll(PDO::FETCH_ASSOC);
        }

        return [
            'depts' => $depts->fetchAll(PDO::FETCH_ASSOC),
            'types' => $types->fetchAll(PDO::FETCH_ASSOC),
            'severities' => $sev->fetchAll(PDO::FETCH_ASSOC),
            'species' => $esp->fetchAll(PDO::FETCH_ASSOC),
            'has_network' => (!empty($dep) && count($netInsts) > 0),
            'network_institutions' => $netInsts,
            'NombreCompletoInst' => $instData['NombreCompletoInst']
        ];
    }

    /**
     * Al menos un protocolo del usuario titular aprobado y vigente (coherente con el modal de ayuda en formularios).
     */
    public function userHasApprovedVigentProtocol($userId) {
        $uid = (int)$userId;
        if ($uid <= 0) {
            return false;
        }
        $sql = "SELECT 1 AS ok
                FROM protocoloexpe p
                LEFT JOIN solicitudprotocolo sp ON sp.idSolicitudProtocolo = (
                    SELECT MAX(s1.idSolicitudProtocolo)
                    FROM solicitudprotocolo s1
                    WHERE s1.idprotA = p.idprotA
                      AND s1.TipoPedido = 1
                )
                WHERE p.IdUsrA = ?
                  AND (CASE WHEN sp.idSolicitudProtocolo IS NULL THEN 1 ELSE sp.Aprobado END) = 1
                  AND (
                     p.FechaFinProtA IS NULL
                     OR TRIM(p.FechaFinProtA) = ''
                     OR p.FechaFinProtA = '0000-00-00'
                     OR DATE(p.FechaFinProtA) >= CURDATE()
                  )
                LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$uid]);
        return (bool)$stmt->fetchColumn();
    }

    // --- QUERY BASE ---
    private function getCommonFields() {
        return "p.idprotA, p.nprotA, p.tituloA, p.InvestigadorACargA, p.FechaIniProtA as FechaInicio, p.FechaFinProtA as Vencimiento, 
                p.variasInst, p.protocoloexpe as IsExterno, p.CantidadAniA, p.IdUsrA, p.departamento as IdDepto,
                p.IdInstitucion,
                i_orig.InstCorreo as ProtocoloInstCorreo, i_orig.InstContacto as ProtocoloInstContacto,
                t.NombreTipoprotocolo as TipoNombre,
                COALESCE(CONCAT(pers.NombreA, ' ', pers.ApellidoA), u.UsrA, CONCAT('ID: ', p.IdUsrA)) as ResponsableName,
                i_orig.NombreCompletoInst as Origen, i_orig.NombreInst as InstitucionOrigen,
                
                (SELECT COALESCE(SUM(s.totalA), 0)
                 FROM protformr pf
                 JOIN formularioe f ON pf.idformA = f.idformA
                 JOIN sexoe s ON f.idformA = s.idformA
                 WHERE pf.idprotA = p.idprotA
                   AND f.estado = 'Entregado') as AnimalesUsados,
                
                (SELECT CONCAT(d.NombreDeptoA, IF(o.NombreOrganismoSimple IS NOT NULL, CONCAT(' - [', o.NombreOrganismoSimple, ']'), '')) FROM protdeptor pd JOIN departamentoe d ON pd.iddeptoA = d.iddeptoA LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo WHERE pd.idprotA = p.idprotA LIMIT 1) as DeptoFormat";
    }

    // Solo listas previamente autorizadas (propios y locales), nunca el catálogo de red.
    private function conCupoPorSede(array $rows): array {
        $ids = array_unique(array_map('intval', array_column($rows, 'idprotA')));
        $porProtocolo = [];
        foreach (array_chunk($ids, 500) as $grupo) {
            $marcas = implode(',', array_fill(0, count($grupo), '?'));
            $stmt = $this->db->prepare("SELECT pf.idprotA, i.NombreInst,
                       SUM(CASE WHEN f.estado = 'Entregado' THEN s.totalA ELSE 0 END) AS entregados,
                       SUM(s.totalA) AS comprometidos
                FROM protformr pf
                JOIN formularioe f ON f.idformA = pf.idformA
                JOIN sexoe s ON s.idformA = f.idformA
                LEFT JOIN institucion i ON i.IdInstitucion = f.IdInstitucion
                WHERE pf.idprotA IN ($marcas)
                  AND (f.estado IS NULL OR LOWER(TRIM(f.estado)) <> 'suspendido')
                GROUP BY pf.idprotA, f.IdInstitucion, i.NombreInst
                HAVING SUM(s.totalA) > 0
                ORDER BY pf.idprotA, i.NombreInst");
            $stmt->execute($grupo);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $porProtocolo[(int)$r['idprotA']][] = [
                    'sede' => $r['NombreInst'] ?: 'Sin sede',
                    'entregados' => (int)$r['entregados'],
                    'tramite' => max(0, (int)$r['comprometidos'] - (int)$r['entregados'])
                ];
            }
        }
        foreach ($rows as &$row) {
            $row['CupoPorSede'] = $porProtocolo[(int)$row['idprotA']] ?? [];
        }
        unset($row);
        return $rows;
    }

    // 1. MIS PROTOCOLOS (muestra todos los protocolos del usuario, sin filtrar por estado)
    public function getMyProtocols($instId, $userId) {
        $fields = $this->getCommonFields();
        $sql = "SELECT $fields, 
                       -- MANUALES: Si no hay solicitud, es Aprobado (1)
                       CASE 
                           WHEN sp.idSolicitudProtocolo IS NULL THEN 1 
                           ELSE sp.Aprobado 
                       END as Aprobado,
                       
                       sp.DetalleAdm,
                       sp.idSolicitudProtocolo as IdSolicitudProtocoloLocal,
                       sr.Aprobado as AprobadoRed,
                       
                       CASE 
                           WHEN p.variasInst = 2 OR (SELECT COUNT(*) FROM protinstr pi WHERE pi.idprotA = p.idprotA) > 0 THEN 'RED' 
                           ELSE 'PROPIA' 
                       END as OrigenCalculado

                FROM protocoloexpe p
                LEFT JOIN tipoprotocolo t ON p.tipoprotocolo = t.idtipoprotocolo
                LEFT JOIN personae pers ON p.IdUsrA = pers.IdUsrA
                LEFT JOIN usuarioe u ON p.IdUsrA = u.IdUsrA
                LEFT JOIN institucion i_orig ON p.IdInstitucion = i_orig.IdInstitucion
                
                -- JOIN última Solicitud Local (evita tomar estados viejos)
                LEFT JOIN solicitudprotocolo sp 
                  ON sp.idSolicitudProtocolo = (
                      SELECT MAX(s1.idSolicitudProtocolo)
                      FROM solicitudprotocolo s1
                      WHERE s1.idprotA = p.idprotA
                        AND s1.TipoPedido = 1
                  )
                -- JOIN última Solicitud Red
                LEFT JOIN solicitudprotocolo sr 
                  ON sr.idSolicitudProtocolo = (
                      SELECT MAX(s2.idSolicitudProtocolo)
                      FROM solicitudprotocolo s2
                      WHERE s2.idprotA = p.idprotA
                        AND s2.TipoPedido = 2
                  )
                
                WHERE p.IdUsrA = ?
                ORDER BY p.idprotA DESC";
        
        $stmt = $this->db->prepare($sql);
        // Solo pasamos userId, ya no instId
        $stmt->execute([$userId]);
        return $this->conCupoPorSede($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // 2. INSTITUCIÓN ACTUAL
    public function getLocalProtocols($instId) {
        $fields = $this->getCommonFields();
        
        // A) PROPIOS
        $sqlA = "SELECT $fields, 'PROPIA' as OrigenCalculado, 1 as Aprobado
                 FROM protocoloexpe p
                 LEFT JOIN tipoprotocolo t ON p.tipoprotocolo = t.idtipoprotocolo
                 LEFT JOIN personae pers ON p.IdUsrA = pers.IdUsrA
                 LEFT JOIN usuarioe u ON p.IdUsrA = u.IdUsrA
                 LEFT JOIN institucion i_orig ON p.IdInstitucion = i_orig.IdInstitucion
                 LEFT JOIN solicitudprotocolo sp ON p.idprotA = sp.idprotA AND sp.TipoPedido = 1
                 WHERE p.IdInstitucion = ? 
                 AND (sp.idSolicitudProtocolo IS NULL OR sp.Aprobado = 1)";

        // B) RED
        $sqlB = "SELECT $fields, 'RED' as OrigenCalculado, 1 as Aprobado
                 FROM protinstr pi
                 JOIN protocoloexpe p ON pi.idprotA = p.idprotA
                 LEFT JOIN tipoprotocolo t ON p.tipoprotocolo = t.idtipoprotocolo
                 LEFT JOIN personae pers ON p.IdUsrA = pers.IdUsrA
                 LEFT JOIN usuarioe u ON p.IdUsrA = u.IdUsrA
                 LEFT JOIN institucion i_orig ON p.IdInstitucion = i_orig.IdInstitucion
                 WHERE pi.IdInstitucion = ? 
                 AND EXISTS (SELECT 1 FROM solicitudprotocolo s WHERE s.idprotA = p.idprotA AND s.TipoPedido = 2 AND s.Aprobado = 1 AND s.IdInstitucion = ?)
                 AND (p.FechaFinProtA IS NULL OR p.FechaFinProtA >= CURDATE())";

        $sql = "($sqlA) UNION ($sqlB) ORDER BY idprotA DESC";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId, $instId, $instId]);
        return $this->conCupoPorSede($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // 3. RED GLOBAL
    public function getNetworkProtocols($instId) {
        $d = $this->db->prepare("SELECT DependenciaInstitucion FROM institucion WHERE IdInstitucion = ?");
        $d->execute([$instId]); $dep = $d->fetchColumn();
        if (!$dep) return [];

        $fields = $this->getCommonFields();
        $sql = "SELECT $fields, 'RED' as OrigenCalculado, 1 as Aprobado
                FROM protocoloexpe p
                JOIN institucion i_orig ON p.IdInstitucion = i_orig.IdInstitucion
                LEFT JOIN tipoprotocolo t ON p.tipoprotocolo = t.idtipoprotocolo
                LEFT JOIN personae pers ON p.IdUsrA = pers.IdUsrA
                LEFT JOIN usuarioe u ON p.IdUsrA = u.IdUsrA
                LEFT JOIN solicitudprotocolo sp_orig ON p.idprotA = sp_orig.idprotA AND sp_orig.TipoPedido = 1
                WHERE i_orig.DependenciaInstitucion = ? AND p.IdInstitucion != ? 
                AND (sp_orig.Aprobado = 1 OR sp_orig.idSolicitudProtocolo IS NULL)
                AND NOT EXISTS (
                    SELECT 1
                    FROM solicitudprotocolo s_red
                    WHERE s_red.idprotA = p.idprotA
                      AND s_red.TipoPedido = 2
                      AND s_red.IdInstitucion = ?
                      AND s_red.Aprobado = 1
                )
                AND (p.FechaFinProtA IS NULL OR p.FechaFinProtA >= CURDATE())
                ORDER BY p.idprotA DESC";
        $stmt = $this->db->prepare($sql); $stmt->execute([$dep, $instId, $instId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ESCRITURA
    public function getProtocolSpecies($id, int $userId, int $instId): array {
        $id = (int)$id;
        if ($id <= 0 || $userId <= 0 || $instId <= 0) {
            throw new \InvalidArgumentException('Datos de protocolo o sesión inválidos.');
        }

        // Mis protocolos y protocolos locales son visibles. Los protocolos externos
        // solo pueden consultarse cuando fueron aprobados explícitamente para la red.
        $sql = "SELECT e.idespA, e.EspeNombreA
                FROM protesper pe
                INNER JOIN especiee e ON e.idespA = pe.idespA
                INNER JOIN protocoloexpe p ON p.idprotA = pe.idprotA
                WHERE pe.idprotA = ?
                  AND (
                    p.IdUsrA = ?
                    OR p.IdInstitucion = ?
                    OR EXISTS (
                        SELECT 1 FROM protinstr pi
                        JOIN solicitudprotocolo s
                          ON s.idprotA = pi.idprotA
                         AND s.TipoPedido = 2
                         AND s.Aprobado = 1
                         AND s.IdInstitucion = pi.IdInstitucion
                        WHERE pi.idprotA = p.idprotA
                          AND pi.IdInstitucion = ?
                    )
                  )";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id, $userId, $instId, $instId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    
    private function normalizeProtocolDates(array $d): array {
        $rawIni = isset($d['FechaIniProtA']) ? trim($d['FechaIniProtA']) : '';
        $rawFin = isset($d['FechaFinProtA']) ? trim($d['FechaFinProtA']) : '';

        $ini = $rawIni === '' ? null : $rawIni;
        $fin = $rawFin === '' ? null : $rawFin;

        foreach (['inicio' => $ini, 'vencimiento' => $fin] as $label => $val) {
            if ($val !== null) {
                $dt = \DateTime::createFromFormat('Y-m-d', $val);
                if (!$dt || $dt->format('Y-m-d') !== $val) {
                    throw new Exception("La fecha de {$label} del protocolo no es válida.");
                }
            }
        }

        if ($ini !== null && $fin !== null && $fin < $ini) {
            throw new Exception("La fecha de vencimiento del protocolo no puede ser anterior a la fecha de inicio.");
        }

        return [$ini, $fin];
    }

    public function createInternal($d, $u, $files = null) {
        $this->db->beginTransaction();
        try {
            [$ini, $fin] = $this->normalizeProtocolDates($d);
            $s=$this->db->prepare("INSERT INTO protocoloexpe (tituloA,nprotA,InvestigadorACargA,departamento,tipoprotocolo,CantidadAniA,severidad,FechaIniProtA,FechaFinProtA,IdInstitucion,IdUsrA,variasInst,protocoloexpe) VALUES (?,?,?,?,?,?,?,?,?,?,?,1,0)");
            $s->execute([$d['tituloA'],$d['nprotA'],$d['InvestigadorACargA'],$d['departamento'],$d['tipoprotocolo'],$d['CantidadAniA'],$d['severidad'],$ini,$fin,$d['IdInstitucion'],$u]);
            $p=$this->db->lastInsertId();
            
            if(isset($d['especies'])&&is_array($d['especies'])){
                $e=$this->db->prepare("INSERT INTO protesper (idprotA,idespA) VALUES (?,?)");
                foreach($d['especies'] as $esp) if($esp) $e->execute([$p,$esp]);
            }
            
            $stmtSol = $this->db->prepare("INSERT INTO solicitudprotocolo (idprotA,Aprobado,TipoPedido) VALUES (?,3,1)");
            $stmtSol->execute([$p]);
            $idSolicitud = (int)$this->db->lastInsertId();

            if ($files && is_array($files)) {
                $b2 = new BackblazeB2('PROTOCOLOS');
                $stmtAdj = $this->db->prepare("INSERT INTO solicitudadjuntosprotocolos (nombre_original,file_key,IdSolicitudProtocolo,tipoadjunto) VALUES (?,?,?,?)");

                for ($i = 1; $i <= 3; $i++) {
                    $field = 'adjunto' . $i;
                    if (!isset($files[$field])) continue;
                    $f = $files[$field];
                    if (!is_array($f) || !isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) continue;
                    if (empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) continue;

                    $original = $f['name'] ?? ('archivo_' . $i);
                    $mime     = !empty($f['type']) ? $f['type'] : 'application/octet-stream';
                    $size     = isset($f['size']) ? (int)$f['size'] : 0;
                    $ext      = strtolower(pathinfo($original, PATHINFO_EXTENSION));

                    $badType = ($ext !== 'pdf');
                    $badSize = ($size <= 0 || $size > (5 * 1024 * 1024));
                    if ($badType && $badSize) {
                        throw new Exception('El adjunto debe ser PDF y no superar 5 MB.');
                    }
                    if ($badType) {
                        throw new Exception('Solo se aceptan archivos PDF como adjuntos de protocolo.');
                    }
                    if ($badSize) {
                        throw new Exception('Cada archivo adjunto debe pesar como máximo 5 MB.');
                    }
                    $safeName = preg_replace('/[^\w\.\-]+/u', '_', $original);
                    if ($safeName === '' || $safeName === null) {
                        $safeName = 'adjunto_' . $i;
                    }

                    $fileKey = 'solicitudes_protocolo/' . $idSolicitud . '/' . $i . '_' . $safeName;

                    $b2->uploadFile($f['tmp_name'], $fileKey, $mime);

                    $stmtAdj->execute([
                        $original,
                        $fileKey,
                        $idSolicitud,
                        $i
                    ]);
                }
            }
            
            Auditoria::log($this->db, 'INSERT', 'protocoloexpe', "Usuario solicitó nuevo protocolo: " . $d['nprotA']);
            $this->db->commit();
            return $idSolicitud;
        } catch(Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }   
    
    public function updateInternal($d, int $userId, int $instId, $files = null) {
        $id = isset($d['idprotA']) ? (int) $d['idprotA'] : 0;
        if ($id <= 0 || $userId <= 0 || $instId <= 0) {
            throw new \InvalidArgumentException('Protocolo, usuario o institución inválidos.');
        }

        $this->db->beginTransaction();
        try {
            // Bloqueo de fila y comprobación de titularidad ANTES de cualquier UPDATE/DELETE.
            // Nunca usar IdUsrA ni IdInstitucion enviados por el navegador.
            $owner = $this->db->prepare(
                'SELECT idprotA FROM protocoloexpe
                 WHERE idprotA = ? AND IdUsrA = ? AND IdInstitucion = ?
                 LIMIT 1 FOR UPDATE'
            );
            $owner->execute([$id, $userId, $instId]);
            if (!$owner->fetchColumn()) {
                throw new \DomainException('No tiene permiso para modificar este protocolo.');
            }

            [$ini, $fin] = $this->normalizeProtocolDates($d);
            $this->db->prepare("UPDATE protocoloexpe SET tituloA=?,nprotA=?,InvestigadorACargA=?,departamento=?,tipoprotocolo=?,CantidadAniA=?,severidad=?,FechaIniProtA=?,FechaFinProtA=? WHERE idprotA=?")->execute([$d['tituloA'],$d['nprotA'],$d['InvestigadorACargA'],$d['departamento'],$d['tipoprotocolo'],$d['CantidadAniA'],$d['severidad'],$ini,$fin,$id]);
            $this->db->prepare("DELETE FROM protesper WHERE idprotA=?")->execute([$id]);
            
            if(isset($d['especies'])&&is_array($d['especies'])){
                $e=$this->db->prepare("INSERT INTO protesper (idprotA,idespA) VALUES (?,?)");
                foreach($d['especies'] as $esp) if($esp) $e->execute([$id,$esp]);
            }
            // Reenviar a revisión (última solicitud local)
            $stmtLastSol = $this->db->prepare("SELECT idSolicitudProtocolo FROM solicitudprotocolo WHERE idprotA=? AND TipoPedido=1 ORDER BY idSolicitudProtocolo DESC LIMIT 1");
            $stmtLastSol->execute([$id]);
            $idSolicitud = (int)$stmtLastSol->fetchColumn();
            if ($idSolicitud > 0) {
                $this->db->prepare("UPDATE solicitudprotocolo SET Aprobado=3,DetalleAdm=NULL WHERE idSolicitudProtocolo=?")->execute([$idSolicitud]);
            } else {
                $this->db->prepare("INSERT INTO solicitudprotocolo (idprotA,Aprobado,TipoPedido) VALUES (?,3,1)")->execute([$id]);
                $idSolicitud = (int)$this->db->lastInsertId();
            }

            // Procesar adjuntos nuevos (si existen) y asociarlos a la solicitud reenviada.
            if ($idSolicitud > 0 && $files && is_array($files)) {
                $b2 = new BackblazeB2('PROTOCOLOS');
                $stmtAdj = $this->db->prepare("INSERT INTO solicitudadjuntosprotocolos (nombre_original,file_key,IdSolicitudProtocolo,tipoadjunto) VALUES (?,?,?,?)");

                for ($i = 1; $i <= 3; $i++) {
                    $field = 'adjunto' . $i;
                    if (!isset($files[$field])) continue;
                    $f = $files[$field];
                    if (!is_array($f) || !isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) continue;
                    if (empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) continue;

                    $original = $f['name'] ?? ('archivo_' . $i);
                    $mime     = !empty($f['type']) ? $f['type'] : 'application/octet-stream';
                    $size     = isset($f['size']) ? (int)$f['size'] : 0;
                    $ext      = strtolower(pathinfo($original, PATHINFO_EXTENSION));

                    $badType = ($ext !== 'pdf');
                    $badSize = ($size <= 0 || $size > (5 * 1024 * 1024));
                    if ($badType && $badSize) {
                        throw new Exception('El adjunto debe ser PDF y no superar 5 MB.');
                    }
                    if ($badType) {
                        throw new Exception('Solo se aceptan archivos PDF como adjuntos de protocolo.');
                    }
                    if ($badSize) {
                        throw new Exception('Cada archivo adjunto debe pesar como máximo 5 MB.');
                    }

                    $safeName = preg_replace('/[^\w\.\-]+/u', '_', $original);
                    if ($safeName === '' || $safeName === null) {
                        $safeName = 'adjunto_' . $i;
                    }

                    $fileKey = 'solicitudes_protocolo/' . $idSolicitud . '/' . time() . '_' . $i . '_' . $safeName;
                    $b2->uploadFile($f['tmp_name'], $fileKey, $mime);

                    $stmtAdj->execute([
                        $original,
                        $fileKey,
                        $idSolicitud,
                        $i
                    ]);
                }
            }
            
            Auditoria::log($this->db, 'UPDATE', 'protocoloexpe', "Usuario corrigió el protocolo ID: $id y se envió a revisión.");
            $this->db->commit();
        } catch(Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    } 
    
    public function getNetworkTargets($instId){$s=$this->db->prepare("SELECT DependenciaInstitucion FROM institucion WHERE IdInstitucion=?");$s->execute([$instId]);$r=$s->fetchColumn();if(!$r)return[];$s=$this->db->prepare("SELECT IdInstitucion,NombreInst FROM institucion WHERE DependenciaInstitucion=? AND IdInstitucion!=? AND Activo=1 ORDER BY NombreInst ASC");$s->execute([$r,$instId]);return $s->fetchAll(PDO::FETCH_ASSOC);}
     public function createNetworkRequest($d) {
        $this->db->beginTransaction();
        try {
            $p = isset($d['idprotA']) ? (int)$d['idprotA'] : 0;
            if ($p <= 0) {
                throw new Exception('ID de protocolo inválido para solicitud de red.');
            }

            $targets = [];
            if (!empty($d['targets']) && is_array($d['targets'])) {
                foreach ($d['targets'] as $t) {
                    $tid = (int)$t;
                    if ($tid > 0) $targets[$tid] = true;
                }
            }
            $targets = array_keys($targets);
            if (empty($targets)) {
                throw new Exception('Debe seleccionar al menos una institución destino.');
            }

            $this->db->prepare("UPDATE protocoloexpe SET variasInst=2 WHERE idprotA=?")->execute([$p]);

            $insTarget = $this->db->prepare("INSERT INTO protinstr (idprotA,IdInstitucion) VALUES (?,?)");
            $chkTarget = $this->db->prepare("SELECT COUNT(*) FROM protinstr WHERE idprotA=? AND IdInstitucion=?");
            $insReq = $this->db->prepare("INSERT INTO solicitudprotocolo (idprotA,Aprobado,TipoPedido,IdInstitucion) VALUES (?,3,2,?)");
            $chkPending = $this->db->prepare("SELECT COUNT(*) FROM solicitudprotocolo WHERE idprotA=? AND TipoPedido=2 AND IdInstitucion=? AND Aprobado=3");

            foreach ($targets as $t) {
                $chkTarget->execute([$p, $t]);
                if ((int)$chkTarget->fetchColumn() === 0) {
                    $insTarget->execute([$p, $t]);
                }

                // Evita duplicar solicitudes pendientes para el mismo destino.
                $chkPending->execute([$p, $t]);
                if ((int)$chkPending->fetchColumn() === 0) {
                    $insReq->execute([$p, $t]);
                }
            }
            
            Auditoria::log($this->db, 'NETWORK_REQ', 'protinstr', "Se solicitó compartir a la Red el protocolo ID: $p");
            $this->db->commit();
        } catch(Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getNetworkStatusByProtocol($idprotA, $instId, $userId) {
        $stmtOwn = $this->db->prepare("SELECT idprotA FROM protocoloexpe WHERE idprotA = ? AND IdUsrA = ? LIMIT 1");
        $stmtOwn->execute([$idprotA, $userId]);
        if (!$stmtOwn->fetchColumn()) {
            throw new Exception('No autorizado para consultar este protocolo.');
        }

        $stmtDep = $this->db->prepare("SELECT DependenciaInstitucion FROM institucion WHERE IdInstitucion = ?");
        $stmtDep->execute([$instId]);
        $dep = $stmtDep->fetchColumn();

        if (!$dep) return [];

        $stmtInst = $this->db->prepare("SELECT IdInstitucion, NombreInst FROM institucion WHERE DependenciaInstitucion = ? AND Activo = 1 ORDER BY CASE WHEN IdInstitucion = ? THEN 0 ELSE 1 END, NombreInst ASC");
        $stmtInst->execute([$dep, $instId]);
        $instituciones = $stmtInst->fetchAll(PDO::FETCH_ASSOC);

        $stmtLocal = $this->db->prepare("SELECT Aprobado FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 1 ORDER BY IdSolicitudProtocolo DESC LIMIT 1");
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

        $stmtGlobal = $this->db->prepare("SELECT Aprobado FROM solicitudprotocolo WHERE idprotA = ? AND TipoPedido = 2 AND (IdInstitucion IS NULL OR IdInstitucion = 0) ORDER BY IdSolicitudProtocolo DESC LIMIT 1");
        $stmtGlobal->execute([$idprotA]);
        $globalStatus = $stmtGlobal->fetchColumn();
        $globalStatus = ($globalStatus === false || $globalStatus === null) ? null : (int)$globalStatus;

        $stmtTargets = $this->db->prepare("SELECT IdInstitucion FROM protinstr WHERE idprotA = ?");
        $stmtTargets->execute([$idprotA]);
        $targets = array_map('intval', $stmtTargets->fetchAll(PDO::FETCH_COLUMN));
        $targetMap = array_fill_keys($targets, true);

        $result = [];
        foreach ($instituciones as $inst) {
            $iid = (int)$inst['IdInstitucion'];
            $status = 0;
            $isOwn = ($iid === (int)$instId);

            if ($isOwn) {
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
                'esPropia' => $isOwn ? 1 : 0,
                'estado' => $status
            ];
        }

        return $result;
    }

    public function getUserAttachmentsBySolicitud($solId, $userId) {
        $sql = "SELECT a.Id_adjuntos_protocolos, a.nombre_original, a.file_key, a.tipoadjunto
                FROM solicitudadjuntosprotocolos a
                JOIN solicitudprotocolo s ON a.IdSolicitudProtocolo = s.IdSolicitudProtocolo
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                WHERE s.IdSolicitudProtocolo = ? AND p.IdUsrA = ?
                ORDER BY a.tipoadjunto ASC, a.Id_adjuntos_protocolos ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$solId, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getUserAttachmentsByProtocol($idprotA, $userId) {
        $sql = "SELECT a.Id_adjuntos_protocolos, a.nombre_original, a.file_key, a.tipoadjunto
                FROM solicitudadjuntosprotocolos a
                JOIN solicitudprotocolo s ON a.IdSolicitudProtocolo = s.IdSolicitudProtocolo
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                WHERE p.idprotA = ?
                  AND p.IdUsrA = ?
                  AND s.TipoPedido = 1
                  AND s.IdSolicitudProtocolo = (
                      SELECT MAX(s2.IdSolicitudProtocolo)
                      FROM solicitudprotocolo s2
                      WHERE s2.idprotA = p.idprotA
                        AND s2.TipoPedido = 1
                  )
                ORDER BY a.tipoadjunto ASC, a.Id_adjuntos_protocolos ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idprotA, $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getUserAttachmentById($attId, $userId) {
        $sql = "SELECT a.Id_adjuntos_protocolos, a.nombre_original, a.file_key, a.tipoadjunto
                FROM solicitudadjuntosprotocolos a
                JOIN solicitudprotocolo s ON a.IdSolicitudProtocolo = s.IdSolicitudProtocolo
                JOIN protocoloexpe p ON s.idprotA = p.idprotA
                WHERE a.Id_adjuntos_protocolos = ? AND p.IdUsrA = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$attId, $userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}