<?php
// views/officials.php - Barangay Officials & User Account Management (RBAC Enforced)
require_once __DIR__ . '/../config/app.php';

// Strict RBAC: Only Barangay Captain and Barangay Secretary may access Official & User Account Management
require_role('captain', 'secretary');

$db = getDB();
$user = auth_user();
$role = $user['role'];
$isCaptain = ($role === 'captain');
$pageTitle = 'Barangay Officials & User Account Management';

// Ensure `status` and `resignation_date` columns exist on `officials` table for older schemas
try {
    $cols = $db->query("SHOW COLUMNS FROM officials")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('status', $cols, true)) {
        $db->exec("ALTER TABLE officials ADD COLUMN status ENUM('active','inactive','resigned') DEFAULT 'active' AFTER photo");
    }
    if (!in_array('resignation_date', $cols, true)) {
        $db->exec("ALTER TABLE officials ADD COLUMN resignation_date DATE DEFAULT NULL AFTER status");
    }
} catch (Exception $e) {
    // Ignore if ALTER is not permitted; queries handle NULL status gracefully
}

/**
 * RBAC Authority Matrix for User Account Management:
 * - Barangay Captain: Full authority over Secretary, Treasurer, BHWs, and Captain records.
 * - Barangay Secretary: May manage Treasurer and BHW accounts only (cannot create/modify/deactivate Captain or Secretary).
 */
function can_manage_official_role($actorRole, $targetRole) {
    $targetRole = strtolower((string)$targetRole);
    if ($actorRole === 'captain') {
        return in_array($targetRole, ['captain', 'secretary', 'treasurer', 'bhw'], true);
    }
    if ($actorRole === 'secretary') {
        return in_array($targetRole, ['treasurer', 'bhw'], true);
    }
    return false;
}

function infer_role_from_position($position, $userRole = '') {
    if (!empty($userRole)) {
        return strtolower($userRole);
    }
    $pos = strtolower((string)$position);
    if (str_contains($pos, 'punong') || str_contains($pos, 'captain')) return 'captain';
    if (str_contains($pos, 'secretary')) return 'secretary';
    if (str_contains($pos, 'treasurer')) return 'treasurer';
    if (str_contains($pos, 'bhw') || str_contains($pos, 'health worker')) return 'bhw';
    return 'other';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = clean($_POST['action']);

    // 1. Create / Appoint Official Account (Captain, Secretary, Treasurer, or BHW per Sitio)
    if ($action === 'appoint_official') {
        $roleType  = strtolower(clean($_POST['role_type'] ?? 'bhw'));
        $fullName  = clean($_POST['full_name'] ?? '');
        $username  = clean($_POST['username'] ?? '');
        $email     = clean($_POST['email'] ?? '');
        $contactNo = clean($_POST['contact_number'] ?? '');
        $password  = $_POST['password'] ?? '';
        $sitioId   = ($roleType === 'bhw' && !empty($_POST['sitio_id'])) ? (int)$_POST['sitio_id'] : null;
        $termStart = clean($_POST['term_start'] ?? date('Y-m-d'));
        $termEnd   = clean($_POST['term_end'] ?? '2026-11-30');

        if (!can_manage_official_role($role, $roleType)) {
            set_flash('danger', 'Access denied. Your position does not have authority to create a ' . strtoupper($roleType) . ' account.');
            redirect('officials');
        }

        $allowedRoles = [
            'captain'   => ['position' => 'Punong Barangay', 'committee' => 'Executive Governance & Peace and Order'],
            'secretary' => ['position' => 'Barangay Secretary', 'committee' => 'Records & Administration'],
            'treasurer' => ['position' => 'Barangay Treasurer', 'committee' => 'Finance, Budget & Ayuda Disbursements'],
            'bhw'       => ['position' => 'Barangay Health Worker (BHW)', 'committee' => 'Sitio Health, Household & Resident Profiling'],
        ];

        if (!isset($allowedRoles[$roleType]) || $fullName === '' || $username === '' || $email === '' || $password === '') {
            set_flash('danger', 'Role, Full Name, Username, Email, and Password are required.');
            redirect('officials');
        }
        if (strlen($password) < 6) {
            set_flash('danger', 'Password must be at least 6 characters long.');
            redirect('officials');
        }
        if ($roleType === 'bhw' && (!$sitioId || !isset(SITIOS_LIST[$sitioId]))) {
            set_flash('danger', 'Please select a valid Assigned Sitio for the Barangay Health Worker (BHW).');
            redirect('officials');
        }

        $position  = $allowedRoles[$roleType]['position'];
        $committee = clean($_POST['committee'] ?? '') ?: $allowedRoles[$roleType]['committee'];

        try {
            $db->beginTransaction();

            $chkUser = $db->prepare("SELECT COUNT(*) FROM users WHERE username = ? OR email = ?");
            $chkUser->execute([$username, $email]);
            if ((int)$chkUser->fetchColumn() > 0) {
                throw new Exception('Username or Email is already in use.');
            }

            $deactivatedNames = [];
            if ($roleType === 'treasurer' && !empty($_POST['deactivate_previous_treasurer'])) {
                $today = date('Y-m-d');
                $prevTreasStmt = $db->query("
                    SELECT o.id AS official_id, o.user_id, COALESCE(o.official_name, u.full_name) AS full_name
                    FROM officials o
                    LEFT JOIN users u ON o.user_id = u.id
                    WHERE o.position LIKE '%Treasurer%' AND (o.status = 'active' OR o.status IS NULL)
                ");
                foreach ($prevTreasStmt->fetchAll(PDO::FETCH_ASSOC) as $pt) {
                    if ((int)$pt['user_id'] === (int)$user['id']) continue;
                    $db->prepare("UPDATE officials SET status = 'resigned', resignation_date = ?, term_end = ? WHERE id = ?")
                       ->execute([$today, $today, (int)$pt['official_id']]);
                    if (!empty($pt['user_id'])) {
                        $db->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([(int)$pt['user_id']]);
                    }
                    $deactivatedNames[] = $pt['full_name'];
                }
                $db->prepare("UPDATE users SET status = 'suspended' WHERE role = 'treasurer' AND status = 'active' AND id != ?")
                   ->execute([(int)$user['id']]);
            }

            if ($roleType === 'secretary' && $isCaptain && !empty($_POST['deactivate_previous_secretary'])) {
                $today = date('Y-m-d');
                $prevSecStmt = $db->query("
                    SELECT o.id AS official_id, o.user_id, COALESCE(o.official_name, u.full_name) AS full_name
                    FROM officials o
                    LEFT JOIN users u ON o.user_id = u.id
                    WHERE o.position LIKE '%Secretary%' AND (o.status = 'active' OR o.status IS NULL)
                ");
                foreach ($prevSecStmt->fetchAll(PDO::FETCH_ASSOC) as $ps) {
                    if ((int)$ps['user_id'] === (int)$user['id']) continue;
                    $db->prepare("UPDATE officials SET status = 'inactive', term_end = ? WHERE id = ?")
                       ->execute([$today, (int)$ps['official_id']]);
                    if (!empty($ps['user_id'])) {
                        $db->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([(int)$ps['user_id']]);
                    }
                    $deactivatedNames[] = $ps['full_name'];
                }
                $db->prepare("UPDATE users SET status = 'suspended' WHERE role = 'secretary' AND status = 'active' AND id != ?")
                   ->execute([(int)$user['id']]);
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $insUser = $db->prepare("
                INSERT INTO users (username, email, password_hash, role, full_name, contact_number, status, assigned_sitio_id)
                VALUES (?, ?, ?, ?, ?, ?, 'active', ?)
            ");
            $insUser->execute([$username, $email, $hash, $roleType, $fullName, $contactNo, $sitioId]);
            $newUserId = (int)$db->lastInsertId();

            $insOff = $db->prepare("
                INSERT INTO officials (user_id, official_name, position, committee, contact_number, email, sitio_id, term_start, term_end, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
            ");
            $insOff->execute([$newUserId, $fullName, $position, $committee, $contactNo, $email, $sitioId, $termStart ?: null, $termEnd ?: null]);

            if ($roleType === 'captain') {
                $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('captain_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")
                   ->execute([$fullName, $fullName]);
            } elseif ($roleType === 'treasurer') {
                $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('treasurer_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")
                   ->execute([$fullName, $fullName]);
            } elseif ($roleType === 'secretary') {
                $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('secretary_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")
                   ->execute([$fullName, $fullName]);
            }

            $db->commit();
            $deactNote = !empty($deactivatedNames) ? ' Deactivated previous account(s): ' . implode(', ', $deactivatedNames) . '.' : '';
            log_activity('Create Official Account', "Created {$position}: {$fullName} (username: {$username}) by {$user['full_name']}.{$deactNote}");
            set_flash('success', "<strong>" . htmlspecialchars($fullName) . "</strong> has been assigned as <strong>{$position}</strong> and their account access is now active!" . ($deactNote ? ' <br><small>' . htmlspecialchars($deactNote) . '</small>' : ''));
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to create official account: ' . $e->getMessage());
        }
        redirect('officials');
    }

    // 2. Edit Official / Manage Account Access (Profile, Username, Email, Password, Sitio, Status)
    if ($action === 'edit_official') {
        $officialId    = (int)($_POST['official_id'] ?? 0);
        $linkedUid     = (int)($_POST['user_id'] ?? 0);
        $fullName      = clean($_POST['full_name'] ?? '');
        $newUsername   = clean($_POST['username'] ?? '');
        $email         = clean($_POST['email'] ?? '');
        $contactNo     = clean($_POST['contact_number'] ?? '');
        $committee     = clean($_POST['committee'] ?? '');
        $sitioId       = !empty($_POST['sitio_id']) ? (int)$_POST['sitio_id'] : null;
        $termStart     = clean($_POST['term_start'] ?? '');
        $termEnd       = clean($_POST['term_end'] ?? '');
        $newPass       = $_POST['new_password'] ?? '';
        $accountStatus = clean($_POST['account_status'] ?? '');

        if ($fullName === '' || $email === '') {
            set_flash('danger', 'Full Name and Email are required.');
            redirect('officials');
        }
        if ($newPass !== '' && strlen($newPass) < 6) {
            set_flash('danger', 'New password must be at least 6 characters long.');
            redirect('officials');
        }

        // Determine target role from database for strict server-side RBAC enforcement
        $targetRole = '';
        if ($linkedUid > 0) {
            $uStmt = $db->prepare("SELECT role, status FROM users WHERE id = ?");
            $uStmt->execute([$linkedUid]);
            $uInfo = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uInfo) {
                $targetRole = $uInfo['role'];
            }
        }
        if ($targetRole === '' && $officialId > 0) {
            $oStmt = $db->prepare("SELECT position FROM officials WHERE id = ?");
            $oStmt->execute([$officialId]);
            $targetRole = infer_role_from_position($oStmt->fetchColumn());
        }

        if (!can_manage_official_role($role, $targetRole)) {
            set_flash('danger', 'Access denied. Only the Barangay Captain can modify this official account.');
            redirect('officials');
        }

        if ($linkedUid === (int)$user['id'] && $accountStatus === 'suspended') {
            set_flash('danger', 'You cannot deactivate your own currently logged-in account.');
            redirect('officials');
        }

        try {
            $db->beginTransaction();

            if ($linkedUid > 0) {
                // Check uniqueness for email and optional username change
                $dupSql = "SELECT COUNT(*) FROM users WHERE (email = ?" . ($newUsername !== '' ? " OR username = ?" : "") . ") AND id != ?";
                $dupParams = $newUsername !== '' ? [$email, $newUsername, $linkedUid] : [$email, $linkedUid];
                $dupStmt = $db->prepare($dupSql);
                $dupStmt->execute($dupParams);
                if ((int)$dupStmt->fetchColumn() > 0) {
                    throw new Exception('That username or email address is already assigned to another user.');
                }

                $finalStatus = in_array($accountStatus, ['active', 'suspended'], true) ? $accountStatus : null;
                if ($newUsername !== '') {
                    $updUser = $db->prepare("UPDATE users SET username = ?, full_name = ?, email = ?, contact_number = ?, assigned_sitio_id = ? WHERE id = ?");
                    $updUser->execute([$newUsername, $fullName, $email, $contactNo, ($targetRole === 'bhw' ? $sitioId : null), $linkedUid]);
                } else {
                    $updUser = $db->prepare("UPDATE users SET full_name = ?, email = ?, contact_number = ?, assigned_sitio_id = ? WHERE id = ?");
                    $updUser->execute([$fullName, $email, $contactNo, ($targetRole === 'bhw' ? $sitioId : null), $linkedUid]);
                }

                if ($finalStatus !== null && $linkedUid !== (int)$user['id']) {
                    $db->prepare("UPDATE users SET status = ? WHERE id = ?")->execute([$finalStatus, $linkedUid]);
                }

                if ($newPass !== '') {
                    $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?")
                       ->execute([password_hash($newPass, PASSWORD_DEFAULT), $linkedUid]);
                }

                if ($targetRole === 'captain') {
                    $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('captain_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$fullName, $fullName]);
                } elseif ($targetRole === 'secretary') {
                    $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('secretary_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$fullName, $fullName]);
                } elseif ($targetRole === 'treasurer') {
                    $db->prepare("INSERT INTO system_settings (setting_key, setting_value) VALUES ('treasurer_name', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$fullName, $fullName]);
                }
            }

            if ($officialId > 0) {
                $db->prepare("
                    UPDATE officials
                    SET official_name = ?, email = ?, contact_number = ?, committee = ?, sitio_id = ?, term_start = ?, term_end = ?
                    WHERE id = ?
                ")->execute([$fullName, $email, $contactNo, $committee, ($targetRole === 'bhw' ? $sitioId : null), $termStart ?: null, $termEnd ?: null, $officialId]);

                if (in_array($accountStatus, ['active', 'suspended'], true) && $linkedUid !== (int)$user['id']) {
                    $offStatus = ($accountStatus === 'active') ? 'active' : 'inactive';
                    $db->prepare("UPDATE officials SET status = ? WHERE id = ?")->execute([$offStatus, $officialId]);
                }
            } elseif ($linkedUid > 0 && $targetRole === 'bhw') {
                $offStatus = ($accountStatus === 'suspended') ? 'inactive' : 'active';
                $db->prepare("
                    INSERT INTO officials (user_id, official_name, position, committee, contact_number, email, sitio_id, term_start, term_end, status)
                    VALUES (?, ?, 'Barangay Health Worker (BHW)', ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$linkedUid, $fullName, $committee ?: 'Sitio Health & Resident Profiling', $contactNo, $email, $sitioId, $termStart ?: null, $termEnd ?: null, $offStatus]);
            }

            $db->commit();
            log_activity('Update Official Account', "Updated official account & access for {$fullName} ({$targetRole}) by {$user['full_name']}.");
            set_flash('success', "Account and profile for <strong>" . htmlspecialchars($fullName) . "</strong> has been updated.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to update account: ' . $e->getMessage());
        }
        redirect('officials');
    }

    // 3. Quick Activate / Deactivate Account Access
    if ($action === 'toggle_account_status') {
        $officialId = (int)($_POST['official_id'] ?? 0);
        $linkedUid  = (int)($_POST['user_id'] ?? 0);
        $newState   = clean($_POST['target_state'] ?? ''); // 'active' or 'suspended'

        if (!in_array($newState, ['active', 'suspended'], true)) {
            set_flash('danger', 'Invalid account status action.');
            redirect('officials');
        }
        if ($linkedUid > 0 && $linkedUid === (int)$user['id'] && $newState === 'suspended') {
            set_flash('danger', 'You cannot deactivate your own currently logged-in account.');
            redirect('officials');
        }

        // Verify target role from DB
        $targetRole = '';
        $targetName = 'Official';
        if ($linkedUid > 0) {
            $uStmt = $db->prepare("SELECT role, full_name FROM users WHERE id = ?");
            $uStmt->execute([$linkedUid]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $targetRole = $uRow['role'];
                $targetName = $uRow['full_name'];
            }
        }
        if ($targetRole === '' && $officialId > 0) {
            $oStmt = $db->prepare("SELECT position, official_name FROM officials WHERE id = ?");
            $oStmt->execute([$officialId]);
            $oRow = $oStmt->fetch(PDO::FETCH_ASSOC);
            if ($oRow) {
                $targetRole = infer_role_from_position($oRow['position']);
                $targetName = $oRow['official_name'];
            }
        }

        if (!can_manage_official_role($role, $targetRole)) {
            set_flash('danger', 'Access denied. Only the Barangay Captain can activate or deactivate this account.');
            redirect('officials');
        }

        try {
            $db->beginTransaction();
            if ($linkedUid > 0) {
                $db->prepare("UPDATE users SET status = ? WHERE id = ?")->execute([$newState, $linkedUid]);
            }
            if ($officialId > 0) {
                if ($newState === 'active') {
                    $db->prepare("UPDATE officials SET status = 'active', resignation_date = NULL WHERE id = ?")->execute([$officialId]);
                } else {
                    $db->prepare("UPDATE officials SET status = 'inactive' WHERE id = ?")->execute([$officialId]);
                }
            }
            $db->commit();

            $verb = ($newState === 'active') ? 'activated' : 'deactivated';
            log_activity('Toggle Official Access', "Account for {$targetName} ({$targetRole}) {$verb} by {$user['full_name']}.");
            set_flash($newState === 'active' ? 'success' : 'warning', "Account access for <strong>" . htmlspecialchars($targetName) . "</strong> has been <strong>{$verb}</strong>.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to update account access: ' . $e->getMessage());
        }
        redirect('officials');
    }

    // 4. Record Resignation & Disable Access
    if ($action === 'resign_official') {
        $officialId      = (int)($_POST['official_id'] ?? 0);
        $linkedUid       = (int)($_POST['user_id'] ?? 0);
        $resignationDate = clean($_POST['resignation_date'] ?? date('Y-m-d'));

        if ($resignationDate === '') {
            set_flash('danger', 'Resignation date is required.');
            redirect('officials');
        }
        if ($linkedUid > 0 && $linkedUid === (int)$user['id']) {
            set_flash('danger', 'You cannot deactivate your own currently logged-in account.');
            redirect('officials');
        }

        $targetRole = '';
        if ($linkedUid > 0) {
            $uStmt = $db->prepare("SELECT role FROM users WHERE id = ?");
            $uStmt->execute([$linkedUid]);
            $targetRole = (string)$uStmt->fetchColumn();
        }
        if ($targetRole === '' && $officialId > 0) {
            $oStmt = $db->prepare("SELECT position FROM officials WHERE id = ?");
            $oStmt->execute([$officialId]);
            $targetRole = infer_role_from_position($oStmt->fetchColumn());
        }

        if (!can_manage_official_role($role, $targetRole)) {
            set_flash('danger', 'Access denied. Only the Barangay Captain can record resignation for this official.');
            redirect('officials');
        }

        try {
            $db->beginTransaction();

            $targetName = 'Official';
            if ($officialId > 0) {
                $stmtOff = $db->prepare("SELECT * FROM officials WHERE id = ?");
                $stmtOff->execute([$officialId]);
                $off = $stmtOff->fetch(PDO::FETCH_ASSOC);
                if ($off) {
                    $targetName = $off['official_name'];
                    $linkedUid  = $linkedUid ?: (int)$off['user_id'];
                    $db->prepare("UPDATE officials SET status = 'resigned', resignation_date = ?, term_end = ? WHERE id = ?")
                       ->execute([$resignationDate, $resignationDate, $officialId]);
                }
            } elseif ($linkedUid > 0) {
                $uRow = $db->prepare("SELECT * FROM users WHERE id = ?");
                $uRow->execute([$linkedUid]);
                $uData = $uRow->fetch(PDO::FETCH_ASSOC);
                if ($uData) {
                    $targetName = $uData['full_name'];
                    $db->prepare("
                        INSERT INTO officials (user_id, official_name, position, committee, contact_number, email, sitio_id, term_end, status, resignation_date)
                        VALUES (?, ?, 'Barangay Health Worker (BHW)', 'Sitio Health & Resident Profiling', ?, ?, ?, ?, 'resigned', ?)
                    ")->execute([$linkedUid, $uData['full_name'], $uData['contact_number'], $uData['email'], $uData['assigned_sitio_id'], $resignationDate, $resignationDate]);
                }
            }

            if ($linkedUid > 0) {
                $db->prepare("UPDATE users SET status = 'suspended' WHERE id = ?")->execute([$linkedUid]);
            }

            $db->commit();
            log_activity('Official Resignation', "Official {$targetName} marked resigned effective {$resignationDate}. Account access disabled.");
            set_flash('warning', "<strong>" . htmlspecialchars($targetName) . "</strong> has been marked as resigned (effective " . format_date($resignationDate) . ") and their system access has been disabled.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to record resignation: ' . $e->getMessage());
        }
        redirect('officials');
    }

    // 5. Reactivate Official / BHW (backward-compatible alias)
    if ($action === 'reactivate_official') {
        $officialId = (int)($_POST['official_id'] ?? 0);
        $linkedUid  = (int)($_POST['user_id'] ?? 0);

        $targetRole = '';
        if ($linkedUid > 0) {
            $uStmt = $db->prepare("SELECT role FROM users WHERE id = ?");
            $uStmt->execute([$linkedUid]);
            $targetRole = (string)$uStmt->fetchColumn();
        }
        if ($targetRole === '' && $officialId > 0) {
            $oStmt = $db->prepare("SELECT position FROM officials WHERE id = ?");
            $oStmt->execute([$officialId]);
            $targetRole = infer_role_from_position($oStmt->fetchColumn());
        }
        if (!can_manage_official_role($role, $targetRole)) {
            set_flash('danger', 'Access denied. Only the Barangay Captain can reactivate this account.');
            redirect('officials');
        }

        try {
            $db->beginTransaction();
            if ($officialId > 0) {
                $db->prepare("UPDATE officials SET status = 'active', resignation_date = NULL WHERE id = ?")->execute([$officialId]);
            }
            if ($linkedUid > 0) {
                $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$linkedUid]);
            }
            $db->commit();
            log_activity('Reactivate Official', "Reactivated official ID {$officialId} / user ID {$linkedUid} by {$user['full_name']}.");
            set_flash('success', 'Official account has been reactivated.');
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to reactivate official: ' . $e->getMessage());
        }
        redirect('officials');
    }
}

// Fetch Executive & Administrative Officials (Captain, Secretary, Treasurer)
$councilOfficials = $db->query("
    SELECT o.*,
           COALESCE(o.official_name, u.full_name) AS full_name,
           COALESCE(o.email, u.email) AS email,
           COALESCE(o.contact_number, u.contact_number) AS contact_number,
           u.username AS linked_username,
           u.role AS user_role,
           u.status AS user_status,
           s.name AS sitio_name
    FROM officials o
    LEFT JOIN users u ON o.user_id = u.id
    LEFT JOIN sitios s ON o.sitio_id = s.id
    WHERE o.position NOT LIKE '%Kagawad%'
      AND o.position NOT LIKE '%kagawad%'
      AND o.position NOT LIKE '%BHW%'
      AND o.position NOT LIKE '%Health Worker%'
    ORDER BY
      CASE
        WHEN o.position LIKE '%Punong%' OR u.role = 'captain' THEN 1
        WHEN o.position LIKE '%Secretary%' OR u.role = 'secretary' THEN 2
        WHEN o.position LIKE '%Treasurer%' OR u.role = 'treasurer' THEN 3
        ELSE 4
      END ASC,
      CASE WHEN (o.status = 'resigned' OR o.status = 'inactive' OR u.status = 'suspended') THEN 1 ELSE 0 END ASC,
      o.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Fetch Barangay Health Workers (per Sitio)
$bhwOfficials = $db->query("
    SELECT u.id AS user_id, u.username AS linked_username, u.full_name, u.email, u.contact_number,
           u.status AS user_status, u.assigned_sitio_id AS sitio_id, u.created_at,
           o.id AS official_id, o.committee, o.term_start, o.term_end,
           COALESCE(o.status, CASE WHEN u.status = 'active' THEN 'active' ELSE 'inactive' END) AS status,
           o.resignation_date,
           s.name AS sitio_name, s.code AS sitio_code
    FROM users u
    LEFT JOIN officials o ON o.user_id = u.id
    LEFT JOIN sitios s ON u.assigned_sitio_id = s.id
    WHERE u.role = 'bhw'
    ORDER BY CASE WHEN u.status = 'active' THEN 0 ELSE 1 END ASC, u.assigned_sitio_id ASC, u.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Summary counts
$activeExecCount = count(array_filter($councilOfficials, fn($o) => ($o['user_status'] ?? 'active') === 'active' && ($o['status'] ?? 'active') === 'active'));
$activeBhwCount  = count(array_filter($bhwOfficials, fn($b) => $b['user_status'] === 'active'));
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-2">
    <div class="d-flex align-items-center gap-3">
        <?= render_barangay_logo(50, 'border border-2 border-success') ?>
        <div>
            <div class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 mb-1 px-3 py-1 fw-bold">
                <i class="bi bi-people-fill me-1"></i> Barangay Officials &amp; User Account Management
            </div>
            <h3 class="fw-bold text-dark mb-0">Officials &amp; Role-Based User Accounts</h3>
            <p class="text-muted small mb-0">
                <?= htmlspecialchars(APP_SYSTEM_TITLE) ?>
            </p>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <button type="button" class="btn btn-success fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#appointOfficialModal">
            <i class="bi bi-person-plus-fill me-1"></i> Create / Assign Official Account
        </button>
    </div>
</div>

<!-- RBAC Authority Notice Banner -->
<div class="alert <?= $isCaptain ? 'alert-success' : 'alert-info' ?> border-0 shadow-sm rounded-4 mb-4 d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-2">
    <div class="d-flex align-items-center gap-3">
        <div class="rounded-circle <?= $isCaptain ? 'bg-success' : 'bg-info' ?> text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width: 42px; height: 42px;">
            <i class="bi <?= $isCaptain ? 'bi-shield-fill-check' : 'bi-person-check-fill' ?> fs-5"></i>
        </div>
        <div class="small">
            <?php if ($isCaptain): ?>
                <div class="fw-bold text-success-emphasis">Barangay Captain Full Account Authority (RBAC Level 1)</div>
                <div class="text-dark">You have full authority to <strong>create, update, activate, deactivate, reset passwords, and manage account access</strong> for the <strong>Barangay Secretary</strong>, <strong>Barangay Treasurer</strong>, and all <strong>Barangay Health Workers (BHWs)</strong>.</div>
            <?php else: ?>
                <div class="fw-bold text-info-emphasis">Barangay Secretary Administrative Authority (RBAC Level 2)</div>
                <div class="text-dark">You can create, update, activate, and deactivate accounts for the <strong>Barangay Treasurer</strong> and <strong>Barangay Health Workers (BHWs)</strong>. Captain and Secretary account access is managed exclusively by the <strong>Barangay Captain</strong>.</div>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex gap-2 flex-shrink-0">
        <span class="badge bg-white text-success border border-success-subtle px-3 py-2"><?= $activeExecCount ?> Active Officials</span>
        <span class="badge bg-white text-danger border border-danger-subtle px-3 py-2"><?= $activeBhwCount ?> Active BHWs</span>
    </div>
</div>

<!-- SECTION 1: Executive & Administrative Officials (Captain, Secretary, Treasurer) -->
<h5 class="fw-bold text-dark mb-3"><i class="bi bi-shield-check text-success me-2"></i>Executive &amp; Administrative Officials (Captain, Secretary &amp; Treasurer)</h5>
<div class="row g-4 mb-5">
    <?php foreach ($councilOfficials as $off): ?>
        <?php
            $targetRole   = infer_role_from_position($off['position'], $off['user_role'] ?? '');
            $isCapCard    = ($targetRole === 'captain');
            $isSecCard    = ($targetRole === 'secretary');
            $isResigned   = (($off['status'] ?? 'active') === 'resigned');
            $isInactive   = (!$isResigned && (($off['status'] ?? 'active') === 'inactive' || ($off['user_status'] ?? 'active') === 'suspended'));
            $isDisabled   = ($isResigned || $isInactive);
            $canEditThis  = can_manage_official_role($role, $targetRole);
            $isSelf       = ((int)$off['user_id'] === (int)$user['id']);
        ?>
        <div class="<?= ($isCapCard && !$isDisabled) ? 'col-12' : 'col-md-6 col-lg-4' ?>">
            <div class="card shadow-sm border-0 rounded-4 overflow-hidden h-100 <?= $isDisabled ? 'opacity-75 border border-danger-subtle bg-light' : ($isCapCard ? 'border-start border-4 border-success bg-white' : ($isSecCard ? 'border-start border-4 border-primary bg-white' : 'border-start border-4 border-warning bg-white')) ?>">
                <div class="card-body p-4 d-flex flex-column justify-content-between">
                    <div>
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                            <div class="d-flex align-items-center gap-3">
                                <div class="rounded-circle <?= $isDisabled ? 'bg-secondary text-white' : ($isCapCard ? 'bg-success text-white' : ($isSecCard ? 'bg-primary text-white' : 'bg-warning text-dark')) ?> d-flex align-items-center justify-content-center fw-bold shadow-sm flex-shrink-0" style="width: 52px; height: 52px; font-size: 1.25rem;">
                                    <?= strtoupper(substr($off['full_name'], 0, 1)) ?>
                                </div>
                                <div>
                                    <span class="badge bg-<?= $isDisabled ? 'secondary' : ($isCapCard ? 'success' : ($isSecCard ? 'primary' : 'warning text-dark')) ?> mb-1">
                                        <?= htmlspecialchars($off['position']) ?>
                                    </span>
                                    <?php if ($isSelf): ?>
                                        <span class="badge bg-light text-dark border mb-1">You</span>
                                    <?php endif; ?>
                                    <h5 class="fw-bold text-dark mb-0"><?= htmlspecialchars($off['full_name']) ?></h5>
                                </div>
                            </div>
                        </div>

                        <div class="p-2 rounded bg-light border mb-3 small">
                            <div class="text-muted" style="font-size: 0.7rem; text-transform: uppercase;">Committee / Role Scope:</div>
                            <div class="fw-bold text-dark"><?= htmlspecialchars($off['committee']) ?></div>
                        </div>

                        <div class="small text-muted mb-2">
                            <div><i class="bi bi-telephone me-2 text-success"></i><?= htmlspecialchars($off['contact_number'] ?: '(033) 361-2045') ?></div>
                            <div><i class="bi bi-envelope me-2 text-primary"></i><?= htmlspecialchars($off['email'] ?: 'brgy.lublub@gmail.com') ?></div>
                            <?php if (!empty($off['linked_username'])): ?>
                                <div><i class="bi bi-person-badge me-2 text-secondary"></i>Username: <code><?= htmlspecialchars($off['linked_username']) ?></code></div>
                            <?php endif; ?>
                            <div class="mt-1"><i class="bi bi-calendar-check me-2 text-info"></i><strong>Registered:</strong> <?= format_datetime($off['created_at']) ?></div>
                            <?php if ($isResigned && !empty($off['resignation_date'])): ?>
                                <div class="mt-1 text-danger fw-semibold">
                                    <i class="bi bi-calendar-x me-2"></i>Resigned: <?= format_date($off['resignation_date']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="mt-3 pt-2 border-top d-flex flex-wrap justify-content-between align-items-center gap-2 text-muted" style="font-size: 0.75rem;">
                        <span>Term: <?= format_date($off['term_start'], 'Y') ?> - <?= format_date($off['term_end'], 'Y') ?></span>
                        <div class="d-flex align-items-center gap-1 flex-wrap">
                            <?php if ($isResigned): ?>
                                <span class="badge bg-danger-subtle text-danger border border-danger">Resigned &bull; Access Disabled</span>
                                <?php if ($canEditThis): ?>
                                    <form action="" method="POST" class="d-inline">
                                        <input type="hidden" name="action" value="toggle_account_status">
                                        <input type="hidden" name="target_state" value="active">
                                        <input type="hidden" name="official_id" value="<?= (int)$off['id'] ?>">
                                        <input type="hidden" name="user_id" value="<?= (int)$off['user_id'] ?>">
                                        <button type="submit" class="btn btn-xs btn-outline-success py-0 px-2" style="font-size: 0.72rem;">
                                            <i class="bi bi-check-circle me-1"></i>Activate
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php elseif ($isInactive): ?>
                                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning">Deactivated</span>
                                <?php if ($canEditThis): ?>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size: 0.72rem;" data-bs-toggle="modal" data-bs-target="#editOfficialModal<?= $off['id'] ?>">
                                        <i class="bi bi-key"></i> Access
                                    </button>
                                    <form action="" method="POST" class="d-inline">
                                        <input type="hidden" name="action" value="toggle_account_status">
                                        <input type="hidden" name="target_state" value="active">
                                        <input type="hidden" name="official_id" value="<?= (int)$off['id'] ?>">
                                        <input type="hidden" name="user_id" value="<?= (int)$off['user_id'] ?>">
                                        <button type="submit" class="btn btn-xs btn-success py-0 px-2" style="font-size: 0.72rem;">
                                            <i class="bi bi-play-fill"></i> Activate
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="badge bg-success-subtle text-success border border-success">Active Access</span>
                                <?php if ($canEditThis): ?>
                                    <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size: 0.72rem;" data-bs-toggle="modal" data-bs-target="#editOfficialModal<?= $off['id'] ?>">
                                        <i class="bi bi-pencil"></i> Edit / Access
                                    </button>
                                    <?php if (!$isSelf): ?>
                                        <form action="" method="POST" class="d-inline" onsubmit="return confirm('Deactivate account access for <?= htmlspecialchars(addslashes($off['full_name'])) ?>? They will not be able to log in until reactivated.');">
                                            <input type="hidden" name="action" value="toggle_account_status">
                                            <input type="hidden" name="target_state" value="suspended">
                                            <input type="hidden" name="official_id" value="<?= (int)$off['id'] ?>">
                                            <input type="hidden" name="user_id" value="<?= (int)$off['user_id'] ?>">
                                            <button type="submit" class="btn btn-xs btn-outline-warning text-dark py-0 px-2" style="font-size: 0.72rem;">
                                                <i class="bi bi-pause-circle"></i> Deactivate
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-xs btn-outline-danger py-0 px-2" style="font-size: 0.72rem;" data-bs-toggle="modal" data-bs-target="#resignOfficialModal<?= $off['id'] ?>">
                                            <i class="bi bi-person-dash"></i> Resign
                                        </button>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge bg-light text-muted border"><i class="bi bi-lock-fill me-1"></i>Captain Managed</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- SECTION 2: Barangay Health Workers (BHW per Sitio) -->
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="fw-bold text-dark mb-0"><i class="bi bi-heart-pulse-fill text-danger me-2"></i>Barangay Health Workers (BHWs per Sitio)</h5>
    <span class="badge bg-light text-dark border"><?= count($bhwOfficials) ?> BHW Accounts</span>
</div>

<div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
    <div class="table-responsive" tabindex="0" role="region" aria-label="Barangay Health Workers per Sitio">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light small text-uppercase">
                <tr>
                    <th class="ps-3">Assigned Sitio</th>
                    <th>BHW Name &amp; Username</th>
                    <th>Contact &amp; Email</th>
                    <th>Registration Date</th>
                    <th>Account Access</th>
                    <th class="text-end pe-3">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($bhwOfficials)): ?>
                    <tr>
                        <td colspan="6" class="text-center py-4 text-muted">No Barangay Health Workers registered yet.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($bhwOfficials as $bhw): ?>
                        <?php
                            $bhwResigned = ($bhw['status'] === 'resigned');
                            $bhwDisabled = ($bhw['user_status'] !== 'active' || $bhwResigned || $bhw['status'] === 'inactive');
                        ?>
                        <tr class="<?= $bhwDisabled ? 'table-light text-muted' : '' ?>">
                            <td class="ps-3">
                                <?php if (!empty($bhw['sitio_name'])): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                                        <i class="bi bi-geo-alt-fill me-1"></i>Sitio <?= (int)$bhw['sitio_id'] ?>: <?= htmlspecialchars($bhw['sitio_name']) ?>
                                    </span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="fw-bold text-dark"><?= htmlspecialchars($bhw['full_name']) ?></div>
                                <small class="text-muted font-monospace">@<?= htmlspecialchars($bhw['linked_username']) ?></small>
                            </td>
                            <td class="small">
                                <div><i class="bi bi-telephone me-1 text-success"></i><?= htmlspecialchars($bhw['contact_number'] ?: 'N/A') ?></div>
                                <div class="text-muted"><i class="bi bi-envelope me-1 text-primary"></i><?= htmlspecialchars($bhw['email']) ?></div>
                            </td>
                            <td class="small">
                                <div><?= format_datetime($bhw['created_at']) ?></div>
                                <?php if ($bhwResigned && !empty($bhw['resignation_date'])): ?>
                                    <div class="text-danger fw-semibold">Resigned: <?= format_date($bhw['resignation_date']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($bhwResigned): ?>
                                    <span class="badge bg-danger-subtle text-danger border border-danger">Resigned &bull; Disabled</span>
                                <?php elseif ($bhwDisabled): ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning">Deactivated</span>
                                <?php else: ?>
                                    <span class="badge bg-success-subtle text-success border border-success">Active</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end pe-3">
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editBhwModal<?= $bhw['user_id'] ?>" title="Edit BHW Account">
                                        <i class="bi bi-pencil"></i> Edit
                                    </button>
                                    <?php if ($bhwDisabled): ?>
                                        <form action="" method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="toggle_account_status">
                                            <input type="hidden" name="target_state" value="active">
                                            <input type="hidden" name="official_id" value="<?= (int)$bhw['official_id'] ?>">
                                            <input type="hidden" name="user_id" value="<?= (int)$bhw['user_id'] ?>">
                                            <button type="submit" class="btn btn-outline-success" title="Activate BHW Account">
                                                <i class="bi bi-play-circle"></i> Activate
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <form action="" method="POST" class="d-inline" onsubmit="return confirm('Deactivate BHW account for <?= htmlspecialchars(addslashes($bhw['full_name'])) ?>?');">
                                            <input type="hidden" name="action" value="toggle_account_status">
                                            <input type="hidden" name="target_state" value="suspended">
                                            <input type="hidden" name="official_id" value="<?= (int)$bhw['official_id'] ?>">
                                            <input type="hidden" name="user_id" value="<?= (int)$bhw['user_id'] ?>">
                                            <button type="submit" class="btn btn-outline-warning text-dark" title="Deactivate BHW Access">
                                                <i class="bi bi-pause-circle"></i>
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#resignBhwModal<?= $bhw['user_id'] ?>" title="Record Resignation">
                                            <i class="bi bi-person-dash"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- SECTION 3: Role-Based Access Control (RBAC) Permissions Reference -->
<div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
    <div class="card-header bg-white py-3 border-bottom">
        <h6 class="fw-bold text-dark mb-0"><i class="bi bi-shield-lock-fill text-success me-2"></i>Role-Based Access Control (RBAC) Permissions Matrix</h6>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light text-uppercase">
                <tr>
                    <th class="ps-3">Position / Role</th>
                    <th>Account Management Scope</th>
                    <th>Assigned System Features &amp; Access</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="ps-3 fw-bold text-success">Barangay Captain</td>
                    <td>Full authority over <strong>Secretary</strong>, Treasurer, BHWs &amp; executive handover</td>
                    <td>Executive Dashboard, Approvals Hub (Assistance Program Authorization), User &amp; Official Management, Resident Masterlist, Ayuda Reports &amp; Category Maintenance</td>
                </tr>
                <tr>
                    <td class="ps-3 fw-bold text-primary">Barangay Secretary</td>
                    <td>Manages Treasurer &amp; BHW accounts (cannot alter Captain/Secretary)</td>
                    <td>Approvals Hub (Resident Signup Verification), Create Assistance Programs, Resident Masterlist, 7 Sitios Directory, Official Reports &amp; Category Maintenance</td>
                </tr>
                <tr>
                    <td class="ps-3 fw-bold text-warning-emphasis">Barangay Treasurer</td>
                    <td>No user management access</td>
                    <td>Treasury Dashboard, Ayuda Distribution Desk (Cash/In-Kind Disbursement), Released Assistance Records &amp; Distribution Audit Payrolls</td>
                </tr>
                <tr>
                    <td class="ps-3 fw-bold text-danger">Barangay Health Worker (BHW)</td>
                    <td>No user management access</td>
                    <td>Assigned Sitio Dashboard, <strong>Offline Household &amp; Resident/PWD Field Collection + Auto-Sync</strong>, Household Surveys, Resident Encoding &amp; Vulnerability Profiling</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<!-- ======================================================================= -->
<!-- MODALS (Rendered outside cards/tables for clean layout & scrolling)     -->
<!-- ======================================================================= -->

<?php foreach ($councilOfficials as $off): ?>
    <?php
        $targetRole  = infer_role_from_position($off['position'], $off['user_role'] ?? '');
        $canEditThis = can_manage_official_role($role, $targetRole);
        $isSelf      = ((int)$off['user_id'] === (int)$user['id']);
        $isResigned  = (($off['status'] ?? 'active') === 'resigned');
    ?>
    <?php if ($canEditThis): ?>
        <!-- Edit Official & Manage Account Access Modal -->
        <div class="modal fade" id="editOfficialModal<?= $off['id'] ?>" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form action="" method="POST" class="d-flex flex-column overflow-hidden" style="max-height: 100%;">
                        <input type="hidden" name="action" value="edit_official">
                        <input type="hidden" name="official_id" value="<?= (int)$off['id'] ?>">
                        <input type="hidden" name="user_id" value="<?= (int)$off['user_id'] ?>">
                        <div class="modal-header bg-primary">
                            <div class="d-flex align-items-center gap-3">
                                <div class="modal-header-icon icon-teal"><i class="bi bi-person-gear"></i></div>
                                <div>
                                    <h5 class="modal-title mb-0">Manage <?= htmlspecialchars($off['position']) ?> Account</h5>
                                    <div class="small text-muted">Update official details, login credentials, term dates, and account access</div>
                                </div>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <!-- Section 1: Official Profile -->
                            <div class="text-uppercase small fw-bold text-success mb-2" style="letter-spacing: 0.04em;">
                                <i class="bi bi-person-vcard me-1"></i>Official Information
                            </div>
                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <label for="edit_name_<?= $off['id'] ?>" class="form-label fw-semibold small">Full Name <span class="text-danger">*</span></label>
                                    <input type="text" id="edit_name_<?= $off['id'] ?>" name="full_name" class="form-control" value="<?= htmlspecialchars($off['full_name']) ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="edit_comm_<?= $off['id'] ?>" class="form-label fw-semibold small">Committee / Assignment</label>
                                    <input type="text" id="edit_comm_<?= $off['id'] ?>" name="committee" class="form-control" value="<?= htmlspecialchars($off['committee'] ?? '') ?>">
                                </div>
                                <div class="col-md-6">
                                    <label for="edit_email_<?= $off['id'] ?>" class="form-label fw-semibold small">Email Address <span class="text-danger">*</span></label>
                                    <input type="email" id="edit_email_<?= $off['id'] ?>" name="email" class="form-control" value="<?= htmlspecialchars($off['email']) ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="edit_phone_<?= $off['id'] ?>" class="form-label fw-semibold small">Contact Number</label>
                                    <input type="text" id="edit_phone_<?= $off['id'] ?>" name="contact_number" class="form-control" value="<?= htmlspecialchars($off['contact_number'] ?? '') ?>">
                                </div>
                            </div>

                            <!-- Section 2: Account Access & Credentials -->
                            <div class="text-uppercase small fw-bold text-success mb-2 pt-3 border-top" style="letter-spacing: 0.04em;">
                                <i class="bi bi-shield-lock me-1"></i>Account Access &amp; Credentials
                            </div>
                            <div class="row g-3 mb-4">
                                <div class="col-md-6">
                                    <label for="edit_user_<?= $off['id'] ?>" class="form-label fw-semibold small">Login Username <span class="text-danger">*</span></label>
                                    <input type="text" id="edit_user_<?= $off['id'] ?>" name="username" class="form-control font-monospace" value="<?= htmlspecialchars($off['linked_username'] ?? '') ?>" required>
                                </div>
                                <div class="col-md-6">
                                    <label for="edit_status_<?= $off['id'] ?>" class="form-label fw-semibold small">Account Access Status</label>
                                    <select id="edit_status_<?= $off['id'] ?>" name="account_status" class="form-select" <?= $isSelf ? 'disabled' : '' ?>>
                                        <option value="active" <?= (($off['user_status'] ?? 'active') === 'active') ? 'selected' : '' ?>>Active (Can Log In)</option>
                                        <option value="suspended" <?= (($off['user_status'] ?? 'active') !== 'active') ? 'selected' : '' ?>>Deactivated / Suspended</option>
                                    </select>
                                    <?php if ($isSelf): ?>
                                        <input type="hidden" name="account_status" value="active">
                                    <?php endif; ?>
                                </div>
                                <div class="col-12">
                                    <label for="edit_pass_<?= $off['id'] ?>" class="form-label fw-semibold small">Reset Password (Optional)</label>
                                    <input type="password" id="edit_pass_<?= $off['id'] ?>" name="new_password" class="form-control" autocomplete="new-password" minlength="6" placeholder="Leave blank to keep current password">
                                </div>
                            </div>

                            <!-- Section 3: Term of Office -->
                            <div class="text-uppercase small fw-bold text-success mb-2 pt-3 border-top" style="letter-spacing: 0.04em;">
                                <i class="bi bi-calendar-range me-1"></i>Term of Office
                            </div>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label for="edit_tstart_<?= $off['id'] ?>" class="form-label fw-semibold small">Term Start</label>
                                    <input type="date" id="edit_tstart_<?= $off['id'] ?>" name="term_start" class="form-control" value="<?= htmlspecialchars($off['term_start'] ?? '') ?>">
                                </div>
                                <div class="col-md-6">
                                    <label for="edit_tend_<?= $off['id'] ?>" class="form-label fw-semibold small">Term End</label>
                                    <input type="date" id="edit_tend_<?= $off['id'] ?>" name="term_end" class="form-control" value="<?= htmlspecialchars($off['term_end'] ?? '') ?>">
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-success fw-bold px-4">
                                <i class="bi bi-check2-circle me-1"></i>Save Account Changes
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <?php if (!$isSelf && !$isResigned): ?>
            <!-- Resign Official Modal -->
            <div class="modal fade" id="resignOfficialModal<?= $off['id'] ?>" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form action="" method="POST" class="d-flex flex-column overflow-hidden">
                            <input type="hidden" name="action" value="resign_official">
                            <input type="hidden" name="official_id" value="<?= (int)$off['id'] ?>">
                            <input type="hidden" name="user_id" value="<?= (int)$off['user_id'] ?>">
                            <div class="modal-header bg-danger">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="modal-header-icon icon-crimson"><i class="bi bi-person-dash-fill"></i></div>
                                    <div>
                                        <h5 class="modal-title mb-0">Record Resignation</h5>
                                        <div class="small text-muted">End official term and disable system login access</div>
                                    </div>
                                </div>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="alert alert-warning small">
                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                    Recording resignation for <strong><?= htmlspecialchars($off['full_name']) ?></strong> (<?= htmlspecialchars($off['position']) ?>) will immediately disable their user account and system access.
                                </div>
                                <div class="mb-2">
                                    <label for="resign_date_<?= $off['id'] ?>" class="form-label fw-semibold small">Resignation Date <span class="text-danger">*</span></label>
                                    <input type="date" id="resign_date_<?= $off['id'] ?>" name="resignation_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-danger fw-bold px-4">Confirm Resignation &amp; Disable Access</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
<?php endforeach; ?>

<?php foreach ($bhwOfficials as $bhw): ?>
    <!-- Edit BHW Modal -->
    <div class="modal fade" id="editBhwModal<?= $bhw['user_id'] ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form action="" method="POST" class="d-flex flex-column overflow-hidden" style="max-height: 100%;">
                    <input type="hidden" name="action" value="edit_official">
                    <input type="hidden" name="official_id" value="<?= (int)$bhw['official_id'] ?>">
                    <input type="hidden" name="user_id" value="<?= (int)$bhw['user_id'] ?>">
                    <div class="modal-header bg-primary">
                        <div class="d-flex align-items-center gap-3">
                            <div class="modal-header-icon icon-teal"><i class="bi bi-heart-pulse-fill"></i></div>
                            <div>
                                <h5 class="modal-title mb-0">Manage BHW Account &amp; Sitio</h5>
                                <div class="small text-muted">Update assigned Sitio, credentials, and portal access</div>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="text-uppercase small fw-bold text-success mb-2" style="letter-spacing: 0.04em;">
                            <i class="bi bi-person-badge me-1"></i>BHW Profile &amp; Sitio Assignment
                        </div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label for="bhw_name_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Full Name <span class="text-danger">*</span></label>
                                <input type="text" id="bhw_name_<?= $bhw['user_id'] ?>" name="full_name" class="form-control" value="<?= htmlspecialchars($bhw['full_name']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="bhw_sitio_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Assigned Sitio <span class="text-danger">*</span></label>
                                <select id="bhw_sitio_<?= $bhw['user_id'] ?>" name="sitio_id" class="form-select" required>
                                    <?php foreach (SITIOS_LIST as $sId => $sName): ?>
                                        <option value="<?= $sId ?>" <?= ((int)$bhw['sitio_id'] === $sId) ? 'selected' : '' ?>>
                                            Sitio <?= $sId ?> - <?= htmlspecialchars($sName) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="bhw_email_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Email Address <span class="text-danger">*</span></label>
                                <input type="email" id="bhw_email_<?= $bhw['user_id'] ?>" name="email" class="form-control" value="<?= htmlspecialchars($bhw['email']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="bhw_phone_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Contact Number</label>
                                <input type="text" id="bhw_phone_<?= $bhw['user_id'] ?>" name="contact_number" class="form-control" value="<?= htmlspecialchars($bhw['contact_number'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="text-uppercase small fw-bold text-success mb-2 pt-3 border-top" style="letter-spacing: 0.04em;">
                            <i class="bi bi-shield-lock me-1"></i>Account Access &amp; Credentials
                        </div>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="bhw_user_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Username <span class="text-danger">*</span></label>
                                <input type="text" id="bhw_user_<?= $bhw['user_id'] ?>" name="username" class="form-control font-monospace" value="<?= htmlspecialchars($bhw['linked_username']) ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="bhw_status_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Account Access</label>
                                <select id="bhw_status_<?= $bhw['user_id'] ?>" name="account_status" class="form-select">
                                    <option value="active" <?= ($bhw['user_status'] === 'active') ? 'selected' : '' ?>>Active</option>
                                    <option value="suspended" <?= ($bhw['user_status'] !== 'active') ? 'selected' : '' ?>>Deactivated / Suspended</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label for="bhw_pass_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Reset Password (Optional)</label>
                                <input type="password" id="bhw_pass_<?= $bhw['user_id'] ?>" name="new_password" class="form-control" autocomplete="new-password" minlength="6" placeholder="Leave blank to keep current password">
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success fw-bold px-4">
                            <i class="bi bi-check2-circle me-1"></i>Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Resign BHW Modal -->
    <div class="modal fade" id="resignBhwModal<?= $bhw['user_id'] ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form action="" method="POST" class="d-flex flex-column overflow-hidden">
                    <input type="hidden" name="action" value="resign_official">
                    <input type="hidden" name="official_id" value="<?= (int)$bhw['official_id'] ?>">
                    <input type="hidden" name="user_id" value="<?= (int)$bhw['user_id'] ?>">
                    <div class="modal-header bg-danger">
                        <div class="d-flex align-items-center gap-3">
                            <div class="modal-header-icon icon-crimson"><i class="bi bi-person-dash-fill"></i></div>
                            <div>
                                <h5 class="modal-title mb-0">Record BHW Resignation</h5>
                                <div class="small text-muted">Disable BHW portal access effective resignation date</div>
                            </div>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-warning small">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>
                            Recording resignation for <strong><?= htmlspecialchars($bhw['full_name']) ?></strong> will disable their BHW portal access.
                        </div>
                        <div class="mb-2">
                            <label for="bhw_resign_<?= $bhw['user_id'] ?>" class="form-label fw-semibold small">Resignation Date <span class="text-danger">*</span></label>
                            <input type="date" id="bhw_resign_<?= $bhw['user_id'] ?>" name="resignation_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger fw-bold px-4">Confirm &amp; Disable Access</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>

<!-- Modal: Create / Assign Official Account -->
<div class="modal fade" id="appointOfficialModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form action="" method="POST" class="d-flex flex-column overflow-hidden" style="max-height: 100%;">
                <input type="hidden" name="action" value="appoint_official">
            <div class="modal-header bg-success">
                <div class="d-flex align-items-center gap-3">
                    <div class="modal-header-icon icon-emerald"><i class="bi bi-person-plus-fill"></i></div>
                    <div>
                        <h5 class="modal-title mb-0">Create / Assign Barangay Official Account</h5>
                        <div class="small text-muted">Add a new Barangay Official or BHW with role-based permissions</div>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-3">
                    <div class="col-12">
                        <label for="new_off_role" class="form-label fw-bold">Official Role / Position <span class="text-danger">*</span></label>
                        <select id="new_off_role" name="role_type" class="form-select" required onchange="toggleOfficialRoleFields(this)">
                            <?php if ($isCaptain): ?>
                                <option value="secretary" selected>Barangay Secretary</option>
                                <option value="treasurer">Barangay Treasurer</option>
                                <option value="bhw">Barangay Health Worker (BHW - per Sitio)</option>
                                <option value="captain">Punong Barangay (Barangay Captain)</option>
                            <?php else: ?>
                                <option value="treasurer" selected>Barangay Treasurer</option>
                                <option value="bhw">Barangay Health Worker (BHW - per Sitio)</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <?php if ($isCaptain): ?>
                        <div class="col-12" id="deactivatePrevSecretaryWrap">
                            <div class="form-check form-switch p-2 ps-5 rounded bg-primary bg-opacity-10 border border-primary border-opacity-25">
                                <input class="form-check-input" type="checkbox" id="deactivate_prev_secretary" name="deactivate_previous_secretary" value="1">
                                <label class="form-check-label small fw-semibold text-dark" for="deactivate_prev_secretary">
                                    Automatically deactivate the previous active Barangay Secretary's account
                                </label>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div class="col-12 <?= $isCaptain ? 'd-none' : '' ?>" id="deactivatePrevTreasurerWrap">
                        <div class="form-check form-switch p-2 ps-5 rounded bg-warning bg-opacity-10 border border-warning border-opacity-25">
                            <input class="form-check-input" type="checkbox" id="deactivate_prev_treasurer" name="deactivate_previous_treasurer" value="1" checked>
                            <label class="form-check-label small fw-semibold text-dark" for="deactivate_prev_treasurer">
                                Automatically deactivate the previous active Barangay Treasurer's account
                            </label>
                        </div>
                    </div>
                    <div class="col-12 d-none" id="newOfficialSitioWrap">
                        <label for="new_off_sitio" class="form-label fw-bold">Assigned Sitio (for BHW) <span class="text-danger">*</span></label>
                        <select id="new_off_sitio" name="sitio_id" class="form-select">
                            <option value="">-- Select Sitio --</option>
                            <?php foreach (SITIOS_LIST as $sId => $sName): ?>
                                <option value="<?= $sId ?>">Sitio <?= $sId ?> - <?= htmlspecialchars($sName) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12">
                        <label for="new_off_name" class="form-label fw-bold">Full Name <span class="text-danger">*</span></label>
                        <input type="text" id="new_off_name" name="full_name" class="form-control" placeholder="e.g. Ms. Maria Clara" required>
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_user" class="form-label fw-bold">Username <span class="text-danger">*</span></label>
                        <input type="text" id="new_off_user" name="username" class="form-control font-monospace" autocomplete="username" autocorrect="off" autocapitalize="none" required>
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_pass" class="form-label fw-bold">Initial Password <span class="text-danger">*</span></label>
                        <input type="password" id="new_off_pass" name="password" class="form-control" autocomplete="new-password" minlength="6" required>
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_email" class="form-label fw-bold">Email Address <span class="text-danger">*</span></label>
                        <input type="email" id="new_off_email" name="email" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_phone" class="form-label fw-semibold">Contact Number</label>
                        <input type="text" id="new_off_phone" name="contact_number" class="form-control" placeholder="09XX-XXX-XXXX">
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_start" class="form-label fw-semibold">Appointment / Term Start</label>
                        <input type="date" id="new_off_start" name="term_start" class="form-control" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="new_off_end" class="form-label fw-semibold">Term End</label>
                        <input type="date" id="new_off_end" name="term_end" class="form-control" value="2026-11-30">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success fw-bold px-4">Create &amp; Activate Account</button>
            </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleOfficialRoleFields(sel) {
    const wrap = document.getElementById('newOfficialSitioWrap');
    const sitioSel = document.getElementById('new_off_sitio');
    const treasWrap = document.getElementById('deactivatePrevTreasurerWrap');
    const secWrap = document.getElementById('deactivatePrevSecretaryWrap');
    if (wrap && sitioSel) {
        if (sel.value === 'bhw') {
            wrap.classList.remove('d-none');
            sitioSel.required = true;
        } else {
            wrap.classList.add('d-none');
            sitioSel.required = false;
        }
    }
    if (treasWrap) {
        treasWrap.classList.toggle('d-none', sel.value !== 'treasurer');
    }
    if (secWrap) {
        secWrap.classList.toggle('d-none', sel.value !== 'secretary');
    }
}
document.addEventListener('DOMContentLoaded', function() {
    const roleSel = document.getElementById('new_off_role');
    if (roleSel) toggleOfficialRoleFields(roleSel);
});
</script>
