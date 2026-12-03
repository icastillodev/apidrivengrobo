<?php
namespace App\Models\Depto;

use PDO;

class DeptoModel {
    
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

    public function getAllByInstitution($instId) {
        $sql = "SELECT d.iddeptoA, d.NombreDeptoA, d.externodepto,
                o.IdOrganismo AS idOrganismo, o.NombreOrganismoSimple, o.externoorganismo
                FROM departamentoe d 
                LEFT JOIN organismoe o ON d.organismopertenece = o.IdOrganismo AND o.IdInstitucion = d.IdInstitucion
                WHERE d.IdInstitucion = ? 
                ORDER BY d.NombreDeptoA ASC";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$instId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}