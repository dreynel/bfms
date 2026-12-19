<?php
// includes/sidebar.php - Dynamic Navigation Sidebar
require_once __DIR__ . '/../config/app.php';

$user = auth_user();
$role = $user['role'] ?? 'resident';
$sitioId = $user['assigned_sitio_id'] ?? null;

// Calculate pending approvals count for badge
$pendingCount = 0;
try {
    $db = getDB();
    if (in_array($role, ['captain', 'secretary'])) {
        $stmt = $db->query("SELECT COUNT(*) FROM residents WHERE status = 'pending'");
        $pendingCount = (int)$stmt->fetchColumn();
    }
} catch (Exception $e) {
    $pendingCount = 0;
}

$currentPage = $_GET['page'] ?? 'dashboard';
if (!function_exists('isPageActive')) {
    function isPageActive(...$pages) {
        global $currentPage;
        foreach ($pages as $p) {
            if ($currentPage === $p || str_starts_with($currentPage, $p . '/')) {
                return 'active';
            }
        }
        return '';
    }
}
?>

<aside class="sidebar d-flex flex-column" id="appSidebar">
    <!-- Brand Box -->
    <div class="brand-box d-flex align-items-center justify-content-between">
        <a href="<?= url('dashboard') ?>" class="text-decoration-none text-white d-flex align-items-center gap-2 overflow-hidden">
            <?= render_barangay_logo(42, 'border border-2 border-success-subtle') ?>
            <div class="overflow-hidden">
                <div class="fw-bold fs-6 lh-1 text-truncate">P.D. MONFORT NORTH</div>
                <small class="text-emerald-400 text-white-50 d-block text-truncate" style="font-size: 0.66rem; letter-spacing: 0.03em;" title="<?= htmlspecialchars(APP_SYSTEM_TITLE) ?>">Smart Barangay Profiling</small>
            </div>
        </a>
        <button class="btn btn-sm btn-outline-light d-lg-none" id="sidebarCloseBtn">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>

    <!-- Assigned Sitio Badge for BHWs -->
    <?php if ($role === 'bhw' && $sitioId && isset(SITIOS_LIST[$sitioId])): ?>
        <div class="mx-3 mt-3 p-2 rounded bg-success bg-opacity-25 border border-success border-opacity-50">
            <div class="text-warning small fw-bold"><i class="bi bi-geo-alt-fill me-1"></i>ASSIGNED SITIO (BHW)</div>
            <div class="text-white small fw-semibold text-truncate"><?= htmlspecialchars(SITIOS_LIST[$sitioId]) ?></div>
        </div>
    <?php endif; ?>

    <!-- Navigation Links -->
    <nav class="flex-grow-1 overflow-y-auto py-3">
        <div class="nav-heading">Main Navigation</div>

        <a href="<?= url('dashboard') ?>" class="nav-link <?= ($currentPage === 'dashboard') ? 'active' : '' ?>">
            <i class="bi bi-grid-1x2-fill"></i>
            <span>Dashboard</span>
        </a>

        <!-- CENTRALIZED APPROVALS HUB (Captain & Secretary) -->
        <?php if (in_array($role, ['captain', 'secretary'])): ?>
            <?php 
                $pendingApprovalsBadge = get_pending_approvals_count_for_role($role); 
            ?>
            <a href="<?= url('approvals') ?>" class="nav-link <?= (in_array($currentPage, ['approvals', 'approvals/list', 'residents/approvals'])) ? 'active' : '' ?> position-relative">
                <i class="bi bi-shield-check text-warning"></i>
                <span>Approvals Hub</span>
                <?php if ($pendingApprovalsBadge > 0): ?>
                    <span class="badge bg-danger rounded-pill ms-auto animate-pulse"><?= $pendingApprovalsBadge ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>

        <!-- CAPTAIN / ADMIN REPORTS (Ayuda, Programs, Residents, Issued Certificates) -->
        <?php if ($role === 'captain'): ?>
            <div class="nav-heading">Reports & Records</div>

            <a href="<?= url('reports/distribution') ?>" class="nav-link <?= (in_array($currentPage, ['reports/distribution', 'reports/distribution_report', 'reports/print'])) ? 'active' : '' ?>">
                <i class="bi bi-file-earmark-spreadsheet-fill text-success"></i>
                <span>Ayuda Distribution</span>
            </a>

            <a href="<?= url('social_services') ?>" class="nav-link <?= (in_array($currentPage, ['social_services', 'social_services/index', 'social_services/view', 'social_services/edit'])) ? 'active' : '' ?>">
                <i class="bi bi-box2-heart-fill text-danger"></i>
                <span>Assistance Programs</span>
            </a>

            <a href="<?= url('social_services/released') ?>" class="nav-link <?= ($currentPage === 'social_services/released') ? 'active' : '' ?>">
                <i class="bi bi-check2-square text-info"></i>
                <span>Released Assistance</span>
            </a>

            <a href="<?= url('maintenance') ?>" class="nav-link <?= (str_starts_with($currentPage, 'maintenance')) ? 'active' : '' ?>">
                <i class="bi bi-gear-fill text-warning"></i>
                <span>Category Maintenance</span>
            </a>

            <a href="<?= url('officials') ?>" class="nav-link <?= in_array($currentPage, ['officials', 'users']) ? 'active' : '' ?>">
                <i class="bi bi-person-badge-fill text-info"></i>
                <span>Officials &amp; Users</span>
            </a>

            <a href="<?= url('residents') ?>" class="nav-link <?= (in_array($currentPage, ['residents', 'residents/index', 'residents/view'])) ? 'active' : '' ?>">
                <i class="bi bi-people-fill text-primary"></i>
                <span>Resident Masterlist</span>
            </a>
        <?php endif; ?>

        <!-- RESIDENT PROFILING (BHW Only) -->
        <?php if ($role === 'bhw'): ?>
            <div class="nav-heading">Resident & Household Profiling</div>

            <a href="<?= url('bhw/offline') ?>" class="nav-link <?= ($currentPage === 'bhw/offline') ? 'active' : '' ?> position-relative">
                <i class="bi bi-wifi-off text-warning"></i>
                <span>Offline Field Collect</span>
                <span class="badge bg-warning text-dark rounded-pill ms-auto d-none" id="sidebarOfflinePendingBadge">0</span>
            </a>

            <a href="<?= url('residents') ?>" class="nav-link <?= (in_array($currentPage, ['residents', 'residents/index', 'residents/view', 'residents/edit'])) ? 'active' : '' ?>">
                <i class="bi bi-people-fill"></i>
                <span>My Sitio Residents</span>
            </a>

            <a href="<?= url('households') ?>" class="nav-link <?= (in_array($currentPage, ['households', 'households/list', 'households/view', 'households/edit', 'households/add'])) ? 'active' : '' ?>">
                <i class="bi bi-houses-fill text-warning"></i>
                <span>Households & BHW Docs</span>
            </a>

            <a href="<?= url('residents/add') ?>" class="nav-link <?= ($currentPage === 'residents/add') ? 'active' : '' ?>">
                <i class="bi bi-person-plus-fill"></i>
                <span>Register Resident</span>
            </a>

            <a href="<?= url('reports/demographic') ?>" class="nav-link <?= (in_array($currentPage, ['reports/demographic', 'reports/demographic_report'])) ? 'active' : '' ?>">
                <i class="bi bi-pie-chart-fill"></i>
                <span>Vulnerability Profiling</span>
            </a>
        <?php endif; ?>

        <!-- RESIDENT REGISTRY (Secretary Only - Masterlist View) -->
        <?php if ($role === 'secretary'): ?>
            <div class="nav-heading">Registry & Records</div>
            <a href="<?= url('residents') ?>" class="nav-link <?= (in_array($currentPage, ['residents', 'residents/index', 'residents/view'])) ? 'active' : '' ?>">
                <i class="bi bi-people-fill text-primary"></i>
                <span>Resident Masterlist</span>
            </a>
        <?php endif; ?>

        <!-- SOCIAL SERVICES & AYUDA (Secretary Only) -->
        <?php if ($role === 'secretary'): ?>
            <div class="nav-heading">Social Welfare & Aid</div>
            <a href="<?= url('social_services') ?>" class="nav-link <?= (in_array($currentPage, ['social_services', 'social_services/index', 'social_services/create', 'social_services/edit', 'social_services/view'])) ? 'active' : '' ?>">
                <i class="bi bi-box2-heart-fill text-danger"></i>
                <span>Assistance Programs</span>
            </a>
            <a href="<?= url('social_services/released') ?>" class="nav-link <?= ($currentPage === 'social_services/released') ? 'active' : '' ?>">
                <i class="bi bi-check2-square text-info"></i>
                <span>Released Assistance</span>
            </a>
        <?php endif; ?>

        <!-- TREASURY & AYUDA DISTRIBUTION (Treasurer Only) -->
        <?php if ($role === 'treasurer'): ?>
            <div class="nav-heading">Treasury & Ayuda</div>

            <a href="<?= url('social_services/distribute') ?>" class="nav-link <?= ($currentPage === 'social_services/distribute') ? 'active' : '' ?>">
                <i class="bi bi-hand-index-thumb-fill text-info"></i>
                <span>Ayuda Distribution Desk</span>
            </a>

            <a href="<?= url('social_services/released') ?>" class="nav-link <?= ($currentPage === 'social_services/released') ? 'active' : '' ?>">
                <i class="bi bi-check2-square text-warning"></i>
                <span>Released Assistance</span>
            </a>

            <a href="<?= url('reports/distribution') ?>" class="nav-link <?= (in_array($currentPage, ['reports/distribution', 'reports/print'])) ? 'active' : '' ?>">
                <i class="bi bi-file-earmark-spreadsheet-fill text-success"></i>
                <span>Reports of Distribution</span>
            </a>
        <?php endif; ?>

        <!-- 7 SITIOS MANAGEMENT (Secretary Only) -->
        <?php if ($role === 'secretary'): ?>
            <div class="nav-heading">Territory & Sitios</div>

            <a href="<?= url('sitios') ?>" class="nav-link <?= ($currentPage === 'sitios') ? 'active' : '' ?>">
                <i class="bi bi-geo-alt-fill text-success"></i>
                <span>7 Sitios Directory</span>
            </a>
        <?php endif; ?>

        <!-- ADMINISTRATION (Secretary Only) -->
        <?php if ($role === 'secretary'): ?>
            <div class="nav-heading">Administration</div>

            <a href="<?= url('officials') ?>" class="nav-link <?= in_array($currentPage, ['officials', 'users']) ? 'active' : '' ?>">
                <i class="bi bi-person-badge-fill"></i>
                <span>Officials &amp; Users</span>
            </a>

            <a href="<?= url('maintenance') ?>" class="nav-link <?= (str_starts_with($currentPage, 'maintenance')) ? 'active' : '' ?>">
                <i class="bi bi-gear-fill text-warning"></i>
                <span>Category Maintenance</span>
            </a>

            <a href="<?= url('reports/profiling') ?>" class="nav-link <?= (in_array($currentPage, ['reports/profiling', 'reports/profiling_summary'])) ? 'active' : '' ?>">
                <i class="bi bi-printer-fill"></i>
                <span>Official Reports</span>
            </a>
        <?php endif; ?>

        <!-- RESIDENT PORTAL LINKS -->
        <?php if ($role === 'resident'): ?>
            <div class="nav-heading">My Account</div>

            <a href="<?= url('residents/my_profile') ?>" class="nav-link <?= ($currentPage === 'residents/my_profile') ? 'active' : '' ?>">
                <i class="bi bi-person-vcard-fill"></i>
                <span>My Resident ID</span>
            </a>
        <?php endif; ?>
    </nav>

    <!-- User Mini Profile Footer -->
    <div class="sidebar-user-footer">
        <div class="sidebar-user-avatar">
            <?= strtoupper(substr($user['full_name'] ?? 'User', 0, 1)) ?>
        </div>
        <div class="sidebar-user-meta">
            <div class="text-white small fw-bold text-truncate" title="<?= htmlspecialchars($user['full_name'] ?? 'Guest') ?>">
                <?= htmlspecialchars($user['full_name'] ?? 'Guest') ?>
            </div>
            <div class="text-white-50 text-truncate" style="font-size: 0.72rem;">
                <?= ucfirst($role) ?>
            </div>
        </div>
        <a href="<?= url('auth/logout') ?>" class="sidebar-logout-btn text-decoration-none" title="Log Out" aria-label="Log Out">
            <i class="bi bi-box-arrow-right fs-5"></i>
        </a>
    </div>
</aside>

