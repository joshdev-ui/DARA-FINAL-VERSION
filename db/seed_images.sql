-- Photos for catalog items, using Josh's demo photos (assets/images/).
-- Maps each item to a primary image via the v8 item_images table.
INSERT INTO item_images (item_id, image_path, caption, is_primary, sort_order)
SELECT i.id, v.path, v.caption, TRUE, 0
FROM (VALUES
    ('Monoblock Chair',            'assets/images/12303272.jpg', 'Event chair',        1),
    ('Banquet Chair w/ Cover',     'assets/images/7602879.jpg', 'Accent chair',       2),
    ('Round Table (seats 10)',     'assets/images/15477351.jpg','Banquet table',      3),
    ('Folding Table',              'assets/images/6046814.jpg', 'Table',              4),
    ('Tent 3x3 m',                 'assets/images/tent.jpg',    'Event tent',         5),
    ('Reupholstered Dining Chair', 'assets/images/armchair.jpg','Restored armchair',  6),
    ('Custom Sofa Cushion',        'assets/images/7640755.jpg', 'Linen cushion',      7)
) AS v(name, path, caption, sort_order)
JOIN items i ON i.name = v.name
WHERE NOT EXISTS (SELECT 1 FROM item_images x WHERE x.item_id = i.id);
