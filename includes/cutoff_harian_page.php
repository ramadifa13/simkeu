<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cutoff_harian_helper.php';
require_once __DIR__ . '/jurnal_harian_helper.php';
require_once __DIR__ . '/cutoff_backdate_helper.php';

if (!isLoggedIn() || !isTeller()) {
    http_response_code(403);
    exit('Halaman ini khusus Teller.');
}

$tanggalInput = (string)($_GET['tanggal'] ?? $_POST['tanggal'] ?? date('Y-m-d'));
$tanggalParsed = DateTimeImmutable::createFromFormat('!Y-m-d',$tanggalInput);
$tanggal = ($tanggalParsed && $tanggalParsed->format('Y-m-d') === $tanggalInput) ? $tanggalInput : date('Y-m-d');
$errorCutoff = '';
$nilaiForm = $_POST;
$checksForm = is_array($nilaiForm['checklist'] ?? null) ? array_map('strval',$nilaiForm['checklist']) : [];
$lembarForm = is_array($nilaiForm['lembar'] ?? null) ? $nilaiForm['lembar'] : [];
$denominasi = [100000=>'Rp 100.000',50000=>'Rp 50.000',20000=>'Rp 20.000',10000=>'Rp 10.000',5000=>'Rp 5.000',2000=>'Rp 2.000',1000=>'Rp 1.000',500=>'Rp 500'];
$lpmOptions = ['Minggu ke-1','Minggu ke-2','Minggu ke-3','Minggu ke-4','Minggu ke-5'];
$defaultLpm = 'Minggu ke-' . min(5, (int)ceil((int)date('j', strtotime($tanggal)) / 7));

if (!cutoffHarianSchemaAda($db)) {
    $errorCutoff = 'Skema Cut Off Harian belum tersedia atau belum lengkap. Jalankan database/migrations/MIGRASI_UNIVERSAL.sql terlebih dahulu.';
} elseif (!cutoffHarianSaldoAwalSchemaAda($db)) {
    $errorCutoff = 'Skema saldo awal kas belum tersedia. Admin perlu menjalankan database/migrations/MIGRASI_UNIVERSAL.sql terlebih dahulu.';
} elseif (!jurnalHarianSchemaAda($db)) {
    $errorCutoff = 'Skema Jurnal Harian belum tersedia. Admin perlu menjalankan migrasi Jurnal Harian terbaru.';
}
if ($errorCutoff === '' && !cutoffBackdateDiizinkan($db,$tanggal)) $errorCutoff = 'Tanggal ini belum diaktifkan Admin untuk Cut Off mundur.';

$existing = null;
$riwayatCutoff = [];
if ($errorCutoff === '') {
    $q = $db->prepare('SELECT c.*,u.nama_lengkap AS nama_teller,b.nama_lengkap AS nama_admin FROM teller_cutoff_harian c LEFT JOIN users u ON u.id=c.teller_id LEFT JOIN users b ON b.id=c.diterima_oleh WHERE c.tanggal=? LIMIT 1');
    $q->execute([$tanggal]);
    $existing = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $history = $db->prepare('SELECT c.*,b.nama_lengkap AS nama_admin FROM teller_cutoff_harian c LEFT JOIN users b ON b.id=c.diterima_oleh WHERE c.teller_id=? ORDER BY c.tanggal DESC,c.id DESC LIMIT 30');
    $history->execute([(int)$_SESSION['user_id']]);
    $riwayatCutoff = $history->fetchAll(PDO::FETCH_ASSOC);
}

$saldoAwalSebelumnya = $errorCutoff === '' ? cutoffHarianSaldoAwal($db,$tanggal) : null;
$jurnal = $errorCutoff === '' ? jurnalHarianAmbil($db,$tanggal) : null;
$ringkasan = $errorCutoff === '' ? cutoffHarianRingkasan($db,$tanggal) : ['items'=>[],'total_masuk'=>0,'total_keluar'=>0,'transfer_non_tunai'=>0,'saldo_kas_bersih'=>0];
$shiftForm = trim((string)($nilaiForm['shift'] ?? ($existing['shift'] ?? '08.00 - 16.00 WIB')));
$lpmForm = (string)($nilaiForm['lpm'] ?? ($existing['lpm'] ?? $defaultLpm));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_cutoff']) && $errorCutoff === '') {
    try {
        layananValidasiToken();
        if ($existing && $existing['status'] !== 'ditolak') throw new Exception('Cut Off hari ini sudah dikirim. Hubungi Admin bila perlu koreksi.');
        $checks = ['jurnal','angsuran','transfer','lpm','uang'];
        $checked = $_POST['checklist'] ?? [];
        if (!is_array($checked) || array_diff($checks, array_map('strval',$checked))) {
            throw new Exception('Centang seluruh checklist sebelum menutup kas.');
        }
        $shift = trim((string)($_POST['shift'] ?? ''));
        $lpm = trim((string)($_POST['lpm'] ?? ''));
        if ($shift === '' || mb_strlen($shift) > 80) throw new Exception('Isi shift kerja teller (maksimal 80 karakter).');
        if (!in_array($lpm, $lpmOptions, true)) throw new Exception('Pilih periode LPM yang valid.');
        if ($saldoAwalSebelumnya === null) {
            throw new Exception('Saldo awal belum tersedia atau Cut Off hari sebelumnya belum disetujui. Hubungi Admin.');
        }
        if (!$jurnal || $jurnal['status']!=='draft') throw new Exception('Buat atau periksa Jurnal Harian draf terlebih dahulu. Jurnal yang terkunci tidak bisa dikirim ulang.');
        $saldoAwal = $saldoAwalSebelumnya;
        $jumlahLembar = [];
        $uangFisik = 0.0;
        foreach ($denominasi as $nominal => $_label) {
            $rawCount = trim((string)($_POST['lembar'][$nominal] ?? '0'));
            if ($rawCount === '') $rawCount = '0';
            if (!preg_match('/^\d{1,6}$/D',$rawCount)) throw new Exception('Jumlah lembar uang harus berupa bilangan bulat positif atau nol.');
            $count = (int)$rawCount;
            $jumlahLembar[(string)$nominal] = $count;
            $uangFisik += $nominal * $count;
        }
        $rawKoin = trim((string)($_POST['uang_kecil'] ?? '0'));
        if ($rawKoin === '') $rawKoin = '0';
        if (!preg_match('/^\d{1,12}$/D',$rawKoin)) throw new Exception('Nominal koin atau uang kecil harus berupa bilangan bulat rupiah.');
        $jumlahLembar['uang_kecil'] = (float)$rawKoin;
        $uangFisik += (float)$rawKoin;

        $saldoSeharusnya = $saldoAwal + (float)$ringkasan['saldo_kas_bersih'];
        if ($saldoSeharusnya < -0.009) {
            throw new Exception('Saldo kas laci menjadi minus. Jangan menambah angsuran yang tidak benar-benar dibayar. Catat dahulu sumber dana masuk yang nyata, atau pastikan pencairan memang dibayar tunai sebelum Cut Off.');
        }
        $journalCheck=jurnalHarianVerifikasi($db,$jurnal,$saldoSeharusnya);
        if(!$journalCheck['valid'])throw new Exception(implode(' ',$journalCheck['errors']));
        $selisih = round($uangFisik - $saldoSeharusnya,2);
        if (abs($selisih) > 0.009) throw new Exception('Kas belum balance. Selisih ' . formatRupiah(abs($selisih)) . ' (' . ($selisih > 0 ? 'lebih' : 'kurang') . '). Hitung ulang sebelum mengirim.');
        $catatan = trim((string)($_POST['catatan'] ?? ''));
        if (mb_strlen($catatan) > 2000) throw new Exception('Catatan maksimal 2.000 karakter.');

        $snapshot = $ringkasan;
        $snapshot['shift'] = $shift;
        $snapshot['lpm'] = $lpm;
        $snapshot['saldo_awal'] = $saldoAwal;
        $snapshot['saldo_seharusnya'] = $saldoSeharusnya;
        $snapshot['saldo_fisik'] = $uangFisik;
        $snapshot['jurnal_id'] = (int)$jurnal['id'];
        $snapshot['jurnal_versi'] = (int)$jurnal['versi'];
        $snapshot['nama_teller'] = (string)($_SESSION['nama_lengkap'] ?? 'Teller');
        $db->beginTransaction();
        $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
        $saldoAwalTerkunci = cutoffHarianSaldoAwal($db,$tanggal);
        if ($saldoAwalTerkunci === null || abs($saldoAwalTerkunci-$saldoAwal)>0.005) {
            throw new Exception('Saldo awal berubah atau belum disetujui. Muat ulang halaman Cut Off sebelum mengirim.');
        }
        $saldoAwal = $saldoAwalTerkunci;
        $journalLock=$db->prepare("SELECT status,versi FROM teller_jurnal_harian WHERE id=? FOR UPDATE");
        $journalLock->execute([(int)$jurnal['id']]);$journalState=$journalLock->fetch(PDO::FETCH_ASSOC);
        if(!$journalState||$journalState['status']!=='draft'||(int)$journalState['versi']!==(int)$jurnal['versi'])throw new Exception('Jurnal berubah atau dikunci. Muat ulang sebelum mengirim Cut Off.');
        $journalCheck=jurnalHarianVerifikasi($db,$jurnal,$saldoSeharusnya);
        if(!$journalCheck['valid'])throw new Exception(implode(' ',$journalCheck['errors']));
        $cek = $db->prepare('SELECT id,status FROM teller_cutoff_harian WHERE tanggal=? FOR UPDATE');
        $cek->execute([$tanggal]);
        $lockedCutoff = $cek->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($lockedCutoff && $lockedCutoff['status'] !== 'ditolak') throw new Exception('Cut Off hari ini sudah dikirim.');
        $params = [
            $tanggal,(int)$_SESSION['user_id'],$shift,$lpm,$saldoAwal,$ringkasan['total_masuk'],$ringkasan['total_keluar'],
            $ringkasan['transfer_non_tunai'],$saldoSeharusnya,$uangFisik,$selisih,
            json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            json_encode($jumlahLembar,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            json_encode(array_fill_keys($checks,true),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            $catatan !== '' ? $catatan : null,
        ];
        if ($lockedCutoff) {
            $save = $db->prepare("UPDATE teller_cutoff_harian SET teller_id=?,shift=?,lpm=?,status='terkirim',saldo_awal=?,total_masuk=?,total_keluar=?,transfer_non_tunai=?,saldo_seharusnya=?,saldo_fisik=?,selisih=?,ringkasan_json=?,rincian_uang_json=?,checklist_json=?,catatan=?,jurnal_id=?,jurnal_versi=?,alasan_penolakan=NULL,diterima_oleh=NULL,diterima_at=NULL,dikirim_at=NOW() WHERE id=? AND status='ditolak'");
            $updateParams = array_slice($params,1);
            $updateParams[]=(int)$jurnal['id'];$updateParams[]=(int)$jurnal['versi'];
            $updateParams[] = (int)$lockedCutoff['id'];
            $save->execute($updateParams);
        } else {
            $save = $db->prepare("INSERT INTO teller_cutoff_harian
                (tanggal,teller_id,shift,lpm,status,saldo_awal,total_masuk,total_keluar,transfer_non_tunai,saldo_seharusnya,saldo_fisik,selisih,ringkasan_json,rincian_uang_json,checklist_json,catatan,jurnal_id,jurnal_versi,dikirim_at)
                VALUES (?,?,?,?,'terkirim',?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())");
            $insertParams=$params;$insertParams[]=(int)$jurnal['id'];$insertParams[]=(int)$jurnal['versi'];
            $save->execute($insertParams);
        }
        $lockJournal=$db->prepare("UPDATE teller_jurnal_harian SET status='terkunci',terkunci_at=NOW(),diperbarui_at=NOW() WHERE id=? AND status='draft' AND versi=?");
        $lockJournal->execute([(int)$jurnal['id'],(int)$jurnal['versi']]);
        if(!$lockJournal->rowCount())throw new Exception('Jurnal gagal dikunci. Cut Off dibatalkan.');
        $db->commit();
        $_SESSION['success'] = 'Cut Off Harian berhasil disimpan dan dikirim untuk diperiksa Admin.';
        header('Location: cutoff_harian.php');
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $errorCutoff = $e->getMessage();
    }
}

if ($existing) {
    $savedSummary = json_decode((string)$existing['ringkasan_json'],true) ?: [];
    $savedCash = json_decode((string)$existing['rincian_uang_json'],true) ?: [];
    $savedChecks = json_decode((string)$existing['checklist_json'],true) ?: [];
    $ringkasan = $savedSummary + $ringkasan;
    if ($existing['status'] === 'ditolak' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $nilaiForm['shift'] = (string)$existing['shift'];
        $nilaiForm['lpm'] = (string)$existing['lpm'];
        $nilaiForm['saldo_awal'] = (string)$existing['saldo_awal'];
        $nilaiForm['catatan'] = (string)($existing['catatan'] ?? '');
        $nilaiForm['lembar'] = $savedCash;
        $nilaiForm['uang_kecil'] = (string)($savedCash['uang_kecil'] ?? '0');
        $lembarForm = $savedCash;
        $checksForm = array_keys(array_filter($savedChecks));
    }
}
$tellerNama = (string)($_SESSION['nama_lengkap'] ?? 'Teller');
$jamCutoff = $existing ? date('H.i',strtotime((string)$existing['dikirim_at'])) : date('H.i');
$saldoAwalTampil = $existing ? (float)$existing['saldo_awal'] : ($saldoAwalSebelumnya ?? null);
$saldoSeharusnyaTampil = $existing ? (float)$existing['saldo_seharusnya'] : ($saldoAwalTampil !== null ? $saldoAwalTampil + (float)$ringkasan['saldo_kas_bersih'] : (float)$ringkasan['saldo_kas_bersih']);
$saldoFisikTampil = $existing ? (float)$existing['saldo_fisik'] : 0.0;
$selisihTampil = $existing ? (float)$existing['selisih'] : 0.0;
$page_title = 'Cut Off Harian';
$pageTitle = 'Cut Off Harian';
$pageSubtitle = 'Tutup kas dan rekonsiliasi transaksi harian';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Cut Off Harian - <?= htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8') ?></title>
    <?php $uiAssetPrefix='../'; include __DIR__.'/layout/assets.php'; ?>
    <link rel="stylesheet" href="../assets/css/cutoff-harian.css?v=6">
</head>
<body>
<?php include __DIR__.'/layout/shell_start.php'; ?>
    <div class="ui-tx-page ui-cutoff-page">
        <?php if ($errorCutoff !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($errorCutoff,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
        <?php if (function_exists('ui_flash')) ui_flash(); ?>
        <nav class="cutoff-period-tabs" aria-label="Periode cut off">
            <a class="is-active" href="cutoff_harian.php" aria-current="page"><i class="ti ti-calendar-event"></i> Harian</a>
            <a href="cutoff_mingguan.php"><i class="ti ti-calendar-week"></i> Mingguan</a>
            <a href="cutoff_bulanan.php"><i class="ti ti-calendar-month"></i> Bulanan</a>
        </nav>
        <section class="cutoff-hero">
            <div>
                <div class="cutoff-kicker">TELLER · CUT OFF HARIAN</div>
                <h1><?= $existing && $existing['status']==='diterima' ? 'Cut Off Harian · Disetujui' : 'Form Cut Off Harian' ?></h1>
                <p><?= htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8') ?> · Tutup kas dan rekonsiliasi setelah input transaksi</p>
            </div>
            <span class="cutoff-hero-icon"><i class="ti ti-report-money"></i></span>
        </section>

        <div class="cutoff-meta">
            <strong>Tanggal: <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggal),ENT_QUOTES,'UTF-8') ?></strong>
            <span>Teller: <?= htmlspecialchars($existing['nama_teller'] ?? $tellerNama,ENT_QUOTES,'UTF-8') ?></span>
            <span>Shift: <?= htmlspecialchars($existing['shift'] ?? $shiftForm,ENT_QUOTES,'UTF-8') ?></span>
            <span>Jam Cut Off: <?= htmlspecialchars($jamCutoff,ENT_QUOTES,'UTF-8') ?> WIB</span>
            <span>LPM: <?= htmlspecialchars($existing['lpm'] ?? $lpmForm,ENT_QUOTES,'UTF-8') ?></span>
            <?php if ($existing): ?><span class="cutoff-status <?= $existing['status']==='ditolak'?'is-rejected':'' ?>"><i class="ti <?= $existing['status']==='diterima'?'ti-circle-check':($existing['status']==='ditolak'?'ti-circle-x':'ti-clock') ?>"></i> <?= $existing['status']==='diterima' ? 'Disetujui Admin' : ($existing['status']==='ditolak'?'Ditolak Admin':'Menunggu persetujuan Admin') ?></span><?php endif; ?>
        </div>
        <?php if ($existing && $existing['status']==='diterima'): ?>
            <section class="cutoff-approved-banner" aria-label="Informasi persetujuan">
                <span class="cutoff-approved-icon"><i class="ti ti-shield-check"></i></span>
                <div><strong>Cut Off disetujui</strong><span>Dikonfirmasi oleh <?= htmlspecialchars((string)($existing['nama_admin']??'Admin'),ENT_QUOTES,'UTF-8') ?> pada <?= !empty($existing['diterima_at']) ? htmlspecialchars(date('d/m/Y H.i',strtotime((string)$existing['diterima_at'])).' WIB',ENT_QUOTES,'UTF-8') : 'waktu tidak tersedia' ?>.</span></div>
                <span class="cutoff-approved-badge"><i class="ti ti-lock"></i> Final · hanya baca</span>
            </section>
        <?php endif; ?>
        <?php if ($existing && $existing['status']==='ditolak' && trim((string)($existing['alasan_penolakan']??''))!==''): ?><div class="alert alert-danger"><strong>Cut Off ditolak. Perbaiki data lalu kirim ulang.</strong><br><?= nl2br(htmlspecialchars((string)$existing['alasan_penolakan'],ENT_QUOTES,'UTF-8')) ?></div><?php endif; ?>

        <?php if (!$existing || $existing['status']==='ditolak'): ?>
        <section class="cutoff-section">
            <h2>Jurnal Harian sebelum Cut Off Permanen</h2>
            <?php if (!$jurnal): ?>
                <p>Jurnal Harian belum dibuat. Buat dan periksa jurnal terlebih dahulu.</p>
                <a class="btn btn-outline-success" href="jurnal_harian.php">Buka Jurnal Harian</a>
            <?php else: ?>
                <?php $jurnalTotal=jurnalHarianHitung($db,(int)$jurnal['id'],(int)$jurnal['versi']); $journalCheck=jurnalHarianVerifikasi($db,$jurnal,($saldoAwalSebelumnya??0)+(float)$ringkasan['saldo_kas_bersih']); ?>
                <p>Versi <?= (int)$jurnal['versi'] ?> · Status: <?= $jurnal['status']==='draft'?'Draf, dapat direvisi':htmlspecialchars((string)$jurnal['status'],ENT_QUOTES,'UTF-8') ?> · Debet <?= formatRupiah((float)$jurnalTotal['debit']) ?> = Kredit <?= formatRupiah((float)$jurnalTotal['kredit']) ?>.</p>
                <div class="d-flex gap-2 flex-wrap"><a class="btn btn-outline-success" href="jurnal_harian.php">Periksa / Revisi Jurnal</a><a class="btn btn-outline-secondary" target="_blank" href="cetak_jurnal_harian.php?tanggal=<?= rawurlencode($tanggal) ?>">Cetak Jurnal PDF</a></div>
                <?php if (!$journalCheck['valid']): ?><div class="alert alert-warning mt-3 mb-0"><?= htmlspecialchars(implode(' ',$journalCheck['errors']),ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if (!$existing || $existing['status']==='ditolak'): ?>
        <form method="post" id="cutoffForm" novalidate>
             <input type="hidden" name="tanggal" value="<?= htmlspecialchars($tanggal,ENT_QUOTES,'UTF-8') ?>">
            <?= layananToken() ?>
            <input type="hidden" name="simpan_cutoff" value="1">
            <div class="cutoff-meta-fields">
                <label for="shiftCutoff">Shift teller</label>
                <input class="form-control" id="shiftCutoff" name="shift" maxlength="80" value="<?= htmlspecialchars($shiftForm,ENT_QUOTES,'UTF-8') ?>" placeholder="Contoh: 08.00 - 16.00 WIB" required>
                <label for="lpmCutoff">Periode LPM</label>
                <select class="form-select" id="lpmCutoff" name="lpm" required>
                    <?php foreach ($lpmOptions as $option): ?><option value="<?= htmlspecialchars($option,ENT_QUOTES,'UTF-8') ?>" <?= $lpmForm===$option?'selected':'' ?>><?= htmlspecialchars($option,ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?>
                </select>
            </div>
            <section class="cutoff-section">
                <h2>1. Ringkasan Transaksi Hari Ini</h2>
                <div class="cutoff-list">
                    <?php foreach ($ringkasan['items'] as $key=>$item): if (in_array($key,['lain_masuk','lain_keluar'],true) && (int)$item['count']===0) continue; $negative=in_array($key,['pencairan','penarikan','lain_keluar'],true); ?>
                    <div class="cutoff-row">
                        <span><?= htmlspecialchars($item['label'],ENT_QUOTES,'UTF-8') ?></span>
                        <small><?= (int)$item['count'] ?> transaksi</small>
                        <strong class="<?= $negative?'is-out':'' ?>"><?= $negative?'− ':'' ?><?= formatRupiah((float)$item['amount']) ?></strong>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <section class="cutoff-section">
                <h2>2. Perhitungan Kas · Harus Balance</h2>
                <div class="cutoff-list cutoff-calc">
                    <label class="cutoff-row cutoff-opening">
                        <span>Saldo Awal Kas (Pagi)</span>
                        <?php if ($saldoAwalSebelumnya !== null): ?>
                            <strong><?= formatRupiah($saldoAwalSebelumnya) ?><input type="hidden" name="saldo_awal" value="<?= number_format($saldoAwalSebelumnya,2,'.','') ?>"></strong>
                        <?php else: ?>
                            <strong class="text-danger">Belum tersedia</strong>
                        <?php endif; ?>
                    </label>
                    <div class="cutoff-row"><span>+ Total Masuk Hari Ini</span><strong id="totalMasuk"><?= formatRupiah((float)$ringkasan['total_masuk']) ?></strong></div>
                    <div class="cutoff-row cutoff-transfer"><span>− Transfer non-tunai · tidak berada di laci</span><strong id="totalTransfer">− <?= formatRupiah((float)$ringkasan['transfer_non_tunai']) ?></strong></div>
                    <div class="cutoff-row"><span>− Total Keluar Hari Ini</span><strong id="totalKeluar">− <?= formatRupiah((float)$ringkasan['total_keluar']) ?></strong></div>
                    <div class="cutoff-row cutoff-highlight"><span>= Saldo Seharusnya di Laci (Sistem)</span><strong id="saldoSeharusnya" data-delta="<?= number_format((float)$ringkasan['saldo_kas_bersih'],2,'.','') ?>" data-opening="<?= $saldoAwalTampil===null?'':number_format($saldoAwalTampil,2,'.','') ?>"><?= $saldoAwalSebelumnya===null?'Menunggu saldo awal Admin':formatRupiah($saldoSeharusnyaTampil) ?></strong></div>
                    <div class="cutoff-row cutoff-highlight"><span>Kas Fisik di Laci (Dihitung Manual)</span><strong id="saldoFisik">Rp 0</strong></div>
                    <div class="cutoff-balance" id="cutoffBalance" aria-live="polite">Masukkan rincian uang fisik untuk memeriksa selisih.</div>
                </div>
                <p class="cutoff-note"><i class="ti ti-info-circle"></i> Setoran transfer tetap terlihat pada ringkasan, tetapi dikeluarkan dari hitungan uang fisik. Saldo awal hari pertama diisi dari modal awal laci; hari berikutnya mengikuti saldo fisik cut off terakhir.</p>
            </section>

            <section class="cutoff-section">
                <h2>3. Rincian Uang Fisik di Laci</h2>
                <div class="cutoff-list cutoff-money">
                    <?php foreach ($denominasi as $nominal=>$label): ?>
                    <label class="cutoff-row"><span><?= $label ?></span><span class="cutoff-count"><input type="number" class="js-cutoff-lembar" name="lembar[<?= $nominal ?>]" min="0" step="1" value="<?= htmlspecialchars((string)($lembarForm[$nominal]??'0'),ENT_QUOTES,'UTF-8') ?>" placeholder="0" inputmode="numeric"><small><?= $nominal<=2000?'lembar/keping':'lembar' ?></small></span><strong class="js-subtotal" data-denom="<?= $nominal ?>"><?= formatRupiah(0) ?></strong></label>
                    <?php endforeach; ?>
                    <label class="cutoff-row"><span>Koin / uang kecil lainnya (nominal manual)</span><span class="cutoff-count"><span class="cutoff-rp">Rp</span><input type="number" name="uang_kecil" id="uangKecil" min="0" step="1" value="<?= htmlspecialchars((string)($nilaiForm['uang_kecil']??''),ENT_QUOTES,'UTF-8') ?>" placeholder="Masukkan nominal tepat" inputmode="numeric"></span><strong class="js-subtotal" id="subtotalKecil"><?= formatRupiah(0) ?></strong></label>
                </div>
            </section>

            <section class="cutoff-section">
                <h2>4. Checklist Sebelum Tutup</h2>
                <div class="cutoff-checklist">
                    <label><input type="checkbox" name="checklist[]" value="jurnal" <?= in_array('jurnal',$checksForm,true)?'checked':'' ?> <?= !$jurnal||$jurnal['status']!=='draft'?'disabled':'' ?>> Saya sudah memeriksa Jurnal Harian versi <?= (int)($jurnal['versi']??0) ?> dan hasilnya sesuai</label>
                    <label><input type="checkbox" name="checklist[]" value="angsuran" <?= in_array('angsuran',$checksForm,true)?'checked':'' ?>> Semua angsuran sudah diinput ke Sistem Cek Nasabah</label>
                    <label><input type="checkbox" name="checklist[]" value="transfer" <?= in_array('transfer',$checksForm,true)?'checked':'' ?>> Semua bukti transfer sudah diverifikasi dan diarsip</label>
                    <label><input type="checkbox" name="checklist[]" value="lpm" <?= in_array('lpm',$checksForm,true)?'checked':'' ?>> LPM hari ini sudah ditandatangani anggota</label>
                    <label><input type="checkbox" name="checklist[]" value="uang" <?= in_array('uang',$checksForm,true)?'checked':'' ?>> Uang sudah dihitung 2 kali dan disimpan di brankas</label>
                </div>
                <label class="form-label mt-3" for="catatanCutoff">Catatan, termasuk janji bayar (opsional)</label>
                <textarea class="form-control" name="catatan" id="catatanCutoff" rows="2" maxlength="2000" placeholder="Contoh: 1 anggota janji bayar besok — nama, angsuran ke, dan nominal"><?= htmlspecialchars((string)($nilaiForm['catatan']??''),ENT_QUOTES,'UTF-8') ?></textarea>
            </section>

            <div class="cutoff-submit-wrap">
                <button type="submit" class="btn cutoff-submit" id="btnKirimCutoff" disabled><i class="ti ti-send me-2"></i>Kirim Cut Off Permanen ke Admin</button>
                <div class="cutoff-signature">Teller: ( <?= htmlspecialchars($tellerNama,ENT_QUOTES,'UTF-8') ?> )</div>
                <small>Cut Off <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggal),ENT_QUOTES,'UTF-8') ?> · Jika selisih bukan Rp 0, kas tidak dapat ditutup.</small>
            </div>
        </form>
        <?php else: ?>
            <section class="cutoff-section">
                <h2>1. Ringkasan Transaksi Hari Ini</h2>
                <div class="cutoff-list">
                <?php foreach (($ringkasan['items']??[]) as $key=>$item): $negative=in_array($key,['pencairan','penarikan','lain_keluar'],true); ?>
                    <div class="cutoff-row"><span><?= htmlspecialchars($item['label'],ENT_QUOTES,'UTF-8') ?></span><small><?= (int)$item['count'] ?> transaksi</small><strong class="<?= $negative?'is-out':'' ?>"><?= $negative?'− ':'' ?><?= formatRupiah((float)$item['amount']) ?></strong></div>
                <?php endforeach; ?>
                </div>
            </section>
            <section class="cutoff-section">
                <h2>2. Perhitungan Kas · <?= abs($selisihTampil)<0.01?'Balance':'Ada Selisih' ?></h2>
                <div class="cutoff-list cutoff-calc">
                    <div class="cutoff-row"><span>Saldo Awal Kas (Pagi)</span><strong><?= formatRupiah((float)$existing['saldo_awal']) ?></strong></div>
                    <div class="cutoff-row"><span>+ Total Masuk Hari Ini</span><strong><?= formatRupiah((float)$existing['total_masuk']) ?></strong></div>
                    <div class="cutoff-row cutoff-transfer"><span>− Transfer non-tunai · tidak berada di laci</span><strong>− <?= formatRupiah((float)$existing['transfer_non_tunai']) ?></strong></div>
                    <div class="cutoff-row"><span>− Total Keluar Hari Ini</span><strong>− <?= formatRupiah((float)$existing['total_keluar']) ?></strong></div>
                    <div class="cutoff-row cutoff-highlight"><span>= Saldo Seharusnya di Laci</span><strong><?= formatRupiah((float)$existing['saldo_seharusnya']) ?></strong></div>
                    <div class="cutoff-row cutoff-highlight"><span>Kas Fisik di Laci</span><strong><?= formatRupiah((float)$existing['saldo_fisik']) ?></strong></div>
                    <div class="cutoff-balance is-balanced">SELISIH: <?= formatRupiah((float)$existing['selisih']) ?> · <?= $existing['status']==='diterima'?'DISETUJUI ADMIN':'MENUNGGU PERSETUJUAN ADMIN' ?></div>
                </div>
            </section>
            <section class="cutoff-section"><h2>3. Rincian Uang Fisik di Laci</h2><div class="cutoff-list cutoff-money">
                <?php foreach ($denominasi as $nominal=>$label): $count=(int)($savedCash[(string)$nominal]??0); ?>
                <div class="cutoff-row"><span><?= $label ?></span><small><?= $count ?> <?= $nominal<=2000?'lembar/keping':'lembar' ?></small><strong><?= formatRupiah($nominal*$count) ?></strong></div>
                <?php endforeach; ?>
                <div class="cutoff-row"><span>Koin / uang kecil lainnya</span><small>Nominal manual</small><strong><?= formatRupiah((float)($savedCash['uang_kecil']??0)) ?></strong></div>
            </div></section>
            <section class="cutoff-section"><h2>4. Catatan</h2><div class="cutoff-saved-note"><?= nl2br(htmlspecialchars((string)($existing['catatan']??'Tidak ada catatan.'),ENT_QUOTES,'UTF-8')) ?></div><p class="cutoff-saved-meta">Shift: <?= htmlspecialchars((string)($existing['shift']??'08.00 - 16.00 WIB'),ENT_QUOTES,'UTF-8') ?> · LPM: <?= htmlspecialchars((string)($existing['lpm']??'Minggu ke-1'),ENT_QUOTES,'UTF-8') ?></p></section>
        <?php endif; ?>
        <section class="card cutoff-history-card">
            <header class="cutoff-history-head"><div><h2>Riwayat Cut Off Saya</h2><p>Riwayat 30 cut off harian terbaru milik akun Teller ini.</p></div><span><i class="ti ti-history"></i> <?= count($riwayatCutoff) ?> catatan</span></header>
            <div class="table-responsive"><table class="table table-hover align-middle mb-0 cutoff-history-table">
                <thead><tr><th>Tanggal</th><th class="text-end">Saldo Sistem</th><th class="text-end">Kas Fisik</th><th class="text-end">Selisih</th><th>Status</th><th>Detail</th></tr></thead>
                <tbody>
                <?php if (!$riwayatCutoff): ?><tr><td colspan="6" class="text-center text-secondary py-4">Belum ada riwayat cut off.</td></tr><?php endif; ?>
                <?php foreach ($riwayatCutoff as $historyRow):
                    $historySummary=json_decode((string)$historyRow['ringkasan_json'],true)?:[];
                    $historyCash=json_decode((string)$historyRow['rincian_uang_json'],true)?:[];
                    $historyItems=$historySummary['items']??[];
                    if (!$historyItems && is_array($historySummary)) $historyItems=$historySummary;
                    $historyStatus=(string)$historyRow['status'];
                    $historyModalData=[
                        'tanggal'=>cutoffHarianNamaTanggal((string)$historyRow['tanggal']),
                        'status'=>$historyStatus,
                        'teller'=>(string)($_SESSION['nama_lengkap']??'Teller'),
                        'shift'=>(string)($historyRow['shift']??''),
                        'lpm'=>(string)($historyRow['lpm']??''),
                        'saldoAwal'=>(float)$historyRow['saldo_awal'],
                        'totalMasuk'=>(float)$historyRow['total_masuk'],
                        'totalKeluar'=>(float)$historyRow['total_keluar'],
                        'saldoSistem'=>(float)$historyRow['saldo_seharusnya'],
                        'saldoFisik'=>(float)$historyRow['saldo_fisik'],
                        'selisih'=>(float)$historyRow['selisih'],
                        'transfer'=>(float)$historyRow['transfer_non_tunai'],
                        'items'=>array_values(array_filter(array_map(static function($item){
                            return is_array($item)&&array_key_exists('amount',$item)?['label'=>(string)($item['label']??'Transaksi'),'count'=>(int)($item['count']??0),'amount'=>(float)$item['amount']]:null;
                        },is_array($historyItems)?$historyItems:[]))),
                        'cash'=>$historyCash,
                        'catatan'=>(string)($historyRow['catatan']??''),
                        'alasan'=>(string)($historyRow['alasan_penolakan']??''),
                        'reviewer'=>(string)($historyRow['nama_admin']??''),
                        'reviewedAt'=>!empty($historyRow['diterima_at'])?date('d/m/Y H.i',strtotime((string)$historyRow['diterima_at'])).' WIB':'',
                    ];
                ?>
                    <tr>
                        <td><strong><?= htmlspecialchars(cutoffHarianNamaTanggal((string)$historyRow['tanggal']),ENT_QUOTES,'UTF-8') ?></strong><small><?= htmlspecialchars(date('H.i',strtotime((string)$historyRow['dikirim_at'])),ENT_QUOTES,'UTF-8') ?> WIB</small></td>
                        <td class="text-end"><?= formatRupiah((float)$historyRow['saldo_seharusnya']) ?></td>
                        <td class="text-end"><?= formatRupiah((float)$historyRow['saldo_fisik']) ?></td>
                        <td class="text-end <?= abs((float)$historyRow['selisih'])<0.01?'text-success':'text-danger' ?> fw-bold"><?= formatRupiah((float)$historyRow['selisih']) ?></td>
                        <td><span class="cutoff-history-status <?= $historyStatus==='diterima'?'is-approved':($historyStatus==='ditolak'?'is-rejected':'is-pending') ?>"><?= $historyStatus==='diterima'?'Disetujui':($historyStatus==='ditolak'?'Ditolak':'Menunggu') ?></span></td>
                        <td><button type="button" class="btn btn-sm cutoff-admin-detail-btn js-teller-history-detail" data-history="<?= htmlspecialchars(json_encode($historyModalData,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE),ENT_QUOTES,'UTF-8') ?>"><i class="ti ti-list-details"></i> Lihat</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
        <div class="modal fade cutoff-detail-modal" id="tellerCutoffHistoryModal" tabindex="-1" aria-labelledby="tellerCutoffHistoryTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable"><div class="modal-content">
                <div class="modal-header"><div><span class="cutoff-modal-kicker">DETAIL RIWAYAT CUT OFF</span><h2 class="modal-title" id="tellerCutoffHistoryTitle">Rincian Cut Off</h2><p id="tellerCutoffHistorySubtitle"></p></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
                <div class="modal-body">
                    <div class="cutoff-history-modal-status"><span id="tellerCutoffHistoryStatus" class="cutoff-history-status"></span><span id="tellerCutoffHistoryReview"></span></div>
                    <div class="cutoff-history-modal-stats">
                        <article><small>Total masuk</small><strong id="tellerCutoffHistoryTotalIn"></strong></article>
                        <article><small>Total keluar</small><strong id="tellerCutoffHistoryTotalOut"></strong></article>
                        <article><small>Saldo sistem</small><strong id="tellerCutoffHistorySystem"></strong></article>
                        <article><small>Kas fisik</small><strong id="tellerCutoffHistoryPhysical"></strong></article>
                    </div>
                    <div id="tellerCutoffHistoryMeta" class="cutoff-modal-meta"></div>
                    <div class="cutoff-history-modal-grid">
                        <section><h3>Ringkasan transaksi</h3><div id="tellerCutoffHistoryItems" class="cutoff-modal-list"></div></section>
                        <section><h3>Rincian uang fisik</h3><div id="tellerCutoffHistoryCash" class="cutoff-modal-cash"></div></section>
                    </div>
                    <section><h3>Perhitungan kas</h3><div id="tellerCutoffHistoryBalance" class="cutoff-modal-list"></div></section>
                    <div id="tellerCutoffHistoryNoteWrap" hidden><h3>Catatan Teller</h3><div id="tellerCutoffHistoryNote" class="cutoff-modal-note"></div></div>
                    <div id="tellerCutoffHistoryRejectWrap" hidden><h3>Alasan penolakan</h3><div id="tellerCutoffHistoryReject" class="cutoff-modal-note cutoff-modal-rejection"></div></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Tutup</button></div>
            </div></div>
        </div>    </div>
<?php include __DIR__.'/layout/shell_end.php'; ?>
<script>
(function(){
  var form=document.getElementById('cutoffForm'); if(!form)return;
  var inputs=Array.prototype.slice.call(form.querySelectorAll('.js-cutoff-lembar'));
  var coins=document.getElementById('uangKecil'); var opening=document.getElementById('saldoAwal'); var openingDisplay=document.getElementById('saldoAwalDisplay');
  var expected=document.getElementById('saldoSeharusnya'); var physical=document.getElementById('saldoFisik');
  var balance=document.getElementById('cutoffBalance'); var button=document.getElementById('btnKirimCutoff');
  var checks=Array.prototype.slice.call(form.querySelectorAll('input[name="checklist[]"]'));
  function rp(n){return 'Rp '+Math.round(Number(n)||0).toLocaleString('id-ID');}
  function syncOpening(){if(!openingDisplay||!opening)return;var digits=openingDisplay.value.replace(/\D/g,'');opening.value=digits;openingDisplay.value=digits?Number(digits).toLocaleString('id-ID'):'';sync();}
  function sync(){
    var total=0;
    inputs.forEach(function(input){var subtotal=(Number(input.dataset.denom||input.closest('.cutoff-row').querySelector('.js-subtotal').dataset.denom)||0)*(Number(input.value)||0);total+=subtotal;var out=input.closest('.cutoff-row').querySelector('.js-subtotal');if(out)out.textContent=rp(subtotal);});
    var coinAmount=Number(coins.value)||0;total+=coinAmount;var coinOut=document.getElementById('subtotalKecil');if(coinOut)coinOut.textContent=rp(coinAmount);
    var hasOpening=expected.dataset.opening!=='';
    var open=opening?Number(opening.value||0):Number(expected.dataset.opening||0);
    var due=open+Number(expected.dataset.delta||0);expected.textContent=hasOpening?rp(due):'Menunggu saldo awal Admin';physical.textContent=rp(total);
    var diff=Math.round((total-due)*100)/100;var ready=hasOpening&&Math.abs(diff)<0.01&&checks.every(function(c){return c.checked;})&&(!opening||opening.value!=='');
    if(!hasOpening){balance.textContent='Saldo awal belum ditetapkan Admin atau Cut Off sebelumnya belum disetujui.';balance.classList.add('is-unbalanced');balance.classList.remove('is-balanced');}
    else if(due<0){balance.textContent='SALDO SISTEM MINUS '+rp(Math.abs(due))+' - Catat sumber dana masuk yang nyata; jangan menambah angsuran fiktif.';balance.classList.add('is-unbalanced');balance.classList.remove('is-balanced');}
    else if(Math.abs(diff)<0.01){balance.textContent='SELISIH: Rp 0 · BALANCE ✓ · SIAP KIRIM';balance.classList.add('is-balanced');balance.classList.remove('is-unbalanced');}
    else{balance.textContent='SELISIH: '+rp(Math.abs(diff))+(diff>0?' · LEBIH':' · KURANG')+' · KAS BELUM BALANCE';balance.classList.add('is-unbalanced');balance.classList.remove('is-balanced');}
    button.disabled=!ready||due<0;
  }
  inputs.forEach(function(input){input.addEventListener('input',sync);});
  [coins,opening].filter(Boolean).forEach(function(input){input.addEventListener('input',sync);});
  if(openingDisplay)openingDisplay.addEventListener('input',syncOpening);
  checks.forEach(function(c){c.addEventListener('change',sync);});
  form.addEventListener('submit',function(e){sync();if(button.disabled){e.preventDefault();balance.scrollIntoView({behavior:'smooth',block:'center'});}});
  sync();
})();
</script>
<script>
(function(){
  var modal=document.getElementById('tellerCutoffHistoryModal');if(!modal)return;
  document.body.appendChild(modal);
  var instance=window.bootstrap&&window.bootstrap.Modal?window.bootstrap.Modal.getOrCreateInstance(modal,{backdrop:true,keyboard:true,focus:true}):null;
  var money=function(v){return 'Rp '+Math.round(Number(v)||0).toLocaleString('id-ID');};
  var set=function(id,value){var el=document.getElementById(id);if(el)el.textContent=String(value??'');};
  var add=function(parent,label,value){var r=document.createElement('div');r.className='cutoff-modal-row';var l=document.createElement('span');l.textContent=label;var v=document.createElement('strong');v.textContent=value;r.append(l,v);parent.append(r);};
  document.querySelectorAll('.js-teller-history-detail').forEach(function(button){button.addEventListener('click',function(){
    var d;try{d=JSON.parse(button.dataset.history||'{}')}catch(e){return;}
    set('tellerCutoffHistoryTitle','Rincian Cut Off · '+(d.tanggal||''));
    set('tellerCutoffHistorySubtitle',(d.teller||'Teller')+' · '+(d.shift||''));
    var status=d.status==='diterima'?'Disetujui Admin':(d.status==='ditolak'?'Ditolak Admin':'Menunggu persetujuan Admin');
    var statusEl=document.getElementById('tellerCutoffHistoryStatus');statusEl.className='cutoff-history-status '+(d.status==='diterima'?'is-approved':(d.status==='ditolak'?'is-rejected':'is-pending'));statusEl.textContent=status;
    set('tellerCutoffHistoryReview',d.reviewer?(d.status==='ditolak'?'Ditinjau oleh ':'Disetujui oleh ')+d.reviewer+(d.reviewedAt?' · '+d.reviewedAt:''):'');
    set('tellerCutoffHistoryTotalIn',money(d.totalMasuk));set('tellerCutoffHistoryTotalOut',money(d.totalKeluar));set('tellerCutoffHistorySystem',money(d.saldoSistem));set('tellerCutoffHistoryPhysical',money(d.saldoFisik));
    var meta=document.getElementById('tellerCutoffHistoryMeta');meta.replaceChildren();
    add(meta,'Tanggal Cut Off',d.tanggal||'-');add(meta,'Shift Teller',d.shift||'-');add(meta,'Periode LPM',d.lpm||'-');
    var items=document.getElementById('tellerCutoffHistoryItems');items.replaceChildren();
    var list=Array.isArray(d.items)?d.items:[];
    list.forEach(function(item){add(items,(item.label||'Transaksi')+' · '+(Number(item.count)||0)+' transaksi',money(item.amount));});
    if(!list.length){add(items,'Total masuk',money(d.totalMasuk));add(items,'Total keluar',money(d.totalKeluar));}
    var balance=document.getElementById('tellerCutoffHistoryBalance');balance.replaceChildren();
    add(balance,'Saldo awal kas',money(d.saldoAwal));add(balance,'Saldo seharusnya',money(d.saldoSistem));add(balance,'Kas fisik',money(d.saldoFisik));add(balance,'Selisih',money(d.selisih));add(balance,'Transfer non-tunai',money(d.transfer));
    var cash=document.getElementById('tellerCutoffHistoryCash');cash.replaceChildren();
    Object.entries(d.cash||{}).forEach(function(entry){var denom=entry[0],count=Number(entry[1])||0;var value=Number(denom)||0;var label=denom==='uang_kecil'?'Koin / uang kecil lainnya':'Rp '+value.toLocaleString('id-ID');var amount=denom==='uang_kecil'?count:value*count;add(cash,label+(denom==='uang_kecil'?'':' · '+count+(value<=2000?' lembar/keping':' lembar')),money(amount));});
    if(!cash.childElementCount)add(cash,'Rincian uang','Tidak tersedia');
    var note=(d.catatan||'').trim();document.getElementById('tellerCutoffHistoryNoteWrap').hidden=!note;set('tellerCutoffHistoryNote',note);
    var reason=(d.alasan||'').trim();document.getElementById('tellerCutoffHistoryRejectWrap').hidden=!reason;set('tellerCutoffHistoryReject',reason);
    if(instance)instance.show(button);
  });});
  modal.addEventListener('hidden.bs.modal',function(){
    if(document.querySelector('.modal.show'))return;
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
    document.querySelectorAll('.modal-backdrop').forEach(function(backdrop){backdrop.remove();});
  });
})();
</script>
</body>
</html>
