<?php
// views/reports/print_report.php - Printable Official Assistance Program & Disbursement Report
require_once __DIR__ . '/../../config/app.php';

require_role('captain', 'secretary', 'treasurer');

$db = getDB();
$user = auth_user();
$rawProgramId = $_GET['program_id'] ?? 'all';
$isAll = ($rawProgramId === 'all' || $rawProgramId === '' || (int)$rawProgramId <= 0);

$defTreas = get_active_official_name('Treasurer', 'treasurer_name', 'Ms. Joy Valiente');
$defSec   = get_active_official_name('Secretary', 'secretary_name', 'Ms. Annielor Gulbique');
$defCap   = get_active_official_name('Punong Barangay', 'captain_name', 'Hon. Eliseo Rodriguez');

if ($isAll) {
    $programs = $db->query("
        SELECT p.*, s.name AS target_sitio_name, u.full_name AS creator_name,
               COUNT(b.id) AS enrolled_count,
               COUNT(CASE WHEN b.status = 'Claimed' THEN 1 END) AS claimed_count,
               SUM(CASE WHEN b.status = 'Claimed' THEN b.received_amount ELSE 0 END) AS total_disbursed
        FROM assistance_programs p
        LEFT JOIN sitios s ON p.target_sitio_id = s.id
        LEFT JOIN users u ON p.created_by_user_id = u.id
        LEFT JOIN assistance_beneficiaries b ON p.id = b.program_id
        GROUP BY p.id
        ORDER BY p.distribution_date DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $recentReleases = $db->query("
        SELECT b.*, p.title AS program_title, p.program_code,
               r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix,
               s.name AS sitio_name,
               COALESCE(NULLIF(p.release_secretary_name, ''), NULLIF(p.treasurer_name, ''), b.released_by_name, u.full_name, " . $db->quote($defTreas) . ") AS releaser_display
        FROM assistance_beneficiaries b
        JOIN assistance_programs p ON b.program_id = p.id
        JOIN residents r ON b.resident_id = r.id
        JOIN sitios s ON r.sitio_id = s.id
        LEFT JOIN users u ON b.released_by_user_id = u.id
        WHERE b.status = 'Claimed'
        ORDER BY b.claimed_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $grandTotalDisbursed = array_sum(array_map(fn($p) => (float)$p['total_disbursed'], $programs));
    $grandTotalEnrolled  = array_sum(array_map(fn($p) => (int)$p['enrolled_count'], $programs));
    $grandTotalClaimed   = array_sum(array_map(fn($p) => (int)$p['claimed_count'], $programs));

    $sigTreasurer         = $defTreas;
    $sigSecretary         = $defSec;
    $sigCaptain           = $defCap;
    $sigReleaseTreasurer  = $defTreas;
} else {
    $programId = (int)$rawProgramId;
    $stmtProg = $db->prepare("
        SELECT p.*, s.name AS target_sitio_name, u.full_name AS creator_name
        FROM assistance_programs p
        LEFT JOIN sitios s ON p.target_sitio_id = s.id
        LEFT JOIN users u ON p.created_by_user_id = u.id
        WHERE p.id = ?
    ");
    $stmtProg->execute([$programId]);
    $program = $stmtProg->fetch(PDO::FETCH_ASSOC);

    if (!$program) {
        die("Assistance program not found.");
    }

    $stmtBen = $db->prepare("
        SELECT b.*, r.resident_code, r.first_name, r.middle_name, r.last_name, r.suffix,
               r.contact_no, r.address_line, r.is_pwd, r.is_solo_parent, r.is_indigent, r.is_senior,
               s.name AS sitio_name,
               COALESCE(b.released_by_name, u.full_name, 'Staff') AS releaser_display
        FROM assistance_beneficiaries b
        JOIN residents r ON b.resident_id = r.id
        JOIN sitios s ON r.sitio_id = s.id
        LEFT JOIN users u ON b.released_by_user_id = u.id
        WHERE b.program_id = ?
        ORDER BY s.id ASC, r.last_name ASC
    ");
    $stmtBen->execute([$programId]);
    $beneficiaries = $stmtBen->fetchAll(PDO::FETCH_ASSOC);

    $totalDisbursed = array_sum(array_map(fn($b) => ($b['status'] === 'Claimed') ? (float)$b['received_amount'] : 0, $beneficiaries));
    $totalClaimed   = count(array_filter($beneficiaries, fn($b) => $b['status'] === 'Claimed'));

    $sigTreasurer         = $program['treasurer_name'] ?: $defTreas;
    $sigSecretary         = $program['secretary_name'] ?: $defSec;
    $sigCaptain           = $program['approved_by_captain_name'] ?: $defCap;
    $sigReleaseTreasurer  = $program['release_secretary_name'] ?: ($program['treasurer_name'] ?: $defTreas);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Official Assistance Report - <?= $isAll ? 'All Launched Programs' : htmlspecialchars($program['title']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        @page { size: landscape; margin: 10mm; }
        body { background: #fff; font-family: 'Inter', system-ui, sans-serif; font-size: 0.82rem; }
        .table-payroll th, .table-payroll td { padding: 6px 8px; vertical-align: middle; }
        .sig-line { border-top: 1px solid #333; display: inline-block; min-width: 190px; padding-top: 4px; margin-top: 36px; }
        @media print {
            .no-print { display: none !important; }
            body { padding: 0 !important; }
        }
    </style>
</head>
<body class="p-4">

<div class="no-print text-center mb-4">
    <button type="button" onclick="window.print()" class="btn btn-success fw-bold px-4">
        <i class="bi bi-printer me-2"></i> Print Official Report
    </button>
    <button type="button" onclick="window.close()" class="btn btn-outline-secondary px-3 ms-2">Close</button>
</div>

<div class="text-center mb-4 border-bottom pb-3">
    <div class="d-inline-flex align-items-center justify-content-center gap-3 mb-2">
        <?= render_barangay_logo(62, 'border border-2 border-success') ?>
        <div class="text-start">
            <div class="small text-uppercase">Republic of the Philippines &bull; Province of Iloilo &bull; Municipality of Dumangas</div>
            <h4 class="fw-bold mb-0 text-success">BARANGAY LUBLUB (P.D. MONFORT NORTH)</h4>
            <div class="small text-muted"><?= htmlspecialchars(APP_SYSTEM_TITLE) ?></div>
        </div>
    </div>
    <?php if ($isAll): ?>
        <div class="fw-bold fs-6 text-uppercase mt-2">OFFICIAL LAUNCHED ASSISTANCE PROGRAMS &amp; DISBURSEMENT REPORT</div>
        <div class="text-muted small">Generated on: <strong><?= date('F d, Y h:i A') ?></strong> &bull; Total Programs: <strong><?= count($programs) ?></strong></div>
    <?php else: ?>
        <div class="fw-bold fs-6 text-uppercase mt-2">OFFICIAL ASSISTANCE PROGRAM &amp; RELEASE REPORT</div>
        <div class="text-muted small">
            Program: <strong><?= htmlspecialchars($program['title']) ?> (<?= htmlspecialchars($program['program_code']) ?>)</strong>
            &bull; Category: <strong><?= htmlspecialchars($program['category']) ?></strong>
            &bull; Sitio: <strong><?= htmlspecialchars($program['target_sitio_name'] ?: 'All 7 Sitios') ?></strong>
        </div>
        <div class="text-muted small">
            Fund Source: <strong><?= htmlspecialchars($program['fund_source']) ?></strong>
            &bull; Distribution Date: <strong><?= format_date($program['distribution_date']) ?></strong>
            &bull; Status: <strong><?= htmlspecialchars($program['status']) ?></strong>
        </div>
    <?php endif; ?>
</div>

<?php if ($isAll): ?>
    <h6 class="fw-bold text-uppercase mb-2">1. Launched Assistance Programs Summary</h6>
    <table class="table table-bordered table-payroll mb-4">
        <thead class="table-light text-center">
            <tr>
                <th>#</th>
                <th>Code</th>
                <th>Program Title</th>
                <th>Category</th>
                <th>Target Sitio</th>
                <th>Distribution Date</th>
                <th>Status</th>
                <th>Enrolled</th>
                <th>Claimed</th>
                <th>Total Disbursed</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($programs)): ?>
                <tr><td colspan="10" class="text-center text-muted py-3">No launched assistance programs found.</td></tr>
            <?php else: ?>
                <?php foreach ($programs as $i => $p): ?>
                    <tr>
                        <td class="text-center fw-bold"><?= $i + 1 ?></td>
                        <td class="font-monospace"><?= htmlspecialchars($p['program_code']) ?></td>
                        <td class="fw-bold"><?= htmlspecialchars($p['title']) ?></td>
                        <td><?= htmlspecialchars($p['category']) ?></td>
                        <td><?= htmlspecialchars($p['target_sitio_name'] ?: 'All 7 Sitios') ?></td>
                        <td class="text-center"><?= format_date($p['distribution_date']) ?></td>
                        <td class="text-center"><?= htmlspecialchars($p['status']) ?></td>
                        <td class="text-center"><?= (int)$p['enrolled_count'] ?></td>
                        <td class="text-center fw-bold text-success"><?= (int)$p['claimed_count'] ?></td>
                        <td class="text-end fw-bold text-success"><?= format_peso($p['total_disbursed']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot class="table-light fw-bold">
            <tr>
                <td colspan="7" class="text-end">GRAND TOTALS:</td>
                <td class="text-center"><?= $grandTotalEnrolled ?></td>
                <td class="text-center text-success"><?= $grandTotalClaimed ?></td>
                <td class="text-end text-success"><?= format_peso($grandTotalDisbursed) ?></td>
            </tr>
        </tfoot>
    </table>

    <h6 class="fw-bold text-uppercase mb-2">2. Released Assistance Records</h6>
    <table class="table table-bordered table-payroll">
        <thead class="table-light text-center">
            <tr>
                <th>#</th>
                <th>Program</th>
                <th>Resident Code</th>
                <th>Beneficiary Name</th>
                <th>Sitio</th>
                <th>Cash Received</th>
                <th>In-Kind</th>
                <th>Date Released</th>
                <th>RELEASE BY</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($recentReleases)): ?>
                <tr><td colspan="9" class="text-center text-muted py-3">No released assistance records yet.</td></tr>
            <?php else: ?>
                <?php foreach ($recentReleases as $idx => $rel): ?>
                    <tr>
                        <td class="text-center"><?= $idx + 1 ?></td>
                        <td><?= htmlspecialchars($rel['program_title']) ?> (<?= htmlspecialchars($rel['program_code']) ?>)</td>
                        <td class="font-monospace"><?= htmlspecialchars($rel['resident_code']) ?></td>
                        <td class="fw-bold"><?= htmlspecialchars($rel['last_name'] . ', ' . $rel['first_name'] . ' ' . $rel['middle_name'] . ' ' . $rel['suffix']) ?></td>
                        <td><?= htmlspecialchars($rel['sitio_name']) ?></td>
                        <td class="text-end fw-bold text-success"><?= format_peso($rel['received_amount']) ?></td>
                        <td><?= htmlspecialchars($rel['received_items'] ?: '-') ?></td>
                        <td class="text-center"><?= format_datetime($rel['claimed_at']) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($rel['releaser_display']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
<?php else: ?>
    <table class="table table-bordered table-payroll">
        <thead class="table-light">
            <tr class="text-center align-middle">
                <th style="width: 35px;">#</th>
                <th>Resident Code</th>
                <th>Beneficiary Full Name</th>
                <th>Sitio &amp; Address</th>
                <th>Vulnerability Classification</th>
                <th>Cash Received</th>
                <th>In-Kind Goods</th>
                <th>Status</th>
                <th>Date / Time Claimed</th>
                <th>RELEASE BY</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($beneficiaries)): ?>
                <tr><td colspan="10" class="text-center text-muted py-3">No beneficiaries enrolled in this program.</td></tr>
            <?php else: ?>
                <?php foreach ($beneficiaries as $idx => $b): ?>
                    <tr>
                        <td class="text-center fw-bold"><?= $idx + 1 ?></td>
                        <td class="font-monospace"><?= htmlspecialchars($b['resident_code']) ?></td>
                        <td><strong><?= htmlspecialchars($b['last_name'] . ', ' . $b['first_name'] . ' ' . $b['middle_name'] . ' ' . $b['suffix']) ?></strong></td>
                        <td>
                            <strong><?= htmlspecialchars($b['sitio_name']) ?></strong><br>
                            <small class="text-muted"><?= htmlspecialchars($b['address_line']) ?></small>
                        </td>
                        <td class="small">
                            <?php
                                $tags = [];
                                if ($b['is_pwd']) $tags[] = 'PWD';
                                if ($b['is_solo_parent']) $tags[] = 'Solo Parent';
                                if ($b['is_indigent']) $tags[] = 'Indigent';
                                if ($b['is_senior']) $tags[] = 'Senior';
                                echo implode(', ', $tags) ?: 'Resident';
                            ?>
                        </td>
                        <td class="text-end fw-bold text-success"><?= format_peso($b['received_amount']) ?></td>
                        <td class="small"><?= htmlspecialchars($b['received_items'] ?: '-') ?></td>
                        <td class="text-center">
                            <span class="badge bg-<?= ($b['status'] === 'Claimed') ? 'success' : 'secondary' ?>"><?= htmlspecialchars($b['status']) ?></span>
                        </td>
                        <td class="small text-center"><?= $b['claimed_at'] ? format_datetime($b['claimed_at']) : 'Unclaimed' ?></td>
                        <td class="small fw-semibold text-center">
                            <?= ($b['status'] === 'Claimed') ? htmlspecialchars($sigReleaseTreasurer) : '—' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot class="table-light fw-bold">
            <tr>
                <td colspan="5" class="text-end">TOTAL DISBURSED (<?= $totalClaimed ?> / <?= count($beneficiaries) ?> CLAIMED):</td>
                <td class="text-end text-success"><?= format_peso($totalDisbursed) ?></td>
                <td colspan="4"></td>
            </tr>
        </tfoot>
    </table>
<?php endif; ?>

<!-- Signatory Section -->
<div class="row mt-5 pt-3 g-3 text-center">
    <div class="col-3">
        <small class="text-muted d-block">Disbursed &amp; Liquidated by:</small>
        <div class="fw-bold sig-line"><?= strtoupper(htmlspecialchars($sigTreasurer)) ?></div>
        <small class="text-muted d-block">Barangay Treasurer</small>
    </div>
    <div class="col-3">
        <small class="text-muted d-block">Certified Correct &amp; Verified by:</small>
        <div class="fw-bold sig-line"><?= strtoupper(htmlspecialchars($sigSecretary)) ?></div>
        <small class="text-muted d-block">Barangay Secretary</small>
    </div>
    <div class="col-3">
        <small class="text-muted d-block">Treasurer Responsible for Release:</small>
        <div class="fw-bold sig-line"><?= strtoupper(htmlspecialchars($sigReleaseTreasurer)) ?></div>
        <small class="text-muted d-block">Barangay Treasurer (Release)</small>
    </div>
    <div class="col-3">
        <small class="text-muted d-block">Approved by:</small>
        <div class="fw-bold sig-line"><?= strtoupper(htmlspecialchars($sigCaptain)) ?></div>
        <small class="text-muted d-block">Barangay Captain / Punong Barangay</small>
    </div>
</div>

</body>
</html>
