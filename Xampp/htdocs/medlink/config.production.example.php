<?php
/**
 * config.production.php — Server-specific settings for medlink.rw
 *
 * HOW TO USE:
 * 1. Upload THIS file to your production server root (same folder as index.php)
 * 2. Fill in your actual database credentials from your hosting panel (cPanel/DirectAdmin/etc.)
 * 3. The file is already in .gitignore — never commit real credentials to Git
 *
 * Where to find your credentials:
 *  - cPanel → MySQL Databases → your database name, username, and password
 *  - DirectAdmin → MySQL Management
 *  - Namecheap/Hostinger/etc → Hosting → Database → Manage Databases
 *
 * ⚠️  On shared hosting, the DB name and username are usually prefixed with your cPanel username
 *     e.g.  username: "medlink_admin"  dbname: "medlink_medlinkfinal"
 */

// Database connection
define('DB_HOST',     'localhost');           // Almost always 'localhost' on shared hosting
define('DB_NAME',     'medlink_final');       // ← CHANGE: your actual database name
define('DB_USER',     'root');               // ← CHANGE: your actual database username  
define('DB_PASSWORD', 'Direca123123');       // ← CHANGE: your actual database password

// EmailJS (for email notifications)
// Get these from https://dashboard.emailjs.com → Account → API Keys
if (!defined('EMAILJS_SERVICE_ID'))  define('EMAILJS_SERVICE_ID',  'service_gfc5art');
if (!defined('EMAILJS_TEMPLATE_ID')) define('EMAILJS_TEMPLATE_ID', 'template_iv856pw');
if (!defined('EMAILJS_PUBLIC_KEY'))  define('EMAILJS_PUBLIC_KEY',  '42JXF_kpFc6VK2WzB');
if (!defined('EMAILJS_PRIVATE_KEY')) define('EMAILJS_PRIVATE_KEY', 'fOxk2G-CcFgJbGEse2nQ3');
