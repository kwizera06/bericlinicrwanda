<?php
// handlers/insurance/files.php: insurance price books ("files") for insurance.php?sub=files
// GET            -> list books with their insurers + counts
// GET ?id=&kind=services|inventory&search=&page= -> priced items of one book (taken from its first insurer that has prices)
// POST action=save {id?, name, description, company_ids[]} | action=delete {id}
require_once __DIR__ . '/../../includes/database.php';

function jr($d, $s = 200) { http_response_code($s); echo json_encode($d); exit(); }
$method = $_SERVER['REQUEST_METHOD'];
$in = json_decode(file_get_contents('php://input'), true) ?? [];

try {
    if ($method === 'POST') {
        $act = $in['action'] ?? '';
        $id = (int)($in['id'] ?? 0);
        if ($act === 'delete') {
            if (!$id) jr(['success' => false, 'message' => 'id required'], 422);
            $pdo->prepare("UPDATE insurance_companies SET price_book_id = NULL WHERE price_book_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM insurance_price_books WHERE id = ?")->execute([$id]);
            jr(['success' => true, 'message' => 'Deleted']);
        }
        if ($act === 'set_price') { // one price for every insurer in the file (they share prices)
            $row = (int)($in['row_id'] ?? 0); $price = $in['price'] ?? '';
            if (!$id || !$row || $price === '' || !is_numeric($price) || (float)$price < 0) jr(['success' => false, 'message' => 'A price of 0 or more is required'], 422);
            $price = (float)$price;
            $ids = $pdo->prepare("SELECT id FROM insurance_companies WHERE price_book_id = ?"); $ids->execute([$id]);
            $inv = ($in['kind'] ?? '') === 'inventory';
            $st = $pdo->prepare($inv
                ? "INSERT INTO item_insurance_prices (item_id,insurance_id,price,insurance_pays) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price), insurance_pays=VALUES(insurance_pays)"
                : "INSERT INTO insurance_procedure_prices (service_id,insurance_id,price) VALUES (?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price)");
            foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $cid) $st->execute($inv ? [$row, $cid, $price, $price] : [$row, $cid, $price]);
            jr(['success' => true, 'message' => 'Price saved']);
        }
        if ($act === 'set_speciality') { // speciality lives on the service itself, so it changes for every insurer
            $row = (int)($in['row_id'] ?? 0); $sp = trim((string)($in['speciality'] ?? ''));
            if (!$row || $sp === '') jr(['success' => false, 'message' => 'Speciality is required'], 422);
            $pdo->prepare("UPDATE service_catalog SET speciality = ? WHERE id = ?")->execute([$sp, $row]);
            jr(['success' => true, 'message' => 'Speciality saved']);
        }
        if ($act !== 'save') jr(['success' => false, 'message' => 'Unknown action'], 422);
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') jr(['success' => false, 'message' => 'Name is required'], 422);
        $desc = trim((string)($in['description'] ?? ''));
        $pdo->beginTransaction();
        if ($id) {
            $pdo->prepare("UPDATE insurance_price_books SET name = ?, description = ? WHERE id = ?")->execute([$name, $desc, $id]);
            $pdo->prepare("UPDATE insurance_companies SET price_book_id = NULL WHERE price_book_id = ?")->execute([$id]);
        } else {
            $pdo->prepare("INSERT INTO insurance_price_books (name, description, sort_order) SELECT ?, ?, COALESCE(MAX(sort_order),0)+1 FROM insurance_price_books")->execute([$name, $desc]);
            $id = (int)$pdo->lastInsertId();
        }
        $ids = array_values(array_filter(array_map('intval', $in['company_ids'] ?? [])));
        if ($ids) $pdo->prepare("UPDATE insurance_companies SET price_book_id = ? WHERE id IN (" . implode(',', $ids) . ")")->execute([$id]);
        $pdo->commit();
        jr(['success' => true, 'message' => 'Saved', 'id' => $id]);
    }

    $id = (int)($_GET['id'] ?? 0);
    if ($id) {
        $kind = ($_GET['kind'] ?? 'services') === 'inventory' ? 'inventory' : 'services';
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = 25;
        $search = '%' . trim((string)($_GET['search'] ?? '')) . '%';
        $tbl = $kind === 'inventory' ? 'item_insurance_prices' : 'insurance_procedure_prices';
        $key = $kind === 'inventory' ? 'item_id' : 'service_id';
        // representative insurer: the one in this book with the most prices (prices are the same across a book's insurers)
        $q = $pdo->prepare("SELECT c.id, c.name FROM insurance_companies c JOIN $tbl p ON p.insurance_id = c.id WHERE c.price_book_id = ? GROUP BY c.id ORDER BY COUNT(*) DESC LIMIT 1");
        $q->execute([$id]);
        $rep = $q->fetch(PDO::FETCH_ASSOC);
        if (!$rep) jr(['success' => true, 'data' => ['rows' => [], 'total' => 0, 'pages' => 1, 'page' => 1, 'insurer' => null]]);
        $from = $kind === 'inventory'
            ? "FROM item_insurance_prices p JOIN items x ON x.id = p.item_id WHERE p.insurance_id = ? AND (x.name LIKE ? OR x.item_code LIKE ?)"
            : "FROM insurance_procedure_prices p JOIN service_catalog x ON x.id = p.service_id WHERE p.insurance_id = ? AND (x.procedure_name LIKE ? OR x.ichi_code LIKE ?)";
        $cols = $kind === 'inventory' ? "x.id AS row_id, x.name AS name, x.item_code AS code, '' AS speciality" : "x.id AS row_id, x.procedure_name AS name, x.ichi_code AS code, x.speciality AS speciality";
        $n = $pdo->prepare("SELECT COUNT(*) $from"); $n->execute([$rep['id'], $search, $search]);
        $total = (int)$n->fetchColumn();
        $r = $pdo->prepare("SELECT $cols, p.price $from ORDER BY name LIMIT $per OFFSET " . (($page - 1) * $per));
        $r->execute([$rep['id'], $search, $search]);
        jr(['success' => true, 'data' => ['rows' => $r->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'pages' => max(1, (int)ceil($total / $per)), 'page' => $page, 'insurer' => $rep['name'], 'specialities' => $kind === 'services' ? $pdo->query("SELECT DISTINCT speciality FROM service_catalog WHERE speciality IS NOT NULL AND speciality <> '' ORDER BY speciality")->fetchAll(PDO::FETCH_COLUMN) : []]]);
    }

    $books = $pdo->query("SELECT id, name, description FROM insurance_price_books ORDER BY sort_order, id")->fetchAll(PDO::FETCH_ASSOC);
    $comp = $pdo->query("SELECT id, name, price_book_id FROM insurance_companies ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($books as &$b) {
        $b['companies'] = array_values(array_filter($comp, fn($c) => (int)$c['price_book_id'] === (int)$b['id']));
        $b['custom_desc'] = (string)$b['description'];
        if ($b['description'] === '' || $b['description'] === null) $b['description'] = implode(' / ', array_column($b['companies'], 'name'));
    }
    jr(['success' => true, 'data' => ['books' => $books, 'companies' => $comp]]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    jr(['success' => false, 'message' => $e->getMessage()], 500);
}
