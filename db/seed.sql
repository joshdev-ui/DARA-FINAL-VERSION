-- =====================================================================
-- DARA seed data (development / testing)
-- All accounts use the password: password
-- Run AFTER schema_v8.sql:  psql -U dara -d dara -f db/seed.sql
-- =====================================================================

INSERT INTO users (role, first_name, last_name, email, phone, password_hash) VALUES
 ('admin',           'Ada',  'Admin',     'admin@dara.test',     NULL,          '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('inventory_staff', 'Ivan', 'Stock',     'inventory@dara.test', NULL,          '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('sales_staff',     'Sara', 'Tindera',   'sales@dara.test',     NULL,          '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('delivery_staff',  'Dom',  'Driver',    'delivery@dara.test',  '09171234567', '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('upholstery_worker', 'Ulysses', 'Weaver', 'worker@dara.test', NULL,       '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('customer',        'Juan', 'Dela Cruz', 'juan@dara.test',      '09171234568', '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a'),
 ('customer',        'Maria','Santos',    'maria@dara.test',     '09171234569', '$2y$12$SFIbglwtTIFipeEQE1w.dOzhqfy4yj2MVhTsV5PwLQUEMWg/XJB/a');

INSERT INTO categories (name, description) VALUES
 ('Chairs',                'Rentable chairs: monoblock, banquet with cover.'),
 ('Tables',                'Rentable tables: round, folding.'),
 ('Tents',                 'Rentable event tents.'),
 ('Upholstered Furniture', 'Finished upholstery products for sale.');

INSERT INTO items (category_id, business, item_type, name, description, price, rental_cost, stock_quantity, reorder_level) VALUES
 ((SELECT id FROM categories WHERE name = 'Chairs'),                'rental',     'rental',  'Monoblock Chair',            'White monoblock chair for events.',               NULL,    25.00, 200, 50),
 ((SELECT id FROM categories WHERE name = 'Chairs'),                'rental',     'rental',  'Banquet Chair w/ Cover',     'Banquet chair with cloth cover.',                 NULL,    45.00,  80, 20),
 ((SELECT id FROM categories WHERE name = 'Tables'),                'rental',     'rental',  'Round Table (seats 10)',     '60-inch round table.',                            NULL,   150.00,  30,  5),
 ((SELECT id FROM categories WHERE name = 'Tables'),                'rental',     'rental',  'Folding Table',              '4-ft folding table.',                             NULL,   120.00,  20,  5),
 ((SELECT id FROM categories WHERE name = 'Tents'),                 'rental',     'rental',  'Tent 3x3 m',                 'White event tent, 3 by 3 meters.',                NULL,   500.00,  10,  2),
 ((SELECT id FROM categories WHERE name = 'Upholstered Furniture'), 'upholstery', 'product', 'Reupholstered Dining Chair', 'Dining chair restored with new fabric and foam.', 1200.00, NULL,   8,  2),
 ((SELECT id FROM categories WHERE name = 'Upholstered Furniture'), 'upholstery', 'product', 'Custom Sofa Cushion',        'Made-to-order foam cushion with fabric cover.',    850.00, NULL,  12,  3);

INSERT INTO materials (name, unit, stock_quantity, reorder_level) VALUES
 ('Linen Fabric',       'yard', 120.50, 30),
 ('Foam Sheet',         'meter', 45.00, 10),
 ('Leather Hide',       'roll',   8.00,  2),
 ('Upholstery Thread',  'roll',  25.00,  5);
