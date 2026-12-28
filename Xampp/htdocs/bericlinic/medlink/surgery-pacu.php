<?php
// Surgery & Anaesthesia: PACU. Same page engine as Medical Documents, in surgery mode (tabs come from SX_PAGES in js/surgery-templates.js).
$docMode = 'surgery'; $sxPage = 'pacu'; $sxDefault = 'pacu-observations';
$sxTitle = 'PACU'; $sxDesc = 'Recovery room registers';
require __DIR__ . '/medical-documents.php';
