<?php
namespace App\Models\Alojamiento;
use PDO;
use App\Utils\Auditoria;
use App\Utils\AccountingAudit;
use App\Utils\AlojamientoCobro;

class AlojamientoModel {
    private $db;

    /** @var bool|null cache por request: columna opcional `con_cirugia` en `especie_alojamiento_unidad` */
    private $euHasConCirugiaCol = null;

    public function __construct($db) { 
        $this->db = $db; 
    }

    private function hasColumn(string $tableName, string $columnName): bool {
        try {
            $stmt = $this->db->prepare("SHOW COLUMNS FROM `{$tableName}` LIKE ?");
            $stmt->execute([$columnName]);

            return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Exception $e) {
            return false;
        }
    }

    /** Columnas `alojamiento` — `docs/database.sql` (`$alias` p. ej. `a.`). */
    private function sqlSelectAlojamientoAllColumns(?string $alias = null): string {
        $cols = [
            'IdAlojamiento', 'fechavisado', 'totalcajachica', 'totalcajagrande', 'preciocajachica', 'preciocajagrande',
            'cuentaapagar', 'IdUsrA', 'observaciones', 'TipoAnimal', 'idprotA', 'hastafecha', 'historia', 'totaldiasdefinidos',
            'totalpago', 'detallepago', 'finalizado', 'coloniapropia', 'IdInstitucion', 'IdTipoAlojamiento', 'CantidadCaja',
            'PrecioCajaMomento',
        ];
        if ($alias !== null && $alias !== '') {
            $p = $alias . '.';
            $prefixed = [];
            foreach ($cols as $c) {
                $prefixed[] = $p . $c;
            }

            return implode(', ', $prefixed);
        }

        return implode(', ', $cols);
    }

    /** Columnas `alojamiento_caja` — `docs/database.sql`. */
    private function sqlSelectAlojamientoCajaAllColumns(): string {
        return 'IdCajaAlojamiento, FechaInicio, Detalle, IdUbicacionFisica, IdSalon, IdRack, IdLugarRack, ComentarioUbicacion, '
            . 'NombreCaja, IdAlojamiento, ubicacion';
    }

    /** Columnas `especie_alojamiento_unidad`; `con_cirugia` si existe en BD. */
    private function sqlSelectEspecieAlojamientoUnidadAllColumns(): string {
        $base = 'IdEspecieAlojUnidad, NombreEspecieAloj, DetalleEspecieAloj, IdUnidadAlojamiento, IdCajaAlojamiento, '
            . 'PesoSujetoKg, FechaNacimientoSujeto, SexoSujeto, idcepaA_sujeto, CategoriaRazaSujeto, idsubespA_sujeto';
        if ($this->euHasConCirugiaCol === null) {
            $this->euHasConCirugiaCol = $this->hasColumn('especie_alojamiento_unidad', 'con_cirugia');
        }
        if ($this->euHasConCirugiaCol) {
            return $base . ', con_cirugia';
        }

        return $base;
    }

    public function getAllGrouped($instId) {
        $aCols = $this->sqlSelectAlojamientoAllColumns('a');
        $deptoJoinOn = 'p.departamento = dep.iddeptoA';
        if ($this->hasColumn('alojamiento', 'departamento')) {
            $deptoJoinOn = 'dep.iddeptoA = COALESCE(NULLIF(a.departamento, \'\'), p.departamento)';
        }
        $sql = "SELECT {$aCols}, p.nprotA, p.tituloA, p.departamento, e.EspeNombreA, e.idespA,
                       TRIM(COALESCE(dep.NombreDeptoA, '')) as nombre_departamento,
                       t.NombreTipoAlojamiento,
                       COALESCE(CONCAT(pers.NombreA, ' ', pers.ApellidoA), 'Sin Asignar') as Investigador
                FROM alojamiento a
                INNER JOIN (
                    SELECT historia, MAX(IdAlojamiento) as max_id
                    FROM alojamiento
                    WHERE IdInstitucion = ?
                    GROUP BY historia
                ) last_a ON a.IdAlojamiento = last_a.max_id
                INNER JOIN protocoloexpe p ON a.idprotA = p.idprotA
                LEFT JOIN departamentoe dep ON {$deptoJoinOn}
                INNER JOIN especiee e ON a.TipoAnimal = e.idespA
                LEFT JOIN tipoalojamiento t ON a.IdTipoAlojamiento = t.IdTipoAlojamiento
                LEFT JOIN personae pers ON a.IdUsrA = pers.IdUsrA
                WHERE a.IdInstitucion = ?
                ORDER BY a.historia DESC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId, $instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getHistory($historiaId) {
        $aCols = $this->sqlSelectAlojamientoAllColumns('a');
        $deptoJoinOn = 'p.departamento = dep.iddeptoA';
        if ($this->hasColumn('alojamiento', 'departamento')) {
            $deptoJoinOn = 'dep.iddeptoA = COALESCE(NULLIF(a.departamento, \'\'), p.departamento)';
        }
        $sql = "SELECT {$aCols}, p.nprotA, p.tituloA, p.IdUsrA as IdTitularProtocolo,
                       p.departamento, p.encargaprot as tipo_pago,
                       TRIM(COALESCE(dep.NombreDeptoA, '')) as nombre_departamento,
                       a.IdUsrA AS IdUsrResponsableAlojamiento,
                       TRIM(COALESCE(CONCAT(u_resp.NombreA, ' ', u_resp.ApellidoA), '')) as nombre_responsable,
                       ins_bi.NombreInst as QrNombreInstFolder,
                       e.EspeNombreA, t.NombreTipoAlojamiento,
                       COALESCE(CONCAT(u_resp.NombreA, ' ', u_resp.ApellidoA), CONCAT(u_tit.NombreA, ' ', u_tit.ApellidoA), 'Sin Investigador') as Investigador,
                       CONCAT(u_tit.NombreA, ' ', u_tit.ApellidoA) as TitularNombre,
                       COALESCE(u_resp.EmailA, u_tit.EmailA, 'No registrado') as EmailInvestigador,
                       COALESCE(u_resp.CelularA, u_tit.CelularA, 'No registrado') as CelularInvestigador
                FROM alojamiento a
                LEFT JOIN institucion ins_bi ON ins_bi.IdInstitucion = a.IdInstitucion
                INNER JOIN protocoloexpe p ON a.idprotA = p.idprotA
                LEFT JOIN departamentoe dep ON {$deptoJoinOn}
                INNER JOIN especiee e ON a.TipoAnimal = e.idespA 
                LEFT JOIN tipoalojamiento t ON a.IdTipoAlojamiento = t.IdTipoAlojamiento
                LEFT JOIN personae u_tit ON p.IdUsrA = u_tit.IdUsrA 
                LEFT JOIN personae u_resp ON a.IdUsrA = u_resp.IdUsrA 
                WHERE a.historia = ?
                ORDER BY a.fechavisado ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$historiaId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function getTiposAlojamientoHabilitados($idEsp, $instId) {
        $sql = "SELECT t.IdTipoAlojamiento, t.NombreTipoAlojamiento, t.PrecioXunidad
                FROM tipoalojamiento t
                INNER JOIN especiee e ON t.idespA = e.idespA
                WHERE t.idespA = ? AND t.Habilitado = 1 AND e.IdInstitucion = ?";
                
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$idEsp, $instId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveAlojamiento($data) {
        $this->db->beginTransaction();
        try {
            $isUpdate = isset($data['is_update']) && ($data['is_update'] === true || $data['is_update'] === "true");
            $historia = !empty($data['historia']) ? (int)$data['historia'] : null;

            $auditInst = (int) $data['IdInstitucion'];
            $auditBefore = [];
            if ($isUpdate && $historia) {
                [, $auditBefore] = $this->housingAuditBefore($historia, $auditInst);
            }
            if (!$isUpdate || !$historia) {
                $stmtMax = $this->db->query("SELECT MAX(historia) FROM alojamiento");
                $historia = (int)$stmtMax->fetchColumn() + 1;
            } else {
                // Continuar la estadía (incl. stand by con 0 cajas) no es finalizar.
                $this->db->prepare('UPDATE alojamiento SET finalizado = 0 WHERE historia = ?')->execute([$historia]);
                $this->closePreviousRecord($historia, $data['fechavisado']);
            }

            $idTipoAlojamiento = (!empty($data['IdTipoAlojamiento']) && $data['IdTipoAlojamiento'] > 0) ? (int)$data['IdTipoAlojamiento'] : 1;
            $precioContenido = AlojamientoCobro::precioDesdeTipo($this->db, $idTipoAlojamiento);
            $precioMomento = $precioContenido;

            $cols = 'fechavisado, IdUsrA, observaciones, TipoAnimal, idprotA, historia, IdInstitucion,
                IdTipoAlojamiento, CantidadCaja, PrecioCajaMomento';
            $placeholders = '?, ?, ?, ?, ?, ?, ?, ?, ?, ?';
            $params = [
                $data['fechavisado'],
                (int)$data['IdUsrA'],
                $data['observaciones'] ?? '',
                (int)$data['TipoAnimal'],
                (int)$data['idprotA'],
                $historia,
                (int)$data['IdInstitucion'],
                $idTipoAlojamiento,
                (int)$data['CantidadCaja'],
                $precioContenido,
            ];
            if (AlojamientoCobro::hasColumn($this->db, 'alojamiento', 'PrecioSujetoMomento')) {
                $cols .= ', PrecioSujetoMomento';
                $placeholders .= ', ?';
                $params[] = $precioMomento;
            }
            $cols .= ', finalizado';
            $placeholders .= ', 0';

            $sql = "INSERT INTO alojamiento ({$cols}) VALUES ({$placeholders})";
            
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $idNewTramo = $this->db->lastInsertId();

            if ($isUpdate && isset($data['continuidad']) && !empty($data['continuidad']['cajas'])) {
                $cajasViejasIds = $data['continuidad']['cajas']; 
                $unidadesViejasIds = $data['continuidad']['unidades'] ?? []; 
                $acCols = $this->sqlSelectAlojamientoCajaAllColumns();
                $euCols = $this->sqlSelectEspecieAlojamientoUnidadAllColumns();
                foreach ($cajasViejasIds as $oldIdCaja) {
                    $stmtGetCaja = $this->db->prepare("SELECT {$acCols} FROM alojamiento_caja WHERE IdCajaAlojamiento = ?");
                    $stmtGetCaja->execute([$oldIdCaja]);
                    $oldCaja = $stmtGetCaja->fetch(\PDO::FETCH_ASSOC);

                    if ($oldCaja) {
                        $stmtInsertCaja = $this->db->prepare(
                            "INSERT INTO alojamiento_caja (FechaInicio, Detalle, NombreCaja, IdAlojamiento, IdUbicacionFisica, IdSalon, IdRack, IdLugarRack, ComentarioUbicacion)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                        );
                        $stmtInsertCaja->execute([
                            $data['fechavisado'],
                            $oldCaja['Detalle'] ?? null,
                            $oldCaja['NombreCaja'],
                            $idNewTramo,
                            $oldCaja['IdUbicacionFisica'] ?? null,
                            $oldCaja['IdSalon'] ?? null,
                            $oldCaja['IdRack'] ?? null,
                            $oldCaja['IdLugarRack'] ?? null,
                            $oldCaja['ComentarioUbicacion'] ?? null,
                        ]);
                        $newIdCaja = $this->db->lastInsertId();

                        $stmtGetUnits = $this->db->prepare("SELECT {$euCols} FROM especie_alojamiento_unidad WHERE IdCajaAlojamiento = ?");
                        $stmtGetUnits->execute([$oldIdCaja]);
                        $unidadesCaja = $stmtGetUnits->fetchAll(\PDO::FETCH_ASSOC);

                        foreach ($unidadesCaja as $oldUnit) {
                            if (in_array($oldUnit['IdEspecieAlojUnidad'], $unidadesViejasIds)) {
                                $stmtInsertUnit = $this->db->prepare(
                                    "INSERT INTO especie_alojamiento_unidad (
                                        IdUnidadAlojamiento, NombreEspecieAloj, DetalleEspecieAloj, IdCajaAlojamiento,
                                        PesoSujetoKg, FechaNacimientoSujeto, SexoSujeto, idcepaA_sujeto, CategoriaRazaSujeto, idsubespA_sujeto, con_cirugia
                                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                                );
                                $stmtInsertUnit->execute([
                                    $oldUnit['IdUnidadAlojamiento'],
                                    $oldUnit['NombreEspecieAloj'],
                                    $oldUnit['DetalleEspecieAloj'] ?? null,
                                    $newIdCaja,
                                    $oldUnit['PesoSujetoKg'] ?? null,
                                    $oldUnit['FechaNacimientoSujeto'] ?? null,
                                    $oldUnit['SexoSujeto'] ?? null,
                                    $oldUnit['idcepaA_sujeto'] ?? null,
                                    $oldUnit['CategoriaRazaSujeto'] ?? null,
                                    $oldUnit['idsubespA_sujeto'] ?? null,
                                    isset($oldUnit['con_cirugia']) ? (int)$oldUnit['con_cirugia'] : 0,
                                ]);
                            }
                        }
                    }
                }
            }

            $tipoReg = $isUpdate ? 'ACTUALIZACION_TRAMO' : 'NUEVO_ALOJAMIENTO';
            $this->db->prepare("INSERT INTO registroalojamiento (IdUsrA, IdAlojamiento, TipoRegistro, FechaRegistro) VALUES (?, ?, ?, NOW())")->execute([(int)$data['IdUsrA'], $idNewTramo, $tipoReg]);
            Auditoria::log($this->db, $isUpdate ? 'UPDATE' : 'INSERT', 'alojamiento', "Historia: $historia (Aloj. ID: $idNewTramo)");
            
            // FORZAR RECALCULO DE TODA LA HISTORIA PARA ASEGURAR COHERENCIA
            $this->recalculateHistory($historia);
            $this->auditHousingAccount($historia, $auditInst, $auditBefore, 'Facturación del nuevo tramo de alojamiento',
                ['low_price' => 'Tarifa mínima por unidad', 'high_price' => 'Tarifa máxima por unidad']);

            $this->db->commit();
            return $idNewTramo;
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw new \Exception("Error SQL en Model: " . $e->getMessage());
        }
    }

    // CORRECCIÓN CRÍTICA: Se usan las variables MODERNAS (CantidadCaja y PrecioCajaMomento)
    private function closePreviousRecord($historia, $newDate) {
        $aCols = $this->sqlSelectAlojamientoAllColumns();
        $sql = "SELECT {$aCols} FROM alojamiento WHERE historia = ? ORDER BY IdAlojamiento DESC LIMIT 1";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$historia]);
        $prev = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($prev) {
            $diff = strtotime($newDate) - strtotime($prev['fechavisado']);
            $diasDefinidos = max(0, floor($diff / 86400));
            
            $precio = (float)$prev['PrecioCajaMomento'];
            $instId = (int)($prev['IdInstitucion'] ?? 0);
            $cantidad = AlojamientoCobro::cantidadCobroTramo($this->db, $instId, $prev);
            
            // 'cuentaapagar' es la variable moderna que la base de datos usa para guardar la deuda
            $totalDeudaTramo = $diasDefinidos * $precio * $cantidad;

            // Actualizamos marcando el fin, días definidos y su cuenta a pagar
            $update = "UPDATE alojamiento SET hastafecha = ?, totaldiasdefinidos = ?, cuentaapagar = ? WHERE IdAlojamiento = ?";
            $this->db->prepare($update)->execute([$newDate, $diasDefinidos, $totalDeudaTramo, $prev['IdAlojamiento']]);
        }
    }

    public function deleteRow($idAlojamiento, $historiaId) {
        $this->db->beginTransaction();
        try {
            [$auditInst, $auditBefore] = $this->housingAuditBefore($historiaId, 0, (int) $idAlojamiento);
            $this->db->prepare("DELETE FROM alojamiento WHERE IdAlojamiento = ?")->execute([$idAlojamiento]);
            $this->recalculateHistory($historiaId);
            
            Auditoria::log($this->db, 'DELETE', 'alojamiento', "Eliminó tramo ID: $idAlojamiento (Historia: $historiaId)");
            $this->auditHousingAccount($historiaId, $auditInst, $auditBefore, 'Retiro de tramo del alojamiento', ['paid' => 'Importe registrado como pagado']);
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    public function updateRow($data) {
        $this->db->beginTransaction();
        try {
            [$auditInst, $auditBefore] = $this->housingAuditBefore((int) $data['historia'], 0, (int) $data['IdAlojamiento']);
            $sql = "UPDATE alojamiento SET fechavisado = ?, CantidadCaja = ?, observaciones = ? WHERE IdAlojamiento = ?";
            $this->db->prepare($sql)->execute([$data['fechavisado'], (int)$data['CantidadCaja'], $data['observaciones'], (int)$data['IdAlojamiento']]);

            $stmtLast = $this->db->prepare('SELECT MAX(IdAlojamiento) FROM alojamiento WHERE historia = ?');
            $stmtLast->execute([(int) $data['historia']]);
            $lastId = (int) $stmtLast->fetchColumn();
            if ($lastId === (int) $data['IdAlojamiento'] && (int) $data['CantidadCaja'] === 0) {
                $this->db->prepare(
                    'UPDATE alojamiento SET finalizado = 0 WHERE historia = ? AND IdAlojamiento < ?'
                )->execute([(int) $data['historia'], $lastId]);
            }

            $this->recalculateHistory($data['historia']);
            Auditoria::log($this->db, 'UPDATE', 'alojamiento', "Editó tramo ID: " . $data['IdAlojamiento']);
            
            $this->auditHousingAccount((int) $data['historia'], $auditInst, $auditBefore, 'Edición del tramo de alojamiento');
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    // CORRECCIÓN: El recálculo ahora actualiza la 'cuentaapagar' en lugar del 'totalpago' (el cual es para lo que el usuario YA pagó de su bolsillo)
public function recalculateHistory($historiaId) {
        $aCols = $this->sqlSelectAlojamientoAllColumns();
        $sql = "SELECT {$aCols} FROM alojamiento WHERE historia = ? ORDER BY fechavisado ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$historiaId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($rows as $i => $row) {
            $next = $rows[$i + 1] ?? null;
            
            $precio = (float)$row['PrecioCajaMomento'];
            $instId = (int)($row['IdInstitucion'] ?? 0);
            $cajas = AlojamientoCobro::cantidadCobroTramo($this->db, $instId, $row);

            if ($next) {
                // Hay un tramo siguiente -> Este tramo está CERRADO.
                $hasta = $next['fechavisado'];
                $diff = strtotime($hasta) - strtotime($row['fechavisado']);
                $dias = max(0, floor($diff / 86400));
                
                // Calculamos y GUARDAMOS el costo porque es un tramo histórico.
                $deudaTramo = $dias * $cajas * $precio;

                $updateSql = "UPDATE alojamiento SET hastafecha = ?, totaldiasdefinidos = ?, cuentaapagar = ? WHERE IdAlojamiento = ?";
                $this->db->prepare($updateSql)->execute([$hasta, $dias, $deudaTramo, $row['IdAlojamiento']]);
                
            } else {
                // ES EL ÚLTIMO TRAMO (Puede estar finalizado o abierto)
                if ($row['finalizado'] == 1) {
                    // Si está finalizado, ya tiene su 'hastafecha' real. Calculamos y cerramos.
                    $hasta = $row['hastafecha'];
                    $diff = strtotime($hasta) - strtotime($row['fechavisado']);
                    $dias = max(0, floor($diff / 86400));
                    $deudaTramo = $dias * $cajas * $precio;

                    $updateSql = "UPDATE alojamiento SET totaldiasdefinidos = ?, cuentaapagar = ? WHERE IdAlojamiento = ?";
                    $this->db->prepare($updateSql)->execute([$dias, $deudaTramo, $row['IdAlojamiento']]);
                } else {
                    // ESTÁ VIGENTE/ABIERTO -> Limpiamos variables para que Javascript lo calcule AL DÍA DE HOY.
                    $updateSql = "UPDATE alojamiento SET hastafecha = NULL, totaldiasdefinidos = 0, cuentaapagar = 0 WHERE IdAlojamiento = ?";
                    $this->db->prepare($updateSql)->execute([$row['IdAlojamiento']]);
                }
            }
        }
    }

    public function finalizarHistoria($historiaId, $fechaCierre) {
        $this->db->beginTransaction();
        try {
            [$auditInst, $auditBefore] = $this->housingAuditBefore($historiaId);
            $hoy = date('Y-m-d');
            $stmtMin = $this->db->prepare("SELECT MIN(fechavisado) as inicio FROM alojamiento WHERE historia = ?");
            $stmtMin->execute([$historiaId]);
            $inicio = $stmtMin->fetchColumn();

            if ($fechaCierre > $hoy || $fechaCierre < $inicio) {
                throw new \Exception("La fecha de cierre está fuera del rango permitido.");
            }

            $this->db->prepare('UPDATE alojamiento SET finalizado = 0 WHERE historia = ?')->execute([$historiaId]);
            $sql = "UPDATE alojamiento SET finalizado = 1, hastafecha = ? WHERE historia = ? ORDER BY IdAlojamiento DESC LIMIT 1";
            $this->db->prepare($sql)->execute([$fechaCierre, $historiaId]);
            $this->recalculateHistory($historiaId);
            
            Auditoria::log($this->db, 'UPDATE', 'alojamiento', "Finalizó Historia ID: $historiaId ($fechaCierre)");
            $this->auditHousingAccount($historiaId, $auditInst, $auditBefore, 'Cierre del alojamiento');
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    public function desfinalizarHistoria($historiaId) {
        $this->db->beginTransaction();
        try {
            [$auditInst, $auditBefore] = $this->housingAuditBefore($historiaId);
            $sql = "UPDATE alojamiento SET finalizado = 0, hastafecha = NULL, totaldiasdefinidos = 0, cuentaapagar = 0 
                    WHERE IdAlojamiento = (SELECT id FROM (SELECT MAX(IdAlojamiento) as id FROM alojamiento WHERE historia = ?) as t)";
            $this->db->prepare($sql)->execute([$historiaId]);
            
            $this->db->prepare("UPDATE alojamiento SET finalizado = 0 WHERE historia = ?")->execute([$historiaId]);
            
            $this->recalculateHistory($historiaId);

            Auditoria::log($this->db, 'UPDATE', 'alojamiento', "Desfinalizó Historia ID: $historiaId");
            $this->auditHousingAccount($historiaId, $auditInst, $auditBefore, 'Reapertura del alojamiento');
            $this->db->commit();
            return true;
        } catch (\Exception $e) { $this->db->rollBack(); throw $e; }
    }

    public function updateHistoryConfig($data) {
        $this->db->beginTransaction();
        try {
            [$auditInst, $auditBefore] = $this->housingAuditBefore((int) $data['historia']);
            $historia = $data['historia'];
            $idTipoAlojamiento = $data['IdTipoAlojamiento'];

            $stmtPrecio = $this->db->prepare("SELECT PrecioXunidad FROM tipoalojamiento WHERE IdTipoAlojamiento = ?");
            $stmtPrecio->execute([$idTipoAlojamiento]);
            $nuevoPrecio = (float) ($stmtPrecio->fetchColumn() ?: 0);
            $precioSujeto = $nuevoPrecio;

            $setSql = "UPDATE alojamiento SET 
                        idprotA = :idprotA, 
                        IdUsrA = :idUsrA,
                        TipoAnimal = :idEsp, 
                        IdTipoAlojamiento = :idTipo, 
                        PrecioCajaMomento = :precio";
            if (AlojamientoCobro::hasColumn($this->db, 'alojamiento', 'PrecioSujetoMomento')) {
                $setSql .= ', PrecioSujetoMomento = :precioSujeto';
            }
            $setSql .= ' WHERE historia = :historia';
            
            $stmt = $this->db->prepare($setSql);
            $bind = [
                ':idprotA'      => $data['idprotA'], 
                ':idUsrA'       => $data['IdUsrA'],
                ':idEsp'        => $data['idespA'], 
                ':idTipo'       => $idTipoAlojamiento, 
                ':precio'       => $nuevoPrecio, 
                ':historia'     => $historia
            ];
            if (AlojamientoCobro::hasColumn($this->db, 'alojamiento', 'PrecioSujetoMomento')) {
                $bind[':precioSujeto'] = $precioSujeto;
            }
            $stmt->execute($bind);

            $this->recalculateHistory($historia);
            Auditoria::log($this->db, 'UPDATE', 'alojamiento', "Reconfiguró variables base de Historia ID: $historia");
            
            $this->auditHousingAccount((int) $data['historia'], $auditInst, $auditBefore, 'Reconfiguración de la cuenta del alojamiento', ['low_price' => 'Tarifa mínima por unidad', 'high_price' => 'Tarifa máxima por unidad']);
            $this->db->commit();
            return true;
        } catch (\Exception $e) { 
            $this->db->rollBack(); 
            throw $e; 
        }
    }

    public function updatePrice($idAlojamiento, $nuevoPrecio, int $instId, int $actor) {
        return AccountingAudit::transaction($this->db, function () use ($idAlojamiento, $nuevoPrecio, $instId, $actor) {
            $priceSql = 'SELECT historia, IdUsrA, PrecioCajaMomento AS price FROM alojamiento
                         WHERE IdAlojamiento = ? AND IdInstitucion = ?';
            $key = [(int) $idAlojamiento, $instId];
            $before = AccountingAudit::snapshot($this->db, $priceSql, $key, true);
            if (!$before) {
                throw new \RuntimeException('No se encontró ese tramo en la institución.');
            }
            $history = (int) $before['historia'];
            $oldAccount = AccountingAudit::housing($this->db, $instId, $history, true);
            $this->db->prepare('UPDATE alojamiento SET PrecioCajaMomento = ? WHERE IdAlojamiento = ? AND IdInstitucion = ?')
                ->execute([$nuevoPrecio, ...$key]);
            $this->recalculateHistory($history);
            $after = AccountingAudit::snapshot($this->db, $priceSql, $key);
            $newAccount = AccountingAudit::housing($this->db, $instId, $history);
            AccountingAudit::change($this->db, $instId, $actor, 'CAMBIO_PRECIO', 'tramo', (int) $idAlojamiento,
                'Precio del tramo de alojamiento #' . $history, $before['price'], $after['price'], (int) $before['IdUsrA'],
                AccountingAudit::differences($oldAccount, $newAccount, ['total' => 'Total del alojamiento']));
            return true;
        });
    }

    private function housingAuditBefore(int $history, int $instId = 0, int $segment = 0): array
    {
        if ($instId <= 0) {
            $session = Auditoria::getDatosSesion();
            $instId = (int) $session['instId'];
        }
        if ($instId <= 0 || !AccountingAudit::value($this->db,
            'SELECT IdAlojamiento FROM alojamiento WHERE historia = ? AND IdInstitucion = ?'
            . ($segment ? ' AND IdAlojamiento = ?' : '') . ' LIMIT 1',
            $segment ? [$history, $instId, $segment] : [$history, $instId])) {
            throw new \RuntimeException('No se encontró ese alojamiento en la institución.');
        }
        return [$instId, AccountingAudit::housing($this->db, $instId, $history, true)];
    }

    private function auditHousingAccount(int $history, int $instId, array $before, string $concept, array $fields = []): void
    {
        $after = AccountingAudit::housing($this->db, $instId, $history);
        AccountingAudit::change($this->db, $instId, AccountingAudit::actor(), 'AJUSTE_ALOJAMIENTO', 'alojamiento',
            $history, $concept, $before['total'] ?? null, $after['total'] ?? null,
            (int) ($after['owner'] ?? $before['owner'] ?? 0) ?: null, AccountingAudit::differences($before, $after, $fields));
    }
    // ==========================================================
    // MÓDULO DE CÓDIGOS QR (TOKENS PÚBLICOS)
    // ==========================================================

public function generarCodigoQR($historiaId, $idUsuario, $instId) {
        $stmtCheck = $this->db->prepare("SELECT codigo FROM qralojamiento WHERE historia = ? AND IdInstitucion = ?");
        $stmtCheck->execute([$historiaId, $instId]);
        $codigoExistente = $stmtCheck->fetchColumn();
        if ($codigoExistente) {
            return $codigoExistente;
        }

        $this->db->beginTransaction();
        try {
            // 1. Generamos el código único
            $caracteres = '0123456789abcdefghijklmnopqrstuvwxyz';
            $codigo = '';
            $esUnico = false;

            while (!$esUnico) {
                $codigo = substr(str_shuffle($caracteres), 0, 6);
                $stmtVal = $this->db->prepare("SELECT COUNT(*) FROM qralojamiento WHERE codigo = ?");
                $stmtVal->execute([$codigo]);
                if ($stmtVal->fetchColumn() == 0) {
                    $esUnico = true; 
                }
            }

            // 3. 🚀 INYECTAMOS LA INSTITUCIÓN EN LA TABLA
            $sql = "INSERT INTO qralojamiento (codigo, historia, IdInstitucion, IdUsrA) VALUES (?, ?, ?, ?)";
            $this->db->prepare($sql)->execute([$codigo, $historiaId, $instId, $idUsuario]);

            Auditoria::log($this->db, 'INSERT', 'qralojamiento', "Generó QR [$codigo] para Historia $historiaId (Inst: $instId)");
            
            $this->db->commit();
            return $codigo;
        } catch (\Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function getHistoryByToken($codigoToken) {
        $codigoToken = strtolower(trim((string)$codigoToken));

        // Inner join qralojamiento + institución (nombre de carpeta login) + titular protocolo
        $aCols = $this->sqlSelectAlojamientoAllColumns('a');
        $sql = "SELECT {$aCols}, p.nprotA, p.tituloA, p.IdUsrA as IdTitularProtocolo,
                       e.EspeNombreA, t.NombreTipoAlojamiento,
                       ins_bi.NombreInst as QrNombreInstFolder,
                       COALESCE(CONCAT(u_tit.NombreA, ' ', u_tit.ApellidoA), 'Sin Investigador') as Investigador
                FROM qralojamiento qr
                INNER JOIN alojamiento a ON qr.historia = a.historia AND qr.IdInstitucion = a.IdInstitucion
                LEFT JOIN institucion ins_bi ON ins_bi.IdInstitucion = qr.IdInstitucion
                INNER JOIN protocoloexpe p ON a.idprotA = p.idprotA
                INNER JOIN especiee e ON a.TipoAnimal = e.idespA
                LEFT JOIN tipoalojamiento t ON a.IdTipoAlojamiento = t.IdTipoAlojamiento
                LEFT JOIN personae u_tit ON p.IdUsrA = u_tit.IdUsrA
                WHERE qr.codigo = ? 
                ORDER BY a.fechavisado ASC";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$codigoToken]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}