<?php
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/jurnal_harian_helper.php';
require_once __DIR__.'/cutoff_backdate_helper.php';

if(!isLoggedIn()||!isTeller()){http_response_code(403);exit('Halaman ini khusus Teller.');}
$tanggalInput=(string)($_GET['tanggal']??date('Y-m-d'));
$tanggalParsed=DateTimeImmutable::createFromFormat('!Y-m-d',$tanggalInput);
$tanggal=($tanggalParsed&&$tanggalParsed->format('Y-m-d')===$tanggalInput)?$tanggalInput:date('Y-m-d');
$riwayatDari=trim((string)($_GET['riwayat_dari']??''));$riwayatSampai=trim((string)($_GET['riwayat_sampai']??''));$riwayatStatus=trim((string)($_GET['riwayat_status']??''));
$validDate=static function(string $value):bool{if($value==='')return true;$d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);return $d!==false&&$d->format('Y-m-d')===$value;};
$historyFilterError='';
if(!$validDate($riwayatDari)||!$validDate($riwayatSampai)){$riwayatDari='';$riwayatSampai='';$historyFilterError='Rentang tanggal riwayat tidak valid.';}
elseif($riwayatDari!==''&&$riwayatSampai!==''&&$riwayatDari>$riwayatSampai){$historyFilterError='Tanggal dari tidak boleh melewati tanggal sampai.';}
if(!in_array($riwayatStatus,['','draft','terkunci','diterima'],true))$riwayatStatus='';
$error=($tanggal!==$tanggalInput)?'Tanggal jurnal tidak valid.':'';$success='';$journal=null;$cutoffStatus=null;$journalHistory=[];$schemaReady=jurnalHarianSchemaAda($db)&&cutoffHarianSaldoAwalSchemaAda($db);
$tanggalMundurAktif=[];
if(cutoffBackdateSchemaAda($db)){
    $tanggalMundurAktif=$db->query("SELECT tanggal FROM teller_cutoff_backdate WHERE status='aktif' ORDER BY tanggal DESC")->fetchAll(PDO::FETCH_COLUMN);
}
$shift='08.00 - 16.00 WIB';$lpm='Minggu ke-'.min(5,(int)ceil((int)date('j')/7));
$lpmOptions=['Minggu ke-1','Minggu ke-2','Minggu ke-3','Minggu ke-4','Minggu ke-5'];

if(!$schemaReady)$error='Skema Jurnal Harian belum tersedia. Admin perlu menjalankan migrasi Cut Off/Jurnal terbaru.';
if($schemaReady && $tanggal!==date('Y-m-d') && !cutoffBackdateDiizinkan($db,$tanggal))$error='Tanggal ini belum diaktifkan Admin untuk Cut Off mundur.';
if($schemaReady){
    $journal=jurnalHarianAmbil($db,$tanggal);
    $q=$db->prepare('SELECT status FROM teller_cutoff_harian WHERE tanggal=?');$q->execute([$tanggal]);$cutoffStatus=$q->fetchColumn();
    $historySql='SELECT j.tanggal,j.status,j.versi,j.diperbarui_at,c.status AS cutoff_status FROM teller_jurnal_harian j LEFT JOIN teller_cutoff_harian c ON c.tanggal=j.tanggal WHERE j.teller_id=?';$historyParams=[(int)$_SESSION['user_id']];
    if($riwayatDari!==''){$historySql.=' AND j.tanggal>=?';$historyParams[]=$riwayatDari;}
    if($riwayatSampai!==''){$historySql.=' AND j.tanggal<=?';$historyParams[]=$riwayatSampai;}
    if($riwayatStatus!==''){$historySql.=' AND j.status=?';$historyParams[]=$riwayatStatus;}
    $historySql.=' ORDER BY j.tanggal DESC LIMIT 100';$historyQuery=$db->prepare($historySql);$historyQuery->execute($historyParams);$journalHistory=$historyQuery->fetchAll(PDO::FETCH_ASSOC);
    if($journal){$shift=(string)$journal['shift'];$lpm=(string)$journal['lpm'];}
}

if($_SERVER['REQUEST_METHOD']==='POST'&&$schemaReady){
    try{
        layananValidasiToken();
        if(!cutoffBackdateDiizinkan($db,$tanggal))throw new RuntimeException('Tanggal ini belum diaktifkan Admin untuk Cut Off mundur.');
        $action=(string)($_POST['action']??'');
        $shift=trim((string)($_POST['shift']??$shift));$lpm=(string)($_POST['lpm']??$lpm);
        if($shift===''||mb_strlen($shift)>80)throw new RuntimeException('Shift Teller wajib diisi, maksimal 80 karakter.');
        if(!in_array($lpm,$lpmOptions,true))throw new RuntimeException('Periode LPM tidak valid.');
        if($action==='generate'){
            if(cutoffHarianSaldoAwal($db,$tanggal)===null)throw new RuntimeException('Saldo awal untuk tanggal jurnal belum tersedia atau Cut Off tanggal sebelumnya belum disetujui. Aktivasi tanggal saja tidak menetapkan saldo awal.');
            jurnalHarianBuat($db,$tanggal,(int)$_SESSION['user_id'],$shift,$lpm);
            $_SESSION['success']='Jurnal Harian tersimpan sebagai draf. Periksa, koreksi bila perlu, dan cetak sebelum Cut Off permanen.';
        }elseif($action==='edit'){
            $journal=jurnalHarianAmbil($db,$tanggal);if(!$journal)throw new RuntimeException('Buat Jurnal Harian terlebih dahulu.');
            jurnalHarianUpdateBaris($db,(int)$journal['id'],(int)($_POST['versi']??0),(int)($_POST['detail_id']??0),$_POST,(int)$_SESSION['user_id'],trim((string)($_POST['alasan']??'')));
            $_SESSION['success']='Koreksi baris jurnal disimpan dan masuk ke riwayat audit.';
        }elseif($action==='correction'){
            $journal=jurnalHarianAmbil($db,$tanggal);if(!$journal)throw new RuntimeException('Buat Jurnal Harian terlebih dahulu.');
            jurnalHarianTambahKoreksi($db,(int)$journal['id'],(int)($_POST['versi']??0),(int)$_SESSION['user_id'],$_POST);
            $_SESSION['success']='Jurnal koreksi ditambahkan dengan pasangan debit-kredit dan alasan audit.';
        }else throw new RuntimeException('Aksi Jurnal Harian tidak valid.');
        header('Location: jurnal_harian.php?tanggal='.rawurlencode($tanggal));exit;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();$journal=jurnalHarianAmbil($db,$tanggal);}
}

if($schemaReady&&!$journal)$journal=jurnalHarianAmbil($db,$tanggal);
if($journal){
    $totals=jurnalHarianHitung($db,(int)$journal['id'],(int)$journal['versi']);
    $summary=$journal['summary'];$currentSource=null;
    try{$currentSource=jurnalHarianSumber($db,$tanggal);}catch(Throwable $e){$currentSource=null;}
    $sourceStale=$currentSource!==null&&$journal['source_signature']!==$currentSource['signature'];
    $distinct=count(array_unique(array_column($journal['details'],'no_jurnal')));
    $auditQuery=$db->prepare('SELECT a.*,u.nama_lengkap FROM teller_jurnal_harian_audit a LEFT JOIN users u ON u.id=a.user_id WHERE a.jurnal_id=? ORDER BY a.id DESC LIMIT 10');
    $auditQuery->execute([(int)$journal['id']]);$auditRows=$auditQuery->fetchAll(PDO::FETCH_ASSOC);
    $accountQuery=$db->prepare('SELECT akun,COALESCE(SUM(debit),0) debit,COALESCE(SUM(kredit),0) kredit FROM teller_jurnal_harian_detail WHERE jurnal_id=? AND versi=? GROUP BY akun ORDER BY akun');
    $accountQuery->execute([(int)$journal['id'],(int)$journal['versi']]);$accountRows=$accountQuery->fetchAll(PDO::FETCH_ASSOC);
}else{$totals=['debit'=>0,'kredit'=>0,'kas_debit'=>0,'kas_kredit'=>0];$sourceStale=false;$distinct=0;$auditRows=[];$accountRows=[];$summary=[];}
$isDraft=$journal&&$journal['status']==='draft'&&($cutoffStatus===false||$cutoffStatus===null||$cutoffStatus==='ditolak');
$effectiveDate=cutoffHarianTanggalSaldoAwal($db,$tanggal);
$saldoAwalJournal=cutoffHarianSaldoAwal($db,$tanggal);
$balanced=abs((float)$totals['debit']-(float)$totals['kredit'])<0.01;
$journalCheck=$journal?jurnalHarianVerifikasi($db,$journal,($saldoAwalJournal??0)+(float)($summary['saldo_kas_bersih']??0)):['valid'=>false,'errors'=>[]];
$canProceed=$isDraft&&cutoffBackdateDiizinkan($db,$tanggal)&&$balanced&&!$sourceStale&&!empty($journalCheck['valid']);
$coop=(string)$db->query('SELECT nama FROM koperasi WHERE id=1')->fetchColumn();
$tellerNama=(string)($_SESSION['nama_lengkap']??'Teller');
$page_title='Jurnal Harian';$pageTitle='Jurnal Harian';$pageSubtitle='Periksa dan arsipkan jurnal sebelum Cut Off permanen';
?>
<!doctype html><html lang="id"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Jurnal Harian - <?= htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8') ?></title>
<?php $uiAssetPrefix='../';include __DIR__.'/layout/assets.php'; ?>
<link rel="stylesheet" href="../assets/css/cutoff-harian.css?v=9">
<style>
.jh-page{max-width:760px;margin:0 auto;padding:24px 18px 44px;background:#f2f5f8;min-height:calc(100vh - 90px);color:#17342d}.jh-page>.card:not(.jh-history-card){min-height:1500px;border:1px solid #ccd5d9;border-radius:0 0 22px 22px;overflow:hidden;background:#fff;box-shadow:0 8px 26px #1232}.jh-banner{background:#07553f;color:#fff;padding:17px 21px 19px}.jh-banner h1{font-size:1.18rem;font-weight:800;letter-spacing:.02em;margin:0 0 3px}.jh-banner p{margin:0;color:#d9f99d;font-size:.82rem}.jh-meta{color:#d9f99d;font-size:.75rem;line-height:1.55;margin-top:7px;font-weight:600}.jh-banner>.d-flex{display:block!important}.jh-actions{display:flex;gap:.45rem;flex-wrap:wrap;margin-top:12px}.jh-actions .btn{font-size:.76rem;padding:.35rem .65rem}.jh-page .card-body{padding:17px 20px 30px}.jh-balance{background:#fff2b5;border-radius:13px;padding:12px 14px;margin:1px 0 14px;font-size:.77rem;color:#352d12}.jh-good{color:#087443;font-weight:800}.jh-bad{color:#b42318;font-weight:700}.jh-journal-table{font-size:.68rem;border:1px solid #d5d9da;table-layout:auto}.jh-journal-table th{background:#07553f!important;color:white!important;text-transform:uppercase;font-size:.61rem;white-space:nowrap;padding:.42rem .35rem!important}.jh-journal-table td{padding:.3rem .35rem!important;vertical-align:middle}.jh-journal-table td:first-child,.jh-journal-table td:nth-child(2){white-space:nowrap}.jh-journal-table input{min-width:52px;width:100%;padding:.24rem .3rem;font-size:.65rem}.jh-journal-table .wide{min-width:120px}.jh-journal-table tr.is-correction td{background:#fee2e2!important;color:#982b2b;font-weight:700}.jh-account-table{font-size:.72rem;border-collapse:separate;border-spacing:0 4px}.jh-account-table td,.jh-account-table th{padding:.42rem .65rem;border:1px solid #e0e3e4}.jh-account-table tbody tr:not(:last-child):not(:first-child) td{background:#fff}.jh-edit-fields{display:none}.jh-edit-fields.is-open{display:table-cell}.jh-freeze{background:#e7f7ee;border:1px solid #9ed9b4;border-radius:12px;padding:12px 16px}.jh-checklist{list-style:none;padding:0;margin:0;font-size:.73rem}.jh-checklist li{margin:4px 0}.jh-checklist li:before{content:'✓';font-weight:800;color:#3c514b;margin-right:8px}.jh-next{display:block;width:100%;background:#09ae68;color:#fff;text-align:center;border:0;border-radius:10px;padding:12px;font-size:.8rem;font-weight:800}.jh-next.disabled{background:#9aa9a1;color:#edf1ef;pointer-events:none}.jh-after-note{text-align:center;display:block;margin-top:5px;color:#777;font-size:.65rem}.jh-audit-tools{margin-top:20px;border-top:1px solid #e1e6e4;padding-top:12px}.jh-audit-tools[open]{padding-bottom:12px}.jh-audit-tools .table-responsive{overflow-x:auto}.jh-audit-tools table{width:100%;table-layout:fixed;font-size:.72rem}.jh-audit-tools th,.jh-audit-tools td{white-space:normal;overflow-wrap:anywhere;vertical-align:top}.jh-audit-tools summary{list-style:none}.jh-audit-tools summary::-webkit-details-marker{display:none}.jh-audit-tools summary:before{content:"+";display:inline-block;width:1.2em;color:#087443}.jh-audit-tools[open] summary:before{content:"−"}.jh-audit-tools summary{cursor:pointer;color:#07553f;font-weight:800;font-size:.78rem}.jh-audit-tools form.row{display:grid;grid-template-columns:repeat(14,minmax(0,1fr));gap:10px;margin:0 0 18px}.jh-audit-tools form.row>[class*="col-lg-"]{width:auto;max-width:none;min-width:0;padding:0;grid-column:span 2}.jh-audit-tools form.row>[class*="col-lg-3"]{grid-column:span 2}.jh-audit-tools form.row>div:nth-of-type(2),.jh-audit-tools form.row>div:nth-of-type(4){grid-column:span 3}.jh-audit-tools form.row>[class*="col-lg-1"]{grid-column:span 2}.jh-audit-tools form.row .form-control{box-sizing:border-box;width:100%;min-width:0}.jh-audit-tools form.row input{padding-left:.55rem;padding-right:.55rem}.jh-audit-tools form.row label{font-size:.8rem;white-space:normal}.jh-audit-tools form.row button{width:100%;white-space:normal}.jh-audit-tools .table-responsive{width:100%;max-width:100%;overflow-x:auto}.jh-audit-tools table{min-width:0}.jh-audit-tools th:first-child{width:22%}.jh-audit-tools th:nth-child(2){width:12%}.jh-audit-tools th:nth-child(3){width:18%}.jh-audit-tools th:last-child{width:48%}@media(max-width:700px){.jh-audit-tools form.row{grid-template-columns:repeat(2,minmax(0,1fr))}.jh-audit-tools form.row>[class*="col-lg-"]{grid-column:span 1!important}.jh-audit-tools form.row>div:nth-of-type(4){grid-column:span 2!important}.jh-audit-tools form.row>[class*="col-lg-1"]{grid-column:span 2!important}}@media(max-width:600px){.jh-page{padding:10px 6px}.jh-page .card-body{padding:12px 10px}.jh-journal-table{min-width:670px}}
</style></head><body>
<?php include __DIR__.'/layout/shell_start.php'; ?>
<main class="jh-page container-fluid py-3" style="max-width:760px">
    <?php if(function_exists('ui_flash'))ui_flash(); ?>
    <?php if($error!==''): ?><div class="alert alert-danger"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
    <?php if($tanggalMundurAktif): ?>
    <div class="card card-body mb-3">
        <label class="form-label fw-bold" for="tanggal-jurnal-aktif">Tanggal Cut Off mundur yang diaktifkan Admin</label>
        <select class="form-select" id="tanggal-jurnal-aktif" onchange="if(this.value) location.href='jurnal_harian.php?tanggal='+encodeURIComponent(this.value)">
            <option value="">Pilih tanggal</option>
            <?php foreach($tanggalMundurAktif as $tanggalAktif): ?><option value="<?= htmlspecialchars($tanggalAktif,ENT_QUOTES,'UTF-8') ?>" <?= $tanggal===$tanggalAktif?'selected':'' ?>><?= htmlspecialchars(cutoffHarianNamaTanggal($tanggalAktif),ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?>
        </select>
        <small class="text-secondary mt-2">Pilih tanggal, lalu buat jurnal dan lanjutkan Cut Off pada tanggal tersebut.</small>
    </div>
    <?php endif; ?>
    <?php if(!$journal): ?>
    <section class="card"><div class="card-body">
        <h1 class="h2">Jurnal Harian · <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggal),ENT_QUOTES,'UTF-8') ?></h1>
        <p><?= htmlspecialchars($coop,ENT_QUOTES,'UTF-8') ?> · Buat jurnal draf dari transaksi hari ini. Draf masih dapat diperbarui dan dikoreksi sebelum dikunci.</p>
        <?php if($effectiveDate===null): ?><div class="alert alert-warning">Saldo awal kas belum tercatat untuk tanggal ini. Aktivasi tanggal Cut Off mundur hanya membuka akses tanggal; Admin perlu memastikan ada saldo awal Rp7.000.000 di menu Saldo Awal Kas dengan tanggal efektif paling lambat <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggal),ENT_QUOTES,'UTF-8') ?>.</div><?php elseif($saldoAwalJournal===null): ?><div class="alert alert-warning">Saldo awal tercatat mulai <?= htmlspecialchars(cutoffHarianNamaTanggal($effectiveDate),ENT_QUOTES,'UTF-8') ?>, tetapi tanggal ini masih terhalang aktivitas atau Cut Off sebelumnya yang belum disetujui.</div><?php endif; ?>
        <form method="post" class="row g-3 align-items-end">
            <?= layananToken() ?><input type="hidden" name="action" value="generate">
            <div class="col-md-5"><label class="form-label" for="shift">Shift Teller</label><input class="form-control" name="shift" id="shift" maxlength="80" value="<?= htmlspecialchars($shift,ENT_QUOTES,'UTF-8') ?>" required></div>
            <div class="col-md-3"><label class="form-label" for="lpm">Periode LPM</label><select class="form-select" name="lpm" id="lpm"><?php foreach($lpmOptions as $option): ?><option value="<?= htmlspecialchars($option,ENT_QUOTES,'UTF-8') ?>" <?= $lpm===$option?'selected':'' ?>><?= htmlspecialchars($option,ENT_QUOTES,'UTF-8') ?></option><?php endforeach; ?></select></div>
            <div class="col-auto"><button class="btn btn-success" type="submit" <?= $saldoAwalJournal===null?'disabled':'' ?>>Buat Jurnal Harian</button></div>
        </form>
    </div></section>
    <?php else: ?>
    <section class="card overflow-hidden">
        <header class="jh-banner"><div class="d-flex justify-content-between gap-3 flex-wrap"><div><h1>JURNAL HARIAN - DETAIL TRANSAKSI</h1><p><?= htmlspecialchars($coop,ENT_QUOTES,'UTF-8') ?></p><div class="jh-meta">Wajib dicek sebelum Cut Off Harian · <?= htmlspecialchars(cutoffHarianNamaTanggal($tanggal),ENT_QUOTES,'UTF-8') ?><br>Teller: <?= htmlspecialchars($tellerNama,ENT_QUOTES,'UTF-8') ?> · Status: <?= $journal['status']==='draft'?'BELUM CUT OFF - Masih bisa edit':($journal['status']==='terkunci'?'CUT OFF PERMANEN - Terkunci':'CUT OFF DISETUJUI ADMIN') ?> · Versi <?= (int)$journal['versi'] ?></div></div><div class="jh-actions"><a class="btn btn-light" target="_blank" href="cetak_jurnal_harian.php?tanggal=<?= rawurlencode($tanggal) ?>"><i class="ti ti-file-type-pdf me-1"></i>Cetak PDF</a><?php if($isDraft): ?><form method="post"><?= layananToken() ?><input type="hidden" name="action" value="generate"><input type="hidden" name="shift" value="<?= htmlspecialchars($shift,ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="lpm" value="<?= htmlspecialchars($lpm,ENT_QUOTES,'UTF-8') ?>"><button class="btn btn-outline-light" type="submit">Perbarui dari Transaksi</button></form><?php endif; ?></div></div></header>
        <div class="card-body">
            <div class="jh-balance"><strong>Total Jurnal Hari Ini: <?= $distinct ?> transaksi</strong> &nbsp;|&nbsp; Debet <?= formatRupiah((float)$totals['debit']) ?> &nbsp;= Kredit <?= formatRupiah((float)$totals['kredit']) ?> &nbsp;|&nbsp; <?= $balanced?'<span class="jh-good">BALANCE ✓</span>':'<span class="jh-bad">BELUM BALANCE</span>' ?><br><?php if($sourceStale): ?><span class="jh-bad">Data transaksi berubah sejak jurnal dibuat. Perbarui jurnal sebelum Cut Off.</span><?php else: ?><small>Jika jurnal belum sesuai, koreksi baris atau perbarui dari transaksi. Setiap perubahan tercatat pada audit.</small><?php endif; ?></strong></div>
            <?php if($cutoffStatus==='terkirim'||$cutoffStatus==='diterima'): ?><div class="jh-freeze mb-3">Jurnal sudah dikirim bersama Cut Off permanen dan terkunci. Pengeditan dibuka kembali hanya jika Admin menolak Cut Off.</div><?php endif; ?>
            <h2 class="h5">DAFTAR JURNAL - URUT WAKTU</h2>
            <?php if($isDraft): foreach($journal['details'] as $formRow): $formId='editJournal'.(int)$formRow['id']; ?><form id="<?= $formId ?>" method="post"><?= layananToken() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="versi" value="<?= (int)$journal['versi'] ?>"><input type="hidden" name="detail_id" value="<?= (int)$formRow['id'] ?>"></form><?php endforeach; endif; ?>
            <div class="table-responsive"><table class="table table-sm table-hover align-middle jh-journal-table"><thead><tr><th>Jam</th><th>No. Jurnal</th><th>Keterangan</th><th class="text-end">Debet</th><th class="text-end">Kredit</th><th>Metode</th><?php if($isDraft): ?><th>Aksi</th><?php endif; ?></tr></thead><tbody>
            <?php foreach($journal['details'] as $row): $formId='editJournal'.(int)$row['id']; ?>
                <tr class="<?= !empty($row['is_koreksi'])?'is-correction':'' ?>">
                    <td><?= htmlspecialchars(substr((string)$row['waktu'],0,5),ENT_QUOTES,'UTF-8') ?></td><td><strong><?= htmlspecialchars((string)$row['no_jurnal'],ENT_QUOTES,'UTF-8') ?></strong></td>
                    <td><?php if($isDraft): ?><input form="<?= $formId ?>" class="form-control form-control-sm wide" name="keterangan" value="<?= htmlspecialchars((string)$row['keterangan'],ENT_QUOTES,'UTF-8') ?>" maxlength="500" required><?php else: ?><?= htmlspecialchars((string)$row['keterangan'],ENT_QUOTES,'UTF-8') ?><?php endif; ?></td>
                    <td class="text-end"><?php if($isDraft): ?><input form="<?= $formId ?>" class="form-control form-control-sm text-end" type="number" name="debit" min="0" step="0.01" value="<?= number_format((float)$row['debit'],2,'.','') ?>"><?php else: ?><?= (float)$row['debit']>0?formatRupiah((float)$row['debit']):'—' ?><?php endif; ?></td>
                    <td class="text-end"><?php if($isDraft): ?><input form="<?= $formId ?>" class="form-control form-control-sm text-end" type="number" name="kredit" min="0" step="0.01" value="<?= number_format((float)$row['kredit'],2,'.','') ?>"><?php else: ?><?= (float)$row['kredit']>0?formatRupiah((float)$row['kredit']):'—' ?><?php endif; ?></td>
                    <td><?php if($isDraft): ?><input form="<?= $formId ?>" class="form-control form-control-sm" name="metode" value="<?= htmlspecialchars((string)$row['metode'],ENT_QUOTES,'UTF-8') ?>" maxlength="50"><?php else: ?><?= htmlspecialchars((string)$row['metode'],ENT_QUOTES,'UTF-8') ?><?php endif; ?></td>
                    <?php if($isDraft): ?><td><input form="<?= $formId ?>" class="form-control form-control-sm mb-1" name="alasan" placeholder="Alasan koreksi" minlength="5" maxlength="500" required><button form="<?= $formId ?>" class="btn btn-sm btn-outline-primary" type="submit">Simpan</button></td><?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>

            <h2 class="h5 mt-4">REKAP JURNAL PER AKUN</h2>
            <div class="table-responsive"><table class="table table-sm table-bordered jh-account-table"><thead><tr><th>Akun</th><th class="text-end">Debet</th><th class="text-end">Kredit</th></tr></thead><tbody><?php foreach($accountRows as $account): ?><tr><td><?= htmlspecialchars((string)$account['akun'],ENT_QUOTES,'UTF-8') ?></td><td class="text-end"><?= formatRupiah((float)$account['debit']) ?></td><td class="text-end"><?= formatRupiah((float)$account['kredit']) ?></td></tr><?php endforeach; ?><tr class="table-light fw-bold"><th>TOTAL</th><th class="text-end"><?= formatRupiah((float)$totals['debit']) ?></th><th class="text-end"><?= formatRupiah((float)$totals['kredit']) ?></th></tr></tbody></table></div>

            <?php if($isDraft): ?>
            <?php endif; ?>
            <details class="jh-audit-tools"><summary class="h5">KOREKSI &amp; RIWAYAT PERUBAHAN</summary><h2 class="h5 mt-3">TAMBAH JURNAL KOREKSI</h2><p class="text-secondary">Koreksi selalu dibuat berpasangan debit-kredit. Untuk memperbaiki sumber transaksi, koreksi transaksi aslinya lalu perbarui jurnal.</p>
            <form method="post" class="row g-2 align-items-end mb-4"><?= layananToken() ?><input type="hidden" name="action" value="correction"><input type="hidden" name="versi" value="<?= (int)$journal['versi'] ?>">
                <div class="col-lg-2"><label class="form-label">Akun debit</label><input class="form-control" name="akun_debit" value="Kas Tunai" maxlength="120" required></div>
                <div class="col-lg-2"><label class="form-label">Akun kredit</label><input class="form-control" name="akun_kredit" value="Piutang Angsuran" maxlength="120" required></div>
                <div class="col-lg-2"><label class="form-label">Nominal</label><input class="form-control" type="number" name="jumlah" min="0.01" step="0.01" required></div>
                <div class="col-lg-3"><label class="form-label">Keterangan</label><input class="form-control" name="keterangan" maxlength="500" required></div>
                <div class="col-lg-2"><label class="form-label">Alasan koreksi</label><input class="form-control" name="alasan" minlength="5" maxlength="500" required></div>
                <div class="col-lg-1"><button class="btn btn-outline-warning" type="submit">Tambah</button></div>
            </form>
            <h2 class="h5">RIWAYAT PERUBAHAN</h2><div class="table-responsive mb-4"><table class="table table-sm"><thead><tr><th>Waktu</th><th>Aksi</th><th>Pelaku</th><th>Catatan</th></tr></thead><tbody><?php foreach($auditRows as $audit): ?><tr><td><?= htmlspecialchars((string)$audit['dibuat_at'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$audit['aksi'],ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)($audit['nama_lengkap']??'Teller'),ENT_QUOTES,'UTF-8') ?></td><td><?= htmlspecialchars((string)$audit['catatan'],ENT_QUOTES,'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div></details>
            <h2 class="h5 mt-4">CHECKLIST SEBELUM CUT OFF</h2>
            <ul class="jh-checklist"><li>Semua jurnal sudah ada bukti (kwitansi / bukti transfer)</li><li>Tidak ada jurnal gantung atau keterangan belum jelas</li><li>Koreksi tidak menghapus jurnal asal dan memiliki jejak audit</li><li>Debet = Kredit, kas fisik cocok dengan jurnal kas</li></ul>
            <?php if($canProceed): ?><a class="jh-next mt-3" href="cutoff_harian.php?tanggal=<?= rawurlencode($tanggal) ?>">JURNAL BALANCE - LANJUT KE CUT OFF HARIAN</a><?php else: ?><button class="jh-next mt-3" type="button" disabled>JURNAL BELUM SIAP UNTUK CUT OFF</button><?php endif; ?>
            <small class="jh-after-note">Setelah Cut Off, jurnal hari ini terkunci dan tidak bisa diedit.</small>
        </div>
    </section>
    <?php endif; ?>
    <section class="card mt-3 jh-history-card"><div class="card-body">
        <h2 class="h5">Riwayat Jurnal Harian</h2>
        <?php if($historyFilterError!==''): ?><div class="alert alert-warning py-2"><?= htmlspecialchars($historyFilterError,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
        <form method="get" class="row g-2 align-items-end mb-3">
            <input type="hidden" name="tanggal" value="<?= htmlspecialchars($tanggal,ENT_QUOTES,'UTF-8') ?>">
            <div class="col-sm-3"><label class="form-label" for="riwayatDari">Dari tanggal</label><input class="form-control" type="date" id="riwayatDari" name="riwayat_dari" value="<?= htmlspecialchars($riwayatDari,ENT_QUOTES,'UTF-8') ?>"></div>
            <div class="col-sm-3"><label class="form-label" for="riwayatSampai">Sampai tanggal</label><input class="form-control" type="date" id="riwayatSampai" name="riwayat_sampai" value="<?= htmlspecialchars($riwayatSampai,ENT_QUOTES,'UTF-8') ?>"></div>
            <div class="col-sm-3"><label class="form-label" for="riwayatStatus">Status jurnal</label><select class="form-select" id="riwayatStatus" name="riwayat_status"><option value="">Semua status</option><option value="draft" <?= $riwayatStatus==='draft'?'selected':'' ?>>Draf</option><option value="terkunci" <?= $riwayatStatus==='terkunci'?'selected':'' ?>>Terkunci</option><option value="diterima" <?= $riwayatStatus==='diterima'?'selected':'' ?>>Disetujui Admin</option></select></div>
            <div class="col-sm-3 d-flex gap-2"><button class="btn btn-success" type="submit">Filter</button><a class="btn btn-outline-secondary" href="jurnal_harian.php">Reset</a></div>
        </form>
        <div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>Tanggal</th><th>Status jurnal</th><th>Status Cut Off</th><th>Versi</th><th></th></tr></thead>
            <tbody><?php foreach($journalHistory as $history): ?>
                <tr>
                    <td><?= htmlspecialchars(cutoffHarianNamaTanggal((string)$history['tanggal']),ENT_QUOTES,'UTF-8') ?></td>
                    <td><?= $history['status']==='draft'?'Draf':($history['status']==='terkunci'?'Terkunci':'Disetujui Admin') ?></td>
                    <td><?php
                        $cutoffStatusValue=(string)($history['cutoff_status']??'');
                        $cutoffBadgeClass=match($cutoffStatusValue){'diterima'=>'text-bg-success','ditolak'=>'text-bg-danger','terkirim'=>'text-bg-warning',default=>'text-bg-secondary'};
                        $cutoffStatusLabel=match($cutoffStatusValue){'diterima'=>'Diterima','ditolak'=>'Ditolak','terkirim'=>'Menunggu Admin',default=>'Belum dikirim'};
                    ?><span class="badge <?= $cutoffBadgeClass ?>"><?= htmlspecialchars($cutoffStatusLabel,ENT_QUOTES,'UTF-8') ?></span></td>
                    <td><?= (int)$history['versi'] ?></td>
                    <td><a class="btn btn-sm btn-outline-success" href="jurnal_harian.php?tanggal=<?= rawurlencode((string)$history['tanggal']) ?>">Lihat jurnal</a></td>
                </tr>
            <?php endforeach; ?><?php if(!$journalHistory): ?><tr><td colspan="5" class="text-center text-secondary py-3">Tidak ada jurnal pada filter ini.</td></tr><?php endif; ?></tbody>
        </table></div>
    </div></section>
</main>
<?php include __DIR__.'/layout/shell_end.php'; ?>
</body></html>
