<?php
session_start();
require_once '../database/db_connect.php';
require_once 'nav_badges.php';

if (!isset($_SESSION['technician_id'])) {
    header('Location: ../login.php');
    exit();
}


$technician_id = (int) $_SESSION['technician_id'];
$pendingScheduleCount = getPendingScheduleCount($pdo, $technician_id);
$farmer_id = isset($_GET['farmer_id']) ? (int) $_GET['farmer_id'] : 0;
$seedling_id = isset($_GET['seedling_id']) ? (int) $_GET['seedling_id'] : 0;

if ($farmer_id <= 0 || $seedling_id <= 0) {
    die('Missing parameters');
}

try {
    $technicianStmt = $pdo->prepare("SELECT full_name FROM technicians WHERE technician_id = ?");
    $technicianStmt->execute([$technician_id]);
    $full_name = $technicianStmt->fetchColumn() ?: 'Technician';

    $stmt = $pdo->prepare("SELECT fa.allocation_id, fa.farmer_id, fa.seedling_id, fa.quantity_given, fa.date_distributed, cs.seedling_name, cs.variety
                           FROM farmer_allocations fa
                           JOIN coconut_seedlings cs ON fa.seedling_id = cs.seedling_id
                           WHERE fa.technician_id = ? AND fa.farmer_id = ? AND fa.seedling_id = ?
                           ORDER BY fa.date_distributed DESC");
    $stmt->execute([$technician_id, $farmer_id, $seedling_id]);
    $rows = $stmt->fetchAll();

    $fstmt = $pdo->prepare("SELECT first_name, last_name FROM farmers WHERE farmer_id = ?");
    $fstmt->execute([$farmer_id]);
    $farmer = $fstmt->fetch();

    $sstmt = $pdo->prepare("SELECT COALESCE(SUM(quantity),0) as tech_stock FROM seedling_distribution WHERE technician_id = ? AND seedling_id = ?");
    $sstmt->execute([$technician_id, $seedling_id]);
    $stock = $sstmt->fetch();
    $tech_stock = $stock ? (int)$stock['tech_stock'] : 0;

} catch (PDOException $e) {
    die('DB error: ' . htmlspecialchars($e->getMessage()));
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>View Allocations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css">
    <link rel="stylesheet" href="technician_dashboard.css">
    <style>.small-muted{color:#6c757d;}</style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
    <aside class="sidebar">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="brand-logo">
            <p class="brand-name">Philippine Coconut Authority</p>
        </div>

        <ul class="nav-menu">
            <p class="nav-welcome">Welcome, <?= htmlspecialchars($full_name); ?></p>
            <li><a href="technician_dashboard.php" class="active"><i class="bi bi-house-door"></i>Dashboard</a></li>
            <li><a href="technician_farmers.php"><i class="bi bi-people"></i>Beneficiary List</a></li>
            <li><a href="allocate_resources.php"><i class="bi bi-box-seam"></i>Allocate Seeds</a></li>
            <li><a href="technician_schedules.php"><i class="bi bi-calendar3"></i>Schedules<?= scheduleNavBadge($pendingScheduleCount) ?></a></li>
            <li><a href="technician_reports.php"><i class="bi bi-bar-chart"></i>Reports</a></li>
            <li><a href="survival_rate.php"><i class="bi bi-graph-up-arrow"></i>Survival Rate Report</a></li>
            <li><a href="technician_profile.php" ><i class="bi bi-person-circle"></i>Profile</a></li>
            <li><a href="technician_logout.php"><i class="bi bi-box-arrow-right"></i>Log Out</a></li>
        </ul>
    </aside>


        <main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 py-4">
            <div class="d-flex justify-content-start align-items-center mb-3">
                <a href="allocate_resources.php" class="btn btn-success btn-sm me-2"><- Back</a>
                <div class="d-flex">
                    <h4 class="m-0">Allocations for <?= htmlspecialchars($farmer['first_name'] . ' ' . $farmer['last_name']); ?></h4>
                </div>
            </div>


            <p class="text-muted">Seedling: <?= htmlspecialchars($rows[0]['seedling_name'] ?? ''); ?> — Variety: <?= htmlspecialchars($rows[0]['variety'] ?? ''); ?> | Your Stock: <span id="techStockBadge" class="badge bg-success"><?= $tech_stock; ?></span>
                <input id="allocDate" type="date" class="form-control form-control-sm d-inline-block ms-3" title="Filter by distribution date" style="width:220px; vertical-align:middle">
            </p>

            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-striped table-sm align-middle">
                            <thead>
                                <tr>
                                    <th>Date Distributed</th>
                                    <th style="width:260px">Quantity</th>
                                    <th style="width:140px">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="allocTableBody">
                                <?php if (empty($rows)): ?>
                                    <tr><td colspan="3" class="text-muted">No allocations found.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($rows as $r): ?>
                                        <tr data-allocation-id="<?= $r['allocation_id']; ?>">
                                            <td><?= htmlspecialchars($r['date_distributed']); ?></td>
                                            <td>
                                                <div class="d-flex align-items-center">
                                                    <button class="btn btn-outline-success btn-sm me-2 btn-decrease">−</button>
                                                    <input type="number" class="form-control form-control-sm qty-input me-2" value="<?= (int)$r['quantity_given']; ?>" min="0" style="width:100px">
                                                    <button class="btn btn-outline-success btn-sm me-3 btn-increase">+</button>
                                              
                                                </div>
                                            </td>
                                            <td>
                                                <button class="btn btn-danger btn-sm btn-delete">Delete</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="modal fade" id="resultModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content border-0">
                        <div class="modal-body text-center py-5">
                            <div class="success-modal-icon">✅</div>
                            <h4 class="text-success fw-bold mb-2" id="resultTitle">Success</h4>
                            <p class="text-muted mb-4" id="resultMessage"></p>
                            <button type="button" class="btn btn-success" data-bs-dismiss="modal" id="resultContinue">Continue</button>
                        </div>
                    </div>
                </div>
            </div>
        </main>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>

document.querySelectorAll('#allocTableBody tr').forEach(row => {
    const allocation_id = row.getAttribute('data-allocation-id');
    const qtyInput = row.querySelector('.qty-input');
    const btnInc = row.querySelector('.btn-increase');
    const btnDec = row.querySelector('.btn-decrease');
    const btnDel = row.querySelector('.btn-delete');

    if (btnInc) btnInc.addEventListener('click', () => adjust(allocation_id, 1, qtyInput));
    if (btnDec) btnDec.addEventListener('click', () => adjust(allocation_id, -1, qtyInput));
    if (btnDel) btnDel.addEventListener('click', () => del(allocation_id, row));

    if (qtyInput) {
        qtyInput.addEventListener('change', (e) => {
            const v = Math.max(0, parseInt(e.target.value) || 0);
            setQuantity(allocation_id, v, qtyInput);
        });
        qtyInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const v = Math.max(0, parseInt(qtyInput.value) || 0);
                setQuantity(allocation_id, v, qtyInput);
            }
        });
    }
});

function adjust(allocation_id, delta, qtyInput) {
    const form = new FormData();
    form.append('allocation_id', allocation_id);
    form.append('delta', delta);

    fetch('adjust_allocation.php', { method: 'POST', body: form })
        .then(r => r.json())
        .then(json => {
            if (json.success) {
                if (qtyInput) qtyInput.value = json.new_quantity;
                if (document.getElementById('techStockBadge') && typeof json.tech_stock !== 'undefined') {
                    document.getElementById('techStockBadge').innerText = json.tech_stock;
                }
                showResult(true, 'Updated', 'Allocation updated successfully.');
            } else {
                showResult(false, 'Error', json.error || 'Update failed');
            }
        }).catch(() => showResult(false, 'Network', 'Could not reach server'));
}

function setQuantity(allocation_id, newQty, qtyInput) {
    const form = new FormData();
    form.append('allocation_id', allocation_id);
    form.append('set_quantity', newQty);

    fetch('adjust_allocation.php', { method: 'POST', body: form })
        .then(r => r.json())
        .then(json => {
            if (json.success) {
                if (qtyInput) qtyInput.value = json.new_quantity;
                if (document.getElementById('techStockBadge') && typeof json.tech_stock !== 'undefined') {
                    document.getElementById('techStockBadge').innerText = json.tech_stock;
                }
                showResult(true, 'Updated', 'Allocation updated successfully.');
            } else {
                showResult(false, 'Error', json.error || 'Update failed');
            }
        }).catch(() => showResult(false, 'Network', 'Could not reach server'));
}

function del(allocation_id, row) {
    if (!confirm('Delete this distribution record? This will return the seedlings to your stock.')) return;
    const form = new FormData();
    form.append('allocation_id', allocation_id);
    form.append('delete', '1');

    fetch('adjust_allocation.php', { method: 'POST', body: form })
        .then(r => r.json())
        .then(json => {
            if (json.success) {
                row.remove();
                if (document.getElementById('techStockBadge') && typeof json.tech_stock !== 'undefined') {
                    document.getElementById('techStockBadge').innerText = json.tech_stock;
                }
                showResult(true, 'Deleted', `Returned ${json.returned_quantity} seedling(s) to your stock.`);
            } else {
                showResult(false, 'Error', json.error || 'Delete failed');
            }
        }).catch(() => showResult(false, 'Network', 'Could not reach server'));
}

function showResult(success, title, msg) {
    const modalEl = document.getElementById('resultModal');
    modalEl.querySelector('.success-modal-icon').innerText = success ? '✅' : '❌';
    const h = modalEl.querySelector('#resultTitle');
    h.className = success ? 'text-success fw-bold mb-2' : 'text-danger fw-bold mb-2';
    h.innerText = title;
    modalEl.querySelector('#resultMessage').innerText = msg;
    const modalInstance = bootstrap.Modal.getOrCreateInstance(modalEl);
    modalInstance.show();
    modalEl.addEventListener('hidden.bs.modal', () => {
        document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
    }, { once: true });
}

const allocDate = document.getElementById('allocDate');
if (allocDate) {
    const filterByDate = () => {
        const q = (allocDate.value || '').trim(); 
        document.querySelectorAll('#allocTableBody tr').forEach(tr => {
            if (!q) { tr.style.display = ''; return; }
            const dateCell = tr.querySelector('td');
            const cellText = (dateCell && dateCell.innerText) ? dateCell.innerText.trim().slice(0,10) : '';
            tr.style.display = cellText === q ? '' : 'none';
        });
    };
    allocDate.addEventListener('input', filterByDate);
    allocDate.addEventListener('change', filterByDate);
}
</script>
</body>
</html>
