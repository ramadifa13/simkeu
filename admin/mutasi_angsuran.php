<?php
require_once __DIR__.'/../includes/auth.php';
if(!isAdmin()&&!isTeller()){http_response_code(403);exit('Khusus Admin/Teller.');}
require_once __DIR__.'/../includes/pembaruan_helper.php';
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
if($_SERVER['REQUEST_METHOD']==='POST')try{
    layananValidasiToken();
    if(isset($_POST['ajukan_kelompok'])||isset($_POST['ajukan_hari'])){
        if(!isTeller())throw new RuntimeException('Permohonan mutasi angsuran hanya dapat diajukan Teller.');
        $db->beginTransaction();
        if(isset($_POST['ajukan_hari'])){
            ajukanMutasiHariAngsuran($db,(int)($_POST['anggota_id']??0),(int)($_POST['pinjaman_id']??0),(int)($_POST['hari_baru']??0),(int)$_SESSION['user_id'],(string)($_POST['alasan']??''));
            $jenisPesan='hari angsuran';
        }else{
            ajukanMutasiKelompokOlehTeller($db,(int)($_POST['anggota_id']??0),(int)($_POST['pinjaman_id']??0),(int)($_POST['kelompok_baru_id']??0),(int)$_SESSION['user_id'],(string)($_POST['alasan']??''));
            $jenisPesan='kelompok';
        }
        $db->commit();$_SESSION['success']='Permohonan pindah '.$jenisPesan.' dicatat.';
    }else{
    if(!isAdmin())throw new RuntimeException('Keputusan mutasi hanya dapat dilakukan Admin.');
    $id=(int)($_POST['id']??0);$setuju=isset($_POST['setujui']);$catatan=trim((string)($_POST['catatan']??''));$db->beginTransaction();
    $q=$db->prepare('SELECT jenis,pinjaman_id FROM pengajuan_mutasi_angsuran WHERE id=?');$q->execute([$id]);$mutasi=$q->fetch(PDO::FETCH_ASSOC);
    if(!$mutasi)throw new RuntimeException('Permohonan mutasi tidak ditemukan.');
    $tgl=$mutasi['jenis']==='kelompok'
        ?putuskanMutasiKelompokOlehAdmin($db,$id,(int)$_SESSION['user_id'],$setuju,$catatan)
        :putuskanMutasiHariAngsuran($db,$id,(int)$_SESSION['user_id'],$setuju,$catatan);
    if($setuju&&$mutasi&&$mutasi['jenis']==='hari'){
        perbaruiJadwalHariLibur($db,(int)$mutasi['pinjaman_id']);
        $q=$db->prepare("SELECT MIN(tanggal_jatuh_tempo) FROM angsuran WHERE pinjaman_id=? AND status<>'lunas'");$q->execute([(int)$mutasi['pinjaman_id']]);$tgl=$q->fetchColumn()?:$tgl;
        $db->prepare('UPDATE pengajuan_mutasi_angsuran SET tanggal_efektif=? WHERE id=?')->execute([$tgl,$id]);
    }
    $db->commit();$_SESSION['success']=$setuju?'Permohonan disetujui. Tanggal efektif: '.formatTanggalUi($tgl):'Permohonan ditolak.';
    }
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$_SESSION['error']=$e->getMessage();}
if($_SERVER['REQUEST_METHOD']==='POST'){header('Location: mutasi_angsuran.php');exit;}
$kelompokAktif=$db->query("SELECT id,kode,nama FROM kelompok_angsuran WHERE status='aktif' ORDER BY nama")->fetchAll(PDO::FETCH_ASSOC);
$emailUserColumn=(int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='email'")->fetchColumn()>0?'u.email':'NULL';$pinjamanKelompok=$db->query("SELECT p.id,p.kode_pinjaman,p.anggota_id,p.frekuensi,p.tanggal_pencairan,p.kelompok_angsuran_id,a.kode_anggota,a.nama_lengkap,a.status status_anggota,a.tempat_lahir,a.tanggal_lahir,a.pekerjaan,a.jenis_kelamin,a.telepon,a.alamat,{$emailUserColumn} email,u.username,k.nama kelompok_nama,pp.hari_angsuran,
 SUM(CASE WHEN ag.tanggal_jatuh_tempo<=CURDATE() AND ag.status<>'lunas' AND ag.jumlah_terbayar<ag.jumlah_angsuran-0.005 THEN 1 ELSE 0 END) jatuh_tempo,
 SUM(CASE WHEN YEARWEEK(ag.tanggal_jatuh_tempo,1)=YEARWEEK(CURDATE(),1) AND ag.status<>'lunas' AND ag.jumlah_terbayar<ag.jumlah_angsuran-0.005 THEN 1 ELSE 0 END) belum_bayar_minggu_ini,
 SUM(CASE WHEN DATE(ag.tanggal_jatuh_tempo)=CURDATE() THEN 1 ELSE 0 END) tagihan_hari_ini,
 SUM(CASE WHEN DATE(ag.tanggal_jatuh_tempo)=CURDATE() AND ag.status<>'lunas' AND ag.jumlah_terbayar<ag.jumlah_angsuran-0.005 THEN 1 ELSE 0 END) belum_bayar_hari_ini,
 SUM(CASE WHEN YEARWEEK(ag.tanggal_jatuh_tempo,1)=YEARWEEK(CURDATE(),1) THEN 1 ELSE 0 END) tagihan_minggu_ini
 FROM pinjaman p JOIN anggota a ON a.id=p.anggota_id JOIN users u ON u.id=a.user_id JOIN pengajuan_pinjaman pp ON pp.id=p.pengajuan_id JOIN angsuran ag ON ag.pinjaman_id=p.id LEFT JOIN kelompok_angsuran k ON k.id=p.kelompok_angsuran_id
 WHERE p.status IN ('aktif','macet') GROUP BY p.id ORDER BY a.nama_lengkap")->fetchAll(PDO::FETCH_ASSOC);
$fotoNasabahMap=fotoNasabahAnggotaMap($db,array_column($pinjamanKelompok,'anggota_id'));
$rows=$db->query("SELECT m.*,a.kode_anggota,a.nama_lengkap,a.pekerjaan,a.jenis_kelamin,a.telepon,p.kode_pinjaman,p.frekuensi,p.tanggal_pencairan,pp.hari_angsuran,kl.nama kelompok_lama,kb.nama kelompok_baru, (SELECT CASE WHEN COUNT(*)=0 THEN 'tidak_ada' WHEN SUM(CASE WHEN x.tanggal_jatuh_tempo<=CURDATE() AND x.status<>'lunas' AND x.jumlah_terbayar<x.jumlah_angsuran-0.005 THEN 1 ELSE 0 END)>0 THEN 'belum_bayar' ELSE 'sudah_bayar' END FROM angsuran x WHERE x.pinjaman_id=p.id AND YEARWEEK(x.tanggal_jatuh_tempo,1)=YEARWEEK(CURDATE(),1)) status_minggu_ini FROM pengajuan_mutasi_angsuran m JOIN anggota a ON a.id=m.anggota_id JOIN pinjaman p ON p.id=m.pinjaman_id JOIN pengajuan_pinjaman pp ON pp.id=p.pengajuan_id LEFT JOIN kelompok_angsuran kl ON kl.id=m.kelompok_lama_id LEFT JOIN kelompok_angsuran kb ON kb.id=m.kelompok_baru_id ORDER BY m.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Mutasi Kelompok dan Hari Angsuran</title><?php $uiAssetPrefix='../';include __DIR__.'/../includes/layout/assets.php';?></head><body><?php include __DIR__.'/../includes/layout/shell_start.php';?><div class="ui-tx-page ui-mutasi-page"><header class="ui-dash-header"><div class="ui-dash-header-icon ui-tx-icon-angsuran" aria-hidden="true"><i class="ti ti-calendar-cog"></i></div><div class="ui-dash-header-copy"><p class="ui-dash-eyebrow mb-0">Pinjaman</p><h1 class="ui-dash-title">Mutasi Kelompok dan Hari Angsuran</h1><p class="ui-dash-meta mb-0">Ajukan perubahan hari angsuran atau kelompok dan pantau keputusan Admin.</p></div></header><?php ui_flash();?>
<?php if(isTeller()):?>
<section class="card ui-dash-panel mb-3"><div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-calendar-plus" aria-hidden="true"></i>Ajukan pindah hari angsuran</span><span class="ui-dash-sec-note">Khusus Teller</span></div><div class="card-body"><p class="text-muted mb-3">Pilih pinjaman untuk membuka detail lengkap nasabah dan status pembayaran minggu ini. Tagihan jatuh tempo dan angsuran minggu ini harus lunas sebelum diajukan ke Admin.</p>
    <form method="post" class="row g-3" id="formPindahHari">
        <?=layananToken()?>
        <input type="hidden" name="ajukan_hari" value="1">
        <div class="col-md-4">
            <label class="form-label" for="pinjamanHari">Pinjaman / nasabah</label>
            <select name="pinjaman_id" id="pinjamanHari" class="form-select" required>
                <option value="">Pilih pinjaman</option>
                <?php foreach($pinjamanKelompok as $p): ?>
                <option value="<?=(int)$p['id']?>"
                    data-anggota="<?=(int)$p['anggota_id']?>"
                    data-nama="<?=htmlspecialchars($p['nama_lengkap'],ENT_QUOTES,'UTF-8')?>"
                    data-kode-anggota="<?=htmlspecialchars($p['kode_anggota']??'',ENT_QUOTES,'UTF-8')?>"
                    data-status-anggota="<?=htmlspecialchars($p['status_anggota']??'',ENT_QUOTES,'UTF-8')?>"
                    data-pekerjaan="<?=htmlspecialchars($p['pekerjaan']??'',ENT_QUOTES,'UTF-8')?>"
                    data-gender="<?=htmlspecialchars($p['jenis_kelamin']??'',ENT_QUOTES,'UTF-8')?>"
                    data-tempat-lahir="<?=htmlspecialchars($p['tempat_lahir']??'',ENT_QUOTES,'UTF-8')?>"
                    data-tanggal-lahir="<?=htmlspecialchars(!empty($p['tanggal_lahir'])?formatTanggalUi($p['tanggal_lahir']):'',ENT_QUOTES,'UTF-8')?>"
                    data-foto="<?=htmlspecialchars(!empty($fotoNasabahMap[(int)$p['anggota_id']])&&fotoFileAda($fotoNasabahMap[(int)$p['anggota_id']])?urlFoto($fotoNasabahMap[(int)$p['anggota_id']]):'',ENT_QUOTES,'UTF-8')?>"
                    data-email="<?=htmlspecialchars($p['email']??'',ENT_QUOTES,'UTF-8')?>"
                    data-username="<?=htmlspecialchars($p['username']??'',ENT_QUOTES,'UTF-8')?>"
                    data-alamat="<?=htmlspecialchars($p['alamat']??'',ENT_QUOTES,'UTF-8')?>"
                    data-kode-pinjaman="<?=htmlspecialchars($p['kode_pinjaman'],ENT_QUOTES,'UTF-8')?>"
                    data-frekuensi="<?=htmlspecialchars($p['frekuensi'],ENT_QUOTES,'UTF-8')?>"
                    data-cair="<?=htmlspecialchars(!empty($p['tanggal_pencairan'])?formatTanggalUi($p['tanggal_pencairan']):'',ENT_QUOTES,'UTF-8')?>"
                    data-telepon="<?=htmlspecialchars($p['telepon']??'',ENT_QUOTES,'UTF-8')?>"
                    data-hari="<?=htmlspecialchars(labelHariAngsuran($p['hari_angsuran']),ENT_QUOTES,'UTF-8')?>"
                    data-hari-angka="<?=(int)$p['hari_angsuran']?>"
                    data-tunggakan="<?=(int)$p['jatuh_tempo']?>"
                    data-minggu="<?=(int)$p['belum_bayar_minggu_ini']?>"
                    data-tagihan-hari="<?=(int)$p['tagihan_hari_ini']?>"
                    data-belum-hari="<?=(int)$p['belum_bayar_hari_ini']?>"
                    data-tagihan-minggu="<?=(int)$p['tagihan_minggu_ini']?>">
                    <?=htmlspecialchars($p['nama_lengkap'].' - '.$p['kode_pinjaman'].' - '.labelHariAngsuran($p['hari_angsuran']))?>
                </option>
                <?php endforeach; ?>
            </select>
            <input type="hidden" name="anggota_id" id="anggotaHari">
            <button type="button" class="btn btn-sm btn-outline-info mt-2" id="bukaDetailPindahHari" disabled><i class="ti ti-id-badge-2 me-1"></i>Lihat detail nasabah</button>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="hariBaru">Hari baru</label>
            <select name="hari_baru" id="hariBaru" class="form-select" required>
                <option value="">Pilih hari</option>
                <?php foreach(daftarHariAngsuran() as $n=>$label): ?><option value="<?=$n?>"><?=htmlspecialchars($label)?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-5">
            <label class="form-label" for="alasanPindahHari">Alasan</label>
            <input name="alasan" id="alasanPindahHari" class="form-control" minlength="5" maxlength="2000" required>
        </div>
        <div class="col-12"><button class="btn btn-primary" id="btnAjukanHari" disabled>Ajukan pindah angsuran</button></div>
    </form></div></section><div class="modal fade ui-mutasi-detail-modal" id="detailPindahHariModal" tabindex="-1" aria-labelledby="detailPindahHariTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content ui-tx-modal">
            <div class="modal-header">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <span class="ui-mutasi-modal-icon"><i class="ti ti-user-search" aria-hidden="true"></i></span>
                    <div class="min-w-0"><p class="ui-dash-eyebrow mb-1">Pindah hari angsuran</p><h2 class="modal-title h5 mb-0" id="detailPindahHariTitle">Informasi lengkap nasabah</h2></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body ui-mutasi-detail-body p-3 p-md-4">
                <div class="ui-mutasi-information-layout"><aside class="ui-mutasi-sidebar"><section class="ui-mutasi-profile-hero" aria-label="Identitas nasabah">
                    <div class="ui-mutasi-identity"><span class="ui-mutasi-avatar" id="detailAvatar"><span id="detailInisial">?</span></span><div class="min-w-0"><p class="ui-mutasi-eyebrow mb-1">Profil anggota</p><h3 class="ui-mutasi-name" id="detailNama">—</h3><div class="ui-mutasi-chips"><span id="detailKodeAnggota">—</span><span id="detailStatusAnggota">—</span></div></div></div>
                    <div class="ui-mutasi-identity-meta"><div><span>No. HP</span><strong id="detailHeroTelepon">—</strong></div><div><span>Bergabung sejak pencairan</span><strong id="detailHeroCair">—</strong></div></div>
                </section><nav class="ui-mutasi-information-nav" aria-label="Bagian informasi"><span><i class="ti ti-id" aria-hidden="true"></i>Informasi pribadi</span><span><i class="ti ti-calendar-dollar" aria-hidden="true"></i>Informasi angsuran</span></nav></aside><div class="ui-mutasi-information-content">
                <section class="ui-mutasi-information-section">
                    <div class="ui-dash-sec"><h3 class="ui-dash-sec-title"><i class="ti ti-id" aria-hidden="true"></i>Informasi pribadi</h3></div>
                    <dl class="ui-agt-dl ui-mutasi-personal-grid mb-0">
                        <?php foreach([['tempatTanggalLahir','Tempat lahir'],['pekerjaan','Pekerjaan'],['gender','Jenis kelamin'],['username','Username'],['alamat','Alamat']] as [$id,$label]): ?>
                        <div class="<?= $id==='alamat'?'is-full':'' ?>"><dt><?=htmlspecialchars($label)?></dt><dd id="detail<?=ucfirst($id)?>">—</dd></div>
                        <?php endforeach; ?>
                    </dl>
                </section>
                <section class="ui-mutasi-information-section">
                    <div class="ui-dash-sec"><h3 class="ui-dash-sec-title"><i class="ti ti-calendar-dollar" aria-hidden="true"></i>Informasi angsuran</h3></div>
                    <div class="ui-agt-modal-kpis ui-mutasi-loan-grid">

                        <div><span>Pinjaman</span><strong id="detailKodePinjaman">—</strong></div>
                        <div><span>Tanggal pencairan</span><strong id="detailTanggalCair">—</strong></div>
                        <div><span>Hari angsuran saat ini</span><strong id="detailHariAngsuran">—</strong></div>
                        <div><span>Frekuensi</span><strong id="detailFrekuensi">—</strong></div>
                        <div><span>Jatuh tempo hari ini</span><strong id="statusJatuhTempoHariIni">—</strong></div>
                        <div><span>Angsuran minggu ini</span><strong id="statusAngsuranMingguIni">—</strong></div>
                    </div>
                </section>
                </div></div>
                <div class="ui-mutasi-eligibility is-neutral" id="alertKelayakanPindahHari" role="status" aria-live="polite"><span class="ui-mutasi-eligibility-icon"><i class="ti ti-info-circle" aria-hidden="true"></i></span><div><strong>Pilih pinjaman</strong><p class="mb-0">Status pembayaran dan kelayakan pengajuan akan ditampilkan di sini.</p></div></div>
            </div>
            <div class="modal-footer ui-mutasi-detail-footer"><span class="ui-mutasi-footer-hint"><i class="ti ti-lock-check" aria-hidden="true"></i>Pengajuan diteruskan ke Admin untuk ditinjau.</span><div class="ui-mutasi-footer-actions"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Tutup</button><button type="button" class="btn btn-success" id="lanjutAjukanHari" data-bs-dismiss="modal" hidden><i class="ti ti-arrow-right me-1" aria-hidden="true"></i>Lanjut ke pengajuan</button></div></div>
        </div>
    </div>
</div>
<section class="card ui-dash-panel mb-3"><div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-users-group" aria-hidden="true"></i>Ajukan pindah kelompok</span><span class="ui-dash-sec-note">Khusus Teller</span></div><div class="card-body"><form method="post" class="row g-3"><?=layananToken()?><input type="hidden" name="ajukan_kelompok" value="1"><div class="col-md-4"><label class="form-label">Pinjaman</label><select name="pinjaman_id" id="pinjamanMutasi" class="form-select" required><option value="">Pilih pinjaman</option><?php foreach($pinjamanKelompok as $p):?><option value="<?=(int)$p['id']?>" data-anggota="<?=(int)$p['anggota_id']?>" <?=(int)$p['jatuh_tempo']>0?'disabled':''?>><?=htmlspecialchars($p['nama_lengkap'].' - '.$p['kode_pinjaman'].' - kelompok '.($p['kelompok_nama']?:'belum ada').((int)$p['jatuh_tempo']>0?' - lunasi angsuran jatuh tempo':''))?></option><?php endforeach?></select><input type="hidden" name="anggota_id" id="anggotaMutasi"></div><div class="col-md-4"><label class="form-label">Kelompok tujuan</label><select name="kelompok_baru_id" class="form-select" required><option value="">Pilih kelompok</option><?php foreach($kelompokAktif as $k):?><option value="<?=(int)$k['id']?>"><?=htmlspecialchars($k['kode'].' - '.$k['nama'])?></option><?php endforeach?></select></div><div class="col-md-4"><label class="form-label">Alasan</label><input name="alasan" class="form-control" minlength="5" maxlength="2000" required></div><div class="col-12"><button class="btn btn-outline-primary">Ajukan pindah kelompok</button></div></form></div></section><?php endif;?><section class="card ui-dash-panel mb-0 ui-mutasi-history">
    <div class="card-header ui-dash-sec">
        <span class="ui-dash-sec-title"><i class="ti ti-list-check" aria-hidden="true"></i>Riwayat permohonan mutasi</span>
        <span class="ui-dash-sec-note"><?=count($rows)?> permohonan</span>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 ui-mutasi-history-table">
            <thead><tr><th>Anggota</th><th>Pinjaman</th><th>Jenis</th><th>Perubahan</th><th>Alasan</th><th>Diajukan</th><th>Status / keputusan</th></tr></thead>
            <tbody>
            <?php foreach($rows as $r):
                $jenisLabel=$r['jenis']==='hari'?'Pindah hari':'Pindah kelompok';
                $perubahan=$r['jenis']==='hari'
                    ?labelHariAngsuran($r['hari_lama']).' → '.labelHariAngsuran($r['hari_baru'])
                    :($r['kelompok_lama']?:'Belum ada kelompok').' → '.($r['kelompok_baru']?:'Kelompok tidak tersedia');
                $statusClass=$r['status']==='disetujui'?'bg-success-lt':($r['status']==='ditolak'?'bg-danger-lt':'bg-warning-lt');
            ?>
                <tr>
                    <td><div class="ui-mutasi-member-cell"><strong><?=htmlspecialchars($r['nama_lengkap'])?></strong><small><?=htmlspecialchars($r['kode_anggota']?:'Kode anggota tidak tersedia')?></small></div></td>
                    <td><strong><?=htmlspecialchars($r['kode_pinjaman'])?></strong><small class="d-block text-muted"><?=htmlspecialchars($r['frekuensi'])?></small></td>
                    <td><span class="badge bg-primary-lt"><?=htmlspecialchars($jenisLabel)?></span></td>
                    <td><span class="ui-mutasi-change"><?=htmlspecialchars($perubahan)?></span></td>
                    <td><span class="ui-mutasi-reason"><?=nl2br(htmlspecialchars($r['alasan']))?></span></td>
                    <td><time datetime="<?=htmlspecialchars($r['diajukan_pada'],ENT_QUOTES,'UTF-8')?>"><?=htmlspecialchars(formatTanggalUi($r['diajukan_pada'],true))?></time></td>
                    <td>
                        <div class="ui-mutasi-status-cell">
                            <span class="badge <?=$statusClass?>"><?=htmlspecialchars(ucfirst($r['status']))?></span>
                            <?php if($r['status']==='menunggu'&&isAdmin()): ?>
                            <button type="button" class="btn btn-sm btn-outline-primary ui-mutasi-review"
                                data-id="<?=(int)$r['id']?>"
                                data-nama="<?=htmlspecialchars($r['nama_lengkap'],ENT_QUOTES,'UTF-8')?>"
                                data-kode-anggota="<?=htmlspecialchars($r['kode_anggota']??'',ENT_QUOTES,'UTF-8')?>"
                                data-pinjaman="<?=htmlspecialchars($r['kode_pinjaman'],ENT_QUOTES,'UTF-8')?>"
                                data-jenis="<?=htmlspecialchars($jenisLabel,ENT_QUOTES,'UTF-8')?>"
                                data-perubahan="<?=htmlspecialchars($perubahan,ENT_QUOTES,'UTF-8')?>"
                                data-angsuran-sebelumnya="<?=htmlspecialchars($r['jenis']==='hari'?labelHariAngsuran($r['hari_lama']):'Tidak berlaku untuk pindah kelompok',ENT_QUOTES,'UTF-8')?>"
                                data-alasan="<?=htmlspecialchars($r['alasan'],ENT_QUOTES,'UTF-8')?>"
                                data-diajukan="<?=htmlspecialchars(formatTanggalUi($r['diajukan_pada'],true),ENT_QUOTES,'UTF-8')?>">
                                <i class="ti ti-gavel me-1" aria-hidden="true"></i>Tinjau
                            </button>
                            <?php else: ?>
                                <?php if(!empty($r['tanggal_efektif'])): ?><small class="text-muted">Efektif <?=htmlspecialchars(formatTanggalUi($r['tanggal_efektif']))?></small><?php endif; ?>
                                <?php if(!empty($r['catatan_admin'])): ?><small class="text-muted"><?=htmlspecialchars($r['catatan_admin'])?></small><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if(!$rows): ?><div class="card-body text-center text-muted py-4"><i class="ti ti-inbox d-block fs-2 mb-2" aria-hidden="true"></i>Belum ada permohonan mutasi.</div><?php endif; ?>
</section>

<?php if(isAdmin()): ?>
<div class="modal fade ui-mutasi-decision-modal" id="modalKeputusanMutasi" tabindex="-1" aria-labelledby="modalKeputusanMutasiTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content ui-tx-modal">
            <div class="modal-header">
                <div class="d-flex align-items-center gap-3 min-w-0">
                    <span class="ui-mutasi-modal-icon"><i class="ti ti-gavel" aria-hidden="true"></i></span>
                    <div class="min-w-0"><p class="ui-dash-eyebrow mb-1">TINJAU PERMOHONAN</p><h2 class="modal-title h5 mb-0" id="modalKeputusanMutasiTitle">Keputusan mutasi angsuran</h2><p class="ui-mutasi-decision-subtitle mb-0">Periksa detail dan perubahan sebelum memberikan keputusan.</p></div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <form method="post">
                <?=layananToken()?>
                <input type="hidden" name="id" id="keputusanMutasiId">
                <div class="modal-body ui-mutasi-decision-body">
                    <section class="ui-mutasi-decision-section" aria-label="Ringkasan permohonan">
                    <div class="ui-mutasi-decision-section-title"><i class="ti ti-file-description" aria-hidden="true"></i><span>Ringkasan permohonan</span></div>
                    <dl class="ui-agt-dl ui-mutasi-decision-details mb-0">
                        <div><dt>Anggota</dt><dd id="keputusanMutasiAnggota">—</dd></div>
                        <div><dt>Pinjaman</dt><dd id="keputusanMutasiPinjaman">—</dd></div>
                        <div><dt>Jenis</dt><dd id="keputusanMutasiJenis">—</dd></div>
                        <div><dt>Perubahan</dt><dd id="keputusanMutasiPerubahan">—</dd></div>
                        <div class="ui-mutasi-review-previous"><dt>Angsuran sebelumnya</dt><dd id="keputusanMutasiSebelumnya">—</dd></div>
                        <div class="is-full"><dt>Alasan pengajuan</dt><dd id="keputusanMutasiAlasan">—</dd></div>
                        <div class="is-full"><dt>Diajukan</dt><dd id="keputusanMutasiTanggal">—</dd></div>
                    </dl>
                    </section>
                    <section class="ui-mutasi-decision-section ui-mutasi-decision-note">
                        <label class="ui-mutasi-decision-section-title" for="catatanKeputusanMutasi"><i class="ti ti-message-circle" aria-hidden="true"></i><span>Catatan Admin <small>(opsional)</small></span></label>
                        <textarea name="catatan" id="catatanKeputusanMutasi" class="form-control" rows="3" maxlength="2000" placeholder="Tambahkan catatan untuk pemohon bila diperlukan"></textarea>
                    </section>
                </div>
                <div class="modal-footer ui-mutasi-decision-footer">
                    <span class="ui-mutasi-decision-hint"><i class="ti ti-shield-check" aria-hidden="true"></i>Keputusan akan langsung dicatat pada riwayat mutasi.</span>
                    <div class="ui-mutasi-decision-actions"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger" name="tolak" value="1"><i class="ti ti-x me-1" aria-hidden="true"></i>Tolak permohonan</button>
                    <button type="submit" class="btn btn-success" name="setujui" value="1"><i class="ti ti-check me-1" aria-hidden="true"></i>Setujui permohonan</button></div>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded',function(){
    var modal=document.getElementById('modalKeputusanMutasi');
    if(!modal)return;
    document.querySelectorAll('.ui-mutasi-review').forEach(function(button){button.addEventListener('click',function(event){event.preventDefault();if(window.bootstrap&&bootstrap.Modal)bootstrap.Modal.getOrCreateInstance(modal).show(button);});});
    modal.addEventListener('show.bs.modal',function(event){
        var button=event.relatedTarget;
        if(!button)return;
        var data=button.dataset;
        document.getElementById('keputusanMutasiId').value=data.id||'';
        document.getElementById('keputusanMutasiAnggota').textContent=(data.nama||'—')+(data.kodeAnggota?' · '+data.kodeAnggota:'');
        document.getElementById('keputusanMutasiPinjaman').textContent=data.pinjaman||'—';
        document.getElementById('keputusanMutasiJenis').textContent=data.jenis||'—';
        document.getElementById('keputusanMutasiPerubahan').textContent=data.perubahan||'—';
        document.getElementById('keputusanMutasiSebelumnya').textContent=data.angsuranSebelumnya||'—';
        document.getElementById('keputusanMutasiAlasan').textContent=data.alasan||'—';
        document.getElementById('keputusanMutasiTanggal').textContent=data.diajukan||'—';
        document.getElementById('catatanKeputusanMutasi').value='';
    });
});
</script>
<?php endif; ?>
<?php if(isTeller()): ?><script>
document.addEventListener('DOMContentLoaded', function(){
  [['pinjamanMutasi','anggotaMutasi'],['pinjamanHari','anggotaHari']].forEach(function(pair){
    var select=document.getElementById(pair[0]), hidden=document.getElementById(pair[1]);
    if(select&&hidden)select.addEventListener('change',function(){hidden.value=select.selectedOptions[0]?.dataset.anggota||'';});
  });
  var select=document.getElementById('pinjamanHari');
  var newDay=document.getElementById('hariBaru');
  var submit=document.getElementById('btnAjukanHari');
  var detailButton=document.getElementById('bukaDetailPindahHari');
  var modalEl=document.getElementById('detailPindahHariModal');
  if(!select||!modalEl)return;
  if(modalEl.parentElement!==document.body)document.body.appendChild(modalEl);
  var modal=window.bootstrap&&bootstrap.Modal?bootstrap.Modal.getOrCreateInstance(modalEl):null;
  var eligible=false;
  function text(id,value){var el=document.getElementById(id);if(el)el.textContent=value||'—';}
  function refreshSubmit(){
    var option=select.selectedOptions[0];
    var differentDay=option&&newDay&&newDay.value&&Number(newDay.value)!==Number(option.dataset.hariAngka);
    if(submit)submit.disabled=!(eligible&&differentDay);
  }
  function showDetail(){
    var option=select.selectedOptions[0];
    if(!option||!option.value){eligible=false;if(detailButton)detailButton.disabled=true;if(submit)submit.disabled=true;return;}
    var d=option.dataset;
    var name=d.nama||'—';
    text('detailNama',name);text('detailKodeAnggota',d.kodeAnggota);text('detailStatusAnggota',d.statusAnggota);
    text('detailInisial',name.trim().split(/\s+/).slice(0,2).map(function(x){return x.charAt(0);}).join('').toUpperCase());
    text('detailTempatTanggalLahir',d.tempatLahir);text('detailGender',d.gender==='L'?'Laki-laki':(d.gender==='P'?'Perempuan':d.gender));
    text('detailPekerjaan',d.pekerjaan);text('detailUsername',d.username);text('detailAlamat',d.alamat);
    text('detailHeroTelepon',d.telepon);text('detailHeroCair',d.cair);text('detailKodePinjaman',d.kodePinjaman);text('detailTanggalCair',d.cair);text('detailHariAngsuran',d.hari);text('detailFrekuensi',d.frekuensi);
    var avatar=document.getElementById('detailAvatar');if(avatar){avatar.textContent='';if(d.foto){var img=document.createElement('img');img.src=d.foto;img.alt='';img.onerror=function(){avatar.textContent=(name.trim().split(/\s+/).slice(0,2).map(function(x){return x.charAt(0);}).join('').toUpperCase())||'?';};avatar.appendChild(img);}else avatar.textContent=(name.trim().split(/\s+/).slice(0,2).map(function(x){return x.charAt(0);}).join('').toUpperCase())||'?';}
    var todayDue=Number(d.tagihanHari)||0,todayUnpaid=Number(d.belumHari)||0,weekDue=Number(d.tagihanMinggu)||0,weekUnpaid=Number(d.minggu)||0,overdue=Number(d.tunggakan)||0;
    text('statusJatuhTempoHariIni',todayDue===0?'Tidak ada tagihan jatuh tempo hari ini':(todayUnpaid>0?todayUnpaid+' tagihan belum lunas':'Sudah dibayar'));
    text('statusAngsuranMingguIni',weekDue===0?'Tidak ada tagihan minggu ini':(weekUnpaid>0?weekUnpaid+' tagihan belum lunas':'Semua tagihan minggu ini sudah dibayar'));
    eligible=overdue===0&&weekUnpaid===0;
    var alert=document.getElementById('alertKelayakanPindahHari');
    if(alert){
      if(eligible){
        alert.className='ui-mutasi-eligibility is-ready';
        alert.innerHTML='<span class="ui-mutasi-eligibility-icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><div><strong>Siap diajukan</strong><p class="mb-0">Tidak ada tagihan jatuh tempo atau angsuran minggu ini yang belum dibayar. Anda dapat memilih hari baru dan mengirim permohonan ke Admin.</p></div>';
      }else{
        var alasan=[];
        if(overdue>0)alasan.push(overdue+' tagihan jatuh tempo belum lunas');
        if(weekUnpaid>0)alasan.push(weekUnpaid+' angsuran minggu ini belum lunas');
        alert.className='ui-mutasi-eligibility is-blocked';
        alert.innerHTML='<span class="ui-mutasi-eligibility-icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><div><strong>Belum bisa diajukan</strong><p class="mb-0">'+alasan.join(' · ')+'. Lunasi tagihan tersebut terlebih dahulu, lalu ajukan kembali.</p></div>';
      }
    }
    if(detailButton)detailButton.disabled=false;
    var proceed=document.getElementById('lanjutAjukanHari');if(proceed)proceed.hidden=!eligible;
    refreshSubmit();
  }
  function openDetails(){if(!select.value)return;showDetail();if(modal)modal.show();else window.alert(document.getElementById('alertKelayakanPindahHari')?.textContent||'Detail nasabah tersedia.');}
  select.addEventListener('change',function(){showDetail();if(select.value&&modal)modal.show();});
  detailButton?.addEventListener('click',openDetails);
  newDay?.addEventListener('change',refreshSubmit);
  document.getElementById('lanjutAjukanHari')?.addEventListener('click',function(){window.setTimeout(function(){newDay?.focus();},150);});
  showDetail();refreshSubmit();
});
</script>
<?php endif; ?></div><?php include __DIR__.'/../includes/layout/shell_end.php';?></body></html>
