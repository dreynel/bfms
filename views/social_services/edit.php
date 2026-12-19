<?php
// views/social_services/edit.php - Edit Existing / Launched Assistance Program Record
require_once __DIR__ . '/../../config/app.php';

require_role('captain', 'secretary');

$db = getDB();
$user = auth_user();
$pageTitle = 'Edit Assistance Program';

$programId = (int)($_GET['id'] ?? 0);
$stmt = $db->prepare("SELECT * FROM assistance_programs WHERE id = ?");
$stmt->execute([$programId]);
$program = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$program) {
    set_flash('danger', 'Assistance program record not found.');
    redirect('social_services');
}

$categories = get_assistance_categories(true);
$criteria = !empty($program['target_criteria']) ? json_decode($program['target_criteria'], true) : [];
$sectors = $criteria['sectors'] ?? [];
$selectedSitioIds = !empty($criteria['target_sitio_ids'])
    ? array_map('intval', (array)$criteria['target_sitio_ids'])
    : (!empty($program['target_sitio_id']) ? [(int)$program['target_sitio_id']] : array_keys(SITIOS_LIST));

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title         = clean($_POST['title'] ?? '');
    $category      = clean($_POST['category'] ?? '');
    $description   = clean($_POST['description'] ?? '');
    $fundSource    = clean($_POST['fund_source'] ?? '');
    $amount        = (float)($_POST['amount_per_beneficiary'] ?? 0.00);
    $inKind        = clean($_POST['in_kind_details'] ?? '');
    $targetSitioIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['target_sitio_ids'] ?? [])))));
    $targetSitioId  = (count($targetSitioIds) === 1) ? $targetSitioIds[0] : null;
    $distDate      = clean($_POST['distribution_date'] ?? '');
    $status        = clean($_POST['status'] ?? $program['status']);

    $treasurerName        = clean($_POST['treasurer_name'] ?? '');
    $secretaryName        = clean($_POST['secretary_name'] ?? '');
    $approvedCaptainName  = clean($_POST['approved_by_captain_name'] ?? '');
    $releaseTreasurerName = clean($_POST['release_secretary_name'] ?? '');

    $targetPwd             = isset($_POST['target_pwd']) ? 1 : 0;
    $targetSolo            = isset($_POST['target_solo_parent']) ? 1 : 0;
    $targetIndigent        = isset($_POST['target_indigent']) ? 1 : 0;
    $targetSenior          = isset($_POST['target_senior']) ? 1 : 0;
    $targetLowIncomeSenior = isset($_POST['target_low_income_senior']) ? 1 : 0;
    $target4ps             = isset($_POST['target_4ps']) ? 1 : 0;
    $targetStudent         = isset($_POST['target_student']) ? 1 : 0;
    $syncBeneficiaries     = isset($_POST['sync_beneficiaries']) ? 1 : 0;

    if ($title === '' || $description === '' || $category === '' || $distDate === '') {
        $errors[] = 'Title, Category, Description, and Distribution Date are required.';
    }

    if (empty($errors)) {
        try {
            $db->beginTransaction();

            $newCriteria = $criteria;
            $newCriteria['target_sitio_id'] = $targetSitioId;
            $newCriteria['target_sitio_ids'] = $targetSitioIds;
            $newCriteria['sectors'] = [
                'pwd' => $targetPwd,
                'solo_parent' => $targetSolo,
                'indigent' => $targetIndigent,
                'senior' => $targetSenior,
                'low_income_senior' => $targetLowIncomeSenior,
                '4ps' => $target4ps,
                'student' => $targetStudent
            ];

            $upd = $db->prepare("
                UPDATE assistance_programs
                SET title = ?, category = ?, description = ?, fund_source = ?,
                    amount_per_beneficiary = ?, in_kind_details = ?, target_sitio_id = ?,
                    target_criteria = ?, distribution_date = ?, status = ?,
                    treasurer_name = ?, secretary_name = ?, approved_by_captain_name = ?, release_secretary_name = ?
                WHERE id = ?
            ");
            $upd->execute([
                $title, $category, $description, $fundSource,
                $amount, $inKind, $targetSitioId,
                json_encode($newCriteria), $distDate, $status,
                $treasurerName ?: null, $secretaryName ?: null,
                $approvedCaptainName ?: null, $releaseTreasurerName ?: null,
                $programId
            ]);

            // Sync approval title if exists
            $db->prepare("UPDATE approvals SET title = ? WHERE document_type = 'assistance_program' AND document_id = ?")
               ->execute(["Assistance Drive: " . $title, $programId]);

            // Optionally enroll newly matching residents
            $addedCount = 0;
            if ($syncBeneficiaries) {
                $clauses = [];
                if ($targetPwd)             $clauses[] = "is_pwd = 1";
                if ($targetSolo)            $clauses[] = "is_solo_parent = 1";
                if ($targetIndigent)        $clauses[] = "is_indigent = 1";
                if ($targetSenior)          $clauses[] = "is_senior = 1";
                if ($targetLowIncomeSenior) $clauses[] = "(is_senior = 1 AND (is_indigent = 1 OR monthly_income <= 10000))";
                if ($target4ps)             $clauses[] = "is_4ps = 1";
                if ($targetStudent)         $clauses[] = "is_student = 1";

                if (!empty($clauses)) {
                    $tSql = "SELECT id FROM residents WHERE status = 'approved' AND (is_archived = 0 OR is_archived IS NULL)";
                    $tParams = [];
                    if (!empty($targetSitioIds) && count($targetSitioIds) < count(SITIOS_LIST)) {
                        $sPh = implode(',', array_fill(0, count($targetSitioIds), '?'));
                        $tSql .= " AND sitio_id IN ($sPh)";
                        $tParams = array_merge($tParams, $targetSitioIds);
                    }
                    $tSql .= " AND (" . implode(" OR ", $clauses) . ")";
                    $tStmt = $db->prepare($tSql);
                    $tStmt->execute($tParams);
                    $resIds = $tStmt->fetchAll(PDO::FETCH_COLUMN);

                    $ins = $db->prepare("INSERT IGNORE INTO assistance_beneficiaries (program_id, resident_id, status, received_amount, received_items) VALUES (?, ?, 'Enrolled', ?, ?)");
                    foreach ($resIds as $rid) {
                        $ins->execute([$programId, $rid, $amount, $inKind]);
                        if ($ins->rowCount() > 0) $addedCount++;
                    }
                }
            }

            $db->commit();
            log_activity('Edit Aid Program', "Updated program '{$title}' ({$program['program_code']}) by {$user['full_name']}");
            $msg = "Assistance Program <strong>{$title}</strong> has been updated successfully.";
            if ($addedCount > 0) {
                $msg .= " Added <strong>{$addedCount}</strong> newly matching beneficiaries.";
            }
            set_flash('success', $msg);
            redirect('social_services/view?id=' . $programId);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[] = 'Failed to update program: ' . $e->getMessage();
        }
    }
}

$defTreas = get_active_official_name('Treasurer', 'treasurer_name', 'Ms. Joy Valiente');
$defSec   = get_active_official_name('Secretary', 'secretary_name', 'Ms. Annielor Gulbique');
$defCap   = get_active_official_name('Punong Barangay', 'captain_name', 'Hon. Eliseo Rodriguez');
?>

<div class="d-flex align-items-center justify-content-between mb-4">
    <div>
        <a href="<?= url('social_services/view?id=' . $program['id']) ?>" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-arrow-left"></i> Back to Program</a>
        <h3 class="fw-bold text-dark mb-0">Edit Assistance Program</h3>
        <p class="text-muted small mb-0">Program Code: <span class="font-monospace fw-bold"><?= htmlspecialchars($program['program_code']) ?></span></p>
    </div>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger shadow-sm mb-4">
        <ul class="mb-0 ps-3">
            <?php foreach ($errors as $e): ?>
                <li><?= htmlspecialchars($e) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form action="" method="POST" class="card shadow-sm border-0 rounded-4 overflow-hidden mb-4">
    <div class="card-body p-4 p-md-5">
        <h5 class="fw-bold text-dark mb-3"><i class="bi bi-info-circle-fill text-success me-2"></i>Program Information</h5>
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label for="edit_title" class="form-label fw-bold">Program Title <span class="text-danger">*</span></label>
                <input type="text" id="edit_title" name="title" class="form-control form-control-lg" value="<?= htmlspecialchars($program['title']) ?>" required>
            </div>
            <div class="col-md-3">
                <label for="edit_category" class="form-label fw-bold">Category <span class="text-danger">*</span></label>
                <select id="edit_category" name="category" class="form-select form-select-lg" required>
                    <option value="">-- Select Category --</option>
                    <?php foreach ($categories as $cat): ?>
                        <?php if (strcasecmp($cat['name'], 'Others') === 0) continue; ?>
                        <option value="<?= htmlspecialchars($cat['name']) ?>" <?= ($program['category'] === $cat['name']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label for="edit_status" class="form-label fw-bold">Program Status</label>
                <select id="edit_status" name="status" class="form-select form-select-lg">
                    <?php foreach (['Draft', 'Pending Approval', 'Ongoing', 'Completed', 'Rejected', 'Archived'] as $st): ?>
                        <option value="<?= $st ?>" <?= ($program['status'] === $st) ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <label for="edit_desc" class="form-label fw-semibold">Description &amp; Objective <span class="text-danger">*</span></label>
                <textarea id="edit_desc" name="description" class="form-control" rows="3" required><?= htmlspecialchars($program['description']) ?></textarea>
            </div>
        </div>

        <h5 class="fw-bold text-success mb-3"><i class="bi bi-gift-fill me-2"></i>Benefit, Sitio &amp; Schedule</h5>
        <div class="row g-3 mb-4 p-3 rounded-3 bg-light border">
            <div class="col-md-3">
                <label for="edit_amount" class="form-label fw-semibold">Cash Amount (PHP)</label>
                <input type="number" step="0.01" id="edit_amount" name="amount_per_beneficiary" class="form-control" value="<?= htmlspecialchars($program['amount_per_beneficiary']) ?>">
            </div>
            <div class="col-md-5">
                <label for="edit_inkind" class="form-label fw-semibold">In-Kind Relief Goods Details</label>
                <input type="text" id="edit_inkind" name="in_kind_details" class="form-control" value="<?= htmlspecialchars($program['in_kind_details'] ?? '') ?>">
            </div>
            <div class="col-md-4">
                <label for="edit_date" class="form-label fw-semibold">Distribution Date <span class="text-danger">*</span></label>
                <input type="date" id="edit_date" name="distribution_date" class="form-control" value="<?= htmlspecialchars($program['distribution_date']) ?>" required>
            </div>
            <div class="col-md-6">
                <label for="edit_fund" class="form-label fw-semibold">Fund Source</label>
                <input type="text" id="edit_fund" name="fund_source" class="form-control" value="<?= htmlspecialchars($program['fund_source']) ?>" required>
            </div>
            <div class="col-md-12">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <label class="form-label fw-semibold mb-0">Target Sitios (Jurisdiction)</label>
                    <div class="form-check form-check-inline mb-0">
                        <input class="form-check-input" type="checkbox" id="edit_target_all_sitios" onchange="toggleAllEditSitios(this)" <?= (count($selectedSitioIds) >= count(SITIOS_LIST)) ? 'checked' : '' ?>>
                        <label class="form-check-label small fw-bold text-success" for="edit_target_all_sitios">All 7 Sitios (Select All / Barangay-wide)</label>
                    </div>
                </div>
                <div class="row g-2 p-2 bg-white rounded border">
                    <?php foreach (SITIOS_LIST as $sId => $sName): ?>
                        <div class="col-6 col-md-4 col-lg-3">
                            <div class="form-check">
                                <input class="form-check-input edit-sitio-cb" type="checkbox" name="target_sitio_ids[]" id="edit_sitio_<?= $sId ?>" value="<?= $sId ?>" <?= in_array((int)$sId, $selectedSitioIds, true) ? 'checked' : '' ?> onchange="syncAllEditSitios()">
                                <label class="form-check-label small fw-semibold" for="edit_sitio_<?= $sId ?>">
                                    Sitio <?= $sId ?>: <?= htmlspecialchars($sName) ?>
                                </label>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <h5 class="fw-bold text-danger mb-2"><i class="bi bi-funnel-fill me-2"></i>Target Social Profiling Sectors</h5>
        <div class="p-3 rounded-3 bg-danger bg-opacity-10 border border-danger border-opacity-25 mb-4">
            <div class="row g-3">
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_pwd" id="edit_target_pwd" value="1" <?= !empty($sectors['pwd']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-primary" for="edit_target_pwd">PWD Residents</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_solo_parent" id="edit_target_solo" value="1" <?= !empty($sectors['solo_parent']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-danger" for="edit_target_solo">Solo Parents</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_indigent" id="edit_target_indigent" value="1" <?= !empty($sectors['indigent']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-warning-emphasis" for="edit_target_indigent">Indigent Families</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_senior" id="edit_target_senior" value="1" <?= !empty($sectors['senior']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-info-emphasis" for="edit_target_senior">Senior Citizens (60+)</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_low_income_senior" id="edit_target_low_senior" value="1" <?= !empty($sectors['low_income_senior']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-dark" for="edit_target_low_senior">Low-Income Senior Citizens</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_4ps" id="edit_target_4ps" value="1" <?= !empty($sectors['4ps']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-success" for="edit_target_4ps">4Ps Beneficiaries</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="target_student" id="edit_target_student" value="1" <?= !empty($sectors['student']) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-bold text-primary" for="edit_target_student">Students</label>
                    </div>
                </div>
                <div class="col-12 border-top pt-2">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="sync_beneficiaries" id="sync_beneficiaries" value="1">
                        <label class="form-check-label fw-bold text-dark" for="sync_beneficiaries">Add newly matching residents to beneficiary roster on save</label>
                    </div>
                </div>
            </div>
        </div>

        <h5 class="fw-bold text-primary mb-3"><i class="bi bi-pen-fill me-2"></i>Program Signatories</h5>
        <div class="row g-3 mb-4 p-3 rounded-3 bg-light border">
            <div class="col-md-6">
                <label for="sig_treasurer" class="form-label fw-semibold">Barangay Treasurer</label>
                <input type="text" id="sig_treasurer" name="treasurer_name" class="form-control" value="<?= htmlspecialchars($program['treasurer_name'] ?: $defTreas) ?>">
            </div>
            <div class="col-md-6">
                <label for="sig_secretary" class="form-label fw-semibold">Barangay Secretary</label>
                <input type="text" id="sig_secretary" name="secretary_name" class="form-control" value="<?= htmlspecialchars($program['secretary_name'] ?: $defSec) ?>">
            </div>
            <div class="col-md-6">
                <label for="sig_captain" class="form-label fw-semibold">Barangay Captain (Approving Official)</label>
                <input type="text" id="sig_captain" name="approved_by_captain_name" class="form-control" value="<?= htmlspecialchars($program['approved_by_captain_name'] ?: $defCap) ?>">
            </div>
            <div class="col-md-6">
                <label for="sig_rel_treas" class="form-label fw-semibold">Treasurer Responsible for Release</label>
                <input type="text" id="sig_rel_treas" name="release_secretary_name" class="form-control" value="<?= htmlspecialchars($program['release_secretary_name'] ?: $defTreas) ?>">
            </div>
        </div>

        <div class="d-flex justify-content-end gap-2 border-top pt-4">
            <a href="<?= url('social_services/view?id=' . $program['id']) ?>" class="btn btn-light border px-4">Cancel</a>
            <button type="submit" class="btn btn-primary btn-lg px-5 fw-bold shadow-sm">
                <i class="bi bi-save me-2"></i> Save Program Changes
            </button>
        </div>
    </div>
</form>

<script>
function toggleAllEditSitios(masterCb) {
    document.querySelectorAll('.edit-sitio-cb').forEach(cb => {
        cb.checked = masterCb.checked;
    });
}
function syncAllEditSitios() {
    const cbs = Array.from(document.querySelectorAll('.edit-sitio-cb'));
    const master = document.getElementById('edit_target_all_sitios');
    if (master && cbs.length > 0) {
        master.checked = cbs.every(cb => cb.checked);
    }
}
</script>
