<?php
namespace App\Controllers;

use App\Models\Alojamiento\AlojamientoModel;
use App\Utils\Auditoria;
use App\Utils\AccountingAudit;
use App\Utils\AlojamientoListMetadata;
use App\Utils\ModulosInstitucion;
use App\Utils\Traits\ModuloInstitucionGuardTrait;

class AlojamientoController {
    use ModuloInstitucionGuardTrait;

    private $model;
    private $db;

    public function __construct($db) {
        $this->db = $db;
        $this->model = new AlojamientoModel($db);
    }

    public function list() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloWithRequestInstOrExit($sesion, 'alojamientos', $_GET['inst'] ?? null);
            $instParam = $_GET['inst'] ?? null;
            // Normalizar: si el front manda "NaN", "" o no es número válido, usar institución de la sesión
            $targetInst = null;
            if ($instParam !== null && $instParam !== '') {
                $targetInst = filter_var($instParam, FILTER_VALIDATE_INT);
                if ($targetInst === false || $targetInst < 0) {
                    $targetInst = null;
                }
            }
            if ($targetInst === null) {
                $targetInst = isset($sesion['instId']) ? (int) $sesion['instId'] : 0;
            }
            $started = microtime(true);
            $data = $this->model->getAllGrouped($targetInst);
            $metadata = AlojamientoListMetadata::load($this->db, $data, (int)$targetInst);
            foreach ($data as &$row) {
                $idUsrAloj = (int) ($row['IdUsrA'] ?? 0);
                $row['idusuario'] = $idUsrAloj;
                $row['IdUsrResponsableAlojamiento'] = $idUsrAloj;
                $row['CantSujetos'] = $metadata['counts'][(int)($row['IdAlojamiento'] ?? 0)] ?? 0;
                $row['alojamiento_cobro_modo'] = $metadata['modos'][(int)($row['IdTipoAlojamiento'] ?? 0)]
                    ?? \App\Utils\AlojamientoCobro::MODO_CONTENIDO;
            }
            unset($row);
            $cobro = [
                'trazabilidad_habilitada' => \App\Utils\AlojamientoCobro::instTrazabilidadHabilitada($this->db, (int) $targetInst),
            ];
            header('Cache-Control: private, no-store, max-age=0');
            header('Server-Timing: housing-db;dur=' . round((microtime(true) - $started) * 1000, 1));
            echo json_encode(['status' => 'success', 'data' => $data, 'cobro' => $cobro]);
        } catch (\Exception $e) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function history() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $id = $_GET['historia'] ?? 0;
        try {
            $sesion = Auditoria::getDatosSesion();
            $role = (int) ($sesion['role'] ?? 0);
            try {
                ModulosInstitucion::assertModuloSesion($this->db, $sesion, 'alojamientos');
            } catch (\RuntimeException $e) {
                $allowFacturacionStaff = in_array($role, [1, 2, 4], true);
                $allowInvLegacy = ModulosInstitucion::esRolInvestigadorVisibilidadModulos($role)
                    && ModulosInstitucion::investigatorHasLegacyDataForModule(
                        $this->db,
                        (int) ($sesion['userId'] ?? 0),
                        (int) ($sesion['instId'] ?? 0),
                        'alojamientos'
                    );
                if (!$allowFacturacionStaff && !$allowInvLegacy) {
                    $this->modulosRespond403($e->getMessage());
                }
            }
            $rows = $this->model->getHistory($id);
            $instId = !empty($rows[0]['IdInstitucion']) ? (int) $rows[0]['IdInstitucion'] : 0;
            $metadata = AlojamientoListMetadata::load($this->db, $rows, $instId);
            foreach ($rows as &$row) {
                $idUsrAloj = (int) ($row['IdUsrResponsableAlojamiento'] ?? $row['IdUsrA'] ?? 0);
                $row['idusuario'] = $idUsrAloj;
                $row['IdUsrResponsableAlojamiento'] = $idUsrAloj;
                $row['CantSujetos'] = $metadata['counts'][(int)($row['IdAlojamiento'] ?? 0)] ?? 0;
                $row['alojamiento_cobro_modo'] = $metadata['modos'][(int)($row['IdTipoAlojamiento'] ?? 0)]
                    ?? \App\Utils\AlojamientoCobro::MODO_CONTENIDO;
            }
            unset($row);
            $cobro = [
                'trazabilidad_habilitada' => \App\Utils\AlojamientoCobro::instTrazabilidadHabilitada($this->db, $instId),
            ];
            echo json_encode(['status' => 'success', 'data' => $rows, 'cobro' => $cobro]);
        } catch (\Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function finalizar() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        $historiaId = $data['historia'] ?? null;
        $fechaFin = $data['fechaFin'] ?? $data['hastafecha'] ?? date('Y-m-d'); 

        if (!$historiaId) {
            echo json_encode(['status' => 'error', 'message' => 'Falta ID de historia']);
            return;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            $res = $this->model->finalizarHistoria($historiaId, $fechaFin);
            echo json_encode(['status' => 'success', 'data' => $res]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
    
    public function desfinalizar() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            $res = $this->model->desfinalizarHistoria($data['historia']);
            echo json_encode(['status' => 'success', 'data' => $res]);
        } catch (\Exception $e) {
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function updateRow() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['IdAlojamiento']) || !isset($data['historia'])) {
            echo json_encode(['status' => 'error', 'message' => 'Faltan datos']);
            return;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrInvestigatorLegacyOrExit($sesion, 'alojamientos');
            $res = $this->model->updateRow($data); 
            echo json_encode(['status' => 'success', 'data' => $res]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function deleteRow() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['IdAlojamiento']) || !isset($data['historia'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Datos insuficientes']);
            exit;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrInvestigatorLegacyOrExit($sesion, 'alojamientos');
            $res = $this->model->deleteRow($data['IdAlojamiento'], $data['historia']);
            echo json_encode(['status' => 'success', 'data' => $res]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

public function save() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        // 1. Detectamos si es una actualización de tramo o un REGISTRO NUEVO
        $isUpdate = isset($data['is_update']) && ($data['is_update'] === true || $data['is_update'] === "true");

        // 2. Si es actualización, SÍ O SÍ necesitamos la historia. Si es nuevo, la dejamos pasar.
        if ($isUpdate && empty($data['historia'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Falta el ID de Historia para actualizar.']);
            return;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrInvestigatorLegacyOrExit($sesion, 'alojamientos');
            $data['IdInstitucion'] = $sesion['instId']; // Inyectamos InstId real
            
            // Mandamos a guardar al modelo (el modelo se encarga de crear la historia nueva si no existe)
            $res = $this->model->saveAlojamiento($data);
            echo json_encode(['status' => 'success', 'data' => $res]);
        } catch (\Exception $e) {
            http_response_code(500); 
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
public function getTiposPorEspecie() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        
        $idEsp = $_GET['idEsp'] ?? null;
        
        if (!$idEsp) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Falta el ID de la especie']);
            exit;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            $data = $this->model->getTiposAlojamientoHabilitados($idEsp, $sesion['instId']);
            echo json_encode(['status' => 'success', 'data' => $data]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
    public function updateConfig() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['historia'], $data['idprotA'], $data['IdUsrA'], $data['idespA'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Faltan IDs críticos para la configuración']);
            exit;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            $res = $this->model->updateHistoryConfig($data);
            echo json_encode(['status' => 'success']);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

    public function updatePrice() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);

        if (!isset($data['IdAlojamiento']) || !isset($data['precio'])) {
            http_response_code(400);
            echo json_encode(['status' => 'error', 'message' => 'Faltan datos']);
            exit;
        }

        try {
            $sesion = Auditoria::getDatosSesion();
            AccountingAudit::requireWriter($sesion);
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            $this->model->updatePrice($data['IdAlojamiento'], $data['precio'], (int) $sesion['instId'], (int) $sesion['userId']);
            echo json_encode(['status' => 'success']);
        } catch (\DomainException $e) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
    public function publicHistory() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        
        $token = strtolower(trim((string)($_GET['token'] ?? '')));

        try {
            if ($token === '' || !preg_match('/^[a-z0-9]{6}$/', $token)) {
                throw new \Exception("Código de etiqueta inválido o corrupto.");
            }

            // Llamamos a la historia por su token (Sin Auditoria::getDatosSesion)
            $data = $this->model->getHistoryByToken($token);
            
            if (empty($data)) {
                throw new \Exception("Esta ficha no existe o el QR ha sido revocado.");
            }
            
            echo json_encode(['status' => 'success', 'data' => $data]);
        } catch (\Exception $e) {
            http_response_code(403);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }

public function generarAlojamientoQR() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        $data = json_decode(file_get_contents('php://input'), true);
        
        try {
            $sesion = Auditoria::getDatosSesion(); // 🛡️ Validamos token y extraemos datos
            $this->enforceModuloSesionOrExit($sesion, 'alojamientos');
            
            $idUsuario = $sesion['userId'] ?? $sesion['IdUsrA'] ?? $sesion['id'] ?? 1;
            $instId = $sesion['instId'] ?? 1; // 🚀 Extraemos la institución
            
            // Pasamos los 3 parámetros al modelo
            $codigo = $this->model->generarCodigoQR($data['historia'], $idUsuario, $instId);
            
            echo json_encode(['status' => 'success', 'codigo' => $codigo]);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
}