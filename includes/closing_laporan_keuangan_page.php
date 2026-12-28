<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/closing_metrics_helper.php';
require_once __DIR__ . '/perjanjian_helper.php';
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Khusus Admin.');
}

$fields = [
    'kas_minggu_1' => 'Kas Minggu 1', 'kas_minggu_2' => 'Kas Minggu 2',
    'kas_minggu_3' => 'Kas Minggu 3', 'kas_minggu_4' => 'Kas Minggu 4', 'kas_minggu_5' => 'Kas Minggu 5',
    'transfer' => 'Transfer (total selama bulan)', 'piutang_agt' => 'Piutang Anggota (Pinjaman Beredar) AGT',
    'piutang_agtj' => 'Piutang Anggota (Pinjaman Beredar) AGTJ', 'bunga_agt' => 'Piutang Bunga AGT (belum dibayar)',
    'bunga_agtj' => 'Piutang Bunga AGTJ (belum dibayar)', 'inventaris' => 'Inventaris Kantor',
    'hutang_usaha' => 'Hutang Usaha (input manual)', 'shu_belum_dibagi' => 'SHU belum dibagi (AGT lunas)',
    'cadangan_dana' => 'Cadangan Dana (input manual)', 'biaya_administrasi' => 'Biaya Administrasi (input manual)',
    'biaya_gaji' => 'Biaya Gaji', 'biaya_perlengkapan' => 'Biaya Perlengkapan Kantor',
    'biaya_sewa' => 'Biaya Sewa', 'biaya_penyusutan' => 'Penyusutan Perlengkapan Kantor',
    'pendapatan_jasa' => 'Pendapatan Jasa Pinjaman',
];
$ratios = [
    'rasio_piutang_lancar' => 'Piutang Lancar (%)', 'rasio_menunggak' => 'Menunggak (%)',
    'rasio_denda' => 'Denda (%)', 'rasio_simpanan' => 'Simpanan (%)', 'rasio_bunga' => 'Bunga (%)',
];
$bulan = (string) ($_GET['bulan'] ?? $_POST['bulan'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) $bulan = date('Y-m');
$awalBulan = $bulan . '-01';
$akhirBulan = date('Y-m-t', strtotime($awalBulan));
$closingMetrics = closingHitungMetrikBulanan($db, $bulan);
$cutoffKasBulanan = null;
$cutoffKasMingguan = [];
$cekTabelCutoff = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_closing_bulanan'");
if ((int)$cekTabelCutoff->fetchColumn() > 0) {
    $qCutoff = $db->prepare("SELECT c.*,u.nama_lengkap AS nama_teller FROM teller_closing_bulanan c LEFT JOIN users u ON u.id=c.teller_id WHERE c.bulan=? LIMIT 1");
    $qCutoff->execute([$bulan]);
    $cutoffKasBulanan = $qCutoff->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($cutoffKasBulanan && !empty($cutoffKasBulanan['ringkasan_json'])) {
        $ringkasanCutoff = json_decode((string)$cutoffKasBulanan['ringkasan_json'], true);
        if (is_array($ringkasanCutoff) && isset($ringkasanCutoff['cutoff_mingguan']) && is_array($ringkasanCutoff['cutoff_mingguan'])) {
            $cutoffKasMingguan = $ringkasanCutoff['cutoff_mingguan'];
        }
    }
}
$automatic = array_fill_keys(array_keys($fields), 0.0);
$automatic['simpanan_per_jenis'] = [];
if ($cutoffKasBulanan && in_array($cutoffKasBulanan['status'], ['terkirim','diterima'], true)) {
    foreach ($cutoffKasMingguan as $index => $week) {
        $key = 'kas_minggu_' . ((int)$index + 1);
        if (isset($automatic[$key])) $automatic[$key] = (float)($week['saldo_akhir'] ?? 0);
    }
    $automatic['transfer'] = (float)$cutoffKasBulanan['transfer_non_tunai'];
    $surplusTable = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kas_setoran_surplus'");
    if ((int)$surplusTable->fetchColumn() > 0) {
        $qSurplusTransfer=$db->prepare("SELECT COALESCE(SUM(s.nominal),0) FROM kas_setoran_surplus s
            JOIN teller_cutoff_harian c ON c.tanggal=s.tanggal AND c.status='diterima'
            WHERE s.tanggal>=? AND s.tanggal<=? AND s.status='tercatat'");
        $qSurplusTransfer->execute([$awalBulan,$akhirBulan]);
        $automatic['transfer'] += (float)$qSurplusTransfer->fetchColumn();
    }
}
$automatic['piutang_agt'] = $closingMetrics['pokok']['agt'];
$automatic['piutang_agtj'] = $closingMetrics['pokok']['agtj'];
$automatic['bunga_agt'] = $closingMetrics['bunga_sisa']['agt'];
$automatic['bunga_agtj'] = $closingMetrics['bunga_sisa']['agtj'];
$automatic['pendapatan_jasa'] = $closingMetrics['bunga_masuk'];
$cekShu = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shu_hak_pinjaman'");
if ((int)$cekShu->fetchColumn() > 0) {
    $automatic['shu_belum_dibagi'] = (float)$db->query("SELECT COALESCE(SUM(h.jumlah),0) FROM shu_hak_pinjaman h JOIN pinjaman p ON p.id=h.pinjaman_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id WHERE h.status_bayar='belum' AND h.kategori_snapshot='anggota' AND h.jenis='pelunasan' AND p.status='lunas' AND jp.memerlukan_jaminan=0")->fetchColumn();
}
$qSimpanan = $db->prepare("SELECT js.id,js.nama_jenis,COALESCE(SUM(CASE WHEN t.jenis_transaksi='setoran' THEN t.jumlah WHEN t.jenis_transaksi='penarikan' THEN -t.jumlah ELSE 0 END),0) AS nominal
    FROM jenis_simpanan js LEFT JOIN transaksi t ON t.jenis_simpanan_id=js.id AND t.tanggal_transaksi>=? AND t.tanggal_transaksi<? AND t.jenis_transaksi IN ('setoran','penarikan') AND COALESCE(t.keterangan,'') NOT LIKE '%DIBATALKAN%'
    WHERE js.kode_jenis NOT IN ('ANG','BONUS','SHU') GROUP BY js.id,js.nama_jenis ORDER BY js.nama_jenis");
$qSimpanan->execute([$awalBulan, date('Y-m-d', strtotime($akhirBulan . ' +1 day'))]);
foreach ($qSimpanan->fetchAll(PDO::FETCH_ASSOC) as $row) $automatic['simpanan_per_jenis'][] = ['id'=>(int)$row['id'],'nama'=>(string)$row['nama_jenis'],'nominal'=>(float)$row['nominal']];
$zeroKeys = ['biaya_gaji','biaya_perlengkapan','biaya_sewa','biaya_penyusutan'];
$manualKeys = ['inventaris','hutang_usaha','cadangan_dana','biaya_administrasi'];
$defaults = array_fill_keys(array_merge(array_keys($fields), array_keys($ratios)), 0.0);
$defaults['simpanan_per_jenis'] = [];
$defaults['catatan_transparan'] = [];
$record = null;
$aturanSurat = pengaturanPerjanjian($db);
$namaPengurusDefault = trim((string)($aturanSurat['nama_pihak_pertama'] ?? ''));

$compute = static function (array $data): array {
    $aset = array_sum(array_intersect_key($data, array_flip([
        'kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','kas_minggu_5','transfer',
        'piutang_agt','piutang_agtj','bunga_agt','bunga_agtj','inventaris',
    ])));
    $simpananTotal = 0.0;
    foreach (($data['simpanan_per_jenis'] ?? []) as $simpanan) $simpananTotal += (float)($simpanan['nominal'] ?? 0);
    $liabilitas = array_sum(array_intersect_key($data, array_flip([
        'hutang_usaha','shu_belum_dibagi','cadangan_dana',
    ]))) + $simpananTotal;
    $biayaOperasional = (float) ($data['biaya_gaji'] ?? 0) + (float) ($data['biaya_administrasi'] ?? 0)
        + (float) ($data['biaya_perlengkapan'] ?? 0) + (float) ($data['biaya_sewa'] ?? 0);
    $biayaNonOperasional = (float) ($data['biaya_penyusutan'] ?? 0);
    $pendapatan = (float) ($data['pendapatan_jasa'] ?? 0);
    $biaya = $biayaOperasional + $biayaNonOperasional;
    return [
        'total_aset' => round($aset, 2), 'total_liabilitas_modal' => round($liabilitas, 2),
        'selisih_balance' => round($aset - $liabilitas, 2),
        'biaya_operasional' => round($biayaOperasional, 2), 'biaya_non_operasional' => round($biayaNonOperasional, 2),
        'total_biaya' => round($biaya, 2), 'pendapatan_jasa' => round($pendapatan, 2),
        'laba_bersih' => round($pendapatan - $biaya, 2),
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['tolak_cutoff_teller'])) {
    try {
        layananValidasiToken();
        $reason=trim((string)($_POST['alasan_revisi']??''));
        if(mb_strlen($reason)<5||mb_strlen($reason)>1000)throw new RuntimeException('Alasan revisi wajib 5–1.000 karakter.');
        $db->beginTransaction();
        $q=$db->prepare("SELECT id,status,catatan FROM teller_closing_bulanan WHERE bulan=? FOR UPDATE");
        $q->execute([$bulan]);$tellerRequest=$q->fetch(PDO::FETCH_ASSOC);
        if(!$tellerRequest||$tellerRequest['status']!=='terkirim')throw new RuntimeException('Pengajuan Cut Off Bulanan tidak ditemukan atau sudah diproses.');
        $q=$db->prepare("UPDATE teller_closing_bulanan SET status='ditolak',catatan=CONCAT(COALESCE(catatan,''),?),diterima_oleh=?,diterima_at=NOW() WHERE id=? AND status='terkirim'");
        $q->execute([' | Revisi Admin: '.$reason,(int)$_SESSION['user_id'],(int)$tellerRequest['id']]);
        $db->commit();$_SESSION['success']='Cut Off Bulanan dikembalikan kepada Teller untuk diperbaiki. Alasan revisi tersimpan di riwayat.';
    } catch (Throwable $e) { if($db->inTransaction())$db->rollBack();$_SESSION['error']=$e->getMessage(); }
    header('Location: closing_keuangan.php?bulan='.rawurlencode($bulan));exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_closing_keuangan'])) {
    try {
        layananValidasiToken();
        $final = isset($_POST['kunci_closing']);
        if($final)$db->beginTransaction();
        $existing = $db->prepare('SELECT id,status FROM closing_laporan_keuangan WHERE bulan=?'.($final?' FOR UPDATE':''));
        $existing->execute([$bulan]);
        $record = $existing->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($record && $record['status'] === 'terkunci') {
            throw new RuntimeException('Closing bulan ini sudah dikunci dan tidak dapat diubah.');
        }
        $tellerRequest=null;
        if($final){
            $qTeller=$db->prepare('SELECT id,status FROM teller_closing_bulanan WHERE bulan=? FOR UPDATE');
            $qTeller->execute([$bulan]);$tellerRequest=$qTeller->fetch(PDO::FETCH_ASSOC)?:null;
            if(!$tellerRequest||!in_array($tellerRequest['status'],['terkirim','diterima'],true))
                throw new RuntimeException('Belum ada Cut Off Bulanan Teller yang menunggu review. Minta Teller mengirim pengajuan terlebih dahulu.');
        }
        $data = [];
        foreach ($fields as $key => $label) {
            if (!in_array($key, $manualKeys, true)) {
                $data[$key] = in_array($key, $zeroKeys, true) ? 0.0 : (float)($automatic[$key] ?? 0);
                continue;
            }
            $raw = trim((string) ($_POST[$key] ?? '0'));
            if ($raw === '') $raw = '0';
            if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/D', $raw)) throw new InvalidArgumentException($label . ' harus berupa nominal positif yang valid.');
            $data[$key] = round((float) $raw, 2);
        }
        $data['simpanan_per_jenis'] = $automatic['simpanan_per_jenis'];
        $data['catatan_transparan'] = $closingMetrics;
        $data['nama_pengurus'] = trim((string)($_POST['nama_pengurus'] ?? $namaPengurusDefault));
        $data['nama_bendahara'] = trim((string)($_POST['nama_bendahara'] ?? ''));
        if ($data['nama_pengurus'] === '') throw new RuntimeException('Nama Pengurus wajib tersedia dari pengaturan pihak pertama.');
        if ($data['nama_bendahara'] === '') throw new RuntimeException('Nama Bendahara wajib diisi.');
        foreach ($ratios as $key => $label) {
            $raw = trim((string) ($_POST[$key] ?? '0'));
            if ($raw === '') $raw = '0';
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $raw) || (float) $raw > 100) throw new InvalidArgumentException($label . ' harus di antara 0 dan 100.');
            $data[$key] = round((float) $raw, 2);
        }
        $ttdBendahara = validasiTtdDataUrl((string) ($_POST['ttd_bendahara'] ?? ''), 'Tanda tangan Bendahara');
        $ttdPengurus = validasiTtdDataUrl((string) ($_POST['ttd_pengurus'] ?? ''), 'Tanda tangan Pengurus');
        $totals = $compute($data);
        if ($final && $totals['total_aset'] <= 0.01) {
            throw new RuntimeException('Closing belum dapat dikunci karena total aset masih kosong. Isi saldo sesuai pembukuan terlebih dahulu.');
        }
        if ($final && abs($totals['selisih_balance']) > 0.01) {
            throw new RuntimeException('Closing belum bisa dikunci karena Aset berbeda dari Kewajiban + Modal sebesar ' . formatRupiah(abs($totals['selisih_balance'])) . '. Seimbangkan datanya terlebih dahulu.');
        }
        $status = $final ? 'terkunci' : 'draft';
        if ($record) {
            $db->prepare("UPDATE closing_laporan_keuangan SET status=?,data_json=?,total_aset=?,total_liabilitas_modal=?,selisih_balance=?,pendapatan_jasa=?,total_biaya=?,laba_bersih=?,disiapkan_oleh=?,dikunci_oleh=?,disimpan_at=NOW(),dikunci_at=?,ttd_bendahara=?,ttd_pengurus=? WHERE id=?")
                ->execute([$status, json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), $totals['total_aset'], $totals['total_liabilitas_modal'], $totals['selisih_balance'], $totals['pendapatan_jasa'], $totals['total_biaya'], $totals['laba_bersih'], (int) $_SESSION['user_id'], $final ? (int) $_SESSION['user_id'] : null, $final ? date('Y-m-d H:i:s') : null, $ttdBendahara ?: null, $ttdPengurus ?: null, (int) $record['id']]);
        } else {
            $db->prepare("INSERT INTO closing_laporan_keuangan(bulan,status,data_json,total_aset,total_liabilitas_modal,selisih_balance,pendapatan_jasa,total_biaya,laba_bersih,disiapkan_oleh,dikunci_oleh,dikunci_at,ttd_bendahara,ttd_pengurus) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$bulan, $status, json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES), $totals['total_aset'], $totals['total_liabilitas_modal'], $totals['selisih_balance'], $totals['pendapatan_jasa'], $totals['total_biaya'], $totals['laba_bersih'], (int) $_SESSION['user_id'], $final ? (int) $_SESSION['user_id'] : null, $final ? date('Y-m-d H:i:s') : null, $ttdBendahara ?: null, $ttdPengurus ?: null]);
        }
        if($final){
            if($tellerRequest['status']==='terkirim'){
                $qTeller=$db->prepare("UPDATE teller_closing_bulanan SET status='diterima',diterima_oleh=?,diterima_at=NOW() WHERE id=? AND status='terkirim'");
                $qTeller->execute([(int)$_SESSION['user_id'],(int)$tellerRequest['id']]);
                if(!$qTeller->rowCount())throw new RuntimeException('Laporan tersimpan, tetapi status Cut Off Bulanan Teller gagal disetujui. Coba ulangi penguncian.');
            }
            $db->commit();
        }
        $_SESSION['success'] = $final ? 'Closing laporan keuangan ' . $bulan . ' sudah dikunci.' : 'Draft closing laporan keuangan ' . $bulan . ' tersimpan.';
    } catch (Throwable $e) {
        if($db->inTransaction())$db->rollBack();
        $_SESSION['error'] = $e->getMessage();
    }
    header('Location: closing_keuangan.php?bulan=' . rawurlencode($bulan));
    exit;
}

$q = $db->prepare("SELECT c.*,u.nama_lengkap disiapkan_oleh_nama,k.nama_lengkap dikunci_oleh_nama FROM closing_laporan_keuangan c LEFT JOIN users u ON u.id=c.disiapkan_oleh LEFT JOIN users k ON k.id=c.dikunci_oleh WHERE c.bulan=?");
$q->execute([$bulan]);
$record = $q->fetch(PDO::FETCH_ASSOC) ?: null;
$data = $defaults;
if ($record && !empty($record['data_json'])) {
    $saved = json_decode($record['data_json'], true);
    if (is_array($saved)) $data = array_merge($data, array_intersect_key($saved, $defaults));
    if (is_array($saved)) {
        if (!array_key_exists('transfer', $saved) && isset($saved['bank_bri'])) $data['transfer'] = (float)$saved['bank_bri'];
        if (!array_key_exists('bunga_agt', $saved) && isset($saved['bunga'])) $data['bunga_agt'] = (float)$saved['bunga'];
        if (empty($saved['simpanan_per_jenis'])) {
            foreach (['simpanan_pokok'=>'Simpanan Pokok','simpanan_sukarela'=>'Simpanan Sukarela','simpanan_anggota'=>'Simpanan Anggota'] as $oldKey=>$name) {
                if ((float)($saved[$oldKey]??0)!==0.0) $data['simpanan_per_jenis'][]=['nama'=>$name,'nominal'=>(float)$saved[$oldKey]];
            }
        }
    }
}
if (!$record || $record['status'] !== 'terkunci') {
    foreach ($automatic as $key => $value) $data[$key] = $value;
    foreach ($zeroKeys as $key) $data[$key] = 0.0;
}
$totals = $compute($data);
$locked = $record && $record['status'] === 'terkunci';
$metricsForPage = $locked && is_array($data['catatan_transparan'] ?? null) && $data['catatan_transparan']
    ? array_replace($closingMetrics, $data['catatan_transparan'])
    : $closingMetrics;
$history = $db->query('SELECT c.*,u.nama_lengkap FROM closing_laporan_keuangan c LEFT JOIN users u ON u.id=c.dikunci_oleh ORDER BY c.bulan DESC')->fetchAll(PDO::FETCH_ASSOC);
$canFinalizeClosing = $cutoffKasBulanan && in_array($cutoffKasBulanan['status'], ['terkirim','diterima'], true);
$page_title = 'Laporan Closing';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Laporan Closing - <?php echo htmlspecialchars(APP_NAME); ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/layout/assets.php'; ?>
</head>
<body>
<?php include __DIR__ . '/layout/shell_start.php'; ?>
<div class="ui-tx-page">
    <header class="ui-dash-header">
        <div class="ui-dash-header-icon"><i class="ti ti-report-money"></i></div>
        <div class="ui-dash-header-copy"><p class="ui-dash-eyebrow mb-0">Laporan</p><h1 class="ui-dash-title">Laporan Closing Bulanan</h1><p class="ui-dash-meta mb-0">Review pengajuan Cut Off Bulanan Teller, periksa balance, cetak laporan, lalu kunci periode.</p></div>
    </header>
    <?php ui_flash(); ?>
    <div class="alert alert-warning"><strong>Kas, transfer, piutang, bunga yang belum dibayar, bunga diterima, SHU, dan simpanan dihitung dari data periode.</strong> Bunga piutang dan pendapatan jasa dipisahkan agar tidak terhitung dua kali. Hutang usaha, cadangan dana, inventaris, dan biaya administrasi diisi Admin. Pos biaya lain sementara Rp 0.</div>
    <?php if ($cutoffKasBulanan): ?>
    <?php $monthlyStatusClass=match($cutoffKasBulanan['status']){'diterima'=>'success','ditolak'=>'danger','terkirim'=>'warning',default=>'secondary'}; $monthlyStatusLabel=match($cutoffKasBulanan['status']){'diterima'=>'Disetujui & periode terkunci','ditolak'=>'Perlu revisi Teller','terkirim'=>'Menunggu review Admin',default=>ucfirst($cutoffKasBulanan['status'])}; ?>
    <section class="card mb-3"><div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2"><div><h2 class="h5 mb-1">Pengajuan Cut Off Bulanan Teller</h2><small class="text-muted">Review rekap mingguan di sini. Status disetujui ketika Admin mengunci periode setelah balance.</small></div><div class="d-flex align-items-center gap-2"><span class="badge rounded-pill text-bg-<?php echo $monthlyStatusClass; ?>"><?php echo htmlspecialchars($monthlyStatusLabel, ENT_QUOTES, 'UTF-8'); ?></span><a class="btn btn-sm btn-outline-success" href="cutoff_bulanan.php?bulan=<?php echo rawurlencode($bulan); ?>"><i class="ti ti-eye me-1"></i>Riwayat Cut Off</a></div></div>
        <div class="card-body"><div class="row g-3 mb-3"><div class="col-md-4"><small class="text-muted d-block">Teller</small><strong><?php echo htmlspecialchars($cutoffKasBulanan['nama_teller'] ?? 'Teller', ENT_QUOTES, 'UTF-8'); ?></strong></div><div class="col-md-4"><small class="text-muted d-block">Kas awal</small><strong><?php echo formatRupiah($cutoffKasBulanan['saldo_awal']); ?></strong></div><div class="col-md-4"><small class="text-muted d-block">Saldo kas akhir</small><strong><?php echo formatRupiah($cutoffKasBulanan['saldo_akhir']); ?></strong></div><div class="col-md-4"><small class="text-muted d-block">Kas masuk</small><strong><?php echo formatRupiah($cutoffKasBulanan['total_masuk']); ?></strong></div><div class="col-md-4"><small class="text-muted d-block">Transfer non-tunai</small><strong><?php echo formatRupiah($cutoffKasBulanan['transfer_non_tunai']); ?></strong></div><div class="col-md-4"><small class="text-muted d-block">Kas keluar</small><strong><?php echo formatRupiah($cutoffKasBulanan['total_keluar']); ?></strong></div></div>
    <?php if ($cutoffKasMingguan): ?><div class="table-responsive"><table class="table table-sm table-bordered align-middle mb-0"><thead><tr><th>Pekan</th><th>Periode</th><th>Status</th><th class="text-end">Kas awal</th><th class="text-end">Masuk</th><th class="text-end">Transfer</th><th class="text-end">Keluar</th><th class="text-end">Kas akhir</th></tr></thead><tbody><?php foreach ($cutoffKasMingguan as $index => $pekan): $status=(string)($pekan['status']??''); $statusClass=match($status){'diterima'=>'success','ditolak'=>'danger','terkirim'=>'warning',default=>'secondary'}; $statusLabel=match($status){'diterima'=>'Disetujui','ditolak'=>'Ditolak','terkirim'=>'Menunggu Admin',default=>'Belum dikirim'}; ?><tr><td><?php echo (int)$index + 1; ?></td><td><?php echo htmlspecialchars(($pekan['periode_mulai'] ?? '-') . ' s.d. ' . ($pekan['periode_selesai'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td><td><span class="badge rounded-pill text-bg-<?php echo $statusClass; ?>"><?php echo $statusLabel; ?></span></td><td class="text-end"><?php echo formatRupiah($pekan['saldo_awal'] ?? 0); ?></td><td class="text-end"><?php echo formatRupiah($pekan['total_masuk'] ?? 0); ?></td><td class="text-end"><?php echo formatRupiah($pekan['transfer_non_tunai'] ?? 0); ?></td><td class="text-end"><?php echo formatRupiah($pekan['total_keluar'] ?? 0); ?></td><td class="text-end"><?php echo formatRupiah($pekan['saldo_akhir'] ?? 0); ?></td></tr><?php endforeach; ?></tbody></table></div><?php else: ?><p class="text-muted mb-0">Rincian cut off mingguan belum tersedia pada arsip pengajuan ini.</p><?php endif; ?>
        <?php if($cutoffKasBulanan['status']==='terkirim'&&!$locked): ?><form method="post" class="mt-3 border-top pt-3"><?=layananToken()?><input type="hidden" name="bulan" value="<?=htmlspecialchars($bulan,ENT_QUOTES,'UTF-8')?>"><input type="hidden" name="tolak_cutoff_teller" value="1"><label class="form-label" for="alasanRevisiCutoff">Catatan revisi jika data perlu diperbaiki Teller</label><div class="d-flex gap-2 flex-wrap"><input class="form-control" id="alasanRevisiCutoff" name="alasan_revisi" maxlength="1000" minlength="5" placeholder="Jelaskan data/periode yang perlu diperbaiki" required><button class="btn btn-outline-danger" type="submit" onclick="return confirm('Kembalikan pengajuan Cut Off Bulanan kepada Teller untuk revisi?')"><i class="ti ti-arrow-back-up me-1"></i>Minta Revisi</button></div></form><?php endif; ?>
        </div>
    </section>
    <?php else: ?><div class="alert alert-info">Belum ada pengajuan Cut Off Bulanan dari Teller untuk periode ini. Admin dapat menyimpan draft, tetapi periode belum bisa dikunci.</div><?php endif; ?>
    <form method="post" id="closingKeuanganForm">
        <?php echo layananToken(); ?><input type="hidden" name="simpan_closing_keuangan" value="1">
        <div class="card mb-3"><div class="card-body row g-3 align-items-end">
            <div class="col-md-4"><label class="form-label" for="bulan">Periode closing</label><input type="month" id="bulan" name="bulan" class="form-control" value="<?php echo htmlspecialchars($bulan); ?>" max="<?php echo date('Y-m'); ?>" <?php echo $locked ? 'disabled' : ''; ?> required></div>
            <div class="col-md-8 d-flex flex-wrap gap-2">
                <span class="badge <?php echo $locked ? 'bg-success' : 'bg-warning text-dark'; ?> align-self-center"><?php echo $locked ? 'Terkunci' : ($record ? 'Draft tersimpan' : 'Belum disimpan'); ?></span>
                <a class="btn btn-outline-danger ms-auto" target="_blank" rel="noopener" href="../admin/cetak_closing_keuangan.php?bulan=<?php echo rawurlencode($bulan); ?>"><i class="ti ti-file-type-pdf me-1"></i>Pratinjau PDF</a>
            </div>
        </div></div>
        <div class="row g-3">
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Aset / Harta</h2></div><div class="card-body row g-3">
                <?php foreach (['kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','kas_minggu_5','transfer','piutang_agt','piutang_agtj','bunga_agt','bunga_agtj','inventaris'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : (in_array($key, $manualKeys, true) ? '' : 'readonly'); ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Aset</strong><strong id="totalAset"><?php echo formatRupiah($totals['total_aset']); ?></strong></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Kewajiban + Modal</h2><small class="text-muted">Simpanan otomatis mengikuti kategori simpanan pada transaksi bulan ini.</small></div><div class="card-body row g-3">
                <?php foreach (($data['simpanan_per_jenis'] ?? []) as $index => $simpanan): ?><div class="col-md-6"><label class="form-label"><?php echo htmlspecialchars((string)($simpanan['nama'] ?? 'Simpanan'), ENT_QUOTES, 'UTF-8'); ?></label><input class="form-control" type="text" data-simpanan-value="<?php echo htmlspecialchars((string)($simpanan['nominal'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars(formatRupiah($simpanan['nominal'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" readonly></div><?php endforeach; ?>
                <?php foreach (['hutang_usaha','shu_belum_dibagi','cadangan_dana'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : (in_array($key, $manualKeys, true) ? '' : 'readonly'); ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Kewajiban + Modal</strong><strong id="totalLiabilitas"><?php echo formatRupiah($totals['total_liabilitas_modal']); ?></strong></div>
                <div class="col-12 alert <?php echo abs($totals['selisih_balance']) <= .01 ? 'alert-success' : 'alert-danger'; ?> mb-0" id="balanceAlert">Cek balance (Aset − Kewajiban + Modal): <strong id="balanceValue"><?php echo formatRupiah($totals['selisih_balance']); ?></strong><span id="balanceState" class="ms-2"><?php echo abs($totals['selisih_balance']) <= .01 ? 'Balance' : 'Belum balance'; ?></span></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Pengeluaran</h2><small class="text-muted">Biaya administrasi diisi Admin. Pos lain sementara Rp 0.</small></div><div class="card-body row g-3">
                <?php foreach (['biaya_gaji','biaya_administrasi','biaya_perlengkapan','biaya_sewa','biaya_penyusutan'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : (in_array($key, $manualKeys, true) ? '' : 'readonly'); ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between"><span>Total Biaya Operasional</span><strong id="biayaOperasional">Rp 0</strong></div><div class="col-12 d-flex justify-content-between"><span>Total Biaya Non Operasional</span><strong id="biayaNonOperasional">Rp 0</strong></div><div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Biaya</strong><strong id="totalBiaya"><?php echo formatRupiah($totals['total_biaya']); ?></strong></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Ringkasan Bulan Ini</h2></div><div class="card-body row g-3">
                <div class="col-12"><label class="form-label" for="pendapatan_jasa">Pendapatan Jasa Pinjaman (otomatis dari bunga AGT + AGTJ)</label><input class="form-control money-input" type="number" min="0" step="0.01" id="pendapatan_jasa" name="pendapatan_jasa" value="<?php echo htmlspecialchars((string)$data['pendapatan_jasa']); ?>" readonly></div>
                <div class="col-12 d-flex justify-content-between"><span>Biaya Operasional + Non Operasional</span><strong id="ringkasanBiaya"><?php echo formatRupiah($totals['total_biaya']); ?></strong></div>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Laba Bersih Bulan Ini</strong><strong id="labaBersih"><?php echo formatRupiah($totals['laba_bersih']); ?></strong></div>
                <div class="col-12"><h3 class="h6">Catatan transaksi periode <?php echo htmlspecialchars($bulan); ?></h3><div class="table-responsive"><table class="table table-sm align-middle mb-0"><tbody>
                    <tr><th>Piutang lancar</th><td><?php echo formatRupiah($metricsForPage['pokok']['lancar']); ?> · <?php echo (int)$metricsForPage['pokok']['pinjaman_lancar']; ?> pinjaman tanpa angsuran lewat jatuh tempo (<?php echo number_format($metricsForPage['pokok']['persen_lancar'],2,',','.'); ?>% sisa pokok)</td></tr>
                    <tr><th>Menunggak</th><td><?php echo formatRupiah($metricsForPage['pokok']['menunggak']); ?> · <?php echo (int)$metricsForPage['pokok']['pinjaman_menunggak']; ?> pinjaman memiliki angsuran lewat jatuh tempo (<?php echo number_format($metricsForPage['pokok']['persen_menunggak'],2,',','.'); ?>% sisa pokok)</td></tr>
                    <tr><th>Denda diterima</th><td><?php echo formatRupiah($metricsForPage['denda_masuk']); ?> · <?php echo (int)$metricsForPage['transaksi_denda']; ?> transaksi dari <?php echo (int)$metricsForPage['nasabah_denda']; ?> nasabah</td></tr>
                    <tr><th>Simpanan</th><td>Setoran <?php echo formatRupiah($metricsForPage['simpanan_setoran']); ?> - penarikan <?php echo formatRupiah($metricsForPage['simpanan_penarikan']); ?> = neto <?php echo formatRupiah($metricsForPage['simpanan_neto']); ?> · <?php echo (int)$metricsForPage['anggota_simpanan']; ?> anggota, <?php echo (int)$metricsForPage['transaksi_simpanan']; ?> transaksi</td></tr>
                    <tr><th>Bunga diterima</th><td><?php echo formatRupiah($metricsForPage['bunga_masuk']); ?> · <?php echo (int)$metricsForPage['transaksi_bunga']; ?> pembayaran dari <?php echo (int)$metricsForPage['nasabah_bunga']; ?> nasabah</td></tr>
                </tbody></table></div></div>
            </div></section></div>
        </div>
        <section class="card mt-3"><div class="card-header"><h2 class="h5 mb-0">Tanda tangan</h2><small class="text-muted">Nama Pengurus mengikuti pengaturan pihak pertama. Nama Bendahara dapat disesuaikan.</small></div><div class="card-body row g-3">
            <div class="col-md-6"><label class="form-label">Nama Bendahara</label><input class="form-control" name="nama_bendahara" value="<?= htmlspecialchars((string)($data['nama_bendahara'] ?? ''),ENT_QUOTES,'UTF-8') ?>" <?= $locked?'readonly':'' ?> required></div>
            <div class="col-md-6"><label class="form-label">Nama Pengurus Koperasi</label><input class="form-control" name="nama_pengurus" value="<?= htmlspecialchars((string)($data['nama_pengurus'] ?? $namaPengurusDefault),ENT_QUOTES,'UTF-8') ?>" readonly><small class="text-muted">Ubah nama di <a href="pengaturan.php">Pengaturan → Surat perjanjian &amp; TTD admin → Nama pihak pertama</a>.</small></div>
            <?php foreach ([['bendahara','Bendahara'],['pengurus','Pengurus Koperasi']] as [$key,$label]): ?>
            <div class="col-md-6"><label class="form-label" for="canvas_<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></label><canvas id="canvas_<?php echo $key; ?>" width="700" height="180" style="width:100%;height:110px;border:1px solid #ced4da;border-radius:.5rem;background:#fff;touch-action:none" <?php echo $locked ? 'hidden' : ''; ?>></canvas><?php if ($locked && !empty($record['ttd_'.$key])): ?><img class="img-fluid border rounded" style="max-height:110px" src="<?php echo htmlspecialchars($record['ttd_'.$key], ENT_QUOTES, 'UTF-8'); ?>" alt="Tanda tangan <?php echo htmlspecialchars($label); ?>"><?php endif; ?><input type="hidden" name="ttd_<?php echo $key; ?>" id="ttd_<?php echo $key; ?>"><button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-clear-signature="<?php echo $key; ?>" <?php echo $locked ? 'hidden' : ''; ?>>Hapus tanda tangan</button></div>
            <?php endforeach; ?>
        </div></section>
        <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
            <?php if (!$locked): ?><button class="btn btn-outline-danger" type="submit" name="preview" value="1" formaction="../admin/cetak_closing_keuangan.php" formtarget="_blank"><i class="ti ti-file-type-pdf me-1"></i>Pratinjau data saat ini</button><button class="btn btn-outline-primary" type="submit"><i class="ti ti-device-floppy me-1"></i>Simpan draft</button><button class="btn btn-primary" type="submit" name="kunci_closing" value="1" <?= $canFinalizeClosing?'':'disabled' ?> onclick="return confirm('Setujui Cut Off Bulanan Teller dan kunci periode setelah balance menunjukkan nol?')"><i class="ti ti-lock me-1"></i>Setujui & Kunci Periode</button><?php if(!$canFinalizeClosing): ?><small class="text-muted align-self-center">Menunggu pengajuan Cut Off Bulanan Teller.</small><?php endif; ?><?php endif; ?>
        </div>
    </form>

    <section class="card mt-4"><div class="card-header"><h2 class="h5 mb-0">Riwayat closing bulanan</h2></div><div class="table-responsive"><table class="table table-hover align-middle mb-0"><thead><tr><th>Periode</th><th>Status</th><th>Total Aset</th><th>Kewajiban + Modal</th><th>Selisih</th><th>Laba Bersih</th><th>Aksi</th></tr></thead><tbody>
    <?php foreach ($history as $item): ?><tr><td><?php echo htmlspecialchars($item['bulan']); ?></td><td><?php echo htmlspecialchars(ucfirst($item['status'])); ?></td><td><?php echo formatRupiah($item['total_aset']); ?></td><td><?php echo formatRupiah($item['total_liabilitas_modal']); ?></td><td><?php echo formatRupiah($item['selisih_balance']); ?></td><td><?php echo formatRupiah($item['laba_bersih']); ?></td><td><a class="btn btn-sm btn-outline-primary" href="closing_keuangan.php?bulan=<?php echo rawurlencode($item['bulan']); ?>">Buka</a> <a class="btn btn-sm btn-outline-danger" target="_blank" rel="noopener" href="../admin/cetak_closing_keuangan.php?bulan=<?php echo rawurlencode($item['bulan']); ?>">PDF</a></td></tr><?php endforeach; ?>
    <?php if (!$history): ?><tr><td colspan="7" class="text-center text-muted py-4">Belum ada closing bulanan.</td></tr><?php endif; ?>
    </tbody></table></div></section>
</div>
<?php include __DIR__ . '/layout/shell_end.php'; ?>
<script>
(function(){
  var form=document.getElementById('closingKeuanganForm');
  function val(id){return Number(document.getElementById(id)?.value||0)||0;}
  function rp(n){return 'Rp '+Math.round(n).toLocaleString('id-ID');}
  function sum(ids){return ids.reduce(function(a,id){return a+val(id);},0);}
  function recalc(){
    var aset=sum(['kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','kas_minggu_5','transfer','piutang_agt','piutang_agtj','bunga_agt','bunga_agtj','inventaris']);
    var simpanan=Array.from(document.querySelectorAll('[data-simpanan-value]')).reduce(function(total,input){return total+(Number(input.dataset.simpananValue)||0);},0);
    var lm=simpanan+sum(['hutang_usaha','shu_belum_dibagi','cadangan_dana']);
    var bo=sum(['biaya_gaji','biaya_administrasi','biaya_perlengkapan','biaya_sewa']);var bn=val('biaya_penyusutan');var biaya=bo+bn;
    var delta=aset-lm;var laba=val('pendapatan_jasa')-biaya;
    document.getElementById('totalAset').textContent=rp(aset);document.getElementById('totalLiabilitas').textContent=rp(lm);
    document.getElementById('biayaOperasional').textContent=rp(bo);document.getElementById('biayaNonOperasional').textContent=rp(bn);
    document.getElementById('totalBiaya').textContent=rp(biaya);document.getElementById('ringkasanBiaya').textContent=rp(biaya);document.getElementById('labaBersih').textContent=rp(laba);
    document.getElementById('balanceValue').textContent=rp(delta);var alert=document.getElementById('balanceAlert');var state=document.getElementById('balanceState');
    alert.classList.toggle('alert-success',Math.abs(delta)<=.01);alert.classList.toggle('alert-danger',Math.abs(delta)>.01);state.textContent=Math.abs(delta)<=.01?'Balance':'Belum balance';
  }
  form?.querySelectorAll('.money-input').forEach(function(el){el.addEventListener('input',recalc);});recalc();
  ['bendahara','pengurus'].forEach(function(key){var c=document.getElementById('canvas_'+key),field=document.getElementById('ttd_'+key);if(!c||!field)return;var x=c.getContext('2d'),draw=false,signed=false;x.strokeStyle='#173f35';x.lineWidth=3;x.lineCap='round';x.lineJoin='round';function pt(e){var r=c.getBoundingClientRect();return{x:(e.clientX-r.left)*c.width/r.width,y:(e.clientY-r.top)*c.height/r.height};}c.addEventListener('pointerdown',function(e){draw=true;signed=true;c.setPointerCapture(e.pointerId);var p=pt(e);x.beginPath();x.moveTo(p.x,p.y);});c.addEventListener('pointermove',function(e){if(!draw)return;var p=pt(e);x.lineTo(p.x,p.y);x.stroke();});c.addEventListener('pointerup',function(){draw=false;});c.addEventListener('pointercancel',function(){draw=false;});document.querySelector('[data-clear-signature="'+key+'"]')?.addEventListener('click',function(){x.clearRect(0,0,c.width,c.height);signed=false;field.value='';});form?.addEventListener('submit',function(){field.value=signed?c.toDataURL('image/png'):'';});});
})();
</script>
</body>
</html>
