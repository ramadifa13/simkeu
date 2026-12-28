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
$loanQuery=$db->prepare("SELECT p.tanggal_pencairan,p.kode_pinjaman,a.nama_lengkap,p.jumlah_pinjaman
    FROM pinjaman p JOIN anggota a ON a.id=p.anggota_id
    WHERE p.tanggal_pencairan BETWEEN ? AND ? AND p.status IN ('aktif','lunas','macet','reschedule')
    ORDER BY p.tanggal_pencairan,p.id");
$loanQuery->execute([$from,$to]);
$loans=$loanQuery->fetchAll(PDO::FETCH_ASSOC);
$loanTotal=array_sum(array_map(static fn($row)=>(float)$row['jumlah_pinjaman'],$loans));
$masuk=0.0;$keluar=0.0;$simpanan=0.0;$angsuran=0.0;
foreach($rows as $row){
    $value=(float)$row['jumlah'];
    if($row['jenis']==='masuk'){
        $masuk+=$value;
        if($row['kode_jenis']==='ANG')$angsuran+=$value;
        elseif($row['kode_jenis']!==null)$simpanan+=$value;
    }else{$keluar+=$value;}
}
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
    $pdf=new TCPDF('L','mm','A4',true,'UTF-8',false);
    $pdf->setPrintHeader(false);$pdf->setPrintFooter(false);
    $pdf->SetMargins(12,12,12);$pdf->SetAutoPageBreak(true,14);
    $pdf->SetTitle($title);$pdf->AddPage();
    $logo=statementLogoForTcpdf(statementLogoPath($coop));
    if($logo && is_file($logo)){
        try{$pdf->Image($logo,12,11,17,17);}catch(Throwable $ignore){}
    }
    $pdf->SetFont('dejavusans','B',12);$pdf->SetX(32);
    $pdf->Cell(0,7,(string)($coop['nama']??APP_NAME),0,1);
    $pdf->SetX(32);$pdf->SetFont('dejavusans','',9);$pdf->Cell(0,6,$title,0,1);
    $pdf->Ln(5);
    $pdf->SetFont('dejavusans','',8);
    $summary='<b>Total masuk:</b> '.$e($rp($masuk)).' &nbsp; <b>Total keluar:</b> '.$e($rp($keluar)).' &nbsp; <b>Selisih:</b> '.$e($rp($masuk-$keluar)).'<br><b>Angsuran masuk:</b> '.$e($rp($angsuran)).' &nbsp; <b>Simpanan masuk:</b> '.$e($rp($simpanan)).' &nbsp; <b>Pinjaman cair:</b> '.$e($rp($loanTotal));
    $pdf->writeHTML($summary.'<br><br>',true,false,true,false,'');
    $html='<table border="1" cellpadding="4"><thead><tr style="background-color:#e1efe7;font-weight:bold"><th width="14%">Tanggal</th><th width="13%">Kode</th><th width="17%">Anggota</th><th width="9%">Jenis</th><th width="23%">Uraian</th><th width="12%">Masuk</th><th width="12%">Keluar</th></tr></thead><tbody>';
    foreach($rows as $row){
        $html.='<tr><td>'.$e($row['tanggal']).'</td><td>'.$e($row['kode_transaksi']).'</td><td>'.$e($row['nama_lengkap']).'</td><td>'.$e($row['kode_jenis']).'</td><td>'.$e($row['keterangan']).'</td><td align="right">'.($row['jenis']==='masuk'?$e($rp($row['jumlah'])):'').'</td><td align="right">'.($row['jenis']==='keluar'?$e($rp($row['jumlah'])):'').'</td></tr>';
    }
    $html.='</tbody></table>';
    if(!$rows)$html='<p>Tidak ada transaksi pada periode ini.</p>';
    $pdf->writeHTML($html,true,false,true,false,'');
    if($loans){
        $loanHtml='<h3>Pinjaman cair dalam periode</h3><table border="1" cellpadding="4"><tr style="background-color:#e1efe7;font-weight:bold"><th width="18%">Tanggal</th><th width="28%">Kode Pinjaman</th><th width="34%">Anggota</th><th width="20%">Nominal</th></tr>';
        foreach($loans as $loan)$loanHtml.='<tr><td>'.$e($loan['tanggal_pencairan']).'</td><td>'.$e($loan['kode_pinjaman']).'</td><td>'.$e($loan['nama_lengkap']).'</td><td align="right">'.$e($rp($loan['jumlah_pinjaman'])).'</td></tr>';
        $pdf->writeHTML($loanHtml.'</table>',true,false,true,false,'');
    }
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
