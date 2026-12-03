<?php
// ============================================================================
// RSSB Field Migration: Add RSSB (Rwanda Social Security Board) number support to employees
// ============================================================================
// insurance_procedure_prices: per-insurer Primary / Secondary consultation prices (fixes "Unknown column ip.primary_price" on Open Visit).
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
if (!isset($pdo)) require_once __DIR__ . '/includes/database.php';

function mg_has_col(PDO $pdo, string $t, string $c): bool {
    $q = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $q->execute([$t, $c]);
    return (bool)$q->fetchColumn();
}

// ============================================================================
// RSSB Migration: Add rssb_number column to employees table
// ============================================================================
echo "========================================\n";
echo "RSSB Field Migration\n";
echo "========================================\n";
echo "Starting RSSB field migration...\n\n";

try {
    // Step 1: Check if column exists
    echo "Step 1: Checking if rssb_number column exists...\n";
    $columnExists = mg_has_col($pdo, 'employees', 'rssb_number');
    
    if (!$columnExists) {
        echo "  - Column does not exist, adding now...\n";
        $pdo->exec("ALTER TABLE employees ADD COLUMN rssb_number VARCHAR(50) NULL AFTER national_id");
        echo "  ✓ Added employees.rssb_number column (VARCHAR(50) NULL)\n";
    } else {
        echo "  ✓ Column rssb_number already exists\n";
    }
    
    // Step 2: Verify column was added
    echo "\nStep 2: Verifying rssb_number column...\n";
    $verify = $pdo->query("SHOW COLUMNS FROM employees WHERE Field='rssb_number'");
    $colInfo = $verify->fetch(PDO::FETCH_ASSOC);
    if ($colInfo) {
        echo "  ✓ Column verified:\n";
        echo "    - Type: " . $colInfo['Type'] . "\n";
        echo "    - Null: " . $colInfo['Null'] . "\n";
        echo "    - Default: " . ($colInfo['Default'] ?? 'NULL') . "\n";
    } else {
        throw new Exception('Column verification failed - rssb_number not found');
    }
    
    // Step 3: Create index on rssb_number
    echo "\nStep 3: Creating index on rssb_number...\n";
    $checkIndex = $pdo->query("SHOW INDEX FROM employees WHERE Column_name='rssb_number' AND Key_name='idx_rssb'");
    
    if ($checkIndex->rowCount() == 0) {
        echo "  - Index does not exist, creating now...\n";
        $pdo->exec("ALTER TABLE employees ADD INDEX idx_rssb (rssb_number)");
        echo "  ✓ Created index idx_rssb on employees.rssb_number\n";
    } else {
        echo "  ✓ Index idx_rssb already exists\n";
    }
    
    // Step 4: Final verification
    echo "\nStep 4: Final verification...\n";
    $finalCheck = mg_has_col($pdo, 'employees', 'rssb_number');
    if ($finalCheck) {
        echo "  ✓ RSSB migration completed successfully\n";
        echo "\n========================================\n";
        echo "✓✓✓ MIGRATION SUCCESS ✓✓✓\n";
        echo "========================================\n";
        echo "The rssb_number column is now available in the employees table.\n";
        echo "You can now:\n";
        echo "  - Add RSSB numbers when creating employees\n";
        echo "  - Edit RSSB numbers for existing employees\n";
        echo "  - Export employee data with RSSB numbers\n";
        echo "========================================\n";
    } else {
        throw new Exception('Final verification failed - RSSB column not found after migration');
    }
} catch (Exception $e) {
    echo "\n========================================\n";
    echo "✗ RSSB migration error:\n";
    echo "========================================\n";
    echo "Error: " . $e->getMessage() . "\n";
    echo "\nTroubleshooting:\n";
    echo "1. Verify database connection in includes/database.php\n";
    echo "2. Check if employees table exists\n";
    echo "3. Verify database user has ALTER TABLE permissions\n";
    echo "4. Check database error logs for more details\n";
    echo "========================================\n";
    throw $e;
}

echo "\n";

// ============================================================================
// End RSSB Migration
// ============================================================================

// ============================================================================
// 2-Stage Requisition Approval Workflow Migration
// ============================================================================
// Adds support for storekeeper verification before admin approval
echo "\nStep 5: Setting up 2-stage requisition approval workflow...\n";

try {
    // Add columns to track storekeeper verification
    if (!mg_has_col($pdo, 'requisitions', 'verified_by')) {
        $pdo->exec("ALTER TABLE requisitions ADD COLUMN verified_by INT NULL AFTER reviewed_by");
        echo "  ✓ Added verified_by column\n";
    } else {
        echo "  ✓ verified_by column already exists\n";
    }
    
    if (!mg_has_col($pdo, 'requisitions', 'verified_at')) {
        $pdo->exec("ALTER TABLE requisitions ADD COLUMN verified_at DATETIME NULL AFTER reviewed_at");
        echo "  ✓ Added verified_at column\n";
    } else {
        echo "  ✓ verified_at column already exists\n";
    }
    
    if (!mg_has_col($pdo, 'requisitions', 'verification_remarks')) {
        $pdo->exec("ALTER TABLE requisitions ADD COLUMN verification_remarks TEXT NULL AFTER review_remarks");
        echo "  ✓ Added verification_remarks column\n";
    } else {
        echo "  ✓ verification_remarks column already exists\n";
    }
    
    // Update status enum to include 'verified' status
    $checkStatus = $pdo->query("SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME='requisitions' AND COLUMN_NAME='status'");
    $statusInfo = $checkStatus->fetch(PDO::FETCH_ASSOC);
    
    if ($statusInfo && strpos($statusInfo['COLUMN_TYPE'], 'verified') === false) {
        echo "  - Updating status enum to include 'verified' status...\n";
        // Current status enum: 'draft','submitted','verified','approved','issued','partial','rejected'
        $pdo->exec("ALTER TABLE requisitions MODIFY COLUMN status ENUM('draft','submitted','verified','approved','issued','partial','rejected') NOT NULL DEFAULT 'draft'");
        echo "  ✓ Updated status enum to include 'verified' status\n";
    } else {
        echo "  ✓ Status enum already includes 'verified'\n";
    }
    
    echo "✓ 2-stage requisition workflow migration completed successfully\n";
    
} catch (Exception $e) {
    echo "⚠ Warning: 2-stage workflow setup: " . $e->getMessage() . "\n";
    // Don't throw - this is not critical
}

// ============================================================================
// End 2-Stage Requisition Migration
// ============================================================================


// NULL = insurer has no tier price, code falls back to the standard catalog price
foreach (['primary_price', 'secondary_price'] as $c) {
    if (mg_has_col($pdo, 'insurance_procedure_prices', $c)) { echo "insurance_procedure_prices.$c already exists\n"; continue; }
    $pdo->exec("ALTER TABLE insurance_procedure_prices ADD COLUMN $c DECIMAL(12,2) NULL DEFAULT NULL AFTER price");
    echo "added insurance_procedure_prices.$c\n";
}

echo "Done\n";

// 2026-11-22: Reconcile doctor-ordered lab/radiology services with invoices.
// Safe to rerun: unlinked orders are repaired only once; exact catalog matches prevent duplicate or guessed tests.
if (!function_exists('tariffServicePrice')) {
    require_once __DIR__ . '/includes/billing-calc.php';
}
if (!function_exists('next_invoice_no')) {
    require_once __DIR__ . '/includes/numbering.php';
}
if (!function_exists('recalcJournalEntry')) {
    require_once __DIR__ . '/includes/finance_posting.php';
}

$repairDate = '2026-11-22';
$orders = $pdo->prepare("SELECT mo.*, v.visit_no, v.visit_date, v.tariff_category,
                               p.patient_no
                        FROM medical_orders mo
                        JOIN visits v ON v.id = mo.visit_id
                        JOIN patients p ON p.id = mo.patient_id
                        WHERE v.visit_date = ?
                          AND mo.status <> 'cancelled'
                          AND mo.invoice_item_id IS NULL
                        ORDER BY mo.visit_id, mo.id");
$orders->execute([$repairDate]);
$byVisit = [];
foreach ($orders->fetchAll(PDO::FETCH_ASSOC) as $order) {
    $byVisit[(int)$order['visit_id']][] = $order;
}

$insertInvoice = $pdo->prepare("INSERT INTO invoices
    (invoice_no, visit_id, patient_id, payment_type, insurance_id, subtotal, discount, tax,
     total, paid_amount, balance, status, notes, created_by, created_at)
    VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, 0, ?, 'issued', ?, ?, ?)");
$insertItem = $pdo->prepare("INSERT INTO invoice_items
    (invoice_id, service_id, description, category, quantity, unit_price,
     insurance_price, patient_topup, apply_insurance, discount, total, added_at,
     ordered_by, source_type, source_id)
    VALUES (?, ?, ?, ?, 1, ?, ?, 0, 0, 0, ?, ?, ?, 'medical_order', ?)");
$linkOrder = $pdo->prepare("UPDATE medical_orders SET invoice_item_id = ? WHERE id = ? AND invoice_item_id IS NULL");
$findService = $pdo->prepare("SELECT id, procedure_name FROM service_catalog WHERE procedure_name = ? LIMIT 1");

$repairedVisits = 0;
$repairedLines = 0;
foreach ($byVisit as $visitId => $visitOrders) {
    $pdo->beginTransaction();
    try {
        $first = $visitOrders[0];
        $invoiceId = 0;

        $findLabInvoice = $pdo->prepare("SELECT i.id
                                         FROM invoices i
                                         JOIN invoice_items ii ON ii.invoice_id = i.id
                                         WHERE i.visit_id = ? AND i.status <> 'cancelled'
                                           AND LOWER(ii.category) IN ('lab', 'radiology')
                                         ORDER BY i.id DESC LIMIT 1");
        $findLabInvoice->execute([$visitId]);
        $invoiceId = (int)($findLabInvoice->fetchColumn() ?: 0);

        $lineRows = [];
        foreach ($visitOrders as $order) {
            $findService->execute([(string)$order['description']]);
            $service = $findService->fetch(PDO::FETCH_ASSOC);
            if (!$service) {
                throw new RuntimeException('No exact service_catalog match for order #' . $order['id'] . ': ' . $order['description']);
            }

            $serviceId = (int)$service['id'];
            $price = round((float)tariffServicePrice($pdo, $serviceId, (string)$first['tariff_category']));
            if ($price <= 0) {
                throw new RuntimeException('No tariff price for order #' . $order['id'] . ': ' . $order['description']);
            }
            $lineRows[] = ['order' => $order, 'service_id' => $serviceId, 'price' => $price];
        }

        if (!$invoiceId) {
            $visitInfo = $pdo->prepare("SELECT payment_type, insurance_id, tariff_category FROM visits WHERE id = ?");
            $visitInfo->execute([$visitId]);
            $visit = $visitInfo->fetch(PDO::FETCH_ASSOC);
            if (!$visit) throw new RuntimeException('Visit #' . $visitId . ' not found');

            $insuranceId = !empty($visit['insurance_id']) ? (int)$visit['insurance_id'] : null;
            $paymentType = $insuranceId ? 'insurance' : 'self_pay';
            $subtotal = array_sum(array_column($lineRows, 'price'));
            $patientBalance = $subtotal;

            if ($insuranceId) {
                $paymentType = 'insurance';
                $patientBalance = round($subtotal * getPatientCopayPercentage($pdo, (int)$first['patient_id'], $insuranceId) / 100);
            } else {
                $paymentType = 'self_pay';
            }

            $invoiceNo = next_invoice_no($pdo, $repairDate);
            $createdAt = $repairDate . ' ' . date('H:i:s');
            $insertInvoice->execute([
                $invoiceNo, $visitId, (int)$first['patient_id'], $paymentType, $insuranceId,
                round($subtotal), round($subtotal), round($patientBalance),
                'Doctor lab/radiology order reconciliation', (int)($first['ordered_by'] ?: 0), $createdAt
            ]);
            $invoiceId = (int)$pdo->lastInsertId();
        }

        foreach ($lineRows as $line) {
            $order = $line['order'];
            $insertItem->execute([
                $invoiceId, $line['service_id'], $order['description'], $order['order_type'],
                $line['price'], $line['price'],
                $order['ordered_at'] ?: $repairDate . ' ' . date('H:i:s'),
                (int)($order['ordered_by'] ?: 0), (int)$order['id']
            ]);
            $itemId = (int)$pdo->lastInsertId();
            $linkOrder->execute([$itemId, (int)$order['id']]);
            $repairedLines++;
        }

        recalcInvoice($pdo, $invoiceId);
        $repairedVisits++;
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo 'Repair failed for visit #' . $visitId . ': ' . $e->getMessage() . "\n";
        throw $e;
    }
}

echo 'Doctor invoice reconciliation: ' . $repairedVisits . ' visit(s), ' . $repairedLines . " line(s) repaired\n";
