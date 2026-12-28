<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cutoff_harian_helper.php';

if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Halaman ini khusus Admin.');
}

$error = '';
$success = '';
$nominalSaldoAwal = 7000000.00;
$defaultDate = date('Y-m-d');
$tanggalOperasional = '2026-12-07';
$tanggalMulai = (string)($_POST['tanggal_mulai'] ?? $_GET['tanggal_mulai'] ?? $defaultDate);
$tanggalValid = static function (string $date): bool {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed !== false && $parsed->format('Y-m-d') === $date;
};
$ready = cutoffHarianSaldoAwalSchemaAda($db);
$tanggalBaru = (string)($_POST['tanggal_baru'] ?? $_GET['tanggal_baru'] ?? '2026-12-01');
$cekPindahSaldo = static function (PDO $db, string $baru, array $opening) use ($tanggalValid): array {
    $lama = (string)$opening['tanggal_efektif'];
    if (!$tanggalValid($baru) || $baru >= $lama) return ['Tanggal baru harus lebih awal dari tanggal saldo awal saat ini.'];
    $masalah = [];
    $queries = [
        ['SELECT COUNT(*) FROM kas_percobaan_arsip WHERE DATE(tanggal)>=? AND DATE(tanggal)<?', 'Ada mutasi kas yang sudah diarsipkan dalam rentang ini. Pulihkan dan rekonsiliasi riwayat kas terlebih dahulu.'],
        ['SELECT COUNT(*) FROM kas WHERE DATE(tanggal)>=? AND DATE(tanggal)<?', 'Ada mutasi kas aktif dalam rentang ini.'],
        ['SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=? AND tanggal<?', 'Ada Cut Off dalam rentang ini.'],
        ['SELECT COUNT(*) FROM teller_jurnal_harian WHERE tanggal>=? AND tanggal<?', 'Ada jurnal dalam rentang ini.'],
        ['SELECT COUNT(*) FROM kas_saldo_awal WHERE tanggal_efektif>=? AND tanggal_efektif<?', 'Sudah ada saldo awal lain dalam rentang ini.'],
    ];
    foreach ($queries as [$sql, $message]) {
        $q = $db->prepare($sql);
        $q->execute([$baru, $lama]);
        if ((int)$q->fetchColumn() > 0) $masalah[] = $message;
    }
    $q = $db->prepare('SELECT COUNT(*) FROM pinjaman WHERE tanggal_pencairan>=? AND tanggal_pencairan<?');
    $q->execute([$baru, $lama]);
    if ((int)$q->fetchColumn() > 0) $masalah[] = 'Ada pencairan pinjaman dalam rentang ini; rekonsiliasi transaksi diperlukan.';
    return $masalah;
};

if (!$ready) {
    $error = 'Skema saldo awal kas belum tersedia. Jalankan database/migrations/MIGRASI_UNIVERSAL.sql terlebih dahulu.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    try {
        layananValidasiToken();
        if (isset($_POST['pindah_tanggal_saldo_awal'])) {
            if (!$tanggalValid($tanggalBaru)) throw new RuntimeException('Tanggal efektif baru tidak valid.');
            $alasan = trim((string)($_POST['alasan_perubahan'] ?? ''));
            $backup = trim((string)($_POST['backup_referensi'] ?? ''));
            if (mb_strlen($alasan) < 10 || mb_strlen($alasan) > 500) throw new RuntimeException('Alasan perubahan wajib diisi (10–500 karakter).');
            if (mb_strlen($backup) < 5 || mb_strlen($backup) > 500 || (string)($_POST['backup_terverifikasi'] ?? '') !== '1') throw new RuntimeException('Backup database terbaru harus dibuat dan diverifikasi dahulu.');
            if ((string)($_POST['konfirmasi'] ?? '') !== 'PINDAH SALDO AWAL') throw new RuntimeException('Ketik PINDAH SALDO AWAL untuk mengonfirmasi.');
            $db->beginTransaction();
            $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
            $saldo = $db->query('SELECT * FROM kas_saldo_awal ORDER BY tanggal_efektif DESC,id DESC LIMIT 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if (!$saldo || (int)$db->query('SELECT COUNT(*) FROM kas_saldo_awal')->fetchColumn() !== 1) throw new RuntimeException('Perubahan tanggal hanya tersedia jika ada tepat satu saldo awal.');
            $masalah = $cekPindahSaldo($db, $tanggalBaru, $saldo);
            if ($masalah) throw new RuntimeException(implode(' ', $masalah));
            $kas = $db->prepare('SELECT id,jenis,jumlah,tanggal FROM kas WHERE id=? FOR UPDATE');
            $kas->execute([(int)$saldo['kas_id']]);
            $barisKas = $kas->fetch(PDO::FETCH_ASSOC);
            if (!$barisKas || $barisKas['jenis'] !== 'masuk' || abs((float)$barisKas['jumlah']-(float)$saldo['nominal']) > 0.01 || substr((string)$barisKas['tanggal'],0,10) !== $saldo['tanggal_efektif']) throw new RuntimeException('Baris kas saldo awal tidak cocok. Perubahan dibatalkan.');
            $db->prepare('UPDATE kas SET tanggal=? WHERE id=?')->execute([$tanggalBaru.' 00:00:00',(int)$saldo['kas_id']]);
            $db->prepare('UPDATE kas_saldo_awal SET tanggal_efektif=? WHERE id=?')->execute([$tanggalBaru,(int)$saldo['id']]);
            $db->prepare('INSERT INTO kas_saldo_awal_perubahan (saldo_awal_id,tanggal_lama,tanggal_baru,nominal,alasan,backup_referensi,diubah_oleh) VALUES (?,?,?,?,?,?,?)')->execute([(int)$saldo['id'],$saldo['tanggal_efektif'],$tanggalBaru,$saldo['nominal'],$alasan,$backup,(int)$_SESSION['user_id']]);
            $db->commit();
            $_SESSION['success'] = 'Tanggal efektif saldo awal dipindah ke '.$tanggalBaru.' tanpa menambah nominal kas.';
            header('Location: saldo_awal_kas.php?tanggal_mulai='.rawurlencode($tanggalBaru));
            exit;
        }
        if (!$tanggalValid($tanggalMulai)) throw new RuntimeException('Tanggal mulai tidak valid.');
        if ($tanggalMulai > date('Y-m-d')) throw new RuntimeException('Reset hanya dapat dijalankan pada tanggal efektif, setelah uang kas Rp7.000.000 tersedia. Siapkan backup dan jalankan sebelum Teller mencatat transaksi pada tanggal mulai.');
        $note = trim((string)($_POST['catatan'] ?? ''));
        if (mb_strlen($note) < 5 || mb_strlen($note) > 500) throw new RuntimeException('Catatan wajib diisi (5–500 karakter).');

        if (isset($_POST['arsipkan_kas_percobaan'])) {
            $backupRef = trim((string)($_POST['backup_referensi'] ?? ''));
            if (mb_strlen($backupRef) < 5 || mb_strlen($backupRef) > 500) throw new RuntimeException('Isi lokasi/nama backup yang sudah dibuat dan diverifikasi dapat dipulihkan.');
            if ((string)($_POST['backup_terverifikasi'] ?? '') !== '1') throw new RuntimeException('Konfirmasi bahwa backup database sudah diverifikasi dapat dipulihkan.');
            if ((string)($_POST['konfirmasi'] ?? '') !== 'BERSIHKAN KAS PERCOBAAN') {
                throw new RuntimeException('Ketik persis BERSIHKAN KAS PERCOBAAN untuk mengonfirmasi.');
            }
            $db->beginTransaction();
            $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
            $isTestRebase = (string)($_POST['mode_reset'] ?? '') === 'uji';
            if ($isTestRebase && $tanggalMulai >= $tanggalOperasional) throw new RuntimeException('Reset berulang hanya berlaku untuk tanggal uji sebelum 7 Desember 2026.');
            if ($isTestRebase && (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kas_reset_harian_uji_arsip'")->fetchColumn() !== 1) throw new RuntimeException('Arsip reset uji belum tersedia. Jalankan migrasi terbaru.');
            $already = $db->query('SELECT id FROM kas_reset_harian_log LIMIT 1 FOR UPDATE');
            $openingExists = $db->query('SELECT id FROM kas_saldo_awal LIMIT 1 FOR UPDATE');
            if (!$isTestRebase && $already->fetchColumn()) throw new RuntimeException('Reset kas percobaan awal hanya boleh dijalankan satu kali.');
            if (!$isTestRebase && $openingExists->fetchColumn()) throw new RuntimeException('Saldo awal sudah dibuat; gunakan langkah reset khusus uji coba.');
            if ($isTestRebase && !$openingExists->fetchColumn()) throw new RuntimeException('Saldo awal lama tidak ditemukan. Gunakan proses penetapan saldo awal pertama.');
            if ($isTestRebase) {
                $liveOpening = $db->prepare('SELECT COUNT(*) FROM kas_saldo_awal WHERE tanggal_efektif>=?');
                $liveOpening->execute([$tanggalOperasional]);
                if ((int)$liveOpening->fetchColumn() > 0) throw new RuntimeException('Saldo awal operasional tanggal 7 Desember atau sesudahnya sudah tersedia. Reset uji dibatalkan agar saldo operasional tidak berubah.');
                $approvedHistory = $db->prepare("SELECT (SELECT COUNT(*) FROM teller_jurnal_harian WHERE tanggal<? AND status='diterima') + (SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal<? AND status='diterima')");
                $approvedHistory->execute([$tanggalOperasional,$tanggalOperasional]);
                if ((int)$approvedHistory->fetchColumn() > 0) throw new RuntimeException('Ada jurnal/Cut Off yang sudah disetujui Admin. Arsip tersebut permanen dan tidak dapat dihapus oleh reset uji.');
            }
            if ((string)($_POST['uang_fisik_tersedia'] ?? '') !== '1') throw new RuntimeException('Konfirmasi bahwa uang kas fisik Rp7.000.000 tersedia pada tanggal mulai.');
            $futureCutoff = $db->prepare('SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=?');
            $futureCutoff->execute([$isTestRebase?$tanggalOperasional:$tanggalMulai]);
            if ((int)$futureCutoff->fetchColumn() > 0) throw new RuntimeException('Ada Cut Off pada atau setelah tanggal mulai. Periksa periode sebelum reset.');
            $futureKas = $db->prepare($isTestRebase
                ? 'SELECT COUNT(*) FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id WHERE DATE(k.tanggal)>=? AND sa.id IS NULL'
                : 'SELECT COUNT(*) FROM kas WHERE DATE(tanggal)>=?');
            $futureKas->execute([$isTestRebase?$tanggalOperasional:$tanggalMulai]);
            if ((int)$futureKas->fetchColumn() > 0) throw new RuntimeException('Sudah ada transaksi kas pada atau setelah tanggal mulai. Reset dibatalkan untuk menjaga urutan saldo.');

            $select = $db->prepare($isTestRebase
                ? 'SELECT DISTINCT k.id,k.transaksi_id,k.jenis,k.jumlah,k.saldo_sebelum,k.saldo_sesudah,k.keterangan,k.tanggal FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id WHERE DATE(k.tanggal)<? OR sa.id IS NOT NULL ORDER BY k.id FOR UPDATE'
                : 'SELECT id,transaksi_id,jenis,jumlah,saldo_sebelum,saldo_sesudah,keterangan,tanggal FROM kas WHERE DATE(tanggal)<? ORDER BY id FOR UPDATE');
            $select->execute([$isTestRebase?$tanggalOperasional:$tanggalMulai]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            $journalIds=[];
            if($isTestRebase){
                $q=$db->prepare('SELECT * FROM teller_cutoff_harian WHERE tanggal<? ORDER BY tanggal,id FOR UPDATE');$q->execute([$tanggalOperasional]);$cutoffArchive=$q->fetchAll(PDO::FETCH_ASSOC);
                $q=$db->prepare('SELECT * FROM teller_jurnal_harian WHERE tanggal<? ORDER BY tanggal,id FOR UPDATE');$q->execute([$tanggalOperasional]);$journalArchive=$q->fetchAll(PDO::FETCH_ASSOC);
                $journalIds=array_map(static fn($row)=>(int)$row['id'],$journalArchive);
                $detailArchive=[];$auditArchive=[];
                if($journalIds){
                    $marks=implode(',',array_fill(0,count($journalIds),'?'));
                    $q=$db->prepare('SELECT * FROM teller_jurnal_harian_detail WHERE jurnal_id IN ('.$marks.') ORDER BY id FOR UPDATE');$q->execute($journalIds);$detailArchive=$q->fetchAll(PDO::FETCH_ASSOC);
                    $q=$db->prepare('SELECT * FROM teller_jurnal_harian_audit WHERE jurnal_id IN ('.$marks.') ORDER BY id FOR UPDATE');$q->execute($journalIds);$auditArchive=$q->fetchAll(PDO::FETCH_ASSOC);
                }
                $snapshot=$db->prepare('INSERT INTO kas_reset_harian_uji_arsip (tanggal_mulai,backup_referensi,kas_json,cutoff_json,jurnal_json,catatan,diarsipkan_oleh) VALUES (?,?,?,?,?,?,?)');
                $snapshot->execute([$tanggalMulai,$backupRef,json_encode($rows,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode($cutoffArchive,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),json_encode(['header'=>$journalArchive,'detail'=>$detailArchive,'audit'=>$auditArchive],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$note,(int)$_SESSION['user_id']]);
            }
            $archive = $db->prepare('INSERT INTO kas_percobaan_arsip (kas_id_asal,transaksi_id,jenis,jumlah,saldo_sebelum,saldo_sesudah,keterangan,tanggal,diarsipkan_oleh) VALUES (?,?,?,?,?,?,?,?,?)');
            $totalMasuk = 0.0;
            $totalKeluar = 0.0;
            foreach ($rows as $row) {
                $archive->execute([
                    (int)$row['id'], $row['transaksi_id'] !== null ? (int)$row['transaksi_id'] : null,
                    (string)$row['jenis'], (float)$row['jumlah'], $row['saldo_sebelum'], $row['saldo_sesudah'],
                    $row['keterangan'], $row['tanggal'], (int)$_SESSION['user_id'],
                ]);
                if ($row['jenis'] === 'masuk') $totalMasuk += (float)$row['jumlah'];
                elseif ($row['jenis'] === 'keluar') $totalKeluar += (float)$row['jumlah'];
            }
            $delete = $db->prepare($isTestRebase
                ? 'DELETE k FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id WHERE DATE(k.tanggal)<? OR sa.id IS NOT NULL'
                : 'DELETE FROM kas WHERE DATE(tanggal)<?');
            $delete->execute([$isTestRebase?$tanggalOperasional:$tanggalMulai]);
            if ($delete->rowCount() !== count($rows)) throw new RuntimeException('Jumlah baris berubah saat proses reset; transaksi dibatalkan.');
            $remaining = (int)$db->query('SELECT COUNT(*) FROM kas')->fetchColumn();
            if ($remaining !== 0) throw new RuntimeException('Masih ada baris kas aktif di luar cakupan arsip; saldo awal tidak dipasang.');
            if($isTestRebase){
                if($journalIds){
                    $marks=implode(',',array_fill(0,count($journalIds),'?'));
                    $db->prepare('DELETE FROM teller_jurnal_harian_audit WHERE jurnal_id IN ('.$marks.')')->execute($journalIds);
                    $db->prepare('DELETE FROM teller_jurnal_harian_detail WHERE jurnal_id IN ('.$marks.')')->execute($journalIds);
                    $db->prepare('DELETE FROM teller_jurnal_harian WHERE id IN ('.$marks.')')->execute($journalIds);
                }
                $db->prepare('DELETE FROM teller_cutoff_harian WHERE tanggal<?')->execute([$tanggalOperasional]);
            }
            $openingNote = $note.'; kas fisik/modal tetap tersedia Rp7.000.000';
            $description = 'Saldo awal kas/modal tetap per '.$tanggalMulai.' — '.$openingNote;
            $insertKas = $db->prepare("INSERT INTO kas (transaksi_id,jenis,jumlah,saldo_sebelum,saldo_sesudah,keterangan,tanggal) VALUES (0,'masuk',?,0,?,?,?)");
            $insertKas->execute([$nominalSaldoAwal,$nominalSaldoAwal,$description,$tanggalMulai.' 00:00:00']);
            $kasId = (int)$db->lastInsertId();
            $openingExistsAtDate=$db->prepare('SELECT id FROM kas_saldo_awal WHERE tanggal_efektif=? FOR UPDATE');
            $openingExistsAtDate->execute([$tanggalMulai]);$openingId=$openingExistsAtDate->fetchColumn();
            if($openingId){
                $opening=$db->prepare('UPDATE kas_saldo_awal SET nominal=?,kas_id=?,catatan=?,dibuat_oleh=? WHERE id=?');
                $opening->execute([$nominalSaldoAwal,$kasId,$openingNote,(int)$_SESSION['user_id'],(int)$openingId]);
            }else{
                $opening=$db->prepare('INSERT INTO kas_saldo_awal (tanggal_efektif,nominal,kas_id,catatan,dibuat_oleh) VALUES (?,?,?,?,?)');
                $opening->execute([$tanggalMulai,$nominalSaldoAwal,$kasId,$openingNote,(int)$_SESSION['user_id']]);
            }
            $existingLog=$db->prepare('SELECT id FROM kas_reset_harian_log WHERE tanggal_mulai=? FOR UPDATE');
            $existingLog->execute([$tanggalMulai]);$logId=$existingLog->fetchColumn();
            if($logId){
                $log=$db->prepare("UPDATE kas_reset_harian_log SET jumlah_baris=?,total_masuk=?,total_keluar=?,backup_referensi=CONCAT(backup_referensi,' | ',?),catatan=CONCAT(catatan,' | RESET UJI: ',?),dijalankan_oleh=? WHERE id=?");
                $log->execute([count($rows),$totalMasuk,$totalKeluar,$backupRef,$note,(int)$_SESSION['user_id'],(int)$logId]);
            }else{
                $log=$db->prepare('INSERT INTO kas_reset_harian_log (tanggal_mulai,jumlah_baris,total_masuk,total_keluar,backup_referensi,catatan,dijalankan_oleh) VALUES (?,?,?,?,?,?,?)');
                $log->execute([$tanggalMulai,count($rows),$totalMasuk,$totalKeluar,$backupRef,$note,(int)$_SESSION['user_id']]);
            }
            $db->commit();
            $_SESSION['success'] = ($isTestRebase?'Arsip kas uji coba diperbarui. ':'Mutasi kas masa percobaan berhasil diarsipkan. ').'Saldo awal Rp7.000.000 dicatat pada '.$tanggalMulai.'. Data pinjaman, angsuran, simpanan, anggota, dan sisa tagihan tetap.';
            header('Location: saldo_awal_kas.php?tanggal_mulai='.rawurlencode($tanggalMulai));
            exit;
        }

    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$resetRow = null;
$openingRow = null;
$latestResetRow = null;
$latestOpeningRow = null;
$preview = ['jumlah'=>0,'masuk'=>0.0,'keluar'=>0.0];
$futureKasCount = 0;
$futureKasOperationalCount = 0;
$futureCutoffCount = 0;
$futureLiveCutoffCount = 0;
if ($ready && $tanggalValid($tanggalMulai)) {
    $latestResetRow = $db->query('SELECT * FROM kas_reset_harian_log ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    $latestOpeningRow = $db->query('SELECT s.*,u.nama_lengkap FROM kas_saldo_awal s LEFT JOIN users u ON u.id=s.dibuat_oleh ORDER BY s.tanggal_efektif DESC,s.id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    $q = $db->prepare('SELECT * FROM kas_reset_harian_log WHERE tanggal_mulai=?');
    $q->execute([$tanggalMulai]);
    $resetRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $q = $db->prepare('SELECT s.*,u.nama_lengkap FROM kas_saldo_awal s LEFT JOIN users u ON u.id=s.dibuat_oleh WHERE s.tanggal_efektif=?');
    $q->execute([$tanggalMulai]);
    $openingRow = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $q = $db->prepare("SELECT COUNT(*) jumlah,
        COALESCE(SUM(CASE WHEN jenis='masuk' THEN jumlah ELSE 0 END),0) masuk,
        COALESCE(SUM(CASE WHEN jenis='keluar' THEN jumlah ELSE 0 END),0) keluar
        FROM kas WHERE DATE(tanggal)<?");
    $q->execute([$tanggalMulai]);
    $preview = $q->fetch(PDO::FETCH_ASSOC) ?: $preview;
    $q = $db->prepare('SELECT COUNT(*) FROM kas WHERE DATE(tanggal)>=?');
    $q->execute([$tanggalMulai]);
    $futureKasCount = (int)$q->fetchColumn();
    $q = $db->prepare('SELECT COUNT(*) FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id WHERE DATE(k.tanggal)>=? AND sa.id IS NULL');
    $q->execute([$tanggalOperasional]);
    $futureKasOperationalCount = (int)$q->fetchColumn();
    $q = $db->prepare('SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=?');
    $q->execute([$tanggalMulai]);
    $futureCutoffCount = (int)$q->fetchColumn();
    $q = $db->prepare('SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal>=?');
    $q->execute([$tanggalOperasional]);
    $futureLiveCutoffCount = (int)$q->fetchColumn();
}
$page_title='Saldo Awal & Reset Kas';$pageTitle='Saldo Awal & Reset Kas';$pageSubtitle='Persiapan pembukuan kas untuk Cut Off Harian';
?>
<!doctype html>
<html lang="id"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Saldo Awal Kas - <?= htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8') ?></title>
<?php $uiAssetPrefix='../'; include __DIR__.'/../includes/layout/assets.php'; ?>
</head><body>
<?php include __DIR__.'/../includes/layout/shell_start.php'; ?>
<main class="container-fluid py-3" style="max-width:1100px">
    <?php if (function_exists('ui_flash')) ui_flash(); ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
    <section class="card mb-3"><div class="card-body">
        <h1 class="h2 mb-1">Persiapan saldo awal kas</h1>
        <p class="text-secondary mb-3">Saldo awal yang disepakati Rp7.000.000. Mutasi kas masa percobaan akan diarsipkan agar dapat ditinjau, lalu dikeluarkan dari buku kas aktif. Data pinjaman, angsuran, simpanan, anggota, dan sisa tagihan tidak dihapus.</p>
        <?php if ($openingRow): ?>
            <div class="alert alert-success mb-0"><strong>Saldo awal sudah aktif:</strong> <?= formatRupiah((float)$openingRow['nominal']) ?> per <?= htmlspecialchars(cutoffHarianNamaTanggal((string)$openingRow['tanggal_efektif']),ENT_QUOTES,'UTF-8') ?>. Dicatat oleh <?= htmlspecialchars((string)($openingRow['nama_lengkap']??'Admin'),ENT_QUOTES,'UTF-8') ?>; <?= htmlspecialchars((string)$openingRow['catatan'],ENT_QUOTES,'UTF-8') ?></div>
            <?php if ($resetRow): ?><div class="alert alert-secondary mt-2 mb-0">Diarsipkan <?= (int)$resetRow['jumlah_baris'] ?> baris kas (masuk <?= formatRupiah((float)$resetRow['total_masuk']) ?>, keluar <?= formatRupiah((float)$resetRow['total_keluar']) ?>). Referensi backup: <?= htmlspecialchars((string)$resetRow['backup_referensi'],ENT_QUOTES,'UTF-8') ?>.</div><?php endif; ?>
        <?php elseif ($resetRow): ?>
            <div class="alert alert-info mb-0">Mutasi sebelum <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggalMulai),ENT_QUOTES,'UTF-8') ?> sudah diarsipkan: <?= (int)$resetRow['jumlah_baris'] ?> baris; masuk <?= formatRupiah((float)$resetRow['total_masuk']) ?>; keluar <?= formatRupiah((float)$resetRow['total_keluar']) ?>. Saldo awal Rp7.000.000 dipasang dalam transaksi reset yang sama.</div>
        <?php elseif ($latestOpeningRow): ?>
            <div class="alert alert-info mb-0"><strong>Saldo awal sudah pernah ditetapkan:</strong> <?= formatRupiah((float)$latestOpeningRow['nominal']) ?> per <?= htmlspecialchars(cutoffHarianNamaTanggal((string)$latestOpeningRow['tanggal_efektif']),ENT_QUOTES,'UTF-8') ?> oleh <?= htmlspecialchars((string)($latestOpeningRow['nama_lengkap']??'Admin'),ENT_QUOTES,'UTF-8') ?>. Pengaturan ini tersimpan di database dan tidak diulang saat source code dipasang ulang.</div>
        <?php elseif ($latestResetRow): ?>
            <div class="alert alert-info mb-0"><strong>Arsip kas percobaan sudah pernah dijalankan</strong> untuk tanggal <?= htmlspecialchars(cutoffHarianNamaTanggal((string)$latestResetRow['tanggal_mulai']),ENT_QUOTES,'UTF-8') ?>. Reset hanya satu kali; catatan dan referensi backup tetap tersimpan.</div>
        <?php else: ?>
            <div class="alert alert-warning mb-0">Belum diproses. Tinjau jumlah dan nominal di bawah sebelum mengarsipkan mutasi kas.</div>
        <?php endif; ?>
    </div></section>

    <?php if ($latestOpeningRow): ?>
    <?php $hambatanPindah = $cekPindahSaldo($db, $tanggalBaru, $latestOpeningRow); ?>
    <section class="card mb-3 border-info"><div class="card-body">
        <h2 class="h3">Pindahkan tanggal efektif saldo awal</h2>
        <p>Memindahkan tanggal saldo awal yang sudah ada, tanpa membuat saldo Rp7.000.000 kedua. Perubahan hanya bisa dilakukan bila riwayat kas dan Cut Off di antaranya kosong.</p>
        <form method="get" class="row g-2 align-items-end mb-3">
            <div class="col-sm-4"><label class="form-label" for="tanggalBaru">Tanggal efektif baru</label><input class="form-control" type="date" id="tanggalBaru" name="tanggal_baru" value="<?= htmlspecialchars($tanggalBaru,ENT_QUOTES,'UTF-8') ?>" required></div>
            <div class="col-auto"><button class="btn btn-outline-primary" type="submit">Periksa tanggal</button></div>
        </form>
        <?php if ($hambatanPindah): ?><div class="alert alert-warning"><strong>Belum dapat dipindahkan:</strong><ul class="mb-0"><?php foreach ($hambatanPindah as $hambatan): ?><li><?= htmlspecialchars($hambatan,ENT_QUOTES,'UTF-8') ?></li><?php endforeach; ?></ul></div><?php else: ?>
        <div class="alert alert-info">Tanggal <?= htmlspecialchars($tanggalBaru,ENT_QUOTES,'UTF-8') ?> lolos pemeriksaan awal. Sistem akan memeriksa ulang saat disimpan.</div>
        <form method="post" onsubmit="return confirm('Pindahkan tanggal efektif saldo awal ke <?= htmlspecialchars($tanggalBaru,ENT_QUOTES,'UTF-8') ?>?');">
            <?= layananToken() ?><input type="hidden" name="tanggal_baru" value="<?= htmlspecialchars($tanggalBaru,ENT_QUOTES,'UTF-8') ?>">
            <div class="mb-2"><label class="form-label" for="alasanPerubahan">Alasan perubahan</label><textarea class="form-control" id="alasanPerubahan" name="alasan_perubahan" minlength="10" maxlength="500" required></textarea></div>
            <div class="mb-2"><label class="form-label" for="backupPindah">Nama/lokasi backup database terbaru</label><input class="form-control" id="backupPindah" name="backup_referensi" minlength="5" maxlength="500" required></div>
            <div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="backup_terverifikasi" id="backupPindahOk" value="1" required><label class="form-check-label" for="backupPindahOk">Backup terbaru sudah diverifikasi dapat dipulihkan.</label></div>
            <div class="mb-2"><label class="form-label" for="konfirmasiPindah">Ketik PINDAH SALDO AWAL</label><input class="form-control" id="konfirmasiPindah" name="konfirmasi" required></div>
            <button class="btn btn-primary" type="submit" name="pindah_tanggal_saldo_awal" value="1">Pindahkan tanggal saldo awal</button>
        </form><?php endif; ?>
    </div></section>
    <?php endif; ?>

    <section class="card mb-3"><div class="card-body">
        <h2 class="h3">1. Tanggal mulai dan pratinjau</h2>
        <form method="get" class="row g-3 align-items-end">
            <div class="col-sm-5"><label for="tanggalMulai" class="form-label">Tanggal efektif mulai</label><input class="form-control" type="date" id="tanggalMulai" name="tanggal_mulai" value="<?= htmlspecialchars($tanggalMulai,ENT_QUOTES,'UTF-8') ?>" required></div>
            <div class="col-auto"><button class="btn btn-outline-primary" type="submit">Tampilkan pratinjau</button></div>
        </form>
        <div class="table-responsive mt-3"><table class="table table-sm table-bordered mb-0"><tbody>
            <tr><th>Mutasi kas sebelum tanggal mulai</th><td><?= number_format((int)$preview['jumlah'],0,',','.') ?> baris</td></tr>
            <tr><th>Total masuk historis</th><td><?= formatRupiah((float)$preview['masuk']) ?></td></tr>
            <tr><th>Total keluar historis</th><td><?= formatRupiah((float)$preview['keluar']) ?></td></tr>
            <tr><th>Mutasi kas pada/setelah tanggal mulai</th><td><?= number_format($futureKasCount,0,',','.') ?> baris</td></tr>
            <tr><th>Cut Off pada/setelah tanggal mulai</th><td><?= number_format($futureCutoffCount,0,',','.') ?> catatan</td></tr>
            <tr><th>Sisa tagihan dan data pinjaman</th><td>Tidak diubah</td></tr>
        </tbody></table></div>
    </div></section>

    <?php if (!$openingRow && !$resetRow && !$latestOpeningRow && !$latestResetRow): ?>
    <section class="card mb-3 border-warning"><div class="card-body">
        <h2 class="h3">2. Arsipkan kas percobaan dan mulai saldo baru</h2>
        <p>Semua baris buku kas bertanggal sebelum tanggal mulai akan disalin ke arsip audit, lalu dikeluarkan dari buku kas aktif. Saldo pembukaan Rp7.000.000 dipasang dalam transaksi yang sama. Jika transaksi kemarin masih merupakan masa percobaan, pilih tanggal mulai hari ini, pastikan kas fisik Rp7.000.000 tersedia, dan pastikan belum ada transaksi/Cut Off hari ini. Sistem membatalkan proses jika prasyarat tidak terpenuhi.</p>
        <form method="post" onsubmit="return confirm('Pastikan tanggal, jumlah baris, dan nilai pratinjau sudah benar. Arsip kas akan keluar dari buku kas aktif.');">
            <?= layananToken() ?><input type="hidden" name="tanggal_mulai" value="<?= htmlspecialchars($tanggalMulai,ENT_QUOTES,'UTF-8') ?>">
            <div class="mb-3"><label class="form-label" for="catatanReset">Catatan alasan pembersihan</label><textarea class="form-control" id="catatanReset" name="catatan" minlength="5" maxlength="500" required>Kas masa percobaan sebelum mulai Cut Off Harian</textarea></div>
            <div class="mb-3"><label class="form-label" for="backupReferensi">Nama/lokasi backup penuh database</label><input class="form-control" id="backupReferensi" name="backup_referensi" minlength="5" maxlength="500" placeholder="Contoh: backups/simkeu-before-cutoff-20261207.sql" required></div>
            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="backupTerverifikasi" name="backup_terverifikasi" value="1" required><label class="form-check-label" for="backupTerverifikasi">Saya sudah memastikan backup tersebut dapat dipulihkan.</label></div>
            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="uangFisikTersedia" name="uang_fisik_tersedia" value="1" required><label class="form-check-label" for="uangFisikTersedia">Kas fisik Rp7.000.000 tersedia dan akan menjadi saldo awal pada tanggal mulai.</label></div>
            <div class="mb-3"><label class="form-label" for="konfirmasiReset">Ketik <code>BERSIHKAN KAS PERCOBAAN</code></label><input class="form-control" id="konfirmasiReset" name="konfirmasi" autocomplete="off" required></div>
            <button class="btn btn-warning" type="submit" name="arsipkan_kas_percobaan" value="1" <?= $tanggalMulai>date('Y-m-d')||$futureKasCount>0||$futureCutoffCount>0?'disabled':'' ?>>Arsipkan dan bersihkan mutasi kas</button>
            <?php if ($tanggalMulai>date('Y-m-d')): ?><small class="d-block text-secondary mt-2">Tombol aktif pada tanggal efektif <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggalMulai),ENT_QUOTES,'UTF-8') ?>.</small><?php endif; ?>
            <?php if ($futureKasCount>0||$futureCutoffCount>0): ?><small class="d-block text-danger mt-2">Tombol tidak aktif karena ada mutasi kas atau Cut Off pada/setelah tanggal mulai.</small><?php endif; ?>
            <?php if ((int)$preview['jumlah']===0): ?><small class="d-block text-secondary mt-2">Tidak ada mutasi kas sebelum tanggal ini; jalankan langkah ini untuk mengunci tanggal mulai dan membuat catatan reset.</small><?php endif; ?>
        </form>
    </div></section>
    <?php endif; ?>

<?php if ($latestOpeningRow): ?>
<section class="card mb-3 border-info"><div class="card-body">
    <h2 class="h3">Uji coba ulang saldo awal</h2>
    <p>Arsipkan mutasi kas uji lama dan pasang kembali saldo Rp7.000.000 untuk tanggal pilihan. Data anggota, pinjaman, angsuran, simpanan, dan sisa tagihan tidak diubah. Buat backup database terbaru sebelum melanjutkan.</p>
    <form method="post" onsubmit="return confirm('Mutasi kas lama akan masuk arsip dan saldo Rp7.000.000 akan dipasang kembali. Pastikan backup tersedia.');">
        <?= layananToken() ?><input type="hidden" name="mode_reset" value="uji"><input type="hidden" name="tanggal_mulai" value="<?= htmlspecialchars($tanggalMulai,ENT_QUOTES,'UTF-8') ?>">
        <div class="mb-3"><label class="form-label" for="catatanRebase">Catatan pengujian</label><textarea class="form-control" id="catatanRebase" name="catatan" minlength="5" maxlength="500" required>Persiapan ulang saldo awal untuk pengujian Cut Off Harian</textarea></div>
        <div class="mb-3"><label class="form-label" for="backupRebase">Nama/lokasi backup database terbaru</label><input class="form-control" id="backupRebase" name="backup_referensi" minlength="5" maxlength="500" placeholder="Contoh: backups/backup-sebelum-uji-cutoff.sql" required></div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="backupRebaseOk" name="backup_terverifikasi" value="1" required><label class="form-check-label" for="backupRebaseOk">Saya sudah memastikan backup terbaru dapat dipulihkan.</label></div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="kasRebaseOk" name="uang_fisik_tersedia" value="1" required><label class="form-check-label" for="kasRebaseOk">Saldo kas Rp7.000.000 tersedia pada tanggal mulai.</label></div>
        <div class="mb-3"><label class="form-label" for="konfirmasiRebase">Ketik <code>BERSIHKAN KAS PERCOBAAN</code></label><input class="form-control" id="konfirmasiRebase" name="konfirmasi" autocomplete="off" required></div>
        <?php $rebaseBlocked=$tanggalMulai>date('Y-m-d')||$tanggalMulai>=$tanggalOperasional||$futureKasOperationalCount>0||$futureLiveCutoffCount>0; ?>
        <button class="btn btn-outline-warning" type="submit" name="arsipkan_kas_percobaan" value="1" <?= $rebaseBlocked?'disabled':'' ?>>Arsipkan kas lama &amp; pasang saldo uji</button>
        <?php if ($rebaseBlocked): ?><small class="d-block text-danger mt-2"><?php if($tanggalMulai>date('Y-m-d')): ?>Tanggal efektif belum tiba. <?php endif; ?><?php if($tanggalMulai>=$tanggalOperasional): ?>Reset uji hanya untuk tanggal sebelum 7 Desember 2026. <?php endif; ?><?php if($futureKasOperationalCount>0): ?>Ada <?= $futureKasOperationalCount ?> kas operasional mulai tanggal operasional. <?php endif; ?><?php if($futureLiveCutoffCount>0): ?>Ada Cut Off operasional mulai 7 Desember; reset uji diblokir.<?php endif; ?></small><?php else: ?><small class="d-block text-secondary mt-2">Semua kas, jurnal, dan Cut Off sebelum 7 Desember 2026 akan masuk arsip agar pengujian tanggal ini dapat diulang.</small><?php endif; ?>
    </form>
</div></section>
<?php endif; ?>
</main>
<?php include __DIR__.'/../includes/layout/shell_end.php'; ?>
</body></html>
