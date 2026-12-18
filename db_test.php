<?php
mysqli_report(MYSQLI_REPORT_OFF);

$conn = new mysqli(
    'localhost',
    'root',
    '',
    'hospital_db'
);

if ($conn->connect_error) {
    die("Database Error: " . $conn->connect_error);
}

echo "SUCCESS: Database connected!";
?>