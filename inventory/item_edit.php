<?php
// Catalog management: add a new item or edit an existing one.
// Admin has full access; Sales Staff can add and update items too (per Ch.3).
// Stock quantity is NOT edited here - that goes through inventory logs.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
$me = require_role('admin', 'sales_staff');

$id = $_GET['id'] ?? '';
$editing = uuid_ok($id);
$item = null;
$currentImage = null;
if ($editing) {
    $s = db()->prepare('SELECT * FROM items WHERE id = :id');
    $s->execute(['id' => $id]);
    $item = $s->fetch();
    if (!$item) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

    $imgStmt = db()->prepare(
        'SELECT id, image_path, caption FROM item_images
          WHERE item_id = :id
          ORDER BY is_primary DESC, sort_order ASC, created_at DESC
          LIMIT 1'
    );
    $imgStmt->execute(['id' => $id]);
    $currentImage = $imgStmt->fetch() ?: null;
}
$categories = db()->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();

const ITEM_PHOTO_MAX_BYTES = 5 * 1024 * 1024; // 5 MB
const ITEM_PHOTO_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $errors = [];
    $name = trim($_POST['name'] ?? '');
    $desc = trim($_POST['description'] ?? '');
    $cat  = $_POST['category_id'] ?? '';
    $newCatName = trim($_POST['new_category_name'] ?? '');
    $creatingCat = ($cat === '__new__');
    $biz  = $_POST['business'] ?? '';
    $type = $biz === 'rental' ? 'rental' : 'product';
    $isPreview = ($biz === 'upholstery') && (($_POST['dahab_mode'] ?? 'sale') === 'preview');
    $price = trim($_POST['price'] ?? '');
    $rental = trim($_POST['rental_cost'] ?? '');
    $initialStock = (!$editing && !$isPreview) ? (int) ($_POST['initial_stock'] ?? 0) : 0;
    $reorder = $isPreview ? 0 : (int) ($_POST['reorder_level'] ?? 0);
    $available = isset($_POST['is_available']);
    $photoCaption = trim($_POST['photo_caption'] ?? '');
    $removePhoto = isset($_POST['remove_photo']);

    if (mb_strlen($name) < 2) $errors[] = 'Item name is required.';
    if (!in_array($biz, ['upholstery', 'rental'], true)) $errors[] = 'Pick a business.';
    if ($creatingCat) {
        if (mb_strlen($newCatName) < 2 || mb_strlen($newCatName) > 100) {
            $errors[] = 'New category name must be between 2 and 100 characters.';
        }
    } elseif (!uuid_ok($cat)) {
        $errors[] = 'Pick a category.';
    }
    if ($type === 'product' && !$isPreview && (!is_numeric($price) || (float) $price < 0)) $errors[] = 'Products for sale need a price.';
    if ($type === 'product' && $isPreview && $price !== '' && (!is_numeric($price) || (float) $price < 0)) $errors[] = 'Price cannot be negative.';
    if ($type === 'rental' && (!is_numeric($rental) || (float) $rental < 0)) $errors[] = 'Rental items need a rate per day.';
    if (!$editing && $initialStock < 0) $errors[] = 'Initial stock cannot be negative.';
    if ($reorder < 0) $errors[] = 'Reorder level cannot be negative.';

    // Validate optional photo upload before touching the database.
    $uploadFile = null;
    $uploadExt = null;
    if (isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $f = $_FILES['photo'];
        if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) {
            $errors[] = 'Photo is too large (max 5 MB).';
        } elseif ($f['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Photo upload failed (error code ' . (int) $f['error'] . ').';
        } elseif ($f['size'] > ITEM_PHOTO_MAX_BYTES) {
            $errors[] = 'Photo must be 5 MB or smaller.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $errors[] = 'Invalid uploaded file.';
        } else {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $f['tmp_name']) : false;
            if ($finfo) finfo_close($finfo);
            if (!$mime || !isset(ITEM_PHOTO_MIMES[$mime])) {
                $errors[] = 'Photo must be a JPG, PNG, or WebP image.';
            } else {
                $uploadFile = $f;
                $uploadExt = ITEM_PHOTO_MIMES[$mime];
            }
        }
    }

    if ($errors) {
        foreach ($errors as $er) flash_set('error', $er);
        $_SESSION['item_form'] = ['for' => $editing ? $id : ''] + $_POST; // keep what was typed
    } else {
        $vals = [
            'name' => $name, 'desc' => $desc !== '' ? $desc : null, 'cat' => $cat, 'biz' => $biz, 'type' => $type,
            'price' => $type === 'product' ? number_format($isPreview && $price === '' ? 0.0 : (float) $price, 2, '.', '') : null,
            'rental' => $type === 'rental' ? number_format((float) $rental, 2, '.', '') : null,
            // PostgreSQL needs the words: a plain false is sent as an empty text and is refused.
            'reorder' => $reorder, 'avail' => $available ? 'true' : 'false', 'preview' => $isPreview ? 'true' : 'false',
        ];

        $savedRelPath = null;
        $savedAbsPath = null;
        $db = db();
        try {
            if ($uploadFile !== null) {
                $uploadDir = __DIR__ . '/../assets/images/uploads';
                if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                    throw new RuntimeException('Could not create uploads directory.');
                }
                $filename = 'item_' . bin2hex(random_bytes(8)) . '.' . $uploadExt;
                $savedAbsPath = $uploadDir . '/' . $filename;
                $savedRelPath = 'assets/images/uploads/' . $filename;
                if (!move_uploaded_file($uploadFile['tmp_name'], $savedAbsPath)) {
                    throw new RuntimeException('Could not save uploaded photo.');
                }
            }

            $db->beginTransaction();

            if ($creatingCat) {
                $existingCat = $db->prepare('SELECT id FROM categories WHERE LOWER(name) = LOWER(:n) LIMIT 1');
                $existingCat->execute(['n' => $newCatName]);
                $foundCatId = $existingCat->fetchColumn();
                if ($foundCatId) {
                    $vals['cat'] = $foundCatId;
                } else {
                    $insCat = $db->prepare('INSERT INTO categories (name) VALUES (:n) RETURNING id');
                    $insCat->execute(['n' => $newCatName]);
                    $vals['cat'] = $insCat->fetchColumn();
                }
            }

            if ($editing) {
                $db->prepare(
                    'UPDATE items SET name = :name, description = :desc, category_id = :cat, business = :biz,
                            item_type = :type, price = :price, rental_cost = :rental, reorder_level = :reorder,
                            is_available = :avail, is_preview = :preview, updated_at = now()
                      WHERE id = :id'
                )->execute($vals + ['id' => $id]);
                $targetId = $id;
            } else {
                $ins = $db->prepare(
                    "INSERT INTO items (category_id, business, item_type, name, description, price, rental_cost, stock_quantity, reorder_level, is_available, is_preview)
                     VALUES (:cat, :biz, :type, :name, :desc, :price, :rental, :stock, :reorder, :avail, :preview) RETURNING id"
                );
                $ins->execute($vals + ['stock' => $initialStock]);
                $targetId = $ins->fetchColumn();

                if ($initialStock > 0) {
                    $db->prepare(
                        "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                         VALUES (:i, :me, 'restock', :q, 'Initial opening stock')"
                    )->execute([
                        'i'  => $targetId,
                        'me' => $me['id'],
                        'q'  => $initialStock,
                    ]);
                }
            }

            $removedUploadPath = null;
            if ($savedRelPath !== null) {
                $db->prepare('UPDATE item_images SET is_primary = FALSE WHERE item_id = :id')
                   ->execute(['id' => $targetId]);
                $db->prepare(
                    'INSERT INTO item_images (item_id, image_path, caption, is_primary, sort_order)
                     VALUES (:id, :path, :caption, TRUE, 0)'
                )->execute([
                    'id' => $targetId,
                    'path' => $savedRelPath,
                    'caption' => $photoCaption !== '' ? $photoCaption : $name,
                ]);
            } elseif ($editing && $removePhoto && $currentImage) {
                $db->prepare('DELETE FROM item_images WHERE id = :img_id AND item_id = :id')
                   ->execute(['img_id' => $currentImage['id'], 'id' => $targetId]);
                if (str_starts_with($currentImage['image_path'], 'assets/images/uploads/')) {
                    $cnt = $db->prepare('SELECT COUNT(*) FROM item_images WHERE image_path = :p');
                    $cnt->execute(['p' => $currentImage['image_path']]);
                    if ((int) $cnt->fetchColumn() === 0) {
                        $removedUploadPath = __DIR__ . '/../' . $currentImage['image_path'];
                    }
                }
            } elseif ($editing && $currentImage && $photoCaption !== ($currentImage['caption'] ?? '')) {
                $db->prepare('UPDATE item_images SET caption = :caption WHERE id = :img_id')
                   ->execute([
                       'caption' => $photoCaption !== '' ? $photoCaption : null,
                       'img_id' => $currentImage['id'],
                   ]);
            }

            $db->commit();

            if ($removedUploadPath && is_file($removedUploadPath)) {
                @unlink($removedUploadPath);
            }

            if ($editing) {
                flash_set('ok', $savedRelPath !== null ? 'Item and photo updated.' : 'Item updated.');
            } else {
                flash_set('ok', $initialStock > 0
                    ? 'Item added with ' . number_format($initialStock) . ' ' . ($initialStock === 1 ? 'unit' : 'units') . ' in stock.'
                    : 'Item added.');
            }
            redirect('/inventory/item_edit.php?id=' . urlencode($targetId));
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            if ($savedAbsPath && is_file($savedAbsPath)) {
                @unlink($savedAbsPath);
            }
            $_SESSION['item_form'] = ['for' => $editing ? $id : ''] + $_POST;
            flash_set('error', 'Save failed: ' . user_error_message($ex, 'Please try again.'));
        }
    }
    redirect($editing ? '/inventory/item_edit.php?id=' . urlencode($id) : '/inventory/item_edit.php');
}

$title = $editing ? 'Edit item' : 'Add item';

// What was typed comes back when the form had a mistake.
$old = $_SESSION['item_form'] ?? null;
unset($_SESSION['item_form']);
if (!is_array($old) || ($old['for'] ?? '') !== ($editing ? $id : '')) $old = null;
$val = static fn(string $key, $saved = ''): string => (string) (is_string($old[$key] ?? null) ? $old[$key] : ($saved ?? ''));

$biz      = $val('business', $item['business'] ?? 'upholstery');
$showOnly = $biz === 'upholstery' && ($old ? $val('dahab_mode') === 'preview' : !empty($item['is_preview']));
$catId    = $val('category_id', $item['category_id'] ?? '');
$visible  = $old ? isset($old['is_available']) : ($item ? !empty($item['is_available']) : true);

require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/inventory/items.php') ?>"><?= icon_arrow_right(18) ?><span>Catalog</span></a>
    <h1><?= $editing ? 'Edit item' : 'Add item' ?></h1>

    <div class="form-page">
        <form method="post" enctype="multipart/form-data" class="plain-form" id="itemEditForm">
            <?= csrf_field() ?>

            <section>
                <h2><?= icon_store(22) ?>Shop</h2>
                <div class="choices" role="radiogroup" aria-label="Shop">
                    <label><input type="radio" name="business" value="upholstery"<?= $biz !== 'rental' ? ' checked' : '' ?>><span>Upholstery</span></label>
                    <label><input type="radio" name="business" value="rental"<?= $biz === 'rental' ? ' checked' : '' ?>><span>Rentals</span></label>
                </div>
                <div class="choices" id="ie-mode" role="radiogroup" aria-label="Can customers buy it?"<?= $biz === 'rental' ? ' hidden' : '' ?>>
                    <label><input type="radio" name="dahab_mode" value="sale"<?= !$showOnly ? ' checked' : '' ?>><span>For sale</span></label>
                    <label><input type="radio" name="dahab_mode" value="preview"<?= $showOnly ? ' checked' : '' ?>><span>Sample only<small>Customers can book an assessment, not buy it.</small></span></label>
                </div>
            </section>

            <section>
                <h2><?= icon_package(22) ?>Details</h2>
                <label>Name<input type="text" id="ie-name" name="name" required minlength="2" value="<?= e($val('name', $item['name'] ?? '')) ?>"></label>
                <label>Category
                    <select id="ie-category" name="category_id" required>
                        <option value="">Choose one</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?= e($c['id']) ?>"<?= $catId === $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                        <option value="__new__"<?= $catId === '__new__' ? ' selected' : '' ?>>New category</option>
                    </select>
                </label>
                <label id="ie-new-cat-wrap"<?= $catId === '__new__' ? '' : ' hidden' ?>>New category name<input type="text" id="ie-new-cat-name" name="new_category_name" minlength="2" maxlength="100" value="<?= e($val('new_category_name')) ?>"></label>
                <label>Description (optional)<textarea id="ie-desc" name="description" rows="4" placeholder="Material, size, color"><?= e($val('description', $item['description'] ?? '')) ?></textarea></label>
            </section>

            <section id="ie-price-section"<?= $showOnly ? ' hidden' : '' ?>>
                <h2><?= icon_wallet(22) ?><?= $editing ? 'Price' : 'Price and stock' ?></h2>
                <div class="field-row">
                    <label id="ie-sale-wrap"<?= $biz === 'rental' ? ' hidden' : '' ?>>Price (₱)<input type="number" id="ie-price" name="price" step="0.01" min="0" inputmode="decimal" value="<?= e($val('price', $item['price'] ?? '')) ?>"></label>
                    <label id="ie-rental-wrap"<?= $biz === 'rental' ? '' : ' hidden' ?>>Price a day (₱)<input type="number" id="ie-rental" name="rental_cost" step="0.01" min="0" inputmode="decimal" value="<?= e($val('rental_cost', $item['rental_cost'] ?? '')) ?>"></label>
                    <?php if (!$editing): ?>
                        <label>Pieces you have now<input type="number" name="initial_stock" min="0" value="<?= e($val('initial_stock', '0')) ?>"></label>
                    <?php endif; ?>
                    <label>Warn me when stock reaches<input type="number" name="reorder_level" min="0" value="<?= e($val('reorder_level', $item['reorder_level'] ?? '0')) ?>"></label>
                </div>
                <?php if ($editing): ?>
                    <p><?= number_format((int) $item['stock_quantity']) ?> in stock.<?php if ($me['role'] === 'admin'): ?> <a class="text-link" href="<?= url('/inventory/item.php?id=' . urlencode($id)) ?>">Change stock</a><?php endif; ?></p>
                <?php endif; ?>
            </section>

            <section>
                <h2><?= icon_image(22) ?>Photo</h2>
                <label class="photo-drop" id="photoDropZone">
                    <?= icon_image(26) ?>
                    <span><b id="photo-action-label"><?= $currentImage ? 'Change photo' : 'Choose a photo' ?></b><small id="photo-file-meta">Or drop it here. JPG, PNG or WebP, up to 5 MB.</small></span>
                    <input type="file" name="photo" id="photo-input" accept="image/jpeg,image/png,image/webp">
                </label>
                <label>Photo description (optional)<input type="text" name="photo_caption" value="<?= e($val('photo_caption', $currentImage['caption'] ?? '')) ?>"></label>
                <?php if ($currentImage): ?>
                    <label class="check"><input type="checkbox" name="remove_photo" id="ie-remove-photo" value="1"><span>Remove the photo</span></label>
                <?php endif; ?>
            </section>

            <label class="check"><input type="checkbox" id="ie-available" name="is_available"<?= $visible ? ' checked' : '' ?>><span>Show this item in the shop</span></label>

            <div class="page-actions">
                <button class="btn dash-solid" type="submit"><?= $editing ? 'Save' : 'Add item' ?></button>
                <a class="text-link" href="<?= url('/inventory/items.php') ?>">Cancel</a>
            </div>
        </form>

        <aside class="item-preview" aria-label="How it looks in the shop">
            <h2><?= icon_eye(22) ?>In the shop</h2>
            <div class="item-preview-photo">
                <img id="photo-preview" src="<?= $currentImage ? url('/' . e($currentImage['image_path'])) : '' ?>" alt=""<?= $currentImage ? '' : ' hidden' ?>>
                <span class="no-photo" id="photo-placeholder"<?= $currentImage ? ' hidden' : '' ?>><?= icon_image(34) ?></span>
            </div>
            <h3 id="prevName"></h3>
            <p id="prevPrice"></p>
            <p class="state is-off" id="prevHidden" hidden><?= icon_eye_off(18) ?>Hidden</p>
        </aside>
    </div>
</div>
<script nonce="<?= csp_nonce() ?>">
(function () {
    var form = document.getElementById('itemEditForm');
    var $ = function (id) { return document.getElementById(id); };
    var picked = function (name) { var el = form.querySelector('input[name="' + name + '"]:checked'); return el ? el.value : ''; };
    var photo = $('photo-preview'), noPhoto = $('photo-placeholder'), input = $('photo-input'), drop = $('photoDropZone'), remove = $('ie-remove-photo');
    var savedPhoto = photo.getAttribute('src');

    function sync() {
        var rental = picked('business') === 'rental';
        var sample = !rental && picked('dahab_mode') === 'preview';
        var newCat = $('ie-category').value === '__new__';
        $('ie-mode').hidden = rental;
        $('ie-price-section').hidden = sample;
        $('ie-sale-wrap').hidden = rental;
        $('ie-rental-wrap').hidden = !rental;
        $('ie-price').required = !rental && !sample;
        $('ie-rental').required = rental;
        $('ie-new-cat-wrap').hidden = !newCat;
        $('ie-new-cat-name').required = newCat;

        var amount = parseFloat(rental ? $('ie-rental').value : $('ie-price').value);
        $('prevName').textContent = $('ie-name').value.trim() || 'Item name';
        $('prevPrice').textContent = sample ? 'Made to order'
            : '\u20B1' + (amount > 0 ? amount : 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + (rental ? ' a day' : '');
        $('prevHidden').hidden = $('ie-available').checked;
    }
    function showPhoto(src) {
        photo.hidden = !src;
        noPhoto.hidden = !!src;
        if (src) photo.src = src;
    }
    function fileChosen() {
        var file = input.files && input.files[0];
        if (!file) return;
        showPhoto(URL.createObjectURL(file));
        $('photo-action-label').textContent = file.name;
        $('photo-file-meta').textContent = file.size > 5 * 1024 * 1024
            ? 'This photo is over 5 MB. Choose a smaller one.'
            : (file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(file.size / 1024)) + ' KB');
        if (remove) remove.checked = false;
    }

    form.addEventListener('input', sync);
    form.addEventListener('change', sync);
    $('ie-category').addEventListener('change', function () { if (this.value === '__new__') $('ie-new-cat-name').focus(); });
    input.addEventListener('change', fileChosen);
    ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
    drop.addEventListener('drop', function (e) {
        if (!e.dataTransfer || !e.dataTransfer.files.length) return;
        input.files = e.dataTransfer.files;
        fileChosen();
    });
    if (remove) remove.addEventListener('change', function () { showPhoto(remove.checked ? '' : savedPhoto); });
    sync();
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
