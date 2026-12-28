-- CMV IgM + CMV IgG become one exam, CMV IgM/IgG, at 4,000 RWF for every insurer and private patients.
-- Same change as cmv_combined.php, for phpMyAdmin. Old invoices are not touched. Does nothing if already applied.
START TRANSACTION;
SET @done = (SELECT COUNT(*) FROM hospital_settings WHERE setting_key = 'cmv_combined_v1');
SET @igm = (SELECT MIN(id) FROM service_catalog WHERE TRIM(procedure_name) = 'CMV IgM');
SET @igg = (SELECT MIN(id) FROM service_catalog WHERE TRIM(procedure_name) = 'CMV IgG');
SET @go = (@done = 0 AND @igm IS NOT NULL AND @igg IS NOT NULL);
INSERT INTO service_catalog (speciality, ichi_code, procedure_name)
  SELECT speciality, ichi_code, 'CMV IgM/IgG' FROM service_catalog WHERE id = @igm AND @go = 1
  AND (SELECT COUNT(*) FROM service_catalog x WHERE x.procedure_name = 'CMV IgM/IgG') = 0;
SET @new = (SELECT MIN(id) FROM service_catalog WHERE procedure_name = 'CMV IgM/IgG');
UPDATE service_catalog SET is_active = 1, primary_health_facility = 4000, secondary_health_facility = 4000, tertiary_health_facility = 4000,
  price_public = 4000, price_private = 4000, price_non_insured = 4000, price_east_africa = 4000, price_africa = 4000, price_world = 4000
  WHERE id = @new AND @go = 1;
INSERT INTO insurance_procedure_prices (service_id, insurance_id, price)
  SELECT @new, id, 4000 FROM insurance_companies WHERE @go = 1 ON DUPLICATE KEY UPDATE price = 4000;
SET @params = (SELECT COUNT(*) FROM lab_test_parameters WHERE service_id = @new);
SET @pm = (SELECT COUNT(*) FROM lab_test_parameters WHERE service_id = @igm);
SET @pg = (SELECT COUNT(*) FROM lab_test_parameters WHERE service_id = @igg);
INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, normal_min, normal_max, options, normal_value, sort_order)
  SELECT @new, test_name, param_type, unit, normal_min, normal_max, options, normal_value, sort_order + IF(service_id = @igg, 100, 0)
  FROM lab_test_parameters WHERE service_id IN (@igm, @igg) AND @go = 1 AND @params = 0;
INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, options, normal_value, sort_order)
  SELECT @new, 'CMV IgM', 'pos_neg', '', 'Negative,Positive', 'Negative', 1 FROM service_catalog WHERE id = @new AND @go = 1 AND @params = 0 AND @pm = 0;
INSERT INTO lab_test_parameters (service_id, test_name, param_type, unit, options, normal_value, sort_order)
  SELECT @new, 'CMV IgG', 'pos_neg', '', 'Negative,Positive', 'Negative', 101 FROM service_catalog WHERE id = @new AND @go = 1 AND @params = 0 AND @pg = 0;
INSERT IGNORE INTO service_catalog_items (service_id, item_id, default_quantity, store_id, notes)
  SELECT @new, item_id, default_quantity, store_id, notes FROM service_catalog_items WHERE service_id IN (@igm, @igg) AND @go = 1;
UPDATE service_catalog SET is_active = 0 WHERE TRIM(procedure_name) IN ('CMV IgM', 'CMV IgG') AND @go = 1;
INSERT INTO hospital_settings (setting_key, setting_value) SELECT 'cmv_combined_v1', NOW() FROM service_catalog WHERE id = @new AND @go = 1;
COMMIT;
SELECT id, procedure_name, IF(is_active = 1, 'Shown', 'Hidden') AS status, price_public, price_private, price_non_insured
  FROM service_catalog WHERE TRIM(procedure_name) IN ('CMV IgM', 'CMV IgG', 'CMV IgM/IgG') ORDER BY id;
