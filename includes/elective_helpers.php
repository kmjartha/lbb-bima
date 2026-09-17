<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/scope.php';
require_once __DIR__ . '/grading_helpers.php'; // subject_kkm_save(), tingkat_for_jenjang()

function electives_for_year(int $yearId): array
{
    $st = db()->prepare(
        "SELECT * FROM electives WHERE academic_year_id = :y AND deleted_at IS NULL ORDER BY kode, nama"
    );
    $st->execute(['y' => $yearId]);
    return $st->fetchAll();
}

function elective_by_id(int $id, ?int $yearId = null): ?array
{
    $sql = "SELECT * FROM electives WHERE id = :id AND deleted_at IS NULL";
    $params = ['id' => $id];
    if ($yearId !== null) {
        $sql .= " AND academic_year_id = :y";
        $params['y'] = $yearId;
    }
    $st = db()->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row ?: null;
}

function elective_classes(int $electiveId): array
{
    $st = db()->prepare(
        "SELECT ec.id, ec.nama, ec.kapasitas, ec.subject_id, s.kode AS subject_kode
         FROM elective_classes ec
         LEFT JOIN subjects s ON s.id = ec.subject_id
         WHERE ec.elective_id = :e AND ec.deleted_at IS NULL
         ORDER BY ec.id"
    );
    $st->execute(['e' => $electiveId]);
    return $st->fetchAll();
}

function elective_rombels_for(int $electiveId): array
{
    $st = db()->prepare(
        "SELECT r.id, r.jenjang, r.tingkat, r.nama
         FROM elective_rombels er
         JOIN rombel r ON r.id = er.rombel_id
         WHERE er.elective_id = :e AND r.deleted_at IS NULL
         ORDER BY FIELD(r.jenjang,'SD','SMP','SMA'), r.tingkat, r.nama"
    );
    $st->execute(['e' => $electiveId]);
    return $st->fetchAll();
}

function elective_students(int $electiveId, ?array $rombelIds = null): array
{
    $params = ['e' => $electiveId];
    $sql = "SELECT DISTINCT s.id, s.nis, s.nisn, s.nama,
                r.jenjang, r.tingkat, r.nama AS rombel_nama
         FROM elective_rombels er
         JOIN rombel_members rm ON rm.rombel_id = er.rombel_id
         JOIN students s ON s.id = rm.student_id
         JOIN rombel r ON r.id = rm.rombel_id
         WHERE er.elective_id = :e
           AND s.deleted_at IS NULL
           AND r.deleted_at IS NULL";
    
    if ($rombelIds !== null && count($rombelIds) > 0) {
        $placeholders = [];
        foreach ($rombelIds as $i => $rid) {
            $key = ':rid' . $i;
            $placeholders[] = $key;
            $params[$key] = (int)$rid;
        }
        $sql .= " AND r.id IN (" . implode(',', $placeholders) . ")";
    }
    
    $sql .= " ORDER BY r.jenjang, r.tingkat, r.nama, s.nama";
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function elective_rombel_ids(int $electiveId): array
{
    $st = db()->prepare("SELECT rombel_id FROM elective_rombels WHERE elective_id = :e");
    $st->execute(['e' => $electiveId]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function elective_class_counts(int $electiveId, string $semester): array
{
    $st = db()->prepare(
        "SELECT elective_class_id, COUNT(*) AS cnt
         FROM elective_assignments
         WHERE elective_id = :e AND semester = :sem
         GROUP BY elective_class_id"
    );
    $st->execute(['e' => $electiveId, 'sem' => $semester]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['elective_class_id']] = (int)$row['cnt'];
    }
    return $out;
}

function electives_for_rombel(int $rombelId): array
{
    $sc = active_scope();
    $st = db()->prepare(
        "SELECT DISTINCT e.*
         FROM electives e
         JOIN elective_rombels er ON er.elective_id = e.id
         WHERE er.rombel_id = :r
           AND e.academic_year_id = :y
           AND e.deleted_at IS NULL
         ORDER BY e.nama"
    );
    $st->execute(['r' => $rombelId, 'y' => $sc['year_id']]);
    return $st->fetchAll();
}

function elective_rombel_options(int $yearId, string $jenjang): array
{
    $st = db()->prepare(
        "SELECT id, jenjang, tingkat, nama
         FROM rombel
         WHERE academic_year_id = :y
           AND jenjang = :j
           AND deleted_at IS NULL
         ORDER BY tingkat, nama"
    );
    $st->execute(['y' => $yearId, 'j' => $jenjang]);
    return $st->fetchAll();
}

/* =========================================================================
 * Elective-option -> "shadow subject" sync.
 *
 * Each elective_classes row (opsi mapel pilihan, e.g. "Grafis" under the
 * "CGV" elective) gets mirrored into a real subjects row so every existing
 * subject-driven page (Guru Pengampu, Subjek Penilaian, Nilai Akhir, Leger,
 * Rapor, KKM) picks it up automatically via their normal subject_id-based
 * queries -- with no changes needed to those FK-bound tables.
 *
 * subjects.elective_class_id marks a row as shadow/elective-derived so the
 * regular Mapel admin page (subjects.php) can label and protect it instead
 * of letting admins edit/delete it out of sync with the source of truth.
 * ========================================================================= */

/**
 * Build a unique subjects.kode candidate for an elective option name,
 * scoped to one academic year (matches the uq_subject_year_kode constraint).
 * Strips to A-Z0-9, uppercases, truncates to fit the 20-char column even
 * after a numeric collision suffix is appended.
 */
function elective_subject_kode_for(PDO $pdo, int $yearId, string $optionName, ?int $excludeSubjectId = null, ?string $preferredCode = null): string
{
    $base = trim((string)($preferredCode ?? ''));
    if ($base === '') {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $optionName) ?? '');
    } else {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $base) ?? '');
    }
    if ($base === '') {
        $base = 'OPSI';
    }
    $base = substr($base, 0, 20);

    $check = $pdo->prepare(
        "SELECT 1 FROM subjects WHERE academic_year_id = :y AND kode = :k"
        . ($excludeSubjectId ? " AND id != :ex" : '')
    );

    $candidate = $base;
    $suffix = 1;
    while (true) {
        $params = ['y' => $yearId, 'k' => $candidate];
        if ($excludeSubjectId) {
            $params['ex'] = $excludeSubjectId;
        }
        $check->execute($params);
        if (!$check->fetchColumn()) {
            return $candidate;
        }
        $suffix++;
        $suffixStr = (string)$suffix;
        $candidate = substr($base, 0, 20 - strlen($suffixStr)) . $suffixStr;
    }
}

/**
 * Create or update the shadow subject for one elective option, and keep its
 * jenjang map + default KKM rows in sync with the parent elective.
 *
 * Call this whenever an elective option is saved (created or renamed) from
 * admin/electives.php, inside the same transaction as that save.
 *
 * - nama       = the option's own name (e.g. "Grafis"), NOT the elective's
 *                name ("CGV") -- the elective only supplies grouping info.
 * - category_id = the elective's chosen mapel category.
 * - jenjang    = the elective's jenjang (one jenjang per elective).
 *
 * KKM values supplied from the elective form are applied to the shadow
 * subject so mapel pilihan behaves like a regular subject for grading.
 */
function elective_class_sync_subject(
    int $electiveClassId,
    string $optionName,
    int $electiveYearId,
    string $electiveJenjang,
    int $electiveCategoryId,
    array $kkmDefaults = [],
    array $kkmOverrides = [],
    ?string $optionCode = null
): int {
    $pdo = db();

    $st = $pdo->prepare("SELECT subject_id FROM elective_classes WHERE id = :id");
    $st->execute(['id' => $electiveClassId]);
    $existingSubjectId = $st->fetchColumn();
    $existingSubjectId = $existingSubjectId ? (int)$existingSubjectId : null;

    if ($existingSubjectId) {
        // Shadow subject already exists -- update name/category, restore if
        // it was previously soft-deleted, but keep its own kode (kode is
        // not user-facing for shadow subjects, no need to reshuffle it).
        $subjectKode = elective_subject_kode_for($pdo, $electiveYearId, $optionName, $existingSubjectId, $optionCode);
        $pdo->prepare(
            "UPDATE subjects SET nama = :n, category_id = :c, kode = :k, deleted_at = NULL, updated_at = NOW()
             WHERE id = :id"
        )->execute(['n' => $optionName, 'c' => $electiveCategoryId, 'k' => $subjectKode, 'id' => $existingSubjectId]);
        $subjectId = $existingSubjectId;
    } else {
        $kode = elective_subject_kode_for($pdo, $electiveYearId, $optionName, null, $optionCode);
        $pdo->prepare(
            "INSERT INTO subjects (academic_year_id, kode, nama, category_id, elective_class_id)
             VALUES (:y, :k, :n, :c, :ec)"
        )->execute([
            'y' => $electiveYearId,
            'k' => $kode,
            'n' => $optionName,
            'c' => $electiveCategoryId,
            'ec' => $electiveClassId,
        ]);
        $subjectId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE elective_classes SET subject_id = :s WHERE id = :id")
            ->execute(['s' => $subjectId, 'id' => $electiveClassId]);
    }

    // Keep jenjang map in sync with the elective's own jenjang (single jenjang).
    $pdo->prepare("DELETE FROM subject_jenjang_map WHERE subject_id = :s")->execute(['s' => $subjectId]);
    $pdo->prepare("INSERT INTO subject_jenjang_map (subject_id, jenjang) VALUES (:s, :j)")
        ->execute(['s' => $subjectId, 'j' => $electiveJenjang]);

    // Keep KKM rows aligned with the elective's jenjang and apply the values
    // supplied from the elective form to the shadow subject.
    if ($electiveJenjang !== 'TK') {
        subject_kkm_save($subjectId, [$electiveJenjang], $kkmDefaults, $kkmOverrides);
    }

    return $subjectId;
}

/**
 * Soft-delete the shadow subject for an elective option that was removed
 * or whose parent elective was deleted. Grade history (grades_daily,
 * final_grades, etc.) stays intact via ON DELETE CASCADE-free soft delete;
 * the option simply stops appearing as a selectable subject going forward.
 */
function elective_class_archive_subject(int $electiveClassId): void
{
    $pdo = db();
    $st = $pdo->prepare("SELECT subject_id FROM elective_classes WHERE id = :id");
    $st->execute(['id' => $electiveClassId]);
    $subjectId = $st->fetchColumn();
    if ($subjectId) {
        $pdo->prepare("UPDATE subjects SET deleted_at = NOW() WHERE id = :id")
            ->execute(['id' => (int)$subjectId]);
    }
}

/**
 * Whether a student already has ANY recorded grade data (grades_daily,
 * grade_descriptions, or final_grades) tied to a given subject/semester.
 * Used to decide whether the same-semester "pindah sub-kelas" confirmation
 * popup needs to appear at all -- if there's nothing to lose, there's
 * nothing to ask the admin/wali about.
 */
function elective_student_has_grades(int $studentId, int $subjectId, string $semester): bool
{
    $pdo = db();
    $checks = [
        "SELECT 1 FROM grades_daily WHERE subject_id = :s AND student_id = :st AND semester = :sem LIMIT 1",
        "SELECT 1 FROM grade_descriptions WHERE subject_id = :s AND student_id = :st AND semester = :sem LIMIT 1",
        "SELECT 1 FROM final_grades WHERE subject_id = :s AND student_id = :st AND semester = :sem LIMIT 1",
    ];
    foreach ($checks as $sql) {
        $st = $pdo->prepare($sql);
        $st->execute(['s' => $subjectId, 'st' => $studentId, 'sem' => $semester]);
        if ($st->fetchColumn()) {
            return true;
        }
    }
    return false;
}

/**
 * Move one student's already-recorded grade rows (and the specific
 * subject_topics/"Subjek Penilaian" entries those rows reference) from one
 * elective option's shadow subject to another, for one semester -- used
 * when a student is reassigned to a different sub-kelas of the SAME mapel
 * pilihan WITHIN the same semester (e.g. Guitar -> Gamelan, both still
 * semester ganjil).
 *
 * Intent: the value entered under the old sub-kelas should keep following
 * the student into the new sub-kelas for that semester, instead of becoming
 * invisible (student drops off the old roster, new roster starts empty).
 *
 * This must NOT be called for a cross-semester move -- there, each semester
 * already has its own elective_assignments row, so the previous semester's
 * grades stay correctly attached to the previous subject on their own.
 *
 * Conflict rule (when the destination subject already has a row for the
 * same key, e.g. the student was previously moved back and forth within
 * the same semester): the source (old sub-kelas) row wins and overwrites
 * the destination row, then the source row is removed so it isn't
 * duplicated. If the destination has no existing row, the source row is
 * simply re-pointed to the new subject_id (id/timestamps preserved).
 */
function elective_migrate_student_grades(int $studentId, int $oldSubjectId, int $newSubjectId, string $semester): void
{
    if ($oldSubjectId === $newSubjectId) {
        return;
    }
    $pdo = db();

    // grades_daily rows carry a topic_id into subject_topics, which is itself
    // scoped per (rombel_id, subject_id, semester) -- so simply re-pointing
    // subject_id would leave topic_id referencing a topic that belongs to
    // the OLD subject, an invalid combination that also makes the row
    // disappear from the new sub-kelas's topic dropdown. So for every
    // distinct topic actually used by this student's old-subject rows,
    // resolve (or clone) an equivalent topic under the new subject first --
    // reusing one with the same judul/rombel/semester if it already exists,
    // otherwise cloning the topic definition into the new subject -- then
    // move the grade rows over pointing at that resolved topic.
    $topicRows = $pdo->prepare(
        "SELECT DISTINCT st.id, st.rombel_id, st.kode, st.judul, st.ranah, st.kategori,
                st.bobot, st.deskripsi, st.ranah_list, st.created_by
           FROM grades_daily gd
           JOIN subject_topics st ON st.id = gd.topic_id
          WHERE gd.subject_id = :old AND gd.student_id = :s AND gd.semester = :sem"
    );
    $topicRows->execute(['old' => $oldSubjectId, 's' => $studentId, 'sem' => $semester]);

    foreach ($topicRows->fetchAll() as $t) {
        $find = $pdo->prepare(
            "SELECT id FROM subject_topics
             WHERE subject_id = :new AND rombel_id = :r AND semester = :sem
               AND judul = :judul AND deleted_at IS NULL"
        );
        $find->execute(['new' => $newSubjectId, 'r' => $t['rombel_id'], 'sem' => $semester, 'judul' => $t['judul']]);
        $newTopicId = $find->fetchColumn();

        if (!$newTopicId) {
            $pdo->prepare(
                "INSERT INTO subject_topics
                    (rombel_id, subject_id, semester, kode, judul, ranah, kategori, bobot, deskripsi, ranah_list, created_by)
                 VALUES (:r, :s, :sem, :k, :j, :ra, :kat, :b, :d, :rl, :cb)"
            )->execute([
                'r' => $t['rombel_id'], 's' => $newSubjectId, 'sem' => $semester, 'k' => $t['kode'],
                'j' => $t['judul'], 'ra' => $t['ranah'], 'kat' => elective_sanitize_kategori($t['kategori']), 'b' => $t['bobot'],
                'd' => $t['deskripsi'], 'rl' => $t['ranah_list'], 'cb' => $t['created_by'],
            ]);
            $newTopicId = (int)$pdo->lastInsertId();
        }

        // Move only this student's rows tied to this specific old topic,
        // re-pointing both subject_id and topic_id together.
        $pdo->prepare(
            "UPDATE grades_daily SET subject_id = :new, topic_id = :ntid
             WHERE subject_id = :old AND topic_id = :otid AND student_id = :s AND semester = :sem"
        )->execute([
            'new' => $newSubjectId, 'ntid' => $newTopicId,
            'old' => $oldSubjectId, 'otid' => (int)$t['id'], 's' => $studentId, 'sem' => $semester,
        ]);
    }

    // Any leftover rows with no topic_id (topic optional/NULL) can simply be
    // re-pointed to the new subject -- no topic mismatch possible for them.
    $pdo->prepare(
        "UPDATE grades_daily SET subject_id = :new
         WHERE subject_id = :old AND topic_id IS NULL AND student_id = :s AND semester = :sem"
    )->execute(['new' => $newSubjectId, 'old' => $oldSubjectId, 's' => $studentId, 'sem' => $semester]);

    // grade_descriptions (TK mode) — unique per (rombel, subject, student,
    // semester, period_bucket, ranah), so merge row-by-row.
    $st = $pdo->prepare(
        "SELECT * FROM grade_descriptions WHERE subject_id = :old AND student_id = :s AND semester = :sem"
    );
    $st->execute(['old' => $oldSubjectId, 's' => $studentId, 'sem' => $semester]);
    foreach ($st->fetchAll() as $r) {
        $dest = $pdo->prepare(
            "SELECT id FROM grade_descriptions
             WHERE rombel_id = :r AND subject_id = :new AND student_id = :s
               AND semester = :sem AND period_bucket = :pb AND ranah = :ra"
        );
        $dest->execute([
            'r' => $r['rombel_id'], 'new' => $newSubjectId, 's' => $studentId,
            'sem' => $semester, 'pb' => $r['period_bucket'], 'ra' => $r['ranah'],
        ]);
        $destId = $dest->fetchColumn();
        if ($destId) {
            $pdo->prepare("UPDATE grade_descriptions SET deskripsi = :d WHERE id = :id")
                ->execute(['d' => $r['deskripsi'], 'id' => $destId]);
            $pdo->prepare("DELETE FROM grade_descriptions WHERE id = :id")->execute(['id' => $r['id']]);
        } else {
            $pdo->prepare("UPDATE grade_descriptions SET subject_id = :new WHERE id = :id")
                ->execute(['new' => $newSubjectId, 'id' => $r['id']]);
        }
    }

    // final_grades — unique per (rombel, subject, student, semester,
    // period_kind), so merge row-by-row; source overwrites destination.
    $st = $pdo->prepare(
        "SELECT * FROM final_grades WHERE subject_id = :old AND student_id = :s AND semester = :sem"
    );
    $st->execute(['old' => $oldSubjectId, 's' => $studentId, 'sem' => $semester]);
    foreach ($st->fetchAll() as $r) {
        $dest = $pdo->prepare(
            "SELECT id FROM final_grades
             WHERE rombel_id = :r AND subject_id = :new AND student_id = :s
               AND semester = :sem AND period_kind = :pk"
        );
        $dest->execute([
            'r' => $r['rombel_id'], 'new' => $newSubjectId, 's' => $studentId,
            'sem' => $semester, 'pk' => $r['period_kind'],
        ]);
        $destId = $dest->fetchColumn();
        if ($destId) {
            $pdo->prepare(
                "UPDATE final_grades SET
                    nilai_sikap = :ns, nilai_pengetahuan = :np, nilai_keterampilan = :nk,
                    catatan_guru = :cg, status = :status, submitted_by = :sb,
                    reviewed_by = :rb, reviewed_at = :rat, image_path = :img, updated_at = NOW()
                 WHERE id = :id"
            )->execute([
                'ns' => $r['nilai_sikap'], 'np' => $r['nilai_pengetahuan'], 'nk' => $r['nilai_keterampilan'],
                'cg' => $r['catatan_guru'], 'status' => $r['status'], 'sb' => $r['submitted_by'],
                'rb' => $r['reviewed_by'], 'rat' => $r['reviewed_at'], 'img' => $r['image_path'],
                'id' => $destId,
            ]);
            $pdo->prepare("DELETE FROM final_grades WHERE id = :id")->execute(['id' => $r['id']]);
        } else {
            $pdo->prepare("UPDATE final_grades SET subject_id = :new WHERE id = :id")
                ->execute(['new' => $newSubjectId, 'id' => $r['id']]);
        }
    }
}
