<?php
/*
|--------------------------------------------------------------------------
| Admin > Facilities > Lab Facilities (list, drag & drop order, delete)
|--------------------------------------------------------------------------
| Each item is one section on the Lab Facilities page:
| title, tag chips, description and any number of images.
*/

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/account_helpers.php';   // CSRF + chunked Base64 helpers

const LAB_IMG_DIR = __DIR__ . '/../images/facilities/lab/';


/*
|--------------------------------------------------------------------------
| AJAX: save drag & drop order (integer ids only)
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reorder') {
    header('Content-Type: application/json; charset=utf-8');

    if (!accountCsrfValid()) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Session expired. Please reload.']);
        exit;
    }

    $ids = $_POST['ids'] ?? [];
    if (!is_array($ids) || !$ids || count($ids) > 500) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'No items.']);
        exit;
    }
    foreach ($ids as $id) {
        if (!ctype_digit((string)$id)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid id.']);
            exit;
        }
    }

    try {
        $pdo->beginTransaction();
        $upd = $pdo->prepare("UPDATE lab_facilities SET display_order = ? WHERE id = ?");
        foreach (array_values($ids) as $i => $id) {
            $upd->execute([$i + 1, (int)$id]);
        }
        $pdo->commit();
        echo json_encode(['ok' => true]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Lab facility reorder error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Unable to save the order.']);
    }
    exit;
}


/*
|--------------------------------------------------------------------------
| Delete (section + its image files)
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $id = $_POST['id'] ?? '';
    if (!accountCsrfValid() || !ctype_digit((string)$id)) {
        header('Location: lab_facilities.php?success=delete_error');
        exit;
    }
    try {
        $stmt = $pdo->prepare("SELECT image FROM lab_facility_images WHERE lab_facility_id = ?");
        $stmt->execute([(int)$id]);
        $files = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM lab_facility_images WHERE lab_facility_id = ?")->execute([(int)$id]);
        $pdo->prepare("DELETE FROM lab_facilities WHERE id = ?")->execute([(int)$id]);
        $pdo->commit();

        // remove files no other row still uses
        $chk = $pdo->prepare("SELECT COUNT(*) FROM lab_facility_images WHERE image = ?");
        foreach ($files as $f) {
            $f = basename((string)$f);
            if ($f === '') continue;
            $chk->execute([$f]);
            if ((int)$chk->fetchColumn() === 0 && is_file(LAB_IMG_DIR . $f)) {
                @unlink(LAB_IMG_DIR . $f);
            }
        }
        header('Location: lab_facilities.php?success=deleted');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Lab facility delete error: ' . $e->getMessage());
        header('Location: lab_facilities.php?success=delete_error');
    }
    exit;
}


/*
|--------------------------------------------------------------------------
| List
|--------------------------------------------------------------------------
*/
$items = [];
$imagesBySection = [];
try {
    $items = $pdo->query("
        SELECT id, title, tags, description, status
        FROM lab_facilities
        ORDER BY display_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $rows = $pdo->query("
        SELECT lab_facility_id, image
        FROM lab_facility_images
        ORDER BY display_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $imagesBySection[(int)$r['lab_facility_id']][] = $r['image'];
    }
} catch (PDOException $e) {
    error_log('Lab facility list error: ' . $e->getMessage());
}

$csrf = accountCsrfToken();
$h = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

include 'header.php';
?>

<style>
    .lf-list { display: flex; flex-direction: column; gap: 12px; }

    .lf-item {
        display: flex;
        align-items: center;
        gap: 16px;
        background: #fff;
        border: 1px solid #e5eaf0;
        border-radius: 14px;
        padding: 12px 16px 12px 10px;
    }

    .lf-item:hover { border-color: #cfdbe7; }

    .lf-handle {
        cursor: grab;
        color: #94a3b8;
        padding: 8px 6px;
        border-radius: 6px;
    }

    .lf-handle:hover { color: #184C74; background: #f1f5f9; }

    .lf-thumbs {
        display: flex;
        flex-shrink: 0;
        width: 132px;
    }

    .lf-thumbs img,
    .lf-thumbs .lf-noimg {
        width: 64px;
        height: 64px;
        border-radius: 8px;
        object-fit: cover;
        border: 2px solid #fff;
        background: #eef3f8;
    }

    .lf-thumbs img + img { margin-left: -24px; }

    .lf-noimg {
        display: flex;
        align-items: center;
        justify-content: center;
        color: #94a3b8;
        font-size: 20px;
    }

    .lf-body { flex: 1; min-width: 0; }
    .lf-body strong { display: block; color: #184C74; font-size: 15px; }

    .lf-body p {
        margin: 4px 0 0;
        font-size: 13px;
        color: #64748b;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }

    .lf-tags { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; }
    .lf-tags span { background: #F6E79A; color: #1f2937; font-size: 11px; padding: 2px 8px; border-radius: 3px; }

    .lf-meta { font-size: 12px; color: #94a3b8; white-space: nowrap; }

    .lf-badge { font-size: 11px; font-weight: 700; padding: 3px 9px; border-radius: 999px; white-space: nowrap; }
    .lf-on  { background: #dcfce7; color: #166534; }
    .lf-off { background: #f1f5f9; color: #64748b; }

    .lf-hint {
        display: flex;
        gap: 8px;
        align-items: center;
        font-size: 13px;
        color: #64748b;
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        border-radius: 8px;
        padding: 9px 14px;
        margin-bottom: 14px;
    }

    .sortable-ghost { opacity: .35; }
    .sortable-chosen { background: #FFF8D6 !important; }

    .lf-toast {
        position: fixed;
        right: 24px;
        bottom: 24px;
        z-index: 9999;
        padding: 11px 18px;
        border-radius: 8px;
        color: #fff;
        font-size: 14px;
        opacity: 0;
        transform: translateY(10px);
        transition: all .25s ease;
        pointer-events: none;
    }

    .lf-toast.show { opacity: 1; transform: none; }
    .lf-toast.ok { background: #166534; }
    .lf-toast.err { background: #b91c1c; }

    @media (max-width: 700px) {
        .lf-item { flex-wrap: wrap; }
    }
</style>

<div class="dashboard-content">

    <div class="page-header">
        <div>
            <h2>Lab Facilities</h2>
            <p>Sections shown on the Facilities &gt; Lab Facilities page.</p>
        </div>
        <div>
            <a href="lab_facility_edit.php" class="btn-add">+ Add Section</a>
        </div>
    </div>

    <?php $s = $_GET['success'] ?? ''; ?>
    <?php if ($s === 'added'): ?><div class="alert alert-success">Section added successfully.</div>
    <?php elseif ($s === 'updated'): ?><div class="alert alert-success">Section updated successfully.</div>
    <?php elseif ($s === 'deleted'): ?><div class="alert alert-success">Section deleted successfully.</div>
    <?php elseif ($s === 'delete_error'): ?><div class="alert alert-danger">Unable to delete. Please try again.</div>
    <?php endif; ?>

    <div class="dashboard-card">
        <div class="card-header">
            <div>
                <h3>Sections (<?= count($items) ?>)</h3>
                <p>Shown on the website in this order. Only Active sections are shown.</p>
            </div>
        </div>

        <?php if (!empty($items)): ?>
            <div class="lf-hint"><i class="fas fa-grip-vertical"></i> Drag the handle to change the order. It is saved automatically.</div>

            <div class="lf-list" id="lfList">
                <?php foreach ($items as $it): ?>
                    <?php
                    $imgs = array_values(array_filter($imagesBySection[(int)$it['id']] ?? [], function ($f) {
                        return is_file(LAB_IMG_DIR . basename($f));
                    }));
                    $tags = array_filter(array_map('trim', explode(',', (string)$it['tags'])), 'strlen');
                    ?>
                    <div class="lf-item" data-id="<?= (int)$it['id'] ?>">
                        <span class="lf-handle" title="Drag to reorder"><i class="fas fa-grip-vertical"></i></span>

                        <div class="lf-thumbs">
                            <?php if ($imgs): ?>
                                <?php foreach (array_slice($imgs, 0, 3) as $img): ?>
                                    <img src="../images/facilities/lab/<?= $h(basename($img)) ?>" alt="">
                                <?php endforeach; ?>
                            <?php else: ?>
                                <span class="lf-noimg"><i class="fas fa-flask"></i></span>
                            <?php endif; ?>
                        </div>

                        <div class="lf-body">
                            <strong><?= $h($it['title']) ?></strong>
                            <?php if ($tags): ?>
                                <div class="lf-tags">
                                    <?php foreach ($tags as $t): ?><span><?= $h($t) ?></span><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <p><?= $h($it['description']) ?></p>
                        </div>

                        <span class="lf-meta"><i class="far fa-image"></i> <?= count($imgs) ?></span>

                        <span class="lf-badge <?= (int)$it['status'] === 1 ? 'lf-on' : 'lf-off' ?>"><?= (int)$it['status'] === 1 ? 'Active' : 'Inactive' ?></span>

                        <div class="table-actions">
                            <a href="lab_facility_edit.php?id=<?= (int)$it['id'] ?>" class="btn-edit">Edit</a>
                            <button type="button" class="btn-delete"
                                onclick="openDeleteModal(<?= (int)$it['id'] ?>, <?= $h(json_encode($it['title'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>)">Delete</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="table-empty">
                <p>No sections added yet.</p>
                <a href="lab_facility_edit.php" class="btn-add">+ Add Section</a>
            </div>
        <?php endif; ?>
    </div>

</div>


<!-- DELETE MODAL -->
<div id="deleteModal" class="delete-modal">
    <div class="delete-modal-content">
        <div class="delete-modal-icon">!</div>
        <h3>Delete Section?</h3>
        <p>Are you sure you want to delete <strong id="deleteName"></strong> and all its images?</p>
        <p class="delete-warning">This action cannot be undone.</p>
        <form method="POST" action="lab_facilities.php">
            <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" id="deleteId" value="">
            <div class="delete-modal-actions">
                <button type="button" class="btn-cancel" onclick="closeDeleteModal()">Cancel</button>
                <button type="submit" class="btn-confirm-delete">Yes, Delete</button>
            </div>
        </form>
    </div>
</div>

<div id="lfToast" class="lf-toast"></div>

<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<script>
function openDeleteModal(id, name) {
    document.getElementById('deleteId').value = id;
    document.getElementById('deleteName').textContent = name;
    document.getElementById('deleteModal').classList.add('show');
}
function closeDeleteModal() { document.getElementById('deleteModal').classList.remove('show'); }
document.getElementById('deleteModal').addEventListener('click', function (e) { if (e.target === this) closeDeleteModal(); });
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDeleteModal(); });

function lfToast(msg, ok) {
    var t = document.getElementById('lfToast');
    t.textContent = msg;
    t.className = 'lf-toast show ' + (ok ? 'ok' : 'err');
    clearTimeout(lfToast.timer);
    lfToast.timer = setTimeout(function () { t.classList.remove('show'); }, 2200);
}

(function () {
    var list = document.getElementById('lfList');
    if (!list || typeof Sortable === 'undefined') return;

    Sortable.create(list, {
        handle: '.lf-handle',
        animation: 150,
        ghostClass: 'sortable-ghost',
        chosenClass: 'sortable-chosen',
        onEnd: function (evt) {
            if (evt.oldIndex === evt.newIndex) return;
            var body = new URLSearchParams();
            body.append('action', 'reorder');
            body.append('csrf', <?= json_encode($csrf) ?>);
            list.querySelectorAll('.lf-item').forEach(function (el) { body.append('ids[]', el.dataset.id); });

            fetch('lab_facilities.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString(),
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                .then(function (d) {
                    if (d && d.ok) lfToast('Order saved', true);
                    else { lfToast((d && d.error) || 'Unable to save the order', false); setTimeout(function () { location.reload(); }, 1500); }
                })
                .catch(function () { lfToast('Network error - order not saved', false); setTimeout(function () { location.reload(); }, 1500); });
        }
    });
})();
</script>

<?php include 'footer.php'; ?>
