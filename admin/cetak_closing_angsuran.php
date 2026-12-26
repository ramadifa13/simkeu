<?php
require_once __DIR__.'/../config/bootstrap.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../tcpdf/tcpdf.php';
require_once __DIR__.'/../includes/closing_helper.php';
require_once __DIR__.'/../includes/cutoff_harian_helper.php';
require_once __DIR__.'/../includes/perjanjian_helper.php';
require_once __DIR__.'/../includes/statement_pdf_helper.php';

if(!isLoggedIn()||(!isAdmin()&&!isTeller())){http_response_code(403);exit('Akses ditolak.');}
$bulan=(string)($_GET['bulan']??'');
if(!closingBulanValid($bulan)){http_response_code(400);exit('Bulan tidak valid.');}
$awal=$bulan.'-01';$akhir=date('Y-m-t',strtotime($awal));$hitung=closingHitungBulan($db,$bulan);
$q=$db->prepare("SELECT c.*,u.nama_lengkap penutup FROM closing_angsuran_bulanan c LEFT JOIN users u ON u.id=c.ditutup_oleh WHERE c.bulan=?");
$q->execute([$bulan]);$header=$q->fetch(PDO::FETCH_ASSOC)?:null;
if($header&&$header['status']==='terkunci'){
    $q=$db->prepare("SELECT d.tanggal_bayar,d.nominal,a.angsuran_ke,a.tanggal_jatuh_tempo,p.kode_pinjaman,ag.kode_anggota,ag.nama_lengkap FROM closing_angsuran_detail d JOIN angsuran a ON a.id=d.angsuran_id JOIN pinjaman p ON p.id=a.pinjaman_id JOIN anggota ag ON ag.id=p.anggota_id WHERE d.closing_id=? ORDER BY d.tanggal_bayar,ag.nama_lengkap,a.angsuran_ke");
    $q->execute([(int)$header['id']]);$details=$q->fetchAll(PDO::FETCH_ASSOC);
}else{
    $q=$db->prepare("SELECT a.tanggal_bayar,a.jumlah_angsuran+COALESCE(a.denda,0) nominal,a.angsuran_ke,a.tanggal_jatuh_tempo,p.kode_pinjaman,ag.kode_anggota,ag.nama_lengkap FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id JOIN anggota ag ON ag.id=p.anggota_id WHERE ".closingWhereAngsuranBulan()." ORDER BY a.tanggal_bayar,ag.nama_lengkap,a.angsuran_ke");
    $q->execute([$awal,$akhir,$awal,$akhir]);$details=$q->fetchAll(PDO::FETCH_ASSOC);
}

$cutoffWeekly=[];$cutoffDaily=[];
$cutoffTables=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('teller_cutoff_harian','teller_cutoff_mingguan')")->fetchAll(PDO::FETCH_COLUMN);
if(in_array('teller_cutoff_mingguan',$cutoffTables,true)){
    $q=$db->prepare("SELECT * FROM teller_cutoff_mingguan WHERE periode_selesai BETWEEN ? AND ? ORDER BY periode_mulai,periode_selesai");
    $q->execute([$awal,$akhir]);$cutoffWeekly=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($cutoffWeekly as $week){
        $snapshot=json_decode((string)$week['ringkasan_json'],true)?:[];
        foreach(($snapshot['cutoff_harian']??[]) as $day)if(!empty($day['tanggal']))$cutoffDaily[(string)$day['tanggal']]=$day;
    }
}
if(!$cutoffDaily&&in_array('teller_cutoff_harian',$cutoffTables,true)){
    $q=$db->prepare("SELECT * FROM teller_cutoff_harian WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal");
    $q->execute([$awal,$akhir]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $day)$cutoffDaily[(string)$day['tanggal']]=$day;
}
ksort($cutoffDaily);

$coop=$db->query('SELECT nama,alamat,logo,logo_pdf FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC)?:[];
$coopName=trim((string)($coop['nama']??''))?:APP_NAME;
$coopAddress=trim((string)($coop['alamat']??''));
$aturanSurat=pengaturanPerjanjian($db);$namaPengurus=trim((string)($aturanSurat['nama_pihak_pertama']??''));$logoPath=statementLogoPath($coop);
$h=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$pdf=new TCPDF('P','mm','A4',true,'UTF-8',false);
$pdf->SetCreator($coopName);$pdf->SetTitle('Closing Angsuran '.$bulan);$pdf->SetMargins(12,12,12);$pdf->SetAutoPageBreak(true,18);$pdf->AddPage();
$pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);$pdf->Rect(0,0,210,37,'F');if($logoPath!==''&&is_file($logoPath))$pdf->Image($logoPath,10,4,24,24,'','','',false,300);$pdf->SetXY(39,4);$pdf->SetFont('helvetica','B',15);$pdf->Cell(160,10,$coopName,0,1,'L',true);
if($coopAddress!==''){$pdf->SetX(39);$pdf->SetFont('helvetica','',8);$pdf->Cell(160,5,$coopAddress,0,1,'L',true);}
$pdf->SetX(39);$pdf->SetFont('helvetica','B',12);$pdf->Cell(160,8,'LAPORAN CLOSING ANGSURAN',0,1,'L',true);$pdf->SetTextColor(30,50,43);
$pdf->SetFont('helvetica','',9);$pdf->Cell(186,6,'Periode: '.$bulan,0,1);$pdf->Cell(186,6,'Status: '.($header['status']??'Pratinjau'),0,1);
$pdf->Cell(186,6,'Jumlah pembayaran: '.number_format((int)$hitung['jumlah'],0,',','.'),0,1);
$nominal=$header&&$header['status']==='terkunci'?(float)$header['total_pembayaran']:(float)$hitung['total'];
$pdf->Cell(186,6,'Total nominal: '.formatRupiah($nominal),0,1);
if($header)$pdf->Cell(186,6,'Dikunci oleh: '.($header['penutup']??'—').' · '.($header['ditutup_at']??''),0,1);
else $pdf->Cell(186,6,'Dokumen pratinjau · belum dikunci',0,1);

$section=static function(TCPDF $pdf,string $title):void{$pdf->Ln(3);$pdf->SetFillColor(232,241,236);$pdf->SetTextColor(5,72,52);$pdf->SetFont('helvetica','B',9);$pdf->Cell(186,7,$title,0,1,'L',true);$pdf->SetTextColor(30,50,43);};
$section($pdf,'DAFTAR PEMBAYARAN ANGSURAN');
$widths=[25,25,53,27,25,31];$labels=['Tgl bayar','Kode anggota','Nama / pinjaman','Angsuran','Jatuh tempo','Nominal'];
$pdf->SetFont('helvetica','B',7);foreach($labels as $i=>$label)$pdf->Cell($widths[$i],7,$label,1,0,'C',true);$pdf->Ln();$pdf->SetFont('helvetica','',7);
foreach($details as $row){
    $pdf->Cell($widths[0],6,date('d/m/Y',strtotime($row['tanggal_bayar'])),1);
    $pdf->Cell($widths[1],6,(string)$row['kode_anggota'],1);
    $pdf->Cell($widths[2],6,mb_substr($row['nama_lengkap'].' / '.$row['kode_pinjaman'],0,34),1);
    $pdf->Cell($widths[3],6,'Ke-'.(int)$row['angsuran_ke'],1,0,'C');
    $pdf->Cell($widths[4],6,date('d/m/Y',strtotime($row['tanggal_jatuh_tempo'])),1,0,'C');
    $pdf->Cell($widths[5],6,formatRupiah($row['nominal']),1,0,'R');$pdf->Ln();
}
if(!$details)$pdf->Cell(array_sum($widths),8,'Tidak ada transaksi angsuran pada periode ini.',1,1,'C');

$section($pdf,'REKAP CUT OFF MINGGUAN');
if($cutoffWeekly){
    $weekWidths=[38,21,16,26,26,26,33];$weekHeaders=['Periode','Status','Hari','Masuk','Transfer','Keluar','Saldo akhir'];
    $pdf->SetFont('helvetica','B',7);foreach($weekHeaders as $i=>$label)$pdf->Cell($weekWidths[$i],6,$label,1,0,'C',true);$pdf->Ln();$pdf->SetFont('helvetica','',7);
    foreach($cutoffWeekly as $week){
        $values=[date('d/m',strtotime($week['periode_mulai'])).' - '.date('d/m/Y',strtotime($week['periode_selesai'])),(string)$week['status'],(string)(int)$week['jumlah_harian'],formatRupiah($week['total_masuk']),formatRupiah($week['transfer_non_tunai']),formatRupiah($week['total_keluar']),formatRupiah($week['saldo_akhir'])];
        foreach($values as $i=>$value)$pdf->Cell($weekWidths[$i],6,$value,1,0,$i<3?'C':'R');$pdf->Ln();
    }
}else{$pdf->SetFont('helvetica','',8);$pdf->MultiCell(186,6,'Belum ada rekap mingguan untuk periode ini.',1,'L');}

$section($pdf,'RINCIAN CUT OFF HARIAN');
if($cutoffDaily){
    $dayWidths=[37,19,25,25,21,27,32];$dayHeaders=['Hari / tanggal','Status','Saldo awal','Masuk','Transfer','Keluar','Kas fisik'];
    $pdf->SetFont('helvetica','B',6.5);foreach($dayHeaders as $i=>$label)$pdf->Cell($dayWidths[$i],6,$label,1,0,'C',true);$pdf->Ln();$pdf->SetFont('helvetica','',6.5);
    foreach($cutoffDaily as $day){
        $values=[cutoffHarianNamaTanggal((string)$day['tanggal']),(string)$day['status'],formatRupiah($day['saldo_awal']??0),formatRupiah($day['total_masuk']??0),formatRupiah($day['transfer_non_tunai']??0),formatRupiah($day['total_keluar']??0),formatRupiah($day['saldo_fisik']??0)];
        foreach($values as $i=>$value)$pdf->Cell($dayWidths[$i],6,$value,1,0,$i<2?'C':'R');$pdf->Ln();
    }
}else{$pdf->SetFont('helvetica','',8);$pdf->Cell(186,7,'Belum ada Cut Off Harian pada periode ini.',1,1,'C');}

$pdf->Ln(8);if($pdf->GetY()>245)$pdf->AddPage();$sigY=$pdf->GetY();$pdf->SetFont('helvetica','',9);$pdf->Cell(93,6,'Bendahara',0,0,'C');$pdf->Cell(93,6,'Pengurus Koperasi',0,1,'C');
$signatures=[(string)($header['ttd_bendahara']??''),(string)($header['ttd_pengurus']??'')];
foreach($signatures as $i=>$signature){$signature=preg_replace('/\s+/','',trim($signature));if(preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#',$signature,$match)){$binary=base64_decode($match[2],true);if($binary!==false&&strlen($binary)>100)$pdf->Image('@'.$binary,$i===0?38:131,$sigY+7,35,15,strtoupper($match[1]));}}
$pdf->SetY($sigY+27);$pdf->Cell(93,6,'( Bendahara )',0,0,'C');$pdf->Cell(93,6,'( '.($namaPengurus!==''?$namaPengurus:'__________________________').' )',0,1,'C');
$pdf->Output('closing-angsuran-'.$bulan.'.pdf','I');
