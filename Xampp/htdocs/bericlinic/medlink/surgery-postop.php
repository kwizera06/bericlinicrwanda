<?php
// Surgery & Anaesthesia: Post-operative. Same page engine as Medical Documents, in surgery mode (tabs come from SX_PAGES in js/surgery-templates.js).
$docMode = 'surgery'; $sxPage = 'postop'; $sxDefault = 'postop-review';
$sxTitle = 'Post-operative'; $sxDesc = 'Post-operative review, discharge, transfusion, incidents and follow-up';
require __DIR__ . '/medical-documents.php';
