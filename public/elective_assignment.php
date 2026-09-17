<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/guard.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/elective_helpers.php';
require_once __DIR__ . '/../includes/wali_helpers.php';

$user = require_view('elective_assignment');
$canEdit = can_edit('elective_assignment', $user);

$pdo = db();
$sc  = active_scope();
$semester = $sc['semester']; // ganjil | genap
$err = null;

// Wali rombels visible to current user (admin sees all; guru wali sees own)
// Determine which rombels this user can use for assigning electives.
// Admin/administrator should be able to access all rombels; previously this
// page used `accessible_wali_rombel()` which limited access to walikelas.
if (($user['role'] ?? '') === 'administrator' || ($user['role'] ?? '') === 'admin') {
  $st = $pdo->prepare(
    "SELECT id, jenjang, tingkat, nama
     FROM rombel
     WHERE academic_year_id = :y AND deleted_at IS NULL
     ORDER BY FIELD(jenjang,'SD','SMP','SMA'), tingkat, nama"
  );
  $st->execute(['y' => $sc['year_id']]);
  $myRombels = $st->fetchAll();
} else {
  $myRombels = accessible_wali_rombel($user);
}
$myRombelIds = array_map(fn($r) => (int)$r['id'], $myRombels);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf_check();
        require_edit('elective_assignment');
        $op = (string)($_POST['op'] ?? '');

        if ($op === 'assign') {
            if (!$myRombelIds) {
                throw new RuntimeException('Akses tidak sah.');
            }

            $eid = (int)($_POST['elective_id'] ?? 0);
            $assignmentValues = $_POST['assignments'] ?? [];
            // Opsional: apakah nilai yang sudah diinput ikut disinkron ke
            // sub-kelas baru saat siswa dipindahkan DALAM semester yang
            // sama. Default ON (checkbox checked) supaya perilaku aman-nilai
            // menjadi default, tapi admin/wali bisa mematikannya per-simpan
            // kalau memang ingin nilai lama TIDAK ikut pindah.
            $syncGrades = !empty($_POST['sync_grades']);

            $st = $pdo->prepare(
                "SELECT 1 FROM elective_rombels er
                   JOIN electives e ON e.id = er.elective_id
                  WHERE er.elective_id = :e
                    AND er.rombel_id IN (" . implode(',', $myRombelIds) . ")
                    AND e.academic_year_id = :y
                    AND e.deleted_at IS NULL"
            );
            $st->execute(['e' => $eid, 'y' => $sc['year_id']]);
            if (!$st->fetchColumn()) {
                throw new RuntimeException('Mapel pilihan tidak ditemukan atau tidak dapat diakses.');
            }

            $students = elective_students($eid, $myRombelIds);

            // Snapshot the CURRENT (pre-save) assignment + shadow subject for
            // this elective/semester, so we can tell -- per student -- whether
            // this save is actually a move to a different sub-kelas, and know
            // which old subject_id the already-recorded grades live under.
            $prevMap = [];
            $stPrev = $pdo->prepare(
                "SELECT ea.student_id, ea.elective_class_id, ec.subject_id
                   FROM elective_assignments ea
                   JOIN elective_classes ec ON ec.id = ea.elective_class_id
                  WHERE ea.elective_id = :e AND ea.semester = :sem"
            );
            $stPrev->execute(['e' => $eid, 'sem' => $semester]);
            foreach ($stPrev->fetchAll() as $row) {
                $prevMap[(int)$row['student_id']] = [
                    'class_id'   => (int)$row['elective_class_id'],
                    'subject_id' => $row['subject_id'] !== null ? (int)$row['subject_id'] : null,
                ];
            }

            $pdo->beginTransaction();
            try {
                foreach ($students as $student) {
                    $sid = (int)$student['id'];
                    if (!array_key_exists((string)$sid, $assignmentValues)) {
                        continue;
                    }

                    $st = $pdo->prepare(
                        "SELECT 1 FROM elective_rombels er
                           JOIN rombel_members rm ON rm.rombel_id = er.rombel_id
                          WHERE er.elective_id = :e AND rm.student_id = :s
                            AND er.rombel_id IN (" . implode(',', $myRombelIds) . ")"
                    );
                    $st->execute(['e' => $eid, 's' => $sid]);
                    if (!$st->fetchColumn()) {
                        throw new RuntimeException('Siswa bukan anggota rombel yang terkait mapel ini atau Anda tidak memiliki akses.');
                    }

                    $cid = int_or_null($assignmentValues[(string)$sid] ?? null);
                    $prev = $prevMap[$sid] ?? null;

                    if ($cid === null) {
                        $pdo->prepare("DELETE FROM elective_assignments WHERE elective_id = :e AND student_id = :s AND semester = :sem")
                            ->execute(['e' => $eid, 's' => $sid, 'sem' => $semester]);
                    } else {
                        $st = $pdo->prepare("SELECT id, subject_id FROM elective_classes WHERE id = :c AND elective_id = :e AND deleted_at IS NULL");
                        $st->execute(['c' => $cid, 'e' => $eid]);
                        $newClass = $st->fetch();
                        if (!$newClass) {
                            throw new RuntimeException('Sub-kelas tidak valid.');
                        }

                        $pdo->prepare(
                            "INSERT INTO elective_assignments (elective_id, elective_class_id, student_id, semester, assigned_by)
                             VALUES (:e, :c, :s, :sem, :by)
                             ON DUPLICATE KEY UPDATE elective_class_id = VALUES(elective_class_id), assigned_by = VALUES(assigned_by)"
                        )->execute(['e' => $eid, 'c' => $cid, 's' => $sid, 'sem' => $semester, 'by' => $user['id']]);

                        // Same-semester move to a different sub-kelas: carry the
                        // already-recorded grades over to the new sub-kelas's
                        // shadow subject (if the admin/wali opted in via the
                        // "sync_grades" checkbox), so they don't disappear
                        // from the UI. A cross-semester move never reaches
                        // this branch as a "previous" row for THIS semester,
                        // so old-semester history is untouched by design
                        // regardless of this toggle.
                        if (
                            $syncGrades
                            && $prev
                            && $prev['class_id'] !== $cid
                            && $prev['subject_id'] !== null
                            && $newClass['subject_id'] !== null
                            && (int)$newClass['subject_id'] !== $prev['subject_id']
                        ) {
                            elective_migrate_student_grades($sid, $prev['subject_id'], (int)$newClass['subject_id'], $semester);
                        }
                    }
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }

            audit('save', "elective_assign:e{$eid}:" . $semester);
            flash('success', 'Penempatan siswa diperbarui.');
            redirect('elective_assignment.php?elective_id=' . $eid);
        }
    } catch (Throwable $e) {
        $err = ($e instanceof PDOException) ? friendly_db_error($e) : $e->getMessage();
    }
}

$accessibleElectives = [];
if ($myRombelIds) {
    $useCategory = false;
    try {
        $pdo->query('SELECT category_id FROM electives LIMIT 1');
        $useCategory = true;
    } catch (Throwable $e) {
        $useCategory = false;
    }

    if ($useCategory) {
        $sql = "SELECT DISTINCT e.*, sc.nama AS category_name
                 FROM electives e
                 LEFT JOIN subject_categories sc ON sc.id = e.category_id
                 JOIN elective_rombels er ON er.elective_id = e.id
                 WHERE er.rombel_id IN (" . implode(',', $myRombelIds) . ")
                   AND e.academic_year_id = :y
                   AND e.deleted_at IS NULL
                 ORDER BY e.nama";
    } else {
        $sql = "SELECT DISTINCT e.*
                 FROM electives e
                 JOIN elective_rombels er ON er.elective_id = e.id
                 WHERE er.rombel_id IN (" . implode(',', $myRombelIds) . ")
                   AND e.academic_year_id = :y
                   AND e.deleted_at IS NULL
                 ORDER BY e.nama";
    }

    $st = $pdo->prepare($sql);
    $st->execute(['y' => $sc['year_id']]);
    $accessibleElectives = $st->fetchAll();
}

$electiveId = int_or_null($_GET['elective_id'] ?? null);
$selectedElective = null;
$electiveRombels = [];
$students = [];
$classes = [];
$classCounts = [];

if ($electiveId) {
    foreach ($accessibleElectives as $e) {
        if ((int)$e['id'] === $electiveId) {
            $selectedElective = $e;
            break;
        }
    }
    if ($selectedElective) {
        $electiveRombels = elective_rombels_for($electiveId);
        $students = elective_students($electiveId, $myRombelIds);
        $classes = elective_classes($electiveId);
        $classCounts = elective_class_counts($electiveId, $semester);

        $assignMap = [];
        if ($students) {
            $st = $pdo->prepare(
                "SELECT student_id, elective_class_id FROM elective_assignments
                 WHERE elective_id = :e AND semester = :sem"
            );
            $st->execute(['e' => $electiveId, 'sem' => $semester]);
            foreach ($st->fetchAll() as $row) {
                $assignMap[(int)$row['student_id']] = (int)$row['elective_class_id'];
            }
        }
    } else {
        $err = $err ?: 'Mapel pilihan tidak ditemukan atau Anda tidak memiliki akses.';
    }
}

$page_title = 'Mapel Pilihan — Penempatan Siswa';
require __DIR__ . '/../includes/header.php';
?>

<?php if ($err): ?><div class="alert alert-error"><?= esc($err) ?></div><?php endif; ?>

<div class="card">
  <div class="card-header between" style="align-items:flex-start; gap:.75rem;">
    <div>
      <h3 class="card-title">Penempatan Mapel Pilihan</h3>
      <div class="text-xs text-muted">Pilih mapel pilihan dari daftar, lalu buka detail untuk menugaskan siswa ke sub-kelas.</div>
    </div>
    <div class="text-xs text-muted">Semester aktif: <strong><?= esc(ucfirst($semester)) ?></strong></div>
  </div>
  <?php if (!$canEdit): ?>
    <div class="card-body" style="border-top:1px solid var(--border); background: rgba(255,193,7,0.06);">
      <div class="alert alert-info" style="margin:0;">
        <strong>Mode lihat saja:</strong> Anda hanya dapat melihat data penempatan mapel pilihan untuk kelas yang diwalikan. Jika ingin mengubah data, silakan hubungi admin.
      </div>
    </div>
  <?php endif; ?>
  <div class="card-body">
    <?php if (!$myRombels): ?>
      <div class="alert alert-info">Tidak ada rombel walikan untuk akun ini.</div>
    <?php elseif (!$accessibleElectives): ?>
      <div class="alert alert-info">Tidak ada mapel pilihan tersedia untuk rombel Anda. Hubungi admin.</div>
    <?php elseif (!$selectedElective): ?>
      <div class="table-wrap">
        <table class="t">
          <thead>
            <tr>
              <th>Kode</th>
              <th>Nama</th>
              <th>Kategori</th>
              <th>Jenjang</th>
              <th>Rombel</th>
              <th>Sub-kelas</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($accessibleElectives as $el): ?>
              <?php $rombelList = elective_rombels_for((int)$el['id']); ?>
              <tr>
                <td><strong><?= esc($el['kode']) ?></strong></td>
                <td><?= esc($el['nama']) ?></td>
                <td><?= esc($el['category_name'] ?? '-') ?></td>
                <td><span class="badge badge-primary"><?= esc($el['jenjang']) ?></span></td>
                <td>
                  <?php foreach ($rombelList as $rb): ?>
                    <div><?= esc($rb['jenjang'].' '.$rb['tingkat'].' · '.$rb['nama']) ?></div>
                  <?php endforeach; ?>
                </td>
                <td><?= count(elective_classes((int)$el['id'])) ?> opsi</td>
                <td style="text-align:right; white-space:nowrap;">
                  <a class="btn btn-secondary btn-sm" href="?elective_id=<?= (int)$el['id'] ?>">Detail</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <div class="card mb-3">
        <div class="card-body">
          <div class="between" style="gap:1rem; align-items:flex-start; flex-wrap:wrap;">
            <div>
              <h3 class="card-title" style="margin-bottom:.25rem;"><?= esc($selectedElective['kode'] . ' — ' . $selectedElective['nama']) ?></h3>
              <div class="text-sm text-muted">Kategori: <?= esc($selectedElective['category_name'] ?? '-') ?> · Jenjang <?= esc($selectedElective['jenjang']) ?></div>
            </div>
            <a class="btn btn-ghost btn-sm" href="<?= esc(url('elective_assignment.php')) ?>">Kembali ke daftar</a>
          </div>
          <div class="text-xs text-muted" style="margin-top:.75rem; display:flex; gap:1rem; flex-wrap:wrap;">
            <span><strong>Rombel terkait:</strong></span>
            <?php foreach ($electiveRombels as $rb): ?>
              <span><?= esc($rb['jenjang'].' '.$rb['tingkat'].' · '.$rb['nama']) ?></span>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <?php if (!$classes): ?>
        <div class="alert alert-warning">Belum ada sub-kelas untuk mapel ini. Hubungi admin.</div>
      <?php elseif (!$students): ?>
        <div class="alert alert-info">Belum ada siswa pada rombel terkait.</div>
      <?php else: ?>
        <form method="post" style="margin:0;" id="assignForm">
          <?= csrf_field() ?>
          <input type="hidden" name="op" value="assign">
          <input type="hidden" name="elective_id" value="<?= (int)$selectedElective['id'] ?>">
          <?php if ($canEdit): ?>
            <div class="between" style="margin-bottom:1rem; justify-content:flex-end;">
              <input type="hidden" name="sync_grades" id="syncGradesField" value="1">
              <button class="btn btn-primary" type="submit" id="assignSubmitBtn">Simpan</button>
            </div>
          <?php endif; ?>
          <div class="table-wrap">
            <table class="t">
              <thead>
                <tr>
                  <th style="width:32px">#</th>
                  <th>Rombel</th>
                  <th>NIS</th>
                  <th>Nama</th>
                  <th>Sub-kelas</th>
                </tr>
              </thead>
              <tbody>
                <?php $i = 1; foreach ($students as $s): $cur = $assignMap[(int)$s['id']] ?? null; ?>
                  <tr>
                    <td><?= $i++ ?></td>
                    <td><?= esc($s['jenjang'] . ' ' . $s['tingkat'] . ' · ' . $s['rombel_nama']) ?></td>
                    <td class="text-muted"><?= esc($s['nis']) ?></td>
                    <td><?= esc($s['nama']) ?></td>
                    <td>
                      <select class="select select-sm" name="assignments[<?= (int)$s['id'] ?>]" <?= $canEdit ? '' : 'disabled' ?> style="min-width:180px; max-width:320px; width:100%;">
                        <option value="">— pilih sub-kelas —</option>
                        <?php foreach ($classes as $c): ?>
                          <option value="<?= (int)$c['id'] ?>" <?= ($cur === (int)$c['id']) ? 'selected' : '' ?>>
                            <?= esc($c['nama']) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </form>
        <div class="text-xs text-muted" style="margin-top:.75rem;">Tip: pilih sub-kelas untuk siswa lalu klik Simpan untuk memperbarui seluruh penempatan pada halaman ini. Kalau ada siswa yang dipindah ke sub-kelas lain dalam semester yang sama dan sudah punya nilai tersimpan, akan muncul konfirmasi sebelum disimpan. Pemindahan ke semester lain tidak terpengaruh — riwayat semester sebelumnya selalu tersimpan apa adanya.</div>

        <?php if ($canEdit): ?>
        <div id="moveConfirmModal" class="modal" style="display:none;">
          <div class="modal-backdrop" onclick="closeMoveConfirmModal()"></div>
          <div class="modal-content">
            <div class="modal-header">
              <h3 class="modal-title">Konfirmasi Pemindahan Sub-Kelas</h3>
              <button class="modal-close" type="button" onclick="closeMoveConfirmModal()">×</button>
            </div>
            <div class="modal-body">
              <p style="color:#666; margin-bottom:1rem;">Siswa berikut sudah memiliki nilai tersimpan di sub-kelas sebelumnya:</p>
              <ul id="moveConfirmList" style="margin:0 0 1.25rem; padding-left:1.25rem; max-height:240px; overflow:auto;"></ul>
              <p style="color:#666; margin-bottom:1.25rem;">Nilai yang sudah diinput di sub-kelas sebelumnya mau dipindahkan ke sub-kelas baru, atau tidak?</p>
              <div style="display:flex; gap:.6rem; flex-wrap:wrap; justify-content:flex-end;">
                <button type="button" class="btn btn-ghost" onclick="submitAssignForm(0)">Ganti Saja</button>
                <button type="button" class="btn btn-primary" onclick="submitAssignForm(1)">Ganti &amp; Salin Nilai</button>
              </div>
            </div>
          </div>
        </div>

        <style>
        #moveConfirmModal.modal { position: fixed; top: 0; left: 0; width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; z-index: 1000; }
        #moveConfirmModal .modal-backdrop { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); }
        #moveConfirmModal .modal-content { position: relative; background: white; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,0.15); width: 90%; max-width: 520px; max-height: 90vh; overflow: auto; }
        #moveConfirmModal .modal-header { display: flex; justify-content: space-between; align-items: center; padding: 1.25rem 1.5rem; border-bottom: 1px solid #e0e0e0; }
        #moveConfirmModal .modal-title { margin: 0; font-size: 1.15rem; font-weight: 600; }
        #moveConfirmModal .modal-close { background: none; border: none; font-size: 1.5rem; cursor: pointer; padding: 0; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center; }
        #moveConfirmModal .modal-close:hover { background: #f5f5f5; border-radius: 4px; }
        #moveConfirmModal .modal-body { padding: 1.25rem 1.5rem 1.5rem; }
        #moveConfirmModal #moveConfirmList li { margin-bottom: .35rem; font-size: .875rem; }
        </style>

        <script>
        (function () {
          var form = document.getElementById('assignForm');
          var submitBtn = document.getElementById('assignSubmitBtn');
          var syncField = document.getElementById('syncGradesField');
          var bypassCheck = false;

          form.addEventListener('submit', function (e) {
            if (bypassCheck) { return; } // real submit after modal decision (or no-popup path)
            e.preventDefault();

            var assignments = {};
            form.querySelectorAll('select[name^="assignments["]').forEach(function (sel) {
              var m = sel.name.match(/assignments\[(\d+)\]/);
              if (m) { assignments[m[1]] = sel.value; }
            });

            submitBtn.disabled = true;
            var originalLabel = submitBtn.textContent;
            submitBtn.textContent = 'Memeriksa...';

            fetch('<?= esc(url('elective_assignment_api.php')) ?>', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': '<?= esc(csrf_token()) ?>'
              },
              body: JSON.stringify({
                action: 'check_moves',
                elective_id: <?= (int)$selectedElective['id'] ?>,
                assignments: assignments
              })
            })
              .then(function (r) { return r.json(); })
              .then(function (data) {
                submitBtn.disabled = false;
                submitBtn.textContent = originalLabel;

                if (!data.success) {
                  // Failed to check (network/permission issue) -- fall back to
                  // asking via the modal rather than silently guessing, unless
                  // there were clearly no moves to worry about.
                  alert(data.error || 'Gagal memeriksa data pemindahan. Silakan coba lagi.');
                  return;
                }

                var affected = (data.moves || []).filter(function (m) { return m.has_data; });
                if (affected.length === 0) {
                  // Nobody being moved has any existing grades -- nothing to
                  // ask about, just save directly.
                  submitAssignForm(1);
                  return;
                }

                var list = document.getElementById('moveConfirmList');
                list.innerHTML = '';
                affected.forEach(function (m) {
                  var li = document.createElement('li');
                  li.textContent = m.student_name + ': ' + m.from_class + ' → ' + m.to_class;
                  list.appendChild(li);
                });
                document.getElementById('moveConfirmModal').style.display = 'flex';
              })
              .catch(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = originalLabel;
                alert('Gagal memeriksa data pemindahan. Periksa koneksi Anda lalu coba lagi.');
              });
          });

          window.closeMoveConfirmModal = function () {
            document.getElementById('moveConfirmModal').style.display = 'none';
            // X / backdrop click cancels the whole save -- nothing is submitted.
          };

          window.submitAssignForm = function (syncGrades) {
            syncField.value = syncGrades ? '1' : '0';
            document.getElementById('moveConfirmModal').style.display = 'none';
            bypassCheck = true;
            form.submit();
          };
        })();
        </script>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>