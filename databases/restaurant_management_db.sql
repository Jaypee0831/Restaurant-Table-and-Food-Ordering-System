
-- ==========================================
-- RESTAURANT MANAGEMENT SYSTEM
-- DATABASE CREATION
-- ==========================================

CREATE DATABASE IF NOT EXISTS restaurant_management_db
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE restaurant_management_db;

-- ==========================================
-- 1. USERS TABLE
-- Admin, Staff, and Customer Accounts
-- ==========================================

CREATE TABLE users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    phone VARCHAR(20),
    role ENUM('admin', 'staff', 'customer') NOT NULL DEFAULT 'customer',
    account_status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ==========================================
-- 2. FOOD CATEGORIES TABLE
-- ==========================================

CREATE TABLE food_categories (
    category_id INT AUTO_INCREMENT PRIMARY KEY,
    category_name VARCHAR(100) NOT NULL UNIQUE,
    description TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ==========================================
-- 3. MENU ITEMS TABLE
-- ==========================================

CREATE TABLE menu_items (
    food_id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    food_name VARCHAR(150) NOT NULL,
    description TEXT,
    price DECIMAL(10,2) NOT NULL,
    image VARCHAR(255),
    ingredients TEXT,
    availability BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_menu_category
        FOREIGN KEY (category_id)
        REFERENCES food_categories(category_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    INDEX idx_menu_category (category_id),
    INDEX idx_menu_availability (availability)
) ENGINE=InnoDB;

-- ==========================================
-- 4. RESTAURANT TABLES
-- ==========================================

CREATE TABLE restaurant_tables (
    table_id INT AUTO_INCREMENT PRIMARY KEY,
    table_number VARCHAR(20) NOT NULL UNIQUE,
    capacity INT NOT NULL,
    table_status ENUM(
        'available',
        'reserved',
        'occupied',
        'clean_up',
        'unavailable'
    ) NOT NULL DEFAULT 'available',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ==========================================
-- 5. RESERVATIONS TABLE
-- ==========================================

CREATE TABLE reservations (
    reservation_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    table_id INT NULL,
    reservation_datetime DATETIME NOT NULL,
    duration_minutes INT NOT NULL DEFAULT 120,
    number_of_guests INT NOT NULL,
    reservation_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,

    occasion ENUM(
        'none',
        'birthday',
        'anniversary',
        'date_night',
        'other'
    ) NOT NULL DEFAULT 'none',

    occasion_message TEXT,
    reservation_status ENUM(
        'pending',
        'confirmed',
        'rejected',
        'cancelled',
        'completed'
    ) NOT NULL DEFAULT 'pending',

    staff_preparation_notes TEXT,
    preparation_completed BOOLEAN NOT NULL DEFAULT FALSE,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_reservation_customer
        FOREIGN KEY (customer_id)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    CONSTRAINT fk_reservation_table
        FOREIGN KEY (table_id)
        REFERENCES restaurant_tables(table_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    INDEX idx_reservation_customer (customer_id),
    INDEX idx_reservation_table (table_id),
    INDEX idx_reservation_datetime (reservation_datetime),
    INDEX idx_reservation_status (reservation_status)
) ENGINE=InnoDB;

-- ==========================================
-- 6. ORDERS TABLE
-- ==========================================

CREATE TABLE orders (
    order_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    reservation_id INT NULL,
    created_by INT NULL,

    order_type ENUM(
        'dine_in',
        'takeaway',
        'advance'
    ) NOT NULL DEFAULT 'dine_in',

    total_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    reservation_credit DECIMAL(10,2) NOT NULL DEFAULT 0.00,

    order_status ENUM(
        'pending',
        'confirmed',
        'preparing',
        'ready',
        'served',
        'completed',
        'cancelled'
    ) NOT NULL DEFAULT 'pending',

    order_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_order_customer
        FOREIGN KEY (customer_id)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    CONSTRAINT fk_order_reservation
        FOREIGN KEY (reservation_id)
        REFERENCES reservations(reservation_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    CONSTRAINT fk_order_staff
        FOREIGN KEY (created_by)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,

    INDEX idx_order_customer (customer_id),
    INDEX idx_order_reservation (reservation_id),
    INDEX idx_order_status (order_status),
    INDEX idx_order_date (order_date)
) ENGINE=InnoDB;

-- ==========================================
-- 7. ORDER ITEMS TABLE
-- ==========================================

CREATE TABLE order_items (
    order_item_id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NOT NULL,
    food_id INT NOT NULL,

    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,

    special_instructions TEXT,

    CONSTRAINT fk_order_item_order
        FOREIGN KEY (order_id)
        REFERENCES orders(order_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT fk_order_item_food
        FOREIGN KEY (food_id)
        REFERENCES menu_items(food_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    INDEX idx_order_item_order (order_id),
    INDEX idx_order_item_food (food_id)
) ENGINE=InnoDB;

-- ==========================================
-- 8. FOOD CUSTOMIZATIONS TABLE
-- ==========================================

CREATE TABLE food_customizations (
    customization_id INT AUTO_INCREMENT PRIMARY KEY,
    order_item_id INT NOT NULL,

    customization_name VARCHAR(100) NOT NULL,
    customization_value VARCHAR(150) NOT NULL,
    additional_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,

    CONSTRAINT fk_customization_order_item
        FOREIGN KEY (order_item_id)
        REFERENCES order_items(order_item_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    INDEX idx_customization_order_item (order_item_id)
) ENGINE=InnoDB;


-- ==========================================
-- 9. PAYMENTS TABLE
-- Supports order payments and reservation payments
-- ==========================================

CREATE TABLE payments (
    payment_id INT AUTO_INCREMENT PRIMARY KEY,
    order_id INT NULL,
    reservation_id INT NULL,

    amount DECIMAL(10,2) NOT NULL,

    payment_method ENUM(
        'cash',
        'gcash',
        'card',
        'bank_transfer',
        'other'
    ) NOT NULL,

    payment_status ENUM(
        'pending',
        'paid',
        'failed',
        'refunded'
    ) NOT NULL DEFAULT 'pending',

    reference_number VARCHAR(150),
    payment_date DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_payment_order
        FOREIGN KEY (order_id)
        REFERENCES orders(order_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    CONSTRAINT fk_payment_reservation
        FOREIGN KEY (reservation_id)
        REFERENCES reservations(reservation_id)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    INDEX idx_payment_order (order_id),
    INDEX idx_payment_reservation (reservation_id),
    INDEX idx_payment_status (payment_status)
) ENGINE=InnoDB;

-- ==========================================
-- 10. NOTIFICATIONS TABLE
-- ==========================================

CREATE TABLE notifications (
    notification_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,

    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,

    notification_type VARCHAR(50) NOT NULL,

    is_read BOOLEAN NOT NULL DEFAULT FALSE,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_notification_user
        FOREIGN KEY (user_id)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    INDEX idx_notification_user (user_id),
    INDEX idx_notification_read (is_read)
) ENGINE=InnoDB;

-- ==========================================
-- 11. AI CONVERSATIONS TABLE
-- ==========================================

CREATE TABLE ai_conversations (
    conversation_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_conversation_customer
        FOREIGN KEY (customer_id)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    INDEX idx_conversation_customer (customer_id)
) ENGINE=InnoDB;

-- ==========================================
-- 12. AI MESSAGES TABLE
-- ==========================================

CREATE TABLE ai_messages (
    message_id INT AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT NOT NULL,

    sender_type ENUM(
        'customer',
        'assistant'
    ) NOT NULL,

    message_content TEXT NOT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_message_conversation
        FOREIGN KEY (conversation_id)
        REFERENCES ai_conversations(conversation_id)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    INDEX idx_message_conversation (conversation_id)
) ENGINE=InnoDB;

-- ==========================================
-- 13. ACTIVITY LOGS TABLE
-- ==========================================

CREATE TABLE activity_logs (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,

    action VARCHAR(150) NOT NULL,
    description TEXT,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_activity_user
        FOREIGN KEY (user_id)
        REFERENCES users(user_id)
        ON UPDATE CASCADE
        ON DELETE SET NULL,

    INDEX idx_activity_user (user_id),
    INDEX idx_activity_date (created_at)
) ENGINE=InnoDB;

-- ==========================================
-- DATABASE CREATION COMPLETE
-- ==========================================
