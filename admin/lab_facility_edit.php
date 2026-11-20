<?php
/*
|--------------------------------------------------------------------------
| Admin > Facilities > Lab Facilities > Add / Edit section
|--------------------------------------------------------------------------
| Text fields: chunked Base64. Images: multiple normal file uploads
| (JPG/PNG/WEBP, 5 MB each). Existing images can be reordered / removed.
*/

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/account_helpers.php';

const LAB_MAX_NEW_IMAGES = 10;

$imgDir = __DIR__ . '/../images/facilities/lab/';
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$error  = '';

$form = ['title' => '', 'tags' => '', 'description' => '', 'status' => 1];
$existingImages = [];   // [ ['id' => .., 'image' => ..], ... ] in display order

if ($id > 0) {
    $stmt = $pdo->prepare("SELECT id, title, tags, description, status FROM lab_facilities WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        header('Location: lab_facilities.php');
        exit;
    }
    $form = $row;

    $stmt = $pdo->prepare("SELECT id, image FROM lab_facility_images WHERE lab_facility_id = ? ORDER BY display_order ASC, id ASC");
    $stmt->execute([$id]);
    $existingImages = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* "a, b ,, c" -> "a, b, c" (trimmed, no empties, no duplicates) */
function labNormalizeTags($raw)
{
    $out = [];
    foreach (explode(',', str_replace(["\r", "\n"], ',', (string)$raw)) as $t) {
        $t = trim(preg_replace('/\s+/', ' ', $t));
        if ($t !== '' && !in_array(mb_strtolower($t), array_map('mb_strtolower', $out), true)) {
            $out[] = $t;
        }
    }
    return implode(', ', $out);
}


/*
|--------------------------------------------------------------------------
| SAVE
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $form['title']       = reconstructChunks('title');
    $form['tags']        = labNormalizeTags(reconstructChunks('tags'));
    $form['description'] = reconstructChunks('description');
    $form['status']      = (($_POST['status'] ?? '1') === '0') ? 0 : 1;

    // ids of existing images to keep, in the new order (anything missing is removed)
    $existingById = [];
    foreach ($existingImages as $img) {
        $existingById[(int)$img['id']] = $img;
    }
    $keepIds = [];
    foreach ((array)($_POST['keep_images'] ?? []) as $kid) {
        if (ctype_digit((string)$kid) && isset($existingById[(int)$kid]) && !in_array((int)$kid, $keepIds, true)) {
            $keepIds[] = (int)$kid;
        }
    }

    if (!accountCsrfValid()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($form['title'] === '') {
        $error = 'Please enter the section title.';
    } elseif (mb_strlen($form['title']) > 255) {
        $error = 'Section title must be 255 characters or fewer.';
    } elseif (mb_strlen($form['tags']) > 1000) {
        $error = 'Tags are too long (1000 characters max in total).';
    }

    /* New images (optional, several at once) */
    $newImages = [];
    if ($error === '' && isset($_FILES['images']) && is_array($_FILES['images']['name'])) {
        $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $count = count($_FILES['images']['name']);

        $selected = 0;
        for ($i = 0; $i < $count; $i++) {
            if ($_FILES['images']['error'][$i] !== UPLOAD_ERR_NO_FILE) $selected++;
        }
        if ($selected > LAB_MAX_NEW_IMAGES) {
            $error = 'You can upload up to ' . LAB_MAX_NEW_IMAGES . ' images at a time.';
        }

        for ($i = 0; $i < $count && $error === ''; $i++) {
            $err = $_FILES['images']['error'][$i];
            if ($err === UPLOAD_ERR_NO_FILE) continue;

            $tmp  = $_FILES['images']['tmp_name'][$i];
            $name = basename((string)$_FILES['images']['name'][$i]);

            if ($err !== UPLOAD_ERR_OK) {
                $error = 'Upload of "' . $name . '" failed. Please try again.';
                break;
            }
            $mime = $finfo->file($tmp);
            if (!isset($allowed[$mime])) {
                $error = '"' . $name . '": only JPG, PNG and WEBP images are allowed.';
            } elseif ($_FILES['images']['size'][$i] > 5 * 1024 * 1024) {
                $error = '"' . $name . '" is larger than 5 MB.';
            } elseif (@getimagesize($tmp) === false) {
                $error = '"' . $name . '" is not a valid image.';
            } else {
                if (!is_dir($imgDir)) @mkdir($imgDir, 0755, true);
                $file = 'lab_' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $allowed[$mime];
                if (move_uploaded_file($tmp, $imgDir . $file)) {
                    $newImages[] = $file;
                } else {
                    $error = 'Unable to save the image. Check folder permissions.';
                }
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            if ($id > 0) {
                $pdo->prepare("UPDATE lab_facilities SET title = ?, tags = ?, description = ?, status = ? WHERE id = ?")
                    ->execute([$form['title'], $form['tags'], $form['description'], $form['status'], $id]);
            } else {
                $next = (int)$pdo->query("SELECT COALESCE(MAX(display_order), 0) + 1 FROM lab_facilities")->fetchColumn();
                $pdo->prepare("INSERT INTO lab_facilities (title, tags, description, display_order, status) VALUES (?, ?, ?, ?, ?)")
                    ->execute([$form['title'], $form['tags'], $form['description'], $next, $form['status']]);
                $id = (int)$pdo->lastInsertId();
            }

            // removed images
            $removed = [];
            foreach ($existingById as $eid => $img) {
                if (!in_array($eid, $keepIds, true)) {
                    $pdo->prepare("DELETE FROM lab_facility_images WHERE id = ? AND lab_facility_id = ?")->execute([$eid, $id]);
                    $removed[] = $img['image'];
                }
            }

            // kept images in new order, then the new uploads
            $pos = 0;
            $upd = $pdo->prepare("UPDATE lab_facility_images SET display_order = ? WHERE id = ? AND lab_facility_id = ?");
            foreach ($keepIds as $kid) {
                $upd->execute([++$pos, $kid, $id]);
            }
            $ins = $pdo->prepare("INSERT INTO lab_facility_images (lab_facility_id, image, display_order) VALUES (?, ?, ?)");
            foreach ($newImages as $file) {
                $ins->execute([$id, $file, ++$pos]);
            }

            $pdo->commit();

            // delete removed files that nothing else uses
            $chk = $pdo->prepare("SELECT COUNT(*) FROM lab_facility_images WHERE image = ?");
            foreach ($removed as $f) {
                $f = basename((string)$f);
                $chk->execute([$f]);
                if ($f !== '' && (int)$chk->fetchColumn() === 0 && is_file($imgDir . $f)) {
                    @unlink($imgDir . $f);
                }
            }

            header('Location: lab_facilities.php?success=' . (isset($row) ? 'updated' : 'added'));
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Lab facility save error: ' . $e->getMessage());
            $error = 'Unable to save. Please try again.';
            if (!isset($row)) $id = 0;
        }
    }

    // failed: drop the orphan uploads
    if ($error !== '') {
        foreach ($newImages as $f) {
            if (is_file($imgDir . $f)) @unlink($imgDir . $f);
        }
    }
}

$csrf = accountCsrfToken();
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};
$navActivePage = 'lab_facilities.php';

include 'header.php';
?>

<style>
    .lf-tag-preview { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; min-height: 4px; }
    .lf-tag-preview span { background: #F6E79A; color: #1f2937; font-size: 12px; padding: 3px 9px; border-radius: 3px; }

    .lf-images { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 12px; }

    .lf-img {
        position: relative;
        width: 160px;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        overflow: hidden;
        background: #fff;
        cursor: grab;
    }

    .lf-img img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; display: block; }

    .lf-img-remove {
        position: absolute;
        top: 6px;
        right: 6px;
        width: 28px;
        height: 28px;
        border-radius: 50%;
        border: 0;
        background: rgba(185, 28, 28, .92);
        color: #fff;
        cursor: pointer;
        font-size: 13px;
    }

    .lf-img.is-removed img { opacity: .25; filter: grayscale(1); }
    .lf-img.is-removed .lf-img-remove { background: #166534; }
    .lf-img.is-removed::after {
        content: 'Will be removed';
        position: absolute;
        left: 0; right: 0; bottom: 8px;
        text-align: center;
        font-size: 12px;
        font-weight: 700;
        color: #b91c1c;
    }

    .lf-new-preview { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 10px; }
    .lf-new-preview img { width: 110px; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 8px; border: 2px dashed #93c5fd; }

    .sortable-ghost { opacity: .35; }
</style>

<div class="dashboard-content">

    <div class="page-header">
        <div>
            <h1><?= isset($row) ? 'Edit Section' : 'Add Section' ?></h1>
            <p>Shown on the Facilities &gt; Lab Facilities page.</p>
        </div>
        <a href="lab_facilities.php" class="btn-add"><i class="fas fa-arrow-left"></i> Back to Lab Facilities</a>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger"><?= $h($error) ?></div>
    <?php endif; ?>

    <div class="dashboard-card">
        <div class="card-body">
            <form method="POST" action="lab_facility_edit.php<?= isset($row) ? '?id=' . (int)$row['id'] : '' ?>" enctype="multipart/form-data" onsubmit="return prepareSubmit()">
                <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">

                <div class="form-group">
                    <label for="title">Section Title <span class="required">*</span></label>
                    <input type="text" id="title" class="form-control" maxlength="255" required
                        value="<?= $h($form['title']) ?>" placeholder="e.g. Thin film deposition">
                    <input type="hidden" id="title_chunk_count" name="title_chunk_count" value="0">
                    <div id="title_chunks_container"></div>
                </div>

                <div class="form-group">
                    <label for="tags">Tags / Equipment</label>
                    <input type="text" id="tags" class="form-control" maxlength="1000"
                        value="<?= $h($form['tags']) ?>" placeholder="e.g. Sputter, CVD, Spin coater">
                    <input type="hidden" id="tags_chunk_count" name="tags_chunk_count" value="0">
                    <div id="tags_chunks_container"></div>
                    <small style="color:#64748b;">Separate with commas. Shown as yellow labels under the title. Optional.</small>
                    <div class="lf-tag-preview" id="tagPreview"></div>
                </div>

                <div class="form-group">
                    <label for="description">Description</label>
                    <textarea id="description" class="form-control" rows="6"
                        placeholder="Describe the facility. Leave a blank line between paragraphs."><?= $h($form['description']) ?></textarea>
                    <input type="hidden" id="description_chunk_count" name="description_chunk_count" value="0">
                    <div id="description_chunks_container"></div>
                </div>

                <div class="form-group">
                    <label>Images</label>

                    <?php if ($existingImages): ?>
                        <div class="lf-images" id="lfImages">
                            <?php foreach ($existingImages as $img): ?>
                                <?php if (!is_file($imgDir . basename($img['image']))) continue; ?>
                                <div class="lf-img" data-id="<?= (int)$img['id'] ?>">
                                    <img src="../images/facilities/lab/<?= $h(basename($img['image'])) ?>" alt="">
                                    <button type="button" class="lf-img-remove" title="Remove / keep" onclick="toggleRemove(this)"><i class="fas fa-trash"></i></button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <small style="color:#64748b; display:block; margin-bottom:12px;">Drag images to change their order. Click the bin to remove (click again to undo).</small>
                    <?php endif; ?>
                    <div id="keepImagesContainer"></div>

                    <input type="file" id="images" name="images[]" class="form-control" multiple accept="image/jpeg,image/png,image/webp">
                    <small style="color:#64748b;">Add images: JPG, PNG or WEBP, max 5 MB each, up to <?= LAB_MAX_NEW_IMAGES ?> at a time. Optional. Added after the current images.</small>
                    <div class="lf-new-preview" id="newPreview"></div>
                </div>

                <div class="form-group">
                    <label for="status">Status</label>
                    <select name="status" id="status" class="form-control">
                        <option value="1" <?= (int)$form['status'] === 1 ? 'selected' : '' ?>>Active (shown on website)</option>
                        <option value="0" <?= (int)$form['status'] === 0 ? 'selected' : '' ?>>Inactive (hidden)</option>
                    </select>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn-confirm-delete" style="background:#184C74;">
                        <i class="fas fa-save"></i> <?= isset($row) ? 'Update Section' : 'Save Section' ?>
                    </button>
                    <a href="lab_facilities.php" class="btn-cancel">Cancel</a>
                </div>
            </form>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script>
function b64EncodeUtf8(str) { return btoa(unescape(encodeURIComponent(str))); }

function syncChunked(fieldId) {
    var visible = document.getElementById(fieldId);
    var count = document.getElementById(fieldId + '_chunk_count');
    var box = document.getElementById(fieldId + '_chunks_container');
    var enc = visible.value === '' ? '' : b64EncodeUtf8(visible.value);
    var n = Math.ceil(enc.length / 200);
    count.value = n;
    box.innerHTML = '';
    for (var i = 0; i < n; i++) {
        var inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = fieldId + '_chunk_' + i;
        inp.value = enc.substring(i * 200, (i + 1) * 200);
        box.appendChild(inp);
    }
}

/* Existing images still kept, in the on-screen order */
function syncKeepImages() {
    var box = document.getElementById('keepImagesContainer');
    box.innerHTML = '';
    document.querySelectorAll('#lfImages .lf-img:not(.is-removed)').forEach(function (el) {
        var inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'keep_images[]';
        inp.value = el.dataset.id;
        box.appendChild(inp);
    });
}

function prepareSubmit() {
    var files = document.getElementById('images').files;
    if (files.length > <?= LAB_MAX_NEW_IMAGES ?>) {
        alert('You can upload up to <?= LAB_MAX_NEW_IMAGES ?> images at a time.');
        return false;
    }
    syncChunked('title');
    syncChunked('tags');
    syncChunked('description');
    syncKeepImages();
    return true;
}

function toggleRemove(btn) {
    var card = btn.closest('.lf-img');
    card.classList.toggle('is-removed');
    btn.innerHTML = card.classList.contains('is-removed') ? '<i class="fas fa-rotate-left"></i>' : '<i class="fas fa-trash"></i>';
}

/* Tag chips preview */
(function () {
    var input = document.getElementById('tags');
    var out = document.getElementById('tagPreview');
    function render() {
        out.innerHTML = '';
        input.value.split(',').map(function (t) { return t.trim(); }).filter(Boolean).forEach(function (t) {
            var s = document.createElement('span');
            s.textContent = t;
            out.appendChild(s);
        });
    }
    input.addEventListener('input', render);
    render();
})();

/* New image previews */
document.getElementById('images').addEventListener('change', function () {
    var out = document.getElementById('newPreview');
    out.innerHTML = '';
    Array.prototype.slice.call(this.files, 0, 20).forEach(function (f) {
        if (!/^image\//.test(f.type)) return;
        var img = document.createElement('img');
        img.src = URL.createObjectURL(f);
        img.onload = function () { URL.revokeObjectURL(img.src); };
        out.appendChild(img);
    });
});

/* Drag to reorder existing images */
(function () {
    var list = document.getElementById('lfImages');
    if (list && typeof Sortable !== 'undefined') {
        Sortable.create(list, { animation: 150, ghostClass: 'sortable-ghost', filter: '.lf-img-remove', preventOnFilter: false });
    }
})();
</script>

<?php include 'footer.php'; ?>
