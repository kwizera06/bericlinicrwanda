<?php
// includes/removed_insurers.php — insurers deleted by migrations/tariff_feb2026_final.php.

/** Patient share (%) of a deleted insurer, so its old invoices keep their split; null when the insurer was not deleted. */
function removedInsurerCopay(PDO $pdo, int $patientId, int $companyId): ?float {
    try {
        $q = $pdo->prepare("SELECT 1 FROM insurance_companies_removed_feb2026 r WHERE r.id = ? AND NOT EXISTS (SELECT 1 FROM insurance_companies c WHERE c.id = r.id)");
        $q->execute([$companyId]);
        if (!$q->fetchColumn()) return null;
        $q = $pdo->prepare("SELECT ip.copayment_percentage FROM patient_insurance_removed_feb2026 pi JOIN insurance_packages_removed_feb2026 ip ON ip.id = pi.package_id
                            WHERE pi.patient_id = ? AND pi.company_id = ? ORDER BY pi.is_primary DESC, pi.id LIMIT 1");
        $q->execute([$patientId, $companyId]);
        $v = $q->fetchColumn();
        if ($v === false || $v === null) {
            $q = $pdo->prepare("SELECT copayment_percentage FROM insurance_packages_removed_feb2026 WHERE company_id = ? ORDER BY id LIMIT 1");
            $q->execute([$companyId]);
            $v = $q->fetchColumn();
        }
        return ($v === false || $v === null) ? null : (float)$v;
    } catch (PDOException $e) {
        return null; // tables do not exist until the migration has run
    }
}
