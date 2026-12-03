<?php
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/jurnal_harian_helper.php';
require_once __DIR__.'/../tcpdf/tcpdf.php';

if(!isLoggedIn()||(!isTeller()&&!isAdmin())){http_response_code(403);exit('Akses ditolak.');}
$tanggal=(string)($_GET['tanggal']??date('Y-m-d'));
$date=DateTimeImmutable::createFromFormat('!Y-m-d',$tanggal);
if(!$date||$date->format('Y-m-d')!==$tanggal){http_response_code(400);exit('Tanggal tidak valid.');}
$journal=jurnalHarianAmbil($db,$tanggal);
if(!$journal){http_response_code(404);exit('Jurnal Harian belum dibuat.');}
$totals=jurnalHarianHitung($db,(int)$journal['id'],(int)$journal['versi']);
$accounts=$db->prepare('SELECT akun,COALESCE(SUM(debit),0) debit,COALESCE(SUM(kredit),0) kredit FROM teller_jurnal_harian_detail WHERE jurnal_id=? AND versi=? GROUP BY akun ORDER BY akun');
$accounts->execute([(int)$journal['id'],(int)$journal['versi']]);$accountRows=$accounts->fetchAll(PDO::FETCH_ASSOC);
$coop=(string)$db->query('SELECT nama FROM koperasi WHERE id=1')->fetchColumn();
$status=$journal['status']==='draft'?'BELUM CUT OFF - MASIH BISA EDIT':($journal['status']==='terkunci'?'CUT OFF PERMANEN - TERKUNCI':'CUT OFF DISETUJUI ADMIN');
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$html='<h1 style="color:#07553f">JURNAL HARIAN - DETAIL TRANSAKSI</h1>';
$html.='<p style="color:#087443"><b>'.$h($coop).'</b><br>Wajib dicek sebelum Cut Off Harian - '.cutoffHarianNamaTanggal($tanggal).'<br>Teller: '.$h($journal['nama_teller']??'Teller').' | Status: '.$h($status).' | Versi '.(int)$journal['versi'].'</p>';
$balanced=abs((float)$totals['debit']-(float)$totals['kredit'])<0.01;
$html.='<table cellpadding="7" style="background-color:#fff4bf"><tr><td><b>Total Jurnal: '.count(array_unique(array_column($journal['details'],'no_jurnal'))).' transaksi | Debet '.formatRupiah((float)$totals['debit']).' = Kredit '.formatRupiah((float)$totals['kredit']).' | '.($balanced?'BALANCE':'BELUM BALANCE').'</b></td></tr></table><br>';
$html.='<h3>DAFTAR JURNAL - URUT WAKTU</h3><table border="1" cellpadding="4"><thead><tr style="background-color:#07553f;color:#ffffff"><th width="8%">Jam</th><th width="11%">No. Jurnal</th><th width="32%">Keterangan</th><th width="20%">Akun</th><th width="12%" align="right">Debet</th><th width="12%" align="right">Kredit</th><th width="10%">Metode</th></tr></thead><tbody>';
foreach($journal['details'] as $row){
    $html.='<tr><td>'.$h(substr((string)$row['waktu'],0,5)).'</td><td>'.$h($row['no_jurnal']).'</td><td>'.$h($row['keterangan']).'</td><td>'.$h($row['akun']).'</td><td align="right">'.((float)$row['debit']>0?formatRupiah((float)$row['debit']):'-').'</td><td align="right">'.((float)$row['kredit']>0?formatRupiah((float)$row['kredit']):'-').'</td><td>'.$h($row['metode']).'</td></tr>';
}
$html.='<tr style="background-color:#fff4bf"><th colspan="4">TOTAL</th><th align="right">'.formatRupiah((float)$totals['debit']).'</th><th align="right">'.formatRupiah((float)$totals['kredit']).'</th><th></th></tr></tbody></table><br>';
$html.='<h3>REKAP JURNAL PER AKUN</h3><table border="1" cellpadding="5"><thead><tr style="background-color:#07553f;color:#ffffff"><th>Akun</th><th align="right">Debet</th><th align="right">Kredit</th></tr></thead><tbody>';
foreach($accountRows as $account)$html.='<tr><td>'.$h($account['akun']).'</td><td align="right">'.formatRupiah((float)$account['debit']).'</td><td align="right">'.formatRupiah((float)$account['kredit']).'</td></tr>';
$html.='<tr style="background-color:#fff4bf"><th>TOTAL JURNAL</th><th align="right">'.formatRupiah((float)$totals['debit']).'</th><th align="right">'.formatRupiah((float)$totals['kredit']).'</th></tr></tbody></table><br>';
$html.='<h3>CHECKLIST SEBELUM CUT OFF PERMANEN</h3><p>□ Semua jurnal memiliki bukti transaksi yang sesuai.<br>□ Tidak ada jurnal gantung atau keterangan yang belum jelas.<br>□ Koreksi tidak menghapus jurnal asal dan memiliki jejak audit.<br>□ Debet = Kredit dan saldo akun Kas Tunai sesuai kas fisik.</p>';
$html.='<p style="color:#087443"><b>Setelah Cut Off permanen, jurnal versi ini terkunci. Jika perlu revisi setelah dikirim, Admin harus menolak Cut Off terlebih dahulu.</b></p>';
$pdf=new TCPDF('L','mm','A4',true,'UTF-8',false);
$pdf->SetCreator(APP_NAME);$pdf->SetAuthor($coop);$pdf->SetTitle('Jurnal Harian '.$tanggal);$pdf->SetMargins(12,12,12);$pdf->SetAutoPageBreak(true,14);$pdf->AddPage();$pdf->SetFont('helvetica','',8);$pdf->writeHTML($html,true,false,true,false,'');
$pdf->Output('Jurnal-Harian-'.$tanggal.'.pdf','I');
