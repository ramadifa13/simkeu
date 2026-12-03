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
$coopProfile=$db->query('SELECT nama,alamat FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
$coop=trim((string)($coopProfile['nama']??'')) ?: APP_NAME;
$coopAddress=trim((string)($coopProfile['alamat']??''));
$status=$journal['status']==='draft'?'BELUM CUT OFF - MASIH BISA EDIT':($journal['status']==='terkunci'?'CUT OFF PERMANEN - TERKUNCI':'CUT OFF DISETUJUI ADMIN');
$h=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');
$html='<table cellpadding="8" cellspacing="0" border="0" width="100%"><tr><td style="background-color:#07553f;color:#ffffff"><font size="15"><b>JURNAL HARIAN - DETAIL TRANSAKSI</b></font><br><font color="#d9f99d"><b>'.$h($coop).'</b></font>'.($coopAddress!==''?'<br><font color="#ffffff">'.$h($coopAddress).'</font>':'').'<br><font color="#d9f99d">Wajib dicek sebelum Cut Off Harian - '.cutoffHarianNamaTanggal($tanggal).'<br>Teller: '.$h($journal['nama_teller']??'Teller').' | Status: '.$h($status).' | Versi '.(int)$journal['versi'].'</font></td></tr></table><br>';
$balanced=abs((float)$totals['debit']-(float)$totals['kredit'])<0.01;
$html.='<table cellpadding="7" style="background-color:#fff4bf"><tr><td><b>Total Jurnal: '.count(array_unique(array_column($journal['details'],'no_jurnal'))).' transaksi | Debet '.formatRupiah((float)$totals['debit']).' = Kredit '.formatRupiah((float)$totals['kredit']).' | '.($balanced?'BALANCE':'BELUM BALANCE').'</b></td></tr></table><br>';
$detailWidths=['9%','12%','39%','14%','14%','12%'];
$html.='<h3>DAFTAR JURNAL - URUT WAKTU</h3><table border="0" cellpadding="5" cellspacing="0" width="100%"><thead><tr style="background-color:#07553f;color:#ffffff"><th width="'.$detailWidths[0].'">Jam</th><th width="'.$detailWidths[1].'">No. Jurnal</th><th width="'.$detailWidths[2].'">Keterangan</th><th width="'.$detailWidths[3].'" align="right">Debet</th><th width="'.$detailWidths[4].'" align="right">Kredit</th><th width="'.$detailWidths[5].'">Metode</th></tr></thead><tbody>';
foreach($journal['details'] as $row){
    $cells=[
        '<td width="'.$detailWidths[0].'">'.$h(substr((string)$row['waktu'],0,5)).'</td>',
        '<td width="'.$detailWidths[1].'"><b>'.$h($row['no_jurnal']).'</b></td>',
        '<td width="'.$detailWidths[2].'">'.$h($row['keterangan']).'</td>',
        '<td width="'.$detailWidths[3].'" align="right">'.((float)$row['debit']>0?formatRupiah((float)$row['debit']):'-').'</td>',
        '<td width="'.$detailWidths[4].'" align="right">'.((float)$row['kredit']>0?formatRupiah((float)$row['kredit']):'-').'</td>',
        '<td width="'.$detailWidths[5].'">'.$h($row['metode']).'</td>',
    ];
    $html.='<tr>'.implode('',$cells).'</tr>';
}
$html.='<tr style="background-color:#fff4bf"><th colspan="3" width="60%">TOTAL</th><th width="'.$detailWidths[3].'" align="right">'.formatRupiah((float)$totals['debit']).'</th><th width="'.$detailWidths[4].'" align="right">'.formatRupiah((float)$totals['kredit']).'</th><th width="'.$detailWidths[5].'"></th></tr></tbody></table><br>';
$html.='<h3>REKAP JURNAL PER AKUN</h3><table border="0" cellpadding="5" cellspacing="0" width="100%"><thead><tr style="background-color:#07553f;color:#ffffff"><th width="50%">Akun</th><th width="25%" align="right">Debet</th><th width="25%" align="right">Kredit</th></tr></thead><tbody>';
foreach($accountRows as $account)$html.='<tr><td width="50%">'.$h($account['akun']).'</td><td width="25%" align="right">'.formatRupiah((float)$account['debit']).'</td><td width="25%" align="right">'.formatRupiah((float)$account['kredit']).'</td></tr>';
$html.='<tr style="background-color:#fff4bf"><th width="50%">TOTAL JURNAL</th><th width="25%" align="right">'.formatRupiah((float)$totals['debit']).'</th><th width="25%" align="right">'.formatRupiah((float)$totals['kredit']).'</th></tr></tbody></table><br>';
$html.='<h3>CHECKLIST SEBELUM CUT OFF PERMANEN</h3><p>□ Semua jurnal memiliki bukti transaksi yang sesuai.<br>□ Tidak ada jurnal gantung atau keterangan yang belum jelas.<br>□ Koreksi tidak menghapus jurnal asal dan memiliki jejak audit.<br>□ Debet = Kredit dan saldo akun Kas Tunai sesuai kas fisik.</p>';
$html.='<p style="color:#087443"><b>Setelah Cut Off permanen, jurnal versi ini terkunci. Jika perlu revisi setelah dikirim, Admin harus menolak Cut Off terlebih dahulu.</b></p>';
$html.='<br><table border="0" cellpadding="5" cellspacing="0" width="100%" nobr="true"><tr>'
    .'<td width="50%" align="center">Teller,<br><br><br><br><b>'.$h($journal['nama_teller']??'Teller').'</b></td>'
    .'<td width="50%" align="center">Admin / Pengurus Koperasi,<br><br><br><br><b>(........................................)</b></td>'
    .'</tr></table>';
$pdf=new TCPDF('L','mm','A4',true,'UTF-8',false);
$pdf->SetPrintHeader(false);$pdf->SetPrintFooter(false);
$pdf->SetCreator(APP_NAME);$pdf->SetAuthor($coop);$pdf->SetTitle('Jurnal Harian '.$tanggal);$pdf->SetMargins(12,12,12);$pdf->SetAutoPageBreak(true,14);$pdf->AddPage();$pdf->SetFont('helvetica','',8);$pdf->writeHTML($html,true,false,true,false,'');
$pdf->Output('Jurnal-Harian-'.$tanggal.'.pdf','I');
