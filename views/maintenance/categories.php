<?php
// views/maintenance/categories.php - Admin Maintenance Page for Assistance Categories
require_once __DIR__ . '/../../config/app.php';

require_role('captain', 'secretary');

$db = getDB();
$user = auth_user();
$pageTitle = 'Category Maintenance';

// Handle Add / Edit / Toggle / Delete Category
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = clean($_POST['action']);

    if ($action === 'add_category') {
        $name = clean($_POST['name'] ?? '');
        $description = clean($_POST['description'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($name === '') {
            set_flash('danger', 'Category name is required.');
            redirect('maintenance/categories');
        }

        try {
            $stmt = $db->prepare("INSERT INTO assistance_categories (name, description, is_active) VALUES (?, ?, ?)");
            $stmt->execute([$name, $description, $isActive]);
            log_activity('Add Category', "Added assistance category '{$name}' by {$user['full_name']}");
            set_flash('success', "Category <strong>{$name}</strong> has been added successfully.");
        } catch (PDOException $e) {
            set_flash('danger', 'Failed to add category: it may already exist.');
        }
        redirect('maintenance/categories');
    }

    if ($action === 'edit_category') {
        $catId = (int)($_POST['category_id'] ?? 0);
        $name = clean($_POST['name'] ?? '');
        $description = clean($_POST['description'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($catId <= 0 || $name === '') {
            set_flash('danger', 'Valid category ID and name are required.');
            redirect('maintenance/categories');
        }

        try {
            $oldStmt = $db->prepare("SELECT name FROM assistance_categories WHERE id = ?");
            $oldStmt->execute([$catId]);
            $oldName = $oldStmt->fetchColumn();

            $db->beginTransaction();
            $stmt = $db->prepare("UPDATE assistance_categories SET name = ?, description = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$name, $description, $isActive, $catId]);

            if ($oldName && $oldName !== $name) {
                $db->prepare("UPDATE assistance_programs SET category = ? WHERE category = ?")->execute([$name, $oldName]);
            }
            $db->commit();

            log_activity('Edit Category', "Updated assistance category '{$oldName}' to '{$name}' by {$user['full_name']}");
            set_flash('success', "Category <strong>{$name}</strong> has been updated.");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('danger', 'Failed to update category: ' . $e->getMessage());
        }
        redirect('maintenance/categories');
    }

    if ($action === 'toggle_category') {
        $catId = (int)($_POST['category_id'] ?? 0);
        $newState = (int)($_POST['new_state'] ?? 0);
        $db->prepare("UPDATE assistance_categories SET is_active = ? WHERE id = ?")->execute([$newState, $catId]);
        log_activity('Toggle Category', "Category ID {$catId} set to " . ($newState ? 'Active' : 'Inactive'));
        set_flash('info', 'Category status updated.');
        redirect('maintenance/categories');
    }

    if ($action === 'delete_category') {
        $catId = (int)($_POST['category_id'] ?? 0);
        $catStmt = $db->prepare("SELECT name FROM assistance_categories WHERE id = ?");
        $catStmt->execute([$catId]);
        $catName = $catStmt->fetchColumn();

        if ($catName) {
            $cntStmt = $db->prepare("SELECT COUNT(*) FROM assistance_programs WHERE category = ?");
            $cntStmt->execute([$catName]);
            if ((int)$cntStmt->fetchColumn() > 0) {
                set_flash('warning', "Cannot delete <strong>{$catName}</strong> because it is currently used by existing assistance programs. You can deactivate it instead.");
            } else {
                $db->prepare("DELETE FROM assistance_categories WHERE id = ?")->execute([$catId]);
                log_activity('Delete Category', "Deleted assistance category '{$catName}' by {$user['full_name']}");
                set_flash('success', "Category <strong>{$catName}</strong> has been deleted.");
            }
        }
        redirect('maintenance/categories');
    }
}

$categories = $db->query("
    SELECT c.*,
           (SELECT COUNT(*) FROM assistance_programs p WHERE p.category = c.name) AS program_count
    FROM assistance_categories c
    ORDER BY CASE WHEN c.name = 'Others' THEN 1 ELSE 0 END ASC, c.name ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-2">
    <div>
        <div class="badge bg-success bg-opacity-10 text-success border border-success border-opacity-25 mb-1 px-3 py-1 fw-bold">
            <i class="bi bi-gear-fill me-1"></i> System Maintenance
        </div>
        <h3 class="fw-bold text-dark mb-0">Assistance Category Maintenance</h3>
        <p class="text-muted small mb-0">Add, edit, activate, or manage Social Assistance &amp; Ayuda program categories</p>
    </div>
    <div class="d-flex gap-2">
        <button type="button" class="btn btn-success fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
            <i class="bi bi-plus-circle me-1"></i> Add New Category
        </button>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-4 overflow-hidden">
    <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
        <h5 class="fw-bold mb-0 text-dark"><i class="bi bi-tags-fill text-success me-2"></i>Registered Assistance Categories (<?= count($categories) ?>)</h5>
    </div>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Assistance Categories Table">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light small text-uppercase">
                <tr>
                    <th class="ps-3">#</th>
                    <th>Category Name</th>
                    <th>Description</th>
                    <th class="text-center">Programs Using</th>
                    <th class="text-center">Status</th>
                    <th>Last Updated</th>
                    <th class="text-end pe-3">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($categories)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">No categories configured yet.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($categories as $idx => $cat): ?>
                        <tr>
                            <td class="ps-3 text-muted fw-bold"><?= $idx + 1 ?></td>
                            <td>
                                <span class="fw-bold text-dark"><?= htmlspecialchars($cat['name']) ?></span>
                            </td>
                            <td class="small text-muted"><?= htmlspecialchars($cat['description'] ?: '—') ?></td>
                            <td class="text-center">
                                <span class="badge bg-light text-dark border"><?= (int)$cat['program_count'] ?> program(s)</span>
                            </td>
                            <td class="text-center">
                                <?php if ($cat['is_active']): ?>
                                    <span class="badge bg-success-subtle text-success border border-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-subtle text-secondary border border-secondary">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted"><?= format_datetime($cat['updated_at'] ?? $cat['created_at']) ?></td>
                            <td class="text-end pe-3">
                                <div class="btn-group btn-group-sm">
                                    <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editCategoryModal<?= $cat['id'] ?>" title="Edit Category">
                                        <i class="bi bi-pencil"></i> Edit
                                    </button>
                                    <form action="" method="POST" class="d-inline">
                                        <input type="hidden" name="action" value="toggle_category">
                                        <input type="hidden" name="category_id" value="<?= $cat['id'] ?>">
                                        <input type="hidden" name="new_state" value="<?= $cat['is_active'] ? 0 : 1 ?>">
                                        <button type="submit" class="btn btn-outline-<?= $cat['is_active'] ? 'warning' : 'success' ?>" title="<?= $cat['is_active'] ? 'Deactivate' : 'Activate' ?>">
                                            <i class="bi bi-<?= $cat['is_active'] ? 'pause-circle' : 'play-circle' ?>"></i>
                                        </button>
                                    </form>
                                    <?php if ((int)$cat['program_count'] === 0): ?>
                                        <form action="" method="POST" class="d-inline" onsubmit="return confirm('Delete category <?= htmlspecialchars(addslashes($cat['name'])) ?>?');">
                                            <input type="hidden" name="action" value="delete_category">
                                            <input type="hidden" name="category_id" value="<?= $cat['id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger" title="Delete Category">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>

                        <!-- Edit Category Modal -->
                        <div class="modal fade" id="editCategoryModal<?= $cat['id'] ?>" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog modal-dialog-centered">
                                <form action="" method="POST" class="modal-content border-0 shadow-lg rounded-4">
                                    <input type="hidden" name="action" value="edit_category">
                                    <input type="hidden" name="category_id" value="<?= $cat['id'] ?>">
                                    <div class="modal-header bg-primary">
                                        <div class="d-flex align-items-center gap-3">
                                            <div class="modal-header-icon icon-teal"><i class="bi bi-pencil-square"></i></div>
                                            <div>
                                                <h5 class="modal-title mb-0">Edit Assistance Category</h5>
                                                <div class="small text-muted">Update category name, description, or availability</div>
                                            </div>
                                        </div>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <div class="mb-3">
                                            <label for="cat_name_<?= $cat['id'] ?>" class="form-label fw-bold">Category Name <span class="text-danger">*</span></label>
                                            <input type="text" id="cat_name_<?= $cat['id'] ?>" name="name" class="form-control" value="<?= htmlspecialchars($cat['name']) ?>" required>
                                        </div>
                                        <div class="mb-3">
                                            <label for="cat_desc_<?= $cat['id'] ?>" class="form-label fw-semibold">Description</label>
                                            <input type="text" id="cat_desc_<?= $cat['id'] ?>" name="description" class="form-control" value="<?= htmlspecialchars($cat['description'] ?? '') ?>">
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="cat_active_<?= $cat['id'] ?>" name="is_active" value="1" <?= $cat['is_active'] ? 'checked' : '' ?>>
                                            <label class="form-check-label fw-semibold" for="cat_active_<?= $cat['id'] ?>">Active (Available in Program Creation)</label>
                                        </div>
                                    </div>
                                    <div class="modal-footer bg-light border-0">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary fw-bold px-4">Save Changes</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Category Modal -->
<div class="modal fade" id="addCategoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="" method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <input type="hidden" name="action" value="add_category">
            <div class="modal-header bg-success">
                <div class="d-flex align-items-center gap-3">
                    <div class="modal-header-icon icon-emerald"><i class="bi bi-plus-circle-fill"></i></div>
                    <div>
                        <h5 class="modal-title mb-0">Add Assistance Category</h5>
                        <div class="small text-muted">Create a new social services or Ayuda program category</div>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label for="new_cat_name" class="form-label fw-bold">Category Name <span class="text-danger">*</span></label>
                    <input type="text" id="new_cat_name" name="name" class="form-control" placeholder="e.g. Livelihood Assistance" required>
                </div>
                <div class="mb-3">
                    <label for="new_cat_desc" class="form-label fw-semibold">Description</label>
                    <input type="text" id="new_cat_desc" name="description" class="form-control" placeholder="Brief description of this assistance category">
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="new_cat_active" name="is_active" value="1" checked>
                    <label class="form-check-label fw-semibold" for="new_cat_active">Active</label>
                </div>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success fw-bold px-4">Add Category</button>
            </div>
        </form>
    </div>
</div>
