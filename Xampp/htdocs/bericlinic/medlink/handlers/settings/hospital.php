<?php
// handlers/settings/hospital.php
require_once __DIR__ . '/../../includes/database.php';

function jsonResponse($d,$s=200){http_response_code($s);echo json_encode($d);exit();}
function success($d=null,$m='Success',$s=200){jsonResponse(['success'=>true,'message'=>$m,'data'=>$d],$s);}
function error($m,$s=400){jsonResponse(['success'=>false,'message'=>$m],$s);}

$method = $_SERVER['REQUEST_METHOD'];

try {
    // hospital_settings table is created by migrate.php

    // GET - Load all settings
    if ($method === 'GET') {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM hospital_settings");
        $rows = $stmt->fetchAll();
        $data = [];
        foreach ($rows as $row) {
            $data[$row['setting_key']] = $row['setting_value'];
        }
        success($data);
    }

    // POST - Save settings
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        $section = $input['section'] ?? '';
        unset($input['section']);

        if (empty($input)) error('No data to save', 422);

        // Zoning (catchment area used by the HMIS report): JSON list of {province_id, district_id, sector_id, names}
        if (array_key_exists('hospital_zones', $input)) {
            $zones = json_decode((string)$input['hospital_zones'], true);
            if (!is_array($zones)) error('Invalid zoning data', 422);
            $clean = [];
            foreach ($zones as $z) {
                if (!is_array($z) || (int)($z['province_id'] ?? 0) < 1 || (int)($z['district_id'] ?? 0) < 1 || (int)($z['sector_id'] ?? 0) < 1) error('Each zone needs a province, a district and a sector', 422);
                $clean[(int)$z['sector_id']] = ['province_id'=>(int)$z['province_id'],'province'=>mb_substr((string)($z['province'] ?? ''),0,100),
                    'district_id'=>(int)$z['district_id'],'district'=>mb_substr((string)($z['district'] ?? ''),0,100),
                    'sector_id'=>(int)$z['sector_id'],'sector'=>mb_substr((string)($z['sector'] ?? ''),0,100)];
            }
            $input['hospital_zones'] = json_encode(array_values($clean), JSON_UNESCAPED_UNICODE);
        }

        // Public website URL used in document QR codes: http(s) only, no trailing slash
        if (array_key_exists('website_url', $input)) {
            $u = rtrim(trim((string)$input['website_url']), '/');
            if ($u !== '' && (!preg_match('#^https?://#i', $u) || !filter_var($u, FILTER_VALIDATE_URL))) error('Website URL must start with http:// or https:// (for example https://yourhospital.rw/system)', 422);
            $input['website_url'] = $u;
        }

        $stmt = $pdo->prepare("INSERT INTO hospital_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

        foreach ($input as $key => $value) {
            $stmt->execute([$key, $value]);
        }

        $sectionName = $section === 'hospital_info' ? 'Hospital information' : ($section === 'hospital_zoning' ? 'Hospital zoning' : 'Document settings');
        success(null, $sectionName . ' saved successfully');
    }

    error('Method not allowed', 405);
} catch (PDOException $e) {
    error('Database error: ' . $e->getMessage(), 500);
}
?>
