<?php
/**
 * Stage 5 — Rekap Nilai Harian per Tanggal Pertemuan.
 * List nilai HANYA muncul ketika salah satu tanggal pertemuan diklik,
 * dan menampilkan nilai SPK yang diinput pada tanggal tersebut sebelum ditotal.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/guard.php';
require_once __DIR__ . '/../includes/scope.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/attendance_helpers.php';
require_once __DIR__ . '/../includes/grading_helpers.php';
require_once __DIR__ . '/../includes/kepsek_scope.php';

$user = require_view('grades_topic_recap');
$sc   = active_scope();
$pdo  = db();

$rombels      = $user['role'] === 'kepsek' ? kepsek_combined_rombels($user) : accessible_rombel($user);
$rid          = int_or_null($_GET['rombel_id'] ?? null);
$sid          = int_or_null($_GET['subject_id'] ?? null);
$topicId      = int_or_null($_GET['topic_id'] ?? null);
$selectedDate = trim((string)($_GET['tanggal'] ?? ''));

if (!$rid && $rombels) $rid = (int)$rombels[0]['id'];

$rombel = null; $subjects = []; $members = []; $topics = [];
$isTK = false;
$subjectKkm = null;
$meetingDates = [];
$meetingTarget = 0;
$dailyByDate = [];

if ($rid) {
    $rombel = assert_rombel_in_list($rombels, $rid);
    $isTK   = (stripos($rombel['jenjang'] ?? '', 'TK') !== false) || (stripos($rombel['nama'] ?? '', 'TK') !== false);

    $subjects = combined_scope_subjects_for_rombel($user, $rombel);
    if ($sid) {
        $validSubject = false;
        foreach ($subjects as $s) {
            if ((int)$s['id'] === $sid) {
                $validSubject = true;
                break;
            }
        }
        if (!$validSubject) $sid = null;
    }
    if (!$sid && $subjects) $sid = (int)$subjects[0]['id'];

    if ($sid) {
        assert_can_access_subject_list($subjects, $sid);
        $members = rombel_members_for_subject($rid, $sid, $sc['semester']);
        $topics  = topics_for($rid, $sid, $sc['semester']);
        if (!$isTK) $subjectKkm = subject_kkm_for($sid, (int)$rombel['tingkat']);

        if ($topicId) {
            $found = false;
            foreach ($topics as $t) if ((int)$t['id'] === $topicId) { $found = true; break; }
            if (!$found) $topicId = null;
        }

        $meetingDates  = meeting_dates_for($rid, $sid, $sc['semester'], $sc['period']);
        $meetingsCfg   = effective_meetings_for($rid, $sid, $sc['semester']);
        $meetingTarget = $sc['period'] === 'PTS'
            ? (int)($meetingsCfg['pts'] ?? 0)
            : (int)($meetingsCfg['pas'] ?? 0);

        $dailyByDate = daily_grades_by_date_for($rid, $sid, $sc['semester'], $sc['period'], $topicId);

        if ($topicId) {
            $filteredDates = [];
            foreach ($meetingDates as $tgl) {
                foreach ($members as $m) {
                    if (isset($dailyByDate[(int)$m['id']][$tgl])) {
                        $filteredDates[] = $tgl;
                        break;
                    }
                }
            }
            $meetingDates = $filteredDates;
        }

        // Validasi tanggal yang diklik; jika tidak valid / tidak ada di daftar, kosongkan
        if ($selectedDate !== '' && !in_array($selectedDate, $meetingDates, true)) {
            $selectedDate = '';
        }
    }
}

// CSV export untuk tanggal yang dipilih
if (($_GET['export'] ?? '') === 'csv' && $rombel && $sid && $selectedDate !== '') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rekap-harian-rombel'.$rid.'-mapel'.$sid.'-'.$selectedDate.'.csv"');
    $out = fopen('php://output', 'w');

    if ($isTK) {
        fputcsv($out, ['NIS', 'Nama', 'Tanggal', 'Bintang', 'Deskripsi']);
        foreach ($members as $m) {
            $msid = (int)$m['id'];
            $cell = $dailyByDate[$msid][$selectedDate] ?? null;
            fputcsv($out, [
                $m['nis'],
                $m['nama'],
                $selectedDate,
                ($cell && $cell['bintang'] !== null) ? number_format((float)$cell['bintang'], 2) : '',
                $cell ? $cell['deskripsi'] : '',
            ]);
        }
    } else {
        fputcsv($out, ['NIS', 'Nama', 'Tanggal', 'Sikap', 'Pengetahuan', 'Keterampilan']);
        foreach ($members as $m) {
            $msid = (int)$m['id'];
            $cell = $dailyByDate[$msid][$selectedDate] ?? null;
            fputcsv($out, [
                $m['nis'],
                $m['nama'],
                $selectedDate,
                $cell['sikap']        ?? '',
                $cell['pengetahuan']  ?? '',
                $cell['keterampilan'] ?? '',
            ]);
        }
    }
    fclose($out);
    exit;
}

$page_title = 'Rekap Nilai Harian';
require __DIR__ . '/../includes/header.php';
?>
<div class="card">
  <div class="card-header">
    <h3 class="card-title">Rekap Nilai Harian <?= $isTK ? '(Mode TK)' : '' ?> · <?= esc($sc['period']) ?> · Semester <?= esc($sc['semester']) ?></h3>
    <a class="btn btn-ghost btn-sm" href="<?= esc(url('grades_daily.php' . ($rid ? '?rombel_id='.$rid.($sid?'&subject_id='.$sid:'') : ''))) ?>">← Input Harian</a>
  </div>
  <div class="card-body">
    <form method="get" class="row" style="align-items:flex-end; flex-wrap:wrap; gap:.75rem">
      <div class="field" style="flex:2; min-width:240px">
        <label class="label">Rombel</label>
        <select class="select" name="rombel_id" onchange="this.form.submit()">
          <?php foreach ($rombels as $r): ?>
            <option value="<?= (int)$r['id'] ?>" <?= $rid==(int)$r['id']?'selected':'' ?>>
              <?= esc($r['jenjang'].' '.$r['tingkat'].' · '.$r['nama']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="flex:1.5; min-width:200px">
        <label class="label">Mata Pelajaran</label>
        <select class="select" name="subject_id" onchange="this.form.submit()">
          <?php if (!$subjects): ?><option value="">— Tidak ada mapel —</option><?php endif; ?>
          <?php foreach ($subjects as $s): ?>
            <option value="<?= (int)$s['id'] ?>" <?= $sid==(int)$s['id']?'selected':'' ?>>
              <?= esc(($s['kode']?($s['kode'].' · '):'').elective_subject_label($s['nama'], $s['elective_kode'] ?? null)) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="flex:1.5; min-width:200px">
        <label class="label">Pilih Subjek (Subject Topics)</label>
        <select class="select" name="topic_id" onchange="this.form.submit()" <?= !$topics ? 'disabled' : '' ?>>
          <option value="">— Semua Topik —</option>
          <?php foreach ($topics as $t): ?>
            <option value="<?= (int)$t['id'] ?>" <?= $topicId==(int)$t['id']?'selected':'' ?>>
              <?= esc(($t['kode'] ? $t['kode'].' · ' : '').$t['judul']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="flex:0 0 auto">
        <button class="btn btn-secondary" type="submit">Muat</button>
      </div>
    </form>
  </div>
</div>

<?php if ($rombel && $sid): ?>
<!-- Card Daftar Tanggal Setiap Pertemuan (Klik untuk menampilkan list nilai SPK) -->
<div class="card mt-4">
  <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:.5rem;">
    <h3 class="card-title" style="margin:0;">Tanggal Setiap Pertemuan (<?= esc($sc['period']) ?>)</h3>
    <span class="badge <?= ($meetingTarget > 0 && count($meetingDates) >= $meetingTarget) ? 'badge-success' : 'badge-warning' ?>">
      Terisi: <?= count($meetingDates) ?><?= $meetingTarget > 0 ? ' / ' . $meetingTarget : '' ?> pertemuan
    </span>
  </div>
  <div class="card-body">
    <?php if (!$topics): ?>
      <div class="empty">Belum ada subjek penilaian untuk semester ini. Buat dulu di
        <a href="<?= esc(url('admin/subject_topics.php?rombel_id='.$rid.'&subject_id='.$sid)) ?>">Subjek Penilaian</a>.
      </div>
    <?php elseif (!$meetingDates): ?>
      <div class="text-sm text-muted">Belum ada tanggal pertemuan yang memiliki nilai harian pada periode <?= esc($sc['period']) ?>.</div>
    <?php else: ?>
      <div class="text-sm text-muted mb-2">Klik salah satu tanggal pertemuan di bawah untuk menampilkan nilai SPK yang diinput:</div>
      <div class="row" style="gap:.5rem; flex-wrap:wrap;">
        <?php foreach ($meetingDates as $idx => $tgl):
          $isActive = ($selectedDate === $tgl);
          $href = '?rombel_id=' . (int)$rid . '&subject_id=' . (int)$sid
                . ($topicId ? '&topic_id=' . (int)$topicId : '')
                . '&tanggal=' . urlencode((string)$tgl);
        ?>
          <a href="<?= esc($href) ?>"
             class="btn btn-sm <?= $isActive ? 'btn-primary' : 'btn-secondary' ?>"
             style="text-decoration:none;">
            Pertemuan <?= $idx + 1 ?>: <strong><?= esc((string)$tgl) ?></strong>
          </a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- List Nilai SPK HANYA muncul jika tanggal pertemuan sudah diklik -->
<?php if ($selectedDate !== ''): ?>
<div class="card mt-4">
  <div class="card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:.5rem;">
    <h3 class="card-title" style="margin:0;">
      Nilai SPK Diinput — Pertemuan <?= (int)(array_search($selectedDate, $meetingDates, true) + 1) ?> (<?= esc($selectedDate) ?>)
    </h3>
    <div class="row" style="gap:.5rem;">
      <a class="btn btn-ghost btn-sm"
         href="?rombel_id=<?= (int)$rid ?>&subject_id=<?= (int)$sid ?><?= $topicId ? '&topic_id='.(int)$topicId : '' ?>&tanggal=<?= urlencode($selectedDate) ?>&export=csv">
        Export CSV
      </a>
      <a class="btn btn-ghost btn-sm"
         href="?rombel_id=<?= (int)$rid ?>&subject_id=<?= (int)$sid ?><?= $topicId ? '&topic_id='.(int)$topicId : '' ?>">
        Tutup List
      </a>
    </div>
  </div>
  <div class="card-body">
    <?php if (!$members): ?>
      <div class="empty">Rombel ini belum memiliki anggota.</div>
    <?php else: ?>
      <?php if (!$isTK && $subjectKkm !== null): ?>
        <div class="text-sm text-muted mb-2">
          KKM mapel ini untuk kelas <?= esc((string)$rombel['tingkat']) ?>:
          <strong class="text-kkm-below"><?= esc(fmt_kkm($subjectKkm)) ?></strong>
          — nilai di bawah ambang ini ditandai merah.
        </div>
      <?php endif; ?>
      <div class="table-wrap">
        <table class="t">
          <thead>
            <tr>
              <th style="width:48px">#</th>
              <th>NIS</th>
              <th>Nama</th>
              <?php if ($isTK): ?>
                <th style="width:120px; text-align:center;">Bintang</th>
                <th>Deskripsi</th>
              <?php else: ?>
                <th style="width:110px; text-align:center;"><span class="badge badge-info">Sikap</span></th>
                <th style="width:130px; text-align:center;"><span class="badge badge-primary">Pengetahuan</span></th>
                <th style="width:130px; text-align:center;"><span class="badge badge-success">Keterampilan</span></th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($members as $i => $m):
            $msid = (int)$m['id'];
            $cell = $dailyByDate[$msid][$selectedDate] ?? null;
          ?>
            <tr>
              <td class="text-center"><?= $i + 1 ?></td>
              <td><?= esc($m['nis']) ?></td>
              <td><strong><?= esc($m['nama']) ?></strong></td>
              <?php if ($isTK): ?>
                <td class="text-center">
                  <?= ($cell && $cell['bintang'] !== null) ? '<strong>'.esc(number_format((float)$cell['bintang'], 2)).'</strong>' : '<span class="text-muted">—</span>' ?>
                </td>
                <td><?= ($cell && $cell['deskripsi'] !== '') ? esc($cell['deskripsi']) : '<span class="text-muted">—</span>' ?></td>
              <?php else:
                $vSi = $cell['sikap']        ?? null;
                $vPe = $cell['pengetahuan']  ?? null;
                $vKe = $cell['keterampilan'] ?? null;
              ?>
                <td class="text-center<?= kkm_below($vSi, $subjectKkm) ? ' cell-kkm-below' : '' ?>">
                  <?php if ($vSi !== null): ?>
                    <strong class="<?= kkm_below($vSi, $subjectKkm) ? 'text-kkm-below' : '' ?>"><?= esc((string)$vSi) ?></strong>
                  <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                </td>
                <td class="text-center<?= kkm_below($vPe, $subjectKkm) ? ' cell-kkm-below' : '' ?>">
                  <?php if ($vPe !== null): ?>
                    <strong class="<?= kkm_below($vPe, $subjectKkm) ? 'text-kkm-below' : '' ?>"><?= esc((string)$vPe) ?></strong>
                  <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                </td>
                <td class="text-center<?= kkm_below($vKe, $subjectKkm) ? ' cell-kkm-below' : '' ?>">
                  <?php if ($vKe !== null): ?>
                    <strong class="<?= kkm_below($vKe, $subjectKkm) ? 'text-kkm-below' : '' ?>"><?= esc((string)$vKe) ?></strong>
                  <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="text-sm text-muted mt-3">
        Menampilkan nilai asli <strong>SPK (Sikap, Pengetahuan, Keterampilan)</strong> yang diinput pada tanggal <strong><?= esc($selectedDate) ?></strong> sebelum ditotal. Total nilai akhir hanya ditampilkan di halaman
        <a href="<?= esc(url('final_grades.php?rombel_id='.$rid.'&subject_id='.$sid)) ?>">Nilai Akhir <?= esc($sc['period']) ?></a>.
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
