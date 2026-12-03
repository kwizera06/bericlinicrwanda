<?php
// Migration: Add RSSB number field to employees table
// Run once during initialization or deployment

require_once __DIR__ . '/../database.php';

try {
    // Check if column already exists
    $checkStmt = $pdo->query("SHOW COLUMNS FROM employees LIKE 'rssb_number'");
    
    if ($checkStmt->rowCount() == 0) {
        // Add rssb_number column after national_id
        $pdo->exec("ALTER TABLE employees ADD COLUMN rssb_number VARCHAR(50) NULL AFTER national_id");
        echo "✓ RSSB number column added to employees table successfully\n";
    } else {
        echo "✓ RSSB number column already exists\n";
    }
    
    // Add index for better query performance
    $pdo->exec("ALTER TABLE employees ADD INDEX idx_rssb (rssb_number)");
    echo "✓ Index created on rssb_number column\n";
    
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'already exists') !== false) {
        echo "✓ Column or index already exists\n";
    } else {
        echo "✗ Error: " . $e->getMessage() . "\n";
    }
}
?>
