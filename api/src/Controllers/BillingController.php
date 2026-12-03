<?php
namespace App\Controllers;

use App\Models\Billing\BillingModel;
use App\Models\Billing\BillingAuditReader;
use App\Models\Billing\AccountingMovementReader;
use App\Services\Billing\AlojamientoPaymentService;
use App\Services\Billing\BillingTotalUndoService;
use App\Utils\AuthenticationException;
use App\Utils\Auditoria;
use App\Utils\AccountingAudit;
use App\Utils\BackblazeB2;
use App\Utils\ComunicacionArchivoValidacion;

class BillingController {
    
    private $model;
    private $db;

    /** Rol Contador: solo lectura en facturación. */
    private const ROLE_CONTADOR = 7;
    private const ROLES_STAFF_FACTURACION = [1, 2, 4, 5, 6, self::ROLE_CONTADOR];

    public function __construct($db) {
        $this->db = $db;
        $this->model = new BillingModel($db);
    }

    private function assertBillingWritable(array $sesion): void {
        $role = (int) ($sesion['role'] ?? 0);
        if (!AccountingAudit::canWrite($sesion)) {
            http_response_code(403);
            $this->jsonResponse('error', [
                'code' => 'billing_fijar_sin_permiso',
                'message' => $role === self::ROLE_CONTADOR
                    ? 'Su rol (Contador) es solo lectura: no puede modificar saldos ni pagos.'
                    : 'Tu perfil no tiene permiso para hacer cambios contables.',
            ]);
        }
    }

    private function assertAlojamientoBillingStaff(array $sesion): void {
        if (!in_array((int) ($sesion['role'] ?? 0), self::ROLES_STAFF_FACTURACION, true)) {
            http_response_code(403);
            $this->sendError('Sin permisos para facturación de alojamientos.');
        }
    }

    /** @return array{0:?string,1:?string} [b2Key, nombre] */
    private function uploadComprobantePdfIfPresent(int $instId): array {
        if (empty($_FILES['comprobante']) || !is_array($_FILES['comprobante'])) {
            return [null, null];
        }
        $f = $_FILES['comprobante'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return [null, null];
        }
        if (($f['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || empty($f['tmp_name'])) {
            throw new \InvalidArgumentException('Error al subir el comprobante PDF.');
        }
        $meta = ComunicacionArchivoValidacion::validarComprobanteFacturacion($f['tmp_name'], (string) ($f['name'] ?? 'comprobante.pdf'));
        $key = ComunicacionArchivoValidacion::construirClaveObjeto('facturacion', $instId, $meta['nombreSeguro']);
        $b2 = new BackblazeB2('FACTURACION');
        $b2->uploadFile($f['tmp_name'], $key, $meta['mime']);
        return [$key, $meta['nombreSeguro']];
    }

    /** Formulario exento (tipo de formulario): no entra al total pagado global ni a subtotales cobrables. */
    private function billingFormularioEsExento(array $f): bool {
        $ie = $f['is_exento'] ?? null;
        if ($ie === true || $ie === 1 || $ie === '1') {
            return true;
        }
        return (int)($f['exento'] ?? 0) === 1;
    }

    /** Pedido de insumo exento: mismo criterio que formularios. */
    private function billingInsumoEsExento(array $ins): bool {
        $v = $ins['is_exento'] ?? $ins['exento'] ?? null;
        if ($v === true || $v === 1 || $v === '1') {
            return true;
        }
        return (int)($v ?? 0) === 1;
    }

    /**
     * Lista de insumos en facturación: aplica montos de facturación derivada (si existe) y saldo de billetera del usuario que paga.
     */
    private function enrichInsumosFacturacionDerivadaSaldo(array &$rows, array $mapaSaldos, int $instId): void {
        $this->model->applyFacturacionDerivadaToInsumoRows($rows, $instId);
        foreach ($rows as &$ins) {
            $uid = (int) ($ins['IdUsrA'] ?? 0);
            if (!empty($ins['es_facturacion_derivada']) && !empty($ins['id_usr_cobro_billetera'])) {
                $c = (int) $ins['id_usr_cobro_billetera'];
                if ($c > 0) {
                    $uid = $c;
                }
            }
            $ins['saldoInv'] = (float) ($mapaSaldos[$uid] ?? 0.0);
        }
        unset($ins);
    }

    /** Listados animal/reactivo en facturación por depto/protocolo/investigador: montos según facturacion_formulario_derivado. */
    private function enrichPedidosFacturacionDerivada(array &$forms, int $instId): void {
        $this->model->applyFacturacionDerivadaToPedidoFacturacionRows($forms, $instId);
    }

    /**
     * Quita de la tarjeta «Departamento (sin protocolo)» los pedidos que ya aparecen en Insumos generales
     * (mismo idformA), para no duplicar la vista tipo formulario con columnas que no aplican al formato insumos.
     */
    /**
     * Separa pedidos insumo del listado animal/reactivo del protocolo (evita duplicar en dos grillas).
     *
     * @return array{formularios: array<int, array<string, mixed>>, insumos: array<int, array<string, mixed>>}
     */
    private function partitionProtocoloPedidosAndInsumos(
        int $idProt,
        ?string $desde,
        ?string $hasta,
        array $formularios,
        int $instId,
        array $mapaSaldos,
        bool $incluirInsumos = true
    ): array {
        if (!$incluirInsumos) {
            return ['formularios' => $formularios, 'insumos' => []];
        }
        $insumos = $this->model->getInsumosByProtocolo($idProt, $desde, $hasta, $instId > 0 ? $instId : null);
        $this->enrichInsumosFacturacionDerivadaSaldo($insumos, $mapaSaldos, $instId);
        $insumoIds = [];
        foreach ($insumos as $rowIns) {
            $ik = (string) ($rowIns['id'] ?? $rowIns['idformA'] ?? '');
            if ($ik !== '') {
                $insumoIds[$ik] = true;
            }
        }
        $formulariosFiltrados = [];
        foreach ($formularios as $f) {
            $fid = (string) ($f['id'] ?? '');
            if ($fid !== '' && isset($insumoIds[$fid])) {
                continue;
            }
            $formulariosFiltrados[] = $f;
        }

        return ['formularios' => $formulariosFiltrados, 'insumos' => $insumos];
    }

    private function filterPedidosSinProtCoveredByInsumosGenerales(array $pedidosSinProt, array $insumosGenerales): array {
        if ($pedidosSinProt === [] || $insumosGenerales === []) {
            return $pedidosSinProt;
        }
        $covered = [];
        foreach ($insumosGenerales as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $covered[$id] = true;
            }
        }
        if ($covered === []) {
            return $pedidosSinProt;
        }
        $out = [];
        foreach ($pedidosSinProt as $form) {
            $fid = (int) ($form['id'] ?? 0);
            if ($fid > 0 && isset($covered[$fid])) {
                continue;
            }
            $out[] = $form;
        }
        return $out;
    }

    public function getDeptoReport() {
        if (ob_get_length()) ob_clean();
        $f = json_decode(file_get_contents('php://input'), true) ?: [];
        
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = $sesion['instId'];
            
            $deptoId = $f['depto'] ?? 0;
            $desde   = $f['desde'] ?? null;
            $hasta   = $f['hasta'] ?? null;
            $chkAni  = !isset($f['chkAni']) || !empty($f['chkAni']);
            $chkAlo  = !isset($f['chkAlo']) || !empty($f['chkAlo']);
            $chkIns  = !isset($f['chkIns']) || !empty($f['chkIns']);

            $mapaSaldos = $this->model->getSaldosPorInstitucion($instId);
            $insumosGenerales = $chkIns
                ? $this->model->getInsumosGenerales($deptoId, $desde, $hasta, (int) $instId)
                : [];
            if ($chkIns) {
                $this->enrichInsumosFacturacionDerivadaSaldo($insumosGenerales, $mapaSaldos, (int) $instId);
            }

            $deudaInsumos = 0.0;
            $pagadoInsumos = 0.0;
            if ($chkIns) {
                foreach ($insumosGenerales as $insRow) {
                    if ($this->billingInsumoEsExento($insRow)) {
                        continue;
                    }
                    $deudaInsumos += (float)($insRow['debe'] ?? 0);
                    $pagadoInsumos += (float)($insRow['pagado'] ?? 0);
                }
            }

            $protocolosRaw = $this->model->getProtocolosByDepto($deptoId, (int) $instId);
            $reporte = [];
            $deudaAnimales = 0; $deudaReactivos = 0; $deudaAlojamiento = 0;
            $totalPagadoGlobal = $pagadoInsumos;

            // Formato viejo: pedidos del departamento sin vincular a ningún protocolo
            $pedidosSinProt = $this->model->getPedidosDeptoSinProtocolo($deptoId, $desde, $hasta, (int) $instId);
            $this->enrichPedidosFacturacionDerivada($pedidosSinProt, (int) $instId);
            $pedidosSinProt = $this->filterPedidosSinProtCoveredByInsumosGenerales($pedidosSinProt, $insumosGenerales);
            if ($chkAni && !empty($pedidosSinProt)) {
                $sumDebeAni = 0; $sumDebeRea = 0; $sumPagadoF = 0;
                foreach ($pedidosSinProt as $form) {
                    if ($this->billingFormularioEsExento($form)) {
                        continue;
                    }
                    $cat = strtolower($form['categoria'] ?? '');
                    $montoDebe = (float)$form['debe'];
                    if (strpos($cat, 'reactivo') !== false) {
                        $sumDebeRea += $montoDebe;
                    } else {
                        $sumDebeAni += $montoDebe;
                    }
                    $sumPagadoF += (float)$form['pagado'];
                }
                $reporte[] = [
                    'idProt'           => 0,
                    'nprotA'           => 'Departamento (sin protocolo)',
                    'tituloA'          => '',
                    'investigador'     => '—',
                    'idUsr'            => 0,
                    'saldoInv'         => 0,
                    'deudaAnimales'    => $sumDebeAni,
                    'deudaReactivos'   => $sumDebeRea,
                    'deudaAlojamiento' => 0,
                    'formularios'      => $pedidosSinProt,
                    'alojamientos'     => []
                ];
                $deudaAnimales += $sumDebeAni;
                $deudaReactivos += $sumDebeRea;
                $totalPagadoGlobal += $sumPagadoF;
            }

            $rangoFechas = ($desde && $hasta);

            foreach ($protocolosRaw as $p) {
                $idProt = (int) $p['idprotA'];
                if ($rangoFechas) {
                    $hayForms = $this->model->protocolTienePedidosEntregadosEnRango($idProt, $desde, $hasta, $deptoId, (int) $instId);
                    $hayAloj = $this->model->protocolTieneAlojamientoVisadoEnRango($idProt, $desde, $hasta, (int) $instId);
                    if (!$hayForms && !$hayAloj) {
                        continue;
                    }
                    $formularios = $hayForms ? $this->model->getPedidosProtocolo($idProt, $desde, $hasta, $deptoId, (int) $instId) : [];
                    $alojamientos = $hayAloj ? $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, (int) $instId) : [];
                } else {
                    $formularios = $this->model->getPedidosProtocolo($idProt, $desde, $hasta, $deptoId, (int) $instId);
                    $alojamientos = $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, (int) $instId);
                }
                $this->enrichPedidosFacturacionDerivada($formularios, (int) $instId);
                $part = $this->partitionProtocoloPedidosAndInsumos(
                    $idProt,
                    $desde,
                    $hasta,
                    $formularios,
                    (int) $instId,
                    $mapaSaldos,
                    $chkIns
                );
                $formularios = $part['formularios'];
                $insumosProt = $part['insumos'];

                if (!$chkAlo) {
                    $alojamientos = [];
                }

                $sumDebeInsProt = 0.0;
                $sumPagadoInsProt = 0.0;
                if ($chkIns) {
                    foreach ($insumosProt as $insP) {
                        if ($this->billingInsumoEsExento($insP)) {
                            continue;
                        }
                        $sumDebeInsProt += (float) ($insP['debe'] ?? 0);
                        $sumPagadoInsProt += (float) ($insP['pagado'] ?? 0);
                    }
                }

                if (!empty($formularios) || !empty($alojamientos) || !empty($insumosProt)) {
                    $sumDebeAni = 0;
                    $sumDebeRea = 0;
                    $sumPagadoF = 0;

                    if ($chkAni) {
                        foreach ($formularios as $form) {
                            if ($this->billingFormularioEsExento($form)) {
                                continue;
                            }
                            $cat = strtolower($form['categoria'] ?? '');
                            $montoDebe = (float) $form['debe'];
                            if (strpos($cat, 'reactivo') !== false) {
                                $sumDebeRea += $montoDebe;
                            } else {
                                $sumDebeAni += $montoDebe;
                            }
                            $sumPagadoF += (float) $form['pagado'];
                        }
                    }

                    $sumDebeAlo = $chkAlo ? array_sum(array_column($alojamientos, 'debe')) : 0;
                    $sumPagadoAlo = $chkAlo ? array_sum(array_column($alojamientos, 'pagado')) : 0;
                    $uid = $p['IdUsrA'];

                    $reporte[] = [
                        'idProt'           => $idProt,
                        'nprotA'           => $p['nprotA'],
                        'tituloA'          => $p['tituloA'],
                        'investigador'     => $p['Investigador'],
                        'idUsr'            => $uid,
                        'saldoInv'         => (float)($mapaSaldos[$uid] ?? 0),
                        'deudaAnimales'    => $sumDebeAni,
                        'deudaReactivos'   => $sumDebeRea,
                        'deudaAlojamiento' => $sumDebeAlo,
                        'deudaInsumos'     => $sumDebeInsProt,
                        'formularios'      => $formularios,
                        'alojamientos'     => $alojamientos,
                        'insumos'          => $insumosProt,
                    ];

                    $deudaAnimales += $sumDebeAni;
                    $deudaReactivos += $sumDebeRea;
                    $deudaAlojamiento += $sumDebeAlo;
                    $deudaInsumos += $sumDebeInsProt;
                    $totalPagadoGlobal += ($sumPagadoF + $sumPagadoAlo + $sumPagadoInsProt);
                }
            }

            $scope = $this->normalizeFacturacionDerivacionFiltro($f['facturacionDerivacion'] ?? ($f['facturacion_derivacion'] ?? 'todos'));
            $payload = [
                'totales' => [
                    'globalDeuda'      => ($deudaAnimales + $deudaReactivos + $deudaAlojamiento + $deudaInsumos),
                    'deudaAnimales'    => $deudaAnimales,
                    'deudaReactivos'   => $deudaReactivos,
                    'deudaAlojamiento' => $deudaAlojamiento,
                    'deudaInsumos'     => $deudaInsumos,
                    'totalPagado'      => $totalPagadoGlobal
                ],
                'insumosGenerales' => $insumosGenerales,
                'protocolos'       => $reporte
            ];
            $this->applyFacturacionDerivacionVistaToDeptoStylePayload($payload, $scope);
            $this->sendSuccess($payload);
        } catch (\Exception $e) { $this->sendError($e->getMessage()); }
    }

    /**
     * Reporte de facturación agrupado por organización (cada org con sus departamentos y datos de billing).
     */
    public function getOrgReport() {
        if (ob_get_length()) ob_clean();
        $f = json_decode(file_get_contents('php://input'), true) ?? [];
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = $sesion['instId'];
            $desde  = $f['desde'] ?? null;
            $hasta  = $f['hasta'] ?? null;
            $chkAni = !isset($f['chkAni']) || !empty($f['chkAni']);
            $chkAlo = !isset($f['chkAlo']) || !empty($f['chkAlo']);
            $chkIns = !isset($f['chkIns']) || !empty($f['chkIns']);

            $mapaSaldos = $this->model->getSaldosPorInstitucion($instId);
            $organizacionesRaw = $this->model->getOrganizacionesConDeptos($instId);
            $organizaciones = [];

            $organizationId = filter_var($f['idOrganismo'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            foreach ($organizacionesRaw as $org) {
                if ($organizationId && (int) $org['idOrganismo'] !== $organizationId) {
                    continue;
                }
                $totalesOrg = ['globalDeuda' => 0, 'deudaAnimales' => 0, 'deudaReactivos' => 0, 'deudaAlojamiento' => 0, 'deudaInsumos' => 0, 'totalPagado' => 0];
                $departamentos = [];

                foreach ($org['departamentos'] as $d) {
                    $deptoId = $d['iddeptoA'];
                    $insumosGenerales = $chkIns
                        ? $this->model->getInsumosGenerales($deptoId, $desde, $hasta, (int) $instId)
                        : [];
                    if ($chkIns) {
                        $this->enrichInsumosFacturacionDerivadaSaldo($insumosGenerales, $mapaSaldos, (int) $instId);
                    }
                    $deudaInsumos = 0.0;
                    $pagadoInsumos = 0.0;
                    if ($chkIns) {
                        foreach ($insumosGenerales as $insRow) {
                            if ($this->billingInsumoEsExento($insRow)) {
                                continue;
                            }
                            $deudaInsumos += (float) ($insRow['debe'] ?? 0);
                            $pagadoInsumos += (float) ($insRow['pagado'] ?? 0);
                        }
                    }

                    $protocolosRaw = $this->model->getProtocolosByDepto($deptoId, (int) $instId);
                    $reporte = [];
                    $deudaAnimales = 0;
                    $deudaReactivos = 0;
                    $deudaAlojamiento = 0;
                    $deudaInsumosProtDepto = 0.0;
                    $totalPagadoDepto = $pagadoInsumos;

                    foreach ($protocolosRaw as $p) {
                        $idProt = $p['idprotA'];
                        $formularios = $this->model->getPedidosProtocolo($idProt, $desde, $hasta, $deptoId, (int) $instId);
                        $this->enrichPedidosFacturacionDerivada($formularios, (int) $instId);
                        $alojamientos = $chkAlo
                            ? $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, (int) $instId)
                            : [];
                        $part = $this->partitionProtocoloPedidosAndInsumos(
                            $idProt,
                            $desde,
                            $hasta,
                            $formularios,
                            (int) $instId,
                            $mapaSaldos,
                            $chkIns
                        );
                        $formularios = $part['formularios'];
                        $insumosProt = $part['insumos'];

                        $sumDebeInsProt = 0.0;
                        $sumPagadoInsProt = 0.0;
                        if ($chkIns) {
                            foreach ($insumosProt as $insP) {
                                if ($this->billingInsumoEsExento($insP)) {
                                    continue;
                                }
                                $sumDebeInsProt += (float) ($insP['debe'] ?? 0);
                                $sumPagadoInsProt += (float) ($insP['pagado'] ?? 0);
                            }
                        }

                        if (!empty($formularios) || !empty($alojamientos) || !empty($insumosProt)) {
                            $sumDebeAni = 0;
                            $sumDebeRea = 0;
                            $sumPagadoF = 0;
                            if ($chkAni) {
                                foreach ($formularios as $form) {
                                    if ($this->billingFormularioEsExento($form)) {
                                        continue;
                                    }
                                    $cat = strtolower($form['categoria'] ?? '');
                                    $montoDebe = (float) $form['debe'];
                                    if (strpos($cat, 'reactivo') !== false) {
                                        $sumDebeRea += $montoDebe;
                                    } else {
                                        $sumDebeAni += $montoDebe;
                                    }
                                    $sumPagadoF += (float) $form['pagado'];
                                }
                            }
                            $sumDebeAlo = $chkAlo ? array_sum(array_column($alojamientos, 'debe')) : 0;
                            $sumPagadoAlo = $chkAlo ? array_sum(array_column($alojamientos, 'pagado')) : 0;
                            $uid = $p['IdUsrA'];
                            $reporte[] = [
                                'idProt' => $idProt,
                                'nprotA' => $p['nprotA'],
                                'tituloA' => $p['tituloA'],
                                'investigador' => $p['Investigador'],
                                'idUsr' => $uid,
                                'saldoInv' => (float) ($mapaSaldos[$uid] ?? 0),
                                'deudaAnimales' => $sumDebeAni,
                                'deudaReactivos' => $sumDebeRea,
                                'deudaAlojamiento' => $sumDebeAlo,
                                'deudaInsumos' => $sumDebeInsProt,
                                'formularios' => $formularios,
                                'alojamientos' => $alojamientos,
                                'insumos' => $insumosProt,
                            ];
                            $deudaAnimales += $sumDebeAni;
                            $deudaReactivos += $sumDebeRea;
                            $deudaAlojamiento += $sumDebeAlo;
                            $deudaInsumosProtDepto += $sumDebeInsProt;
                            $totalPagadoDepto += ($sumPagadoF + $sumPagadoAlo + $sumPagadoInsProt);
                        }
                    }

                    $deudaInsumos += $deudaInsumosProtDepto;
                    $totalesDepto = [
                        'globalDeuda' => ($deudaAnimales + $deudaReactivos + $deudaAlojamiento + $deudaInsumos),
                        'deudaAnimales' => $deudaAnimales,
                        'deudaReactivos' => $deudaReactivos,
                        'deudaAlojamiento' => $deudaAlojamiento,
                        'deudaInsumos' => $deudaInsumos,
                        'totalPagado' => $totalPagadoDepto,
                    ];
                    $totalesOrg['globalDeuda'] += $totalesDepto['globalDeuda'];
                    $totalesOrg['deudaAnimales'] += $totalesDepto['deudaAnimales'];
                    $totalesOrg['deudaReactivos'] += $totalesDepto['deudaReactivos'];
                    $totalesOrg['deudaAlojamiento'] += $totalesDepto['deudaAlojamiento'];
                    $totalesOrg['deudaInsumos'] += $totalesDepto['deudaInsumos'];
                    $totalesOrg['totalPagado'] += $totalesDepto['totalPagado'];

                    $tieneActividad = ($totalesDepto['globalDeuda'] > 0.005)
                        || ($totalesDepto['totalPagado'] > 0.005)
                        || $reporte !== []
                        || ($chkIns && $insumosGenerales !== []);

                    if ($tieneActividad) {
                        $departamentos[] = [
                            'iddeptoA' => $deptoId,
                            'NombreDeptoA' => $d['NombreDeptoA'],
                            'totales' => $totalesDepto,
                            'insumosGenerales' => $insumosGenerales,
                            'protocolos' => $reporte,
                        ];
                    }
                }

                if ($departamentos !== []) {
                    $organizaciones[] = [
                        'idOrganismo' => $org['idOrganismo'],
                        'nombre' => $org['nombre'],
                        'totales' => $totalesOrg,
                        'departamentos' => $departamentos,
                    ];
                }
            }

            $scope = $this->normalizeFacturacionDerivacionFiltro($f['facturacionDerivacion'] ?? ($f['facturacion_derivacion'] ?? 'todos'));
            if ($scope !== 'todos') {
                foreach ($organizaciones as $oi => $org) {
                    foreach ($org['departamentos'] as $di => $deptoPayload) {
                        $this->applyFacturacionDerivacionVistaToDeptoStylePayload($organizaciones[$oi]['departamentos'][$di], $scope);
                    }
                    $t = ['globalDeuda' => 0, 'deudaAnimales' => 0, 'deudaReactivos' => 0, 'deudaAlojamiento' => 0, 'deudaInsumos' => 0, 'totalPagado' => 0];
                    foreach ($organizaciones[$oi]['departamentos'] as $d) {
                        foreach (array_keys($t) as $k) {
                            $t[$k] += (float) ($d['totales'][$k] ?? 0);
                        }
                    }
                    $organizaciones[$oi]['totales'] = $t;
                }
            }

            $this->sendSuccess(['organizaciones' => $organizaciones]);
        } catch (\Exception $e) { $this->sendError($e->getMessage()); }
    }

    /**
     * Lista instituciones que han enviado formularios derivados (para selector).
     */
    public function getInstitutionsWithDerived() {
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = (int)$sesion['instId'];
            $list = $this->model->getInstitutionsForInstitutionBillingReport($instId);
            $this->sendSuccess($list);
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    public function getInstitutionReport() {
        if (ob_get_length()) ob_clean();
        $f = json_decode(file_get_contents('php://input'), true) ?? [];
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = (int)$sesion['instId'];
            $desde = $f['desde'] ?? null;
            $hasta = $f['hasta'] ?? null;
            $estadoCobro = $f['estadoCobro'] ?? 'all';
            $idInstitucionSolicitante = $f['idInstitucionSolicitante'] ?? null;
            $origenFacturacion = $f['origenFacturacion'] ?? 'todos';
            $instPage = isset($f['instPage']) ? (int) $f['instPage'] : 0;
            $instPerPage = isset($f['instPerPage']) ? (int) $f['instPerPage'] : 0;
            if ($instPerPage > 0 && $instPage < 1) {
                $instPage = 1;
            }

            $data = $this->model->getInstitutionDerivedReport(
                $instId,
                $desde,
                $hasta,
                $estadoCobro,
                $idInstitucionSolicitante,
                $origenFacturacion,
                $instPerPage > 0 ? $instPage : null,
                $instPerPage > 0 ? $instPerPage : null
            );
            $this->sendSuccess($data);
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    public function getInvestigadorReport() {
        if (ob_get_length()) ob_clean();
        $input = $this->getRequestData();
        
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = $sesion['instId'];
            
            $idUsr  = (int)($input['idUsr']  ?? 0);
            $desde  = $input['desde']  ?? null;
            $hasta  = $input['hasta']  ?? null;

            if (!$idUsr) $this->jsonResponse('error', 'ID de investigador no proporcionado.');

            $role = (int)($sesion['role'] ?? 0);
            $sessionUserId = (int)($sesion['userId'] ?? 0);
            if (!in_array($role, [1, 2, 3, 4, 5, 6, 7], true)) {
                http_response_code(403);
                $this->jsonResponse('error', 'Sin permisos para consultar facturación.');
            }
            if ($role === 3 && $idUsr !== $sessionUserId) {
                $this->jsonResponse('error', 'No tiene permisos para consultar la facturación de otro usuario.');
            }

            $perfil = $this->model->getBasicUserInfo($idUsr, $instId);
            $protocolosRaw = $this->model->getProtocolosByInvestigador($idUsr, $instId);
            
            $reporteProtocolos = [];
            $deudaAniGlobal = 0; $deudaReaGlobal = 0; $deudaAlojGlobal = 0; $totalPagadoGlobal = 0;
            $deudaInsumosProtAcum = 0;
            $mapaSaldos = $this->model->getSaldosPorInstitucion($instId);

            $rangoFechas = ($desde && $hasta);

            foreach ($protocolosRaw as $p) {
                $idProt = (int) $p['idprotA'];
                if ($rangoFechas) {
                    $hayForms = $this->model->protocolTienePedidosEntregadosEnRango($idProt, $desde, $hasta, null, (int) $instId);
                    $hayAloj = $this->model->protocolTieneAlojamientoVisadoEnRango($idProt, $desde, $hasta, (int) $instId);
                    if (!$hayForms && !$hayAloj) {
                        continue;
                    }
                    $formularios = $hayForms ? $this->model->getPedidosProtocolo($idProt, $desde, $hasta, null, (int) $instId) : [];
                    $alojamientos = $hayAloj ? $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, (int) $instId) : [];
                } else {
                    $formularios = $this->model->getPedidosProtocolo($idProt, $desde, $hasta, null, (int) $instId);
                    $alojamientos = $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, (int) $instId);
                }
                $this->enrichPedidosFacturacionDerivada($formularios, (int) $instId);
                $insumosProt = $this->model->getInsumosByProtocolo($idProt, $desde, $hasta, (int) $instId);
                $this->enrichInsumosFacturacionDerivadaSaldo($insumosProt, $mapaSaldos, (int) $instId);

                $sumDebeInsProt = 0.0;
                $sumPagadoInsProt = 0.0;
                foreach ($insumosProt as $insP) {
                    if ($this->billingInsumoEsExento($insP)) {
                        continue;
                    }
                    $sumDebeInsProt += (float)($insP['debe'] ?? 0);
                    $sumPagadoInsProt += (float)($insP['pagado'] ?? 0);
                }

                // Los insumos de pedido (misma consulta que getInsumosByProtocolo) se listan en la tarjeta del protocolo.
                // Excluir por id de formulario — no por texto en categoria (evita falsos positivos si "insumo" aparece en el nombre del tipo).
                $insumoIdsProt = [];
                foreach ($insumosProt as $rowIns) {
                    $ik = (string)($rowIns['id'] ?? $rowIns['idformA'] ?? '');
                    if ($ik !== '') {
                        $insumoIdsProt[$ik] = true;
                    }
                }

                $formulariosFiltrados = [];
                $sumDebeAni = 0; $sumDebeRea = 0; $sumPagadoProt = 0;

                foreach ($formularios as $f) {
                    $fid = (string)($f['id'] ?? '');
                    if ($fid !== '' && isset($insumoIdsProt[$fid])) {
                        continue;
                    }

                    $montoDebe = (float)$f['debe'];
                    $montoPagado = (float)$f['pagado'];
                    $cat = strtolower($f['categoria'] ?? '');

                    if (!$this->billingFormularioEsExento($f)) {
                        if (strpos($cat, 'reactivo') !== false) {
                            $sumDebeRea += $montoDebe;
                        } else {
                            $sumDebeAni += $montoDebe;
                        }
                        $sumPagadoProt += $montoPagado;
                    }
                    $formulariosFiltrados[] = $f;
                }

                // Incluir tarjeta si hay algo facturable del protocolo (incl. solo insumos de pedido, aunque la grilla de animales quede vacía).
                if (!empty($formulariosFiltrados) || !empty($alojamientos) || !empty($insumosProt)) {
                    $sumDebeAloj = array_sum(array_column($alojamientos, 'debe'));
                    $sumPagadoAloj = array_sum(array_column($alojamientos, 'pagado'));

                    $reporteProtocolos[] = [
                        'idProt'           => $idProt,
                        'nprotA'           => $p['nprotA'],
                        'tituloA'          => $p['tituloA'],
                        'investigador'     => $p['Investigador'],
                        'idUsr'            => $idUsr,
                        'saldoInv'         => $perfil['SaldoDinero'], 
                        'deudaAnimales'    => $sumDebeAni,
                        'deudaReactivos'   => $sumDebeRea,
                        'deudaAlojamiento' => $sumDebeAloj,
                        'deudaInsumos'     => $sumDebeInsProt,
                        'formularios'      => $formulariosFiltrados,
                        'alojamientos'     => $alojamientos,
                        'insumos'          => $insumosProt
                    ];

                    $deudaAniGlobal  += $sumDebeAni;
                    $deudaReaGlobal  += $sumDebeRea;
                    $deudaAlojGlobal += $sumDebeAloj;
                    $deudaInsumosProtAcum += $sumDebeInsProt;
                    $totalPagadoGlobal += ($sumPagadoProt + $sumPagadoAloj + $sumPagadoInsProt);
                }
            }

            $insumosGeneralesDirectos = $this->model->getInsumosByUser($idUsr, $instId, $desde, $hasta);
            $this->enrichInsumosFacturacionDerivadaSaldo($insumosGeneralesDirectos, $mapaSaldos, (int) $instId);

            // Solo pedidos de insumo sin vínculo a protocolo (depto 0 / NULL); los de protocolo van en cada tarjeta.
            $insumosGenerales = array_values($insumosGeneralesDirectos);

            $deudaInsDirectos = 0.0;
            $pagadoInsGenerales = 0.0;
            foreach ($insumosGenerales as $ig) {
                if ($this->billingInsumoEsExento($ig)) {
                    continue;
                }
                $deudaInsDirectos += (float)($ig['debe'] ?? 0);
                $pagadoInsGenerales += (float)($ig['pagado'] ?? 0);
            }
            $deudaInsGlobal = $deudaInsDirectos + $deudaInsumosProtAcum;
            $totalPagadoGlobal += $pagadoInsGenerales;

            $scope = $this->normalizeFacturacionDerivacionFiltro($input['facturacionDerivacion'] ?? ($input['facturacion_derivacion'] ?? 'todos'));
            $resp = [
                'perfil' => $perfil,
                'totales' => [
                    'globalDeuda'      => ($deudaAniGlobal + $deudaReaGlobal + $deudaAlojGlobal + $deudaInsGlobal),
                    'deudaAnimales'    => $deudaAniGlobal,
                    'deudaReactivos'   => $deudaReaGlobal,
                    'deudaAlojamiento' => $deudaAlojGlobal,
                    'deudaInsumos'     => $deudaInsGlobal,
                    'totalPagado'      => $totalPagadoGlobal
                ],
                'insumosGenerales' => $insumosGenerales,
                'protocolos'       => $reporteProtocolos
            ];
            $this->applyFacturacionDerivacionVistaToInvestigadorPayload($resp, $scope);
            $this->jsonResponse('success', $resp);
        } catch (\Exception $e) { $this->jsonResponse('error', 'Error al procesar reporte: ' . $e->getMessage()); }
    }

    public function updateBalance() {
        $f = $this->getRequestData() ?: [];
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $idUsr = (int) ($f['idUsr'] ?? 0);
            $monto = (float) ($f['monto'] ?? 0);
            if ($idUsr <= 0) {
                $this->sendError('Usuario inválido.');
            }
            if (abs($monto) < 1e-9) {
                $this->sendError('Monto inválido.');
            }
            $transferId = $f['transferId'] ?? null;
            $comment = $f['comment'] ?? null;
            $pdfKey = isset($f['ComprobantePdfB2Key']) ? (string) $f['ComprobantePdfB2Key'] : null;
            $pdfName = isset($f['ComprobantePdfNombre']) ? (string) $f['ComprobantePdfNombre'] : null;
            $res = $this->model->updateBalance(
                $idUsr,
                $sesion['instId'],
                $monto,
                $sesion['userId'],
                $transferId,
                $comment,
                $pdfKey,
                $pdfName
            );
            if ($res) {
                $this->sendSuccess('Saldo actualizado');
            } else {
                $this->sendError('No se pudo actualizar');
            }
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    /**
     * Compatibilidad: ajuste de saldo vía FormData (POST clásico).
     * Campos: idUsr, monto (positivo suma / negativo resta), opcional comentario|comment, transferId.
     */
    public function ajustarSaldo() {
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $idUsr = isset($_POST['idUsr']) ? (int) $_POST['idUsr'] : 0;
            $monto = isset($_POST['monto']) ? (float) $_POST['monto'] : 0.0;
            if ($idUsr <= 0) {
                $this->sendError('Usuario inválido.');
            }
            if (abs($monto) < 1e-9) {
                $this->sendError('Monto inválido.');
            }
            $rawComment = $_POST['comentario'] ?? ($_POST['comment'] ?? '');
            $comment = is_string($rawComment) ? trim($rawComment) : '';
            if ($comment === '') {
                $comment = null;
            }
            $rawTid = $_POST['transferId'] ?? '';
            $transferId = is_string($rawTid) ? trim($rawTid) : '';
            if ($transferId === '') {
                $transferId = null;
            }
            [$pdfKey, $pdfName] = $this->uploadComprobantePdfIfPresent((int) $sesion['instId']);
            $res = $this->model->updateBalance(
                $idUsr,
                $sesion['instId'],
                $monto,
                $sesion['userId'],
                $transferId,
                $comment,
                $pdfKey,
                $pdfName
            );
            if ($res) {
                Auditoria::log($this->db, 'UPDATE', 'historialpago', 'CARGA_SALDO idUsr=' . $idUsr . ($pdfKey ? ' con comprobante PDF' : ''));
                $this->sendSuccess(['ok' => true, 'ComprobantePdfB2Key' => $pdfKey, 'ComprobantePdfNombre' => $pdfName]);
            }
            $this->sendError('No se pudo actualizar el saldo.');
        } catch (\InvalidArgumentException $e) {
            $this->sendError($e->getMessage());
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    /** POST multipart: IdHistoPago + file comprobante — adjunta PDF a línea existente del historial. */
    public function attachComprobanteHistorial() {
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $idHisto = isset($_POST['IdHistoPago']) ? (int) $_POST['IdHistoPago'] : 0;
            if ($idHisto <= 0) {
                $this->sendError('IdHistoPago inválido.');
            }
            $row = $this->model->getHistorialPagoRow($idHisto, (int) $sesion['instId']);
            if (!$row) {
                $this->sendError('Movimiento no encontrado.');
            }
            [$pdfKey, $pdfName] = $this->uploadComprobantePdfIfPresent((int) $sesion['instId']);
            if (!$pdfKey) {
                $this->sendError('Debe adjuntar un PDF (máx. 150 KB).');
            }
            $ok = $this->model->attachComprobanteHistorial($idHisto, (int) $sesion['instId'], $pdfKey, (string) $pdfName);
            if ($ok) {
                Auditoria::log($this->db, 'UPDATE', 'historialpago', 'Comprobante PDF IdHistoPago=' . $idHisto);
                $this->sendSuccess(['ok' => true, 'ComprobantePdfB2Key' => $pdfKey, 'ComprobantePdfNombre' => $pdfName]);
            }
            $this->sendError('No se pudo guardar el comprobante.');
        } catch (\InvalidArgumentException $e) {
            $this->sendError($e->getMessage());
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    /** GET ?id= — descarga comprobante PDF de una línea del historial (auth Bearer). */
    public function downloadComprobanteHistorial() {
        try {
            $sesion = Auditoria::getDatosSesion();
            $idHisto = isset($_GET['id']) ? (int) $_GET['id'] : 0;
            if ($idHisto <= 0) {
                $this->sendError('Id inválido.');
            }
            $row = $this->model->getHistorialPagoRow($idHisto, (int) $sesion['instId']);
            if (!$row || empty($row['ComprobantePdfB2Key'])) {
                http_response_code(404);
                $this->sendError('Comprobante no encontrado.');
            }
            $key = (string) $row['ComprobantePdfB2Key'];
            if (!ComunicacionArchivoValidacion::clavePerteneceInstitucion($key, 'facturacion', (int) $sesion['instId'])) {
                http_response_code(403);
                $this->sendError('Acceso denegado.');
            }
            $nombre = (string) ($row['ComprobantePdfNombre'] ?? 'comprobante.pdf');
            $b2 = new BackblazeB2('FACTURACION');
            $b2->streamDownloadAttachment($key, $nombre, 'application/pdf', true);
            exit;
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    public function processPayment() {
        $f = $this->getRequestData();
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            if (is_array($f['items'] ?? null) && in_array('ALOJ', array_column($f['items'], 'tipo'), true)) {
                $this->assertAlojamientoBillingStaff($sesion);
            }
            $rawComment = $f['comentario'] ?? ($f['comment'] ?? '');
            $comment = is_string($rawComment) ? trim($rawComment) : '';
            if ($comment === '') {
                $comment = null;
            }
            $rawTid = $f['transferId'] ?? '';
            $transferId = is_string($rawTid) ? trim($rawTid) : '';
            if ($transferId === '') {
                $transferId = null;
            }
            $this->model->processPaymentTransaction(
                $f['idUsr'],
                $f['monto'],
                $f['items'],
                $sesion['instId'],
                $sesion['userId'],
                $transferId,
                $comment
            );
            $this->sendSuccess("Pago procesado");
        } catch (\Exception $e) { $this->sendError($e->getMessage()); }
    }

    /**
     * Registra pago de formularios derivados (facturación por institución).
     */
    public function processPaymentInstitucion() {
        $f = $this->getRequestData();
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $items = $f['items'] ?? [];
            if (empty($items)) {
                $this->sendError('No hay ítems seleccionados para pagar.');
                return;
            }
            $this->model->processPaymentInstitucionDerivada($items, $sesion['instId'], $sesion['userId']);
            $this->sendSuccess("Pago registrado correctamente.");
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    public function ajustarPagoIndividual() {
        $input = $this->getRequestData(); 
        if (!isset($input['id'], $input['monto'], $input['accion'])) $this->jsonResponse('error', 'Datos incompletos');

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $res = $this->model->procesarAjustePago($input['id'], $input['monto'], $input['accion'], $sesion['userId'], $sesion['instId']);
            if ($res) $this->jsonResponse('success', 'Transacción procesada');
            else $this->jsonResponse('error', 'Error de BD');
        } catch (\Exception $e) { $this->jsonResponse('error', $e->getMessage()); }
    }

    public function ajustarPagoInsumo() {
        $input = $this->getRequestData();
        if (!isset($input['id'], $input['monto'], $input['accion'])) $this->jsonResponse('error', 'Datos incompletos');

        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $res = $this->model->procesarAjustePagoInsumo($input['id'], $input['monto'], $input['accion'], $sesion['userId'], $sesion['instId']);
            if ($res) {
                $this->jsonResponse('success', 'Pago de insumo procesado');
            }
            $this->jsonResponse('error', 'Error en base de datos');
        } catch (\Exception $e) {
            $this->jsonResponse('error', $e->getMessage());
        }
    }

    public function ajustarPagoAloj() {
        if (ob_get_length()) ob_clean();
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertAlojamientoBillingStaff($sesion);
            $this->assertBillingWritable($sesion);
            $service = new AlojamientoPaymentService($this->db, $this->model);
            $result = $service->ajustar((array) $this->getRequestData(), (int) $sesion['instId'], (int) $sesion['userId']);
            return $this->jsonResponse('success', $result);
        } catch (\Exception $e) {
            return $this->jsonResponse('error', $e->getMessage());
        }
    }

    public function listActiveProtocols() {
        if (ob_get_length()) ob_clean();
        try {
            $sesion = Auditoria::getDatosSesion();
            $data = $this->model->getActiveProtocols($sesion['instId']);
            $this->jsonResponse('success', $data);
        } catch (\Exception $e) { $this->jsonResponse('error', $e->getMessage()); }
    }

    public function getProtocolReport() {
        $input = $this->getRequestData();
        $idProt = $input['idProt'] ?? 0;
        $desde  = $input['desde']  ?? null;
        $hasta  = $input['hasta']  ?? null;

        if (!$idProt) $this->jsonResponse('error', 'ID de protocolo no proporcionado.');

        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = (int) ($sesion['instId'] ?? 0);
            $info = $this->model->getProtocolHeaderInfo($idProt, $instId);
            $formularios = $this->model->getPedidosProtocolo($idProt, $desde, $hasta, null, $instId > 0 ? $instId : null);
            if ($instId > 0) {
                $this->enrichPedidosFacturacionDerivada($formularios, $instId);
            }
            $alojamientos = $this->model->getAlojamientosProtocolo($idProt, $desde, $hasta, $instId > 0 ? $instId : null);
            $insumos = $this->model->getInsumosByProtocolo($idProt, $desde, $hasta, $instId > 0 ? $instId : null);
            if ($instId > 0) {
                $mapaSaldosProt = $this->model->getSaldosPorInstitucion($instId);
                $this->enrichInsumosFacturacionDerivadaSaldo($insumos, $mapaSaldosProt, $instId);
            }

            $insumoIdsSet = [];
            foreach ($insumos as $rowIns) {
                $ik = (string)($rowIns['id'] ?? $rowIns['idformA'] ?? '');
                if ($ik !== '') {
                    $insumoIdsSet[$ik] = true;
                }
            }

            // Los insumos de pedido van en $insumos; la grilla principal = animales/reactivos (exclusión por id, no por texto).
            $formulariosFiltrados = [];

            foreach ($formularios as $f) {
                $fid = (string)($f['id'] ?? '');
                if ($fid !== '' && isset($insumoIdsSet[$fid])) {
                    continue;
                }

                $formulariosFiltrados[] = $f;
            }

            $scope = $this->normalizeFacturacionDerivacionFiltro($input['facturacionDerivacion'] ?? ($input['facturacion_derivacion'] ?? 'todos'));
            $blocks = [
                'formularios' => $formulariosFiltrados,
                'alojamientos' => $alojamientos,
                'insumos' => $insumos,
            ];
            $this->applyFacturacionDerivacionVistaToProtocolReport($blocks, $scope);

            $this->jsonResponse('success', [
                'info' => $info,
                'formularios' => $blocks['formularios'],
                'alojamientos' => $blocks['alojamientos'],
                'insumos' => $blocks['insumos'],
                'totales' => $blocks['totales'],
            ]);
        } catch (\Exception $e) { $this->jsonResponse('error', $e->getMessage()); }
    }

    public function getAnimalDetail($id) {
        try {
            $sesion = Auditoria::getDatosSesion();
            $data = $this->model->getAnimalDetailById($id, $sesion['instId']);
            if (!$data) {
                $this->jsonResponse('error', 'El registro ' . $id . ' no existe en el sistema.');
                return;
            }
            $this->jsonResponse('success', $this->withTotalUndo('ANIMAL', (int) $id, $sesion, $data));
        } catch (\Exception $e) { $this->jsonResponse('error', 'Error interno: ' . $e->getMessage()); }
    }

    public function getReactiveDetail($id) {
        try {
            $sesion = Auditoria::getDatosSesion();
            $data = $this->model->getReactiveDetailById($id, $sesion['instId']);
            if (!$data) return $this->jsonResponse('error', 'No se encontró el reactivo solicitado.');
            return $this->jsonResponse('success', $this->withTotalUndo('REACTIVO', (int) $id, $sesion, $data));
        } catch (\Exception $e) { return $this->jsonResponse('error', 'Error interno: ' . $e->getMessage()); }
    }

    public function getInsumoDetail($id) {
        try {
            $sesion = Auditoria::getDatosSesion();
            $data = $this->model->getInsumoDetailById($id, $sesion['instId']);
            if (!$data) return $this->jsonResponse('error', 'No se encontraron datos para el insumo #' . $id);
            return $this->jsonResponse('success', $this->withTotalUndo('INSUMO', (int) $id, $sesion, $data));
        } catch (\Exception $e) { return $this->jsonResponse('error', 'Error en el servidor: ' . $e->getMessage()); }
    }

    public function updateInsumoLinePrecio() {
        $input = $this->getRequestData();
        if (!isset($input['idForminsumo'], $input['precio_unitario'])) {
            return $this->jsonResponse('error', 'Datos incompletos (idForminsumo, precio_unitario).');
        }
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $this->model->updateInsumoLinePrecioMomento(
                (int)$input['idForminsumo'],
                (float)$input['precio_unitario'],
                (int)$sesion['instId'],
                (int)$sesion['userId']
            );
            return $this->jsonResponse('success', ['ok' => true]);
        } catch (\InvalidArgumentException $e) {
            return $this->jsonResponse('error', $e->getMessage());
        } catch (\RuntimeException $e) {
            return $this->jsonResponse('error', $e->getMessage());
        } catch (\Exception $e) {
            return $this->jsonResponse('error', $e->getMessage());
        }
    }

    public function getAlojamientoDetail($id) {
        if (ob_get_length()) ob_clean();
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertAlojamientoBillingStaff($sesion);
            $service = new AlojamientoPaymentService($this->db, $this->model);
            $data = $service->getDetalle((int) $id, (int) $sesion['instId']);
            return $this->jsonResponse('success', $this->withTotalUndo('ALOJ', (int) $id, $sesion, $data));
        } catch (\Exception $e) {
            return $this->jsonResponse('error', $e->getMessage());
        }
    }

    public function updateAlojamiento() {
        $f = $this->getRequestData();
        if (!isset($f['historia'], $f['dias'], $f['total'], $f['pago'])) {
            return $this->jsonResponse('error', 'Datos incompletos (historia, días, total, pago).');
        }
        try {
            $sesion = Auditoria::getDatosSesion();
            $this->assertBillingWritable($sesion);
            $ok = $this->model->updateLegacyAlojamientoModal(
                (int)$f['historia'],
                (int)$sesion['instId'],
                $f['dias'],
                $f['total'],
                $f['pago'],
                (int) $sesion['userId']
            );
            if (!$ok) {
                return $this->jsonResponse('error', 'No se pudo actualizar el registro.');
            }
            return $this->jsonResponse('success', ['ok' => true]);
        } catch (\Exception $e) {
            return $this->jsonResponse('error', $e->getMessage());
        }
    }

    public function updateAlojamientoPrecio() {
        return $this->saveOrUndoBillingTotal('ALOJ', 'historia');
    }

    public function updateAnimal() {
        return $this->saveOrUndoBillingTotal('ANIMAL', 'id');
    }

    public function updateReactive() {
        return $this->saveOrUndoBillingTotal('REACTIVO', 'id');
    }

    public function updateInsumo() {
        return $this->saveOrUndoBillingTotal('INSUMO', 'id');
    }

    private function canEditBillingTotal(array $session): bool
    {
        return AccountingAudit::canWrite($session) && (int) ($session['instId'] ?? 0) > 0;
    }

    private function withTotalUndo(string $kind, int $id, array $session, array $data): array
    {
        header('Cache-Control: private, no-store');
        $data['solo_lectura'] = !$this->canEditBillingTotal($session);
        if (!$data['solo_lectura'] && (int) ($data['es_facturacion_derivada'] ?? 0) !== 1
            && (int) ($data['is_exento'] ?? $data['exento'] ?? 0) !== 1) {
            try {
                $service = new BillingTotalUndoService($this->db, $this->model);
                $data['total_undo'] = $service->availability($kind, (int) $session['instId'], $id, (int) $session['userId']);
            } catch (\Throwable $e) {
                // If checking the undo fails, the existing detail can still be read.
                error_log('GROBO billing undo availability: ' . get_class($e));
            }
        }
        return $data;
    }

    private function saveOrUndoBillingTotal(string $kind, string $idField)
    {
        try {
            $session = Auditoria::getDatosSesion();
            if (!$this->canEditBillingTotal($session)) {
                http_response_code(403);
                return $this->jsonResponse('error', ['code' => 'billing_fijar_sin_permiso', 'message' => 'Sin permiso para cambiar el total.']);
            }
            $data = $this->getRequestData();
            $id = filter_var($data[$idField] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $undo = is_array($data) && array_key_exists('undo_change_id', $data);
            $changeId = filter_var($data['undo_change_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $amount = $data['total'] ?? null;
            if (!$id || ($undo ? (!$changeId || array_key_exists('total', $data)) : !is_numeric($amount))) {
                throw new \InvalidArgumentException('billing_fijar_invalido');
            }
            $service = new BillingTotalUndoService($this->db, $this->model);
            $inst = (int) $session['instId'];
            $actor = (int) $session['userId'];
            if ($undo) {
                $service->revert($kind, $inst, $id, $actor, $changeId);
            } else {
                $service->save($kind, $inst, $id, $actor, (float) $amount);
            }
            return $this->jsonResponse('success', ['ok' => true]);
        } catch (AuthenticationException $e) {
            http_response_code(401);
            return $this->jsonResponse('error', 'Sesión expirada o credencial de seguridad inválida.');
        } catch (\Throwable $e) {
            $code = $e->getMessage();
            if ($code === 'billing_undo_unavailable') {
                http_response_code(409);
            } elseif (!in_array($code, [
                'billing_fijar_invalido', 'billing_fijar_exento', 'billing_fijar_menor_pagado',
                'billing_fijar_sin_permiso', 'billing_fijar_aloj_no_encontrado', 'billing_fijar_form_no_encontrado',
                'billing_fijar_derivada', 'billing_fijar_destino_derivacion', 'billing_undo_snapshot_too_large',
            ], true)) {
                error_log('GROBO billing total: ' . get_class($e));
                $code = 'billing_fijar_error_generico';
            }
            return $this->jsonResponse('error', ['code' => $code, 'message' => $code]);
        }
    }

    public function getInvestigatorBalance($id) {
        try {
            $sesion = Auditoria::getDatosSesion();
            $saldo = $this->model->getSaldoByInvestigador($id, $sesion['instId']);
            return $this->jsonResponse('success', ['SaldoDinero' => $saldo]);
        } catch (\Exception $e) { return $this->jsonResponse('error', 'Error al obtener saldo: ' . $e->getMessage()); }
    }

    public function getDeptosDerivacionOrigenes() {
        if (ob_get_length()) {
            ob_clean();
        }
        header('Content-Type: application/json');
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = (int) ($sesion['instId'] ?? 0);
            if ($instId <= 0) {
                $this->sendError('Institución no válida.');
                return;
            }
            $map = $this->model->getMapDeptoOrigenesDerivacionPendiente($instId);
            $idUsrDerivados = $this->model->getIdsUsuariosDerivacionPendiente($instId);
            $idProtDerivados = $this->model->getIdsProtocolosDerivacionPendiente($instId);
            $deptoIdsDerivados = array_map('intval', array_keys($map));
            sort($deptoIdsDerivados);
            $tieneDerivadosPendientes = $map !== [] || $idUsrDerivados !== [] || $idProtDerivados !== [];
            $deptoIdsLocal = $this->model->getIdsDeptosFacturacionLocalPendienteOEntregada($instId);
            $idUsrLocal = $this->model->getIdsUsuariosFacturacionLocalPendienteOEntregada($instId);
            $idProtLocal = $this->model->getIdsProtocolosFacturacionLocalPendienteOEntregada($instId);
            $deptoIdsFormularios = $this->model->getIdsDeptosConFormularioEntregadoEnInstitucion($instId);
            $idUsrFormularios = $this->model->getIdsUsuariosConFormularioEntregadoEnInstitucion($instId);
            $idProtFormularios = $this->model->getIdsProtocolosConFormularioEntregadoEnInstitucion($instId);
            $mapUsrDerivados = $this->model->getMapUsuarioOrigenesDerivacionPendiente($instId);
            $mapProtDerivados = $this->model->getMapProtocoloOrigenesDerivacionPendiente($instId);
            $this->sendSuccess([
                'map' => $map,
                'deptoIdsDerivados' => $deptoIdsDerivados,
                'idUsrDerivados' => $idUsrDerivados,
                'idProtDerivados' => $idProtDerivados,
                'tieneDerivadosPendientes' => $tieneDerivadosPendientes,
                'deptoIdsLocal' => $deptoIdsLocal,
                'idUsrLocal' => $idUsrLocal,
                'idProtLocal' => $idProtLocal,
                'deptoIdsFormularios' => $deptoIdsFormularios,
                'idUsrFormularios' => $idUsrFormularios,
                'idProtFormularios' => $idProtFormularios,
                'mapUsrDerivados' => $mapUsrDerivados,
                'mapProtDerivados' => $mapProtDerivados,
            ]);
        } catch (\Exception $e) {
            $this->sendError($e->getMessage());
        }
    }

    /**
     * facturacionDerivacion: todos | derivados | institucionales (excluye facturación institucional por red).
     */
    private function normalizeFacturacionDerivacionFiltro($raw): string {
        $s = is_string($raw) ? strtolower(trim($raw)) : '';
        if ($s === 'derivados' || $s === 'institucionales') {
            return $s;
        }
        return 'todos';
    }

    private function billingRowEsFacturacionDerivada(array $row): bool {
        return (int) ($row['es_facturacion_derivada'] ?? 0) === 1;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function filterFilasPorAlcanceFacturacionDerivada(array &$rows, string $scope): void {
        if ($scope === 'todos') {
            return;
        }
        $soloDeriv = ($scope === 'derivados');
        $rows = array_values(array_filter($rows, function (array $r) use ($soloDeriv) {
            $d = $this->billingRowEsFacturacionDerivada($r);
            return $soloDeriv ? $d : !$d;
        }));
    }

    /**
     * Misma forma que getDeptoReport: totales, insumosGenerales, protocolos[].
     */
    private function applyFacturacionDerivacionVistaToDeptoStylePayload(array &$payload, string $scope): void {
        if ($scope === 'todos') {
            return;
        }
        $this->filterFilasPorAlcanceFacturacionDerivada($payload['insumosGenerales'], $scope);
        $prots = &$payload['protocolos'];
        foreach ($prots as $i => $prot) {
            $forms = $prot['formularios'] ?? [];
            $this->filterFilasPorAlcanceFacturacionDerivada($forms, $scope);
            $prots[$i]['formularios'] = $forms;
            if ($scope === 'derivados') {
                $prots[$i]['alojamientos'] = [];
            }
        }
        $payload['protocolos'] = array_values(array_filter($prots, function ($prot) {
            return !empty($prot['formularios']) || !empty($prot['alojamientos']);
        }));
        $this->rebuildDeptoProtocolCardAggregates($payload);
        $this->rebuildDeptoReportTotalesGlobales($payload);
    }

    private function rebuildDeptoProtocolCardAggregates(array &$payload): void {
        foreach ($payload['protocolos'] as $i => $prot) {
            $sumDebeAni = 0.0;
            $sumDebeRea = 0.0;
            $sumPagadoF = 0.0;
            foreach ($prot['formularios'] ?? [] as $form) {
                if ($this->billingFormularioEsExento($form)) {
                    continue;
                }
                $cat = strtolower($form['categoria'] ?? '');
                $m = (float) ($form['debe'] ?? 0);
                if (strpos($cat, 'reactivo') !== false) {
                    $sumDebeRea += $m;
                } else {
                    $sumDebeAni += $m;
                }
                $sumPagadoF += (float) ($form['pagado'] ?? 0);
            }
            $sumDebeAlo = array_sum(array_column($prot['alojamientos'] ?? [], 'debe'));
            $sumPagadoAlo = array_sum(array_column($prot['alojamientos'] ?? [], 'pagado'));
            $payload['protocolos'][$i]['deudaAnimales'] = $sumDebeAni;
            $payload['protocolos'][$i]['deudaReactivos'] = $sumDebeRea;
            $payload['protocolos'][$i]['deudaAlojamiento'] = $sumDebeAlo;
        }
    }

    private function rebuildDeptoReportTotalesGlobales(array &$payload): void {
        $ins = $payload['insumosGenerales'] ?? [];
        $deudaInsumos = 0.0;
        $pagadoInsumos = 0.0;
        foreach ($ins as $insRow) {
            if ($this->billingInsumoEsExento($insRow)) {
                continue;
            }
            $deudaInsumos += (float) ($insRow['debe'] ?? 0);
            $pagadoInsumos += (float) ($insRow['pagado'] ?? 0);
        }
        $deudaAnimales = 0.0;
        $deudaReactivos = 0.0;
        $deudaAlojamiento = 0.0;
        $totalPagadoGlobal = $pagadoInsumos;
        foreach ($payload['protocolos'] ?? [] as $prot) {
            foreach ($prot['formularios'] ?? [] as $form) {
                if ($this->billingFormularioEsExento($form)) {
                    continue;
                }
                $cat = strtolower($form['categoria'] ?? '');
                $m = (float) ($form['debe'] ?? 0);
                if (strpos($cat, 'reactivo') !== false) {
                    $deudaReactivos += $m;
                } else {
                    $deudaAnimales += $m;
                }
                $totalPagadoGlobal += (float) ($form['pagado'] ?? 0);
            }
            foreach ($prot['alojamientos'] ?? [] as $a) {
                $deudaAlojamiento += (float) ($a['debe'] ?? 0);
                $totalPagadoGlobal += (float) ($a['pagado'] ?? 0);
            }
        }
        $payload['totales'] = [
            'globalDeuda' => ($deudaAnimales + $deudaReactivos + $deudaAlojamiento + $deudaInsumos),
            'deudaAnimales' => $deudaAnimales,
            'deudaReactivos' => $deudaReactivos,
            'deudaAlojamiento' => $deudaAlojamiento,
            'deudaInsumos' => $deudaInsumos,
            'totalPagado' => $totalPagadoGlobal,
        ];
    }

    private function applyFacturacionDerivacionVistaToInvestigadorPayload(array &$out, string $scope): void {
        if ($scope === 'todos') {
            return;
        }
        foreach ($out['protocolos'] as $i => $prot) {
            $forms = $prot['formularios'] ?? [];
            $this->filterFilasPorAlcanceFacturacionDerivada($forms, $scope);
            $out['protocolos'][$i]['formularios'] = $forms;
            $insP = $prot['insumos'] ?? [];
            $this->filterFilasPorAlcanceFacturacionDerivada($insP, $scope);
            $out['protocolos'][$i]['insumos'] = $insP;
            if ($scope === 'derivados') {
                $out['protocolos'][$i]['alojamientos'] = [];
            }
        }
        $out['protocolos'] = array_values(array_filter($out['protocolos'], function ($p) {
            return !empty($p['formularios']) || !empty($p['alojamientos']) || !empty($p['insumos']);
        }));
        $insG = &$out['insumosGenerales'];
        $this->filterFilasPorAlcanceFacturacionDerivada($insG, $scope);
        $this->rebuildInvestigadorProtocolCardAggregates($out);
        $this->rebuildInvestigadorTotalesGlobales($out);
    }

    private function rebuildInvestigadorProtocolCardAggregates(array &$payload): void {
        foreach ($payload['protocolos'] as $i => $prot) {
            $sumDebeAni = 0.0;
            $sumDebeRea = 0.0;
            $sumPagadoProt = 0.0;
            foreach ($prot['formularios'] ?? [] as $form) {
                if ($this->billingFormularioEsExento($form)) {
                    continue;
                }
                $cat = strtolower($form['categoria'] ?? '');
                $m = (float) ($form['debe'] ?? 0);
                if (strpos($cat, 'reactivo') !== false) {
                    $sumDebeRea += $m;
                } else {
                    $sumDebeAni += $m;
                }
                $sumPagadoProt += (float) ($form['pagado'] ?? 0);
            }
            $sumDebeAloj = array_sum(array_column($prot['alojamientos'] ?? [], 'debe'));
            $sumPagadoAloj = array_sum(array_column($prot['alojamientos'] ?? [], 'pagado'));
            $sumDebeIns = 0.0;
            $sumPagadoIns = 0.0;
            foreach ($prot['insumos'] ?? [] as $insP) {
                if ($this->billingInsumoEsExento($insP)) {
                    continue;
                }
                $sumDebeIns += (float) ($insP['debe'] ?? 0);
                $sumPagadoIns += (float) ($insP['pagado'] ?? 0);
            }
            $payload['protocolos'][$i]['deudaAnimales'] = $sumDebeAni;
            $payload['protocolos'][$i]['deudaReactivos'] = $sumDebeRea;
            $payload['protocolos'][$i]['deudaAlojamiento'] = $sumDebeAloj;
            $payload['protocolos'][$i]['deudaInsumos'] = $sumDebeIns;
        }
    }

    private function rebuildInvestigadorTotalesGlobales(array &$out): void {
        $deudaAniGlobal = 0.0;
        $deudaReaGlobal = 0.0;
        $deudaAlojGlobal = 0.0;
        $totalPagadoGlobal = 0.0;
        $deudaInsumosProtAcum = 0.0;
        foreach ($out['protocolos'] as $prot) {
            foreach ($prot['formularios'] ?? [] as $form) {
                if ($this->billingFormularioEsExento($form)) {
                    continue;
                }
                $cat = strtolower($form['categoria'] ?? '');
                $m = (float) ($form['debe'] ?? 0);
                if (strpos($cat, 'reactivo') !== false) {
                    $deudaReaGlobal += $m;
                } else {
                    $deudaAniGlobal += $m;
                }
                $totalPagadoGlobal += (float) ($form['pagado'] ?? 0);
            }
            foreach ($prot['alojamientos'] ?? [] as $a) {
                $deudaAlojGlobal += (float) ($a['debe'] ?? 0);
                $totalPagadoGlobal += (float) ($a['pagado'] ?? 0);
            }
            foreach ($prot['insumos'] ?? [] as $insP) {
                if ($this->billingInsumoEsExento($insP)) {
                    continue;
                }
                $deudaInsumosProtAcum += (float) ($insP['debe'] ?? 0);
                $totalPagadoGlobal += (float) ($insP['pagado'] ?? 0);
            }
        }
        $deudaInsDirectos = 0.0;
        $pagadoInsGenerales = 0.0;
        foreach ($out['insumosGenerales'] ?? [] as $ig) {
            if ($this->billingInsumoEsExento($ig)) {
                continue;
            }
            $deudaInsDirectos += (float) ($ig['debe'] ?? 0);
            $pagadoInsGenerales += (float) ($ig['pagado'] ?? 0);
        }
        $deudaInsGlobal = $deudaInsDirectos + $deudaInsumosProtAcum;
        $totalPagadoGlobal += $pagadoInsGenerales;
        $out['totales'] = [
            'globalDeuda' => ($deudaAniGlobal + $deudaReaGlobal + $deudaAlojGlobal + $deudaInsGlobal),
            'deudaAnimales' => $deudaAniGlobal,
            'deudaReactivos' => $deudaReaGlobal,
            'deudaAlojamiento' => $deudaAlojGlobal,
            'deudaInsumos' => $deudaInsGlobal,
            'totalPagado' => $totalPagadoGlobal,
        ];
    }

    private function applyFacturacionDerivacionVistaToProtocolReport(array &$blocks, string $scope): void {
        if (!isset($blocks['formularios']) || !is_array($blocks['formularios'])) {
            $blocks['formularios'] = [];
        }
        if (!isset($blocks['insumos']) || !is_array($blocks['insumos'])) {
            $blocks['insumos'] = [];
        }
        if (!isset($blocks['alojamientos']) || !is_array($blocks['alojamientos'])) {
            $blocks['alojamientos'] = [];
        }
        if ($scope !== 'todos') {
            $this->filterFilasPorAlcanceFacturacionDerivada($blocks['formularios'], $scope);
            $this->filterFilasPorAlcanceFacturacionDerivada($blocks['insumos'], $scope);
            if ($scope === 'derivados') {
                $blocks['alojamientos'] = [];
            }
        }
        $formularios = $blocks['formularios'] ?? [];
        $alojList = $blocks['alojamientos'] ?? [];
        $insList = $blocks['insumos'] ?? [];
        $deudaAni = 0.0;
        $deudaRea = 0.0;
        $pagadoTotal = 0.0;
        foreach ($formularios as $f) {
            $cat = strtolower($f['categoria'] ?? '');
            if (strpos($cat, 'reactivo') !== false) {
                $deudaRea += (float) $f['debe'];
            } else {
                $deudaAni += (float) $f['debe'];
            }
            $pagadoTotal += (float) $f['pagado'];
        }
        $deudaAloj = array_sum(array_column($alojList, 'debe'));
        $pagadoTotal += array_sum(array_column($alojList, 'pagado'));
        $deudaInsumos = array_sum(array_column($insList, 'debe'));
        $pagadoTotal += array_sum(array_column($insList, 'pagado'));
        $blocks['formularios'] = $formularios;
        $blocks['alojamientos'] = $alojList;
        $blocks['insumos'] = $insList;
        $blocks['totales'] = [
            'deudaAnimales' => $deudaAni,
            'deudaReactivos' => $deudaRea,
            'deudaAlojamiento' => $deudaAloj,
            'deudaInsumos' => $deudaInsumos,
            'deudaTotal' => ($deudaAni + $deudaRea + $deudaAloj + $deudaInsumos),
            'totalPagado' => $pagadoTotal,
        ];
    }

    private function sendSuccess($data) { header('Content-Type: application/json'); echo json_encode(['status' => 'success', 'data' => $data]); exit; }
    private function sendError($message) { header('Content-Type: application/json'); echo json_encode(['status' => 'error', 'message' => $message]); exit; }
    private function jsonResponse($status, $data = null) {
        header('Content-Type: application/json');
        $message = '';
        $errorCode = null;
        $bodyData = null;
        if ($status === 'success') {
            $bodyData = $data;
        } elseif (is_array($data)) {
            $message = (string) ($data['message'] ?? 'Error');
            $errorCode = isset($data['code']) ? (string) $data['code'] : null;
        } else {
            $message = (string) ($data ?? '');
        }
        echo json_encode([
            'status' => $status,
            'data' => $bodyData,
            'message' => $message,
            'error_code' => $errorCode,
        ]);
        exit;
    }
    private function getRequestData() { return json_decode(file_get_contents('php://input'), true); }
    /** Filtros de auditoría válidos para paginación y exportación. */
    private function auditHistoryFilters(): array {
        return [
            'type'=>$_GET['type'] ?? 'all',
            'column'=>$_GET['column'] ?? 'all',
            'search'=>$_GET['search'] ?? '',
            'user_id'=>$_GET['user_id'] ?? 0,
        ];
    }

    /**
     * GET /billing/audit-history-csv: exportación explícita, con permisos.
     * No carga el historial completo en el navegador, no cambia saldos.
     */
    public function exportAuditHistoryCsv() {
        if (ob_get_length()) ob_clean();
        try {
            $session = Auditoria::getDatosSesion();
            if (!in_array((int)($session['role'] ?? 0), [1, 2, 4, 5, 6, 7], true)) {
                http_response_code(403);
                $this->jsonResponse('error', 'Sin permisos para exportar el historial.');
            }
            $movements = ($_GET['movements'] ?? '') === '1';
            $reader = $movements ? new AccountingMovementReader($this->db) : new BillingAuditReader($this->db);
            $cursor = $reader->cursor((int)($session['instId'] ?? 0), $this->auditHistoryFilters());
        } catch (\App\Utils\AuthenticationException $e) {
            \App\Utils\ApiExceptionHandler::respond($e);
            return;
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            $this->jsonResponse('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('GROBO audit export: ' . get_class($e));
            http_response_code(500);
            $this->jsonResponse('error', 'No se pudo preparar la exportación.');
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="GROBO_Historial_' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        if ($movements) {
            fputcsv($out, ['Movimiento', 'Fecha y hora', 'Tipo', 'Operación', 'Concepto', 'Referencia', 'Monto', 'Anterior', 'Nuevo',
                'Realizado por', 'Perfil al momento del cambio', 'Cuenta afectada', 'Transferencia', 'Comentario', 'Comprobante', 'Detalle'], ';');
        } else {
            fputcsv($out, ['ID','Fecha','Administrador','Investigador','Tipo','Referencia','Transferencia','Comentario','Monto'], ';');
        }
        while (($row = $cursor->fetch(\PDO::FETCH_ASSOC)) !== false) {
            // Evitar fórmulas arbitrarias al abrir nombres o comentarios en Excel.
            $safe = static function ($text) {
                $v = str_replace(["\r","\n","\t"], ' ', (string)($text ?? ''));
                return preg_match('/^\s*[=+@-]/u', $v) ? "'" . $v : $v;
            };
            if ($movements) {
                fputcsv($out, [
                    $safe($row['source'] . '-' . $row['movement_id']), $safe($row['event_date']),
                    $safe($row['kind']), $safe($row['operation']), $safe($row['concept']),
                    $safe($row['reference_id'] ? $row['reference_type'] . ' #' . $row['reference_id'] : null),
                    is_numeric($row['amount']) ? (float) $row['amount'] : '',
                    is_numeric($row['previous_amount']) ? (float) $row['previous_amount'] : '',
                    is_numeric($row['new_amount']) ? (float) $row['new_amount'] : '',
                    $safe($row['actor'] ?: ($row['actor_id'] ? '#' . $row['actor_id'] : 'No registrado')),
                    $safe([1=>'GeckoDev', 2=>'Superadmin', 4=>'Admin', 5=>'Asistente', 6=>'Laboratorio'][(int) ($row['actor_role'] ?? 0)] ?? null),
                    $safe($row['affected'] ?: ($row['affected_id'] ? '#' . $row['affected_id'] : null)),
                    $safe($row['transfer']), $safe($row['note']), $safe($row['receipt']), $safe($row['detail']),
                ], ';');
                continue;
            }
            fputcsv($out, [
                (int)($row['IdHistoPago'] ?? 0),
                $safe($row['fecha'] ?? ''),
                $safe($row['AdminCompleto'] ?? ''),
                $safe($row['UsrCompleto'] ?? ''),
                $safe($row['TipoHistorial'] ?? ''),
                (int)($row['IdFormA'] ?? 0),
                $safe($row['IdentificadorTransferencia'] ?? ''),
                $safe($row['Comentario'] ?? ''),
                (float)($row['Monto'] ?? 0),
            ], ';');
        }
        fclose($out);
        exit;
    }

    public function getAuditHistory() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        try {
            $sesion = Auditoria::getDatosSesion();
            if (!in_array((int)($sesion['role'] ?? 0), [1, 2, 4, 5, 6, 7], true)) {
                http_response_code(403);
                $this->jsonResponse('error', 'Sin permisos para el historial contable.');
            }
            if (($_GET['movements'] ?? '') === '1') {
                $reader = new AccountingMovementReader($this->db);
                $page = $reader->page((int) $sesion['instId'], $this->auditHistoryFilters(),
                    (int) ($_GET['page'] ?? 1), (int) ($_GET['per_page'] ?? 15));
                header('Cache-Control: private, no-store, max-age=0');
                $rows = $page['rows'];
                unset($page['rows']);
                echo json_encode(['status' => 'success', 'data' => $rows, 'pagination' => $page], JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }
            // Solicitud paginada moderna; se conserva la respuesta legacy de
            // lista completa para integraciones antiguas hasta migrarlas.
            if (($_GET['paged'] ?? '') === '1') {
                $reader = new BillingAuditReader($this->db);
                $started = microtime(true);
                $page = $reader->page(
                    (int)$sesion['instId'],
                    $this->auditHistoryFilters(),
                    (int)($_GET['page'] ?? 1),
                    (int)($_GET['per_page'] ?? 15)
                );
                header('Cache-Control: private, no-store, max-age=0');
                header('Server-Timing: audit-db;dur=' . round((microtime(true) - $started) * 1000, 1));
                echo json_encode([
                    'status' => 'success',
                    'data' => $page['rows'],
                    'pagination' => [
                        'page'=>$page['page'],
                        'per_page'=>$page['per_page'],
                        'pages'=>$page['pages'],
                        'total'=>$page['total'],
                    ],
                ]);
                exit;
            }
            $data = $this->model->getFinancialAudit($sesion['instId']);
            $this->jsonResponse('success', $data);
        } catch (\App\Utils\AuthenticationException $e) {
            \App\Utils\ApiExceptionHandler::respond($e);
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            $this->jsonResponse('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('GROBO audit history: ' . get_class($e));
            http_response_code(500);
            $this->jsonResponse('error', 'No se pudo cargar el historial contable.');
        }
    }

    /**
     * Popup historial de saldo: movimientos de saldo (CARGA_SALDO) vs pagos (liquidaciones/ajustes) separados.
     * GET /billing/saldo-historial?idUsr=..&from=YYYY-MM-DD&to=YYYY-MM-DD&scope=investigador|depto|protocolo&refId=..
     */
    public function getSaldoHistorial() {
        if (ob_get_length()) ob_clean();
        header('Content-Type: application/json');
        try {
            $sesion = Auditoria::getDatosSesion();
            $instId = (int) $sesion['instId'];
            if (!in_array((int)($sesion['role'] ?? 0), [1, 2, 3, 4, 5, 6, 7], true)) {
                http_response_code(403);
                $this->jsonResponse('error', 'Sin permisos para consultar saldos.');
            }

            $idUsr = isset($_GET['idUsr']) ? (int) $_GET['idUsr'] : 0;
            if ($idUsr <= 0) {
                $this->jsonResponse('error', 'Usuario inválido.');
            }
            if ((int)($sesion['role'] ?? 0) === 3 && $idUsr !== (int)($sesion['userId'] ?? 0)) {
                http_response_code(403);
                $this->jsonResponse('error', 'Solo puede consultar sus propios movimientos.');
            }
            $from = !empty($_GET['from']) ? (string) $_GET['from'] : null;
            $to = !empty($_GET['to']) ? (string) $_GET['to'] : null;
            $scope = !empty($_GET['scope']) ? strtolower(trim((string) $_GET['scope'])) : 'investigador';
            $refId = isset($_GET['refId']) && $_GET['refId'] !== '' ? (int) $_GET['refId'] : null;

            if ($scope === 'depto' && ($refId === null || $refId <= 0)) {
                $this->jsonResponse('error', 'Se requiere un departamento válido (refId) para el historial por área.');
            }
            if ($scope === 'protocolo' && ($refId === null || $refId <= 0)) {
                $this->jsonResponse('error', 'Se requiere un protocolo válido (refId) para el historial por protocolo.');
            }

            $split = $this->model->getSaldoHistorialSplit($instId, $idUsr, $from, $to, $scope, $refId);
            $saldo = $this->model->getSaldoByInvestigador($idUsr, $instId);
            $this->jsonResponse('success', [
                'saldo' => $saldo,
                'movimientos_saldo' => $split['movimientos_saldo'] ?? [],
                'pagos' => $split['pagos'] ?? [],
            ]);
        } catch (\Exception $e) {
            $this->jsonResponse('error', $e->getMessage());
        }
    }
}
