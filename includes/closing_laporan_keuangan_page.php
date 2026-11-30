<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Khusus Admin.');
}

$fields = [
    'kas_minggu_1' => 'Kas Tunai Minggu 1', 'kas_minggu_2' => 'Kas Tunai Minggu 2',
    'kas_minggu_3' => 'Kas Tunai Minggu 3', 'kas_minggu_4' => 'Kas Tunai Minggu 4',
    'bank_bri' => 'Bank - BRI', 'piutang_agt' => 'Piutang Anggota (Pinjaman Beredar) AGT',
    'piutang_agtj' => 'Piutang Anggota (Pinjaman Beredar) AGTJ', 'bunga' => 'Bunga',
    'inventaris' => 'Inventaris Kantor', 'simpanan_pokok' => 'Simpanan Pokok',
    'simpanan_sukarela' => 'Simpanan Sukarela', 'simpanan_anggota' => 'Simpanan Anggota',
    'hutang_usaha' => 'Hutang Usaha', 'shu_belum_dibagi' => 'SHU Belum Dibagi',
    'cadangan_dana' => 'Cadangan Dana', 'biaya_gaji' => 'Biaya Gaji',
    'biaya_administrasi' => 'Biaya Administrasi', 'biaya_perlengkapan' => 'Biaya Perlengkapan Kantor',
    'biaya_sewa' => 'Biaya Sewa', 'biaya_penyusutan' => 'Penyusutan Perlengkapan Kantor',
    'pendapatan_jasa' => 'Pendapatan Jasa Pinjaman',
];
$ratios = [
    'rasio_piutang_lancar' => 'Piutang Lancar (%)', 'rasio_menunggak' => 'Menunggak (%)',
    'rasio_denda' => 'Denda (%)', 'rasio_simpanan' => 'Simpanan (%)', 'rasio_bunga' => 'Bunga (%)',
];
$bulan = (string) ($_GET['bulan'] ?? $_POST['bulan'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) $bulan = date('Y-m');
$defaults = array_fill_keys(array_merge(array_keys($fields), array_keys($ratios)), 0.0);
$record = null;

$compute = static function (array $data): array {
    $aset = array_sum(array_intersect_key($data, array_flip([
        'kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','bank_bri',
        'piutang_agt','piutang_agtj','bunga','inventaris',
    ])));
    $liabilitas = array_sum(array_intersect_key($data, array_flip([
        'simpanan_pokok','simpanan_sukarela','simpanan_anggota','hutang_usaha','shu_belum_dibagi','cadangan_dana',
    ])));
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_closing_keuangan'])) {
    try {
        layananValidasiToken();
        $existing = $db->prepare('SELECT id,status FROM closing_laporan_keuangan WHERE bulan=?');
        $existing->execute([$bulan]);
        $record = $existing->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($record && $record['status'] === 'terkunci') {
            throw new RuntimeException('Closing bulan ini sudah dikunci dan tidak dapat diubah.');
        }
        $data = [];
        foreach ($fields as $key => $label) {
            $raw = trim((string) ($_POST[$key] ?? '0'));
            if ($raw === '') $raw = '0';
            if (!preg_match('/^\d{1,12}(\.\d{1,2})?$/D', $raw)) throw new InvalidArgumentException($label . ' harus berupa nominal positif yang valid.');
            $data[$key] = round((float) $raw, 2);
        }
        foreach ($ratios as $key => $label) {
            $raw = trim((string) ($_POST[$key] ?? '0'));
            if ($raw === '') $raw = '0';
            if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $raw) || (float) $raw > 100) throw new InvalidArgumentException($label . ' harus di antara 0 dan 100.');
            $data[$key] = round((float) $raw, 2);
        }
        $ttdBendahara = validasiTtdDataUrl((string) ($_POST['ttd_bendahara'] ?? ''), 'Tanda tangan Bendahara');
        $ttdPengurus = validasiTtdDataUrl((string) ($_POST['ttd_pengurus'] ?? ''), 'Tanda tangan Pengurus');
        $totals = $compute($data);
        $final = isset($_POST['kunci_closing']);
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
        $_SESSION['success'] = $final ? 'Closing laporan keuangan ' . $bulan . ' sudah dikunci.' : 'Draft closing laporan keuangan ' . $bulan . ' tersimpan.';
    } catch (Throwable $e) {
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
}
$totals = $compute($data);
$locked = $record && $record['status'] === 'terkunci';
$history = $db->query('SELECT c.*,u.nama_lengkap FROM closing_laporan_keuangan c LEFT JOIN users u ON u.id=c.dikunci_oleh ORDER BY c.bulan DESC')->fetchAll(PDO::FETCH_ASSOC);
$page_title = 'Closing Bulanan Keuangan';
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Closing Bulanan Keuangan - <?php echo htmlspecialchars(APP_NAME); ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/layout/assets.php'; ?>
</head>
<body>
<?php include __DIR__ . '/layout/shell_start.php'; ?>
<div class="ui-tx-page">
    <header class="ui-dash-header">
        <div class="ui-dash-header-icon"><i class="ti ti-report-money"></i></div>
        <div class="ui-dash-header-copy"><p class="ui-dash-eyebrow mb-0">Laporan</p><h1 class="ui-dash-title">Closing Bulanan Keuangan</h1><p class="ui-dash-meta mb-0">Template mengikuti Closing bulanan: aset, kewajiban, modal, biaya, laba, dan cek balance.</p></div>
    </header>
    <?php ui_flash(); ?>
    <div class="alert alert-warning"><strong>Masukkan saldo sesuai pembukuan periode ini.</strong> Sistem menghitung total dan selisih. Pos kas mingguan, BRI, kewajiban, dan biaya tidak ditebak dari saldo kas gabungan.</div>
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
                <?php foreach (['kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','bank_bri','piutang_agt','piutang_agtj','bunga','inventaris'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : ''; ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Aset</strong><strong id="totalAset"><?php echo formatRupiah($totals['total_aset']); ?></strong></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Kewajiban + Modal</h2></div><div class="card-body row g-3">
                <?php foreach (['simpanan_pokok','simpanan_sukarela','simpanan_anggota','hutang_usaha','shu_belum_dibagi','cadangan_dana'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : ''; ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Kewajiban + Modal</strong><strong id="totalLiabilitas"><?php echo formatRupiah($totals['total_liabilitas_modal']); ?></strong></div>
                <div class="col-12 alert <?php echo abs($totals['selisih_balance']) <= .01 ? 'alert-success' : 'alert-danger'; ?> mb-0" id="balanceAlert">Cek balance (Aset − Kewajiban + Modal): <strong id="balanceValue"><?php echo formatRupiah($totals['selisih_balance']); ?></strong><span id="balanceState" class="ms-2"><?php echo abs($totals['selisih_balance']) <= .01 ? 'Balance' : 'Belum balance'; ?></span></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Pengeluaran</h2></div><div class="card-body row g-3">
                <?php foreach (['biaya_gaji','biaya_administrasi','biaya_perlengkapan','biaya_sewa','biaya_penyusutan'] as $key): ?>
                <div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($fields[$key]); ?></label><input class="form-control money-input" type="number" min="0" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : ''; ?>></div>
                <?php endforeach; ?>
                <div class="col-12 d-flex justify-content-between"><span>Total Biaya Operasional</span><strong id="biayaOperasional">Rp 0</strong></div><div class="col-12 d-flex justify-content-between"><span>Total Biaya Non Operasional</span><strong id="biayaNonOperasional">Rp 0</strong></div><div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Total Biaya</strong><strong id="totalBiaya"><?php echo formatRupiah($totals['total_biaya']); ?></strong></div>
            </div></section></div>
            <div class="col-xl-6"><section class="card h-100"><div class="card-header"><h2 class="h5 mb-0">Ringkasan Bulan Ini</h2></div><div class="card-body row g-3">
                <div class="col-12"><label class="form-label" for="pendapatan_jasa">Pendapatan Jasa Pinjaman</label><input class="form-control money-input" type="number" min="0" step="0.01" id="pendapatan_jasa" name="pendapatan_jasa" value="<?php echo htmlspecialchars((string)$data['pendapatan_jasa']); ?>" <?php echo $locked ? 'disabled' : ''; ?>></div>
                <div class="col-12 d-flex justify-content-between"><span>Biaya Operasional + Non Operasional</span><strong id="ringkasanBiaya"><?php echo formatRupiah($totals['total_biaya']); ?></strong></div>
                <div class="col-12 d-flex justify-content-between border-top pt-3"><strong>Laba Bersih Bulan Ini</strong><strong id="labaBersih"><?php echo formatRupiah($totals['laba_bersih']); ?></strong></div>
                <div class="col-12"><h3 class="h6">Catatan / rasio</h3><div class="row g-2">
                    <?php foreach ($ratios as $key => $label): ?><div class="col-md-6"><label class="form-label" for="<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></label><input class="form-control" type="number" min="0" max="100" step="0.01" id="<?php echo $key; ?>" name="<?php echo $key; ?>" value="<?php echo htmlspecialchars((string)$data[$key]); ?>" <?php echo $locked ? 'disabled' : ''; ?>></div><?php endforeach; ?>
                </div></div>
            </div></section></div>
        </div>
        <section class="card mt-3"><div class="card-header"><h2 class="h5 mb-0">Tanda tangan</h2><small class="text-muted">Opsional di aplikasi; PDF dapat dicetak untuk tanda tangan manual.</small></div><div class="card-body row g-3">
            <?php foreach ([['bendahara','Bendahara'],['pengurus','Pengurus Koperasi']] as [$key,$label]): ?>
            <div class="col-md-6"><label class="form-label" for="canvas_<?php echo $key; ?>"><?php echo htmlspecialchars($label); ?></label><canvas id="canvas_<?php echo $key; ?>" width="700" height="180" style="width:100%;height:110px;border:1px solid #ced4da;border-radius:.5rem;background:#fff;touch-action:none" <?php echo $locked ? 'hidden' : ''; ?>></canvas><?php if ($locked && !empty($record['ttd_'.$key])): ?><img class="img-fluid border rounded" style="max-height:110px" src="<?php echo htmlspecialchars($record['ttd_'.$key], ENT_QUOTES, 'UTF-8'); ?>" alt="Tanda tangan <?php echo htmlspecialchars($label); ?>"><?php endif; ?><input type="hidden" name="ttd_<?php echo $key; ?>" id="ttd_<?php echo $key; ?>"><button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-clear-signature="<?php echo $key; ?>" <?php echo $locked ? 'hidden' : ''; ?>>Hapus tanda tangan</button></div>
            <?php endforeach; ?>
        </div></section>
        <div class="d-flex flex-wrap justify-content-end gap-2 mt-3">
            <?php if (!$locked): ?><button class="btn btn-outline-danger" type="submit" name="preview" value="1" formaction="../admin/cetak_closing_keuangan.php" formtarget="_blank"><i class="ti ti-file-type-pdf me-1"></i>Pratinjau data saat ini</button><button class="btn btn-outline-primary" type="submit"><i class="ti ti-device-floppy me-1"></i>Simpan draft</button><button class="btn btn-primary" type="submit" name="kunci_closing" value="1" onclick="return confirm('Kunci closing setelah balance menunjukkan nol? Data tidak dapat diubah setelah dikunci.')"><i class="ti ti-lock me-1"></i>Kunci closing final</button><?php endif; ?>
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
    var aset=sum(['kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','bank_bri','piutang_agt','piutang_agtj','bunga','inventaris']);
    var lm=sum(['simpanan_pokok','simpanan_sukarela','simpanan_anggota','hutang_usaha','shu_belum_dibagi','cadangan_dana']);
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
