<?php
require_once __DIR__.'/../includes/auth.php';
if(!isAdmin()&&!isTeller()){http_response_code(403);exit('Khusus Admin/Teller.');}
require_once __DIR__.'/../includes/pembaruan_helper.php';
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
if($_SERVER['REQUEST_METHOD']==='POST')try{
    layananValidasiToken();
    if(isset($_POST['ajukan_kelompok'])){
        $db->beginTransaction();
        ajukanMutasiKelompokOlehTeller($db,(int)($_POST['anggota_id']??0),(int)($_POST['pinjaman_id']??0),(int)($_POST['kelompok_baru_id']??0),(int)$_SESSION['user_id'],(string)($_POST['alasan']??''));
        $db->commit();$_SESSION['success']='Permohonan pindah kelompok dicatat.';
    }else{
    if(!isAdmin())throw new RuntimeException('Keputusan mutasi hanya dapat dilakukan Admin.');
    $id=(int)($_POST['id']??0);$setuju=isset($_POST['setujui']);$catatan=trim((string)($_POST['catatan']??''));$db->beginTransaction();
    $tgl=putuskanMutasiHariAngsuran($db,$id,(int)$_SESSION['user_id'],$setuju,$catatan);
    $q=$db->prepare('SELECT jenis,pinjaman_id FROM pengajuan_mutasi_angsuran WHERE id=?');$q->execute([$id]);$mutasi=$q->fetch(PDO::FETCH_ASSOC);
    if($setuju&&$mutasi&&$mutasi['jenis']==='hari'){
        perbaruiJadwalHariLibur($db,(int)$mutasi['pinjaman_id']);
        $q=$db->prepare("SELECT MIN(tanggal_jatuh_tempo) FROM angsuran WHERE pinjaman_id=? AND status<>'lunas'");$q->execute([(int)$mutasi['pinjaman_id']]);$tgl=$q->fetchColumn()?:$tgl;
        $db->prepare('UPDATE pengajuan_mutasi_angsuran SET tanggal_efektif=? WHERE id=?')->execute([$tgl,$id]);
    }
    $db->commit();$_SESSION['success']=$setuju?'Permohonan disetujui. Tanggal efektif: '.$tgl:'Permohonan ditolak.';
    }
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$_SESSION['error']=$e->getMessage();}
if($_SERVER['REQUEST_METHOD']==='POST'){header('Location: mutasi_angsuran.php');exit;}
$kelompokAktif=$db->query("SELECT id,kode,nama FROM kelompok_angsuran WHERE status='aktif' ORDER BY nama")->fetchAll(PDO::FETCH_ASSOC);
$pinjamanKelompok=$db->query("SELECT p.id,p.kode_pinjaman,p.anggota_id,a.nama_lengkap,p.kelompok_angsuran_id,k.nama kelompok_nama,
 SUM(CASE WHEN ag.tanggal_jatuh_tempo<=CURDATE() AND ag.status<>'lunas' AND ag.jumlah_terbayar<ag.jumlah_angsuran-0.005 THEN 1 ELSE 0 END) jatuh_tempo
 FROM pinjaman p JOIN anggota a ON a.id=p.anggota_id JOIN angsuran ag ON ag.pinjaman_id=p.id LEFT JOIN kelompok_angsuran k ON k.id=p.kelompok_angsuran_id
 WHERE p.status IN ('aktif','macet') GROUP BY p.id ORDER BY a.nama_lengkap")->fetchAll(PDO::FETCH_ASSOC);
$rows=$db->query("SELECT m.*,a.nama_lengkap,p.kode_pinjaman,p.frekuensi,kl.nama kelompok_lama,kb.nama kelompok_baru FROM pengajuan_mutasi_angsuran m JOIN anggota a ON a.id=m.anggota_id JOIN pinjaman p ON p.id=m.pinjaman_id LEFT JOIN kelompok_angsuran kl ON kl.id=m.kelompok_lama_id LEFT JOIN kelompok_angsuran kb ON kb.id=m.kelompok_baru_id ORDER BY m.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mutasi Kelompok dan Hari Angsuran</title><?php $uiAssetPrefix='../';include __DIR__.'/../includes/layout/assets.php';?></head><body><?php include __DIR__.'/../includes/layout/shell_start.php';?><div class="ui-tx-page"><h1>Mutasi Kelompok dan Hari Angsuran</h1><?php ui_flash();?><div>
<?php if(isTeller()):?><section class="card card-body mb-4"><h2 class="h5">Buat permohonan pindah kelompok</h2><form method="post" class="row g-3"><?=layananToken()?><input type="hidden" name="ajukan_kelompok" value="1"><div class="col-md-4"><label class="form-label">Pinjaman</label><select name="pinjaman_id" id="pinjamanMutasi" class="form-select" required><option value="">Pilih pinjaman</option><?php foreach($pinjamanKelompok as $p):?><option value="<?=(int)$p['id']?>" data-anggota="<?=(int)$p['anggota_id']?>" <?=(int)$p['jatuh_tempo']>0?'disabled':''?>><?=htmlspecialchars($p['nama_lengkap'].' · '.$p['kode_pinjaman'].' · kelompok '.($p['kelompok_nama']?:'belum ada').((int)$p['jatuh_tempo']>0?' · lunasi angsuran jatuh tempo':''))?></option><?php endforeach?></select><input type="hidden" name="anggota_id" id="anggotaMutasi"></div><div class="col-md-4"><label class="form-label">Kelompok tujuan</label><select name="kelompok_baru_id" class="form-select" required><option value="">Pilih kelompok</option><?php foreach($kelompokAktif as $k):?><option value="<?=(int)$k['id']?>"><?=htmlspecialchars($k['kode'].' · '.$k['nama'])?></option><?php endforeach?></select></div><div class="col-md-4"><label class="form-label">Alasan</label><input name="alasan" class="form-control" minlength="5" maxlength="2000" required></div><div class="col-12"><button class="btn btn-primary">Ajukan pindah kelompok</button></div></form></section><?php endif;?>
<div class="card"><div class="table-responsive"><table class="table table-striped align-middle mb-0"><thead><tr><th>Anggota</th><th>Pinjaman</th><th>Jenis</th><th>Perubahan</th><th>Alasan</th><th>Diajukan</th><th>Status / keputusan</th></tr></thead><tbody><?php foreach($rows as $r):$perubahan=$r['jenis']==='hari'?labelHariAngsuran($r['hari_lama']).' → '.labelHariAngsuran($r['hari_baru']):($r['kelompok_lama']?:'Belum ada kelompok').' → '.($r['kelompok_baru']?:'Kelompok tidak tersedia');?><tr><td><?=htmlspecialchars($r['nama_lengkap'])?></td><td><?=htmlspecialchars($r['kode_pinjaman'].' · '.$r['frekuensi'])?></td><td><?=htmlspecialchars($r['jenis']==='hari'?'Hari':'Kelompok')?></td><td><?=htmlspecialchars($perubahan)?></td><td><?=nl2br(htmlspecialchars($r['alasan']))?></td><td><?=htmlspecialchars($r['diajukan_pada'])?></td><td><?php if($r['status']==='menunggu'&&isAdmin()):?><form method="post" class="d-flex flex-column gap-2"><?=layananToken()?><input type="hidden" name="id" value="<?=(int)$r['id']?>"><input name="catatan" class="form-control form-control-sm" maxlength="2000" placeholder="Catatan (opsional)"><div class="d-flex gap-2"><button class="btn btn-sm btn-success" name="setujui" value="1" onclick="return confirm('Setujui permohonan mutasi ini?')">Setujui</button><button class="btn btn-sm btn-outline-danger" name="tolak" value="1">Tolak</button></div></form><?php else:?><?=htmlspecialchars($r['status'].' · efektif '.($r['tanggal_efektif']??'—'))?><div class="small text-muted"><?=htmlspecialchars($r['catatan_admin']??'')?></div><?php endif?></td></tr><?php endforeach?></tbody></table></div><?php if(!$rows):?><div class="card-body text-muted">Belum ada permohonan.</div><?php endif?></div></div><?php if(isTeller()):?><script>document.getElementById('pinjamanMutasi').addEventListener('change',function(){document.getElementById('anggotaMutasi').value=this.selectedOptions[0]?.dataset.anggota||'';});</script><?php endif;?></div><?php include __DIR__.'/../includes/layout/shell_end.php';?></body></html>
