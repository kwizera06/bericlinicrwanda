<?php
// includes/stock.php — one place to ask "is this drug in stock?". Used by prescribe/dispense checks.

/** Units on hand for an item: active batches, optionally limited to one store. Expired batches count too for now (their dates are being corrected). */
function stock_available(PDO $pdo, int $itemId, ?int $storeId = null): float {
    $sql = "SELECT COALESCE(SUM(quantity),0) FROM stock_batches
            WHERE item_id=? AND is_active=1 AND quantity>0";
    $params = [$itemId];
    if ($storeId !== null) { $sql .= " AND store_id=?"; $params[] = $storeId; }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (float)$st->fetchColumn();
}

/** Warning text when qty is more than what is on hand, else null. Warning only: callers never block (client decision). */
function stock_warning(PDO $pdo, int $itemId, float $qty, string $name = '', ?int $storeId = null): ?string {
    $have = stock_available($pdo, $itemId, $storeId);
    if ($have >= $qty) return null;
    $label = $name !== '' ? $name : "item #$itemId";
    return $have <= 0 ? "Out of stock: $label" : "Low stock: $label (available $have, needed $qty)";
}

/** FIFO-deduct $qty of an item from $storeId, one stock_movements row per batch touched. Caller owns the transaction.
 *  Never blocks: a shortfall goes negative on the newest batch (or a DEFAULT batch). Returns total cost consumed. */
function stock_consume(PDO $pdo, int $itemId, float $qty, int $storeId, string $refType, ?int $refId, string $note, $userId): float {
    $mv = $pdo->prepare("INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
                         VALUES (?, ?, ?, NULL, 'consumption', ?, ?, ?, ?, ?, ?, NOW())");
    $q = $pdo->prepare("SELECT id, quantity, unit_cost FROM stock_batches WHERE item_id = ? AND store_id = ? AND is_active = 1 AND quantity > 0 ORDER BY (expiry_date IS NULL), expiry_date ASC, received_date ASC, id ASC");
    $q->execute([$itemId, $storeId]);
    $remaining = $qty; $cost = 0.0;
    foreach ($q->fetchAll() as $b) {
        if ($remaining <= 0) break;
        $d = min((float)$b['quantity'], $remaining);
        $pdo->prepare("UPDATE stock_batches SET quantity = quantity - ? WHERE id = ?")->execute([$d, $b['id']]);
        $mv->execute([$itemId, $b['id'], $storeId, $d, (float)$b['unit_cost'], $refType, $refId, $note, $userId]);
        $cost += $d * (float)$b['unit_cost']; $remaining -= $d;
    }
    if ($remaining > 0.0001) {
        $a = $pdo->prepare("SELECT id, unit_cost FROM stock_batches WHERE item_id = ? AND store_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1");
        $a->execute([$itemId, $storeId]);
        if ($row = $a->fetch()) {
            $batchId = (int)$row['id']; $uc = (float)$row['unit_cost'];
            $pdo->prepare("UPDATE stock_batches SET quantity = quantity - ? WHERE id = ?")->execute([$remaining, $batchId]);
        } else {
            $uc = 0.0;
            $pdo->prepare("INSERT INTO stock_batches (item_id, store_id, batch_number, quantity, unit_cost, is_active, created_by, created_at) VALUES (?, ?, 'DEFAULT', ?, 0, 1, ?, NOW())")
                ->execute([$itemId, $storeId, -$remaining, $userId]);
            $batchId = (int)$pdo->lastInsertId();
        }
        $mv->execute([$itemId, $batchId, $storeId, $remaining, $uc, $refType, $refId, $note, $userId]);
        $cost += $remaining * $uc;
    }
    return $cost;
}

/** Old department adjustments ('dept_adjust' / 'ws_edit') that lowered stock were written as additions (to_store_id).
 *  Their note keeps "old -> new": turn those into removals (from_store_id). Batch quantities were always right; only the
 *  history read the direction wrongly. Safe to re-run. Returns how many rows were corrected. */
function stock_fix_adjust_direction(PDO $pdo): int {
    $rows = $pdo->query("SELECT id, notes FROM stock_movements WHERE movement_type = 'adjustment' AND reference_type IN ('dept_adjust','ws_edit') AND from_store_id IS NULL AND to_store_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
    $up = $pdo->prepare("UPDATE stock_movements SET from_store_id = to_store_id, to_store_id = NULL WHERE id = ?");
    $n = 0;
    foreach ($rows as $m) {
        if (preg_match('/(-?[0-9.]+)\s*->\s*(-?[0-9.]+)/', (string)$m['notes'], $q) && (float)$q[2] < (float)$q[1]) { $up->execute([$m['id']]); $n++; }
    }
    return $n;
}

/** A nurse's "Medication — X" / "Consumable — X" bill line is being deleted: put what the nurse took (stock_consume
 *  'nurse_use' on that visit) back into the same batches, newest use first. Each return is a 'return' movement whose
 *  reference_id is the consumption it reverses, so nothing is returned twice. Caller owns the transaction. */
function stock_return_nurse_line(PDO $pdo, int $invoiceItemId): float {
    $q = $pdo->prepare("SELECT ii.description, ii.quantity, ii.item_id, i.visit_id FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id WHERE ii.id = ?");
    try { $q->execute([$invoiceItemId]); $line = $q->fetch(PDO::FETCH_ASSOC); }
    catch (PDOException $e) { return 0.0; }   // no item_id column: lines were never linked to stock
    if (!$line || !(int)$line['item_id'] || !(int)$line['visit_id']) return 0.0;
    if (!preg_match('/^(Medication|Consumable) — /u', (string)$line['description'])) return 0.0;
    $left = (float)$line['quantity'];
    $mv = $pdo->prepare("SELECT m.id, m.batch_id, m.from_store_id, m.unit_cost,
                                m.quantity - COALESCE((SELECT SUM(r.quantity) FROM stock_movements r WHERE r.reference_type = 'nurse_use_return' AND r.reference_id = m.id), 0) AS open_qty
                           FROM stock_movements m
                          WHERE m.reference_type = 'nurse_use' AND m.movement_type = 'consumption' AND m.reference_id = ? AND m.item_id = ?
                          ORDER BY m.id DESC");
    $mv->execute([(int)$line['visit_id'], (int)$line['item_id']]);
    $ins = $pdo->prepare("INSERT INTO stock_movements (item_id, batch_id, from_store_id, to_store_id, movement_type, quantity, unit_cost, reference_type, reference_id, notes, created_by, created_at)
                          VALUES (?, ?, NULL, ?, 'return', ?, ?, 'nurse_use_return', ?, ?, ?, NOW())");
    $back = 0.0;
    foreach ($mv->fetchAll(PDO::FETCH_ASSOC) as $m) {
        if ($left <= 0.0001) break;
        $d = min((float)$m['open_qty'], $left);
        if ($d <= 0.0001) continue;
        $pdo->prepare("UPDATE stock_batches SET quantity = quantity + ? WHERE id = ?")->execute([$d, (int)$m['batch_id']]);
        $ins->execute([(int)$line['item_id'], (int)$m['batch_id'], (int)$m['from_store_id'], $d, (float)$m['unit_cost'], (int)$m['id'],
                       'Returned: nurse line deleted — visit #' . (int)$line['visit_id'], $_SESSION['user_id'] ?? null]);
        $left -= $d; $back += $d;
    }
    return $back;
}
