<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/guard.php';
require_once __DIR__ . '/../../includes/admin_helpers.php';
require_once __DIR__ . '/../../includes/scope.php';
$u = require_view('academic_years'); // Administrator only per spec

$pdo = db();
$action = $_GET['action'] ?? 'list';
$err = null;
$editYearId = int_or_null($_GET['edit'] ?? null);
$editYear = null;
$editDates = [];

function normalize_jenjang($value): string
{
    $v = trim((string)($value ?? ''));
    return in_array($v, ['TK', 'SD', 'SMP', 'SMA'], true) ? $v : 'TK';
}

function ensure_jenjang_enum_support(PDO $pdo): void
{
    $tables = [
        'students' => 'NOT NULL',
        'rombel' => 'NOT NULL',
        'character_aspects' => "NOT NULL DEFAULT 'SD'",
        'electives' => 'NOT NULL',
        'kkm_settings' => 'NOT NULL',
        'report_templates' => 'NOT NULL',
        'report_signatures' => 'NOT NULL',
        'subject_jenjang_map' => 'NOT NULL',
    ];

    foreach ($tables as $table => $definition) {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'jenjang'");
        $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!$col) {
            continue;
        }

        if (stripos($col['Type'], "enum('TK'") !== false) {
            continue;
        }

        $pdo->exec("ALTER TABLE `$table` MODIFY COLUMN `jenjang` ENUM('TK','SD','SMP','SMA') $definition");
    }
}

function save_period_ranges(PDO $pdo, int $yearId, string $semester, ?string $ptsStart, ?string $ptsEnd, ?string $pasStart, ?string $pasEnd, int $userId): void
{
    $pdo->prepare(
        "INSERT INTO academic_period_ranges
         (academic_year_id, semester, pts_start, pts_end, pas_start, pas_end, updated_by)
         VALUES (:y, :sem, :ps, :pe, :as_, :ae, :u)
         ON DUPLICATE KEY UPDATE
           pts_start = VALUES(pts_start),
           pts_end   = VALUES(pts_end),
           pas_start = VALUES(pas_start),
           pas_end   = VALUES(pas_end),
           updated_by = VALUES(updated_by)"
    )->execute([
        'y'   => $yearId,
        'sem' => $semester,
        'ps'  => $ptsStart ?: null,
        'pe'  => $ptsEnd ?: null,
        'as_' => $pasStart ?: null,
        'ae'  => $pasEnd ?: null,
        'u'   => $userId,
    ]);
}

// ---------- POST handlers ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        csrf_check();
        $op = (string)($_POST['op'] ?? '');

        $validateDate = function (string $value, string $label): string {
            $d = DateTime::createFromFormat('Y-m-d', $value);
            if (!$d || $d->format('Y-m-d') !== $value) {
                throw new RuntimeException("$label harus format YYYY-MM-DD.");
            }
            return $value;
        };

        $validateOptDate = function (?string $value, string $label) use ($validateDate): ?string {
            $v = trim((string)($value ?? ''));
            if ($v === '') return null;
            return $validateDate($v, $label);
        };

        if ($op === 'create') {
            require_administrator();
            $label = req_str($_POST, 'label', 9);
            if (!preg_match('#^\d{4}/\d{4}$#', $label)) {
                throw new RuntimeException('Format tahun ajaran: YYYY/YYYY (contoh 2025/2026).');
            }
            $ganjil_start = $validateDate(req_str($_POST, 'ganjil_start', 10), 'Semester Ganjil mulai');
            $ganjil_end   = $validateDate(req_str($_POST, 'ganjil_end', 10),   'Semester Ganjil selesai');
            $genap_start  = $validateDate(req_str($_POST, 'genap_start', 10),  'Semester Genap mulai');
            $genap_end    = $validateDate(req_str($_POST, 'genap_end', 10),    'Semester Genap selesai');

            $gj_pts_start = $validateOptDate($_POST['ganjil_pts_start'] ?? null, 'Ganjil PTS mulai');
            $gj_pts_end   = $validateOptDate($_POST['ganjil_pts_end']   ?? null, 'Ganjil PTS selesai');
            $gj_pas_start = $validateOptDate($_POST['ganjil_pas_start'] ?? null, 'Ganjil PAS mulai');
            $gj_pas_end   = $validateOptDate($_POST['ganjil_pas_end']   ?? null, 'Ganjil PAS selesai');

            $gn_pts_start = $validateOptDate($_POST['genap_pts_start'] ?? null, 'Genap PTS mulai');
            $gn_pts_end   = $validateOptDate($_POST['genap_pts_end']   ?? null, 'Genap PTS selesai');
            $gn_pas_start = $validateOptDate($_POST['genap_pas_start'] ?? null, 'Genap PAS mulai');
            $gn_pas_end   = $validateOptDate($_POST['genap_pas_end']   ?? null, 'Genap PAS selesai');

            $copy_from  = int_or_null($_POST['copy_from'] ?? null);
            $set_active = !empty($_POST['set_active']);

            if ($ganjil_start > $ganjil_end) throw new RuntimeException('Semester Ganjil: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($genap_start > $genap_end)   throw new RuntimeException('Semester Genap: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gj_pts_start && $gj_pts_end && $gj_pts_start > $gj_pts_end) throw new RuntimeException('Ganjil PTS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gj_pas_start && $gj_pas_end && $gj_pas_start > $gj_pas_end) throw new RuntimeException('Ganjil PAS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gn_pts_start && $gn_pts_end && $gn_pts_start > $gn_pts_end) throw new RuntimeException('Genap PTS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gn_pas_start && $gn_pas_end && $gn_pas_start > $gn_pas_end) throw new RuntimeException('Genap PAS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');

            ensure_jenjang_enum_support($pdo);
            $pdo->beginTransaction();

            // 1) create the new year + semester state rows
            $pdo->prepare("INSERT INTO academic_years (label, is_active) VALUES (:l, 0)")
                ->execute(['l' => $label]);
            $newId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO semesters_state (academic_year_id, semester, start_date, end_date)
                           VALUES (:y1,'ganjil',:g1s,:g1e),(:y2,'genap',:g2s,:g2e)")
                ->execute([
                    'y1' => $newId,
                    'y2' => $newId,
                    'g1s' => $ganjil_start,
                    'g1e' => $ganjil_end,
                    'g2s' => $genap_start,
                    'g2e' => $genap_end,
                ]);

            // 1b) save PTS & PAS date ranges
            save_period_ranges($pdo, $newId, 'ganjil', $gj_pts_start, $gj_pts_end, $gj_pas_start, $gj_pas_end, (int)$u['id']);
            save_period_ranges($pdo, $newId, 'genap',  $gn_pts_start, $gn_pts_end, $gn_pas_start, $gn_pas_end, (int)$u['id']);

            // 2) deep copy if requested
            if ($copy_from) {
                $map = function (array $m, $k) { return isset($m[$k]) ? $m[$k] : null; };

                $catMap = [];
                $s = $pdo->prepare("SELECT id, nama FROM subject_categories WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO subject_categories (academic_year_id, nama) VALUES (:y,:n)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute(['y' => $newId, 'n' => $r['nama']]);
                    $catMap[(int)$r['id']] = (int)$pdo->lastInsertId();
                }

                $subjMap = [];
                $s = $pdo->prepare("SELECT id, kode, nama, category_id
                                    FROM subjects
                                    WHERE academic_year_id = :y AND deleted_at IS NULL
                                      AND elective_class_id IS NULL");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO subjects (academic_year_id, kode, nama, category_id)
                                      VALUES (:y, :k, :n, :c)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute([
                        'y' => $newId,
                        'k' => $r['kode'],
                        'n' => $r['nama'],
                        'c' => $r['category_id'] ? $map($catMap, (int)$r['category_id']) : null,
                    ]);
                    $subjMap[(int)$r['id']] = (int)$pdo->lastInsertId();
                }

                if ($subjMap) {
                    $s = $pdo->prepare("SELECT subject_id, jenjang FROM subject_jenjang_map
                                        WHERE subject_id IN (" . implode(',', array_keys($subjMap)) . ")");
                    $s->execute();
                    $ins = $pdo->prepare("INSERT IGNORE INTO subject_jenjang_map (subject_id, jenjang) VALUES (:s,:j)");
                    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $ins->execute(['s' => $subjMap[(int)$r['subject_id']], 'j' => normalize_jenjang($r['jenjang'] ?? null)]);
                    }
                }

                $stuMap = [];
                $s = $pdo->prepare("SELECT * FROM students
                                    WHERE academic_year_id = :y AND deleted_at IS NULL");
                $s->execute(['y' => $copy_from]);
                $cols = ['nisn','nis','nama','jenjang','tingkat','jk','tempat_lahir','tgl_lahir',
                         'alamat','nama_ayah','nama_ibu','pekerjaan_ayah','pekerjaan_ibu',
                         'telp_ortu','foto_path','is_active'];
                $colList   = 'academic_year_id,' . implode(',', $cols);
                $placeList = ':academic_year_id,' . implode(',', array_map(fn($c)=>':'.$c, $cols));
                $ins = $pdo->prepare("INSERT INTO students ($colList) VALUES ($placeList)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $params = ['academic_year_id' => $newId];
                    foreach ($cols as $c) {
                        $params[$c] = ($c === 'jenjang') ? normalize_jenjang($r[$c] ?? null) : $r[$c];
                    }
                    $ins->execute($params);
                    $stuMap[(int)$r['id']] = (int)$pdo->lastInsertId();
                }

                $rombelMap = [];
                $s = $pdo->prepare("SELECT * FROM rombel
                                    WHERE academic_year_id = :y AND deleted_at IS NULL");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO rombel
                    (academic_year_id, jenjang, tingkat, nama, wali_id, kapasitas)
                    VALUES (:y,:j,:t,:n,:w,:k)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute([
                        'y' => $newId,
                        'j' => normalize_jenjang($r['jenjang'] ?? null),
                        't' => $r['tingkat'],
                        'n' => $r['nama'],
                        'w' => $r['wali_id'],
                        'k' => $r['kapasitas'],
                    ]);
                    $rombelMap[(int)$r['id']] = (int)$pdo->lastInsertId();
                }

                if ($rombelMap) {
                    $s = $pdo->prepare("SELECT rombel_id, student_id FROM rombel_members
                                        WHERE rombel_id IN (" . implode(',', array_keys($rombelMap)) . ")");
                    $s->execute();
                    $ins = $pdo->prepare("INSERT IGNORE INTO rombel_members (rombel_id, student_id) VALUES (:r,:s)");
                    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $newSid = $stuMap[(int)$r['student_id']] ?? null;
                        if (!$newSid) continue;
                        $ins->execute([
                            'r' => $rombelMap[(int)$r['rombel_id']],
                            's' => $newSid,
                        ]);
                    }
                }

                if ($rombelMap) {
                    $s = $pdo->prepare("SELECT rombel_id, subject_id, teacher_id, semester
                                        FROM rombel_subject_teachers
                                        WHERE rombel_id IN (" . implode(',', array_keys($rombelMap)) . ")");
                    $s->execute();
                    $ins = $pdo->prepare("INSERT IGNORE INTO rombel_subject_teachers
                        (rombel_id, subject_id, teacher_id, semester) VALUES (:r,:s,:t,:sem)");
                    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $newSubj = $subjMap[(int)$r['subject_id']] ?? null;
                        if (!$newSubj) continue;
                        $ins->execute([
                            'r'   => $rombelMap[(int)$r['rombel_id']],
                            's'   => $newSubj,
                            't'   => $r['teacher_id'],
                            'sem' => $r['semester'],
                        ]);
                    }
                }

                $s = $pdo->prepare("SELECT teacher_id FROM teacher_years WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT IGNORE INTO teacher_years (teacher_id, academic_year_id) VALUES (:t,:y)");
                foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                    $ins->execute(['t' => $tid, 'y' => $newId]);
                }

                $s = $pdo->prepare("SELECT jenjang, grade, min_val, max_val, predikat
                                    FROM kkm_settings WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO kkm_settings
                    (academic_year_id, jenjang, grade, min_val, max_val, predikat)
                    VALUES (:y,:j,:g,:mn,:mx,:p)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute([
                        'y'=>$newId,'j'=>$r['jenjang'],'g'=>$r['grade'],
                        'mn'=>$r['min_val'],'mx'=>$r['max_val'],'p'=>$r['predikat']
                    ]);
                }

                $s = $pdo->prepare("SELECT nama, kategori FROM character_aspects WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO character_aspects (academic_year_id, nama, kategori) VALUES (:y,:n,:k)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute(['y'=>$newId,'n'=>$r['nama'],'k'=>$r['kategori']]);
                }

                $s = $pdo->prepare("SELECT jenjang, layout_json, header_img, footer_img
                                    FROM report_templates WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO report_templates
                    (academic_year_id, jenjang, layout_json, header_img, footer_img)
                    VALUES (:y,:j,:l,:h,:f)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute([
                        'y'=>$newId,'j'=>$r['jenjang'],'l'=>$r['layout_json'],
                        'h'=>$r['header_img'],'f'=>$r['footer_img'],
                    ]);
                }

                $s = $pdo->prepare("SELECT jenjang, slot, nama, jabatan, ttd_path
                                    FROM report_signatures WHERE academic_year_id = :y");
                $s->execute(['y' => $copy_from]);
                $ins = $pdo->prepare("INSERT INTO report_signatures
                    (academic_year_id, jenjang, slot, nama, jabatan, ttd_path)
                    VALUES (:y,:j,:s,:n,:jb,:t)");
                foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $ins->execute([
                        'y'=>$newId,'j'=>$r['jenjang'],'s'=>$r['slot'],
                        'n'=>$r['nama'],'jb'=>$r['jabatan'],'t'=>$r['ttd_path'],
                    ]);
                }
            }

            if ($set_active) {
                $pdo->exec("UPDATE academic_years SET is_active = 0");
                $pdo->prepare("UPDATE academic_years SET is_active = 1 WHERE id = :id")
                    ->execute(['id' => $newId]);
                $_SESSION['scope']['year_id'] = $newId;
            }

            $pdo->commit();
            audit('create', 'academic_year:' . $label, ['copy_from' => $copy_from, 'deep_copy' => (bool)$copy_from]);
            flash('success', $copy_from ? "Tahun ajaran $label dibuat (salinan independen dari TA sumber)." : "Tahun ajaran $label dibuat (kosong).");
            redirect('admin/academic_years.php');
        }

        if ($op === 'edit_dates') {
            require_administrator();
            $yearId      = (int)($_POST['year_id'] ?? 0);
            $ganjilStart = $validateDate(req_str($_POST, 'ganjil_start', 10), 'Semester Ganjil mulai');
            $ganjilEnd   = $validateDate(req_str($_POST, 'ganjil_end', 10),   'Semester Ganjil selesai');
            $genapStart  = $validateDate(req_str($_POST, 'genap_start', 10),  'Semester Genap mulai');
            $genapEnd    = $validateDate(req_str($_POST, 'genap_end', 10),    'Semester Genap selesai');

            $gjPtsStart = $validateOptDate($_POST['ganjil_pts_start'] ?? null, 'Ganjil PTS mulai');
            $gjPtsEnd   = $validateOptDate($_POST['ganjil_pts_end']   ?? null, 'Ganjil PTS selesai');
            $gjPasStart = $validateOptDate($_POST['ganjil_pas_start'] ?? null, 'Ganjil PAS mulai');
            $gjPasEnd   = $validateOptDate($_POST['ganjil_pas_end']   ?? null, 'Ganjil PAS selesai');

            $gnPtsStart = $validateOptDate($_POST['genap_pts_start'] ?? null, 'Genap PTS mulai');
            $gnPtsEnd   = $validateOptDate($_POST['genap_pts_end']   ?? null, 'Genap PTS selesai');
            $gnPasStart = $validateOptDate($_POST['genap_pas_start'] ?? null, 'Genap PAS mulai');
            $gnPasEnd   = $validateOptDate($_POST['genap_pas_end']   ?? null, 'Genap PAS selesai');

            if ($ganjilStart > $ganjilEnd) throw new RuntimeException('Semester Ganjil: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($genapStart > $genapEnd)   throw new RuntimeException('Semester Genap: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gjPtsStart && $gjPtsEnd && $gjPtsStart > $gjPtsEnd) throw new RuntimeException('Ganjil PTS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gjPasStart && $gjPasEnd && $gjPasStart > $gjPasEnd) throw new RuntimeException('Ganjil PAS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gnPtsStart && $gnPtsEnd && $gnPtsStart > $gnPtsEnd) throw new RuntimeException('Genap PTS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');
            if ($gnPasStart && $gnPasEnd && $gnPasStart > $gnPasEnd) throw new RuntimeException('Genap PAS: tanggal mulai harus sebelum atau sama dengan tanggal selesai.');

            $pdo->beginTransaction();
            $check  = $pdo->prepare("SELECT 1 FROM semesters_state WHERE academic_year_id = :y AND semester = :s");
            $update = $pdo->prepare("UPDATE semesters_state SET start_date = :sd, end_date = :ed WHERE academic_year_id = :y AND semester = :s");
            $insert = $pdo->prepare("INSERT INTO semesters_state (academic_year_id, semester, start_date, end_date) VALUES (:y, :s, :sd, :ed)");

            foreach ([
                ['semester' => 'ganjil', 'start' => $ganjilStart, 'end' => $ganjilEnd],
                ['semester' => 'genap',  'start' => $genapStart,  'end' => $genapEnd],
            ] as $row) {
                $check->execute(['y' => $yearId, 's' => $row['semester']]);
                if ((int)$check->fetchColumn() === 1) {
                    $update->execute(['y' => $yearId, 's' => $row['semester'], 'sd' => $row['start'], 'ed' => $row['end']]);
                } else {
                    $insert->execute(['y' => $yearId, 's' => $row['semester'], 'sd' => $row['start'], 'ed' => $row['end']]);
                }
            }

            save_period_ranges($pdo, $yearId, 'ganjil', $gjPtsStart, $gjPtsEnd, $gjPasStart, $gjPasEnd, (int)$u['id']);
            save_period_ranges($pdo, $yearId, 'genap',  $gnPtsStart, $gnPtsEnd, $gnPasStart, $gnPasEnd, (int)$u['id']);

            $pdo->commit();
            audit('edit_dates', 'academic_year:' . $yearId);
            flash('success', 'Tanggal semester serta rentang PTS & PAS berhasil diperbarui.');
            redirect('admin/academic_years.php');
        }

        if ($op === 'set_active') {
            require_administrator();
            $id = (int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            $pdo->exec("UPDATE academic_years SET is_active = 0");
            $pdo->prepare("UPDATE academic_years SET is_active = 1 WHERE id = :id")->execute(['id' => $id]);
            $pdo->commit();
            $_SESSION['scope']['year_id'] = $id;
            audit('set_active', 'academic_year:' . $id);
            flash('success', 'Tahun ajaran aktif diperbarui.');
            redirect('admin/academic_years.php');
        }

        if ($op === 'toggle_lock') {
            require_administrator();
            $yearId   = (int)($_POST['year_id'] ?? 0);
            $semester = (string)($_POST['semester'] ?? '');
            if (!in_array($semester, ['ganjil','genap'], true)) throw new RuntimeException('Semester invalid.');
            [$startDate, $endDate] = semester_date_window($yearId, $semester);
            $pdo->prepare(
                "INSERT IGNORE INTO semesters_state (academic_year_id, semester, start_date, end_date)
                 VALUES (:y, :s, :sd, :ed)"
            )->execute(['y' => $yearId, 's' => $semester, 'sd' => $startDate, 'ed' => $endDate]);
            $pdo->prepare("UPDATE semesters_state SET semester_locked = 1 - semester_locked WHERE academic_year_id = :y AND semester = :s")
                ->execute(['y' => $yearId, 's' => $semester]);
            audit('toggle_semester_lock', "year:$yearId/$semester");
            flash('success', 'Status kunci semester diperbarui.');
            redirect('admin/academic_years.php');
        }

        if ($op === 'delete') {
            require_administrator();
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo->prepare("SELECT is_active FROM academic_years WHERE id = :id");
            $stmt->execute(['id' => $id]);
            if ((int)$stmt->fetchColumn() === 1) throw new RuntimeException('Tidak bisa menghapus tahun ajaran yang aktif.');
            $pdo->prepare("DELETE FROM academic_years WHERE id = :id")->execute(['id' => $id]);
            audit('delete', 'academic_year:' . $id);
            flash('success', 'Tahun ajaran dihapus.');
            redirect('admin/academic_years.php');
        }
    } catch (Throwable $e) {
        $err = $e->getMessage();
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

// ---------- DATA ----------
$years = $pdo->query(
    "SELECT y.*,
        COALESCE((SELECT semester_locked FROM semesters_state WHERE academic_year_id=y.id AND semester='ganjil'),0) AS gj_lock,
        COALESCE((SELECT semester_locked FROM semesters_state WHERE academic_year_id=y.id AND semester='genap'),0)  AS gn_lock,
        COALESCE((SELECT CONCAT_WS(' - ', start_date, end_date) FROM semesters_state WHERE academic_year_id=y.id AND semester='ganjil'), '—') AS gj_range,
        COALESCE((SELECT CONCAT_WS(' - ', start_date, end_date) FROM semesters_state WHERE academic_year_id=y.id AND semester='genap'),  '—') AS gn_range,
        (SELECT CONCAT_WS(' - ', pts_start, pts_end) FROM academic_period_ranges WHERE academic_year_id=y.id AND semester='ganjil') AS gj_pts_range,
        (SELECT CONCAT_WS(' - ', pas_start, pas_end) FROM academic_period_ranges WHERE academic_year_id=y.id AND semester='ganjil') AS gj_pas_range,
        (SELECT CONCAT_WS(' - ', pts_start, pts_end) FROM academic_period_ranges WHERE academic_year_id=y.id AND semester='genap')  AS gn_pts_range,
        (SELECT CONCAT_WS(' - ', pas_start, pas_end) FROM academic_period_ranges WHERE academic_year_id=y.id AND semester='genap')  AS gn_pas_range
     FROM academic_years y ORDER BY label DESC"
)->fetchAll();

if ($editYearId) {
    $stmt = $pdo->prepare("SELECT id, label FROM academic_years WHERE id = :id");
    $stmt->execute(['id' => $editYearId]);
    $editYear = $stmt->fetch();
    if ($editYear) {
        $stmt = $pdo->prepare("SELECT semester, start_date, end_date FROM semesters_state WHERE academic_year_id = :y ORDER BY FIELD(semester, 'ganjil', 'genap')");
        $stmt->execute(['y' => $editYearId]);
        foreach ($stmt->fetchAll() as $row) {
            $editDates[$row['semester']] = [
                'start'     => (string)$row['start_date'],
                'end'       => (string)$row['end_date'],
                'pts_start' => '',
                'pts_end'   => '',
                'pas_start' => '',
                'pas_end'   => '',
            ];
        }
        $stmt = $pdo->prepare("SELECT semester, pts_start, pts_end, pas_start, pas_end FROM academic_period_ranges WHERE academic_year_id = :y");
        $stmt->execute(['y' => $editYearId]);
        foreach ($stmt->fetchAll() as $row) {
            $sem = $row['semester'];
            $editDates[$sem]['pts_start'] = (string)($row['pts_start'] ?? '');
            $editDates[$sem]['pts_end']   = (string)($row['pts_end'] ?? '');
            $editDates[$sem]['pas_start'] = (string)($row['pas_start'] ?? '');
            $editDates[$sem]['pas_end']   = (string)($row['pas_end'] ?? '');
        }
    }
}

$page_title = 'Tahun Ajaran';
require __DIR__ . '/../../includes/header.php';
?>
<?php if ($err): ?><div class="alert alert-error"><?= esc($err) ?></div><?php endif; ?>

<?php if ($u['role'] === 'administrator'): ?>
<div class="card mb-4">
  <div class="card-header"><h3 class="card-title">Tambah Tahun Ajaran</h3></div>
  <div class="card-body">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="op" value="create">
      <div class="row" style="align-items: end; gap:.75rem; flex-wrap:wrap">
        <div class="field" style="flex: 1; min-width:160px"><label class="label">Label *</label><input class="input" name="label" placeholder="2025/2026" pattern="\d{4}/\d{4}" required></div>
        <div class="field" style="flex: 1; min-width:200px">
          <label class="label">Salin dari</label>
          <select class="select" name="copy_from">
            <option value="">— Mulai kosong —</option>
            <?php foreach ($years as $y): ?>
              <option value="<?= (int)$y['id'] ?>"><?= esc($y['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field" style="flex: 0 0 auto">
          <label class="checkbox-row"><input type="checkbox" name="set_active" value="1"> Jadikan aktif</label>
        </div>
      </div>

      <div class="row mt-3" style="gap:.75rem; flex-wrap:wrap">
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil mulai *</label><input class="input" type="date" name="ganjil_start" required></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil selesai *</label><input class="input" type="date" name="ganjil_end" required></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil PTS mulai</label><input class="input" type="date" name="ganjil_pts_start"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil PTS selesai</label><input class="input" type="date" name="ganjil_pts_end"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil PAS mulai</label><input class="input" type="date" name="ganjil_pas_start"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Ganjil PAS selesai</label><input class="input" type="date" name="ganjil_pas_end"></div>
      </div>

      <div class="row mt-2" style="gap:.75rem; flex-wrap:wrap">
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap mulai *</label><input class="input" type="date" name="genap_start" required></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap selesai *</label><input class="input" type="date" name="genap_end" required></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap PTS mulai</label><input class="input" type="date" name="genap_pts_start"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap PTS selesai</label><input class="input" type="date" name="genap_pts_end"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap PAS mulai</label><input class="input" type="date" name="genap_pas_start"></div>
        <div class="field" style="flex:1; min-width:160px"><label class="label">Genap PAS selesai</label><input class="input" type="date" name="genap_pas_end"></div>
      </div>

      <div class="mt-3" style="text-align:right">
        <button class="btn btn-primary" type="submit">Buat</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if ($u['role'] === 'administrator' && $editYear): ?>
<div class="card mb-4">
  <div class="card-header"><h3 class="card-title">Edit Tanggal Semester &amp; PTS/PAS — <?= esc($editYear['label']) ?></h3></div>
  <div class="card-body">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="op" value="edit_dates">
      <input type="hidden" name="year_id" value="<?= (int)$editYear['id'] ?>">

      <div class="row" style="gap:.75rem; flex-wrap:wrap">
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil mulai *</label>
          <input class="input" type="date" name="ganjil_start" value="<?= esc($editDates['ganjil']['start'] ?? '') ?>" required>
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil selesai *</label>
          <input class="input" type="date" name="ganjil_end" value="<?= esc($editDates['ganjil']['end'] ?? '') ?>" required>
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil PTS mulai</label>
          <input class="input" type="date" name="ganjil_pts_start" value="<?= esc($editDates['ganjil']['pts_start'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil PTS selesai</label>
          <input class="input" type="date" name="ganjil_pts_end" value="<?= esc($editDates['ganjil']['pts_end'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil PAS mulai</label>
          <input class="input" type="date" name="ganjil_pas_start" value="<?= esc($editDates['ganjil']['pas_start'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Ganjil PAS selesai</label>
          <input class="input" type="date" name="ganjil_pas_end" value="<?= esc($editDates['ganjil']['pas_end'] ?? '') ?>">
        </div>
      </div>

      <div class="row mt-2" style="gap:.75rem; flex-wrap:wrap">
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap mulai *</label>
          <input class="input" type="date" name="genap_start" value="<?= esc($editDates['genap']['start'] ?? '') ?>" required>
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap selesai *</label>
          <input class="input" type="date" name="genap_end" value="<?= esc($editDates['genap']['end'] ?? '') ?>" required>
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap PTS mulai</label>
          <input class="input" type="date" name="genap_pts_start" value="<?= esc($editDates['genap']['pts_start'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap PTS selesai</label>
          <input class="input" type="date" name="genap_pts_end" value="<?= esc($editDates['genap']['pts_end'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap PAS mulai</label>
          <input class="input" type="date" name="genap_pas_start" value="<?= esc($editDates['genap']['pas_start'] ?? '') ?>">
        </div>
        <div class="field" style="flex:1; min-width:160px">
          <label class="label">Genap PAS selesai</label>
          <input class="input" type="date" name="genap_pas_end" value="<?= esc($editDates['genap']['pas_end'] ?? '') ?>">
        </div>
      </div>

      <div class="mt-3" style="text-align:right">
        <button class="btn btn-primary" type="submit">Simpan</button>
        <a class="btn btn-ghost" href="<?= esc(url('admin/academic_years.php')) ?>">Batal</a>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header"><h3 class="card-title">Daftar Tahun Ajaran</h3></div>
  <div class="table-wrap">
    <table class="t">
      <thead><tr>
        <th>Label</th><th>Status</th>
        <th>Semester Ganjil</th>
        <th>Semester Genap</th>
        <th style="text-align:right">Aksi</th>
      </tr></thead>
      <tbody>
      <?php foreach ($years as $y): ?>
        <tr>
          <td><strong><?= esc($y['label']) ?></strong></td>
          <td><?= $y['is_active'] ? '<span class="badge badge-success">Aktif</span>' : '<span class="badge">Nonaktif</span>' ?></td>
          <?php foreach ([
            ['ganjil', (int)$y['gj_lock'], $y['gj_range'], $y['gj_pts_range'], $y['gj_pas_range']],
            ['genap',  (int)$y['gn_lock'], $y['gn_range'], $y['gn_pts_range'], $y['gn_pas_range']],
          ] as [$sem, $val, $range, $ptsRange, $pasRange]): ?>
            <td>
              <?php if ($u['role'] === 'administrator'): ?>
                <form method="post" style="display:inline-flex; align-items:center; gap:.5rem; margin:0">
                  <?= csrf_field() ?>
                  <input type="hidden" name="op" value="toggle_lock">
                  <input type="hidden" name="year_id" value="<?= (int)$y['id'] ?>">
                  <input type="hidden" name="semester" value="<?= esc($sem) ?>">
                  <label class="switch" title="<?= $val ? 'Klik untuk membuka kunci' : 'Klik untuk mengunci' ?> Semester <?= esc(ucfirst($sem)) ?>">
                    <input type="checkbox" <?= $val ? 'checked' : '' ?> onchange="this.form.submit()">
                    <span class="slider"></span>
                  </label>
                  <span class="badge <?= $val ? 'badge-danger' : 'badge-success' ?>"><?= $val ? '🔒 Terkunci' : '🔓 Terbuka' ?></span>
                </form>
              <?php else: ?>
                <span class="badge <?= $val ? 'badge-danger' : 'badge-success' ?>"><?= $val ? '🔒 Terkunci' : '🔓 Terbuka' ?></span>
              <?php endif; ?>
              <div class="text-muted" style="font-size:.85rem; margin-top:.4rem">
                <?= esc($range) ?>
              </div>
              <div class="text-muted" style="font-size:.78rem; margin-top:.2rem">
                PTS: <?= esc($ptsRange ?: '—') ?><br>
                PAS: <?= esc($pasRange ?: '—') ?>
              </div>
            </td>
          <?php endforeach; ?>
          <td style="text-align:right">
            <?php if ($u['role'] === 'administrator'): ?>
              <a class="btn btn-ghost btn-sm" href="<?= esc(url('admin/academic_years.php?edit=' . (int)$y['id'])) ?>">Edit Tanggal</a>
              <?php if (!$y['is_active']): ?>
              <form method="post" style="display:inline">
                <?= csrf_field() ?><input type="hidden" name="op" value="set_active"><input type="hidden" name="id" value="<?= (int)$y['id'] ?>">
                <button class="btn btn-secondary btn-sm" type="submit">Aktifkan</button>
              </form>
              <form method="post" style="display:inline" data-confirm="Hapus tahun ajaran <?= esc($y['label']) ?>? Semua rombel & nilai akan ikut terhapus.">
                <?= csrf_field() ?><input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="<?= (int)$y['id'] ?>">
                <button class="btn btn-danger btn-sm" type="submit">Hapus</button>
              </form>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/../../includes/footer.php'; ?>
