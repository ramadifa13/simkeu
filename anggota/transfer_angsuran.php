<?php
require_once __DIR__ . '/../includes/auth.php';
checkAnggota();
require_once __DIR__ . '/../includes/pembaruan_helper.php';

$stmt = $db->prepare('SELECT id, nama_lengkap, kode_anggota FROM anggota WHERE user_id = ?');
$stmt->execute([(int) $_SESSION['user_id']]);
$anggota = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$anggota) {
    http_response_code(404);
    exit('Data anggota tidak ditemukan.');
}

$profilKoperasi = $db->query('SELECT nama, qris_image FROM koperasi WHERE id = 1')->fetch(PDO::FETCH_ASSOC) ?: [];
$namaKoperasi = trim((string) ($profilKoperasi['nama'] ?? APP_NAME));
$qrisPath = trim((string) ($profilKoperasi['qris_image'] ?? ''));
$qrisUrl = '';
if ($qrisPath !== '' && is_file(__DIR__ . '/../uploads/logo/' . basename($qrisPath))) {
    $qrisUrl = '../uploads/logo/' . rawurlencode(basename($qrisPath));
} elseif (is_file(__DIR__ . '/../QRIS.jpeg')) {
    $qrisPath = 'QRIS.jpeg';
    $qrisUrl = '../QRIS.jpeg';
}
$rekeningTransfer = [
    ['kode' => 'BRI', 'nomor' => '055301059637506', 'atas_nama' => 'MOHAMMAD MAULANA FADLY'],
    ['kode' => 'BCA', 'nomor' => '6140843871', 'atas_nama' => 'MOHAMMAD MAULANA FADLY'],
    ['kode' => 'Mandiri', 'nomor' => '1410021519418', 'atas_nama' => 'MOHAMMAD MAULANA FADLY'],
    ['kode' => 'DANA', 'nomor' => '085247164688', 'atas_nama' => ''],
];

$pesan = (string) ($_SESSION['transfer_angsuran_success'] ?? '');
unset($_SESSION['transfer_angsuran_success']);
$ajukanTransfer = (string) ($_GET['ajukan'] ?? $_POST['ajukan'] ?? '') === '1'
    || (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
        && (int) ($_GET['pinjaman_id'] ?? 0) > 0
        && (int) ($_GET['angsuran_id'] ?? 0) > 0);
$pinjamanTerpilih = (int) ($_POST['pinjaman_id'] ?? $_GET['pinjaman_id'] ?? 0);
$angsuranTerpilih = (int) ($_POST['angsuran_id'] ?? $_GET['angsuran_id'] ?? 0);
$kanalTerpilih = strtoupper((string) ($_POST['metode_pembayaran'] ?? (!empty($qrisPath) ? 'QRIS' : 'BANK')));
$bankTerpilih = strtoupper((string) ($_POST['kanal_transfer'] ?? 'BRI'));
$nilaiJumlah = trim((string) ($_POST['jumlah'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $foto = null;
    $path = null;
    try {
        layananValidasiToken();
        $pid = (int) ($_POST['pinjaman_id'] ?? 0);
        $aid = (int) ($_POST['angsuran_id'] ?? 0);
        $metodePembayaran = strtoupper(trim((string) ($_POST['metode_pembayaran'] ?? '')));
        $kanal = $metodePembayaran === 'QRIS' ? 'QRIS' : strtoupper(trim((string) ($_POST['kanal_transfer'] ?? '')));
        $referensi = trim((string) ($_POST['referensi'] ?? ''));
        $raw = trim((string) ($_POST['jumlah'] ?? ''));
        $kanalValid = ['BRI', 'BCA', 'MANDIRI', 'DANA', 'QRIS'];
        if (!in_array($metodePembayaran, ['QRIS', 'BANK'], true) || !in_array($kanal, $kanalValid, true)) {
            throw new InvalidArgumentException('Pilih QRIS atau rekening tujuan transfer.');
        }
        if (($_POST['konfirmasi_penerima'] ?? '') !== '1') {
            throw new InvalidArgumentException('Konfirmasikan terlebih dahulu bahwa rekening penerima sudah sesuai.');
        }
        if ($kanal === 'QRIS' && $qrisUrl === '') {
            throw new RuntimeException('QRIS belum diunggah Admin. Silakan pilih transfer bank atau hubungi Admin.');
        }
        if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/D', $raw)) {
            throw new InvalidArgumentException('Nominal pembayaran tidak valid.');
        }
        $jumlah = (float) $raw;
        if ($jumlah <= 0) {
            throw new InvalidArgumentException('Nominal harus lebih dari nol.');
        }
        if (mb_strlen($referensi) > 120) {
            throw new InvalidArgumentException('Nomor referensi transfer maksimal 120 karakter.');
        }
        $foto = validasiFotoUpload('bukti', 'Bukti transfer', null, true);
        if ($foto) {
            $path = layananSimpanFoto($foto, 'pembayaran');
        }

        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->beginTransaction();
        $stmtPinjaman = $db->prepare("SELECT id, anggota_id FROM pinjaman WHERE id = ? AND anggota_id = ? AND status IN ('aktif', 'macet') FOR UPDATE");
        $stmtPinjaman->execute([$pid, $anggota['id']]);
        if (!$stmtPinjaman->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('Pinjaman tidak ditemukan atau bukan milik Anda.');
        }

        $stmtTotal = $db->prepare("SELECT COALESCE(SUM(GREATEST(0, jumlah_angsuran - jumlah_terbayar)), 0) FROM angsuran WHERE pinjaman_id = ? AND status <> 'lunas'");
        $stmtTotal->execute([$pid]);
        $outstanding = (float) $stmtTotal->fetchColumn();
        $stmtPending = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) FROM pembayaran_angsuran WHERE pinjaman_id = ? AND status = 'menunggu'");
        $stmtPending->execute([$pid]);
        $menunggu = (float) $stmtPending->fetchColumn();
        if ($jumlah > $outstanding - $menunggu + 0.005) {
            throw new RuntimeException('Nominal melebihi tagihan belum lunas setelah memperhitungkan transfer yang sedang diverifikasi.');
        }

        $stmtCicilan = $db->prepare("SELECT id, angsuran_ke, jumlah_angsuran, jumlah_terbayar FROM angsuran WHERE pinjaman_id = ? AND status <> 'lunas' ORDER BY tanggal_jatuh_tempo, angsuran_ke");
        $stmtCicilan->execute([$pid]);
        $saldoPerCicilan = [];
        foreach ($stmtCicilan->fetchAll(PDO::FETCH_ASSOC) as $cicilan) {
            $saldoPerCicilan[] = [
                'id' => (int) $cicilan['id'],
                'ke' => (int) $cicilan['angsuran_ke'],
                'saldo' => max(0.0, (float) $cicilan['jumlah_angsuran'] - (float) $cicilan['jumlah_terbayar']),
            ];
        }
        $sisaMenunggu = $menunggu;
        foreach ($saldoPerCicilan as &$cicilan) {
            $alokasi = min($cicilan['saldo'], $sisaMenunggu);
            $cicilan['saldo'] -= $alokasi;
            $sisaMenunggu -= $alokasi;
            if ($sisaMenunggu <= 0.005) {
                break;
            }
        }
        unset($cicilan);
        $cicilanTertuaTersedia = null;
        foreach ($saldoPerCicilan as $cicilan) {
            if ($cicilan['saldo'] > 0.005) {
                $cicilanTertuaTersedia = $cicilan;
                break;
            }
        }
        if (!$cicilanTertuaTersedia) {
            throw new RuntimeException('Tidak ada angsuran yang dapat diajukan. Periksa transfer yang masih menunggu verifikasi.');
        }
        if ($aid > 0 && $aid !== $cicilanTertuaTersedia['id']) {
            throw new RuntimeException('Pembayaran diproses berurutan. Angsuran ke-' . $cicilanTertuaTersedia['ke'] . ' harus diselesaikan lebih dahulu.');
        }
        $nominalWajib = 0.0;
        $sisaPengajuan = $jumlah;
        $nominalWajib = $cicilanTertuaTersedia['saldo'];
        if ($aid > 0 && abs($jumlah - $nominalWajib) > 0.005) {
            throw new RuntimeException('Nominal harus sesuai sisa tagihan angsuran ke-' . $cicilanTertuaTersedia['ke'] . ', yaitu ' . formatRupiah($nominalWajib) . '.');
        }
        if ($aid === 0) {
            $nominalWajib = 0.0;
            foreach ($saldoPerCicilan as $cicilan) {
                if ($cicilan['saldo'] <= 0.005) {
                    continue;
                }
                $nominalWajib += $cicilan['saldo'];
                $sisaPengajuan -= $cicilan['saldo'];
                if ($sisaPengajuan <= 0.005) {
                    break;
                }
            }
        }
        if ($aid > 0 ? abs($jumlah - $nominalWajib) > 0.005 : ($sisaPengajuan > 0.005 || abs($jumlah - $nominalWajib) > 0.005)) {
            throw new RuntimeException('Nominal transfer harus pas sebesar ' . formatRupiah($cicilanTertuaTersedia['saldo']) . ' untuk angsuran tertua berikutnya.');
        }

        $referensiTersimpan = $kanal . ($referensi !== '' ? ' | ' . $referensi : '');
        $idempotencyMaterial = $referensi !== ''
            ? strtolower($referensiTersimpan)
            : $pid . '|' . number_format($jumlah, 2, '.', '') . '|' . bin2hex(random_bytes(16));
        $idempotency = hash('sha256', (int) $_SESSION['user_id'] . '|' . $idempotencyMaterial);
        $stmtInsert = $db->prepare("INSERT INTO pembayaran_angsuran(kode_pembayaran, anggota_id, pinjaman_id, jumlah, metode, status, jenis, referensi, bukti, idempotency_key, user_id) VALUES(?, ?, ?, ?, 'transfer', 'menunggu', 'anggota', ?, ?, ?, ?)");
        $stmtInsert->execute([
            'TF-' . date('ymdHis') . '-' . strtoupper(bin2hex(random_bytes(3))),
            $anggota['id'], $pid, $jumlah, $referensiTersimpan, $path, $idempotency, (int) $_SESSION['user_id'],
        ]);
        $db->commit();
        $pinjamanTerpilih = $pid;
        $_SESSION['transfer_angsuran_success'] = 'Bukti transfer terkirim. Status pembayaran menunggu verifikasi Teller/Admin.';
        header('Location: transfer_angsuran.php');
        exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($path) {
            hapusFotoUpload($path);
        }
        $pesan = $e->getMessage();
    }
}

$stmtPinjaman = $db->prepare("SELECT p.id, p.kode_pinjaman, p.status,
        (SELECT a1.angsuran_ke FROM angsuran a1 WHERE a1.pinjaman_id = p.id AND a1.status <> 'lunas' AND a1.jumlah_terbayar < a1.jumlah_angsuran - 0.005 ORDER BY a1.tanggal_jatuh_tempo, a1.angsuran_ke LIMIT 1) AS cicilan_berikutnya,
        (SELECT GREATEST(0, a1.jumlah_angsuran - a1.jumlah_terbayar) FROM angsuran a1 WHERE a1.pinjaman_id = p.id AND a1.status <> 'lunas' AND a1.jumlah_terbayar < a1.jumlah_angsuran - 0.005 ORDER BY a1.tanggal_jatuh_tempo, a1.angsuran_ke LIMIT 1) AS nominal_berikutnya,
        (SELECT a1.tanggal_jatuh_tempo FROM angsuran a1 WHERE a1.pinjaman_id = p.id AND a1.status <> 'lunas' AND a1.jumlah_terbayar < a1.jumlah_angsuran - 0.005 ORDER BY a1.tanggal_jatuh_tempo, a1.angsuran_ke LIMIT 1) AS jatuh_tempo_berikutnya
    FROM pinjaman p WHERE p.anggota_id = ? AND p.status IN ('aktif', 'macet')
      AND EXISTS (SELECT 1 FROM angsuran ax WHERE ax.pinjaman_id = p.id AND ax.status <> 'lunas')
    ORDER BY p.tanggal_pencairan DESC, p.id DESC");
$stmtPinjaman->execute([$anggota['id']]);
$pinjaman = $stmtPinjaman->fetchAll(PDO::FETCH_ASSOC);
$stmtRiwayat = $db->prepare("SELECT b.id, b.kode_pembayaran, b.pinjaman_id, p.kode_pinjaman, b.jumlah, b.referensi, b.status, b.dibuat_pada, b.catatan,
        COALESCE(b.sisa_pokok_setelah, p.sisa_pokok) AS sisa_pokok,
        (SELECT GROUP_CONCAT(CONCAT('ke-', a.angsuran_ke) ORDER BY a.angsuran_ke SEPARATOR ', ') FROM pembayaran_angsuran_alokasi pa JOIN angsuran a ON a.id = pa.angsuran_id WHERE pa.pembayaran_id = b.id) AS cicilan
    FROM pembayaran_angsuran b JOIN pinjaman p ON p.id = b.pinjaman_id
    WHERE b.anggota_id = ? AND b.jenis = 'anggota' ORDER BY b.id DESC LIMIT 30");
$stmtRiwayat->execute([$anggota['id']]);
$riwayat = $stmtRiwayat->fetchAll(PDO::FETCH_ASSOC);
$pinjamanDipilih = null;
foreach ($pinjaman as $itemPinjaman) {
    if ((int) $itemPinjaman['id'] === $pinjamanTerpilih) {
        $pinjamanDipilih = $itemPinjaman;
        break;
    }
}
if (!$pinjamanDipilih && count($pinjaman) === 1) {
    $pinjamanDipilih = $pinjaman[0];
    $pinjamanTerpilih = (int) $pinjamanDipilih['id'];
}
$angsuranBayar = null;
$angsuranBayarLayak = false;
$adaTransferMenunggu = false;
if ($pinjamanDipilih) {
    $stmtJadwal = $db->prepare("SELECT id, angsuran_ke, jumlah_angsuran, jumlah_terbayar, denda, tanggal_jatuh_tempo FROM angsuran WHERE pinjaman_id = ? AND status <> 'lunas' ORDER BY tanggal_jatuh_tempo, angsuran_ke");
    $stmtJadwal->execute([(int) $pinjamanDipilih['id']]);
    $jadwalTerbuka = $stmtJadwal->fetchAll(PDO::FETCH_ASSOC);
    $stmtMenunggu = $db->prepare("SELECT COALESCE(SUM(jumlah), 0) FROM pembayaran_angsuran WHERE pinjaman_id = ? AND status = 'menunggu'");
    $stmtMenunggu->execute([(int) $pinjamanDipilih['id']]);
    $saldoMenunggu = (float) $stmtMenunggu->fetchColumn();
    $adaTransferMenunggu = $saldoMenunggu > 0.005;
    $angsuranTertuaLayak = null;
    foreach ($jadwalTerbuka as &$barisJadwal) {
        $barisJadwal['sisa_tagihan'] = max(0.0, (float) $barisJadwal['jumlah_angsuran'] - (float) $barisJadwal['jumlah_terbayar']);
        $alokasiMenunggu = min($barisJadwal['sisa_tagihan'], $saldoMenunggu);
        $barisJadwal['sisa_tagihan'] -= $alokasiMenunggu;
        $saldoMenunggu -= $alokasiMenunggu;
        if ($barisJadwal['sisa_tagihan'] > 0.005 && !$angsuranTertuaLayak) {
            $angsuranTertuaLayak = $barisJadwal;
        }
        if ($angsuranTerpilih > 0 && (int) $barisJadwal['id'] === $angsuranTerpilih) {
            $angsuranBayar = $barisJadwal;
        }
    }
    unset($barisJadwal);
    if (!$angsuranBayar && $angsuranTerpilih > 0) {
        $pesan = 'Angsuran yang dipilih tidak ditemukan, sudah lunas, atau bukan milik pinjaman ini.';
    }
    if (!$angsuranBayar) {
        $angsuranBayar = $angsuranTertuaLayak;
        $angsuranTerpilih = (int) ($angsuranBayar['id'] ?? 0);
    }
    $angsuranBayarLayak = $angsuranBayar && $angsuranTertuaLayak
        && (int) $angsuranBayar['id'] === (int) $angsuranTertuaLayak['id'];
}
$tanggalJatuhTempo = !empty($angsuranBayar['tanggal_jatuh_tempo'])
    ? formatTanggalUi($angsuranBayar['tanggal_jatuh_tempo'])
    : '—';
$nominalTagihan = (float) ($angsuranBayar['sisa_tagihan'] ?? 0);
$namaAnggota = htmlspecialchars((string) $anggota['nama_lengkap'], ENT_QUOTES, 'UTF-8');
$kodeAnggota = htmlspecialchars((string) $anggota['kode_anggota'], ENT_QUOTES, 'UTF-8');
$nomorAngsuran = $ajukanTransfer ? (int) ($angsuranBayar['angsuran_ke'] ?? 0) : 0;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembayaran Angsuran - <?= htmlspecialchars($namaKoperasi, ENT_QUOTES, 'UTF-8') ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/../includes/layout/assets.php'; ?>
    <style>
        .pay-page{--pay-green:#084229;--pay-gold:#f0d51b;--pay-ink:#17221e;--pay-muted:#6d7772;max-width:940px;margin:0 auto 34px;color:var(--pay-ink)}
        .pay-shell{overflow:hidden;background:#fff;border:1px solid #d9e1dd;border-radius:24px;box-shadow:0 18px 50px #123a2812}
        .pay-head{background:var(--pay-green);padding:22px 26px;color:#fff}.pay-head h1{font-size:clamp(1.25rem,3vw,1.65rem);font-weight:800;letter-spacing:.02em;margin:0}.pay-brand{color:var(--pay-gold);font-weight:700;margin:5px 0}.pay-context{color:#e3eee8;margin:0}
        .pay-body{padding:24px;display:grid;gap:18px}.pay-summary{background:#fff4b6;border:1px solid #f2df75;border-radius:16px;padding:17px 20px}.pay-summary-label{display:block;color:#474128;font-size:.9rem}.pay-amount{display:block;font-size:clamp(1.65rem,5vw,2rem);line-height:1.2;font-weight:850;margin:4px 0}.pay-summary-meta{color:#6d6751;font-size:.9rem;display:flex;flex-wrap:wrap;gap:7px 14px}
        .pay-label{font-weight:800;text-transform:uppercase;letter-spacing:.035em;margin:0 0 10px}.pay-choice{display:block;position:relative;border:1px solid #cbd5d0;border-radius:18px;padding:16px;background:#fff;cursor:pointer;transition:border-color .15s,box-shadow .15s,background .15s}.pay-choice:has(input:checked){border:2px solid var(--pay-green);background:#f0f7f2;box-shadow:0 0 0 3px #08422912}.pay-choice input{accent-color:var(--pay-green);width:18px;height:18px;margin:3px 10px 0 0;flex:0 0 auto}.pay-choice-top{display:flex;align-items:flex-start;gap:2px}.pay-choice-title{font-size:1rem;font-weight:800}.pay-choice-sub{display:block;color:var(--pay-muted);font-size:.86rem;margin-top:2px}.pay-fast{margin-left:auto;color:var(--pay-green);font-size:.72rem;font-weight:800;white-space:nowrap}
        .pay-qris-shell{display:block}.pay-qris{display:flex;justify-content:center;padding:15px 0 0;overflow:auto;max-height:480px;border-radius:12px;overscroll-behavior:contain}.pay-qris img{width:min(300px,100%);max-height:none;object-fit:contain;border:1px solid #dce4df;border-radius:12px;background:#fff;transform-origin:center;transition:width .18s ease}.pay-qris-controls{display:flex;justify-content:center;align-items:center;gap:8px;margin-top:12px;flex-wrap:wrap}.pay-qris-zoom{width:40px;height:40px;border:1px solid #cbd9d0;border-radius:10px;background:#fff;color:var(--pay-green);font-size:1.15rem;font-weight:800}.pay-qris-zoom:hover{background:#e9f2ec}.pay-qris-level{min-width:48px;text-align:center;color:var(--pay-muted);font-size:.85rem;font-variant-numeric:tabular-nums}.pay-no-qris{margin:14px 0 0;color:#8a5a00;font-size:.9rem}
        .pay-accounts{display:grid;gap:8px;margin-top:14px}.pay-account{display:flex;align-items:center;gap:12px;background:#f0f3f7;border-radius:12px;padding:11px 13px}.pay-account-name{min-width:76px;color:var(--pay-green);font-weight:800}.pay-account-value{font-weight:750;overflow-wrap:anywhere}.pay-account-owner{display:block;color:var(--pay-muted);font-size:.78rem;font-weight:500}.pay-copy{margin-left:auto;border:0;background:transparent;color:var(--pay-green);font-size:.75rem;font-weight:800;white-space:nowrap}.pay-instructions{background:#fff4b6;border-radius:14px;padding:14px 17px}.pay-instructions strong{display:block}.pay-instructions span{font-size:.88rem;color:#6d6751}.pay-field{display:grid;gap:7px}.pay-field label{font-weight:700}.pay-field .form-control,.pay-field .form-select{min-height:46px;border-color:#d4dfd8;border-radius:11px}.pay-upload{display:grid;place-items:center;border:1px solid var(--pay-green);border-radius:13px;padding:13px;background:#fff;color:var(--pay-green);font-weight:800}.pay-submit{width:100%;min-height:56px;background:var(--pay-green);border:0;border-radius:13px;color:#fff;font-weight:850;letter-spacing:.025em}.pay-submit:hover{background:#0a5636;color:#fff}.pay-footnote{text-align:center;color:var(--pay-muted);font-size:.82rem;margin-top:-12px}.pay-history{overflow:hidden;border:1px solid #e0e7e3;border-radius:18px}.pay-history .card-header{background:#fff;font-weight:800;padding:15px 18px}.pay-history table{min-width:900px}.pay-status{display:inline-flex;padding:5px 10px;border-radius:30px;background:#fff3c2;color:#6b5600;font-size:.78rem;font-weight:750}.pay-status.ok{background:#e0f3e7;color:#17613e}.pay-status.no{background:#fbe5e5;color:#9a2f2f}
        .pay-bank-notice{display:flex;align-items:flex-start;gap:10px;margin-top:14px;padding:12px 14px;border:1px solid #edd77d;border-radius:12px;background:#fff8d9;color:#514719;font-size:.88rem;line-height:1.5;white-space:normal;overflow-wrap:anywhere}.pay-bank-notice>i{flex:0 0 auto;margin-top:2px;color:#8b6d00;font-size:1.1rem}.pay-bank-notice strong{color:#3d3510}
        #panelQris[hidden],#bankSelectWrap[hidden],.pay-accounts[hidden],.pay-account[hidden]{display:none!important}
        .pay-page{width:min(calc(100% - 1.25rem),940px);max-width:none;margin-inline:auto}
        .pay-head{position:relative;isolation:isolate;overflow:hidden;background:linear-gradient(120deg,#063b27,var(--pay-green) 65%,#0b6240)}
        .pay-head::after{content:"";position:absolute;z-index:-1;width:210px;height:210px;right:-70px;top:-115px;border:1px solid #ffffff38;border-radius:50%;box-shadow:0 0 0 25px #ffffff0c,0 0 0 52px #ffffff08}
        .pay-summary{border-left:5px solid #e0c515;background:linear-gradient(110deg,#fff5bd,#fff9dc)}
        .pay-amount-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.pay-copy-amount{display:inline-flex;align-items:center;gap:6px;border:1px solid #bcae54;border-radius:9px;padding:7px 10px;background:#fffdf2;color:#514719;font-size:.78rem;font-weight:800}.pay-copy-amount:hover{background:#fff;color:#312a0e}
        .pay-summary-meta span{display:inline-flex;align-items:center;gap:5px}
        .pay-choice:hover{border-color:#6e9982;box-shadow:0 7px 20px #08422912}
        .pay-choice:focus-within{outline:3px solid #16845638;outline-offset:2px}
        .pay-qris img{box-shadow:0 8px 24px #123a2810}
        .pay-account{min-width:0;transition:background .15s ease}.pay-account-value{user-select:all;-webkit-user-select:all}
        .pay-account:hover{background:#e7eee9}
        .pay-copy{border-radius:8px;padding:7px 9px}
        .pay-copy:hover{background:#dfe9e2}
        .pay-submit{box-shadow:0 8px 18px #08422924;transition:transform .15s ease,background .15s ease,box-shadow .15s ease}
        .pay-submit:not(:disabled):hover{transform:translateY(-1px);box-shadow:0 12px 22px #08422930}
        .pay-submit:disabled{opacity:.55;cursor:not-allowed;box-shadow:none}
        .pay-history .table-responsive{overscroll-behavior-inline:contain;-webkit-overflow-scrolling:touch}
        .pay-history th{white-space:nowrap;color:#53645b;font-size:.76rem;text-transform:uppercase;letter-spacing:.035em}
        .pay-confirm{display:flex;align-items:flex-start;gap:11px;padding:14px 16px;border:1px solid #cbd9d0;border-radius:13px;background:#f7faf8;line-height:1.5}.pay-confirm input{width:19px;height:19px;flex:0 0 auto;margin-top:2px;accent-color:var(--pay-green)}.pay-confirm strong{display:block;color:var(--pay-green)}.pay-confirm span{color:#55625b;font-size:.9rem}
        .pay-preview{padding:14px;border:1px solid #cbd9d0;border-radius:14px;background:#f7faf8}.pay-preview[hidden]{display:none}.pay-preview-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px}.pay-preview img{display:block;max-width:100%;max-height:340px;margin:12px auto 0;object-fit:contain;border-radius:10px;background:#fff}.pay-preview-meta{color:var(--pay-muted);font-size:.85rem;overflow-wrap:anywhere}.pay-preview-error{color:#9a2f2f}.pay-status-wrap{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}.pay-info-button{display:inline-grid;place-items:center;width:27px;height:27px;padding:0;border:1px solid #d7e3db;border-radius:50%;background:#f5f8f6;color:var(--pay-green)}.pay-info-button:hover{background:#e8f1eb}.pay-history-date{white-space:nowrap}.pay-note-short{display:inline-block;max-width:130px;overflow:hidden;text-overflow:ellipsis;vertical-align:middle;white-space:nowrap}
        @media(max-width:600px){.pay-page{width:calc(100% - .75rem);margin-bottom:20px}.pay-body{padding:16px}.pay-head{padding:19px}.pay-shell{border-radius:18px}.pay-account{gap:8px;padding:10px}.pay-account-name{min-width:58px}.pay-account-value{font-size:.9rem}.pay-copy{padding:6px}.pay-qris img{max-height:none}.pay-choice{padding:13px}.pay-context{font-size:.9rem}.pay-summary{padding:15px}.pay-footnote{line-height:1.5}}
        @media(prefers-reduced-motion:reduce){.pay-choice,.pay-account,.pay-submit{transition:none}}
    </style>
</head>
<body>
<?php include __DIR__ . '/../includes/layout/shell_start.php'; ?>
<main class="ui-tx-page pay-page">
    <div class="pay-shell">
        <header class="pay-head">
            <h1>PEMBAYARAN ANGSURAN</h1>
            <p class="pay-brand mb-1"><?= htmlspecialchars($namaKoperasi, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="pay-context"><?= $namaAnggota ?> · No. <?= $kodeAnggota ?><?= $nomorAngsuran ? ' · Angsuran Ke-' . $nomorAngsuran : '' ?></p>
        </header>
        <div class="pay-body">
            <?php if ($pesan !== ''): ?>
                <div class="alert <?= str_contains($pesan, 'terkirim') ? 'alert-success' : 'alert-danger' ?> mb-0" role="status"><?= htmlspecialchars($pesan, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if (!$ajukanTransfer): ?>
                <div class="alert alert-info mb-0">Riwayat transfer ditampilkan di bawah. Untuk mengajukan pembayaran baru, pilih angsuran lalu klik <strong>Transfer</strong> dari menu Pinjaman Saya.</div>
            <?php elseif (!$pinjamanDipilih || !$angsuranBayar): ?>
                <div class="alert alert-warning mb-0"><?= $pinjamanDipilih ? 'Tidak ada angsuran yang dapat dibayar saat ini. Periksa transfer yang masih menunggu verifikasi.' : 'Pilih pinjaman aktif yang memiliki angsuran belum lunas.' ?></div>
            <?php elseif ($adaTransferMenunggu): ?>
                <div class="alert alert-warning mb-0">Bukti transfer untuk pinjaman ini sedang diverifikasi. Pengajuan baru tersedia setelah Teller/Admin memberikan keputusan. Pantau statusnya pada Riwayat Transfer di bawah.</div>
            <?php else: ?>
            <section class="pay-summary" aria-label="Ringkasan tagihan">
                <span class="pay-summary-label">Tagihan angsuran berikutnya</span>
                <div class="pay-amount-row"><strong class="pay-amount" id="nominalTagihanText" data-amount="<?= number_format($nominalTagihan, 0, '.', '') ?>">Rp <?= number_format($nominalTagihan, 0, ',', '.') ?></strong><button type="button" class="pay-copy-amount" id="salinNominal" data-copy="<?= number_format($nominalTagihan, 0, '.', '') ?>"><i class="ti ti-copy" aria-hidden="true"></i><span>Salin nominal</span></button></div>
                <div class="pay-summary-meta"><span>Pinjaman: <?= htmlspecialchars($pinjamanDipilih['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?></span><span>Angsuran ke-<?= $nomorAngsuran ?></span><span>Jatuh tempo: <?= htmlspecialchars($tanggalJatuhTempo, ENT_QUOTES, 'UTF-8') ?></span><span>Denda tercatat: <?= formatRupiah($angsuranBayar['denda'] ?? 0) ?><?php if ((float) ($angsuranBayar['denda'] ?? 0) > 0): ?> · dibayar terpisah kepada petugas<?php endif; ?></span></div>
            </section>
            <?php if (!$angsuranBayarLayak): ?>
                <div class="alert alert-warning mb-0">Pembayaran mengikuti urutan angsuran tertua. Selesaikan lebih dahulu angsuran sebelumnya atau tunggu verifikasi transfer yang masih diproses.</div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data" class="d-grid gap-3" id="formBayarTransfer">
                <?= layananToken() ?>
                <input type="hidden" name="ajukan" value="1">
                <input type="hidden" name="pinjaman_id" value="<?= (int) $pinjamanDipilih['id'] ?>">
                <input type="hidden" name="angsuran_id" value="<?= (int) ($angsuranBayar['id'] ?? 0) ?>">
                <input type="hidden" name="jumlah" value="<?= htmlspecialchars((string) round($nominalTagihan), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="kanal_transfer" id="kanalTransfer" value="<?= htmlspecialchars($kanalTerpilih === 'QRIS' ? $bankTerpilih : ($bankTerpilih ?: 'BRI'), ENT_QUOTES, 'UTF-8') ?>">
                <fieldset class="border-0 p-0 m-0">
                    <legend class="pay-label">Pilih metode pembayaran</legend>
                        <div class="pay-choice mb-3" id="qrisChoiceCard">
                        <span class="pay-choice-top"><input id="metodeQris" type="radio" name="metode_pembayaran" value="QRIS" <?= $kanalTerpilih === 'QRIS' ? 'checked' : '' ?> <?= $qrisUrl === '' ? 'disabled' : '' ?>><span><span class="pay-choice-title">QRIS · Scan &amp; Bayar</span><span class="pay-choice-sub">GoPay · DANA · OVO · m-Banking</span></span><span class="pay-fast">PRAKTIS</span></span>
                        <?php if ($qrisUrl !== ''): ?>
                            <span class="pay-qris-shell" id="panelQris"><span class="pay-qris"><img id="qrisImage" src="<?= htmlspecialchars($qrisUrl, ENT_QUOTES, 'UTF-8') ?>" alt="QRIS resmi <?= htmlspecialchars($namaKoperasi, ENT_QUOTES, 'UTF-8') ?>"></span>
                            <span class="pay-qris-controls" aria-label="Kontrol gambar QRIS"><button type="button" class="pay-qris-zoom" id="qrisZoomOut" aria-label="Perkecil QRIS" title="Perkecil">−</button><span class="pay-qris-level" id="qrisZoomLevel" aria-live="polite">100%</span><button type="button" class="pay-qris-zoom" id="qrisZoomIn" aria-label="Perbesar QRIS" title="Perbesar">+</button><button type="button" class="btn btn-sm btn-outline-success" id="qrisZoomReset">Atur ulang</button><a class="btn btn-sm btn-success" href="<?= htmlspecialchars($qrisUrl, ENT_QUOTES, 'UTF-8') ?>" download="QRIS-<?= htmlspecialchars(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $namaKoperasi), ENT_QUOTES, 'UTF-8') ?>.jpeg"><i class="ti ti-download me-1" aria-hidden="true"></i>Unduh QRIS</a></span></span>
                        <?php else: ?>
                            <span class="pay-no-qris">QRIS belum tersedia. Admin dapat mengunggahnya melalui pengaturan koperasi.</span>
                        <?php endif; ?>
                    </div>
                    <div class="pay-choice" id="bankChoiceCard">
                        <span class="pay-choice-top"><input id="metodeBank" type="radio" name="metode_pembayaran" value="BANK" <?= $kanalTerpilih !== 'QRIS' ? 'checked' : '' ?>><span><span class="pay-choice-title">Transfer bank / e-wallet</span><span class="pay-choice-sub">Pilih rekening tujuan di bawah, lalu salin nomornya.</span></span></span>
                        <span class="d-block mt-3" id="bankSelectWrap"><label class="form-label fw-semibold" for="pilihBank">Rekening tujuan</label><select class="form-select" id="pilihBank"><?php foreach ($rekeningTransfer as $rekening): ?><option value="<?= htmlspecialchars(strtoupper($rekening['kode']), ENT_QUOTES, 'UTF-8') ?>" <?= $bankTerpilih === strtoupper($rekening['kode']) ? 'selected' : '' ?>><?= htmlspecialchars($rekening['kode'] . ' · ' . $rekening['nomor'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></span>
                        <span class="pay-accounts">
                            <?php foreach ($rekeningTransfer as $rekening): ?>
                            <span class="pay-account" data-bank-row="<?= htmlspecialchars(strtoupper($rekening['kode']), ENT_QUOTES, 'UTF-8') ?>"><span class="pay-account-name"><?= htmlspecialchars($rekening['kode'], ENT_QUOTES, 'UTF-8') ?></span><span class="pay-account-value"><?= htmlspecialchars($rekening['nomor'], ENT_QUOTES, 'UTF-8') ?><?php if ($rekening['atas_nama'] !== ''): ?><span class="pay-account-owner">a.n. <?= htmlspecialchars($rekening['atas_nama'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></span><button type="button" class="pay-copy" data-copy="<?= htmlspecialchars($rekening['nomor'], ENT_QUOTES, 'UTF-8') ?>" data-bank="<?= htmlspecialchars(strtoupper($rekening['kode']), ENT_QUOTES, 'UTF-8') ?>">SALIN</button></span>
                            <?php endforeach; ?>
                        </span>
                        <div class="pay-bank-notice" role="note"><i class="ti ti-info-circle" aria-hidden="true"></i><span><strong>Pemberitahuan:</strong> Untuk sementara, transfer melalui rekening bank/e-wallet ini diarahkan ke rekening pengurus koperasi. Pastikan penerima sesuai dan konfirmasikan kepada Admin jika ragu. Simpan bukti untuk verifikasi.</span></div>
                    </div>
                </fieldset>

                <div class="pay-instructions"><strong>PENTING: Setelah transfer, unggah bukti di bawah.</strong><span>Pastikan nama, nominal, dan tanggal transfer terlihat utuh. Transfer harus sesuai nominal tagihan.</span></div>
                <div class="pay-field"><label for="referensiTransfer">Nomor referensi transfer <span class="text-muted fw-normal">(opsional)</span></label><input id="referensiTransfer" name="referensi" class="form-control" maxlength="120" placeholder="Boleh dikosongkan jika tidak tersedia" value="<?= htmlspecialchars((string) ($_POST['referensi'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"><small class="text-muted">Referensi membantu Teller mencocokkan transaksi dengan bukti transfer.</small></div>
                <div class="pay-field"><label for="buktiTransfer" class="pay-upload"><i class="ti ti-upload me-2" aria-hidden="true"></i>UPLOAD BUKTI TRANSFER (Foto / Screenshot)</label><input id="buktiTransfer" name="bukti" type="file" accept="image/jpeg,image/png,image/webp" class="form-control" required><small class="text-muted">Format JPG, PNG, atau WebP. Pastikan nama penerima, nominal, dan tanggal transfer terlihat utuh.</small><div class="pay-preview" id="buktiPreview" hidden><div class="pay-preview-head"><div><strong>Pratinjau bukti</strong><div class="pay-preview-meta" id="buktiPreviewMeta"></div></div><button type="button" class="btn btn-sm btn-outline-secondary" id="hapusBukti">Ganti foto</button></div><div class="pay-preview-error small mt-2" id="buktiPreviewError" role="alert"></div><img id="buktiPreviewImage" alt="Pratinjau bukti transfer yang dipilih" hidden></div></div>
                <label class="pay-confirm" for="konfirmasiPenerima"><input id="konfirmasiPenerima" name="konfirmasi_penerima" type="checkbox" value="1" required><span><strong>Konfirmasi rekening penerima</strong><span id="konfirmasiPenerimaText">Saya sudah memeriksa tujuan pembayaran yang dipilih dan akan menyimpan bukti transfer untuk verifikasi Admin.</span></span></label>
                <button class="btn pay-submit" type="submit" <?= !$angsuranBayarLayak || $nominalTagihan <= 0 ? 'disabled' : '' ?>><i class="ti ti-check me-2" aria-hidden="true"></i>KONFIRMASI PEMBAYARAN</button>
                <p class="pay-footnote">Admin memverifikasi maksimal 1x24 jam kerja. Status dan sisa pinjaman diperbarui setelah disetujui.</p>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <section class="card pay-history mt-4">
        <div class="card-header">Riwayat transfer</div>
        <div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Kode</th><th>Pinjaman</th><th>Angsuran</th><th>Nominal</th><th>Sisa pokok</th><th>Referensi</th><th>Status</th><th>Waktu</th><th>Catatan</th><th>Kwitansi</th></tr></thead><tbody>
        <?php foreach ($riwayat as $itemRiwayat): ?>
            <?php
                $statusText = $itemRiwayat['status'] === 'menunggu' ? 'Verifikasi / Pengecekan' : ($itemRiwayat['status'] === 'diterima' ? 'Pembayaran diterima' : 'Transfer tidak diterima');
                $detailStatus = $itemRiwayat['status'] === 'menunggu'
                    ? 'Bukti sedang diperiksa Teller. Angsuran dan sisa pinjaman belum berubah.'
                    : ($itemRiwayat['status'] === 'ditolak'
                        ? 'Transfer belum diterima. Catatan Teller: ' . (trim((string) ($itemRiwayat['catatan'] ?? '')) ?: 'Silakan hubungi Teller untuk informasi lebih lanjut.') . ' Angsuran belum dibayar dan sisa pinjaman belum berubah.'
                        : 'Pembayaran transfer telah disetujui Teller dan dicatat ke angsuran.');
            ?>
            <tr><td class="fw-semibold"><?= htmlspecialchars($itemRiwayat['kode_pembayaran'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($itemRiwayat['kode_pinjaman'], ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars($itemRiwayat['cicilan'] ?? 'Menunggu verifikasi', ENT_QUOTES, 'UTF-8') ?></td><td><?= formatRupiah($itemRiwayat['jumlah']) ?></td><td><?= formatRupiah($itemRiwayat['sisa_pokok'] ?? 0) ?></td><td><?= htmlspecialchars($itemRiwayat['referensi'] ?? '', ENT_QUOTES, 'UTF-8') ?></td><td><span class="pay-status-wrap"><span class="pay-status <?= $itemRiwayat['status'] === 'diterima' ? 'ok' : ($itemRiwayat['status'] === 'ditolak' ? 'no' : '') ?>"><?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8') ?></span><button type="button" class="pay-info-button js-pay-status-info" aria-label="Lihat keterangan status" data-title="<?= htmlspecialchars($statusText, ENT_QUOTES, 'UTF-8') ?>" data-message="<?= htmlspecialchars($detailStatus, ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-info-circle" aria-hidden="true"></i></button></span></td><td class="pay-history-date"><?= htmlspecialchars(formatTanggalUi($itemRiwayat['dibuat_pada'], true), ENT_QUOTES, 'UTF-8') ?></td><td><?php if (trim((string) ($itemRiwayat['catatan'] ?? '')) !== ''): ?><span class="pay-note-short" title="<?= htmlspecialchars($itemRiwayat['catatan'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($itemRiwayat['catatan'], ENT_QUOTES, 'UTF-8') ?></span><?php else: ?>—<?php endif; ?></td><td><?php if ($itemRiwayat['status'] === 'diterima'): ?><a class="btn btn-sm btn-outline-success" href="kwitansi_transfer_pdf.php?id=<?= (int) $itemRiwayat['id'] ?>"><i class="ti ti-download me-1" aria-hidden="true"></i>Unduh kwitansi</a><?php elseif ($itemRiwayat['status'] === 'ditolak'): ?><a class="btn btn-sm btn-outline-danger" href="kwitansi_transfer_gagal_pdf.php?id=<?= (int) $itemRiwayat['id'] ?>"><i class="ti ti-download me-1" aria-hidden="true"></i>Unduh bukti penolakan</a><?php else: ?>—<?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if (!$riwayat): ?><div class="card-body text-center text-muted py-4"><i class="ti ti-receipt-off fs-1 d-block mb-2"></i>Belum ada pengajuan transfer angsuran.</div><?php endif; ?>
    </section>
</main>
<?php include __DIR__ . '/../includes/layout/shell_end.php'; ?>
<script>
const fallbackCopyText = (text) => {
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    document.body.appendChild(textarea);
    textarea.select();
    const copied = document.execCommand('copy');
    textarea.remove();
    return copied;
};
document.getElementById('salinNominal')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const value = button.dataset.copy || '';
    const original = button.innerHTML;
    try { await navigator.clipboard.writeText(value); } catch (error) {
        if (!fallbackCopyText(value)) return;
    }
    button.innerHTML = '<i class="ti ti-check" aria-hidden="true"></i><span>Tersalin</span>';
    window.setTimeout(() => { button.innerHTML = original; }, 1800);
});
const payStatusInfoButtons = document.querySelectorAll('.js-pay-status-info');
payStatusInfoButtons.forEach((button) => button.addEventListener('click', () => {
    const existing = bootstrap.Popover.getInstance(button);
    document.querySelectorAll('.js-pay-status-info').forEach((otherButton) => {
        if (otherButton !== button) bootstrap.Popover.getInstance(otherButton)?.hide();
    });
    if (existing) {
        existing.toggle();
        return;
    }
    bootstrap.Popover.getOrCreateInstance(button, {
        title: button.dataset.title || 'Keterangan status',
        content: button.dataset.message || '',
        trigger: 'manual',
        placement: 'auto',
        container: 'body',
        html: false,
        sanitize: true
    }).show();
}));
document.addEventListener('click', (event) => {
    if (event.target.closest('.js-pay-status-info, .popover')) return;
    payStatusInfoButtons.forEach((button) => bootstrap.Popover.getInstance(button)?.hide());
});
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    payStatusInfoButtons.forEach((button) => bootstrap.Popover.getInstance(button)?.hide());
});
document.querySelectorAll('.pay-copy').forEach((button) => button.addEventListener('click', async () => {
    const original = button.textContent;
    const bank = document.getElementById('metodeBank');
    const bankSelect = document.getElementById('pilihBank');
    if (bank && bankSelect && button.dataset.bank) {
        bank.checked = true;
        bankSelect.value = button.dataset.bank;
        document.getElementById('metodeQris').checked = false;
    }
    try {
        await navigator.clipboard.writeText(button.dataset.copy || '');
        button.textContent = 'TERSALIN';
    } catch (error) {
        button.textContent = fallbackCopyText(button.dataset.copy || '') ? 'TERSALIN' : 'PILIH & SALIN';
    }
    window.setTimeout(() => { button.textContent = original; }, 1800);
}));
const syncPaymentMethod = () => {
    const bank = document.getElementById('metodeBank');
    const qris = document.getElementById('metodeQris');
    const accounts = document.querySelector('.pay-accounts');
    const bankSelect = document.getElementById('pilihBank');
    const channel = document.getElementById('kanalTransfer');
    if (accounts) {
        accounts.hidden = !bank.checked;
        accounts.querySelectorAll('[data-bank-row]').forEach((row) => {
            row.hidden = !bank.checked || row.dataset.bankRow !== (bankSelect?.value || 'BRI');
        });
    }
    const bankSelectWrap = document.getElementById('bankSelectWrap');
    if (bankSelectWrap) bankSelectWrap.hidden = !bank.checked;
    if (channel) channel.value = qris.checked ? 'QRIS' : (bankSelect?.value || 'BRI');
    const panel = document.getElementById('panelQris');
    if (panel) panel.hidden = !qris.checked;
};
document.querySelectorAll('input[name="metode_pembayaran"]').forEach((radio) => radio.addEventListener('change', syncPaymentMethod));
document.getElementById('pilihBank')?.addEventListener('change', syncPaymentMethod);
document.querySelectorAll('.pay-copy').forEach((button) => button.addEventListener('click', syncPaymentMethod));
document.getElementById('qrisChoiceCard')?.addEventListener('click', (event) => {
    if (event.target.closest('button, a')) return;
    const qris = document.getElementById('metodeQris');
    const bank = document.getElementById('metodeBank');
    if (qris && !qris.disabled) {
        qris.checked = true;
        bank.checked = false;
        syncPaymentMethod();
    }
});
document.getElementById('bankChoiceCard')?.addEventListener('click', (event) => {
    if (event.target.closest('button, select, label, input')) return;
    const bank = document.getElementById('metodeBank');
    if (bank) {
        bank.checked = true;
        syncPaymentMethod();
    }
});
const bankChoice = document.getElementById('metodeBank');
const qrisChoice = document.getElementById('metodeQris');
const receiverConfirmText = document.getElementById('konfirmasiPenerimaText');
const updateReceiverConfirm = () => {
    if (!receiverConfirmText) return;
    if (document.getElementById('metodeQris')?.checked) {
        receiverConfirmText.textContent = 'Saya memastikan pembayaran akan dilakukan melalui QRIS Koperasi Modal Prima Sejahtera yang ditampilkan di halaman ini.';
        return;
    }
    const selected = document.querySelector(`[data-bank-row="${document.getElementById('pilihBank')?.value || 'BRI'}"]`);
    const bankName = selected?.querySelector('.pay-account-name')?.textContent?.trim() || 'rekening tujuan';
    const account = selected?.querySelector('.pay-account-value')?.childNodes?.[0]?.textContent?.trim() || '';
    const owner = selected?.querySelector('.pay-account-owner')?.textContent?.trim() || 'penerima yang tertera';
    receiverConfirmText.textContent = `Saya sudah memeriksa ${bankName} ${account} atas nama ${owner}. Saya memahami transfer sementara ditujukan ke rekening pengurus koperasi dan akan menyimpan bukti untuk verifikasi Admin.`;
};
document.querySelectorAll('input[name="metode_pembayaran"]').forEach((radio) => radio.addEventListener('change', updateReceiverConfirm));
document.getElementById('pilihBank')?.addEventListener('change', updateReceiverConfirm);
if (bankChoice && qrisChoice) {
    syncPaymentMethod();
    updateReceiverConfirm();
}
const buktiInput = document.getElementById('buktiTransfer');
const buktiPreview = document.getElementById('buktiPreview');
const buktiPreviewImage = document.getElementById('buktiPreviewImage');
const buktiPreviewMeta = document.getElementById('buktiPreviewMeta');
const buktiPreviewError = document.getElementById('buktiPreviewError');
let buktiObjectUrl = null;
const resetBuktiPreview = () => {
    if (buktiObjectUrl) URL.revokeObjectURL(buktiObjectUrl);
    buktiObjectUrl = null;
    if (buktiInput) buktiInput.value = '';
    if (buktiPreview) buktiPreview.hidden = true;
    if (buktiPreviewImage) { buktiPreviewImage.hidden = true; buktiPreviewImage.removeAttribute('src'); }
    if (buktiPreviewMeta) buktiPreviewMeta.textContent = '';
    if (buktiPreviewError) buktiPreviewError.textContent = '';
};
buktiInput?.addEventListener('change', () => {
    const file = buktiInput.files?.[0];
    if (!file) { resetBuktiPreview(); return; }
    if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
        if (buktiPreview) buktiPreview.hidden = false;
        if (buktiPreviewError) buktiPreviewError.textContent = 'Format file harus JPG, PNG, atau WebP.';
        buktiInput.value = '';
        return;
    }
    if (file.size > 40 * 1024 * 1024) {
        if (buktiPreview) buktiPreview.hidden = false;
        if (buktiPreviewError) buktiPreviewError.textContent = 'Ukuran gambar maksimal 40 MB. Silakan pilih gambar yang lebih kecil.';
        buktiInput.value = '';
        return;
    }
    if (buktiObjectUrl) URL.revokeObjectURL(buktiObjectUrl);
    buktiObjectUrl = URL.createObjectURL(file);
    if (buktiPreview) buktiPreview.hidden = false;
    if (buktiPreviewError) buktiPreviewError.textContent = '';
    if (buktiPreviewImage) { buktiPreviewImage.src = buktiObjectUrl; buktiPreviewImage.hidden = false; }
    if (buktiPreviewMeta) buktiPreviewMeta.textContent = `${file.name} · ${(file.size / 1024 / 1024).toFixed(2)} MB`;
    buktiPreviewImage?.addEventListener('load', () => {
        if (buktiPreviewMeta) buktiPreviewMeta.textContent = `${file.name} · ${buktiPreviewImage.naturalWidth} × ${buktiPreviewImage.naturalHeight} px · ${(file.size / 1024 / 1024).toFixed(2)} MB`;
    }, { once: true });
    buktiPreviewImage?.addEventListener('error', () => {
        if (buktiPreviewError) buktiPreviewError.textContent = 'Gambar tidak dapat dibuka. Pilih file gambar lain.';
        if (buktiPreviewImage) buktiPreviewImage.hidden = true;
        buktiInput.value = '';
    }, { once: true });
});
document.getElementById('hapusBukti')?.addEventListener('click', resetBuktiPreview);
const qrisImage = document.getElementById('qrisImage');
const qrisZoomLevel = document.getElementById('qrisZoomLevel');
let qrisScale = 1;
const renderQrisZoom = () => {
    if (!qrisImage) return;
    qrisImage.style.width = `${Math.round(300 * qrisScale)}px`;
    qrisImage.style.maxWidth = 'none';
    if (qrisZoomLevel) qrisZoomLevel.textContent = `${Math.round(qrisScale * 100)}%`;
};
document.getElementById('qrisZoomIn')?.addEventListener('click', () => { qrisScale = Math.min(3, qrisScale + 0.25); renderQrisZoom(); });
document.getElementById('qrisZoomOut')?.addEventListener('click', () => { qrisScale = Math.max(0.5, qrisScale - 0.25); renderQrisZoom(); });
document.getElementById('qrisZoomReset')?.addEventListener('click', () => { qrisScale = 1; renderQrisZoom(); });
</script>
</body>
</html>
