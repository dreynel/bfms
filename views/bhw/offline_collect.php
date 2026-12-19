<?php
// views/bhw/offline_collect.php - BHW Offline Field Data Collection & Auto-Sync Hub
require_once __DIR__ . '/../../config/app.php';

// Strictly for Barangay Health Workers (BHWs) conducting household visits
require_role('bhw');

$db = getDB();
$user = auth_user();
$userSitioId = (int)($user['assigned_sitio_id'] ?? 0);
$sitioName = SITIOS_LIST[$userSitioId] ?? 'Assigned Sitio';
$pageTitle = 'BHW Offline Field Data Collection';

// Preload existing households in BHW's Sitio for offline reference & linking
$existingHouseholds = [];
try {
    $hhStmt = $db->prepare("
        SELECT household_no, head_resident_name, address_line
        FROM households
        WHERE sitio_id = ? AND (is_archived = 0 OR is_archived IS NULL)
        ORDER BY id DESC
        LIMIT 250
    ");
    $hhStmt->execute([$userSitioId]);
    $existingHouseholds = $hhStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $existingHouseholds = [];
}
?>

<style>
.offline-status-banner {
    transition: background-color 0.25s ease, border-color 0.25s ease;
}
.pwd-highlight-card {
    border: 1.5px solid #0d6338 !important;
    background: linear-gradient(135deg, #f0fdf4 0%, #ffffff 100%);
}
@media (max-width: 767.98px) {
    .form-control, .form-select {
        font-size: 16px !important;
        min-height: 46px;
    }
}
</style>

<div class="container-fluid px-0">
    <!-- Top Header with Official Logo -->
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3 gap-2">
        <div class="d-flex align-items-center gap-3">
            <?= render_barangay_logo(50, 'border border-2 border-success') ?>
            <div>
                <div class="badge bg-warning text-dark fw-bold mb-1">
                    <i class="bi bi-wifi-off me-1"></i> OFFLINE-READY BHW FIELD COLLECTOR
                </div>
                <h3 class="fw-bold text-dark mb-0 fs-4">BHW Household, Socio-Economic &amp; PWD Field Collection</h3>
                <p class="text-muted small mb-0">
                    Assigned Sitio: <strong class="text-success"><?= htmlspecialchars($sitioName) ?></strong> &bull; Works without internet and auto-syncs when signal returns.
                </p>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" id="btnManualSync" class="btn btn-success fw-bold shadow-sm">
                <i class="bi bi-arrow-repeat me-1"></i> Sync Now
                <span class="badge bg-warning text-dark ms-1 d-none" id="btnSyncCountBadge">0</span>
            </button>
            <button type="button" id="btnExportBackup" class="btn btn-outline-secondary btn-sm d-flex align-items-center" title="Download a local JSON backup of all device records">
                <i class="bi bi-download me-1"></i> Backup JSON
            </button>
        </div>
    </div>

    <!-- Live Connection & Sync Status Card -->
    <div id="offlineConnectionBanner" class="alert alert-success border-0 shadow-sm rounded-4 p-3 mb-4 offline-status-banner d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
        <div class="d-flex align-items-center gap-3">
            <div id="offlineBannerIconWrap" class="rounded-circle bg-success text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width: 44px; height: 44px;">
                <i id="offlineBannerIcon" class="bi bi-wifi fs-5"></i>
            </div>
            <div>
                <div class="fw-bold" id="offlineBannerTitle">Online &mdash; Auto-Sync Ready</div>
                <div class="small text-muted" id="offlineBannerSubtitle">
                    Records collected here are saved locally first so zero data is lost if signal drops, then synchronized automatically with the central database.
                </div>
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2 small">
            <span class="badge bg-white text-dark border px-3 py-2">
                Pending Sync: <strong id="statPendingTotal" class="text-warning-emphasis">0</strong>
            </span>
            <span class="badge bg-white text-dark border px-3 py-2">
                Synced on Device: <strong id="statSyncedTotal" class="text-success">0</strong>
            </span>
            <span class="text-muted small" id="statLastSync">Last sync: &mdash;</span>
        </div>
    </div>

    <!-- Navigation Tabs -->
    <ul class="nav nav-pills nav-fill gap-2 bg-white p-2 rounded-4 shadow-sm mb-4" id="offlineTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active fw-bold rounded-3 py-2" id="tab-hh-btn" data-bs-toggle="pill" data-bs-target="#tab-household" type="button" role="tab">
                <i class="bi bi-houses-fill me-1"></i> 1. Household Visit
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold rounded-3 py-2" id="tab-res-btn" data-bs-toggle="pill" data-bs-target="#tab-resident" type="button" role="tab">
                <i class="bi bi-person-vcard-fill me-1"></i> 2. Resident &amp; PWD Profile
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link fw-bold rounded-3 py-2" id="tab-queue-btn" data-bs-toggle="pill" data-bs-target="#tab-queue" type="button" role="tab">
                <i class="bi bi-cloud-arrow-up-fill me-1"></i> 3. Local Queue &amp; Sync
                <span class="badge bg-warning text-dark ms-1 d-none" id="tabQueueBadge">0</span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="offlineTabContent">
        <!-- ======================================================= -->
        <!-- TAB 1: OFFLINE HOUSEHOLD VISIT FORM                     -->
        <!-- ======================================================= -->
        <div class="tab-pane fade show active" id="tab-household" role="tabpanel">
            <form id="offlineHouseholdForm" class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold text-success mb-0"><i class="bi bi-house-add-fill me-2"></i>Record Household Visit (Offline-Capable)</h5>
                    <span class="badge bg-success-subtle text-success border border-success-subtle">Sitio <?= $userSitioId ?>: <?= htmlspecialchars($sitioName) ?></span>
                </div>
                <div class="card-body p-3 p-md-4">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label for="off_hh_address" class="form-label fw-bold">Street / Purok / House Address / Landmark <span class="text-danger">*</span></label>
                            <input type="text" id="off_hh_address" name="address_line" class="form-control" placeholder="e.g. Purok 2, Near Barangay Chapel" required>
                        </div>
                        <div class="col-md-4">
                            <label for="off_hh_members" class="form-label fw-bold">Total Living Members</label>
                            <input type="number" id="off_hh_members" name="total_members" class="form-control text-center fw-bold" min="1" max="30" value="1">
                        </div>

                        <div class="col-md-4">
                            <label for="off_hh_structure" class="form-label fw-semibold">Housing / Wall Structure</label>
                            <select id="off_hh_structure" name="house_structure" class="form-select">
                                <option value="Concrete">Concrete / Sturdy</option>
                                <option value="Semi-Concrete">Semi-Concrete</option>
                                <option value="Light Materials / Wood">Light Materials / Wood / Bamboo</option>
                                <option value="Makeshift">Makeshift / Salvaged</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_hh_sanitation" class="form-label fw-semibold">Sanitation / Toilet Facility</label>
                            <select id="off_hh_sanitation" name="sanitation_facility" class="form-select">
                                <option value="Water-sealed Toilet">Water-sealed Toilet</option>
                                <option value="Pit Latrine">Pit Latrine / Antipolo</option>
                                <option value="Shared / Communal">Shared / Communal</option>
                                <option value="No Facility">No Facility</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_hh_water" class="form-label fw-semibold">Drinking Water Source</label>
                            <select id="off_hh_water" name="water_source" class="form-select">
                                <option value="Piped Water / Tap">Piped Water / Tap</option>
                                <option value="Deep Well">Deep Well / Hand Pump</option>
                                <option value="Protected Spring">Protected Spring</option>
                                <option value="Communal Faucet">Communal Faucet</option>
                                <option value="Mineral/Bottled">Mineral / Bottled</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="off_hh_waste" class="form-label fw-semibold">Waste Management Practice</label>
                            <select id="off_hh_waste" name="waste_management" class="form-select">
                                <option value="Barangay Garbage Collection">Barangay Garbage Collection</option>
                                <option value="Composting">Composting / Organic Pit</option>
                                <option value="Segregated Disposal">Segregated Disposal</option>
                                <option value="Burning / Open">Burning / Open Dumping</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border w-100">
                                <input class="form-check-input" type="checkbox" id="off_hh_electricity" name="electricity_access" value="1" checked>
                                <label class="form-check-label fw-semibold" for="off_hh_electricity">
                                    <i class="bi bi-lightning-charge-fill text-warning me-1"></i>Has Electricity Access (ILECO)
                                </label>
                            </div>
                        </div>

                        <div class="col-12">
                            <label for="off_hh_notes" class="form-label fw-semibold">BHW Field Observations &amp; Health Notes</label>
                            <textarea id="off_hh_notes" name="bhw_notes" rows="2" class="form-control" placeholder="Living conditions, PWD needs, bedridden seniors, infants, or urgent welfare assistance..."></textarea>
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <button type="button" class="btn btn-sm btn-outline-primary off-tag-btn" data-tag="[PWD Member in House]">+ PWD Member in House</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary off-tag-btn" data-tag="[Bedridden Senior Citizen]">+ Bedridden Senior</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary off-tag-btn" data-tag="[Infant / Newborn Present]">+ Infant Present</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary off-tag-btn" data-tag="[High Flood Hazard Zone]">+ Flood Risk</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary off-tag-btn" data-tag="[Needs Medical / Nutrition Aid]">+ Medical Priority</button>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="off_hh_photo" class="form-label fw-semibold small text-muted"><i class="bi bi-camera me-1"></i>Dwelling Exterior Photo (Optional, auto-compressed)</label>
                            <input type="file" id="off_hh_photo" accept="image/*" capture="environment" class="form-control form-control-sm">
                        </div>
                        <div class="col-md-6">
                            <label for="off_hh_doc_photo" class="form-label fw-semibold small text-muted"><i class="bi bi-clipboard-check me-1"></i>BHW Visitation Proof Photo (Optional, auto-compressed)</label>
                            <input type="file" id="off_hh_doc_photo" accept="image/*" capture="environment" class="form-control form-control-sm">
                        </div>
                    </div>
                </div>
                <div class="card-footer bg-light py-3 px-4 d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
                    <span class="small text-muted"><i class="bi bi-hdd-fill text-success me-1"></i>Saved immediately to device storage; assigned official HH number upon sync.</span>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-success fw-bold px-4" data-after="resident">
                            <i class="bi bi-save2 me-1"></i> Save Household &amp; Add Members &rarr;
                        </button>
                        <button type="button" id="btnSaveHhOnly" class="btn btn-outline-success fw-semibold">
                            Save Only
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <!-- ======================================================= -->
        <!-- TAB 2: OFFLINE RESIDENT SOCIO-ECONOMIC & PWD FORM       -->
        <!-- ======================================================= -->
        <div class="tab-pane fade" id="tab-resident" role="tabpanel">
            <form id="offlineResidentForm" class="card border-0 shadow-sm rounded-4 overflow-hidden">
                <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold text-success mb-0"><i class="bi bi-person-plus-fill me-2"></i>Resident Socio-Economic &amp; PWD Profile (Offline-Capable)</h5>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><i class="bi bi-person-wheelchair me-1"></i>PWD Recording Enabled</span>
                </div>
                <div class="card-body p-3 p-md-4">
                    <!-- Section A: Household Link -->
                    <h6 class="fw-bold text-success border-bottom pb-2 mb-3"><i class="bi bi-geo-alt-fill me-1"></i>1. Household &amp; Address Link</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label for="off_res_hh_select" class="form-label fw-bold">Link to Household (Existing or Offline-Recorded)</label>
                            <select id="off_res_hh_select" class="form-select">
                                <option value="">-- Optional / Select Household --</option>
                            </select>
                            <div class="form-text small">Includes households you just recorded offline as well as existing Sitio households.</div>
                        </div>
                        <div class="col-md-6">
                            <label for="off_res_address" class="form-label fw-bold">Street / Purok / Address <span class="text-danger">*</span></label>
                            <input type="text" id="off_res_address" name="address_line" class="form-control" placeholder="e.g. Purok 2, Sitio <?= htmlspecialchars($sitioName) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label for="off_res_role" class="form-label fw-semibold">Relationship to Household Head</label>
                            <select id="off_res_role" name="family_role" class="form-select">
                                <option value="Head">Head (Household Head)</option>
                                <option value="Spouse">Spouse</option>
                                <option value="Son">Son</option>
                                <option value="Daughter">Daughter</option>
                                <option value="Father">Father</option>
                                <option value="Mother">Mother</option>
                                <option value="Grandparent">Grandparent</option>
                                <option value="Relative">Relative</option>
                                <option value="Member" selected>Member</option>
                            </select>
                        </div>
                        <div class="col-md-6 d-flex align-items-end">
                            <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border w-100">
                                <input class="form-check-input" type="checkbox" id="off_res_is_head" name="is_head_of_family" value="1">
                                <label class="form-check-label fw-bold" for="off_res_is_head">
                                    <i class="bi bi-star-fill text-warning me-1"></i>Designated Head of Household
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Section B: Personal Information -->
                    <h6 class="fw-bold text-success border-bottom pb-2 mb-3"><i class="bi bi-person-lines-fill me-1"></i>2. Personal Information</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label for="off_res_fname" class="form-label fw-bold">First Name <span class="text-danger">*</span></label>
                            <input type="text" id="off_res_fname" name="first_name" class="form-control" required>
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_mname" class="form-label fw-semibold">Middle Name</label>
                            <input type="text" id="off_res_mname" name="middle_name" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_lname" class="form-label fw-bold">Last Name <span class="text-danger">*</span></label>
                            <input type="text" id="off_res_lname" name="last_name" class="form-control" required>
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_suffix" class="form-label fw-semibold">Suffix</label>
                            <input type="text" id="off_res_suffix" name="suffix" class="form-control" placeholder="Jr., Sr., III">
                        </div>

                        <div class="col-md-3">
                            <label for="off_res_dob" class="form-label fw-bold">Date of Birth <span class="text-danger">*</span></label>
                            <input type="date" id="off_res_dob" name="birth_date" class="form-control" required>
                        </div>
                        <div class="col-md-2">
                            <label for="off_res_age" class="form-label fw-semibold">Age</label>
                            <input type="number" id="off_res_age" name="age" class="form-control bg-light fw-bold text-center" readonly value="0">
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_gender" class="form-label fw-bold">Gender <span class="text-danger">*</span></label>
                            <select id="off_res_gender" name="gender" class="form-select" required>
                                <option value="">-- Select --</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_civil" class="form-label fw-semibold">Civil Status</label>
                            <select id="off_res_civil" name="civil_status" class="form-select">
                                <option value="Single">Single</option>
                                <option value="Married">Married</option>
                                <option value="Solo Parent">Solo Parent</option>
                                <option value="Widowed">Widowed</option>
                                <option value="Separated">Separated</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_contact" class="form-label fw-semibold">Contact Number</label>
                            <input type="text" id="off_res_contact" name="contact_no" class="form-control" placeholder="09XX-XXX-XXXX">
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_blood" class="form-label fw-semibold">Blood Type</label>
                            <select id="off_res_blood" name="blood_type" class="form-select">
                                <option value="">Unknown</option>
                                <option value="A+">A+</option><option value="A-">A-</option>
                                <option value="B+">B+</option><option value="B-">B-</option>
                                <option value="AB+">AB+</option><option value="AB-">AB-</option>
                                <option value="O+">O+</option><option value="O-">O-</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_philhealth" class="form-label fw-semibold">PhilHealth No.</label>
                            <input type="text" id="off_res_philhealth" name="philhealth_no" class="form-control" placeholder="Optional">
                        </div>
                    </div>

                    <!-- Section C: Dedicated PWD Information Card -->
                    <div class="card pwd-highlight-card rounded-4 p-3 p-md-4 mb-4 shadow-sm">
                        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-2">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="off_res_is_pwd" name="is_pwd" value="1" style="transform: scale(1.2);">
                                <label class="form-check-label fw-bold text-success fs-6 ms-2" for="off_res_is_pwd">
                                    <i class="bi bi-person-wheelchair me-1"></i> Person with Disability (PWD)
                                </label>
                            </div>
                            <span class="badge bg-success text-white">Priority Social Services Profiling</span>
                        </div>
                        <p class="small text-muted mb-0">Toggle ON if this household member has any physical, sensory, intellectual, or psychosocial disability.</p>

                        <div id="offPwdDetailsBox" class="row g-3 mt-2 pt-3 border-top border-success-subtle d-none">
                            <div class="col-md-4">
                                <label for="off_res_pwd_type" class="form-label fw-bold text-success">Type of Disability <span class="text-danger">*</span></label>
                                <select id="off_res_pwd_type" name="pwd_type" class="form-select">
                                    <option value="">-- Select Disability Type --</option>
                                    <option value="Physical / Orthopedic Disability">Physical / Orthopedic Disability</option>
                                    <option value="Visual Impairment">Visual Impairment / Blindness</option>
                                    <option value="Hearing Impairment">Hearing Impairment / Deafness</option>
                                    <option value="Speech and Language Impairment">Speech &amp; Language Impairment</option>
                                    <option value="Psychosocial Disability">Psychosocial Disability</option>
                                    <option value="Intellectual Disability">Intellectual Disability</option>
                                    <option value="Learning Disability">Learning Disability</option>
                                    <option value="Chronic Illness">Disability due to Chronic Illness</option>
                                    <option value="Multiple Disabilities">Multiple Disabilities</option>
                                    <option value="Other">Other Disability</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="off_res_pwd_id" class="form-label fw-bold text-success">PWD ID Number (if issued)</label>
                                <input type="text" id="off_res_pwd_id" name="pwd_id_no" class="form-control" placeholder="e.g. PWD-DUM-2026-0001">
                            </div>
                            <div class="col-md-4">
                                <label for="off_res_pwd_assist" class="form-label fw-semibold text-success">Assistive Device / Care Needs</label>
                                <input type="text" id="off_res_pwd_assist" name="pwd_assistive_needs" class="form-control" placeholder="e.g. Wheelchair, Cane, Hearing Aid, Maintenance Meds">
                            </div>
                            <div class="col-md-6">
                                <label for="off_res_pwd_photo" class="form-label fw-semibold small text-muted"><i class="bi bi-camera me-1"></i>PWD ID Photo (Optional, saved offline)</label>
                                <input type="file" id="off_res_pwd_photo" accept="image/*" capture="environment" class="form-control form-control-sm">
                            </div>
                        </div>
                    </div>

                    <!-- Section D: Socio-Economic & Vulnerability Profiling -->
                    <h6 class="fw-bold text-success border-bottom pb-2 mb-3"><i class="bi bi-wallet2 me-1"></i>3. Socio-Economic &amp; Social Welfare Eligibility</h6>
                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label for="off_res_emp" class="form-label fw-semibold">Employment Status</label>
                            <select id="off_res_emp" name="employment_status" class="form-select">
                                <option value="Unemployed">Unemployed</option>
                                <option value="Employed">Employed</option>
                                <option value="Self-Employed">Self-Employed / Farming / Fishing</option>
                                <option value="Student">Student</option>
                                <option value="Retired">Retired</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_occ" class="form-label fw-semibold">Occupation / Livelihood</label>
                            <input type="text" id="off_res_occ" name="occupation" class="form-control" placeholder="e.g. Farmer, Fisherman, Vendor">
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_edu" class="form-label fw-semibold">Highest Education</label>
                            <select id="off_res_edu" name="education_level" class="form-select">
                                <option value="">-- Select --</option>
                                <option value="No Formal Education">No Formal Education</option>
                                <option value="Elementary Level">Elementary Level</option>
                                <option value="Elementary Graduate">Elementary Graduate</option>
                                <option value="High School Level">High School Level</option>
                                <option value="High School Graduate">High School Graduate</option>
                                <option value="Vocational / Technical">Vocational / Technical</option>
                                <option value="College Level">College Level</option>
                                <option value="College Graduate">College Graduate</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_income" class="form-label fw-semibold">Est. Monthly Income (PHP)</label>
                            <input type="number" step="0.01" min="0" id="off_res_income" name="monthly_income" class="form-control" placeholder="0.00">
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_income_src" class="form-label fw-semibold">Primary Income Source</label>
                            <input type="text" id="off_res_income_src" name="income_source" class="form-control" placeholder="e.g. Daily Labor, Rice Farming">
                        </div>
                        <div class="col-md-4">
                            <label for="off_res_med" class="form-label fw-semibold">Medical Conditions / Health Notes</label>
                            <input type="text" id="off_res_med" name="medical_conditions" class="form-control" placeholder="e.g. Hypertension, Pregnant, Diabetes">
                        </div>

                        <!-- Vulnerability Checkboxes -->
                        <div class="col-12">
                            <div class="row g-2 mt-1">
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_indigent" name="is_indigent" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_indigent">Indigent</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_senior" name="is_senior" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_senior">Senior (60+)</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_solo" name="is_solo_parent" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_solo">Solo Parent</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_4ps" name="is_4ps" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_4ps">4Ps Member</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_student" name="is_student" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_student">Student</label>
                                    </div>
                                </div>
                                <div class="col-6 col-md-4 col-lg-2">
                                    <div class="form-check form-switch p-2 ps-5 bg-light rounded-3 border">
                                        <input class="form-check-input" type="checkbox" id="off_res_voter" name="is_voter" value="1">
                                        <label class="form-check-label small fw-bold" for="off_res_voter">Voter</label>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Optional IDs for selected categories -->
                        <div class="col-md-3">
                            <label for="off_res_senior_id" class="form-label small text-muted">OSCA / Senior ID No.</label>
                            <input type="text" id="off_res_senior_id" name="senior_id_no" class="form-control form-control-sm" placeholder="If Senior Citizen">
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_4ps_id" class="form-label small text-muted">4Ps Household ID</label>
                            <input type="text" id="off_res_4ps_id" name="four_ps_id_no" class="form-control form-control-sm" placeholder="If 4Ps Member">
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_solo_id" class="form-label small text-muted">Solo Parent ID No.</label>
                            <input type="text" id="off_res_solo_id" name="solo_parent_id_no" class="form-control form-control-sm" placeholder="If Solo Parent">
                        </div>
                        <div class="col-md-3">
                            <label for="off_res_precinct" class="form-label small text-muted">Precinct No.</label>
                            <input type="text" id="off_res_precinct" name="precinct_no" class="form-control form-control-sm" placeholder="If Registered Voter">
                        </div>
                    </div>
                </div>
                <div class="card-footer bg-light py-3 px-4 d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
                    <span class="small text-muted"><i class="bi bi-shield-check text-success me-1"></i>Duplicate prevention ensures this resident will never be double-saved on sync.</span>
                    <button type="submit" class="btn btn-success btn-lg fw-bold px-4">
                        <i class="bi bi-person-check-fill me-1"></i> Save Resident Profile Locally
                    </button>
                </div>
            </form>
        </div>

        <!-- ======================================================= -->
        <!-- TAB 3: LOCAL OFFLINE QUEUE & SYNC CENTER                -->
        <!-- ======================================================= -->
        <div class="tab-pane fade" id="tab-queue" role="tabpanel">
            <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
                <div class="card-header bg-white py-3 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h5 class="fw-bold text-dark mb-0"><i class="bi bi-database-check text-success me-2"></i>Device Offline Queue &amp; Sync History</h5>
                        <small class="text-muted">All records are persisted safely in this device's IndexedDB storage until confirmed by the central database.</small>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="button" id="btnQueueSyncNow" class="btn btn-sm btn-success fw-bold">
                            <i class="bi bi-cloud-arrow-up me-1"></i> Sync All Pending
                        </button>
                        <button type="button" id="btnClearSynced" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-broom me-1"></i> Clear Synced
                        </button>
                    </div>
                </div>
                <div class="card-body p-3 p-md-4">
                    <h6 class="fw-bold text-success mb-2"><i class="bi bi-houses me-1"></i>Offline Household Visits (<span id="queueHhCount">0</span>)</h6>
                    <div class="table-responsive mb-4">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light small text-uppercase">
                                <tr>
                                    <th>Local / Assigned HH No.</th>
                                    <th>Address</th>
                                    <th>Members &amp; Dwelling</th>
                                    <th>Collected</th>
                                    <th>Sync Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody id="queueHouseholdsBody">
                                <tr><td colspan="6" class="text-center text-muted py-3">No offline household records stored on this device.</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <h6 class="fw-bold text-primary mb-2"><i class="bi bi-people me-1"></i>Offline Resident &amp; PWD Profiles (<span id="queueResCount">0</span>)</h6>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light small text-uppercase">
                                <tr>
                                    <th>Resident Name</th>
                                    <th>Household &amp; Address</th>
                                    <th>PWD / Sectors</th>
                                    <th>Collected</th>
                                    <th>Sync Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody id="queueResidentsBody">
                                <tr><td colspan="6" class="text-center text-muted py-3">No offline resident records stored on this device.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
window.BFMS_EXISTING_HOUSEHOLDS = <?= json_encode($existingHouseholds, JSON_UNESCAPED_UNICODE) ?>;

document.addEventListener('DOMContentLoaded', function () {
    const api = window.BFMSOffline;
    if (!api) return;

    // Cache server households in IndexedDB so they remain available offline
    if (Array.isArray(window.BFMS_EXISTING_HOUSEHOLDS) && window.BFMS_EXISTING_HOUSEHOLDS.length > 0) {
        api.setMeta('server_households', window.BFMS_EXISTING_HOUSEHOLDS);
    }

    // 1. Connection & Queue UI Renderer
    async function renderOfflineDashboard() {
        const online = navigator.onLine;
        const banner = document.getElementById('offlineConnectionBanner');
        const iconWrap = document.getElementById('offlineBannerIconWrap');
        const icon = document.getElementById('offlineBannerIcon');
        const title = document.getElementById('offlineBannerTitle');
        const subtitle = document.getElementById('offlineBannerSubtitle');

        if (banner) {
            banner.classList.toggle('alert-success', online);
            banner.classList.toggle('alert-warning', !online);
        }
        if (iconWrap) {
            iconWrap.classList.toggle('bg-success', online);
            iconWrap.classList.toggle('bg-warning', !online);
            iconWrap.classList.toggle('text-white', online);
            iconWrap.classList.toggle('text-dark', !online);
        }
        if (icon) {
            icon.className = online ? 'bi bi-wifi fs-5' : 'bi bi-wifi-off fs-5';
        }
        if (title) {
            title.textContent = online ? 'Online — Auto-Sync Active' : 'Offline Mode — Saving Locally on Device';
        }
        if (subtitle) {
            subtitle.textContent = online
                ? 'Connected to the central server. Any locally collected BHW records synchronize automatically without duplicates.'
                : 'No internet signal detected. Continue visiting households and encoding residents/PWDs — all data is safely stored on this device and will auto-sync once online.';
        }

        const counts = await api.getPendingCounts();
        const lastSync = await api.getMeta('last_sync_at');

        document.getElementById('statPendingTotal').textContent = counts.pendingTotal;
        document.getElementById('statSyncedTotal').textContent = counts.syncedTotal;
        document.getElementById('statLastSync').textContent = lastSync
            ? 'Last sync: ' + new Date(lastSync).toLocaleTimeString()
            : 'Last sync: Not yet';

        const tabBadge = document.getElementById('tabQueueBadge');
        const btnBadge = document.getElementById('btnSyncCountBadge');
        [tabBadge, btnBadge].forEach((b) => {
            if (!b) return;
            b.textContent = counts.pendingTotal;
            b.classList.toggle('d-none', counts.pendingTotal === 0);
        });

        await populateHouseholdDropdown(counts.households);
        renderQueueTables(counts.households, counts.residents);
    }

    async function populateHouseholdDropdown(offlineHouseholds) {
        const sel = document.getElementById('off_res_hh_select');
        if (!sel) return;
        const currentVal = sel.value;
        const serverHouseholds = (await api.getMeta('server_households')) || window.BFMS_EXISTING_HOUSEHOLDS || [];

        let html = '<option value="">-- Optional / Select Household --</option>';
        if (offlineHouseholds.length > 0) {
            html += '<optgroup label="Recorded Offline on This Device">';
            offlineHouseholds.slice().reverse().forEach((h) => {
                const displayNo = h.server_household_no || h.household_no;
                const val = 'offline:' + h.client_uuid;
                html += `<option value="${api.escapeHtml(val)}" data-address="${api.escapeHtml(h.address_line)}" data-hhno="${api.escapeHtml(displayNo)}">${api.escapeHtml(displayNo)} &bull; ${api.escapeHtml(h.address_line)}</option>`;
            });
            html += '</optgroup>';
        }
        if (serverHouseholds.length > 0) {
            html += '<optgroup label="Existing Households in Sitio">';
            serverHouseholds.forEach((h) => {
                const val = 'server:' + h.household_no;
                const label = h.household_no + (h.head_resident_name ? ' • ' + h.head_resident_name : '') + ' (' + h.address_line + ')';
                html += `<option value="${api.escapeHtml(val)}" data-address="${api.escapeHtml(h.address_line)}" data-hhno="${api.escapeHtml(h.household_no)}">${api.escapeHtml(label)}</option>`;
            });
            html += '</optgroup>';
        }
        sel.innerHTML = html;
        if (currentVal) sel.value = currentVal;
    }

    function statusBadgeHtml(status, msg) {
        const safeMsg = api.escapeHtml(msg || '');
        if (status === 'synced') {
            return `<span class="badge bg-success-subtle text-success border border-success" title="${safeMsg}"><i class="bi bi-check-circle me-1"></i>Synced</span>`;
        }
        if (status === 'duplicate_skipped') {
            return `<span class="badge bg-info-subtle text-info-emphasis border border-info" title="${safeMsg}"><i class="bi bi-shield-check me-1"></i>Matched Existing</span>`;
        }
        if (status === 'syncing') {
            return `<span class="badge bg-primary-subtle text-primary border border-primary"><i class="bi bi-arrow-repeat me-1"></i>Syncing...</span>`;
        }
        if (status === 'error') {
            return `<span class="badge bg-danger-subtle text-danger border border-danger" title="${safeMsg}"><i class="bi bi-exclamation-triangle me-1"></i>Retry Needed</span><div class="small text-danger mt-1">${safeMsg}</div>`;
        }
        return `<span class="badge bg-warning-subtle text-warning-emphasis border border-warning" title="${safeMsg}"><i class="bi bi-clock-history me-1"></i>Pending Sync</span>`;
    }

    function renderQueueTables(households, residents) {
        document.getElementById('queueHhCount').textContent = households.length;
        document.getElementById('queueResCount').textContent = residents.length;

        const hhBody = document.getElementById('queueHouseholdsBody');
        if (households.length === 0) {
            hhBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No offline household records stored on this device.</td></tr>';
        } else {
            hhBody.innerHTML = households.slice().reverse().map((h) => {
                const code = h.server_household_no || h.household_no;
                const canDelete = (h.sync_status === 'pending' || h.sync_status === 'error');
                return `<tr>
                    <td class="font-monospace fw-bold small">${api.escapeHtml(code)}</td>
                    <td class="small">${api.escapeHtml(h.address_line)}</td>
                    <td class="small">${h.total_members} member(s) &bull; ${api.escapeHtml(h.house_structure)}</td>
                    <td class="small text-muted">${new Date(h.collected_at).toLocaleString()}</td>
                    <td>${statusBadgeHtml(h.sync_status, h.sync_message)}</td>
                    <td class="text-end">
                        ${canDelete ? `<button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 btn-del-hh" data-id="${api.escapeHtml(h.client_uuid)}"><i class="bi bi-trash"></i></button>` : '<span class="text-muted small">&mdash;</span>'}
                    </td>
                </tr>`;
            }).join('');
        }

        const resBody = document.getElementById('queueResidentsBody');
        if (residents.length === 0) {
            resBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-3">No offline resident records stored on this device.</td></tr>';
        } else {
            resBody.innerHTML = residents.slice().reverse().map((r) => {
                const fullName = [r.first_name, r.middle_name, r.last_name, r.suffix].filter(Boolean).join(' ');
                const badges = [];
                if (r.is_pwd) badges.push(`<span class="badge bg-primary">PWD${r.pwd_type ? ': ' + api.escapeHtml(r.pwd_type) : ''}</span>`);
                if (r.is_senior) badges.push('<span class="badge bg-info text-dark">Senior</span>');
                if (r.is_indigent) badges.push('<span class="badge bg-warning text-dark">Indigent</span>');
                if (r.is_solo_parent) badges.push('<span class="badge bg-danger">Solo Parent</span>');
                if (r.is_4ps) badges.push('<span class="badge bg-success">4Ps</span>');
                const canDelete = (r.sync_status === 'pending' || r.sync_status === 'error');
                return `<tr>
                    <td class="fw-bold small">${api.escapeHtml(fullName)}${r.server_resident_code ? '<div class="font-monospace text-success">' + api.escapeHtml(r.server_resident_code) + '</div>' : ''}</td>
                    <td class="small">${api.escapeHtml(r.household_no || 'Linked')}<div class="text-muted">${api.escapeHtml(r.address_line)}</div></td>
                    <td class="small">${badges.length ? badges.join(' ') : '<span class="text-muted">General</span>'}</td>
                    <td class="small text-muted">${new Date(r.collected_at).toLocaleString()}</td>
                    <td>${statusBadgeHtml(r.sync_status, r.sync_message)}</td>
                    <td class="text-end">
                        ${canDelete ? `<button type="button" class="btn btn-xs btn-outline-danger py-0 px-2 btn-del-res" data-id="${api.escapeHtml(r.client_uuid)}"><i class="bi bi-trash"></i></button>` : '<span class="text-muted small">&mdash;</span>'}
                    </td>
                </tr>`;
            }).join('');
        }
    }

    // 2. Quick Tags for Household Notes
    document.querySelectorAll('.off-tag-btn').forEach((btn) => {
        btn.addEventListener('click', function () {
            const area = document.getElementById('off_hh_notes');
            const tag = this.getAttribute('data-tag');
            area.value = area.value.trim() ? area.value.trim() + ' ' + tag : tag;
        });
    });

    // 3. Household Form Submission
    let hhSaveAndGoToResident = true;
    document.getElementById('btnSaveHhOnly').addEventListener('click', () => {
        hhSaveAndGoToResident = false;
        document.getElementById('offlineHouseholdForm').requestSubmit();
    });

    document.getElementById('offlineHouseholdForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        const goNext = hhSaveAndGoToResident;
        hhSaveAndGoToResident = true;

        const fd = new FormData(this);
        const houseFile = document.getElementById('off_hh_photo')?.files?.[0];
        const docFile = document.getElementById('off_hh_doc_photo')?.files?.[0];
        const [housePhotoData, docPhotoData] = await Promise.all([
            api.compressImageToDataUrl(houseFile),
            api.compressImageToDataUrl(docFile)
        ]);

        const saved = await api.saveHouseholdLocally({
            address_line: fd.get('address_line'),
            total_members: fd.get('total_members'),
            house_structure: fd.get('house_structure'),
            sanitation_facility: fd.get('sanitation_facility'),
            water_source: fd.get('water_source'),
            electricity_access: fd.get('electricity_access') ? 1 : 0,
            waste_management: fd.get('waste_management'),
            bhw_notes: fd.get('bhw_notes'),
            house_photo_data: housePhotoData,
            bhw_doc_photo_data: docPhotoData
        });

        this.reset();
        await renderOfflineDashboard();
        api.showToast('Household Saved Locally', 'Recorded ' + saved.household_no + ' on device storage.', 'success');

        if (navigator.onLine) {
            api.syncPendingData({ silent: false });
        }

        if (goNext) {
            const hhSel = document.getElementById('off_res_hh_select');
            if (hhSel) {
                hhSel.value = 'offline:' + saved.client_uuid;
                document.getElementById('off_res_address').value = saved.address_line;
            }
            const resTabBtn = document.getElementById('tab-res-btn');
            if (resTabBtn && typeof bootstrap !== 'undefined') {
                bootstrap.Tab.getOrCreateInstance(resTabBtn).show();
            }
        }
    });

    // 4. Household Dropdown Auto-fill Address
    document.getElementById('off_res_hh_select').addEventListener('change', function () {
        const opt = this.options[this.selectedIndex];
        if (opt && opt.dataset.address) {
            document.getElementById('off_res_address').value = opt.dataset.address;
        }
    });

    // 5. DOB -> Age + Auto Senior Flag
    document.getElementById('off_res_dob').addEventListener('change', function () {
        if (!this.value) return;
        const dob = new Date(this.value);
        const now = new Date();
        let age = now.getFullYear() - dob.getFullYear();
        const m = now.getMonth() - dob.getMonth();
        if (m < 0 || (m === 0 && now.getDate() < dob.getDate())) age--;
        age = Math.max(0, age);
        document.getElementById('off_res_age').value = age;
        document.getElementById('off_res_senior').checked = (age >= 60);
    });

    // 6. PWD Toggle
    const pwdChk = document.getElementById('off_res_is_pwd');
    const pwdBox = document.getElementById('offPwdDetailsBox');
    const pwdType = document.getElementById('off_res_pwd_type');
    pwdChk.addEventListener('change', function () {
        pwdBox.classList.toggle('d-none', !this.checked);
        pwdType.required = this.checked;
    });

    // 7. Resident & PWD Form Submission
    document.getElementById('offlineResidentForm').addEventListener('submit', async function (e) {
        e.preventDefault();
        const fd = new FormData(this);
        const hhSelVal = document.getElementById('off_res_hh_select').value;
        let householdClientUuid = null;
        let householdNo = '';
        if (hhSelVal.startsWith('offline:')) {
            householdClientUuid = hhSelVal.slice('offline:'.length);
            const opt = document.getElementById('off_res_hh_select').selectedOptions[0];
            householdNo = opt ? (opt.dataset.hhno || '') : '';
        } else if (hhSelVal.startsWith('server:')) {
            householdNo = hhSelVal.slice('server:'.length);
        }

        const pwdFile = document.getElementById('off_res_pwd_photo')?.files?.[0];
        const pwdPhotoData = await api.compressImageToDataUrl(pwdFile);

        const assistive = (fd.get('pwd_assistive_needs') || '').trim();
        let medNotes = (fd.get('medical_conditions') || '').trim();
        if (assistive) {
            medNotes = medNotes ? (medNotes + ' | PWD Assistive Needs: ' + assistive) : ('PWD Assistive Needs: ' + assistive);
        }

        const ageVal = Number(fd.get('age') || 0);
        const isHead = fd.get('is_head_of_family') ? 1 : (fd.get('family_role') === 'Head' ? 1 : 0);

        const saved = await api.saveResidentLocally({
            household_client_uuid: householdClientUuid,
            household_no: householdNo,
            address_line: fd.get('address_line'),
            family_role: isHead ? 'Head' : (fd.get('family_role') || 'Member'),
            is_head_of_family: isHead,
            first_name: fd.get('first_name'),
            middle_name: fd.get('middle_name'),
            last_name: fd.get('last_name'),
            suffix: fd.get('suffix'),
            birth_date: fd.get('birth_date'),
            age: ageVal,
            gender: fd.get('gender'),
            civil_status: fd.get('civil_status'),
            contact_no: fd.get('contact_no'),
            blood_type: fd.get('blood_type'),
            philhealth_no: fd.get('philhealth_no'),
            is_pwd: fd.get('is_pwd') ? 1 : 0,
            pwd_type: fd.get('pwd_type'),
            pwd_id_no: fd.get('pwd_id_no'),
            pwd_id_photo_data: pwdPhotoData,
            is_indigent: fd.get('is_indigent') ? 1 : 0,
            monthly_income: fd.get('monthly_income'),
            income_source: fd.get('income_source'),
            is_senior: (fd.get('is_senior') || ageVal >= 60) ? 1 : 0,
            senior_id_no: fd.get('senior_id_no'),
            is_solo_parent: fd.get('is_solo_parent') ? 1 : 0,
            solo_parent_id_no: fd.get('solo_parent_id_no'),
            is_4ps: fd.get('is_4ps') ? 1 : 0,
            four_ps_id_no: fd.get('four_ps_id_no'),
            is_student: fd.get('is_student') ? 1 : 0,
            is_youth: (ageVal >= 15 && ageVal <= 30) ? 1 : 0,
            is_voter: fd.get('is_voter') ? 1 : 0,
            precinct_no: fd.get('precinct_no'),
            employment_status: fd.get('employment_status'),
            occupation: fd.get('occupation'),
            education_level: fd.get('education_level'),
            medical_conditions: medNotes
        });

        const keepHhVal = hhSelVal;
        const keepAddr = fd.get('address_line');
        this.reset();
        pwdBox.classList.add('d-none');
        pwdType.required = false;
        // Keep current household & address selected for fast multi-member household encoding
        document.getElementById('off_res_hh_select').value = keepHhVal;
        document.getElementById('off_res_address').value = keepAddr;

        await renderOfflineDashboard();
        api.showToast('Resident Saved Locally', saved.first_name + ' ' + saved.last_name + ' saved on device.', 'success');

        if (navigator.onLine) {
            api.syncPendingData({ silent: false });
        }
    });

    // 8. Manual Sync, Backup, Clear Synced, Delete Drafts
    document.getElementById('btnManualSync').addEventListener('click', () => api.syncPendingData({ silent: false }));
    document.getElementById('btnQueueSyncNow').addEventListener('click', () => api.syncPendingData({ silent: false }));
    document.getElementById('btnExportBackup').addEventListener('click', () => api.exportBackupJson());
    document.getElementById('btnClearSynced').addEventListener('click', async () => {
        await api.clearSyncedRecords();
        await renderOfflineDashboard();
        api.showToast('History Cleared', 'Already-synced items removed from local queue display.', 'success');
    });

    document.addEventListener('click', async function (e) {
        const delHh = e.target.closest('.btn-del-hh');
        if (delHh && confirm('Delete this unsynced local household record?')) {
            await api.deleteItem(api.STORE_HOUSEHOLDS, delHh.dataset.id);
            await renderOfflineDashboard();
        }
        const delRes = e.target.closest('.btn-del-res');
        if (delRes && confirm('Delete this unsynced local resident record?')) {
            await api.deleteItem(api.STORE_RESIDENTS, delRes.dataset.id);
            await renderOfflineDashboard();
        }
    });

    window.addEventListener('bfms:queue-updated', renderOfflineDashboard);
    window.addEventListener('online', renderOfflineDashboard);
    window.addEventListener('offline', renderOfflineDashboard);

    renderOfflineDashboard();
});
</script>
