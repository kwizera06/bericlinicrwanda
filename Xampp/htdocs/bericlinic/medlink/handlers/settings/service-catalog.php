<?php
// handlers/settings/service-catalog.php
// $pdo is already available from api.php
require_once __DIR__ . '/../../includes/request_schema.php'; // lab_store_id()
if (!isset($pdo)) {
    require_once __DIR__ . '/../../../includes/database.php';
}

if (!function_exists('jsonResponse')) {
    function jsonResponse($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
}
if (!function_exists('success')) {
    function success($d=null,$m='Success',$s=200){jsonResponse(['success'=>true,'message'=>$m,'data'=>$d],$s);}
}
if (!function_exists('error')) {
    function error($m,$s=400){jsonResponse(['success'=>false,'message'=>$m],$s);}
}

function ensureServiceCatalogItemsTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS service_catalog_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            service_id INT NOT NULL,
            item_id INT NOT NULL,
            default_quantity DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
            store_id INT NULL DEFAULT NULL,
            notes VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_service_item (service_id, item_id),
            INDEX idx_service (service_id),
            INDEX idx_item (item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS lab_item_consumption (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NULL DEFAULT NULL,
            visit_id INT NULL DEFAULT NULL,
            patient_id INT NULL DEFAULT NULL,
            service_id INT NULL DEFAULT NULL,
            item_id INT NOT NULL,
            store_id INT NOT NULL,
            batch_id INT NULL DEFAULT NULL,
            quantity DECIMAL(12,4) NOT NULL,
            unit_cost DECIMAL(12,2) DEFAULT 0.00,
            status ENUM('confirmed','reversed') NOT NULL DEFAULT 'confirmed',
            stock_movement_id INT NULL DEFAULT NULL,
            consumed_by INT NULL DEFAULT NULL,
            consumed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_order (order_id),
            INDEX idx_visit (visit_id),
            INDEX idx_patient (patient_id),
            INDEX idx_service (service_id),
            INDEX idx_item (item_id),
            INDEX idx_store (store_id),
            INDEX idx_consumed_at (consumed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $done = true;
    } catch (Exception $e) {}
}

ensureServiceCatalogItemsTable($pdo);

/**
 * Tariff sheet prices of a service (Final Tariff Tables layout):
 *   rama    -> RAMA (RSSB and every insurer of the "public" tariff group)      -> price_public
 *   private -> private insurances and non-insured (self-pay) Rwandans          -> price_private, price_non_insured (+ facility columns, the fallback)
 *   ea / af / world -> citizens of East Africa / other African countries / rest of the world -> price_east_africa / price_africa / price_world
 * Each insurer's own price row (Insurance Prices) that still followed the old tariff price of its group moves with it;
 * a row negotiated at another price is left alone. Returns the number of insurer rows moved.
 */
function sc_set_tariff(PDO $pdo, int $id, array $p): int {
    $o = $pdo->prepare("SELECT COALESCE(price_public,0) pub, COALESCE(price_private,0) priv FROM service_catalog WHERE id=?");
    $o->execute([$id]);
    $old = $o->fetch(PDO::FETCH_ASSOC);
    if (!$old) return 0;
    $v = fn($k) => max(0, round((float)($p[$k] ?? 0), 2));
    [$rama, $priv] = [$v('rama'), $v('private')];
    $pdo->prepare("UPDATE service_catalog SET price_public=?, price_private=?, price_non_insured=?, primary_health_facility=?, secondary_health_facility=?, tertiary_health_facility=?,
                   price_east_africa=?, price_africa=?, price_world=? WHERE id=?")
        ->execute([$rama, $priv, $priv, $priv, $priv, $priv, $v('ea'), $v('af'), $v('world'), $id]);
    $u = $pdo->prepare("UPDATE insurance_procedure_prices ip JOIN insurance_companies ic ON ic.id = ip.insurance_id
                        SET ip.price = IF(ic.tariff_group = 'public', ?, ?)
                        WHERE ip.service_id = ? AND ip.price = IF(ic.tariff_group = 'public', ?, ?) AND ip.price <> IF(ic.tariff_group = 'public', ?, ?)");
    $u->execute([$rama, $priv, $id, (float)$old['pub'], (float)$old['priv'], $rama, $priv]);
    return $u->rowCount();
}
// "Service" column of the tariff sheet -> speciality given to a service new to the catalog
function sc_sheet_speciality(string $service): string {
    $s = strtolower(trim($service));
    return $s === 'laboratory' ? 'Laboratory' : ($s === 'consultation' ? 'Consultation' : ($s === 'hospitalization' ? 'Hospitalization' : 'Acts'));
}

$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true) ?? [];
$action = isset($_GET['action']) ? $_GET['action'] : ($input['action'] ?? null);

try {

    // GET - list or single
    if ($method === 'GET') {

        // action=insurance_prices — every service price the insurer has agreed (one call for the order search lists)
        if ($action === 'insurance_prices') {
            $insuranceId = isset($_GET['insurance_id']) ? (int)$_GET['insurance_id'] : 0;
            if (!$insuranceId) error('insurance_id is required', 422);
            $st = $pdo->prepare("SELECT service_id, price FROM insurance_procedure_prices WHERE insurance_id = ?");
            $st->execute([$insuranceId]);
            success($st->fetchAll());
        }

        // action=insurance_price — get insurance_procedure_prices for service+insurance combo
        if ($action === 'insurance_price') {
            $serviceId   = isset($_GET['service_id'])   ? (int)$_GET['service_id']   : 0;
            $insuranceId = isset($_GET['insurance_id']) ? (int)$_GET['insurance_id'] : 0;
            if (!$serviceId || !$insuranceId) error('service_id and insurance_id are required', 422);

            $stmt = $pdo->prepare("
                SELECT ipp.*, sc.procedure_name, sc.primary_health_facility,
                       sc.secondary_health_facility, sc.tertiary_health_facility
                FROM insurance_procedure_prices ipp
                JOIN service_catalog sc ON sc.id = ipp.service_id
                WHERE ipp.service_id = ? AND ipp.insurance_id = ?
                LIMIT 1
            ");
            $stmt->execute([$serviceId, $insuranceId]);
            $row = $stmt->fetch();
            success($row ?: null);
        }

        // action=linked_items — get items linked to a service or all services with their linked items
        if ($action === 'linked_items') {
            $serviceId = isset($_GET['service_id']) ? (int)$_GET['service_id'] : 0;
            $storeId   = (int)($_GET['store_id'] ?? 0) ?: lab_store_id($pdo);

            if ($serviceId > 0) {
                $stmt = $pdo->prepare("
                    SELECT sci.*, 
                           i.name AS item_name, i.item_code, i.generic_name, i.selling_price, i.unit_price,
                           ic.name AS category_name, ic.code AS category_code,
                           iu.name AS uom_name, iu.abbreviation AS uom_abbr,
                           st.name AS default_store_name,
                           COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND is_active = 1 AND quantity > 0), 0) AS total_stock,
                           COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND store_id = ? AND is_active = 1 AND quantity > 0), 0) AS lab_stock
                    FROM service_catalog_items sci
                    JOIN items i ON i.id = sci.item_id
                    LEFT JOIN item_categories ic ON ic.id = i.category_id
                    LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                    LEFT JOIN stores st ON st.id = sci.store_id
                    WHERE sci.service_id = ?
                    ORDER BY i.name ASC
                ");
                $stmt->execute([$storeId, $serviceId]);
                success($stmt->fetchAll());
            }

            // Return services with their linked items
            $search = trim($_GET['search'] ?? ($_GET['q'] ?? ''));
            $speciality = trim($_GET['speciality'] ?? '');
            $withItemsOnly = isset($_GET['linked_only']) && ($_GET['linked_only'] == '1' || $_GET['linked_only'] === 'true');

            $where = [];
            $params = [];
            if ($search) {
                $like = "%$search%";
                $where[] = "(sc.procedure_name LIKE ? OR sc.ichi_code LIKE ? OR sc.speciality LIKE ? OR sc.rhic LIKE ?)";
                $params = [$like, $like, $like, $like];
            }
            if ($speciality) {
                $where[] = "sc.speciality = ?";
                $params[] = $speciality;
            }
            $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';

            $stmt = $pdo->prepare("
                SELECT sc.*,
                       (SELECT COUNT(*) FROM service_catalog_items WHERE service_id = sc.id) AS linked_count
                FROM service_catalog sc
                $ws
                ORDER BY sc.speciality, sc.procedure_name
            ");
            $stmt->execute($params);
            $services = $stmt->fetchAll();

            if ($withItemsOnly) {
                $services = array_values(array_filter($services, function($s) { return (int)$s['linked_count'] > 0; }));
            }

            // Load linked items for the returned services
            $serviceIds = array_map(function($s) { return (int)$s['id']; }, $services);
            $linkedMap = [];
            if (!empty($serviceIds)) {
                $placeholders = implode(',', array_fill(0, count($serviceIds), '?'));
                $itemsStmt = $pdo->prepare("
                    SELECT sci.id AS link_id, sci.service_id, sci.item_id, sci.default_quantity, sci.notes,
                           i.name AS item_name, i.item_code, ic.name AS category_name, iu.abbreviation AS uom_abbr,
                           COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND is_active = 1 AND quantity > 0), 0) AS total_stock,
                           COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND store_id = ? AND is_active = 1 AND quantity > 0), 0) AS lab_stock
                    FROM service_catalog_items sci
                    JOIN items i ON i.id = sci.item_id
                    LEFT JOIN item_categories ic ON ic.id = i.category_id
                    LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                    WHERE sci.service_id IN ($placeholders)
                    ORDER BY i.name ASC
                ");
                $itemsStmt->execute(array_merge([$storeId], $serviceIds));
                while ($row = $itemsStmt->fetch()) {
                    $linkedMap[$row['service_id']][] = $row;
                }
            }

            foreach ($services as &$s) {
                $s['linked_items'] = $linkedMap[$s['id']] ?? [];
            }
            success($services);
        }

        // action=catalog_items — drugs (is_medication=1) or other items (0) for the catalog type filter
        if ($action === 'catalog_items') {
            $med = ($_GET['kind'] ?? '') === 'drugs' ? 1 : 0;
            $st = $_GET['status'] ?? 'active';
            $w = ['i.is_medication = ?']; $p = [$med];
            if ($st === 'inactive') $w[] = 'i.is_active = 0'; elseif ($st !== 'all') $w[] = 'i.is_active = 1';
            $q = trim($_GET['search'] ?? '');
            if ($q) { $w[] = "(i.name LIKE ? OR i.item_code LIKE ? OR i.generic_name LIKE ?)"; $p = array_merge($p, ["%$q%", "%$q%", "%$q%"]); }
            $stmt = $pdo->prepare("SELECT i.id, i.item_code, i.name, i.generic_name, i.unit_price, i.selling_price, i.is_active, ic.name AS category_name, iu.abbreviation AS uom_abbr
                FROM items i LEFT JOIN item_categories ic ON ic.id = i.category_id LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                WHERE " . implode(' AND ', $w) . " ORDER BY i.name ASC");
            $stmt->execute($p);
            success($stmt->fetchAll());
        }

        // action=service_ins_prices — every active insurance with its current price for one service (edit modal)
        if ($action === 'service_ins_prices') {
            $st = $pdo->prepare("SELECT ic.id, ic.name, ipp.price FROM insurance_companies ic LEFT JOIN insurance_procedure_prices ipp ON ipp.insurance_id = ic.id AND ipp.service_id = ? WHERE ic.status = 'active' ORDER BY ic.name");
            $st->execute([(int)$id]);
            success($st->fetchAll());
        }

        // action=item_prices — one item + every active insurance with its current price (edit modal)
        if ($action === 'item_prices') {
            $st = $pdo->prepare("SELECT id, name, unit_price, selling_price FROM items WHERE id = ?");
            $st->execute([(int)$id]);
            $item = $st->fetch();
            if (!$item) error('Item not found', 404);
            $st = $pdo->prepare("SELECT ic.id, ic.name, iip.price FROM insurance_companies ic LEFT JOIN item_insurance_prices iip ON iip.insurance_id = ic.id AND iip.item_id = ? WHERE ic.status = 'active' ORDER BY ic.name");
            $st->execute([(int)$id]);
            success(['item' => $item, 'insurances' => $st->fetchAll()]);
        }

        // action=inventory_items — list items from items table for linking selector
        if ($action === 'inventory_items') {
            $q = trim($_GET['q'] ?? ($_GET['search'] ?? ''));
            $catId = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
            $storeId = (int)($_GET['store_id'] ?? 0) ?: lab_store_id($pdo);
            
            $w = ["i.is_active = 1"];
            $p = [];
            if ($q) {
                $w[] = "(i.name LIKE ? OR i.item_code LIKE ? OR i.generic_name LIKE ?)";
                $like = "%$q%";
                $p = array_merge($p, [$like, $like, $like]);
            }
            if ($catId) {
                $w[] = "i.category_id = ?";
                $p[] = $catId;
            }
            if (!empty($_GET['ids'])) {
                $ids = array_filter(array_map('intval', explode(',', $_GET['ids'])));
                if ($ids) $w[] = "i.id IN (" . implode(',', $ids) . ")";
            }
            $ws = implode(' AND ', $w);
            $stmt = $pdo->prepare("
                SELECT i.id, i.name, i.item_code, i.generic_name, i.category_id,
                       ic.name AS category_name, iu.name AS uom_name, iu.abbreviation AS uom_abbr,
                       COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND is_active = 1 AND quantity > 0), 0) AS total_stock,
                       COALESCE((SELECT SUM(quantity) FROM stock_batches WHERE item_id = i.id AND store_id = ? AND is_active = 1 AND quantity > 0), 0) AS store_stock
                FROM items i
                LEFT JOIN item_categories ic ON ic.id = i.category_id
                LEFT JOIN item_uoms iu ON iu.id = i.uom_id
                WHERE $ws
                ORDER BY i.name ASC
                LIMIT 200
            ");
            $stmt->execute(array_merge([$storeId], $p));
            success($stmt->fetchAll());
        }

        // action=stores — list active stores
        if ($action === 'stores') {
            $stmt = $pdo->query("
                SELECT id, name, code, type, location 
                FROM stores 
                WHERE is_active = 1 
                ORDER BY CASE WHEN type = 'laboratory' OR code LIKE '%LAB%' OR name LIKE '%lab%' THEN 0 ELSE 1 END, name ASC
            ");
            success($stmt->fetchAll());
        }

        // action=tariff_info — the system tariff behind one invoice line: every price list of the service + the one the price rule picks
        if ($action === 'tariff_info') {
            require_once __DIR__ . '/../../includes/tariff.php';
            require_once __DIR__ . '/../../includes/tariff_schema.php';
            tariff_ensure_schema($pdo);
            $serviceId = (int)($_GET['service_id'] ?? 0);
            $itemId    = (int)($_GET['item_id'] ?? 0);
            $insId     = (int)($_GET['insurance_id'] ?? 0);
            if ($insId == 13) $insId = 0; // same special case as servicePrice(): insurer 13 = self-pay (14 = PRIVE keeps its own agreed prices)
            $visitId   = (int)($_GET['visit_id'] ?? 0);
            $insName = null; $group = null;
            if ($insId) {
                $q = $pdo->prepare("SELECT name, tariff_group FROM insurance_companies WHERE id = ?");
                $q->execute([$insId]);
                if ($r = $q->fetch()) { $insName = $r['name']; $group = $r['tariff_group']; } else $insId = 0;
            }
            $tariff = $visitId ? visitTariff($pdo, $visitId) : 'rwanda';
            $out = ['insurer' => $insName, 'tariff_group' => $group, 'tariff_category' => $tariff, 'lines' => [], 'applied' => null, 'applied_label' => null];
            if ($serviceId) {
                $q = $pdo->prepare("SELECT procedure_name, ichi_code, primary_health_facility, secondary_health_facility, tertiary_health_facility, price_public, price_private, price_non_insured, price_east_africa, price_africa, price_world FROM service_catalog WHERE id = ?");
                $q->execute([$serviceId]);
                $sc = $q->fetch();
                if (!$sc) error('Service not found', 404);
                $out['service'] = $sc['procedure_name'] . ($sc['ichi_code'] ? ' (' . $sc['ichi_code'] . ')' : '');
                if ($insId) {
                    $q = $pdo->prepare("SELECT price FROM insurance_procedure_prices WHERE service_id = ? AND insurance_id = ? LIMIT 1");
                    $q->execute([$serviceId, $insId]);
                    $v = $q->fetchColumn();
                    $out['lines'][] = ['label' => $insName . ' agreed price', 'price' => $v === false ? null : (float)$v];
                    $out['lines'][] = ['label' => 'Group price (' . ($group === 'public' ? 'public' : 'private') . ')', 'price' => $sc['price_' . ($group === 'public' ? 'public' : 'private')] === null ? null : (float)$sc['price_' . ($group === 'public' ? 'public' : 'private')]];
                } else {
                    $out['lines'][] = ['label' => 'Non-insured price', 'price' => $sc['price_non_insured'] === null ? null : (float)$sc['price_non_insured']];
                }
                if (foreignPriceCol($tariff)) $out['lines'][] = ['label' => 'Foreign tariff (' . $tariff . ')', 'price' => $sc[foreignPriceCol($tariff)] === null ? null : (float)$sc[foreignPriceCol($tariff)]];
                $fc = facilityPriceCol($pdo);
                $out['lines'][] = ['label' => 'Facility rate (' . str_replace('_health_facility', '', $fc) . ')', 'price' => (float)$sc[$fc]];
                $out['applied'] = servicePrice($pdo, $serviceId, $insId ?: null, $tariff);
                foreach ($out['lines'] as $l) if ($l['price'] && abs($l['price'] - $out['applied']) < 0.005) { $out['applied_label'] = $l['label']; break; }
            } elseif ($itemId) {
                $q = $pdo->prepare("SELECT name, selling_price, unit_price FROM items WHERE id = ?");
                $q->execute([$itemId]);
                $it = $q->fetch();
                if (!$it) error('Item not found', 404);
                $out['service'] = $it['name'];
                $applied = (float)($it['selling_price'] ?: $it['unit_price']); $label = 'Pharmacy selling price';
                if ($insId) {
                    $q = $pdo->prepare("SELECT price FROM item_insurance_prices WHERE item_id = ? AND insurance_id = ? LIMIT 1");
                    $q->execute([$itemId, $insId]);
                    $v = $q->fetchColumn();
                    $out['lines'][] = ['label' => $insName . ' agreed price', 'price' => $v === false ? null : (float)$v];
                    if ($v !== false && (float)$v > 0) { $applied = (float)$v; $label = $insName . ' agreed price'; }
                }
                $out['lines'][] = ['label' => 'Pharmacy selling price', 'price' => (float)($it['selling_price'] ?: $it['unit_price'])];
                $out['applied'] = $applied; $out['applied_label'] = $label;
            } else error('service_id or item_id required', 422);
            success($out);
        }

        // action=specialities — list distinct specialities in service_catalog
        if ($action === 'specialities') {
            $stmt = $pdo->query("SELECT DISTINCT speciality FROM service_catalog WHERE speciality IS NOT NULL AND speciality != '' ORDER BY speciality ASC");
            success($stmt->fetchAll(PDO::FETCH_COLUMN));
        }

        if ($id) {
            $stmt = $pdo->prepare("SELECT * FROM service_catalog WHERE id=?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) error('Service not found', 404);
            success($row);
        }
        $search = trim($_GET['search'] ?? '');
        $where = []; $params = [];
        if ($search) {
            $like = "%$search%";
            $where[] = "(procedure_name LIKE ? OR ichi_code LIKE ? OR speciality LIKE ? OR rhic LIKE ?)";
            $params = [$like, $like, $like, $like];
        }
        $st = $_GET['status'] ?? 'active';   // active | inactive | all
        if ($st === 'inactive') $where[] = 'sc.is_active = 0'; elseif ($st !== 'all') $where[] = 'sc.is_active = 1';
        require_once __DIR__ . '/../../includes/tariff.php';
        if (wantsPricedOnly()) $where[] = catalogPricedSql('sc');   // doctors' / nurses' order lists: nothing without a price
        $ws = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        // consultation order search passes category=: it only needs the rows, skip the per-row linked-items count
        $cnt = isset($_GET['category']) ? '0' : '(SELECT COUNT(*) FROM service_catalog_items WHERE service_id = sc.id)';
        $stmt = $pdo->prepare("
            SELECT sc.*,
                   $cnt AS linked_items_count
            FROM service_catalog sc 
            $ws 
            ORDER BY sc.speciality, sc.procedure_name
        ");
        $stmt->execute($params);
        success($stmt->fetchAll());
    }

    // POST - create, import, or link
    if ($method === 'POST') {

        // action=save_service_ins — one insurance price applied to the ticked insurances for a service
        if ($action === 'save_service_ins') {
            $svcId = (int)($input['id'] ?? 0);
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($input['insurance_ids'] ?? [])))));
            $price = $input['insurance_price'] ?? '';
            if (!$svcId || !$ids || $price === '' || (float)$price < 0) error('Service, insurances and a price >= 0 are required', 422);
            $up = $pdo->prepare("INSERT INTO insurance_procedure_prices (service_id, insurance_id, price) SELECT ?, id, ? FROM insurance_companies WHERE id = ? AND status = 'active' ON DUPLICATE KEY UPDATE price = VALUES(price)");
            foreach ($ids as $iid) $up->execute([$svcId, (float)$price, $iid]);
            success(['id' => $svcId, 'insurances_updated' => count($ids)], 'Insurance prices saved');
        }

        // action=save_item — update item prices; one insurance price applied to the ticked insurances
        if ($action === 'save_item') {
            $itemId = (int)($input['id'] ?? 0);
            $unit = (float)($input['unit_price'] ?? 0); $sell = (float)($input['selling_price'] ?? 0);
            if (!$itemId || $unit < 0 || $sell < 0) error('Valid item and prices >= 0 required', 422);
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($input['insurance_ids'] ?? [])))));
            $price = $input['insurance_price'] ?? '';
            if ($ids && ($price === '' || (float)$price < 0)) error('Enter an insurance price (>= 0) for the ticked insurances', 422);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE items SET unit_price = ?, selling_price = ? WHERE id = ?")->execute([$unit, $sell, $itemId]);
            if ($ids) {
                $price = (float)$price;
                $up = $pdo->prepare("INSERT INTO item_insurance_prices (item_id, insurance_id, price, insurance_pays) SELECT ?, id, ?, ? FROM insurance_companies WHERE id = ? AND status = 'active' ON DUPLICATE KEY UPDATE price = VALUES(price), insurance_pays = VALUES(insurance_pays)");
                foreach ($ids as $iid) $up->execute([$itemId, $price, $price, $iid]);
            }
            $pdo->commit();
            success(['id' => $itemId, 'insurances_updated' => count($ids)], 'Item saved');
        }

        // action=delete_item — soft delete (stock/history keep pointing at the item)
        if ($action === 'delete_item') {
            $itemId = (int)($input['id'] ?? 0);
            if (!$itemId) error('id required', 422);
            $pdo->prepare("UPDATE items SET is_active = 0 WHERE id = ?")->execute([$itemId]);
            success(['id' => $itemId], 'Item deactivated');
        }

        // action=link_item — connect an inventory item to a service
        if ($action === 'link_item') {
            $serviceId = (int)($input['service_id'] ?? 0);
            $itemId = (int)($input['item_id'] ?? 0);
            $qty = (float)($input['default_quantity'] ?? 1.0);
            $storeId = !empty($input['store_id']) ? (int)$input['store_id'] : null;
            $notes = trim($input['notes'] ?? '');

            if (!$serviceId || !$itemId) error('service_id and item_id are required', 422);
            if ($qty <= 0) $qty = 1.0;

            $stmt = $pdo->prepare("
                INSERT INTO service_catalog_items (service_id, item_id, default_quantity, store_id, notes, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE default_quantity = VALUES(default_quantity), store_id = VALUES(store_id), notes = VALUES(notes), updated_at = NOW()
            ");
            $stmt->execute([$serviceId, $itemId, $qty, $storeId, $notes]);
            success(['service_id' => $serviceId, 'item_id' => $itemId, 'default_quantity' => $qty], 'Inventory item connected successfully');
        }

        // action=unlink_item — remove connection
        if ($action === 'unlink_item') {
            $linkId = (int)($input['id'] ?? ($input['link_id'] ?? 0));
            $serviceId = (int)($input['service_id'] ?? 0);
            $itemId = (int)($input['item_id'] ?? 0);

            if ($linkId > 0) {
                $pdo->prepare("DELETE FROM service_catalog_items WHERE id=?")->execute([$linkId]);
            } elseif ($serviceId > 0 && $itemId > 0) {
                $pdo->prepare("DELETE FROM service_catalog_items WHERE service_id=? AND item_id=?")->execute([$serviceId, $itemId]);
            } else {
                error('id or (service_id and item_id) required', 422);
            }
            success(null, 'Inventory item disconnected successfully');
        }

        // action=update_linked_item
        if ($action === 'update_linked_item') {
            $linkId = (int)($input['id'] ?? 0);
            if (!$linkId) error('id required', 422);
            $qty = (float)($input['default_quantity'] ?? 1.0);
            $storeId = !empty($input['store_id']) ? (int)$input['store_id'] : null;
            $notes = trim($input['notes'] ?? '');

            $pdo->prepare("UPDATE service_catalog_items SET default_quantity = ?, store_id = ?, notes = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$qty, $storeId, $notes, $linkId]);
            success(null, 'Linked item updated');
        }

        // action=import_tariff — the tariff sheet (RHIA code, Service, Procedure name, RAMA, Private/non-insured, East Africa, Other African, Rest of world).
        // Matched on the RHIA code: changed prices / names are updated, new codes added. dry_run=1 only counts (preview).
        if ($action === 'import_tariff') {
            if (!function_exists('isUserAdmin') || !isUserAdmin($pdo)) error('Only administrators can import the tariff', 403);
            $rows = $input['rows'] ?? [];
            if (!$rows || !is_array($rows)) error('No data rows provided', 422);
            $dry = !empty($input['dry_run']);
            $find = $pdo->prepare("SELECT id, procedure_name, COALESCE(price_public,0) pub, COALESCE(price_private,0) priv, COALESCE(price_non_insured,0) ni,
                                          COALESCE(price_east_africa,0) ea, COALESCE(price_africa,0) af, COALESCE(price_world,0) w FROM service_catalog WHERE rhic = ? ORDER BY is_active DESC, id LIMIT 1");
            $ins = $pdo->prepare("INSERT INTO service_catalog (rhic, speciality, ichi_code, procedure_name, primary_health_facility, secondary_health_facility, tertiary_health_facility, is_active, created_at) VALUES (?,?,?,?,0,0,0,1,NOW())");
            $out = ['updated' => 0, 'added' => 0, 'unchanged' => 0, 'skipped' => 0, 'insurer_rows' => 0, 'changes' => [], 'new' => []];
            $seen = [];
            $pdo->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $code = strtoupper(trim((string)($r['rhic'] ?? '')));
                    $name = trim((string)($r['name'] ?? ''));
                    if ($code === '' || $name === '' || isset($seen[$code])) { $out['skipped']++; continue; }
                    $seen[$code] = 1;
                    $p = ['rama' => (float)($r['rama'] ?? 0), 'private' => (float)($r['private'] ?? 0), 'ea' => (float)($r['ea'] ?? 0), 'af' => (float)($r['af'] ?? 0), 'world' => (float)($r['world'] ?? 0)];
                    $find->execute([$code]);
                    $c = $find->fetch(PDO::FETCH_ASSOC);
                    if (!$c) {
                        $out['added']++;
                        if (count($out['new']) < 50) $out['new'][] = "$code $name";
                        if (!$dry) { $ins->execute([$code, sc_sheet_speciality((string)($r['service'] ?? '')), '', $name]); sc_set_tariff($pdo, (int)$pdo->lastInsertId(), $p); }
                        continue;
                    }
                    $same = abs($c['pub'] - $p['rama']) < 0.01 && abs($c['priv'] - $p['private']) < 0.01 && abs($c['ni'] - $p['private']) < 0.01
                         && abs($c['ea'] - $p['ea']) < 0.01 && abs($c['af'] - $p['af']) < 0.01 && abs($c['w'] - $p['world']) < 0.01;
                    if ($same) { $out['unchanged']++; continue; }   // prices only: names stay as they are (other screens find services by name)
                    $out['updated']++;
                    if (count($out['changes']) < 200) $out['changes'][] = ['code' => $code, 'name' => $c['procedure_name'],
                        'rama' => [(float)$c['pub'], $p['rama']], 'private' => [(float)$c['priv'], $p['private']]];
                    if (!$dry) {
                        $out['insurer_rows'] += sc_set_tariff($pdo, (int)$c['id'], $p);
                    }
                }
                if ($dry) $pdo->rollBack(); else $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error('Import failed, nothing was changed: ' . $e->getMessage(), 500); }
            if (!$dry && function_exists('log_activity')) log_activity($pdo, 'UPDATE', 'service_catalog', "Tariff imported: {$out['updated']} updated, {$out['added']} added, {$out['insurer_rows']} insurer prices moved");
            success($out, $dry ? 'Preview' : "Tariff imported: {$out['updated']} updated, {$out['added']} added, {$out['unchanged']} already up to date");
        }

        // CSV Import action
        if ($action === 'import') {
            if (empty($input['rows']) || !is_array($input['rows'])) {
                error('No data rows provided', 422);
            }
            $rows = $input['rows'];
            $imported = 0;
            $errors = [];

            $stmt = $pdo->prepare("INSERT INTO service_catalog (rhic, speciality, ichi_code, procedure_name, primary_health_facility, secondary_health_facility, tertiary_health_facility, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");

            foreach ($rows as $i => $row) {
                $procedure = trim($row['procedure_name'] ?? '');
                if (empty($procedure)) {
                    $errors[] = "Row " . ($i+2) . ": Missing procedure name";
                    continue;
                }
                try {
                    $stmt->execute([
                        trim($row['rhic'] ?? ''),
                        trim($row['speciality'] ?? ''),
                        trim($row['ichi_code'] ?? ''),
                        $procedure,
                        (float)($row['primary_health_facility'] ?? 0),
                        (float)($row['secondary_health_facility'] ?? 0),
                        (float)($row['tertiary_health_facility'] ?? 0)
                    ]);
                    $imported++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($i+2) . ": " . $e->getMessage();
                }
            }

            $msg = "Successfully imported $imported of " . count($rows) . " services.";
            if ($errors) $msg .= " Errors: " . count($errors);
            success(['imported' => $imported, 'errors' => $errors], $msg);
        }

        // Regular single create
        if (empty($input['procedure_name'])) error('Procedure name is required', 422);

        $pr = fn($k) => ($input[$k] ?? '') === '' ? null : (float)$input[$k];   // price lists: blank = not set
        $stmt = $pdo->prepare("INSERT INTO service_catalog (rhic, speciality, ichi_code, procedure_name, primary_health_facility, secondary_health_facility, tertiary_health_facility, price_public, price_private, price_non_insured, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW())");
        $stmt->execute([
            trim($input['rhic'] ?? ''),
            trim($input['speciality'] ?? ''),
            trim($input['ichi_code'] ?? ''),
            trim($input['procedure_name']),
            (float)($input['primary_health_facility'] ?? 0),
            (float)($input['secondary_health_facility'] ?? 0),
            (float)($input['tertiary_health_facility'] ?? 0),
            $pr('price_public'), $pr('price_private'), $pr('price_non_insured')
        ]);
        $newId = (int)$pdo->lastInsertId();
        if (!empty($input['tariff']) && is_array($input['tariff'])) sc_set_tariff($pdo, $newId, $input['tariff']);
        success(['id' => $newId], 'Service created', 201);
    }

    // PUT - update
    if ($method === 'PUT') {

        if ($action === 'update_linked_item') {
            $linkId = (int)($input['id'] ?? $id);
            if (!$linkId) error('id required', 422);
            $qty = (float)($input['default_quantity'] ?? 1.0);
            $storeId = !empty($input['store_id']) ? (int)$input['store_id'] : null;
            $notes = trim($input['notes'] ?? '');

            $pdo->prepare("UPDATE service_catalog_items SET default_quantity = ?, store_id = ?, notes = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$qty, $storeId, $notes, $linkId]);
            success(null, 'Linked item updated');
        }

        if (!$id) error('Service ID required', 422);

        $chk = $pdo->prepare("SELECT id FROM service_catalog WHERE id=?");
        $chk->execute([$id]);
        if (!$chk->fetch()) error('Service not found', 404);

        $allowed = ['rhic','speciality','ichi_code','procedure_name','primary_health_facility','secondary_health_facility','tertiary_health_facility','price_public','price_private','price_non_insured','is_active'];
        $fields = []; $params = [];
        foreach ($allowed as $f) {
            if (array_key_exists($f, $input)) {
                $fields[] = "$f=?";
                $params[] = $f === 'is_active' ? (empty($input[$f]) ? 0 : 1) : ($input[$f] === '' && substr($f, -9) === '_facility' ? 0 : ($input[$f] === '' && strpos($f, 'price_') === 0 ? null : $input[$f]));
            }
        }
        $hasTariff = !empty($input['tariff']) && is_array($input['tariff']);
        if (!$fields && !$hasTariff) error('Nothing to update', 422);
        if ($fields) { $params[] = $id; $pdo->prepare("UPDATE service_catalog SET " . implode(',', $fields) . " WHERE id=?")->execute($params); }
        $moved = $hasTariff ? sc_set_tariff($pdo, $id, $input['tariff']) : 0;
        success(['insurer_rows' => $moved], 'Service updated' . ($moved ? " ({$moved} insurer price(s) moved with the tariff)" : ''));
    }

    // DELETE
    if ($method === 'DELETE') {
        if ($action === 'unlink_item') {
            $linkId = $id ?: (int)($_GET['link_id'] ?? 0);
            $serviceId = (int)($_GET['service_id'] ?? 0);
            $itemId = (int)($_GET['item_id'] ?? 0);

            if ($linkId > 0) {
                $pdo->prepare("DELETE FROM service_catalog_items WHERE id=?")->execute([$linkId]);
            } elseif ($serviceId > 0 && $itemId > 0) {
                $pdo->prepare("DELETE FROM service_catalog_items WHERE service_id=? AND item_id=?")->execute([$serviceId, $itemId]);
            } else {
                error('id or (service_id and item_id) required', 422);
            }
            success(null, 'Inventory item disconnected successfully');
        }

        if (!$id) error('Service ID required', 422);
        $chk = $pdo->prepare("SELECT id FROM service_catalog WHERE id=?");
        $chk->execute([$id]);
        if (!$chk->fetch()) error('Service not found', 404);
        try { $pdo->prepare("DELETE FROM service_catalog WHERE id=?")->execute([$id]); }
        catch (PDOException $e) { error('This service is used by existing records and cannot be deleted. Deactivate it instead.', 409); }
        success(null, 'Service deleted');
    }

    error('Method not allowed', 405);
} catch (PDOException $e) {
    error('Database error: ' . $e->getMessage(), 500);
}
?>
