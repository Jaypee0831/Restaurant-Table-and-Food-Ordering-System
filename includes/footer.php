<footer class="bella-footer" aria-label="Restaurant information and contact links">
    <div class="container">
        <div class="row g-4 align-items-start bella-footer-grid">
            <!-- BRAND & MOTTO -->
            <div class="col-lg-4 col-md-6">
                <div class="bella-footer-brand">
                    <span class="bella-footer-mark"><i class="bi bi-stars" aria-hidden="true"></i></span>
                    <div class="bella-footer-title">Bella Vista</div>
                </div>
                <div class="bella-footer-tagline">Good food. Beautiful moments.</div>
                <p class="bella-footer-description mb-0">
                    A premier farm-to-table dining experience offering thoughtfully prepared heirloom recipes and a scenic ambiance.
                </p>
            </div>

            <!-- LOCATION & HOURS -->
            <div class="col-lg-4 col-md-6">
                <h2 class="bella-footer-heading">Visit Bella Vista</h2>
                <p class="bella-footer-description mb-3">Farm-to-table dining in Malvar, Batangas, Philippines.</p>
                <div class="bella-footer-detail"><i class="bi bi-clock" aria-hidden="true"></i><span>Tuesday–Sunday, 10:00 AM–10:00 PM</span></div>
                <div class="bella-footer-detail"><i class="bi bi-calendar-x" aria-hidden="true"></i><span>Closed Mondays</span></div>
            </div>

            <!-- CONTACT & SOCIAL -->
            <div class="col-lg-4 col-md-12">
                <h2 class="bella-footer-heading">How can we help?</h2>
                <p class="bella-footer-description mb-3">Questions about your visit, booking, or meal?</p>
                <div class="bella-footer-links" aria-label="Restaurant information">
                    <button type="button" class="bella-footer-link" data-bs-toggle="modal" data-bs-target="#bellaStoryModal">Our Story</button>
                    <button type="button" class="bella-footer-link" data-bs-toggle="modal" data-bs-target="#bellaContactModal">Contact</button>
                    <button type="button" class="bella-footer-link" data-bs-toggle="modal" data-bs-target="#bellaPrivacyModal">Privacy</button>
                    <button type="button" class="bella-footer-link" data-bs-toggle="modal" data-bs-target="#bellaFaqModal">FAQs</button>
                </div>
            </div>
        </div>

        <!-- COPYRIGHT -->
        <div class="bella-footer-copy text-center text-md-start d-md-flex justify-content-between align-items-center">
            <div>
                &copy; <?= date('Y') ?> Bella Vista Dining. All rights reserved.
            </div>
            <div class="mt-2 mt-md-0 text-white-50 small">
                Handcrafted with passion for Filipino cuisine.
            </div>
        </div>
    </div>
</footer>

<!-- OUR STORY MODAL -->
<div class="modal fade" id="bellaStoryModal" tabindex="-1" aria-labelledby="bellaStoryModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bella-info-modal">
            <div class="modal-header border-0 pb-0">
                <h5 id="bellaStoryModalTitle" class="modal-title font-serif fw-bold">Our Story</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small text-muted">
                <p>Bella Vista Dining began alongside the Bella Vista estate in 2021, welcoming in-house guests to its dining hall. As more guests discovered its signature dishes and scenic garden views, the dining hall opened as an independent destination restaurant.</p>
                <p class="mb-0">Today, we bring together local Filipino comfort food and continental specialties in a warm, modern setting made for families, couples, and groups.</p>
            </div>
        </div>
    </div>
</div>

<!-- CONTACT MODAL -->
<div class="modal fade" id="bellaContactModal" tabindex="-1" aria-labelledby="bellaContactModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bella-info-modal">
            <div class="modal-header border-0 pb-0">
                <h5 id="bellaContactModalTitle" class="modal-title font-serif fw-bold">Contact Bella Vista Dining</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small text-muted">
                <p class="mb-3">Have a question about group bookings, private VIP events, or dietary accommodations? Reach out to our team:</p>
                <ul class="list-unstyled d-flex flex-column gap-2 mb-0 text-dark">
                    <li><i class="bi bi-clock me-2 text-success"></i><strong>Hours:</strong> Tuesday – Sunday, 10:00 AM – 10:00 PM (Closed Mondays)</li>
                    <li><i class="bi bi-geo-alt me-2 text-success"></i><strong>Location:</strong> Malvar, Batangas, Philippines</li>
                    <li><i class="bi bi-envelope me-2 text-success"></i><strong>Email:</strong> reservations@bellavistadining.ph</li>
                    <li><i class="bi bi-telephone me-2 text-success"></i><strong>Phone:</strong> (+63) 917-123-4567</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<!-- PRIVACY MODAL -->
<div class="modal fade" id="bellaPrivacyModal" tabindex="-1" aria-labelledby="bellaPrivacyModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bella-info-modal">
            <div class="modal-header border-0 pb-0">
                <h5 id="bellaPrivacyModalTitle" class="modal-title font-serif fw-bold">Privacy &amp; Data Protection</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small text-muted">
                <p>Bella Vista Dining collects only the contact and booking details required to confirm your table reservations, prepare your food orders, and verify payment transactions.</p>
                <p class="mb-0">Your account credentials are securely hashed, and personal records are accessible only to you and authorized restaurant personnel.</p>
            </div>
        </div>
    </div>
</div>

<!-- FAQ MODAL -->
<div class="modal fade" id="bellaFaqModal" tabindex="-1" aria-labelledby="bellaFaqModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bella-info-modal">
            <div class="modal-header border-0 pb-0">
                <h5 id="bellaFaqModalTitle" class="modal-title font-serif fw-bold">Frequently Asked Questions</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-3">
                    <strong class="d-block text-dark">What are the table capacities and reservation fees?</strong>
                    <span class="text-muted">Reservations are per room or table. Standard Tables (1–4 guests) have no reservation fee. Family Tables (5–8 guests) have a ₱500 reservation fee and require a ₱1,000 minimum food order upon seating. VIP Function Rooms (up to 20 guests) have a ₱2,500 fee plus ₱300 per guest exceeding 15. “Reserve now, order later” requires a 50% reservation downpayment; pre-ordering adds the full fee to the combined order total.</span>
                </div>
                <div class="mb-3">
                    <strong class="d-block text-dark">Are reservation fees deducted from my food bill?</strong>
                    <span class="text-muted">When you pre-order, the full Family Table or VIP Function Room fee is added to the food, tax, and service fee total. If you order later, a 50% reservation downpayment is required first.</span>
                </div>
                <div class="mb-0">
                    <strong class="d-block text-dark">What is your cancellation policy?</strong>
                    <span class="text-muted">Submit cancellation requests at least 2 hours before your reservation. VIP and Family reservation fees are non-refundable for same-day cancellations. Requests are subject to staff review.</span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- FLOATING AI CHATBOT WIDGET -->
<?php include __DIR__ . "/chatbot.php"; ?>

<!-- BACKGROUND MUSIC PLAYER -->
<audio id="bellaBgm" loop preload="metadata">
    <source src="/Restaurant%20Management%20%26%20Table%20Reservation/assets/audio/bgm.mp3" type="audio/mpeg">
</audio>
<button type="button"
        id="bgmToggleBtn"
        class="bella-bgm-toggle"
        aria-label="Play background music"
        aria-pressed="false"
        aria-controls="bellaBgm"
        title="Play background music">
    <i class="bi bi-volume-mute-fill" id="bgmIcon" aria-hidden="true"></i>
    <span class="small fw-semibold d-none d-sm-inline" id="bgmLabel">Music Off</span>
</button>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const audio = document.getElementById('bellaBgm');
    const btn = document.getElementById('bgmToggleBtn');
    if (!audio || !btn) return;

    // Inside player.php shell, the top frame already handles gapless audio & button
    if (window.self !== window.top) {
        btn.classList.add('d-none');
        return;
    }

    const playerUrl = '/Restaurant%20Management%20%26%20Table%20Reservation/player.php?go='
        + encodeURIComponent(window.location.pathname + window.location.search);

    if (localStorage.getItem('bella_bgm') === 'on') {
        window.location.replace(playerUrl);
        return;
    }

    btn.addEventListener('click', () => {
        localStorage.setItem('bella_bgm', 'on');
        window.location.href = playerUrl;
    });
});
</script>

</body>
</html>
