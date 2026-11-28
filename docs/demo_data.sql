-- =====================================================================
--  HIRAD Printing And Technology — OPTIONAL demo data (for testing / training only)
--  Loaded by install.php when "Load demo data" is ticked.
--  Demo logins:  staff / staff123  and  sales / sales123  (Sales Staff)
-- =====================================================================

INSERT INTO users (id, name, username, password_hash, role, phone) VALUES
(2, 'Hodan Sales', 'staff', '$2y$10$pxIjyjnn6EdPv851Vcq3Megvx8cAqgIlbgjhSFcYgzylmGDprvwYW', 'staff', '0634000001'),
(3, 'Abdirahman Yusuf', 'sales', '$2y$10$88380L0YNE3xA7IfPVlowuM4yxuaV4C1BKjTBhcoOd7wwxbrRXQb6', 'staff', '0634000002');

INSERT INTO suppliers (id, name, phone, email, address, notes) VALUES
(1, 'Hargeisa Mobile Wholesale', '0634112233', 'sales@hmw.example', 'Hargeisa, Somaliland', 'Phones & accessories, 30 days credit'),
(2, 'Dubai Electronics Trading', '+971 50 000 0000', NULL, 'Deira, Dubai', 'Laptops, printers, toner — bulk orders'),
(3, 'Burao Books & Stationery Wholesale', '0657788990', NULL, 'Burao market', 'Textbooks, exercise books, pens, paper');

INSERT INTO customers (id, name, phone, address, id_number, notes) VALUES
(2, 'Ahmed Ali', '0634411223', 'Burao', NULL, NULL),
(3, 'Hodan Farah', '0634567788', 'Burao', NULL, NULL),
(4, 'Sheikh Bashir Primary School', '0659988776', 'Burao', NULL, 'Buys exercise books and pens every term'),
(5, 'Sahra Abdi', '0633322114', 'Burao', NULL, NULL),
(6, 'Guled Hassan', '0637766554', 'Burao', NULL, NULL),
(7, 'Mahad Yusuf', '0655544332', 'Burao', 'SL-4455871', 'Sold us a used iPhone'),
(8, 'Nasra Print & Copy Centre', '0634009988', 'Burao, Kood Buur', NULL, 'Buys paper and toner on credit');

INSERT INTO products (id, sku, name, category_id, brand, model, item_condition, unit, cost_price, sell_price, quantity, reorder_level, supplier_id, description) VALUES
(1, 'OT-00001', 'Samsung Galaxy A15 128GB', (SELECT id FROM categories WHERE name = 'Smartphones'), 'Samsung', 'Galaxy A15', 'new', 'pcs', 135.00, 165.00, 5, 2, 1, '6GB RAM, dual SIM'),
(2, 'OT-00002', 'Tecno Spark 20 128GB', (SELECT id FROM categories WHERE name = 'Smartphones'), 'Tecno', 'Spark 20', 'new', 'pcs', 95.00, 120.00, 6, 3, 1, NULL),
(3, 'OT-00003', 'iPhone 11 64GB (used)', (SELECT id FROM categories WHERE name = 'Smartphones'), 'Apple', 'iPhone 11', 'used', 'pcs', 170.00, 220.00, 1, 0, NULL, 'Battery health 86%'),
(4, 'OT-00004', 'Nokia 105 (2023)', (SELECT id FROM categories WHERE name = 'Feature Phones'), 'Nokia', '105', 'new', 'pcs', 12.00, 18.00, 9, 5, 1, NULL),
(5, 'OT-00005', 'HP EliteBook 840 G5 i5 8GB/256GB', (SELECT id FROM categories WHERE name = 'Laptops & Computers'), 'HP', 'EliteBook 840 G5', 'refurbished', 'pcs', 210.00, 280.00, 1, 1, 2, 'Refurbished, 3 months warranty'),
(6, 'OT-00006', 'Samsung Galaxy Tab A9 64GB', (SELECT id FROM categories WHERE name = 'Tablets'), 'Samsung', 'Tab A9', 'new', 'pcs', 120.00, 155.00, 2, 1, 2, NULL),
(7, 'OT-00007', 'HP LaserJet M111w printer', (SELECT id FROM categories WHERE name = 'Printers & Photocopiers'), 'HP', 'M111w', 'new', 'pcs', 95.00, 135.00, 2, 1, 2, 'Wi-Fi, black & white'),
(8, 'OT-00008', 'Fast charger 25W USB-C', (SELECT id FROM categories WHERE name = 'Chargers & Cables'), 'Samsung', NULL, 'new', 'pcs', 4.00, 9.00, 20, 5, 1, NULL),
(9, 'OT-00009', 'USB-C cable 1m', (SELECT id FROM categories WHERE name = 'Chargers & Cables'), NULL, NULL, 'new', 'pcs', 0.80, 3.00, 34, 10, 1, NULL),
(10, 'OT-00010', 'Wired earphones 3.5mm', (SELECT id FROM categories WHERE name = 'Phone Accessories'), NULL, NULL, 'new', 'pcs', 1.50, 4.00, 30, 10, 1, NULL),
(11, 'OT-00011', 'Tempered glass (universal)', (SELECT id FROM categories WHERE name = 'Phone Accessories'), NULL, NULL, 'new', 'pcs', 0.40, 2.00, 4, 20, 1, NULL),
(12, 'OT-00012', 'Power bank 10000mAh', (SELECT id FROM categories WHERE name = 'Phone Accessories'), 'Oraimo', NULL, 'new', 'pcs', 7.00, 14.00, 8, 3, 1, NULL),
(13, 'OT-00013', 'Flash disk 32GB', (SELECT id FROM categories WHERE name = 'Computer Accessories'), 'SanDisk', 'Cruzer Blade', 'new', 'pcs', 3.50, 7.00, 15, 5, 2, NULL),
(14, 'OT-00014', 'Wireless mouse', (SELECT id FROM categories WHERE name = 'Computer Accessories'), 'Logitech', 'M170', 'new', 'pcs', 5.00, 10.00, 6, 3, 2, NULL),
(15, 'OT-00015', 'Mathematics Grade 8 (Somaliland curriculum)', (SELECT id FROM categories WHERE name = 'Textbooks'), 'Ministry of Education', 'Grade 8', 'new', 'copy', 3.00, 5.00, 22, 10, 3, NULL),
(16, 'OT-00016', 'English for Secondary Book 2', (SELECT id FROM categories WHERE name = 'Textbooks'), 'Oxford', 'Book 2', 'new', 'copy', 6.00, 9.00, 10, 5, 3, NULL),
(17, 'OT-00017', 'Holy Quran (medium, Arabic)', (SELECT id FROM categories WHERE name = 'Story & Religious Books'), NULL, 'Medium', 'new', 'copy', 4.00, 7.00, 12, 4, 3, NULL),
(18, 'OT-00018', 'Exercise book 96 pages', (SELECT id FROM categories WHERE name = 'Exercise Books & Notebooks'), 'Kasuku', '96 pages', 'new', 'pcs', 0.35, 0.75, 180, 50, 3, NULL),
(19, 'OT-00019', 'Exercise book 96 pages (dozen)', (SELECT id FROM categories WHERE name = 'Exercise Books & Notebooks'), 'Kasuku', '96 pages', 'new', 'dozen', 4.00, 8.00, 14, 5, 3, '12 books per dozen'),
(20, 'OT-00020', 'Bic pen blue', (SELECT id FROM categories WHERE name = 'Pens & Pencils'), 'Bic', 'Cristal', 'new', 'pcs', 0.12, 0.30, 260, 60, 3, NULL),
(21, 'OT-00021', 'Bic pen blue (box of 50)', (SELECT id FROM categories WHERE name = 'Pens & Pencils'), 'Bic', 'Cristal', 'new', 'box', 5.00, 11.00, 8, 3, 3, NULL),
(22, 'OT-00022', 'HB pencil (dozen)', (SELECT id FROM categories WHERE name = 'Pens & Pencils'), 'Staedtler', 'HB', 'new', 'dozen', 1.20, 2.50, 18, 6, 3, NULL),
(23, 'OT-00023', 'Box file / arch file', (SELECT id FROM categories WHERE name = 'Office & School Supplies'), NULL, NULL, 'new', 'pcs', 1.50, 3.00, 25, 8, 3, NULL),
(24, 'OT-00024', 'Scientific calculator fx-82MS', (SELECT id FROM categories WHERE name = 'Office & School Supplies'), 'Casio', 'fx-82MS', 'new', 'pcs', 8.00, 13.00, 3, 4, 3, NULL),
(25, 'OT-00025', 'A4 paper 80g (ream)', (SELECT id FROM categories WHERE name = 'Paper (A4 / A3)'), 'Double A', '80g', 'new', 'ream', 3.60, 5.50, 40, 15, 3, '500 sheets'),
(26, 'OT-00026', 'HP 107A toner', (SELECT id FROM categories WHERE name = 'Printer Ink & Toner'), 'HP', '107A', 'new', 'pcs', 28.00, 42.00, 3, 2, 2, 'For HP Laser 107 / M135 / M111'),
(27, 'OT-00027', 'Epson 664 ink bottle (black)', (SELECT id FROM categories WHERE name = 'Printer Ink & Toner'), 'Epson', '664', 'new', 'bottle', 4.00, 7.00, 0, 4, 2, NULL);

-- ---------------- Purchases ----------------
INSERT INTO purchases (id, ref_no, source, supplier_id, customer_id, total, paid, payment_method, purchased_at, notes, user_id) VALUES
(1, 'PUR-000001', 'supplier', 1, NULL, 860.00, 600.00, 'Zaad', CURDATE() - INTERVAL 20 DAY, 'Balance due end of month', 1),
(2, 'PUR-000002', 'customer', NULL, 7, 170.00, 170.00, 'Cash', CURDATE() - INTERVAL 12 DAY, 'Seller showed original box and ID', 2),
(3, 'PUR-000003', 'supplier', 3, NULL, 416.00, 416.00, 'Cash', CURDATE() - INTERVAL 15 DAY, 'School term stock', 1),
(4, 'PUR-000004', 'supplier', 2, NULL, 397.00, 300.00, 'Bank', CURDATE() - INTERVAL 6 DAY, 'Printers and toner', 1);
INSERT INTO purchase_items (purchase_id, product_id, qty, unit_cost, imei) VALUES
(1, 2, 8, 95.00, NULL),
(1, 8, 25, 4.00, NULL),
(2, 3, 1, 170.00, '356789104455667'),
(3, 18, 200, 0.35, NULL),
(3, 20, 300, 0.12, NULL),
(3, 25, 50, 3.60, NULL),
(3, 15, 30, 3.00, NULL),
(3, 19, 10, 4.00, NULL),
(4, 7, 3, 95.00, 'VNC3K12345'),
(4, 26, 4, 28.00, NULL);
INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES
('purchase', 1, 600.00, 'Zaad', 'Paid at purchase', NOW() - INTERVAL 20 DAY, 1),
('purchase', 2, 170.00, 'Cash', 'Paid at purchase', NOW() - INTERVAL 12 DAY, 2),
('purchase', 3, 416.00, 'Cash', 'Paid at purchase', NOW() - INTERVAL 15 DAY, 1),
('purchase', 4, 300.00, 'Bank', 'Paid at purchase', NOW() - INTERVAL 6 DAY, 1);

-- ---------------- Sales (POS) ----------------
INSERT INTO sales (id, invoice_no, customer_id, subtotal, discount, total, paid, payment_method, due_date, sold_at, notes, user_id) VALUES
(1, 'INV-000001', 2, 167.00, 0.00, 167.00, 167.00, 'Zaad', NULL, TIMESTAMP(CURDATE() - INTERVAL 28 DAY, '10:15:00'), NULL, 2),
(2, 'INV-000002', 1, 13.00, 0.00, 13.00, 13.00, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 25 DAY, '11:15:00'), NULL, 2),
(3, 'INV-000003', 4, 73.00, 2.00, 71.00, 71.00, 'Zaad', NULL, TIMESTAMP(CURDATE() - INTERVAL 21 DAY, '09:15:00'), NULL, 1),
(4, 'INV-000004', 3, 280.00, 0.00, 280.00, 200.00, 'eDahab', CURDATE() - INTERVAL 4 DAY, TIMESTAMP(CURDATE() - INTERVAL 18 DAY, '15:15:00'), 'Customer will pay the rest', 1),
(5, 'INV-000005', 8, 75.00, 0.00, 75.00, 30.00, 'Cash', CURDATE() + INTERVAL 6 DAY, TIMESTAMP(CURDATE() - INTERVAL 14 DAY, '12:15:00'), 'Customer will pay the rest', 2),
(6, 'INV-000006', 1, 31.00, 0.00, 31.00, 31.00, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 12 DAY, '16:15:00'), NULL, 3),
(7, 'INV-000007', 6, 128.00, 3.00, 125.00, 125.00, 'Zaad', NULL, TIMESTAMP(CURDATE() - INTERVAL 10 DAY, '13:15:00'), NULL, 2),
(8, 'INV-000008', 5, 30.00, 0.00, 30.00, 30.00, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 8 DAY, '10:15:00'), NULL, 3),
(9, 'INV-000009', 1, 42.00, 0.00, 42.00, 42.00, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 7 DAY, '14:15:00'), NULL, 2),
(10, 'INV-000010', 4, 67.00, 0.00, 67.00, 40.00, 'Zaad', CURDATE() + INTERVAL 9 DAY, TIMESTAMP(CURDATE() - INTERVAL 5 DAY, '11:15:00'), 'Customer will pay the rest', 1),
(11, 'INV-000011', 2, 24.00, 0.00, 24.00, 24.00, 'Zaad', NULL, TIMESTAMP(CURDATE() - INTERVAL 4 DAY, '17:15:00'), NULL, 2),
(12, 'INV-000012', 1, 20.30, 0.00, 20.30, 20.30, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 3 DAY, '09:15:00'), NULL, 3),
(13, 'INV-000013', 7, 169.00, 4.00, 165.00, 165.00, 'eDahab', NULL, TIMESTAMP(CURDATE() - INTERVAL 2 DAY, '12:15:00'), NULL, 2),
(14, 'INV-000014', 1, 29.50, 0.00, 29.50, 29.50, 'Cash', NULL, TIMESTAMP(CURDATE() - INTERVAL 1 DAY, '15:15:00'), NULL, 3),
(15, 'INV-000015', 5, 20.00, 0.00, 20.00, 20.00, 'Cash', NULL, NOW() - INTERVAL 3 HOUR, NULL, 1),
(16, 'INV-000016', 1, 20.60, 0.00, 20.60, 20.60, 'Zaad', NULL, NOW() - INTERVAL 1 HOUR, NULL, 2),
(17, 'INV-000017', 6, 146.00, 0.00, 146.00, 100.00, 'Zaad', CURDATE() + INTERVAL 7 DAY, NOW() - INTERVAL 2 HOUR, 'Customer will pay the rest', 3);
INSERT INTO sale_items (sale_id, product_id, qty, unit_price, unit_cost, imei) VALUES
(1, 1, 1, 165.00, 135.00, '354112098877665'),
(1, 11, 1, 2.00, 0.40, NULL),
(2, 18, 10, 0.75, 0.35, NULL),
(2, 20, 10, 0.30, 0.12, NULL),
(2, 22, 1, 2.50, 1.20, NULL),
(3, 19, 5, 8.00, 4.00, NULL),
(3, 21, 2, 11.00, 5.00, NULL),
(3, 25, 2, 5.50, 3.60, NULL),
(4, 5, 1, 280.00, 210.00, '5CG9123ABC'),
(5, 25, 6, 5.50, 3.60, NULL),
(5, 26, 1, 42.00, 28.00, NULL),
(6, 8, 2, 9.00, 4.00, NULL),
(6, 9, 3, 3.00, 0.80, NULL),
(6, 10, 1, 4.00, 1.50, NULL),
(7, 2, 1, 120.00, 95.00, '861234050001122'),
(7, 10, 2, 4.00, 1.50, NULL),
(8, 15, 3, 5.00, 3.00, NULL),
(8, 16, 1, 9.00, 6.00, NULL),
(8, 23, 2, 3.00, 1.50, NULL),
(9, 4, 2, 18.00, 12.00, NULL),
(9, 11, 3, 2.00, 0.40, NULL),
(10, 18, 40, 0.75, 0.35, NULL),
(10, 20, 50, 0.30, 0.12, NULL),
(10, 25, 4, 5.50, 3.60, NULL),
(11, 13, 2, 7.00, 3.50, NULL),
(11, 14, 1, 10.00, 5.00, NULL),
(12, 17, 2, 7.00, 4.00, NULL),
(12, 18, 6, 0.75, 0.35, NULL),
(12, 20, 6, 0.30, 0.12, NULL),
(13, 6, 1, 155.00, 120.00, 'R9XT40ABCD'),
(13, 12, 1, 14.00, 7.00, NULL),
(14, 25, 3, 5.50, 3.60, NULL),
(14, 24, 1, 13.00, 8.00, NULL),
(15, 12, 1, 14.00, 7.00, NULL),
(15, 9, 2, 3.00, 0.80, NULL),
(16, 18, 12, 0.75, 0.35, NULL),
(16, 20, 12, 0.30, 0.12, NULL),
(16, 22, 2, 2.50, 1.20, NULL),
(16, 23, 1, 3.00, 1.50, NULL),
(17, 7, 1, 135.00, 95.00, 'VNC3K12345'),
(17, 25, 2, 5.50, 3.60, NULL);
INSERT INTO payments (ref_type, ref_id, amount, method, note, paid_at, user_id) VALUES
('sale', 1, 167.00, 'Zaad', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 28 DAY, '10:15:00'), 2),
('sale', 2, 13.00, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 25 DAY, '11:15:00'), 2),
('sale', 3, 71.00, 'Zaad', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 21 DAY, '09:15:00'), 1),
('sale', 4, 200.00, 'eDahab', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 18 DAY, '15:15:00'), 1),
('sale', 5, 30.00, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 14 DAY, '12:15:00'), 2),
('sale', 6, 31.00, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 12 DAY, '16:15:00'), 3),
('sale', 7, 125.00, 'Zaad', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 10 DAY, '13:15:00'), 2),
('sale', 8, 30.00, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 8 DAY, '10:15:00'), 3),
('sale', 9, 42.00, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 7 DAY, '14:15:00'), 2),
('sale', 10, 40.00, 'Zaad', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 5 DAY, '11:15:00'), 1),
('sale', 11, 24.00, 'Zaad', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 4 DAY, '17:15:00'), 2),
('sale', 12, 20.30, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 3 DAY, '09:15:00'), 3),
('sale', 13, 165.00, 'eDahab', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 2 DAY, '12:15:00'), 2),
('sale', 14, 29.50, 'Cash', 'Payment at sale', TIMESTAMP(CURDATE() - INTERVAL 1 DAY, '15:15:00'), 3),
('sale', 15, 20.00, 'Cash', 'Payment at sale', NOW() - INTERVAL 3 HOUR, 1),
('sale', 16, 20.60, 'Zaad', 'Payment at sale', NOW() - INTERVAL 1 HOUR, 2),
('sale', 17, 100.00, 'Zaad', 'Payment at sale', NOW() - INTERVAL 2 HOUR, 3),
('sale', 4, 30.00, 'eDahab', 'Second instalment', NOW() - INTERVAL 2 DAY, 2);
UPDATE sales SET paid = paid + 30.00 WHERE id = 4;

-- ---------------- Loans (deyn) ----------------
INSERT INTO loans (id, loan_no, direction, kind, customer_id, party_name, party_phone, description, amount, paid, method, loan_date, due_date, status, notes, user_id) VALUES
(1, 'LN-000001', 'given', 'money', 6, 'Guled Hassan', '0637766554', 'Cash loan', 100.00, 40.00, 'Zaad', CURDATE() - INTERVAL 16 DAY, CURDATE() - INTERVAL 2 DAY, 'open', NULL, 1),
(2, 'LN-000002', 'given', 'goods', NULL, 'Ubah Ismail', '0634778899', '2 reams A4 paper and a box file for her office', 14.00, 0.00, NULL, CURDATE() - INTERVAL 3 DAY, CURDATE() + INTERVAL 11 DAY, 'open', 'Pays at month end', 2),
(3, 'LN-000003', 'taken', 'money', NULL, 'Burao Books & Stationery Wholesale', '0657788990', 'Borrowed to buy school-term stock', 300.00, 100.00, 'Cash', CURDATE() - INTERVAL 15 DAY, CURDATE() + INTERVAL 15 DAY, 'open', NULL, 1);
INSERT INTO loan_payments (loan_id, amount, method, note, paid_at, user_id) VALUES
(1, 40.00, 'Zaad', 'First repayment', NOW() - INTERVAL 6 DAY, 1),
(3, 100.00, 'Cash', 'First instalment', NOW() - INTERVAL 5 DAY, 1);

-- ---------------- Daily Sheet lines written by hand ----------------
INSERT INTO daily_sheet_items (sheet_date, section, item, qty, price, cost, method, user_id) VALUES
(CURDATE(), 'service', 'Photocopy A4 (black & white)', 60, 0.10, 0.00, 'Cash', 2),
(CURDATE(), 'service', 'Colour printing A4', 8, 0.50, 0.00, 'Zaad', 2),
(CURDATE(), 'service', 'Lamination (ID size)', 3, 1.00, 0.00, 'Cash', 3),
(CURDATE(), 'commission', 'Zaad agent commission', 1, 4.50, 0.00, 'Zaad', 1),
(CURDATE() - INTERVAL 1 DAY, 'service', 'Typing & printing CV', 2, 3.00, 0.00, 'Cash', 2),
(CURDATE() - INTERVAL 1 DAY, 'service', 'Photocopy A4 (black & white)', 120, 0.10, 0.00, 'Cash', 2),
(CURDATE() - INTERVAL 1 DAY, 'stationery', 'Envelopes (sold without POS)', 10, 0.20, 0.08, 'Cash', 3),
(CURDATE() - INTERVAL 2 DAY, 'service', 'Scanning documents', 6, 0.50, 0.00, 'eDahab', 2);

-- ---------------- Expenses ----------------
INSERT INTO expenses (category, description, amount, method, spent_at, user_id) VALUES
('Rent', 'Shop rent', 250.00, 'Cash', DATE_FORMAT(CURDATE(), '%Y-%m-01'), 1),
('Electricity', 'Electricity bill', 40.00, 'Zaad', CURDATE() - INTERVAL 3 DAY, 1),
('Food & Tea', 'Tea for staff', 3.00, 'Cash', CURDATE(), 2),
('Transport', 'Bajaj to bring paper from the wholesaler', 5.00, 'Cash', CURDATE() - INTERVAL 2 DAY, 2),
('Printer maintenance', 'Photocopier drum cleaning', 15.00, 'Cash', CURDATE() - INTERVAL 9 DAY, 1);
