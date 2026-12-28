<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/config.php';
if (!isLoggedIn() || (!isAdmin() && !isTeller())) { http_response_code(403); exit('Akses ditolak.'); }

$validDate = static function ($value): ?string {
    if (!is_string($value)) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : null;
};
$month = $_GET['bulan'] ?? date('Y-m');
if (!is_string($month) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $month)) $month = date('Y-m');
$first = $month . '-01';
$last = (new DateTimeImmutable($first))->format('Y-m-t');
$from = $validDate($_GET['dari'] ?? $first);
$to = $validDate($_GET['sampai'] ?? $last);
if ($from === null || $to === null || $from > $to) { http_response_code(400); exit('Rentang tanggal laporan tidak valid.'); }
$format = (string)($_GET['format'] ?? '');
if (!in_array($format, ['', 'pdf', 'excel'], true)) { http_response_code(400); exit('Format tidak valid.'); }

$coop = $db->query('SELECT * FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
$q = $db->prepare("SELECT k.id,k.tanggal,k.jenis,k.jumlah,k.saldo_sesudah,k.keterangan,
        t.kode_transaksi,js.kode_jenis,a.nama_lengkap
    FROM kas k LEFT JOIN transaksi t ON t.id=k.transaksi_id
    LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
    LEFT JOIN anggota a ON a.id=t.anggota_id
    WHERE k.tanggal>=? AND k.tanggal<? ORDER BY k.tanggal,k.id");
$q->execute([$from.' 00:00:00',(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d').' 00:00:00']);
$rows=$q->fetchAll(PDO::FETCH_ASSOC);
$loanQuery=$db->prepare("SELECT p.id,p.tanggal_pencairan,p.kode_pinjaman,a.nama_lengkap,p.jumlah_pinjaman
    FROM pinjaman p JOIN anggota a ON a.id=p.anggota_id
    WHERE p.tanggal_pencairan BETWEEN ? AND ? AND p.status IN ('aktif','lunas','macet','reschedule')
    ORDER BY p.tanggal_pencairan,p.id");
$loanQuery->execute([$from,$to]);
$loans=$loanQuery->fetchAll(PDO::FETCH_ASSOC);
$loanTotal=array_sum(array_map(static fn($row)=>(float)$row['jumlah_pinjaman'],$loans));
$installmentQuery=$db->prepare("SELECT lp.pinjaman_id,COALESCE(SUM(lp.jumlah),0) AS jumlah
    FROM layanan_pembayaran lp
    LEFT JOIN pembayaran_angsuran pa ON pa.id=lp.pembayaran_angsuran_id
    LEFT JOIN kas k ON k.transaksi_id=COALESCE(lp.transaksi_id,pa.transaksi_id) AND k.jenis='masuk'
    WHERE lp.jenis='angsuran' AND lp.dibatalkan_at IS NULL
      AND COALESCE(k.tanggal,lp.created_at)>=? AND COALESCE(k.tanggal,lp.created_at)<?
    GROUP BY lp.pinjaman_id");
$installmentQuery->execute([$from.' 00:00:00',(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d').' 00:00:00']);
$installmentsByLoan=[];
foreach($installmentQuery->fetchAll(PDO::FETCH_ASSOC) as $payment)$installmentsByLoan[(int)$payment['pinjaman_id']]=(float)$payment['jumlah'];
$masuk=0.0;$keluar=0.0;$simpanan=0.0;$angsuran=0.0;
foreach($rows as $row){
    $value=(float)$row['jumlah'];
    if($row['jenis']==='masuk'){
        $masuk+=$value;
        if($row['kode_jenis']==='ANG')$angsuran+=$value;
        elseif($row['kode_jenis']!==null && !in_array($row['kode_jenis'],['BONUS','SHU'],true))$simpanan+=$value;
    }else{$keluar+=$value;}
}
$angsuran=array_sum($installmentsByLoan);
$paymentDetailQuery=$db->prepare("SELECT COALESCE(k.tanggal,lp.created_at) AS tanggal,
        COALESCE(t.kode_transaksi,pa.kode_pembayaran,CONCAT('ANG-',lp.id)) AS kode_transaksi,
        a.nama_lengkap,lp.jumlah
    FROM layanan_pembayaran lp
    JOIN pinjaman p ON p.id=lp.pinjaman_id
    JOIN anggota a ON a.id=p.anggota_id
    LEFT JOIN pembayaran_angsuran pa ON pa.id=lp.pembayaran_angsuran_id
    LEFT JOIN transaksi t ON t.id=COALESCE(lp.transaksi_id,pa.transaksi_id)
    LEFT JOIN kas k ON k.transaksi_id=t.id AND k.jenis='masuk'
    WHERE lp.jenis='angsuran' AND lp.dibatalkan_at IS NULL
      AND COALESCE(k.tanggal,lp.created_at)>=? AND COALESCE(k.tanggal,lp.created_at)<?
    ORDER BY tanggal,lp.id");
$paymentDetailQuery->execute([$from.' 00:00:00',(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d').' 00:00:00']);
$installmentRows=$paymentDetailQuery->fetchAll(PDO::FETCH_ASSOC);
$e=static fn($value)=>htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
$rp=static fn($value)=>'Rp '.number_format((float)$value,0,',','.');
$title='Laporan Keseluruhan '.$from.' s.d. '.$to;

if($format==='excel'){
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="laporan-periode-'.$from.'-'.$to.'.csv"');
    echo "\xEF\xBB\xBF";
    $out=fopen('php://output','w');
    fputcsv($out,['Tanggal','Kode Transaksi','Anggota','Kategori','Uraian','Masuk','Keluar','Saldo Sesudah'],';');
    foreach($rows as $row)fputcsv($out,[$row['tanggal'],$row['kode_transaksi'],$row['nama_lengkap'],$row['kode_jenis'],$row['keterangan'],$row['jenis']==='masuk'?$row['jumlah']:0,$row['jenis']==='keluar'?$row['jumlah']:0,$row['saldo_sesudah']],';');
    fputcsv($out,['TOTAL','','','','',$masuk,$keluar,''],';');
    fputcsv($out,[],';');
    fputcsv($out,['Tanggal Cair','Kode Pinjaman','Anggota','Jumlah Pinjaman'],';');
    foreach($loans as $loan)fputcsv($out,[$loan['tanggal_pencairan'],$loan['kode_pinjaman'],$loan['nama_lengkap'],$loan['jumlah_pinjaman']],';');
    exit;
}
if($format==='pdf'){
    require_once __DIR__.'/../tcpdf/tcpdf.php';
    require_once __DIR__.'/statement_pdf_helper.php';
    $pdf=new SimkeuStatementPDF('L','mm','A4',true,'UTF-8',false);
    $pdf->compactBrand=true;
    $pdf->organizationName=(string)($coop['nama']??APP_NAME);
    $pdf->documentTitle='LAPORAN KESELURUHAN / PERIODE';
    $pdf->documentSubtitle='PERIOD TRANSACTION STATEMENT';
    $pdf->watermarkPath=statementLogoPath($coop);
    $pdf->statementStart=$from;$pdf->statementEnd=$to;$pdf->createdAt=date('d/m/Y H:i');
    $pdf->SetMargins(10,49,10);$pdf->SetHeaderMargin(0);$pdf->SetFooterMargin(20);
    $pdf->SetAutoPageBreak(true,24);
    $pdf->SetTitle($title);$pdf->AddPage();
    $pdf->SetTextColor(40,40,40);$pdf->SetFont('dejavusans','',8);
    $pdf->Cell(0,6,'Periode: '.$from.' s.d. '.$to,0,1);
    $summary='<table cellpadding="6" border="1"><tr style="background-color:#e1efe7;font-weight:bold"><td width="34%">Pinjaman cair: '.$e($rp($loanTotal)).' ('.count($loans).' pinjaman)</td><td width="33%">Angsuran masuk: '.$e($rp($angsuran)).'</td><td width="33%">Simpanan masuk: '.$e($rp($simpanan)).'</td></tr></table>';
    $pdf->writeHTML($summary.'<br>',true,false,true,false,'');
    $loanHtml='<h3>Pinjaman cair dalam periode</h3><table border="1" cellpadding="4"><tr style="background-color:#e1efe7;font-weight:bold"><th width="15%">Tanggal</th><th width="23%">Kode Pinjaman</th><th width="27%">Anggota</th><th width="17%">Angsuran Masuk</th><th width="18%">Nominal Cair</th></tr>';
    $loanInstallmentTotal=0.0;
    foreach($loans as $loan){
        $loanInstallment=(float)($installmentsByLoan[(int)$loan['id']]??0);
        $loanInstallmentTotal+=$loanInstallment;
        $loanHtml.='<tr><td>'.$e($loan['tanggal_pencairan']).'</td><td>'.$e($loan['kode_pinjaman']).'</td><td>'.$e($loan['nama_lengkap']).'</td><td align="right">'.$e($rp($loanInstallment)).'</td><td align="right">'.$e($rp($loan['jumlah_pinjaman'])).'</td></tr>';
    }
    if(!$loans)$loanHtml.='<tr><td colspan="5">Tidak ada pinjaman cair pada periode ini.</td></tr>';
    $loanHtml.='<tr style="background-color:#e1efe7;font-weight:bold"><td colspan="3">TOTAL PINJAMAN CAIR DALAM PERIODE</td><td align="right">'.$e($rp($loanInstallmentTotal)).'</td><td align="right">'.$e($rp($loanTotal)).'</td></tr></table>';
    $pdf->writeHTML($loanHtml,true,false,true,false,'');
    $paymentRows=[];
    foreach($installmentRows as $row)$paymentRows[]=['tanggal'=>$row['tanggal'],'kode_transaksi'=>$row['kode_transaksi'],'nama_lengkap'=>$row['nama_lengkap'],'jenis_label'=>'Angsuran','jumlah'=>$row['jumlah']];
    foreach($rows as $row)if($row['jenis']==='masuk' && $row['kode_jenis']!==null && !in_array($row['kode_jenis'],['ANG','BONUS','SHU'],true))$paymentRows[]=['tanggal'=>$row['tanggal'],'kode_transaksi'=>$row['kode_transaksi'],'nama_lengkap'=>$row['nama_lengkap'],'jenis_label'=>'Simpanan','jumlah'=>$row['jumlah']];
    usort($paymentRows,static fn($a,$b)=>strcmp((string)$a['tanggal'],(string)$b['tanggal']));
    $paymentHtml='<h3>Angsuran dan simpanan masuk dalam periode</h3><table border="1" cellpadding="4"><tr style="background-color:#e1efe7;font-weight:bold"><th width="19%">Tanggal</th><th width="22%">Kode Transaksi</th><th width="29%">Anggota</th><th width="15%">Jenis</th><th width="15%">Nominal Masuk</th></tr>';
    foreach($paymentRows as $row)$paymentHtml.='<tr><td>'.$e($row['tanggal']).'</td><td>'.$e($row['kode_transaksi']).'</td><td>'.$e($row['nama_lengkap']).'</td><td>'.$e($row['jenis_label']).'</td><td align="right">'.$e($rp($row['jumlah'])).'</td></tr>';
    if(!$paymentRows)$paymentHtml.='<tr><td colspan="5">Tidak ada angsuran atau simpanan masuk yang tercatat pada periode ini.</td></tr>';
    $paymentHtml.='</table>';
    $pdf->writeHTML($paymentHtml,true,false,true,false,'');
    $pdf->Output('laporan-periode-'.$from.'-'.$to.'.pdf','I');exit;
}
$query=http_build_query(['dari'=>$from,'sampai'=>$to]);
$uiAssetPrefix='../';$pageTitle='Laporan Keseluruhan';
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $e($pageTitle) ?></title><?php include __DIR__.'/layout/assets.php'; ?></head><body>
<?php include __DIR__.'/layout/shell_start.php'; ?>
<div class="container py-4"><h1>Laporan Keseluruhan</h1><p class="text-secondary">Periode default awal sampai akhir bulan. Pilih tanggal untuk laporan kustom.</p>
<form method="get" class="card card-body mb-3 row g-3"><div class="col-md-3"><label class="form-label">Bulan</label><input class="form-control" type="month" name="bulan" value="<?= $e($month) ?>" onchange="if(this.value){this.form.dari.value=this.value+'-01';let d=new Date(Number(this.value.slice(0,4)),Number(this.value.slice(5,7)),0);this.form.sampai.value=this.value+'-'+String(d.getDate()).padStart(2,'0')}"></div><div class="col-md-3"><label class="form-label">Dari tanggal</label><input class="form-control" type="date" name="dari" value="<?= $e($from) ?>" required></div><div class="col-md-3"><label class="form-label">Sampai tanggal</label><input class="form-control" type="date" name="sampai" value="<?= $e($to) ?>" required></div><div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary" type="submit">Tampilkan</button></div></form>
<div class="d-flex gap-2 mb-3"><a class="btn btn-outline-danger" href="?<?= $e($query) ?>&amp;format=pdf" target="_blank" rel="noopener">Cetak PDF</a><a class="btn btn-outline-success" href="?<?= $e($query) ?>&amp;format=excel">Unduh Excel (CSV)</a></div>
<div class="row g-2 mb-3"><div class="col-md-3"><div class="card card-body">Masuk <b><?= $e($rp($masuk)) ?></b></div></div><div class="col-md-3"><div class="card card-body">Keluar <b><?= $e($rp($keluar)) ?></b></div></div><div class="col-md-3"><div class="card card-body">Angsuran masuk <b><?= $e($rp($angsuran)) ?></b></div></div><div class="col-md-3"><div class="card card-body">Simpanan masuk <b><?= $e($rp($simpanan)) ?></b></div></div><div class="col-md-3"><div class="card card-body">Pinjaman cair <b><?= $e($rp($loanTotal)) ?></b></div></div></div>
<div class="card"><div class="table-responsive"><table class="table table-striped"><thead><tr><th>Tanggal</th><th>Kode</th><th>Anggota</th><th>Jenis</th><th>Uraian</th><th>Masuk</th><th>Keluar</th></tr></thead><tbody><?php foreach($rows as $row): ?><tr><td><?= $e($row['tanggal']) ?></td><td><?= $e($row['kode_transaksi']) ?></td><td><?= $e($row['nama_lengkap']) ?></td><td><?= $e($row['kode_jenis']) ?></td><td><?= $e($row['keterangan']) ?></td><td><?= $row['jenis']==='masuk'?$e($rp($row['jumlah'])):'' ?></td><td><?= $row['jenis']==='keluar'?$e($rp($row['jumlah'])):'' ?></td></tr><?php endforeach; ?></tbody></table></div><?php if(!$rows): ?><div class="card-body text-secondary">Tidak ada transaksi pada periode ini.</div><?php endif; ?></div></div>
<?php if($loans): ?><div class="container pb-4"><h2 class="h4">Pinjaman cair</h2><div class="table-responsive"><table class="table table-striped"><thead><tr><th>Tanggal</th><th>Kode</th><th>Anggota</th><th>Nominal</th></tr></thead><tbody><?php foreach($loans as $loan): ?><tr><td><?= $e($loan['tanggal_pencairan']) ?></td><td><?= $e($loan['kode_pinjaman']) ?></td><td><?= $e($loan['nama_lengkap']) ?></td><td><?= $e($rp($loan['jumlah_pinjaman'])) ?></td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>
<?php include __DIR__.'/layout/shell_end.php'; ?></body></html>
