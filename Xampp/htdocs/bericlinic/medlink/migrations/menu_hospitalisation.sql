-- Rename the menu item "Admitted Care" to "Hospitalisation". Safe to re-run.
UPDATE nav_menu_items SET title = 'Hospitalisation'
WHERE url = 'nursing.php?module=nursing&sub=patients' AND title = 'Admitted Care';
