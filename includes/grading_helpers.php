<?php
/**
 * Stage 5 — Penilaian Harian SKP helpers.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/scope.php';
require_once __DIR__ . '/attendance_helpers.php';

function elective_sanitize_kategori(?string $kategori): string
{
    $valid = ['tugas', 'ulangan', 'proyek', 'praktek', 'portofolio', 'produk', 'teori', 'lainnya'];
    return in_array($kategori, $valid, true) ? $kategori : 'lainnya';
}

function ranah_defs(): array
{
    return [
        'sikap'         => ['label' => 'Sikap',         'col' => 'nilai_sikap',        'class' => 'badge-info'],
        'pengetahuan'   => ['label' => 'Pengetahuan',   'col' => 'nilai_pengetahuan',  'class' => 'badge-primary'],
        'keterampilan'  => ['label' => 'Keterampilan',  'col' => 'nilai_keterampilan', 'class' => 'badge-success'],
    ];
}

function extract_ranah_from_topic(array $topic): array
{
    if (isset($topic['ranah_list']) && $topic['ranah_list']) {
        $list = $topic['ranah_list'];
        if (is_string($list)) {
            $list = json_decode($list, true);
        }
        if (is_array($list)) {
            return array_filter($list, fn($r) => in_array($r, ['sikap','pengetahuan','keterampilan'], true));
        }
    }
    if (isset($topic['ranah']) && $topic['ranah']) {
        return [$topic['ranah']];
    }
    return [];
}

function ranah_label(string $ranah): string
{
    return ranah_defs()[$ranah]['label'] ?? $ranah;
}

function ranah_column(string $ranah): string
{
    return ranah_defs()[$ranah]['col'] ?? 'nilai_' . $ranah;
}

function period_bucket(string $semester, string $period): string
{
    if ($semester === 'ganjil') return $period === 'PTS' ? 'tengah_ganjil' : 'ganjil';
    return $period === 'PTS' ? 'tengah_genap' : 'genap';
}

function active_bucket(): string
{
    $sc = active_scope();
    return period_bucket($sc['semester'], $sc['period']);
}

function accessible_subjects_for_rombel(array $user, int $rombelId): array
{
    $sc  = active_scope();
    $pdo = db();
    $role = $user['role'] ?? '';

    if (in_array($role, ['administrator','admin','kepsek'], true)) {
        $st = $pdo->prepare(
            "SELECT DISTINCT s.id, s.kode, s.nama, e.kode AS elective_kode
             FROM rombel_subject_teachers rst
             JOIN subjects s ON s.id = rst.subject_id
             LEFT JOIN elective_classes ec ON ec.id = s.elective_class_id
             LEFT JOIN electives e ON e.id = ec.elective_id
             WHERE rst.rombel_id = :r
               AND s.deleted_at IS NULL
               AND s.academic_year_id = :y
               AND (rst.semester IS NULL OR rst.semester = :sem)
             ORDER BY s.nama"
        );
        $st->execute([
            'r' => $rombelId,
            'y' => $sc['year_id'],
            'sem' => $sc['semester'],
        ]);
        return $st->fetchAll();
    }

    if ($role === 'guru') {
        return teaching_subjects_for_rombel($user, $rombelId);
    }

    return [];
}

function teaching_subjects_for_rombel(array $user, int $rombelId): array
{
    $sc  = active_scope();
    $pdo = db();

    $stt = $pdo->prepare("SELECT id FROM teachers WHERE user_id=:u");
    $stt->execute(['u' => $user['id']]);
    $tid = (int)($stt->fetchColumn() ?: 0);
    if (!$tid) return [];

    $st = $pdo->prepare(
        "SELECT DISTINCT s.id, s.kode, s.nama, e.kode AS elective_kode
         FROM rombel_subject_teachers rst
         JOIN subjects s ON s.id = rst.subject_id
         LEFT JOIN elective_classes ec ON ec.id = s.elective_class_id
         LEFT JOIN electives e ON e.id = ec.elective_id
         WHERE rst.rombel_id = :r
           AND rst.teacher_id = :t
           AND (rst.semester IS NULL OR rst.semester = :sem)
           AND s.deleted_at IS NULL
           AND s.academic_year_id = :y
         ORDER BY s.nama"
    );
    $st->execute(['r' => $rombelId, 't' => $tid, 'sem' => $sc['semester'], 'y' => $sc['year_id']]);
    return $st->fetchAll();
}

function subject_in_list(array $subjects, int $subjectId): bool
{
    foreach ($subjects as $s) {
        if ((int)$s['id'] === $subjectId) return true;
    }
    return false;
}

function assert_can_access_subject_list(array $subjects, int $subjectId): void
{
    if (subject_in_list($subjects, $subjectId)) return;
    http_response_code(403);
    die('403 — Anda tidak memiliki akses untuk mapel ini di rombel tsb.');
}

function assert_can_grade_subject(array $user, int $rombelId, int $subjectId): void
{
    assert_can_access_subject_list(accessible_subjects_for_rombel($user, $rombelId), $subjectId);
}

function user_teaches_subject_in_rombel(array $user, int $rombelId, int $subjectId): bool
{
    $role = $user['role'] ?? '';
    if ($role === 'administrator') return true;
    if (!in_array($role, ['guru', 'kepsek'], true)) return false;
    return subject_in_list(teaching_subjects_for_rombel($user, $rombelId), $subjectId);
}

function topics_for(int $rombelId, int $subjectId, ?string $semester = null): array
{
    $sem = $semester ?: active_semester();
    $st  = db()->prepare(
        "SELECT id, kode, judul, ranah, ranah_list, kategori, bobot
         FROM subject_topics
         WHERE rombel_id=:r AND subject_id=:s AND semester=:sem AND deleted_at IS NULL
         ORDER BY ranah_list IS NULL, ranah, kode, judul"
    );
    $st->execute(['r' => $rombelId, 's' => $subjectId, 'sem' => $sem]);
    return $st->fetchAll();
}

function effective_meetings_for(int $rombelId, int $subjectId, string $semester): array
{
    $st = db()->prepare(
        "SELECT pertemuan_pts, pertemuan_pas
         FROM subject_effective_meetings
         WHERE rombel_id=:r AND subject_id=:s AND semester=:sem"
    );
    $st->execute(['r' => $rombelId, 's' => $subjectId, 'sem' => $semester]);
    $row = $st->fetch();
    return [
        'pts' => ($row && $row['pertemuan_pts'] !== null) ? (int)$row['pertemuan_pts'] : null,
        'pas' => ($row && $row['pertemuan_pas'] !== null) ? (int)$row['pertemuan_pas'] : null,
    ];
}

function academic_period_ranges_for(int $yearId, string $semester): array
{
    $st = db()->prepare(
        "SELECT pts_start, pts_end, pas_start, pas_end
         FROM academic_period_ranges
         WHERE academic_year_id = :y AND semester = :sem"
    );
    $st->execute(['y' => $yearId, 'sem' => $semester]);
    $row = $st->fetch();
    return [
        'pts_start' => $row['pts_start'] ?? null,
        'pts_end'   => $row['pts_end'] ?? null,
        'pas_start' => $row['pas_start'] ?? null,
        'pas_end'   => $row['pas_end'] ?? null,
    ];
}

function is_period_expired(int $yearId, string $semester, string $period): bool
{
    $range = academic_period_ranges_for($yearId, $semester);
    $endDate = $period === 'PTS' ? ($range['pts_end'] ?? null) : ($range['pas_end'] ?? null);
    if (!$endDate) return false;
    return date('Y-m-d') > $endDate;
}

/**
 * Tentukan periode default saat website pertama kali dibuka:
 * Jika tanggal hari ini sudah melewati pts_end -> otomatis 'PAS', selain itu 'PTS'.
 */
function default_period_for_year(int $yearId, string $semester): string
{
    $range = academic_period_ranges_for($yearId, $semester);
    $ptsEnd = $range['pts_end'] ?? null;
    if ($ptsEnd && date('Y-m-d') > $ptsEnd) {
        return 'PAS';
    }
    return 'PTS';
}

function meeting_dates_for(int $rombelId, int $subjectId, string $semester, ?string $period = null): array
{
    $activePeriod = $period ?? (active_scope()['period'] ?? 'PAS');
    $sc = active_scope();
    $range = academic_period_ranges_for((int)$sc['year_id'], $semester);
    $start = $activePeriod === 'PTS' ? $range['pts_start'] : $range['pas_start'];
    $end   = $activePeriod === 'PTS' ? $range['pts_end']   : $range['pas_end'];

    $sql = "SELECT DISTINCT tanggal FROM grades_daily
            WHERE rombel_id = :r AND subject_id = :s AND semester = :sem
              AND (nilai_sikap IS NOT NULL OR nilai_pengetahuan IS NOT NULL OR nilai_keterampilan IS NOT NULL OR bintang IS NOT NULL)";
    $params = ['r' => $rombelId, 's' => $subjectId, 'sem' => $semester];

    if ($start && $end) {
        $sql .= " AND tanggal BETWEEN :d_start AND :d_end";
        $params['d_start'] = $start;
        $params['d_end']   = $end;
    }
    $sql .= " ORDER BY tanggal ASC";

    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Ambil nilai harian per siswa per tanggal pertemuan.
 */
function daily_grades_by_date_for(
    int $rombelId,
    int $subjectId,
    string $semester,
    ?string $period = null,
    ?int $topicId = null
): array {
    $activePeriod = $period ?? (active_scope()['period'] ?? 'PAS');
    $sc = active_scope();
    $range = academic_period_ranges_for((int)$sc['year_id'], $semester);
    $start = $activePeriod === 'PTS' ? $range['pts_start'] : $range['pas_start'];
    $end   = $activePeriod === 'PTS' ? $range['pts_end']   : $range['pas_end'];

    $sql = "SELECT student_id, tanggal,
                   AVG(nilai_sikap)        AS sikap,
                   AVG(nilai_pengetahuan)  AS pengetahuan,
                   AVG(nilai_keterampilan) AS keterampilan,
                   AVG(bintang)            AS bintang,
                   GROUP_CONCAT(deskripsi SEPARATOR ' | ') AS deskripsi
            FROM grades_daily
            WHERE rombel_id = :r AND subject_id = :s AND semester = :sem
              AND (nilai_sikap IS NOT NULL OR nilai_pengetahuan IS NOT NULL OR nilai_keterampilan IS NOT NULL OR bintang IS NOT NULL)";
    $params = ['r' => $rombelId, 's' => $subjectId, 'sem' => $semester];

    if ($topicId) {
        $sql .= " AND topic_id = :tid";
        $params['tid'] = $topicId;
    }
    if ($start && $end) {
        $sql .= " AND tanggal BETWEEN :d_start AND :d_end";
        $params['d_start'] = $start;
        $params['d_end']   = $end;
    }
    $sql .= " GROUP BY student_id, tanggal ORDER BY tanggal ASC";

    $st = db()->prepare($sql);
    $st->execute($params);

    $out = [];
    foreach ($st->fetchAll() as $row) {
        $sid = (int)$row['student_id'];
        $tgl = (string)$row['tanggal'];
        $out[$sid][$tgl] = [
            'sikap'        => $row['sikap'] !== null ? round((float)$row['sikap'], 2) : null,
            'pengetahuan'  => $row['pengetahuan'] !== null ? round((float)$row['pengetahuan'], 2) : null,
            'keterampilan' => $row['keterampilan'] !== null ? round((float)$row['keterampilan'], 2) : null,
            'bintang'      => $row['bintang'] !== null ? round((float)$row['bintang'], 2) : null,
            'deskripsi'    => trim((string)($row['deskripsi'] ?? '')),
        ];
    }
    return $out;
}

function check_meetings_completion(int $rombelId, int $subjectId, string $semester, string $period): array
{
    $meetings = effective_meetings_for($rombelId, $subjectId, $semester);
    $required = $period === 'PTS' ? (int)($meetings['pts'] ?? 0) : (int)($meetings['pas'] ?? 0);

    $sc = active_scope();
    $range = academic_period_ranges_for((int)$sc['year_id'], $semester);
    $start = $period === 'PTS' ? $range['pts_start'] : $range['pas_start'];
    $end   = $period === 'PTS' ? $range['pts_end']   : $range['pas_end'];

    if ($required <= 0) {
        return [
            'configured' => false,
            'complete'   => false,
            'required'   => 0,
            'filled'     => 0,
            'start'      => $start,
            'end'        => $end,
            'message'    => 'Jumlah pertemuan efektif ' . $period . ' belum diatur di halaman Subjek Penilaian.',
        ];
    }

    $dates = meeting_dates_for($rombelId, $subjectId, $semester, $period);
    $filled = count($dates);

    return [
        'configured' => true,
        'complete'   => $filled >= $required,
        'required'   => $required,
        'filled'     => $filled,
        'dates'      => $dates,
        'start'      => $start,
        'end'        => $end,
        'message'    => $filled >= $required
            ? 'Semua pertemuan efektif ' . $period . ' sudah terisi (' . $filled . '/' . $required . ').'
            : 'Nilai belum lengkap: baru terisi ' . $filled . ' dari ' . $required . ' pertemuan efektif ' . $period . '.',
    ];
}

function topic_by_id(int $topicId): ?array
{
    $st = db()->prepare("SELECT * FROM subject_topics WHERE id=:i AND deleted_at IS NULL");
    $st->execute(['i' => $topicId]);
    $row = $st->fetch();
    return $row ?: null;
}

function grades_for_topic_date(int $rombelId, int $subjectId, int $topicId, string $semester, string $bucket, string $date): array
{
    $st = db()->prepare(
        "SELECT * FROM grades_daily
         WHERE rombel_id=:r AND subject_id=:s AND topic_id=:t
           AND semester=:sem AND period_bucket=:b AND tanggal=:d"
    );
    $st->execute([
        'r' => $rombelId, 's' => $subjectId, 't' => $topicId,
        'sem' => $semester, 'b' => $bucket, 'd' => $date,
    ]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['student_id']] = $row;
    }
    return $out;
}

function recap_topics(int $rombelId, int $subjectId, string $semester, ?string $period = null): array
{
    $pdo = db();
    $topics = topics_for($rombelId, $subjectId, $semester);
    if (!$topics) return ['topics' => [], 'data' => []];

    $activePeriod = $period ?? (active_scope()['period'] ?? 'PAS');
    $meetings = effective_meetings_for($rombelId, $subjectId, $semester);
    $pertemuanEfektif = $activePeriod === 'PTS'
        ? (int)($meetings['pts'] ?? 0)
        : (int)($meetings['pas'] ?? 0);

    $sc = active_scope();
    $range = academic_period_ranges_for((int)$sc['year_id'], $semester);
    $start = $activePeriod === 'PTS' ? $range['pts_start'] : $range['pas_start'];
    $end   = $activePeriod === 'PTS' ? $range['pts_end']   : $range['pas_end'];

    $sql = "SELECT student_id, topic_id,
                   SUM(nilai_sikap)          AS sum_si,
                   COUNT(nilai_sikap)        AS cnt_si,
                   SUM(nilai_pengetahuan)    AS sum_pe,
                   COUNT(nilai_pengetahuan)  AS cnt_pe,
                   SUM(nilai_keterampilan)   AS sum_ke,
                   COUNT(nilai_keterampilan) AS cnt_ke
            FROM grades_daily
            WHERE rombel_id=:r AND subject_id=:s AND semester=:sem
              AND topic_id IS NOT NULL";
    $params = ['r' => $rombelId, 's' => $subjectId, 'sem' => $semester];

    if ($start && $end) {
        $sql .= " AND tanggal BETWEEN :d_start AND :d_end";
        $params['d_start'] = $start;
        $params['d_end']   = $end;
    }
    $sql .= " GROUP BY student_id, topic_id";

    $st = $pdo->prepare($sql);
    $st->execute($params);

    $rows = $st->fetchAll();
    $byTopic = [];
    foreach ($topics as $t) $byTopic[(int)$t['id']] = $t;

    $data = [];
    foreach ($rows as $r) {
        $sid = (int)$r['student_id'];
        $tid = (int)$r['topic_id'];
        if (!isset($byTopic[$tid])) continue;

        $divSi = $pertemuanEfektif > 0 ? $pertemuanEfektif : (int)$r['cnt_si'];
        $divPe = $pertemuanEfektif > 0 ? $pertemuanEfektif : (int)$r['cnt_pe'];
        $divKe = $pertemuanEfektif > 0 ? $pertemuanEfektif : (int)$r['cnt_ke'];

        $data[$sid][$tid] = [
            'sikap'        => ($r['sum_si'] !== null && $divSi > 0) ? round((float)$r['sum_si'] / $divSi, 2) : null,
            'pengetahuan'  => ($r['sum_pe'] !== null && $divPe > 0) ? round((float)$r['sum_pe'] / $divPe, 2) : null,
            'keterampilan' => ($r['sum_ke'] !== null && $divKe > 0) ? round((float)$r['sum_ke'] / $divKe, 2) : null,
        ];
    }

    return ['topics' => $topics, 'data' => $data];
}

function calculate_period_average_ranah(
    int $rombelId,
    int $subjectId,
    int $studentId,
    string $semester,
    string $period
): array {
    $sc = active_scope();
    $range = academic_period_ranges_for((int)$sc['year_id'], $semester);
    $meetings = effective_meetings_for($rombelId, $subjectId, $semester);

    $sumInRange = function (?string $start, ?string $end) use ($rombelId, $subjectId, $studentId, $semester): array {
        $sql = "SELECT
                    SUM(nilai_sikap)        AS sum_si,
                    SUM(nilai_pengetahuan)  AS sum_pe,
                    SUM(nilai_keterampilan) AS sum_ke
                FROM grades_daily
                WHERE rombel_id = :r AND subject_id = :s AND student_id = :st AND semester = :sem";
        $params = ['r' => $rombelId, 's' => $subjectId, 'st' => $studentId, 'sem' => $semester];
        if ($start && $end) {
            $sql .= " AND tanggal BETWEEN :d_start AND :d_end";
            $params['d_start'] = $start;
            $params['d_end']   = $end;
        }
        $st = db()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch() ?: [];
        return [
            'sikap'        => $row['sum_si'] !== null ? (float)$row['sum_si'] : null,
            'pengetahuan'  => $row['sum_pe'] !== null ? (float)$row['sum_pe'] : null,
            'keterampilan' => $row['sum_ke'] !== null ? (float)$row['sum_ke'] : null,
        ];
    };

    $sumPts = $sumInRange($range['pts_start'], $range['pts_end']);
    $divPts = (int)($meetings['pts'] ?? 0);
    $ptsAvg = [];
    foreach (['sikap', 'pengetahuan', 'keterampilan'] as $rn) {
        $ptsAvg[$rn] = ($sumPts[$rn] !== null && $divPts > 0)
            ? round($sumPts[$rn] / $divPts, 2)
            : null;
    }

    if ($period === 'PTS') {
        return $ptsAvg;
    }

    $sumPas = $sumInRange($range['pas_start'], $range['pas_end']);
    $divPas = (int)($meetings['pas'] ?? 0);

    $stFg = db()->prepare(
        "SELECT nilai_sikap, nilai_pengetahuan, nilai_keterampilan
         FROM final_grades
         WHERE rombel_id = :r AND subject_id = :s AND student_id = :st
           AND semester = :sem AND period_kind = 'PTS'"
    );
    $stFg->execute(['r' => $rombelId, 's' => $subjectId, 'st' => $studentId, 'sem' => $semester]);
    $fgPts = $stFg->fetch() ?: null;

    $out = [];
    foreach (['sikap', 'pengetahuan', 'keterampilan'] as $rn) {
        $col = 'nilai_' . $rn;
        $nilaiPtsFinal = ($fgPts && $fgPts[$col] !== null) ? (float)$fgPts[$col] : $ptsAvg[$rn];
        $rataPas = ($sumPas[$rn] !== null && $divPas > 0) ? ($sumPas[$rn] / $divPas) : null;

        if ($nilaiPtsFinal !== null && $rataPas !== null) {
            $out[$rn] = round(($nilaiPtsFinal + $rataPas) / 2, 2);
        } elseif ($rataPas !== null) {
            $out[$rn] = round($rataPas, 2);
        } else {
            $out[$rn] = null;
        }
    }
    return $out;
}

function weighted_average_ranah(int $rombelId, int $subjectId, int $studentId, string $semester, ?string $period = null): array
{
    $rec = recap_topics($rombelId, $subjectId, $semester, $period);
    $sums = ['sikap' => [0.0, 0.0], 'pengetahuan' => [0.0, 0.0], 'keterampilan' => [0.0, 0.0]];

    foreach ($rec['topics'] as $t) {
        $tid = (int)$t['id'];
        $topicData = $rec['data'][$studentId][$tid] ?? null;
        if (!$topicData) continue;

        $w = (float)$t['bobot'];
        foreach (['sikap','pengetahuan','keterampilan'] as $ranah) {
            $val = $topicData[$ranah] ?? null;
            if ($val !== null) {
                $sums[$ranah][0] += $val * $w;
                $sums[$ranah][1] += $w;
            }
        }
    }

    $out = [];
    foreach ($sums as $r => [$num, $den]) {
        $out[$r] = $den > 0 ? round($num / $den, 2) : null;
    }
    return $out;
}

function weighted_average_overall(int $rombelId, int $subjectId, int $studentId, string $semester, ?string $period = null): ?float
{
    $w = weighted_average_ranah($rombelId, $subjectId, $studentId, $semester, $period);
    $vals = array_filter([$w['sikap'], $w['pengetahuan'], $w['keterampilan']], fn($v) => $v !== null);
    if (!$vals) return null;
    return round(array_sum($vals) / count($vals), 2);
}

function spk_overall(?float $si, ?float $pe, ?float $ke): ?float
{
    $vals = array_filter([$si, $pe, $ke], fn($v) => $v !== null);
    if (!$vals) return null;
    return round(array_sum($vals) / count($vals), 2);
}

function subject_kkm_for(int $subjectId, int $tingkat, bool $reset = false): ?float
{
    static $cache = [];
    if ($reset) { $cache = []; return null; }

    $key = $subjectId . ':' . $tingkat;
    if (array_key_exists($key, $cache)) return $cache[$key];

    $st = db()->prepare("SELECT kkm FROM subject_kkm WHERE subject_id = :s AND tingkat = :t");
    $st->execute(['s' => $subjectId, 't' => $tingkat]);
    $val = $st->fetchColumn();
    return $cache[$key] = ($val === false ? null : (float)$val);
}

function subject_kkm_map(int $subjectId): array
{
    $st = db()->prepare("SELECT tingkat, kkm FROM subject_kkm WHERE subject_id = :s");
    $st->execute(['s' => $subjectId]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['tingkat']] = (float)$row['kkm'];
    }
    return $out;
}

function kkm_below(?float $value, ?float $kkm): bool
{
    if ($value === null || $kkm === null) return false;
    return $value < $kkm;
}

function fmt_kkm(float $val): string
{
    $s = number_format($val, 2, '.', '');
    if (str_contains($s, '.')) {
        $s = rtrim($s, '0');
        $s = rtrim($s, '.');
    }
    return $s;
}

function tingkat_for_jenjang(string $jenjang): array
{
    return match ($jenjang) {
        'SD'  => [1, 2, 3, 4, 5, 6],
        'SMP' => [7, 8, 9],
        'SMA' => [10, 11, 12],
        default => [],
    };
}

function jenjang_for_tingkat(int $tingkat): ?string
{
    if ($tingkat >= 1 && $tingkat <= 6) return 'SD';
    if ($tingkat >= 7 && $tingkat <= 9) return 'SMP';
    if ($tingkat >= 10 && $tingkat <= 12) return 'SMA';
    return null;
}

function subject_kkm_save(int $subjectId, array $jenjangChecked, array $defaults, array $overrides): void
{
    $pdo = db();
    $pdo->prepare("DELETE FROM subject_kkm WHERE subject_id = :s")->execute(['s' => $subjectId]);

    $ins = $pdo->prepare("INSERT INTO subject_kkm (subject_id, tingkat, kkm) VALUES (:s, :t, :k)");
    foreach ($jenjangChecked as $j) {
        if ($j === 'TK') continue;
        $default = $defaults[$j] ?? 70.0;
        foreach (tingkat_for_jenjang($j) as $t) {
            $kkm = $overrides[$t] ?? $default;
            $ins->execute(['s' => $subjectId, 't' => $t, 'k' => $kkm]);
        }
    }
    subject_kkm_for(0, 0, true);
}
