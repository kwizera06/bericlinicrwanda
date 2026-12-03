<?php
// employees_insert.php: seed users (admin + staff). Skips any row whose username or email already exists (ids are auto-assigned).
if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/includes/database.php';

// id, employee_id, first_name, last_name, email, username, password_hash, role, role_id, department_id, last_login, created_at, updated_at
$H = '$2y$10$LoLxQhJrgEQB.CeNVAmT8.jfQ.HNjiA13OiFS3NtgUb5Z0A.R.rTi'; // shared default password hash
$rows = [
[21,null,'System','Administrator','admin@gmail.com','admin','$2y$10$MuGb/fYFJECwHhU56fgF7uD2gLs3foGZbKJhlGBHIT04jFInek4QG','admin',1,null,'2026-11-16 11:45:08','2026-10-12 19:07:07','2026-11-16 11:45:08'],
[59,null,'karibu','Manage','doctorgeneral@gmail.com','doctorgeneral',$H,'doctor',2,11,'2026-11-13 08:37:05','2026-11-08 22:22:06','2026-11-13 08:37:05'],
[60,'DEP-180958','Doctor','Hospitalization','doctorhospitalization@gmail.com','doctorhospitalization',$H,'doctor',2,4,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[61,'DEP-BEBD58','Doctor','Dental','doctordental@gmail.com','doctordental',$H,'doctor',2,26,'2026-11-13 14:12:52','2026-11-08 22:22:06','2026-11-13 14:12:52'],
[62,'DEP-F51C97','Doctor','Physiotherapy','doctorphysio@gmail.com','doctorphysio',$H,'doctor',2,29,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[63,'DEP-391FA3','Doctor','Obstetrics Gynecology','doctorgynecology@gmail.com','doctorgynecology',$H,'doctor',2,31,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[64,'DEP-36126B','Doctor','Pediatrics','doctorpediatrics@gmail.com','doctorpediatrics',$H,'doctor',2,35,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[65,'DEP-4578A3','Doctor','Internal Medicine','doctorinternal@gmail.com','doctorinternal',$H,'doctor',2,79,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[66,'DEP-93124E','Nurse','Department','nurse@gmail.com','nurse',$H,'nurse',3,null,'2026-11-13 14:01:56','2026-11-08 22:22:06','2026-11-13 14:01:56'],
[67,'DEP-82DE83','HR','Department','hr@gmail.com','hr',$H,'hr_manager',7,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[68,'DEP-7530ED','Procurement','Department','procurement@gmail.com','procurement',$H,'procurement',22,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[69,'DEP-59CAA5','Finance','Department','finance@gmail.com','finance',$H,'accountant',6,null,'2026-11-12 21:15:25','2026-11-08 22:22:06','2026-11-12 21:15:25'],
[70,'DEP-CECFCE','Store','Keeper','storekeeper@gmail.com','storekeeper',$H,'storekeeper',10,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[71,'DEP-0B6C8C','Reception','Department','receptionist@gmail.com','receptionist',$H,'receptionist',4,2,'2026-11-13 13:59:37','2026-11-08 22:22:06','2026-11-13 13:59:37'],
[72,'DEP-B49C20','Pharmacy','Department','pharmacist@gmail.com','pharmacist',$H,'pharmacist',5,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[73,'DEP-CBF66B','Laboratory','Department','labtech@gmail.com','labtech',$H,'lab_tech',8,36,'2026-11-13 08:04:08','2026-11-08 22:22:06','2026-11-13 08:04:08'],
[74,'DEP-5E4851','Clinical','Director','clinicaldirector@gmail.com','clinicaldirector',$H,'clinical_director',11,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[75,'DEP-CB18BC','Managing','Director','managingdirector@gmail.com','managingdirector',$H,'managing_director',12,null,null,'2026-11-08 22:22:06','2026-11-08 22:22:06'],
[76,'EMP-00003','Olivier','NSHIMIYE','olivanos02@gmail.com','olivier.nshimiye','$2y$10$FnAIpBSyr0RVCvPzE7lmSeMPFM/T4.By8IqdSalSY.TS1QckX.eam','accountant',6,65,'2026-11-16 06:52:43','2026-11-09 08:27:11','2026-11-16 06:52:43'],
[77,'EMP-00005','Mukaneza','Claudia','taylorclaudia05@gmail.com','mukaneza.claudia','$2y$10$6cUt70Ry5baKQHg283.Ff.heIRP.ItjL1Il5e3Sbm9o6pd2jY5jqO','lab_tech',8,36,'2026-11-13 17:15:57','2026-11-09 08:27:58','2026-11-13 17:15:57'],
[78,'EMP-00004','Bikorimana','Isaac','bikorisaac1@gmail.com','bikorimana.isaac','$2y$10$/t99AVHIn.wNUaLVumMIce7fdkIgCIIonGhKAYCQK0M9kGin/3Opu','nurse',3,53,'2026-11-12 05:29:26','2026-11-09 08:28:28','2026-11-12 05:29:26'],
[79,'EMP-00002','Iradukunda Nzaramba Yves','christian','iradchris2019@gmail.com','iradukundanzarambayves.christian','$2y$10$cQnoL4jBKsf5beYRrIpT0OquI0SyHVngPruK6gqcT8PywSShXxp9O','receptionist',4,2,'2026-11-10 07:57:36','2026-11-09 08:29:18','2026-11-10 07:57:36'],
[80,'EMP-00001','Batagata','Emmanuel','batamanue@gmail.com','batagata.emmanuel','$2y$10$RhPkBDmmt3rHvZ.ZU7dA1.WuqQ/pDI4k26PypNRvf7Qr29OEoLJmm','admin',1,1,'2026-11-16 08:21:32','2026-11-09 08:30:01','2026-11-16 08:21:32'],
[81,'EMP-00008','Nshimiyimana','Alexis','anshimiyimana305@gmail.com','nshimiyimana.alexis','$2y$10$6zWLLVH/sCN2Ohcs1Ts2P.hSr/Z8zJLWppA/y005CEkK34jjNjHzW','nurse',3,53,'2026-11-10 08:45:32','2026-11-10 07:58:20','2026-11-10 08:45:32'],
[82,'EMP-00006','Ngabonziza','Bonfils','bonngabo100@gmail.com','Bonfils','$2y$10$6Y8aawHqTEp0CY4mbhGxou3Mxl9nFwtGRaiCn1Z8a/leogV3foAbO','receptionist',4,null,'2026-11-10 09:21:08','2026-11-10 07:58:29','2026-11-10 09:21:08'],
[83,'EMP-00007','Gasamagera','Protais','gasamageraprotais@gmail.com','gasamagera.protais','$2y$10$6pPXcanx39RMZLI9PJV3Ze4/pfqN.c4s7XY24LbYwqcwQNPiIYXIO','nurse',3,53,'2026-11-13 11:29:25','2026-11-10 07:58:42','2026-11-13 11:29:25'],
[84,'EMP-00009','BUCYANAYANDI','Jean Pierre','bujepie@gmail.com','bucyanayandi.jeanpierre','$2y$10$zSYg9EzVgH3DId0oHlGwDuxyf6O8TNUpOFBiRM9OGEgA/QsYcbkdm','clinical_director',11,35,'2026-11-10 11:11:01','2026-11-10 08:48:22','2026-11-10 11:11:01'],
[85,null,'isezerano','rebecca','rebeccaisezerano99@gmail.com','irebecca','$2y$10$bOdld7RmvSK.ux7OWhgRgeqiiHak5ca8lRhyPdu9KeCjjOifNWXHu','receptionist',4,null,'2026-11-10 10:43:43','2026-11-10 09:31:37','2026-11-10 10:43:43'],
[86,'EMP-00010','Jean Maurice','MUNYABARENZI','mujmaurice@gmail.com','jeanmaurice.munyabarenzi','$2y$10$Dc7reTO7cPr3XLoXpZZ0m.dIs9JO9VsHC5AqlXqinXb4qUZfope3.','doctor',2,31,'2026-11-13 14:36:05','2026-11-10 09:40:42','2026-11-13 14:36:05'],
[87,null,'Janet','Mukandahiro','jannetmukandahiro@gmail.com','Janet','$2y$10$6hCcO4JizDfAXjqAmh9os.3Vv9sy6/We6fPaiIE3eTvzzC5PusNLS','receptionist',4,null,'2026-11-10 12:50:26','2026-11-10 12:03:00','2026-11-10 12:50:26'],
[88,null,'mujawimana','diane','mujawdidy@gmail.com','Diane','$2y$10$E0LTXBo9FkaByCzPAcE53.4yCNSegJ1FwB7sdPtuv/n/Fc.gKLFPq','nurse',3,null,'2026-11-10 13:56:37','2026-11-10 13:14:36','2026-11-10 13:56:37'],
[89,null,'ilibagiza','Germaaine','ilibagizag02@gmail.com','Germaine','$2y$10$.sBptaoevEsNYj64plVc3enoxOrFdd1Y0eTyireU83Y7n46NWIaRO','nurse',3,null,'2026-11-13 11:28:04','2026-11-10 14:01:30','2026-11-13 11:28:04'],
[90,'EMP-00011','RUKERAMIHIGO','Christophe','chrirukera24@gmail.com','rukeramihigo.christophe','$2y$10$lqs.PTPRVftiUJx.m2htcusxaL/hPgSI5ysTvjRLu8Kb9xgtXiwj2','lab_tech',8,36,'2026-11-12 07:25:53','2026-11-12 07:24:28','2026-11-12 07:25:53'],
[91,null,'Ineza','Ange Diane','inezaangediane@gmail.com','Ange Diane','$2y$10$nGJp3pRlevrmZCrgL7LVVevItpWjaMidDMiUeMQjnVhdFnG1yH/M.','receptionist',4,null,'2026-11-12 07:29:51','2026-11-12 07:28:43','2026-11-12 07:29:51'],
[92,'EMP-00012','NDAHIRO','Regis','ndahiroregis@gmail.com','ndahiro.regis','$2y$10$be8s8VZukBxJXTvq4S8hX.TbyGCM0dxnKRUV8YTuE4vmQEGfZp9iu','lab_tech',8,36,'2026-11-16 06:40:48','2026-11-12 08:10:20','2026-11-16 06:40:48'],
[93,null,'SHYAKA','Egide','Shyakaegide107@gmail.com','Shyakaegide107@gmail.com','$2y$10$KeivfTV9pcAtmfEfO04aleM8wCXNoFkGyvcdISOBKhAmnTfG3CBtO','receptionist',4,null,'2026-11-12 08:30:26','2026-11-12 08:29:30','2026-11-12 08:30:26'],
[94,'EMP-00013','Jean de Dieu','Hagenimana','jeanhagena86@gmail.com','jeandedieu.hagenimana','$2y$10$J2lQK.XS0YJ1/Th1W/LOluFry4fWmqxsKRWrnm2hCUHmR1gioR1J2','doctor',2,26,'2026-11-13 11:32:19','2026-11-12 08:36:22','2026-11-13 11:32:19'],
[95,'EMP-00014','CEDRIC','MUHOZA','muhoced99@gmail.com','cedric.muhoza','$2y$10$S4THi67M.UukMTTwrhVn/.8nIS0AZzXXlTnfkTNfGSHtM5xQy3JFW','doctor',2,26,'2026-11-12 09:12:43','2026-11-12 09:11:50','2026-11-12 09:12:43'],
[96,'EMP-00015','Murekatete','Nadine','tetenadine10@gmail.com','murekatete.nadine','$2y$10$dEZ3.mW9HZ8iyVbFLwRKueekulSZVUx1MxDtyr8Jabp12r44W9Vle','accountant',6,65,'2026-11-13 07:12:04','2026-11-12 10:48:21','2026-11-13 07:12:04'],
[97,'EMP-00016','KAMPUNDU','BELINE','beline@gmail.com','kampundu.beline','$2y$10$QIn7DI3t9zM.X4Qfwl44OeyfYKvJJKO/rbQituaRefQ90wZ3XPDHS','receptionist',4,65,'2026-11-12 11:24:26','2026-11-12 11:13:18','2026-11-12 11:24:26'],
[98,'EMP-00017','Angelique','Ntakirutimana','ntakia2020@gmail.com','angelique.ntakirutimana','$2y$10$Ff2Q3GEWfMr8AYmyZd6C7.oqwwfVhP0PABvx.KVCnrCIUTVn3YSH2','accountant',6,1,'2026-11-12 12:39:10','2026-11-12 12:35:16','2026-11-12 12:39:10'],
[99,null,'Izanivyiza','Aline','yanwinner2012@gmail.com','Aline','$2y$10$eM8K9xqy32hcxOEi.dD4lOKq/ox1QO/Yh5tDN4ak7CEq9B4Xdemku','nurse',3,null,'2026-11-13 07:23:21','2026-11-13 06:54:14','2026-11-13 07:23:21'],
[100,null,'rafiki','justin','rafikijustin21@gmail.com','rafiki','$2y$10$rh87PAn8jz8tH0a5ft/T7evM4yjTXZ6PvivySYnVsax4cZL2TjuiG','lab_tech',8,null,'2026-11-13 08:56:33','2026-11-13 08:30:11','2026-11-13 08:56:33'],
[101,null,'Doctor','General','doctor@gmail.com','Doctor General','$2y$10$F9cZxdiq2T6Sj1u0N2/rLeJgtLNtkm7Y7OAmMxLTAbyvSq4nr31nK','doctor',2,null,'2026-11-13 10:40:35','2026-11-13 08:43:02','2026-11-13 10:40:35'],
[102,null,'IMANIZABAYO','Jean Pierre','imanizabayojeanpierre@gmail.com','Peter@77','$2y$10$oksXQFKO0HYWlP49AQk3UuG2oG7v0EMBlkMld0Qx2992H.cU1gVBm','lab_tech',8,null,'2026-11-13 09:46:50','2026-11-13 09:25:32','2026-11-13 09:46:50'],
[103,null,'Muteteri','Molly','muteterimolly2@gmail.com','Muteteri Molly','$2y$10$aL4e3.Wqyp8L6RoGqWuoleiOXnMFcTFOnnXRzjhj2aVWn0Yui4UUa','receptionist',4,null,'2026-11-13 12:44:59','2026-11-13 11:37:57','2026-11-13 12:47:04'],
[104,null,'Nyandwi','sother','sother1988@gmail.com','Nyandwi Sother','$2y$10$PVe7E5eeRDMiMq8Pu8lS1OWC8OH1vSOa1ROzNvbssqiSM4WyBUeK6','doctor',2,null,'2026-11-13 13:36:06','2026-11-13 13:04:18','2026-11-13 13:36:06'],
[105,null,'Celestin','NZAFASHWANIMANA','celey9@gmail.com','celey9@gmail.com','$2y$10$Ug7c.rpjsif19WbtzHpxZ.6XHtbO.VILJQIj1.bDlHyNA.bOZudF2','doctor',2,null,'2026-11-13 13:44:23','2026-11-13 13:43:37','2026-11-13 13:44:23'],
[106,null,'Nyiransabimana','Lucie','lucienyiransabimana7@gmail.com','Lucie','$2y$10$.MxuYNffL6pglQ3ZsGG34.j/fHTkCAbXY1Lb72WaJcMSLD419VPSi','lab_tech',8,null,'2026-11-16 06:24:48','2026-11-16 06:11:45','2026-11-16 06:24:48'],
[107,null,'ABAYESU','Germain','abayesugermain@gmail.com','Germain','$2y$10$KdTitEEF70nOnuDCqXIUye9skrPvkfqwLlMLcA4rhWYnkV5Vk1BSi','nurse',3,null,'2026-11-16 07:06:02','2026-11-16 06:46:44','2026-11-16 07:06:02'],
[108,null,'Egide','KWIZERA','egidek10@gmail.com','KWIZERA Egide','$2y$10$F94YXXFVHSnzMH.64bNkEegkhRKUhjKtAR3lDLQsv79vPkmvv98mm','lab_tech',8,null,'2026-11-16 07:34:56','2026-11-16 07:31:15','2026-11-16 07:34:56'],
[109,null,'ABIZERA','Sabin','abizerasabin2@gmail.com','Sabin','$2y$10$PxlLqPoKLxICzw/GCKSdyOf6B0Gcx56MokJYVd9Ip6R4SjBLmw2le','doctor',2,null,'2026-11-16 09:19:47','2026-11-16 08:35:57','2026-11-16 09:19:47'],
[110,null,'Muhire','Pacifique','muhirepacific@gmail.com','Muhire','$2y$10$mzrnGHkxkLW1wp6COsGfguykq4xdSfXS5jEaEgRYZr8ieoFVxUcea','doctor',2,null,'2026-11-16 09:29:16','2026-11-16 09:28:31','2026-11-16 09:29:16'],
[111,null,'Kundayezu','Oda','kundaoda@gmail.com','Oda','$2y$10$eLnfw2Jt/iK8ArVYA/mhweYDmWLWcfeO8kBuTY0LSWdgJDQ1PAeCq','storekeeper',10,null,'2026-11-16 11:41:20','2026-11-16 09:47:17','2026-11-16 11:41:20'],
];

$find = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ? ORDER BY username = ? DESC LIMIT 1");
$upd = $pdo->prepare("UPDATE users SET employee_id=COALESCE(?, employee_id), first_name=?, last_name=?, email=?, username=?, password_hash=?, role=?, role_id=?, department_id=?, is_active=1, is_verified=1, last_login=?, is_blocked=0, status='active', created_at=?, updated_at=? WHERE id=?");
$ins = $pdo->prepare("INSERT INTO users (employee_id, first_name, last_name, email, username, password_hash, role, role_id, department_id, is_active, is_verified, last_login, is_blocked, status, created_at, updated_at, session_version) VALUES (?,?,?,?,?,?,?,?,?,1,1,?,0,'active',?,?,0)");

// Existing person (same username or email) is replaced IN PLACE with the new data, so their id stays
// and nothing linked to it (visits, payroll, contracts...) is cascade-deleted. Otherwise inserted.
foreach ($rows as $r) {
    $d = array_slice($r, 1);
    $find->execute([$r[5], $r[4], $r[5]]);
    $id = $find->fetchColumn();
    if ($id) { $upd->execute(array_merge($d, [$id])); echo "replaced {$r[5]} ({$r[7]})\n"; continue; }
    $ins->execute($d);
    echo "inserted {$r[5]} ({$r[7]})\n";
}
echo "Done\n";

// ---- full employee records from iramiro_final_person.sql (phone, DOB, salary, bank...). Re-runnable. ----
$pdo->exec(<<<'SQL'
INSERT INTO employees (`id`, `employee_no`, `first_name`, `last_name`, `email`, `phone`, `gender`, `date_of_birth`, `national_id`, `department_id`, `position`, `employment_type`, `employee_category`, `date_joined`, `gross_salary`, `status`, `address`, `bank_name`, `bank_account_number`, `bank_account_name`, `mlbs_amount`, `medical_amount`, `mutuelle_amount`, `intern_supervisor`, `notes`, `created_at`, `updated_at`, `intern_duration_days`, `intern_start_date`, `intern_end_date`, `casual_hourly_rate`, `casual_max_hours_per_week`, `casual_contract_end_date`, `payment_frequency`, `nationality`) VALUES
(1, 'EMP-00001', 'Batagata', 'Emmanuel', 'batamanue@gmail.com', '0788522600', 'male', '1963-12-25', '', 1, 'Admin', 'full-time', NULL, '2022-05-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-09 08:19:08', '2026-11-09 08:27:10', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(2, 'EMP-00002', 'Iradukunda Nzaramba Yves', 'christian', 'iradchris2019@gmail.com', '0786469694', 'male', '1996-06-19', '', 2, 'Cashier', 'full-time', NULL, '2000-01-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-09 08:21:22', '2026-11-09 08:21:22', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(3, 'EMP-00003', 'Olivier', 'NSHIMIYE', 'olivanos02@gmail.com', '0788414350', 'male', '1988-05-27', '1998880002278020', 65, 'Accountant', 'full-time', NULL, '2018-12-01', 4584.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-09 08:22:30', '2026-11-09 08:26:11', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(4, 'EMP-00004', 'Bikorimana', 'Isaac', 'bikorisaac1@gmail.com', '0784295999', 'male', '1990-01-01', '', 53, 'Nursing', 'full-time', NULL, '2000-01-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-09 08:23:04', '2026-11-09 08:23:04', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(5, 'EMP-00005', 'Mukaneza', 'Claudia', 'taylorclaudia05@gmail.com', '0786029290', 'female', '1990-05-01', '', 36, 'laboratoire', 'full-time', NULL, '2000-01-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-09 08:24:53', '2026-11-09 08:25:59', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(6, 'EMP-00006', 'NGABONZIZA', 'BONFILS', 'bonfilsngabo100@gmail.com', '0788441763', 'male', '1995-01-01', '1199580065016067', 65, 'Billing Officer', 'full-time', NULL, '2024-02-02', 150000.00, 'active', '', 'BANK OF KIGALI', '100063576667', 'NGABONZIZABONFILS', 0.00, 0.00, 0.00, NULL, '', '2026-11-10 06:45:10', '2026-11-10 06:45:10', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(7, 'EMP-00007', 'Gasamagera', 'Protais', 'gasamageraprotais@gmail.com', '0788754735', 'male', '1979-02-02', '1197980039760169', 53, 'Nursing', 'full-time', NULL, '2026-11-06', 100.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-10 07:55:54', '2026-11-10 07:55:54', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(8, 'EMP-00008', 'Nshimiyimana', 'Alexis', 'anshimiyimana305@gmail.com', '0783262898', 'male', '1985-07-15', '', 53, 'Nursing', 'full-time', NULL, '2021-01-01', 100.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-10 07:57:55', '2026-11-10 07:57:55', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(9, 'EMP-00009', 'BUCYANAYANDI', 'Jean Pierre', 'bujepie@gmail.com', '0788639913', 'male', '1980-03-15', '1198080043193066', 35, 'Clinical director', 'full-time', NULL, '2024-11-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-10 08:47:24', '2026-11-10 08:47:24', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(10, 'EMP-00010', 'Jean Maurice', 'MUNYABARENZI', 'mujmaurice@gmail.com', '+250788780692', 'male', '1982-10-10', '1198280051165077', 31, 'ob gyn specialist', 'full-time', NULL, '2024-12-01', 1000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-10 09:39:38', '2026-11-10 09:39:38', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(11, 'EMP-00011', 'RUKERAMIHIGO', 'Christophe', 'chrirukera24@gmail.com', '0788607146', 'male', '1979-01-01', '1197980027985001', 36, 'LABORATORY TECHNICIAN', 'full-time', NULL, '2026-01-01', 1000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 07:23:44', '2026-11-12 07:23:44', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(12, 'EMP-00012', 'NDAHIRO', 'Regis', 'ndahiroregis@gmail.com', '0787849529', 'male', '1994-01-01', '1199480106144087', 36, 'Laboratory Scientist', 'part-time', NULL, '2023-03-12', 1000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 08:09:39', '2026-11-12 08:09:39', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(13, 'EMP-00013', 'Jean de Dieu', 'Hagenimana', 'jeanhagena86@gmail.com', '0788438154', 'male', '1986-01-08', '1198680184450036', 26, 'Dental Therapist', 'full-time', NULL, '2026-10-16', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 08:35:16', '2026-11-12 08:35:16', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(14, 'EMP-00014', 'CEDRIC', 'MUHOZA', 'muhoced99@gmail.com', '0788916860', 'male', '1999-09-17', '1199980106719325', 26, 'Dental Surgeon', 'part-time', NULL, '2025-11-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 09:11:17', '2026-11-12 09:11:17', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(15, 'EMP-00015', 'Murekatete', 'Nadine', 'tetenadine10@gmail.com', '0788759981', 'female', '1986-12-12', '1198670129794013', 65, 'Finance', 'full-time', NULL, '2000-01-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 10:47:25', '2026-11-12 10:47:25', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(16, 'EMP-00016', 'KAMPUNDU', 'BELINE', 'beline@gmail.com', '0786621557', 'female', '1990-09-08', '1199070018176116', 65, 'Billing', 'full-time', NULL, '2000-01-01', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 11:12:16', '2026-11-12 11:12:16', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan'),
(17, 'EMP-00017', 'Angelique', 'Ntakirutimana', 'ntakia2020@gmail.com', '0788219036', 'female', '1998-01-01', '', 1, 'assistance accountant', 'full-time', NULL, '2026-11-12', 10000.00, 'active', '', '', '', '', 0.00, 0.00, 0.00, NULL, '', '2026-11-12 12:34:32', '2026-11-12 12:34:32', NULL, NULL, NULL, 0.00, NULL, NULL, 'daily', 'Rwandan')
ON DUPLICATE KEY UPDATE phone=VALUES(phone), gender=VALUES(gender), date_of_birth=VALUES(date_of_birth), national_id=VALUES(national_id), department_id=VALUES(department_id), `position`=VALUES(`position`), employment_type=VALUES(employment_type), date_joined=VALUES(date_joined), gross_salary=VALUES(gross_salary), bank_name=VALUES(bank_name), bank_account_number=VALUES(bank_account_number), bank_account_name=VALUES(bank_account_name), payment_frequency=VALUES(payment_frequency)
SQL);
echo "Full employee records loaded
";

// ---- also create an employees record for every user (so they show in HR > Employees) ----
// Users with no employee_id get the next EMP-xxxxx number (written back to users.employee_id).
$next = 1 + (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(n,5) AS UNSIGNED)),0) FROM (SELECT employee_id n FROM users WHERE employee_id LIKE 'EMP-%' UNION SELECT employee_no FROM employees WHERE employee_no LIKE 'EMP-%') t")->fetchColumn();
$setNo = $pdo->prepare("UPDATE users SET employee_id = ? WHERE id = ?");
$empExists = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE email = ? OR employee_no = ?");
$empUpd = $pdo->prepare("UPDATE employees SET first_name=?, last_name=?, email=?, department_id=?, `position`=? WHERE employee_no = ? OR email = ?");
$deptOk = $pdo->prepare("SELECT COUNT(*) FROM departments WHERE id = ?");
$empIns = $pdo->prepare("INSERT INTO employees (employee_no, first_name, last_name, email, phone, gender, department_id, position, employment_type, employee_category, date_joined, status) VALUES (?,?,?,?,'','other',?,?,'full-time','permanent',?,'active')");

foreach ($rows as $r) {
    $u = $pdo->prepare("SELECT id, employee_id FROM users WHERE username = ?");
    $u->execute([$r[5]]);
    $u = $u->fetch();
    if (!$u) continue;
    $no = $u['employee_id'];
    if (!$no) {
        $no = 'EMP-' . str_pad($next++, 5, '0', STR_PAD_LEFT);
        $setNo->execute([$no, $u['id']]);
        echo "assigned $no to {$r[5]}\n";
    }
    $empExists->execute([$r[4], $no]);
    $deptOk->execute([$r[9]]);
    $dept = ($r[9] && $deptOk->fetchColumn()) ? $r[9] : null;
    if ($empExists->fetchColumn()) {
        $empUpd->execute([$r[2], $r[3], $r[4], $dept, ucwords(str_replace('_', ' ', $r[7])), $no, $r[4]]);
        echo "employee replaced {$r[5]} ($no)\n"; continue;
    }
    $empIns->execute([$no, $r[2], $r[3], $r[4], $dept, ucwords(str_replace('_', ' ', $r[7])), substr($r[11], 0, 10)]);
    echo "employee inserted {$r[5]} ($no)\n";
}
echo "Employees done\n";
