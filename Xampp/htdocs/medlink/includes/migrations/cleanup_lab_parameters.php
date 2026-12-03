<?php
/**
 * Migration: cleanup_lab_parameters.php
 * Purpose: Remove unwanted lab test parameters from the database
 * - Removes all "Of which diplococcus gram (-)" parameters
 * - Removes all "Fresh" parameters from Urinalysis microscopic panel
 * Run this once to clean up the lab_test_parameters table
 */

function cleanup_lab_parameters(PDO $pdo): void {
    try {
        // 1. Remove all "Of which diplococcus gram (-)" parameters
        $stmt1 = $pdo->prepare("DELETE FROM lab_test_parameters WHERE test_name LIKE ? OR test_name LIKE ?");
        $stmt1->execute([
            '%diplococcus%gram%',
            '%Of which%diplococcus%'
        ]);
        $deleted1 = $stmt1->rowCount();
        error_log("Deleted $deleted1 diplococcus gram (-) parameters");

        // 2. Remove "Fresh" parameters from Urinalysis-related services
        // First find the service IDs for Urinalysis services
        $stmt2 = $pdo->prepare("
            SELECT sc.id FROM service_catalog sc 
            WHERE sc.procedure_name LIKE ? 
            AND sc.id IN (
                SELECT DISTINCT service_id FROM lab_test_parameters 
                WHERE test_name = 'Fresh'
            )
        ");
        $stmt2->execute(['%Urinalysis%']);
        $urinalysisServices = $stmt2->fetchAll(PDO::FETCH_COLUMN);

        $deleted2 = 0;
        if (!empty($urinalysisServices)) {
            $placeholders = implode(',', array_fill(0, count($urinalysisServices), '?'));
            $stmt3 = $pdo->prepare("DELETE FROM lab_test_parameters WHERE service_id IN ($placeholders) AND test_name = 'Fresh'");
            $stmt3->execute($urinalysisServices);
            $deleted2 = $stmt3->rowCount();
        }
        error_log("Deleted $deleted2 'Fresh' parameters from Urinalysis tests");

        error_log("Cleanup completed: Removed $deleted1 diplococcus + $deleted2 Fresh parameters");
    } catch (Exception $e) {
        error_log("Cleanup failed: " . $e->getMessage());
        throw $e;
    }
}

// Auto-run this cleanup if called
if (php_sapi_name() === 'cli' || (defined('ALLOW_DIRECT_MIGRATION') && ALLOW_DIRECT_MIGRATION)) {
    cleanup_lab_parameters($pdo);
    echo "Cleanup completed successfully!\n";
}
