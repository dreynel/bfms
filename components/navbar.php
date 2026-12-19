<?php
// includes/navbar.php - Top Navigation Bar
require_once __DIR__ . '/../config/app.php';

$user = auth_user();
$role = $user['role'] ?? 'guest';
$sitioId = $user['assigned_sitio_id'] ?? null;
?>

<header class="top-navbar d-flex align-items-center justify-content-between">
    <!-- Left: Mobile Toggle & Barangay Info -->
    <div class="d-flex align-items-center gap-2 overflow-hidden">
        <button class="btn btn-outline-secondary btn-sm me-1 d-lg-none" id="sidebarToggleBtn" type="button" aria-label="Toggle navigation">
            <i class="bi bi-list fs-5"></i>
        </button>

        <a href="<?= url('dashboard') ?>" class="d-flex align-items-center gap-2 text-decoration-none overflow-hidden">
            <?= render_barangay_logo(34, 'border border-success-subtle') ?>
            <div class="d-none d-sm-block overflow-hidden">
                <div class="fw-bold text-dark lh-sm text-truncate" style="font-size: 0.82rem; max-width: 460px;" title="<?= htmlspecialchars(APP_SYSTEM_TITLE) ?>">
                    <?= htmlspecialchars(APP_SYSTEM_TITLE) ?>
                </div>
                <div class="text-muted text-truncate" style="font-size: 0.7rem;">
                    <i class="bi bi-geo-alt-fill text-success me-1"></i><?= BRGY_NAME ?> &bull; <?= BRGY_SUBTITLE ?>
                </div>
            </div>
        </a>
    </div>

    <!-- Right: Actions & User Dropdown -->
    <div class="d-flex align-items-center gap-2">
        <?php if ($role === 'bhw'): ?>
            <a href="<?= url('bhw/offline') ?>" id="bhwNavbarSyncPill" class="btn btn-sm btn-outline-success d-inline-flex align-items-center gap-1 rounded-pill px-2 py-1" title="BHW Offline Field Collection & Sync Status">
                <span class="rounded-circle bg-success d-inline-block" id="bhwNetDot" style="width:8px;height:8px;"></span>
                <span class="small fw-semibold d-none d-md-inline" id="bhwNetLabel">Online</span>
                <span class="badge bg-warning text-dark rounded-pill d-none" id="bhwNavbarPendingCount">0</span>
            </a>
        <?php endif; ?>

        <a href="<?= url() ?>" target="_blank" class="btn btn-sm btn-outline-success d-none d-xl-inline-flex align-items-center" title="Open Public Resident Portal">
            <i class="bi bi-box-arrow-up-right me-1"></i> Public Portal
        </a>

        <?php if ($role === 'bhw' && $sitioId && isset(SITIOS_LIST[$sitioId])): ?>
            <span class="badge bg-danger-subtle text-danger border border-danger px-2 py-1 small d-none d-md-inline-block">
                <i class="bi bi-heart-pulse-fill me-1"></i> BHW &bull; <?= htmlspecialchars(SITIOS_LIST[$sitioId]) ?>
            </span>
        <?php endif; ?>

        <!-- User Dropdown -->
        <div class="dropdown">
            <button class="btn btn-sm btn-light border dropdown-toggle d-flex align-items-center gap-2 py-1 px-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <div class="rounded-circle bg-success text-white d-flex align-items-center justify-content-center" style="width: 28px; height: 28px; font-size: 0.8rem; font-weight: bold;">
                    <?= strtoupper(substr($user['full_name'] ?? 'U', 0, 1)) ?>
                </div>
                <span class="d-none d-md-inline small fw-semibold"><?= htmlspecialchars($user['full_name'] ?? 'User') ?></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <li class="dropdown-header">
                    <div class="fw-bold"><?= htmlspecialchars($user['full_name'] ?? '') ?></div>
                    <div class="small text-muted"><?= htmlspecialchars($user['email'] ?? '') ?></div>
                    <div class="badge bg-secondary-subtle text-secondary mt-1"><?= ucfirst($role) ?></div>
                </li>
                <li><hr class="dropdown-divider"></li>
                <?php if ($role === 'resident'): ?>
                    <li><a class="dropdown-item" href="<?= url('residents/my_profile') ?>"><i class="bi bi-person me-2"></i>My Profile</a></li>
                <?php endif; ?>
                <li><hr class="dropdown-divider"></li>
                <li><a class="dropdown-item text-danger" href="<?= url('auth/logout') ?>"><i class="bi bi-box-arrow-right me-2"></i>Sign Out</a></li>
            </ul>
        </div>
    </div>
</header>

