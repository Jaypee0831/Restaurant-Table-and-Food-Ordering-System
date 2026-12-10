<?php
require_once __DIR__ . "/includes/functions.php";

$pageTitle = "Our Story";
$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
$pageStylesheet = $base . "/assets/css/about.css?v=" . (@filemtime(__DIR__ . "/assets/css/about.css") ?: 1);
$reserveUrl = isLoggedIn() ? "$base/customer/reservation.php" : "$base/auth/register.php?msg=account_required&redirect=reservation";
include __DIR__ . "/includes/header.php";
?>

<main class="bella-about-page">
    <section class="bella-about-hero">
        <div class="bella-about-hero-image" role="img" aria-label="A warm dining experience at Bella Vista Dining"></div>
        <div class="container bella-about-hero-content">
            <span class="bella-about-eyebrow"><i class="bi bi-flower1" aria-hidden="true"></i> Rooted in place, made for sharing</span>
            <h1>A little escape.<br><em>A lot of heart.</em></h1>
            <p class="bella-about-hero-copy">Farm-to-table dining inspired by Filipino comfort, continental favorites, and the beauty of gathering around one table.</p>
            <a class="btn btn-bella-gold rounded-pill px-4 py-3" href="<?= $reserveUrl ?>">
                Find your table <i class="bi bi-arrow-up-right ms-2" aria-hidden="true"></i>
            </a>
        </div>
        <div class="bella-about-hero-caption"><span>EST. 2021</span><span>Malvar, Batangas</span></div>
    </section>

    <section class="bella-about-intro container py-5 py-lg-6">
        <div class="row g-4 g-lg-5 align-items-center">
            <div class="col-lg-5">
                <span class="bella-about-label">THE BELLA VISTA EXPERIENCE</span>
                <h2>Good food belongs<br>to good company.</h2>
            </div>
            <div class="col-lg-7">
                <p class="bella-about-lead">Bella Vista Dining is a premier farm-to-table restaurant with a cozy, ambient, and modern feel.</p>
                <p class="bella-about-copy mb-0">Our kitchen brings together local Filipino comfort food and continental specialties, thoughtfully prepared for families, couples, and groups. Come for a relaxed meal, a special occasion, or simply a delightful escape with scenic garden views.</p>
            </div>
        </div>
    </section>

    <section class="bella-about-story py-5 py-lg-6">
        <div class="container">
            <div class="row g-4 g-lg-5 align-items-center">
                <div class="col-lg-6 order-lg-2">
                    <div class="bella-about-story-image">
                        <img src="<?= $base ?>/assets/images/foods/main.jpeg" alt="A taste of Bella Vista Dining" loading="lazy">
                        <span class="bella-about-image-note"><i class="bi bi-sun" aria-hidden="true"></i> Gather, slow down, enjoy</span>
                    </div>
                </div>
                <div class="col-lg-6 order-lg-1">
                    <span class="bella-about-label">OUR STORY</span>
                    <h2>From estate dining<br>to a place of its own.</h2>
                    <p class="bella-about-copy">Bella Vista Dining began alongside the Bella Vista estate in 2021, welcoming in-house guests to the dining hall. Guests soon shared their love for its signature dishes and scenic garden views.</p>
                    <p class="bella-about-copy mb-0">In response to that public demand, the dining hall opened its doors as an independent destination restaurant. Today, Bella Vista continues to bring together exquisite food, an inviting atmosphere, and exceptional customer service.</p>
                    <div class="bella-about-year"><strong>2021</strong><span>Where our story began</span></div>
                </div>
            </div>
        </div>
    </section>

    <section class="bella-about-values container py-5 py-lg-6">
        <div class="text-center mb-4 mb-lg-5">
            <span class="bella-about-label">MADE FOR EVERY OCCASION</span>
            <h2>Make room for a good moment.</h2>
        </div>
        <div class="row g-3 g-lg-4">
            <div class="col-md-4"><article class="bella-about-value-card"><span><i class="bi bi-basket2" aria-hidden="true"></i></span><h3>Farm to table</h3><p>Thoughtful dining shaped by fresh ingredients and a love of good food.</p></article></div>
            <div class="col-md-4"><article class="bella-about-value-card"><span><i class="bi bi-heart" aria-hidden="true"></i></span><h3>Filipino comfort</h3><p>Familiar local favorites meet continental specialties in one welcoming menu.</p></article></div>
            <div class="col-md-4"><article class="bella-about-value-card"><span><i class="bi bi-people" aria-hidden="true"></i></span><h3>Room to gather</h3><p>A cozy, modern setting for couples, families, and groups of friends.</p></article></div>
        </div>
    </section>

    <section class="bella-about-cta">
        <div class="container d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
            <div><span class="bella-about-label">YOUR TABLE IS WAITING</span><h2 class="mb-0">Come make a memory with us.</h2></div>
            <a href="<?= $reserveUrl ?>" class="btn btn-bella-primary rounded-pill px-4 py-3">Reserve your table <i class="bi bi-arrow-right ms-2" aria-hidden="true"></i></a>
        </div>
    </section>
</main>



<?php include __DIR__ . "/includes/footer.php"; ?>
