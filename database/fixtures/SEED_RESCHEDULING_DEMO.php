<?php
/**
 * Membuat satu pinjaman demo yang memenuhi syarat untuk diuji melalui menu Rescheduling.
 * Hanya menggunakan anggota uji DATA UJI PINDAH ANGSURAN, bukan nasabah sungguhan.
 * Jalankan dari root proyek:
 *   C:\xampp\php\php.exe database/fixtures/SEED_RESCHEDULING_DEMO.php
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Jalankan fixture ini melalui CLI.\n");
    exit(1);
}

require __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/pinjaman_helper.php';

$suffix = date('ymd');
$kodePinjaman = 'UJI-RSJ-ASAL-' . $suffix;
$kodePengajuan = 'UJI-RSJ-P-' . $suffix;
$anggota = $db->prepare('SELECT id,user_id FROM anggota WHERE kode_anggota=? LIMIT 1');
$anggota->execute(['UJI-PH-20261201-9257']);
$member = $anggota->fetch(PDO::FETCH_ASSOC);
if (!$member) {
    fwrite(STDERR, "Anggota uji UJI-PH-20261201-9257 tidak ditemukan.\n");
    exit(1);
}

$existing = $db->prepare('SELECT id,kode_pinjaman,status FROM pinjaman WHERE kode_pinjaman=? LIMIT 1');
$existing->execute([$kodePinjaman]);
if ($row = $existing->fetch(PDO::FETCH_ASSOC)) {
    fwrite(STDOUT, "Data demo sudah tersedia: {$row['kode_pinjaman']} (pinjaman ID {$row['id']}, status {$row['status']}).\n");
    fwrite(STDOUT, "Anggota uji: DATA UJI PINDAH ANGSURAN. Tidak ada perubahan data.\n");
    exit(0);
}

$adminId = (int)$db->query("SELECT id FROM users WHERE role='admin' AND status='aktif' ORDER BY id LIMIT 1")->fetchColumn();
if (!$adminId) {
    fwrite(STDERR, "Akun Admin aktif tidak ditemukan.\n");
    exit(1);
}

$jenis = $db->query("SELECT id FROM jenis_pinjaman WHERE id=1 AND status='aktif' AND COALESCE(memerlukan_jaminan,0)=0 LIMIT 1")->fetchColumn();
if (!$jenis) {
    fwrite(STDERR, "Jenis pinjaman mingguan tanpa jaminan (ID 1) tidak tersedia.\n");
    exit(1);
}

$now = new DateTimeImmutable('today');
$jatuhTempoPertama = $now->modify('-1 day'); // KOL 2 / DPD 1 agar muncul untuk rescheduling.
$tanggalCair = $jatuhTempoPertama->modify('-21 days');
$jadwal = [];
for ($i = 0; $i < 4; $i++) {
    $jadwal[] = $jatuhTempoPertama->modify('+' . ($i * 7) . ' days');
}
$hitung = hitungPinjaman(1000000, 0, 1, 'mingguan', 'flat');

$db->beginTransaction();
try {
    $db->prepare("INSERT INTO pengajuan_pinjaman
        (kode_pengajuan,anggota_id,jenis_pinjaman_id,jumlah_pinjaman,tenor,bunga,skema_bunga,frekuensi,tujuan_pinjaman,status,admin_id,user_id,tanggal_pengajuan,tanggal_persetujuan,hari_angsuran,fasilitas_prioritas,kategori_shu,kelompok_angsuran_id,batas_pinjaman_snapshot,nasabah_lanjutan)
        VALUES(?,?,?,?,?,0,'flat','mingguan',?,'dicairkan',?,?,NOW(),NOW(),1,0,'anggota',2,?,1)")
        ->execute([$kodePengajuan, (int)$member['id'], (int)$jenis, 1000000, 1,
            'Data demo rescheduling: KOL 2, angsuran pertama menunggak satu hari.', $adminId,
            (int)$member['user_id'], 1000000]);
    $pengajuanId = (int)$db->lastInsertId();

    $db->prepare("INSERT INTO pinjaman
        (pengajuan_id,kode_pinjaman,anggota_id,jenis_pinjaman_id,jumlah_pinjaman,sisa_pokok,tenor,bunga,skema_bunga,frekuensi,jumlah_cicilan,total_pinjaman,angsuran_per_bulan,tanggal_pencairan,jatuh_tempo,dicairkan_oleh,status,kategori_shu,kelompok_angsuran_id,is_rescheduling)
        VALUES(?,?,?,?,?,?,?,0,'flat','mingguan',?,?,?,?,?,?,'aktif','anggota',2,0)")
        ->execute([$pengajuanId, $kodePinjaman, (int)$member['id'], (int)$jenis,
            1000000, 1000000, 1, $hitung['jumlah_cicilan'], $hitung['total'],
            $hitung['angsuran'], $tanggalCair->format('Y-m-d'), end($jadwal)->format('Y-m-d'), $adminId]);
    $pinjamanId = (int)$db->lastInsertId();

    $insert = $db->prepare("INSERT INTO angsuran
        (pinjaman_id,angsuran_ke,jumlah_angsuran,pokok,bunga,tanggal_jatuh_tempo,status,jumlah_terbayar)
        VALUES(?,?,?,?,?,?,'belum_bayar',0)");
    foreach ($hitung['rincian'] as $i => $angsuran) {
        $insert->execute([$pinjamanId, $angsuran['ke'], $angsuran['jumlah'], $angsuran['pokok'],
            $angsuran['bunga'], $jadwal[$i]->format('Y-m-d')]);
    }

    $db->commit();
    fwrite(STDOUT, "Data demo berhasil dibuat.\n");
    fwrite(STDOUT, "Anggota: DATA UJI PINDAH ANGSURAN (UJI-PH-20261201-9257)\n");
    fwrite(STDOUT, "Pinjaman asal: {$kodePinjaman} (ID {$pinjamanId}), KOL 2 / DPD 1.\n");
    fwrite(STDOUT, "Jadwal demo: Rp 1.000.000, 4 angsuran mingguan, angsuran pertama jatuh tempo {$jadwal[0]->format('d-m-Y')}.\n");
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Gagal membuat data demo: {$e->getMessage()}\n");
    exit(1);
}
