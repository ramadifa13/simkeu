<?php
/**
 * Siapkan kelompok dan pinjaman demo untuk menguji permohonan pindah kelompok.
 * Idempoten. Jalankan dari root proyek:
 *   C:\xampp\php\php.exe database/fixtures/SEED_MUTASI_KELOMPOK_DEMO.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Jalankan fixture ini melalui CLI.\n");
    exit(1);
}

require __DIR__ . '/../../config/config.php';

$pinjaman = $db->query(
    "SELECT p.id,p.kode_pinjaman,p.anggota_id
     FROM pinjaman p
     WHERE p.kode_pinjaman LIKE 'UJI-PH-%' AND p.status='aktif'
       AND NOT EXISTS (
           SELECT 1 FROM angsuran a
           WHERE a.pinjaman_id=p.id AND a.tanggal_jatuh_tempo<=CURDATE()
             AND a.status<>'lunas' AND a.jumlah_terbayar<a.jumlah_angsuran-0.005
       )
     ORDER BY p.id DESC LIMIT 1"
)->fetch(PDO::FETCH_ASSOC);

if (!$pinjaman) {
    fwrite(STDERR, "Pinjaman demo UJI-PH aktif tanpa tunggakan tidak ditemukan.\n");
    exit(1);
}

$pending = $db->prepare("SELECT COUNT(*) FROM pengajuan_mutasi_angsuran WHERE pinjaman_id=? AND status='menunggu'");
$pending->execute([(int)$pinjaman['id']]);
if ((int)$pending->fetchColumn() > 0) {
    fwrite(STDERR, "Pinjaman demo masih memiliki permohonan mutasi yang menunggu keputusan.\n");
    exit(1);
}

$createdBy = (int)$db->query("SELECT id FROM users WHERE role='admin' AND status='aktif' ORDER BY id LIMIT 1")->fetchColumn();
if (!$createdBy) {
    $createdBy = (int)$db->query("SELECT id FROM users WHERE role='teller' AND status='aktif' ORDER BY id LIMIT 1")->fetchColumn();
}
if (!$createdBy) {
    fwrite(STDERR, "Tidak ada akun Admin atau Teller aktif untuk mencatat pembuat kelompok demo.\n");
    exit(1);
}

$db->beginTransaction();
try {
    $upsert = $db->prepare(
        "INSERT INTO kelompok_angsuran(kode,nama,keterangan,status,dibuat_oleh)
         VALUES(?,?,?, 'aktif', ?)
         ON DUPLICATE KEY UPDATE nama=VALUES(nama),keterangan=VALUES(keterangan),status='aktif'"
    );
    $upsert->execute(['DEMO-MUTASI-A', 'Demo Pindah Kelompok A', 'Kelompok sumber data uji mutasi', $createdBy]);
    $upsert->execute(['DEMO-MUTASI-B', 'Demo Pindah Kelompok B', 'Kelompok tujuan data uji mutasi', $createdBy]);

    $getGroup = $db->prepare('SELECT id FROM kelompok_angsuran WHERE kode=?');
    $getGroup->execute(['DEMO-MUTASI-A']);
    $sourceGroup = (int)$getGroup->fetchColumn();
    $getGroup->execute(['DEMO-MUTASI-B']);
    $targetGroup = (int)$getGroup->fetchColumn();
    if (!$sourceGroup || !$targetGroup) {
        throw new RuntimeException('Kelompok demo gagal disiapkan.');
    }

    $db->prepare('UPDATE pinjaman SET kelompok_angsuran_id=? WHERE id=?')
        ->execute([$sourceGroup, (int)$pinjaman['id']]);
    $db->commit();

    echo "Data demo siap. Pinjaman {$pinjaman['kode_pinjaman']} berada di kelompok sumber; ajukan ke Demo Pindah Kelompok B.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
