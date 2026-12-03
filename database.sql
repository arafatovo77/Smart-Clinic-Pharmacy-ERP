-- স্মার্ট ক্লিনিক ও ফার্মেসি ম্যানেজমেন্ট ডাটাবেস (MySQL / phpMyAdmin)
CREATE DATABASE IF NOT EXISTS clinic_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE clinic_db;

-- ১. লগইন ইউজার টেবিল (ইউজারনেম + পাসওয়ার্ড — স্কিল ম্যাট্রিক্সের মতো)
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    role ENUM('admin', 'doctor', 'reception', 'pharmacy', 'lab') NOT NULL DEFAULT 'reception',
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- প্রাথমিক ৫টি লগইন অ্যাকাউন্ট — সবার পাসওয়ার্ড: Clinic@2026#
-- ⚠️ প্রথম লগইনের পর প্রত্যেকে নিজের পাসওয়ার্ড বদলে নেবেন (উপরের 🔑 বাটন দিয়ে)।
INSERT IGNORE INTO users (username, full_name, role, password_hash) VALUES
('admin', 'অ্যাডমিন', 'admin', '$2y$10$MIRBVQv3IsE1Vl9wM9Hkp.vKw3I9pqvyYEyk2oP5JspWDsFt6sFT.'),
('doctor', 'ডাক্তার', 'doctor', '$2y$10$M6Iig8mPy1O2Cw92Cvgck.OckVL/8GB6j2ijl7K8JrykWQ7q2GsI6'),
('reception', 'রিসেপশনিস্ট', 'reception', '$2y$10$IYFVE6drbtBjzah6t5czmePhRfSot5tfnrjR.nKcd.Dd/JKeUF8bO'),
('pharmacy', 'ফার্মেসি', 'pharmacy', '$2y$10$cVYdTcVB/0ID6mvyvfgQk.o.MyyH7Ib7Arx05V7Z4aiEi.nSnRsnm'),
('lab', 'ল্যাব', 'lab', '$2y$10$N7MKWJZy14IBqZr/zxXLdObdyLhpDUyyHUbKsAgOrhnnEgLrAmX7.');

-- ২. ডাক্তারদের তালিকা
CREATE TABLE IF NOT EXISTS doctors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    specialization VARCHAR(150),
    consultation_fee DECIMAL(10,2) DEFAULT 500.00,
    room_no VARCHAR(50),
    available_days VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ৩. রোগী বা পেশেন্ট টেবিল
CREATE TABLE IF NOT EXISTS patients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_uid VARCHAR(20) UNIQUE NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    phone VARCHAR(20) NOT NULL,
    gender ENUM('Male', 'Female', 'Other') DEFAULT 'Male',
    age INT,
    blood_group VARCHAR(10),
    address TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ৪. অ্যাপয়েন্টমেন্ট ও সিরিয়াল
CREATE TABLE IF NOT EXISTS appointments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT,
    doctor_name VARCHAR(150),
    serial_no INT NOT NULL,
    appointment_date DATE NOT NULL,
    status ENUM('Pending', 'Visited', 'Cancelled') DEFAULT 'Pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

-- ৫. ক্লিনিক বিলিং ও ইনভয়েস
CREATE TABLE IF NOT EXISTS billings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_no VARCHAR(50) UNIQUE NOT NULL,
    patient_id INT,
    doctor_fee DECIMAL(10,2) DEFAULT 0.00,
    test_fee DECIMAL(10,2) DEFAULT 0.00,
    discount DECIMAL(10,2) DEFAULT 0.00,
    total_amount DECIMAL(10,2) NOT NULL,
    paid_amount DECIMAL(10,2) NOT NULL,
    due_amount DECIMAL(10,2) DEFAULT 0.00,
    payment_method ENUM('Cash', 'bKash', 'Nagad', 'Card') DEFAULT 'Cash',
    payment_status ENUM('Paid', 'Partial', 'Due') DEFAULT 'Paid',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
);

-- ৬. ফার্মেসি ওষুধের তালিকা ও স্টক
CREATE TABLE IF NOT EXISTS medicines (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL,
    generic_name VARCHAR(150),
    category VARCHAR(50) DEFAULT 'Tablet',
    company VARCHAR(100),
    buy_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sale_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    stock_quantity INT DEFAULT 0,
    expiry_date DATE,
    rack_no VARCHAR(20),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ৭. ফার্মেসি ওষুধ বিক্রয় ও বিলিং হিস্ট্রি
CREATE TABLE IF NOT EXISTS pharmacy_sales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    bill_no VARCHAR(50) UNIQUE NOT NULL,
    patient_id INT NULL,
    customer_name VARCHAR(100),
    payment_method ENUM('Cash', 'bKash', 'Nagad', 'Card') DEFAULT 'Cash',
    total_amount DECIMAL(10,2) NOT NULL,
    paid_amount DECIMAL(10,2) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- ৮. বিক্রিত প্রতিটি ওষুধের বিবরণী
CREATE TABLE IF NOT EXISTS pharmacy_sale_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_id INT,
    medicine_id INT,
    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (sale_id) REFERENCES pharmacy_sales(id) ON DELETE CASCADE,
    FOREIGN KEY (medicine_id) REFERENCES medicines(id) ON DELETE SET NULL
);

-- প্রাথমিক কিছু বাংলাদেশি ওষুধের ডেমো ডেটা
INSERT INTO medicines (name, generic_name, category, company, buy_price, sale_price, stock_quantity, expiry_date, rack_no) VALUES
('Napa Extra 500mg', 'Paracetamol + Caffeine', 'Tablet', 'Beximco Pharma', 2.00, 2.50, 500, '2028-12-31', 'A-1'),
('Seclo 20mg', 'Omeprazole', 'Capsule', 'Square Pharma', 5.00, 6.00, 300, '2028-06-30', 'A-2'),
('Sergel 20mg', 'Esomeprazole', 'Capsule', 'Healthcare Pharma', 6.00, 7.00, 250, '2028-09-15', 'A-3'),
('Monas 10mg', 'Montelukast', 'Tablet', 'ACME Lab', 14.00, 16.00, 120, '2027-11-20', 'B-1'),
('Azithrocin 500mg', 'Azithromycin', 'Tablet', 'Square Pharma', 30.00, 35.00, 8, '2027-08-10', 'C-1');

-- =============================================
-- v4 (০৩-১২-২০২৬) — সাইডবারের নতুন সেকশনগুলোর জন্য নতুন টেবিল
-- শুধু নতুন CREATE TABLE IF NOT EXISTS যোগ করা হয়েছে —
-- আগের কোনো টেবিল বা ডাটা পরিবর্তন করা হয়নি।
-- =============================================

-- কেবিনের তালিকা (Non-AC/AC/VIP/ICU — ডেমোর রেট)
CREATE TABLE IF NOT EXISTS cabins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    cabin_no VARCHAR(10) NOT NULL UNIQUE,
    type VARCHAR(20) NOT NULL DEFAULT 'Non-AC',
    floor INT DEFAULT 1,
    rent_per_day DECIMAL(10,2) NOT NULL DEFAULT 1500,
    status VARCHAR(20) NOT NULL DEFAULT 'খালি'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO cabins (cabin_no, type, floor, rent_per_day, status) VALUES
('101','Non-AC',1,1500,'খালি'),
('102','Non-AC',1,1500,'খালি'),
('103','Non-AC',1,1500,'খালি'),
('104','Non-AC',1,1500,'খালি'),
('105','AC',1,2500,'খালি'),
('106','AC',1,2500,'খালি'),
('201','Non-AC',2,1500,'খালি'),
('202','Non-AC',2,1500,'খালি'),
('203','AC',2,2500,'খালি'),
('204','AC',2,2500,'খালি'),
('301','Non-AC',3,1500,'খালি'),
('302','Non-AC',3,1500,'খালি'),
('303','AC',3,2500,'খালি'),
('304','AC',3,2500,'খালি'),
('401','Non-AC',4,1500,'খালি'),
('402','AC',4,2500,'খালি'),
('403','ICU',4,5000,'খালি'),
('404','ICU',4,5000,'খালি'),
('501','VIP AC',5,4500,'খালি'),
('502','VIP AC',5,4500,'খালি');

-- কেবিন ভর্তি (কেবিন / ওটি)
CREATE TABLE IF NOT EXISTS admissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patient_id INT NOT NULL,
    cabin_id INT NOT NULL,
    doctor_name VARCHAR(100) DEFAULT '',
    admit_type VARCHAR(10) NOT NULL DEFAULT 'cabin',
    admission_date DATE NOT NULL,
    rent_per_day DECIMAL(10,2) NOT NULL DEFAULT 1500,
    ot_date DATE NULL,
    operation_name VARCHAR(200) DEFAULT '',
    ot_room VARCHAR(20) DEFAULT '',
    ot_charge DECIMAL(10,2) NOT NULL DEFAULT 0,
    advance_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'ভর্তি',
    discharged_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id),
    FOREIGN KEY (cabin_id) REFERENCES cabins(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ডিসচার্জ ও ফাইনাল বিল
CREATE TABLE IF NOT EXISTS discharges (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admission_id INT NOT NULL,
    patient_id INT NOT NULL,
    days INT NOT NULL DEFAULT 1,
    cabin_rent_total DECIMAL(10,2) NOT NULL DEFAULT 0,
    ot_charge DECIMAL(10,2) NOT NULL DEFAULT 0,
    medicine_due DECIMAL(10,2) NOT NULL DEFAULT 0,
    lab_due DECIMAL(10,2) NOT NULL DEFAULT 0,
    discount DECIMAL(10,2) NOT NULL DEFAULT 0,
    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    paid_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    due_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    payment_method VARCHAR(20) DEFAULT 'Cash',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (admission_id) REFERENCES admissions(id),
    FOREIGN KEY (patient_id) REFERENCES patients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ই-প্রেসক্রিপশন
CREATE TABLE IF NOT EXISTS prescriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    memo_no VARCHAR(20) NOT NULL,
    patient_id INT NOT NULL,
    doctor_name VARCHAR(100) DEFAULT '',
    advice TEXT,
    tests TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS prescription_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    prescription_id INT NOT NULL,
    medicine_name VARCHAR(150) NOT NULL,
    dosage VARCHAR(50) DEFAULT '',
    days VARCHAR(50) DEFAULT '',
    FOREIGN KEY (prescription_id) REFERENCES prescriptions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ল্যাব রিপোর্ট (এক মেমোতে একটি টেস্ট)
CREATE TABLE IF NOT EXISTS lab_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    memo_no VARCHAR(20) NOT NULL,
    patient_id INT NOT NULL,
    test_name VARCHAR(150) NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    status VARCHAR(20) NOT NULL DEFAULT 'Pending',
    result TEXT,
    test_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (patient_id) REFERENCES patients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ব্যয়
CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category VARCHAR(100) NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    description TEXT,
    expense_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- স্টাফ বেতন
CREATE TABLE IF NOT EXISTS salaries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    staff_name VARCHAR(100) NOT NULL,
    role VARCHAR(100) DEFAULT '',
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    month VARCHAR(7) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'Paid',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ডাক্তার পেমেন্ট
CREATE TABLE IF NOT EXISTS doctor_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    doctor_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0,
    payment_date DATE NOT NULL,
    note TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (doctor_id) REFERENCES doctors(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
