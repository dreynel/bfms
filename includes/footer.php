<?php
// includes/footer.php - Global footer
if (defined('BFMS_FOOTER_LOADED')) {
    return;
}
define('BFMS_FOOTER_LOADED', true);
?>
            </div>
        </main>

        <footer class="mt-auto py-3 px-4 bg-white border-top text-center text-md-start d-flex flex-column flex-md-row justify-content-between align-items-center small text-muted footer-content gap-2">
            <div class="d-flex align-items-center gap-2">
                <?= render_barangay_logo(24, 'border border-success-subtle') ?>
                <span>&copy; <?= date('Y') ?> <strong><?= htmlspecialchars(APP_SYSTEM_TITLE) ?></strong></span>
            </div>
            <div class="mt-1 mt-md-0">
                <span class="badge bg-light text-secondary border"><?= BRGY_NAME ?>, <?= BRGY_SUBTITLE ?></span>
            </div>
        </footer>
    </div>
</div>

<!-- Bootstrap 5.3 Bundle with Popper -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<!-- Main App JS -->
<script src="<?= asset('js/main.js') ?>"></script>
</body>
</html>

