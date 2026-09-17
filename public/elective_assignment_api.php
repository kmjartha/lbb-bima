<?php
/**
 * AJAX API untuk Penempatan Mapel Pilihan.
 * Dipakai untuk mengecek, SEBELUM penyimpanan sesungguhnya, siswa mana saja
 * yang akan dipindah ke sub-kelas lain dalam semester yang sama dan sudah
 * punya nilai tersimpan -- supaya halaman bisa menampilkan popup konfirmasi
 * hanya ketika benar-benar ada nilai yang berisiko, tidak setiap saat.
 */
declare(strict_types=1);
require_once __DIR__ . '/../includes/guard.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/elective_helpers.php';
require_once __DIR__ . '/../includes/wali_helpers.php';

header('Content-Type: application/json; charset=utf-8');

try {
    $user = require_edit('elective_assignment');

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = [];
    }

    $sentToken = (string)($input['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!hash_equals(csrf_token(), $sentToken)) {
        http_response_code(419);
        echo json_encode(['success' => false, 'error' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.']);
        exit;
    }

    $action = $input['action'] ?? '';
    if ($action !== 'check_moves') {
        throw new RuntimeException('Aksi tidak dikenali.');
    }

    $pdo = db();
    $sc = active_scope();
    $semester = $sc['semester'];

    $eid = (int)($input['elective_id'] ?? 0);
    $assignments = is_array($input['assignments'] ?? null) ? $input['assignments'] : [];
    if (!$eid) {
        throw new RuntimeException('Mapel pilihan tidak valid.');
    }

    // Same rombel-access scoping used by the main save handler in
    // elective_assignment.php, so this check only ever "sees" students the
    // current user is actually allowed to reassign.
    if (($user['role'] ?? '') === 'administrator' || ($user['role'] ?? '') === 'admin') {
        $stR = $pdo->prepare("SELECT id FROM rombel WHERE academic_year_id = :y AND deleted_at IS NULL");
        $stR->execute(['y' => $sc['year_id']]);
        $myRombelIds = array_map('intval', $stR->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $myRombelIds = array_map(fn($r) => (int)$r['id'], accessible_wali_rombel($user));
    }

    $students = elective_students($eid, $myRombelIds);
    $studentsById = [];
    foreach ($students as $s) {
        $studentsById[(int)$s['id']] = $s;
    }

    $classes = elective_classes($eid);
    $classById = [];
    foreach ($classes as $c) {
        $classById[(int)$c['id']] = $c;
    }

    // Current (pre-save) assignment + shadow subject for this elective/semester.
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

    $moves = [];
    foreach ($assignments as $sidRaw => $cidRaw) {
        $sid = (int)$sidRaw;
        if (!isset($studentsById[$sid])) {
            continue; // not an accessible/valid student for this elective
        }
        $cid = int_or_null($cidRaw);
        if ($cid === null || !isset($classById[$cid])) {
            continue; // unassign, or invalid class -- no grade-copy concern
        }
        $prev = $prevMap[$sid] ?? null;
        if (!$prev || $prev['class_id'] === $cid) {
            continue; // first-time assignment or unchanged -- nothing to ask about
        }
        $newSubjectId = $classById[$cid]['subject_id'] !== null ? (int)$classById[$cid]['subject_id'] : null;
        if ($prev['subject_id'] === null || $newSubjectId === null || $newSubjectId === $prev['subject_id']) {
            continue; // no distinct shadow subject to migrate between
        }

        $hasData = elective_student_has_grades($sid, $prev['subject_id'], $semester);

        $moves[] = [
            'student_name' => $studentsById[$sid]['nama'],
            'from_class'   => $classById[$prev['class_id']]['nama'] ?? '(sub-kelas sebelumnya)',
            'to_class'     => $classById[$cid]['nama'],
            'has_data'     => $hasData,
        ];
    }

    $anyHasData = false;
    foreach ($moves as $m) {
        if ($m['has_data']) {
            $anyHasData = true;
            break;
        }
    }

    echo json_encode(['success' => true, 'moves' => $moves, 'any_has_data' => $anyHasData]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
