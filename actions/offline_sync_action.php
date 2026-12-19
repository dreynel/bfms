<?php
// actions/offline_sync_action.php - Idempotent JSON Sync Endpoint for BHW Offline Data Collection
require_once __DIR__ . '/../config/app.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Session expired. Please log in again to synchronize offline records.']);
    exit;
}

if (!has_role('bhw')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Only Barangay Health Workers (BHWs) can use the offline field sync endpoint.']);
    exit;
}

// Verify live active account status
$db = getDB();
$user = auth_user();
$userId = (int)$user['id'];
$bhwSitioId = (int)($user['assigned_sitio_id'] ?? 0);

$chkActive = $db->prepare("SELECT status, assigned_sitio_id FROM users WHERE id = ? LIMIT 1");
$chkActive->execute([$userId]);
$liveRow = $chkActive->fetch(PDO::FETCH_ASSOC);
if (!$liveRow || $liveRow['status'] !== 'active') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Your BHW account is deactivated.']);
    exit;
}
if (!empty($liveRow['assigned_sitio_id'])) {
    $bhwSitioId = (int)$liveRow['assigned_sitio_id'];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed. Use POST.']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid JSON sync payload.']);
    exit;
}

// Ensure idempotency sync log table exists
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS offline_sync_log (
            id INT(11) NOT NULL AUTO_INCREMENT,
            client_uuid VARCHAR(64) NOT NULL,
            entity_type ENUM('household','resident') NOT NULL,
            server_record_id INT(11) NOT NULL,
            server_code VARCHAR(60) NOT NULL,
            synced_by_user_id INT(11) DEFAULT NULL,
            synced_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP(),
            PRIMARY KEY (id),
            UNIQUE KEY uniq_client_uuid (client_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Could not initialize offline sync log table: ' . $e->getMessage()]);
    exit;
}

/**
 * Safely decode a compressed base64 data URL image and save to uploads/<subFolder>/
 */
function save_offline_base64_image($dataUrl, $subFolder, $prefix) {
    if (empty($dataUrl) || !is_string($dataUrl) || !str_starts_with($dataUrl, 'data:image/')) {
        return null;
    }
    if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,(.+)$/s', $dataUrl, $m)) {
        return null;
    }
    $ext = ($m[1] === 'jpeg') ? 'jpg' : $m[1];
    $binary = base64_decode($m[2], true);
    if ($binary === false || strlen($binary) > 5 * 1024 * 1024) {
        return null;
    }
    $targetDir = BASE_PATH . '/uploads/' . trim($subFolder, '/');
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0777, true);
    }
    $fileName = preg_replace('/[^a-zA-Z0-9_]/', '', $prefix) . uniqid() . '_' . time() . '.' . $ext;
    $targetPath = $targetDir . '/' . $fileName;
    if (@file_put_contents($targetPath, $binary) !== false) {
        return 'uploads/' . trim($subFolder, '/') . '/' . $fileName;
    }
    return null;
}

$householdsIn = is_array($payload['households'] ?? null) ? $payload['households'] : [];
$residentsIn  = is_array($payload['residents'] ?? null) ? $payload['residents'] : [];

$householdResults = [];
$residentResults  = [];
$hhUuidToServerNo = [];

$allowedStructures = ['Concrete', 'Semi-Concrete', 'Light Materials / Wood', 'Makeshift'];
$allowedSanitation = ['Water-sealed Toilet', 'Pit Latrine', 'Shared / Communal', 'No Facility'];
$allowedWater      = ['Piped Water / Tap', 'Deep Well', 'Protected Spring', 'Communal Faucet', 'Mineral/Bottled'];
$allowedWaste      = ['Barangay Garbage Collection', 'Composting', 'Segregated Disposal', 'Burning / Open'];
$allowedGender     = ['Male', 'Female', 'Other'];
$allowedCivil      = ['Single', 'Married', 'Widowed', 'Separated', 'Solo Parent'];
$allowedEmp        = ['Employed', 'Self-Employed', 'Unemployed', 'Student', 'Retired'];

$chkUuidStmt = $db->prepare("SELECT server_record_id, server_code FROM offline_sync_log WHERE client_uuid = ? LIMIT 1");
$insUuidStmt = $db->prepare("INSERT INTO offline_sync_log (client_uuid, entity_type, server_record_id, server_code, synced_by_user_id) VALUES (?, ?, ?, ?, ?)");

// =====================================================================
// 1. SYNC HOUSEHOLDS FIRST
// =====================================================================
foreach ($householdsIn as $hh) {
    $uuid = trim((string)($hh['client_uuid'] ?? ''));
    if ($uuid === '') {
        continue;
    }

    // Layer 1: Exact UUID Idempotency
    $chkUuidStmt->execute([$uuid]);
    $existingLog = $chkUuidStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingLog) {
        $hhUuidToServerNo[$uuid] = $existingLog['server_code'];
        $householdResults[$uuid] = [
            'status'       => 'already_synced',
            'household_id' => (int)$existingLog['server_record_id'],
            'household_no' => $existingLog['server_code'],
            'message'      => 'Already synchronized as ' . $existingLog['server_code']
        ];
        continue;
    }

    $sitioId = $bhwSitioId > 0 ? $bhwSitioId : (int)($hh['sitio_id'] ?? 0);
    $addressLine = trim((string)($hh['address_line'] ?? ''));
    if ($sitioId <= 0 || !isset(SITIOS_LIST[$sitioId]) || $addressLine === '') {
        $householdResults[$uuid] = [
            'status'  => 'error',
            'message' => 'Missing Sitio or Address Line.'
        ];
        continue;
    }

    $rawHhNo = trim((string)($hh['household_no'] ?? ''));
    $isTempCode = ($rawHhNo === '' || str_starts_with(strtoupper($rawHhNo), 'OFFLINE-'));
    $totalMembers = max(1, (int)($hh['total_members'] ?? 1));
    $houseStructure = in_array($hh['house_structure'] ?? '', $allowedStructures, true) ? $hh['house_structure'] : 'Concrete';
    $sanitation = in_array($hh['sanitation_facility'] ?? '', $allowedSanitation, true) ? $hh['sanitation_facility'] : 'Water-sealed Toilet';
    $waterSource = in_array($hh['water_source'] ?? '', $allowedWater, true) ? $hh['water_source'] : 'Piped Water / Tap';
    $wasteMgmt = in_array($hh['waste_management'] ?? '', $allowedWaste, true) ? $hh['waste_management'] : 'Barangay Garbage Collection';
    $electricity = !empty($hh['electricity_access']) ? 1 : 0;
    $bhwNotes = trim((string)($hh['bhw_notes'] ?? ''));

    try {
        $db->beginTransaction();

        // Layer 2: Semantic duplicate prevention
        $dupHh = null;
        if (!$isTempCode) {
            $dupStmt = $db->prepare("SELECT id, household_no FROM households WHERE household_no = ? LIMIT 1");
            $dupStmt->execute([$rawHhNo]);
            $dupHh = $dupStmt->fetch(PDO::FETCH_ASSOC);
        }
        if (!$dupHh) {
            $dupAddrStmt = $db->prepare("
                SELECT id, household_no FROM households
                WHERE sitio_id = ? AND LOWER(TRIM(address_line)) = LOWER(TRIM(?))
                  AND bhw_assessed_by_user_id = ? AND DATE(created_at) = CURDATE()
                  AND (is_archived = 0 OR is_archived IS NULL)
                LIMIT 1
            ");
            $dupAddrStmt->execute([$sitioId, $addressLine, $userId]);
            $dupHh = $dupAddrStmt->fetch(PDO::FETCH_ASSOC);
        }

        if ($dupHh) {
            $insUuidStmt->execute([$uuid, 'household', (int)$dupHh['id'], $dupHh['household_no'], $userId]);
            $db->commit();
            $hhUuidToServerNo[$uuid] = $dupHh['household_no'];
            $householdResults[$uuid] = [
                'status'       => 'duplicate_skipped',
                'household_id' => (int)$dupHh['id'],
                'household_no' => $dupHh['household_no'],
                'message'      => 'Matched existing household ' . $dupHh['household_no'] . ' (duplicate prevented)'
            ];
            continue;
        }

        $assignedHhNo = $isTempCode ? generate_household_no($db) : $rawHhNo;
        $housePhotoPath = save_offline_base64_image($hh['house_photo_data'] ?? null, 'households', 'house_off_');
        $bhwDocPath = save_offline_base64_image($hh['bhw_doc_photo_data'] ?? null, 'bhw_docs', 'bhwdoc_off_');

        $insHh = $db->prepare("
            INSERT INTO households (
                household_no, sitio_id, address_line, head_resident_name, total_members,
                house_structure, sanitation_facility, water_source, electricity_access, waste_management,
                house_photo_path, bhw_documentation_photo, bhw_notes,
                bhw_assessed_by_user_id, bhw_assessment_date
            ) VALUES (
                ?, ?, ?, NULL, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?,
                ?, NOW()
            )
        ");

        $retries = 3;
        $inserted = false;
        while (!$inserted && $retries > 0) {
            try {
                $insHh->execute([
                    $assignedHhNo, $sitioId, $addressLine, $totalMembers,
                    $houseStructure, $sanitation, $waterSource, $electricity, $wasteMgmt,
                    $housePhotoPath, $bhwDocPath, $bhwNotes,
                    $userId
                ]);
                $inserted = true;
            } catch (PDOException $pe) {
                if ($pe->getCode() == 23000) {
                    $assignedHhNo = generate_household_no($db);
                    $retries--;
                } else {
                    throw $pe;
                }
            }
        }

        $newHhId = (int)$db->lastInsertId();
        $insUuidStmt->execute([$uuid, 'household', $newHhId, $assignedHhNo, $userId]);
        $db->commit();

        $hhUuidToServerNo[$uuid] = $assignedHhNo;
        log_activity('Offline Sync Household', "Synced offline household {$assignedHhNo} in Sitio {$sitioId} by {$user['full_name']}");
        $householdResults[$uuid] = [
            'status'       => 'synced',
            'household_id' => $newHhId,
            'household_no' => $assignedHhNo,
            'message'      => 'Synced as ' . $assignedHhNo
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $householdResults[$uuid] = [
            'status'  => 'error',
            'message' => 'Sync error: ' . $e->getMessage()
        ];
    }
}

// =====================================================================
// 2. SYNC RESIDENTS & PWD PROFILES SECOND (WITH RESOLVED HOUSEHOLD NO)
// =====================================================================
foreach ($residentsIn as $res) {
    $uuid = trim((string)($res['client_uuid'] ?? ''));
    if ($uuid === '') {
        continue;
    }

    // Layer 1: Exact UUID Idempotency
    $chkUuidStmt->execute([$uuid]);
    $existingLog = $chkUuidStmt->fetch(PDO::FETCH_ASSOC);
    if ($existingLog) {
        $residentResults[$uuid] = [
            'status'        => 'already_synced',
            'resident_id'   => (int)$existingLog['server_record_id'],
            'resident_code' => $existingLog['server_code'],
            'message'       => 'Already synchronized as ' . $existingLog['server_code']
        ];
        continue;
    }

    $sitioId = $bhwSitioId > 0 ? $bhwSitioId : (int)($res['sitio_id'] ?? 0);
    $firstName = trim((string)($res['first_name'] ?? ''));
    $middleName = trim((string)($res['middle_name'] ?? ''));
    $lastName = trim((string)($res['last_name'] ?? ''));
    $suffix = trim((string)($res['suffix'] ?? ''));
    $nickname = trim((string)($res['nickname'] ?? ''));
    $birthDate = trim((string)($res['birth_date'] ?? ''));
    $addressLine = trim((string)($res['address_line'] ?? ''));

    if ($firstName === '' || $lastName === '' || $birthDate === '' || $sitioId <= 0 || !isset(SITIOS_LIST[$sitioId])) {
        $residentResults[$uuid] = [
            'status'  => 'error',
            'message' => 'First Name, Last Name, Birth Date, and valid Sitio are required.'
        ];
        continue;
    }

    // Resolve linked household number (if linked to an offline-created household)
    $householdNo = trim((string)($res['household_no'] ?? ''));
    $hhClientUuid = trim((string)($res['household_client_uuid'] ?? ''));
    if ($hhClientUuid !== '') {
        if (isset($hhUuidToServerNo[$hhClientUuid])) {
            $householdNo = $hhUuidToServerNo[$hhClientUuid];
        } else {
            $chkUuidStmt->execute([$hhClientUuid]);
            $prevHhLog = $chkUuidStmt->fetch(PDO::FETCH_ASSOC);
            if ($prevHhLog) {
                $householdNo = $prevHhLog['server_code'];
            }
        }
    }
    if ($householdNo === '' || str_starts_with(strtoupper($householdNo), 'OFFLINE-')) {
        $householdNo = null;
    }

    $age = calculate_age($birthDate);
    $gender = in_array($res['gender'] ?? '', $allowedGender, true) ? $res['gender'] : 'Male';
    $civilStatus = in_array($res['civil_status'] ?? '', $allowedCivil, true) ? $res['civil_status'] : 'Single';
    $empStatus = in_array($res['employment_status'] ?? '', $allowedEmp, true) ? $res['employment_status'] : 'Unemployed';

    $isHead = !empty($res['is_head_of_family']) ? 1 : 0;
    $familyRole = $isHead ? 'Head' : (trim((string)($res['family_role'] ?? 'Member')) ?: 'Member');
    $familyCount = max(1, (int)($res['family_members_count'] ?? 1));

    $isPwd = !empty($res['is_pwd']) ? 1 : 0;
    $pwdType = trim((string)($res['pwd_type'] ?? ''));
    $pwdIdNo = trim((string)($res['pwd_id_no'] ?? ''));

    $isSoloParent = !empty($res['is_solo_parent']) ? 1 : 0;
    $soloParentIdNo = trim((string)($res['solo_parent_id_no'] ?? ''));
    $depChildren = max(0, (int)($res['dependent_children_count'] ?? 0));

    $isIndigent = !empty($res['is_indigent']) ? 1 : 0;
    $monthlyIncome = max(0, (float)($res['monthly_income'] ?? 0));
    $incomeSource = trim((string)($res['income_source'] ?? ''));

    $isSenior = ($age >= 60 || !empty($res['is_senior'])) ? 1 : 0;
    $seniorIdNo = trim((string)($res['senior_id_no'] ?? ''));

    $is4ps = !empty($res['is_4ps']) ? 1 : 0;
    $fourPsIdNo = trim((string)($res['four_ps_id_no'] ?? ''));

    $isStudent = !empty($res['is_student']) ? 1 : 0;
    $schoolName = trim((string)($res['school_name'] ?? ''));
    $studentIdNo = trim((string)($res['student_id_no'] ?? ''));

    $isYouth = ($age >= 15 && $age <= 30) ? 1 : (!empty($res['is_youth']) ? 1 : 0);
    $isVoter = !empty($res['is_voter']) ? 1 : 0;
    $precinctNo = trim((string)($res['precinct_no'] ?? ''));

    $contactNo = trim((string)($res['contact_no'] ?? ''));
    $email = trim((string)($res['email'] ?? ''));
    $occupation = trim((string)($res['occupation'] ?? ''));
    $education = trim((string)($res['education_level'] ?? ''));
    $bloodType = trim((string)($res['blood_type'] ?? ''));
    $medicalConditions = trim((string)($res['medical_conditions'] ?? ''));
    $philhealthNo = trim((string)($res['philhealth_no'] ?? ''));
    $emergName = trim((string)($res['emergency_contact_name'] ?? ''));
    $emergNo = trim((string)($res['emergency_contact_no'] ?? ''));

    try {
        $db->beginTransaction();

        // Layer 2: Semantic duplicate prevention (same First Name + Last Name + Birth Date + Sitio)
        $dupResStmt = $db->prepare("
            SELECT id, resident_code FROM residents
            WHERE LOWER(TRIM(first_name)) = LOWER(TRIM(?))
              AND LOWER(TRIM(last_name)) = LOWER(TRIM(?))
              AND birth_date = ?
              AND sitio_id = ?
              AND (is_archived = 0 OR is_archived IS NULL)
            LIMIT 1
        ");
        $dupResStmt->execute([$firstName, $lastName, $birthDate, $sitioId]);
        $dupRes = $dupResStmt->fetch(PDO::FETCH_ASSOC);

        if ($dupRes) {
            $insUuidStmt->execute([$uuid, 'resident', (int)$dupRes['id'], $dupRes['resident_code'], $userId]);
            $db->commit();
            $residentResults[$uuid] = [
                'status'        => 'duplicate_skipped',
                'resident_id'   => (int)$dupRes['id'],
                'resident_code' => $dupRes['resident_code'],
                'household_no'  => $householdNo,
                'message'       => 'Matched existing resident ' . $dupRes['resident_code'] . ' (duplicate prevented)'
            ];
            continue;
        }

        $photoPath = save_offline_base64_image($res['photo_data'] ?? null, 'residents', 'res_off_');
        $pwdIdPhoto = $isPwd ? save_offline_base64_image($res['pwd_id_photo_data'] ?? null, 'documents', 'pwd_off_') : null;

        $residentCode = generate_resident_code($db);
        $insRes = $db->prepare("
            INSERT INTO residents (
                resident_code, first_name, middle_name, last_name, suffix, nickname,
                gender, civil_status, birth_date, age, contact_no, email, sitio_id, address_line,
                household_no, is_head_of_family, family_role, family_members_count,
                is_pwd, pwd_type, pwd_id_no, pwd_id_photo,
                is_solo_parent, solo_parent_id_no, dependent_children_count,
                is_indigent, monthly_income, income_source,
                is_senior, senior_id_no,
                is_4ps, four_ps_id_no,
                is_youth, is_student, school_name, student_id_no,
                is_voter, precinct_no,
                employment_status, occupation, education_level,
                blood_type, medical_conditions, philhealth_no,
                emergency_contact_name, emergency_contact_no,
                photo_path,
                status, registered_at, approved_at, approved_by_user_id
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?,
                ?, ?,
                ?, ?,
                ?, ?, ?, ?,
                ?, ?,
                ?, ?, ?,
                ?, ?, ?,
                ?, ?,
                ?,
                'approved', NOW(), NOW(), ?
            )
        ");

        $retries = 3;
        $inserted = false;
        while (!$inserted && $retries > 0) {
            try {
                $insRes->execute([
                    $residentCode, $firstName, $middleName, $lastName, $suffix, $nickname,
                    $gender, $civilStatus, $birthDate, $age, $contactNo, $email, $sitioId, $addressLine ?: SITIOS_LIST[$sitioId],
                    $householdNo, $isHead, $familyRole, $familyCount,
                    $isPwd, $pwdType, $pwdIdNo, $pwdIdPhoto,
                    $isSoloParent, $soloParentIdNo, $depChildren,
                    $isIndigent, $monthlyIncome, $incomeSource,
                    $isSenior, $seniorIdNo,
                    $is4ps, $fourPsIdNo,
                    $isYouth, $isStudent, $schoolName, $studentIdNo,
                    $isVoter, $precinctNo,
                    $empStatus, $occupation, $education,
                    $bloodType, $medicalConditions, $philhealthNo,
                    $emergName, $emergNo,
                    $photoPath,
                    $userId
                ]);
                $inserted = true;
            } catch (PDOException $pe) {
                if ($pe->getCode() == 23000) {
                    $residentCode = generate_resident_code($db);
                    $retries--;
                } else {
                    throw $pe;
                }
            }
        }

        $newResId = (int)$db->lastInsertId();

        if ($isHead && !empty($householdNo)) {
            $fullName = trim("$firstName $middleName $lastName $suffix");
            $db->prepare("UPDATE households SET head_resident_name = ? WHERE household_no = ?")
               ->execute([$fullName, $householdNo]);
        }

        $insUuidStmt->execute([$uuid, 'resident', $newResId, $residentCode, $userId]);
        $db->commit();

        log_activity('Offline Sync Resident', "Synced offline resident {$firstName} {$lastName} ({$residentCode})" . ($isPwd ? " [PWD: {$pwdType}]" : "") . " by {$user['full_name']}");
        $residentResults[$uuid] = [
            'status'        => 'synced',
            'resident_id'   => $newResId,
            'resident_code' => $residentCode,
            'household_no'  => $householdNo,
            'message'       => 'Synced as ' . $residentCode
        ];
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $residentResults[$uuid] = [
            'status'  => 'error',
            'message' => 'Sync error: ' . $e->getMessage()
        ];
    }
}

echo json_encode([
    'ok'         => true,
    'synced_at'  => date('c'),
    'households' => $householdResults,
    'residents'  => $residentResults
]);
exit;
