<?php
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/cutoff_periode_helper.php';
if(!isLoggedIn()||(!isAdmin()&&!isTeller())){http_response_code(403);exit('Akses ditolak.');}

function cutoffPeriodeBadgeStatus(string $status): string
{
    return match($status){
        'diterima'=>'<span class="badge rounded-pill text-bg-success">Disetujui</span>',
        'ditolak'=>'<span class="badge rounded-pill text-bg-danger">Ditolak</span>',
        'terkirim'=>'<span class="badge rounded-pill text-bg-warning">Menunggu Admin</span>',
        default=>'<span class="badge rounded-pill text-bg-secondary">Belum dikirim</span>',
    };
}

$isAdminUser=isAdmin();$type=$cutoffPeriodType??'mingguan';$weekly=$type==='mingguan';
$table=$weekly?'teller_cutoff_mingguan':'teller_closing_bulanan';
$title=$weekly?'Cut Off Mingguan':'Closing Bulanan';
$error='';$success='';$ready=cutoffPeriodeSchemaAda($db);
$today=new DateTimeImmutable(date('Y-m-d'));
$defaultSaturday=$today->modify('saturday this week')->format('Y-m-d');
$selectedSaturday=(string)($_REQUEST['sabtu']??$defaultSaturday);
$selectedMonth=(string)($_REQUEST['bulan']??date('Y-m'));
try{
    if($weekly)$period=cutoffPeriodeMinggu($selectedSaturday);
    else{
        if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$selectedMonth))throw new RuntimeException('Bulan tidak valid.');
        $period=['mulai'=>$selectedMonth.'-01','selesai'=>date('Y-m-t',strtotime($selectedMonth.'-01'))];
    }
}catch(Throwable $e){
    $error=$e->getMessage();$selectedSaturday=$defaultSaturday;$selectedMonth=date('Y-m');
    $period=$weekly?cutoffPeriodeMinggu($defaultSaturday):['mulai'=>$selectedMonth.'-01','selesai'=>date('Y-m-t',strtotime($selectedMonth.'-01'))];
}
if(!$ready)$error='Tabel Cut Off Mingguan/Bulanan belum tersedia. Jalankan MIGRASI_UNIVERSAL.sql.';

if($ready&&$_SERVER['REQUEST_METHOD']==='POST'){
    try{
        layananValidasiToken();$action=(string)($_POST['action']??'');
        if(!$isAdminUser&&$action==='kirim'){
            $note=trim((string)($_POST['catatan']??''));
            if(mb_strlen($note)>1000)throw new RuntimeException('Catatan maksimal 1.000 karakter.');
            if($weekly)cutoffPeriodeKirimMingguan($db,$selectedSaturday,(int)$_SESSION['user_id'],$note);
            else cutoffPeriodeKirimBulanan($db,$selectedMonth,(int)$_SESSION['user_id'],$note);
            $success=$title.' berhasil dikirim ke Admin.';
        }elseif($isAdminUser&&$weekly&&in_array($action,['setujui','tolak'],true)){
            $id=(int)($_POST['id']??0);$reason=trim((string)($_POST['alasan']??''));
            if($id<1)throw new RuntimeException('Data periode tidak valid.');
            if($action==='tolak'&&mb_strlen($reason)<5)throw new RuntimeException('Alasan penolakan minimal 5 karakter.');
            $db->beginTransaction();$q=$db->prepare("SELECT id,status FROM {$table} WHERE id=? FOR UPDATE");$q->execute([$id]);$current=$q->fetch(PDO::FETCH_ASSOC);
            if(!$current||$current['status']!=='terkirim')throw new RuntimeException('Periode tidak ditemukan atau sudah diproses.');
            $newStatus=$action==='setujui'?'diterima':'ditolak';
            $q=$db->prepare("UPDATE {$table} SET status=?,catatan=CONCAT(catatan,?),diterima_oleh=?,diterima_at=NOW() WHERE id=? AND status='terkirim'");
            $q->execute([$newStatus,$action==='tolak'?' | Ditolak: '.$reason:'',(int)$_SESSION['user_id'],$id]);$db->commit();
            $success=$title.($action==='setujui'?' disetujui.':' ditolak.');
        }else throw new RuntimeException('Aksi tidak diizinkan.');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e->getMessage();}
}

$rows=[];$selected=[];$preview=[];
$previewMulai=$period['mulai'];
if($ready){
    if($isAdminUser){
        $rows=$db->query("SELECT p.*,u.nama_lengkap AS nama_teller,a.nama_lengkap AS nama_admin FROM {$table} p LEFT JOIN users u ON u.id=p.teller_id LEFT JOIN users a ON a.id=p.diterima_oleh ORDER BY p.dikirim_at DESC,p.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
    }else{
        $q=$db->prepare("SELECT p.*,u.nama_lengkap AS nama_teller FROM {$table} p LEFT JOIN users u ON u.id=p.teller_id WHERE p.teller_id=? ORDER BY p.dikirim_at DESC,p.id DESC LIMIT 100");
        $q->execute([(int)$_SESSION['user_id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    if($weekly){
        $previewMulai=cutoffPeriodeMulaiOperasional($db,$period,false);
        $q=$db->prepare('SELECT * FROM teller_cutoff_harian WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal');$q->execute([$previewMulai,$period['selesai']]);$preview=$q->fetchAll(PDO::FETCH_ASSOC);
        $selected=cutoffPeriodeAmbilMingguan($db,$selectedSaturday);
    }else{
        $q=$db->prepare('SELECT * FROM teller_cutoff_mingguan WHERE DATE_FORMAT(periode_selesai,\'%Y-%m\')=? ORDER BY periode_selesai');$q->execute([$selectedMonth]);$preview=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT * FROM teller_closing_bulanan WHERE bulan=?');$q->execute([$selectedMonth]);$selected=$q->fetch(PDO::FETCH_ASSOC)?:[];
    }
}
$previewIn=0.0;$previewTransfer=0.0;$previewOut=0.0;
foreach($preview as $item){$previewIn+=(float)($item['total_masuk']??0);$previewTransfer+=(float)($item['transfer_non_tunai']??0);$previewOut+=(float)($item['total_keluar']??0);}
$previewJson=json_encode([$weekly?'cutoff_harian':'cutoff_mingguan'=>$preview],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
$page_title=$title;$pageTitle=$title;$pageSubtitle=$weekly?'Rekap Cut Off Harian Minggu sampai Sabtu':'Rekap Cut Off Mingguan dalam satu bulan';$uiAssetPrefix='../';
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></title><?php include __DIR__.'/layout/assets.php';?>
<link rel="stylesheet" href="../assets/css/cutoff-harian.css?v=10">
<style>.cp-wrap{max-width:1200px;margin:auto;padding:18px}.cp-card{background:#fff;border:1px solid #e2e8e5;border-radius:16px;padding:20px;margin-bottom:16px}.cp-table td,.cp-table th{vertical-align:middle}.cp-muted{color:#64748b;font-size:.9rem}.cp-summary{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;background:#f5f8f7;border-radius:12px;padding:14px}.cp-summary strong{display:block}.cp-summary small{color:#64748b}.cp-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}</style></head>
<body>
<div class="modal fade" id="periodDetailModal" tabindex="-1" aria-labelledby="periodDetailTitle" aria-hidden="true" data-bs-keyboard="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title h5" id="periodDetailTitle">Rincian periode</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button></div>
    <div class="modal-body"><div class="table-responsive"><table class="table table-sm align-middle"><thead id="periodDetailHead"></thead><tbody id="periodDetailBody"></tbody></table></div></div>
    <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button></div>
  </div></div>
</div>
<?php include __DIR__.'/layout/shell_start.php';?><main class="cp-wrap">
<?php if($error):?><div class="alert alert-danger"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></div><?php endif;?>
<?php if($success):?><div class="alert alert-success"><?=htmlspecialchars($success,ENT_QUOTES,'UTF-8')?></div><?php endif;?>
<nav class="cutoff-period-tabs"><a href="cutoff_harian.php">Harian</a><a class="<?=$weekly?'is-active':''?>" href="cutoff_mingguan.php">Mingguan</a><a class="<?=$weekly?'':'is-active'?>" href="cutoff_bulanan.php">Bulanan</a></nav>
<section class="cp-card">
  <h1><?=htmlspecialchars($title,ENT_QUOTES,'UTF-8')?></h1>
  <p class="cp-muted"><?=$weekly?'Pekan mengikuti kalender bulanan: tanggal 1 sampai Sabtu pertama, lalu Minggu–Sabtu. Periode terakhir dapat berakhir pada akhir bulan. Pekan pendek tetap dapat dikirim, mulai dari tanggal saldo awal kas pada pekan pertama.':($isAdminUser?'Riwayat pengajuan bulanan dari Teller. Review dan penguncian periode dilakukan di Laporan Closing.':'Merekap pekan-pekan dalam bulan yang dipilih, termasuk pekan pendek di awal atau akhir bulan. Semua Cut Off Mingguan harus disetujui Admin.')?></p>
  <form method="get" class="row g-3 align-items-end mb-3">
    <?php if($weekly):?><div class="col-md-4"><label class="form-label" for="periodEnd">Tanggal akhir periode (Sabtu / akhir bulan)</label><input id="periodEnd" class="form-control" type="date" name="sabtu" value="<?=htmlspecialchars($selectedSaturday,ENT_QUOTES,'UTF-8')?>" required><small class="form-text">Pilih hari Sabtu atau tanggal terakhir bulan untuk periode pendek.</small></div>
    <?php else:?><div class="col-md-4"><label class="form-label" for="periodMonth">Bulan</label><input id="periodMonth" class="form-control" type="month" name="bulan" value="<?=htmlspecialchars($selectedMonth,ENT_QUOTES,'UTF-8')?>" required></div><?php endif;?>
    <div class="col-auto"><button class="btn btn-outline-success">Tampilkan Rekap</button></div>
  </form>
  <?php if($weekly):?><p><strong>Periode:</strong> <?=htmlspecialchars(cutoffHarianNamaTanggal($period['mulai']),ENT_QUOTES,'UTF-8')?> s.d. <?=htmlspecialchars(cutoffHarianNamaTanggal($period['selesai']),ENT_QUOTES,'UTF-8')?><?php if($previewMulai>$period['mulai']):?><br><strong>Mulai operasional pekan ini:</strong> <?=htmlspecialchars(cutoffHarianNamaTanggal($previewMulai),ENT_QUOTES,'UTF-8')?><?php endif;?></p>
  <?php else:?><p><strong>Periode:</strong> <?=htmlspecialchars($selectedMonth,ENT_QUOTES,'UTF-8')?> · <?=count(cutoffPeriodeTanggalAkhirDalamBulan($selectedMonth))?> pekan</p><?php endif;?>
  <div class="cp-summary mb-3"><div><strong><?=count($preview)?> <?= $weekly?'Cut Off Harian':'Cut Off Mingguan' ?></strong><small>Masuk <?=formatRupiah($previewIn)?> · Transfer <?=formatRupiah($previewTransfer)?> · Keluar <?=formatRupiah($previewOut)?></small></div>
    <button type="button" class="btn btn-outline-success js-period-eye" data-kind="<?=$weekly?'mingguan':'bulanan'?>" data-detail="<?=htmlspecialchars((string)$previewJson,ENT_QUOTES,'UTF-8')?>" <?=!$preview?'disabled':''?>><i class="ti ti-eye me-1" aria-hidden="true"></i>Lihat rincian</button></div>
  <?php if(!$isAdminUser):?><form method="post" class="mt-3"><?=layananToken()?>
    <input type="hidden" name="action" value="kirim"><?php if($weekly):?><input type="hidden" name="sabtu" value="<?=htmlspecialchars($selectedSaturday,ENT_QUOTES,'UTF-8')?>"><?php else:?><input type="hidden" name="bulan" value="<?=htmlspecialchars($selectedMonth,ENT_QUOTES,'UTF-8')?>"><?php endif;?>
    <label class="form-label" for="periodNote">Catatan (opsional)</label><textarea id="periodNote" name="catatan" class="form-control mb-3" maxlength="1000"></textarea>
    <div class="cp-actions"><button class="btn btn-success" <?=($selected&&$selected['status']!=='ditolak')?'disabled':''?>>Kirim <?=$title?> ke Admin</button><?php if($selected):?><span>Status: <?=cutoffPeriodeBadgeStatus((string)$selected['status'])?></span><?php endif;?></div>
  </form><?php endif;?>
</section>

<section class="cp-card"><h2 class="h4 mb-3"><?=$isAdminUser?($weekly?'Pengajuan '.$title:'Riwayat Cut Off Bulanan Teller'):'Riwayat '.$title?></h2><div class="table-responsive">
<table class="table table-hover align-middle cp-table"><thead><tr><th>Periode</th><th>Teller</th><th class="text-end">Masuk</th><th class="text-end">Keluar</th><th class="text-end">Saldo akhir</th><th>Status</th><th>Detail</th><?php if($isAdminUser&&$weekly):?><th>Aksi</th><?php endif;?></tr></thead><tbody>
<?php foreach($rows as $r):$rowJson=json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);?><tr>
  <td><?=$weekly?htmlspecialchars($r['periode_mulai'].' s.d. '.$r['periode_selesai'],ENT_QUOTES,'UTF-8'):htmlspecialchars($r['bulan'],ENT_QUOTES,'UTF-8')?></td>
  <td><?=htmlspecialchars($r['nama_teller']??'Teller',ENT_QUOTES,'UTF-8')?></td><td class="text-end"><?=formatRupiah((float)$r['total_masuk'])?></td><td class="text-end"><?=formatRupiah((float)$r['total_keluar'])?></td><td class="text-end"><?=formatRupiah((float)$r['saldo_akhir'])?></td>
  <td><?=cutoffPeriodeBadgeStatus((string)$r['status'])?><?php if(!empty($r['catatan'])):?><small class="d-block text-secondary"><?=htmlspecialchars($r['catatan'],ENT_QUOTES,'UTF-8')?></small><?php endif;?></td>
  <td><button type="button" class="btn btn-sm btn-outline-secondary js-period-eye" data-kind="<?=$weekly?'mingguan':'bulanan'?>" data-detail="<?=htmlspecialchars((string)$rowJson,ENT_QUOTES,'UTF-8')?>" aria-label="Lihat rincian"><i class="ti ti-eye" aria-hidden="true"></i></button></td>
  <?php if($isAdminUser&&$weekly):?><td><?php if($r['status']==='terkirim'):?><form method="post" class="cp-actions"><?=layananToken()?><input type="hidden" name="id" value="<?=(int)$r['id']?>"><button class="btn btn-sm btn-success" name="action" value="setujui">Setujui</button><input class="form-control form-control-sm" name="alasan" placeholder="Alasan jika ditolak"><button class="btn btn-sm btn-outline-danger" name="action" value="tolak">Tolak</button></form><?php endif;?></td><?php endif;?>
</tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="<?=$isAdminUser&&$weekly?8:7?>" class="text-center text-secondary py-4">Belum ada riwayat.</td></tr><?php endif;?>
</tbody></table></div></section>

</main><?php include __DIR__.'/layout/shell_end.php';?>
<script>
document.addEventListener('click',function(event){var button=event.target.closest('.js-period-eye');if(!button)return;
  var item,summary;try{item=JSON.parse(button.dataset.detail||'{}');summary=item.ringkasan_json?JSON.parse(item.ringkasan_json||'{}'):item;}catch(e){
    document.getElementById('periodDetailTitle').textContent='Rincian tidak dapat dibaca';
    document.getElementById('periodDetailHead').replaceChildren();
    var body=document.getElementById('periodDetailBody');body.replaceChildren();var tr=document.createElement('tr'),cell=document.createElement('td');cell.colSpan=8;cell.className='text-danger';cell.textContent='Data rincian rusak atau formatnya tidak dikenal. Muat ulang halaman.';tr.appendChild(cell);body.appendChild(tr);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('periodDetailModal')).show();return;
  }
  var isWeek=button.dataset.kind==='mingguan';var entries=summary.cutoff_harian||summary.cutoff_mingguan||[];
  var columns=isWeek?['Hari / tanggal','Status','Saldo awal','Masuk','Transfer','Keluar','Kas fisik']:['Pekan','Periode','Status','Saldo awal','Masuk','Transfer','Keluar','Saldo akhir'];
  var head=document.getElementById('periodDetailHead'),body=document.getElementById('periodDetailBody');head.replaceChildren();body.replaceChildren();
  var heading=document.createElement('tr');columns.forEach(function(label){var cell=document.createElement('th');cell.textContent=label;heading.appendChild(cell);});head.appendChild(heading);
  function money(value){return 'Rp '+Number(value||0).toLocaleString('id-ID');}
  function dayAndDate(value){if(!/^\d{4}-\d{2}-\d{2}$/.test(String(value||'')))return value||'—';var date=new Date(value+'T00:00:00');var formatted=new Intl.DateTimeFormat('id-ID',{weekday:'long',day:'numeric',month:'long',year:'numeric'}).format(date);return formatted.charAt(0).toLocaleUpperCase('id-ID')+formatted.slice(1);}
  entries.forEach(function(row,index){var values=isWeek?[dayAndDate(row.tanggal),row.status,money(row.saldo_awal),money(row.total_masuk),money(row.transfer_non_tunai),money(row.total_keluar),money(row.saldo_fisik)]:['Pekan '+(index+1),dayAndDate(row.periode_mulai)+' – '+dayAndDate(row.periode_selesai),row.status,money(row.saldo_awal),money(row.total_masuk),money(row.transfer_non_tunai),money(row.total_keluar),money(row.saldo_akhir)];var tr=document.createElement('tr');values.forEach(function(value,columnIndex){var cell=document.createElement('td');if((isWeek&&columnIndex===1)||(!isWeek&&columnIndex===2)){var badge=document.createElement('span');var state=String(value||'');badge.className='badge rounded-pill '+(state==='diterima'?'text-bg-success':(state==='ditolak'?'text-bg-danger':(state==='terkirim'?'text-bg-warning':'text-bg-secondary')));badge.textContent=state==='diterima'?'Disetujui':(state==='ditolak'?'Ditolak':(state==='terkirim'?'Menunggu Admin':'Belum dikirim'));cell.appendChild(badge);}else cell.textContent=value||'—';tr.appendChild(cell);});body.appendChild(tr);});
  if(!entries.length){var tr=document.createElement('tr'),cell=document.createElement('td');cell.colSpan=columns.length;cell.textContent='Belum ada rincian.';tr.appendChild(cell);body.appendChild(tr);}
  document.getElementById('periodDetailTitle').textContent=isWeek?'Rincian Cut Off Harian':'Rincian Cut Off Mingguan';
  bootstrap.Modal.getOrCreateInstance(document.getElementById('periodDetailModal')).show();
});
</script></body></html>
