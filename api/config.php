<?php
// ------------------------------------------------------------
// Database settings. Change these 4 values if your MySQL is different.
// XAMPP / WampServer default: user = root, password = empty.
// ------------------------------------------------------------
$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'hospital_db';

// ------------------------------------------------------------
// Where uploaded patient files and photos are stored.
// Default: the "storage" folder of the project (protected by storage/.htaccess).
// SAFER: use a folder OUTSIDE htdocs, for example 'C:/hospital-storage' (create it first).
// ------------------------------------------------------------
$storage_path = __DIR__ . '/../storage';
