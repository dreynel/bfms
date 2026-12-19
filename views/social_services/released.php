<?php
// views/social_services/released.php - Previously Released Assistance Records
require_once __DIR__ . '/../../config/app.php';

require_role('captain', 'secretary', 'treasurer');

$db = getDB();
$user = auth_user();
$role = $user['role'];
$pageTitle = 'Previously Released Assistance';

$filterProgram = isset($_GET['program_id']) ? (int)$_GET['program_id'] : 0;
$filterSitio   = isset($_GET['sitio']) ? (int)$_GET['sitio'] : 0;
$search        = clean($_GET['search'] ?? '');

$sql = "
    SELECT b.*,
           p.title AS program_title, p.program_code, p.category, p.distribution_date,
           p.treasurer_name, p.secretary_name, p.approved_by_captain_name, p.release_secretary_name,
           r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix, r.address_line,
           s.name AS sitio_name,
           COALESCE(b.released_by_name, u.full_name, 'Barangay Staff') AS releaser_display_name
    FROM assistance_beneficiaries b
    JOIN assistance_programs p ON b.program_id = p.id
    JOIN residents r ON b.resident_id = r.id
    JOIN sitios s ON r.sitio_id = s.id
    LEFT JOIN users u ON b.released_by_user_id = u.id
    WHERE b.status = 'Claimed'
";
$params = [];

if ($filterProgram > 0) {
    $sql .= " AND b.program_id = ?";
    $params[] = $filterProgram;
}
if ($filterSitio > 0) {
    $sql .= " AND r.sitio_id = ?";
    $params[] = $filterSitio;
}
if ($search !== '') {
    $sql .= " AND (r.first_name LIKE ? OR r.last_name LIKE ? OR r.resident_code LIKE ? OR p.title LIKE ? OR b.released_by_name LIKE ? OR u.full_name LIKE ?)";
    $like = "%{$search}%";
    $params = array_merge($params, [$like, $like, $like, $like, $like, $like]);
}

$sql .= " ORDER BY b.claimed_at DESC, b.id DESC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$releases = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalCashReleased = array_sum(array_map(fn($row) => (float)$row['received_amount'], $releases));
$programsList = $db->query("SELECT id, title, program_code FROM assistance_programs ORDER BY distribution_date DESC")->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-2">
    <div>
        <div class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 mb-1 px-3 py-1 fw-bold">
            <i class="bi bi-check2-all me-1"></i> Disbursement History
        </div>
        <h3 class="fw-bold text-dark mb-0">Previously Released Assistance</h3>
        <p class="text-muted small mb-0">Complete audit log of all claimed assistance, releasing personnel, and program signatories</p>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= url('social_services') ?>" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Assistance Programs
        </a>
        <?php if ($role === 'treasurer'): ?>
            <a href="<?= url('social_services/distribute') ?>" class="btn btn-primary fw-bold">
                <i class="bi bi-hand-index-thumb me-1"></i> Distribution Desk
            </a>
        <?php endif; ?>
    </div>
</div>

<!-- Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-md-6">
        <div class="card border-0 shadow-sm rounded-4 p-3 bg-success text-white" style="background: linear-gradient(135deg, #0d6338 0%, #15803d 100%);">
            <span class="small text-white-50 text-uppercase fw-semibold">Total Cash Released (Filtered)</span>
            <h2 class="fw-bold mb-0 mt-1"><?= format_peso($totalCashReleased) ?></h2>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card border-0 shadow-sm rounded-4 p-3 bg-white">
            <span class="small text-muted text-uppercase fw-semibold">Total Released Records</span>
            <h2 class="fw-bold text-dark mb-0 mt-1"><?= number_format(count($releases)) ?> Claimed</h2>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card border-0 shadow-sm rounded-4 mb-4">
    <div class="card-body p-3">
        <form action="<?= url('social_services/released') ?>" method="GET" class="row g-2 align-items-end">
            <input type="hidden" name="page" value="social_services/released">
            <div class="col-md-4">
                <label for="rel_search" class="form-label small fw-bold text-muted mb-1">Search Beneficiary / Releaser / Program</label>
                <input type="text" id="rel_search" name="search" class="form-control form-control-sm" placeholder="Name, Resident Code, Releaser..." value="<?= htmlspecialchars($search) ?>">
            </div>
            <div class="col-md-3">
                <label for="rel_prog" class="form-label small fw-bold text-muted mb-1">Program</label>
                <select id="rel_prog" name="program_id" class="form-select form-select-sm">
                    <option value="0">-- All Programs --</option>
                    <?php foreach ($programsList as $pr): ?>
                        <option value="<?= $pr['id'] ?>" <?= ($filterProgram === (int)$pr['id']) ? 'selected' : '' ?>>
                            [<?= htmlspecialchars($pr['program_code']) ?>] <?= htmlspecialchars($pr['title']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="rel_sitio" class="form-label small fw-bold text-muted mb-1">Sitio</label>
                <select id="rel_sitio" name="sitio" class="form-select form-select-sm">
                    <option value="0">-- All Sitios --</option>
                    <?php foreach (SITIOS_LIST as $sId => $sName): ?>
                        <option value="<?= $sId ?>" <?= ($filterSitio === $sId) ? 'selected' : '' ?>><?= htmlspecialchars($sName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-success flex-grow-1"><i class="bi bi-funnel"></i> Filter</button>
                <a href="<?= url('social_services/released') ?>" class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>
    </div>
</div>

<!-- Released Table -->
<div class="card border-0 shadow-sm rounded-4 overflow-hidden">
    <div class="table-responsive" tabindex="0" role="region" aria-label="Previously Released Assistance Records">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light small text-uppercase">
                <tr>
                    <th class="ps-3">Date &amp; Time Released</th>
                    <th>Beneficiary</th>
                    <th>Sitio</th>
                    <th>Assistance Program</th>
                    <th>Amount / In-Kind</th>
                    <th>Released By</th>
                    <th>Signatories (Captain / Sec. / Treas.)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($releases)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">
                            <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                            No released assistance records match your filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($releases as $rel): ?>
                        <tr>
                            <td class="ps-3 small">
                                <div class="fw-bold text-dark"><?= format_datetime($rel['claimed_at']) ?></div>
                                <span class="badge bg-success-subtle text-success border border-success">Claimed</span>
                            </td>
                            <td>
                                <div class="fw-bold text-dark">
                                    <?= htmlspecialchars($rel['last_name'] . ', ' . $rel['first_name'] . ' ' . $rel['middle_name'] . ' ' . $rel['suffix']) ?>
                                </div>
                                <small class="text-muted font-monospace"><?= htmlspecialchars($rel['resident_code']) ?></small>
                            </td>
                            <td>
                                <span class="badge bg-light text-dark border"><?= htmlspecialchars($rel['sitio_name']) ?></span>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark"><?= htmlspecialchars($rel['program_title']) ?></div>
                                <small class="text-muted"><?= htmlspecialchars($rel['category']) ?> &bull; <?= htmlspecialchars($rel['program_code']) ?></small>
                            </td>
                            <td>
                                <div class="fw-bold text-success"><?= format_peso($rel['received_amount']) ?></div>
                                <?php if (!empty($rel['received_items'])): ?>
                                    <small class="text-muted d-block"><?= htmlspecialchars($rel['received_items']) ?></small>
                                <?php endif; ?>
                                <?php if (!empty($rel['remarks'])): ?>
                                    <small class="text-secondary fst-italic d-block">"<?= htmlspecialchars($rel['remarks']) ?>"</small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-2 py-1">
                                    <i class="bi bi-person-check-fill me-1"></i><?= htmlspecialchars($rel['releaser_display_name']) ?>
                                </span>
                            </td>
                            <td class="small text-muted">
                                <?php if (!empty($rel['approved_by_captain_name'])): ?>
                                    <div><strong>Cap:</strong> <?= htmlspecialchars($rel['approved_by_captain_name']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($rel['secretary_name'])): ?>
                                    <div><strong>Sec:</strong> <?= htmlspecialchars($rel['secretary_name']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($rel['release_secretary_name']) || !empty($rel['treasurer_name'])): ?>
                                    <div><strong>Treas (Release):</strong> <?= htmlspecialchars($rel['release_secretary_name'] ?: $rel['treasurer_name']) ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
