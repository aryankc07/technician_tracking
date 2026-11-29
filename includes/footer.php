</main>
<footer class="site-footer">
    <div class="container py-4">
        <div class="site-footer-content">
            <div class="site-footer-brand">
                <p class="mb-1">&copy; <?= date('Y') ?> Technician Management System</p>
                <p class="mb-0">Local service, made easier.</p>
            </div>
            <section class="site-footer-support" aria-labelledby="footer-support-title">
                <h2 class="site-footer-support-title" id="footer-support-title">Supporter help</h2>
                <p class="mb-2">For emergency assistance or feedback, contact the administrator:</p>
                <dl class="site-footer-contact-list mb-0">
                    <div>
                        <dt>Telephone</dt>
                        <dd><a href="tel:<?= e('011256545') ?>">011256545</a></dd>
                    </div>
                    <div>
                        <dt>Email</dt>
                        <dd><a href="mailto:<?= e('supportcrewtechnician@gmail.com') ?>">supportcrewtechnician@gmail.com</a></dd>
                    </div>
                </dl>
            </section>
        </div>
    </div>
</footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if (!empty($includeLeafletAssets)): ?>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
            integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin="" defer></script>
<?php endif; ?>
<?php if (!empty($includeChartJs)): ?>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js" defer></script>
<?php endif; ?>
<?php if (isset($pageScript) && is_string($pageScript)): ?>
    <script src="<?= e(APP_BASE_URL . $pageScript) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($_SESSION['user_id'])): ?>
    <script src="<?= e(APP_BASE_URL) ?>/assets/js/notifications.js" defer></script>
<?php endif; ?>
</body>
</html>
