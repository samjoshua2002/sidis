<?php
/*
|--------------------------------------------------------------------------
| Facilities > Lab Facilities
|--------------------------------------------------------------------------
| Sections (title, tag chips, description, image gallery) from
| `lab_facilities` + `lab_facility_images`.
| Managed in Admin > Facilities > Lab Facilities.
*/

include 'header.php';
require_once __DIR__ . '/config.php';

$labSections = [];

try {
    $labSections = $pdo->query("
        SELECT id, title, tags, description
        FROM lab_facilities
        WHERE status = 1
        ORDER BY display_order ASC, id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    if ($labSections) {
        $ids = array_map('intval', array_column($labSections, 'id'));
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $imgStmt = $pdo->prepare("
            SELECT lab_facility_id, image
            FROM lab_facility_images
            WHERE lab_facility_id IN ($in)
            ORDER BY display_order ASC, id ASC
        ");
        $imgStmt->execute($ids);

        $imagesBySection = [];
        foreach ($imgStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $imagesBySection[(int)$row['lab_facility_id']][] = $row['image'];
        }
        foreach ($labSections as &$sec) {
            $sec['images'] = $imagesBySection[(int)$sec['id']] ?? [];
        }
        unset($sec);
    }
} catch (PDOException $e) {
    error_log('Lab facilities fetch error: ' . $e->getMessage());
}

$e = function ($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
};

/* Blank line = new paragraph; single line break kept inside a paragraph */
function labParagraphs($text)
{
    $text = trim(str_replace(["\r\n", "\r"], "\n", (string)$text));
    if ($text === '') return [];
    return array_values(array_filter(array_map('trim', preg_split('/\n\s*\n/', $text)), 'strlen'));
}

function labTags($tags)
{
    return array_values(array_filter(array_map('trim', explode(',', (string)$tags)), 'strlen'));
}
?>

<!-- HERO -->
<section class="hero">
    <img src="images/about-banner.png" class="hero-img" style="height: auto;" alt="Lab Facilities">
    <div class="container">
        <div class="hero-content about-section">
            <h2>Lab facilities</h2>
        </div>
    </div>
</section>

<section class="lab-section">
    <div class="container">

        <?php if (!empty($labSections)): ?>

            <?php foreach ($labSections as $sec): ?>
                <article class="lab-block">
                    <h3><?= $e($sec['title']) ?></h3>

                    <?php $tags = labTags($sec['tags']); ?>
                    <?php if ($tags): ?>
                        <ul class="lab-tags">
                            <?php foreach ($tags as $tag): ?>
                                <li><?= $e($tag) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <?php foreach (labParagraphs($sec['description']) as $para): ?>
                        <p><?= nl2br($e($para)) ?></p>
                    <?php endforeach; ?>

                    <?php
                    $imgs = array_filter($sec['images'], function ($img) {
                        return $img !== '' && is_file(__DIR__ . '/images/facilities/lab/' . basename($img));
                    });
                    ?>
                    <?php if ($imgs): ?>
                        <div class="lab-gallery">
                            <?php foreach ($imgs as $img): ?>
                                <a href="images/facilities/lab/<?= $e(basename($img)) ?>" class="lab-thumb" data-lab-lightbox>
                                    <img src="images/facilities/lab/<?= $e(basename($img)) ?>" alt="<?= $e($sec['title']) ?>" loading="lazy">
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>

        <?php else: ?>

            <div class="lab-empty">
                <i class="fa-solid fa-flask"></i>
                <p>Lab facility details will be published here soon.</p>
            </div>

        <?php endif; ?>

    </div>
</section>

<!-- Simple lightbox -->
<div class="lab-lightbox" id="labLightbox" aria-hidden="true">
    <button type="button" class="lab-lightbox-close" aria-label="Close">&times;</button>
    <img src="" alt="">
</div>

<style>
    .lab-section {
        padding: 40px 0 70px;
    }

    .lab-block {
        padding: 34px 0;
        border-bottom: 1px solid #9ca3af;
    }

    .lab-block:first-child {
        padding-top: 10px;
    }

    .lab-block:last-child {
        border-bottom: 0;
    }

    .lab-block h3 {
        font-family: 'Lato', sans-serif;
        font-size: 22px;
        font-weight: 700;
        color: #184C74;
        margin: 0 0 14px;
    }

    .lab-tags {
        list-style: none;
        padding: 0;
        margin: 0 0 14px;
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .lab-tags li {
        background: #F6E79A;
        color: #1f2937;
        font-family: 'Inter', sans-serif;
        font-size: 13px;
        padding: 4px 10px;
        border-radius: 2px;
    }

    /* Same text style as vision.php (site default: 16px Inter, 1.5, #212529) */
    .lab-block p {
        font-family: 'Inter', sans-serif;
        font-size: 16px;
        line-height: 1.5;
        color: #212529;
        margin: 0 0 10px;
        text-align: justify;
        overflow-wrap: anywhere;
    }

    .lab-gallery {
        display: flex;
        flex-wrap: wrap;
        gap: 14px;
        margin-top: 18px;
    }

    .lab-thumb {
        display: block;
        width: 260px;
        max-width: 100%;
        overflow: hidden;
        border-radius: 2px;
    }

    .lab-thumb img {
        width: 100%;
        aspect-ratio: 4 / 3;
        object-fit: cover;
        display: block;
        transition: transform .3s ease;
    }

    .lab-thumb:hover img {
        transform: scale(1.04);
    }

    .lab-empty {
        text-align: center;
        padding: 50px 20px;
        color: #6B7280;
        font-family: 'Inter', sans-serif;
    }

    .lab-empty i {
        font-size: 34px;
        margin-bottom: 12px;
        display: block;
        color: #9CA3AF;
    }

    .lab-lightbox {
        position: fixed;
        inset: 0;
        z-index: 2000;
        background: rgba(0, 0, 0, .85);
        display: none;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }

    .lab-lightbox.show {
        display: flex;
    }

    .lab-lightbox img {
        max-width: 100%;
        max-height: 90vh;
        border-radius: 4px;
    }

    .lab-lightbox-close {
        position: absolute;
        top: 14px;
        right: 22px;
        background: none;
        border: 0;
        color: #fff;
        font-size: 40px;
        line-height: 1;
        cursor: pointer;
    }

    .hero-content {
        top: 35%;
        background-color: #1F3C44;
        padding: 5px 20px;
    }

    .hero-content h2 {
        color: #fff;
    }

    @media (max-width: 768px) {
        .lab-block {
            padding: 26px 0;
        }

        .lab-gallery {
            gap: 10px;
        }

        .lab-thumb {
            width: calc(50% - 5px);
        }

        .hero-content h2 {
            font-size: 22px;
        }

        .hero-img {
            height: 150px !important;
        }

        .hero-content {
            top: 70% !important;
            left: 0px;
        }
    }
</style>

<script>
(function () {
    var box = document.getElementById('labLightbox');
    var img = box.querySelector('img');

    function close() { box.classList.remove('show'); img.src = ''; }

    document.querySelectorAll('[data-lab-lightbox]').forEach(function (a) {
        a.addEventListener('click', function (ev) {
            ev.preventDefault();
            img.src = a.getAttribute('href');
            img.alt = (a.querySelector('img') || {}).alt || '';
            box.classList.add('show');
        });
    });
    box.addEventListener('click', function (ev) { if (ev.target !== img) close(); });
    document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') close(); });
})();
</script>

<?php include 'footer.php'; ?>
