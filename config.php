<?php
// ডাটাবেস কনফিগারেশন (Hostinger hPanel / cPanel / XAMPP-এর জন্য)
//
// ⚠️ হোস্টিংয়ে চালানোর আগে নিচের ৩টি জায়গায় আপনার ডাটাবেসের
//    আসল তথ্য বসান (Hostinger-এ MySQL Database Wizard থেকে যা পাবেন):
//    ১. $dbname   → ডাটাবেসের নাম        (যেমন: u123456789_clinic)
//    ২. $username → ডাটাবেস ইউজারনেম    (যেমন: u123456789_clinic)
//    ৩. $password → ডাটাবেস পাসওয়ার্ড   (Wizard-এ যা দিয়েছিলেন)
//
// Hostinger-এ হোস্ট সবসময় "localhost" থাকে — এটা বদলাবেন না।
$host = "localhost";
$dbname = "YOUR_DATABASE_NAME";        // ← এখানে আপনার ডাটাবেসের নাম লিখুন
$username = "YOUR_DATABASE_USER";      // ← এখানে আপনার ডাটাবেস ইউজারনেম লিখুন
$password = "YOUR_DATABASE_PASSWORD";  // ← এখানে আপনার ডাটাবেস পাসওয়ার্ড লিখুন

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("ডাটাবেস কানেক্ট হতে পারেনি: " . $e->getMessage());
}
?>
