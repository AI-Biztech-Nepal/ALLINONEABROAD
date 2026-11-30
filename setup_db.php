<?php
require_once __DIR__ . '/config.php';

try {
    $conn = new mysqli($dbHost, $dbUser, $dbPass);
    if ($conn->connect_error) {
        throw new RuntimeException('Could not connect to MySQL: ' . $conn->connect_error);
    }

    if (!$conn->select_db($dbName)) {
        if (!$conn->query("CREATE DATABASE IF NOT EXISTS `$dbName`")) {
            throw new RuntimeException('Could not create database: ' . $conn->error);
        }
        $conn->select_db($dbName);
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            category VARCHAR(20) NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            original_price DECIMAL(10,2) NULL,
            stock INT NOT NULL DEFAULT 0,
            image VARCHAR(500) NOT NULL,
            description VARCHAR(255) NULL,
            badge VARCHAR(50) NULL,
            rating TINYINT NOT NULL DEFAULT 5,
            reviews INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $columnExists = function (mysqli $conn, string $table, string $column): bool {
        $stmt = $conn->prepare('SELECT COUNT(*) c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $stmt->bind_param('ss', $table, $column);
        $stmt->execute();
        $count = (int)$stmt->get_result()->fetch_assoc()['c'];
        $stmt->close();
        return $count > 0;
    };

    if (!$columnExists($conn, 'products', 'images')) {
        $conn->query('ALTER TABLE products ADD COLUMN images VARCHAR(1000) NULL AFTER image');
    }
    if (!$columnExists($conn, 'products', 'colors')) {
        $conn->query('ALTER TABLE products ADD COLUMN colors VARCHAR(255) NULL AFTER images');
    }
    if (!$columnExists($conn, 'products', 'country_of_origin')) {
        $conn->query('ALTER TABLE products ADD COLUMN country_of_origin VARCHAR(100) NULL AFTER colors');
    }
    if (!$columnExists($conn, 'products', 'piece_type')) {
        $conn->query("ALTER TABLE products ADD COLUMN piece_type VARCHAR(10) NULL AFTER country_of_origin");
    }
    if (!$columnExists($conn, 'products', 'app_id')) {  // the Auto Stock Manager's id for a product (sync_product.php)
        $conn->query('ALTER TABLE products ADD COLUMN app_id CHAR(36) NULL, ADD UNIQUE KEY uniq_app_id (app_id)');
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS banner_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message VARCHAR(200) NOT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $bannerCount = $conn->query('SELECT COUNT(*) AS c FROM banner_messages')->fetch_assoc();
    if ((int)$bannerCount['c'] === 0) {
        $conn->query("
            INSERT INTO banner_messages (message, sort_order) VALUES
            ('🎉 Grand Opening: Up to 50% Off', 1),
            ('🚚 Delivery at Rs. 100 within Kathmandu', 2),
            ('💳 eSewa • Khalti • FonePay • COD', 3)
        ");
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS popup_banner (
            id INT PRIMARY KEY DEFAULT 1,
            image VARCHAR(500) NULL,
            link_url VARCHAR(500) NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $conn->query('INSERT IGNORE INTO popup_banner (id, enabled) VALUES (1, 0)');

    $conn->query("
        CREATE TABLE IF NOT EXISTS orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_name VARCHAR(100) NOT NULL,
            email VARCHAR(255) NOT NULL,
            phone VARCHAR(30) NOT NULL,
            shipping_address TEXT NOT NULL,
            city VARCHAR(100) NOT NULL,
            state VARCHAR(100) NOT NULL,
            pincode VARCHAR(20) NOT NULL,
            payment_method VARCHAR(50) NOT NULL,
            items JSON NOT NULL,
            total_amount DECIMAL(10,2) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS finance_customers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            phone VARCHAR(20) NULL,
            address VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS finance_bank_accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS finance_expense_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS finance_ledger_entries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            entry_type ENUM('debit','credit') NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            note VARCHAR(255) NULL,
            bank_account_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            KEY idx_customer (customer_id),
            CONSTRAINT fk_ledger_customer FOREIGN KEY (customer_id) REFERENCES finance_customers(id) ON DELETE CASCADE,
            CONSTRAINT fk_ledger_bank FOREIGN KEY (bank_account_id) REFERENCES finance_bank_accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS finance_transactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            type ENUM('sale','purchase','expense') NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            note VARCHAR(255) NULL,
            party_name VARCHAR(150) NULL,
            bill_no VARCHAR(50) NULL,
            bill_date DATE NULL,
            party_address VARCHAR(255) NULL,
            vat_pan_no VARCHAR(50) NULL,
            items JSON NULL,
            discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            vat_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            expense_category_id INT NULL,
            payment_mode ENUM('cash','bank') NOT NULL DEFAULT 'cash',
            bank_account_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_type (type),
            CONSTRAINT fk_tx_category FOREIGN KEY (expense_category_id) REFERENCES finance_expense_categories(id) ON DELETE SET NULL,
            CONSTRAINT fk_tx_bank FOREIGN KEY (bank_account_id) REFERENCES finance_bank_accounts(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    echo 'Database setup completed successfully.';
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Setup failed: ' . $e->getMessage();
}
