<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$bulan = (string) ($_POST['bulan'] ?? $_GET['bulan'] ?? '');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
    http_response_code(400);
    exit('Periode tidak valid.');
}
$cutoffKasBulanan = null;
$cutoffKasMingguan = [];
$cekTabelCutoff = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_closing_bulanan'");
if ((int)$cekTabelCutoff->fetchColumn() > 0) {
    $qCutoff = $db->prepare('SELECT c.*,u.nama_lengkap AS nama_teller FROM teller_closing_bulanan c LEFT JOIN users u ON u.id=c.teller_id WHERE c.bulan=? LIMIT 1');
    $qCutoff->execute([$bulan]);
    $cutoffKasBulanan = $qCutoff->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($cutoffKasBulanan && !empty($cutoffKasBulanan['ringkasan_json'])) {
        $ringkasanCutoff = json_decode((string)$cutoffKasBulanan['ringkasan_json'], true);
        if (is_array($ringkasanCutoff) && isset($ringkasanCutoff['cutoff_mingguan']) && is_array($ringkasanCutoff['cutoff_mingguan'])) {
            $cutoffKasMingguan = $ringkasanCutoff['cutoff_mingguan'];
        }
    }
}
$fields = [
    'kas_minggu_1'=>'Kas Minggu 1','kas_minggu_2'=>'Kas Minggu 2',
    'kas_minggu_3'=>'Kas Minggu 3','kas_minggu_4'=>'Kas Minggu 4','kas_minggu_5'=>'Kas Minggu 5',
    'transfer'=>'Transfer (total bulan ini)','piutang_agt'=>'Piutang Anggota (Pinjaman Beredar) AGT',
    'piutang_agtj'=>'Piutang Anggota (Pinjaman Beredar) AGTJ','bunga_agt'=>'Piutang Bunga AGT (belum dibayar)','bunga_agtj'=>'Piutang Bunga AGTJ (belum dibayar)',
    'inventaris'=>'Inventaris Kantor','hutang_usaha'=>'Hutang Usaha','shu_belum_dibagi'=>'SHU Belum Dibagi (AGT lunas)',
    'cadangan_dana'=>'Cadangan Dana','biaya_gaji'=>'Biaya Gaji',
    'biaya_administrasi'=>'Biaya Administrasi','biaya_perlengkapan'=>'Biaya Perlengkapan Kantor',
    'biaya_sewa'=>'Biaya Sewa','biaya_penyusutan'=>'Penyusutan Perlengkapan Kantor',
    'pendapatan_jasa'=>'Pendapatan Jasa Pinjaman',
];
$ratios = [
    'rasio_piutang_lancar'=>'Piutang Lancar','rasio_menunggak'=>'Menunggak',
    'rasio_denda'=>'Denda','rasio_simpanan'=>'Simpanan','rasio_bunga'=>'Bunga',
];
$preview = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['preview']);
$record = null;
if ($preview) {
    $data = [];
    foreach (array_merge($fields, $ratios) as $key => $label) {
        $raw = trim((string) ($_POST[$key] ?? '0'));
        if ($raw === '') $raw = '0';
        if (!is_numeric($raw) || (float) $raw < 0 || (isset($ratios[$key]) && (float) $raw > 100)) {
            http_response_code(400);
            exit('Nilai ' . htmlspecialchars($label) . ' tidak valid.');
        }
        $data[$key] = round((float) $raw, 2);
    }
    $awalPeriode=$bulan.'-01';$akhirPeriode=date('Y-m-t',strtotime($awalPeriode));
    $qSimpanan=$db->prepare("SELECT js.id,js.nama_jenis,COALESCE(SUM(CASE WHEN t.jenis_transaksi='setoran' THEN t.jumlah WHEN t.jenis_transaksi='penarikan' THEN -t.jumlah ELSE 0 END),0) AS nominal FROM jenis_simpanan js LEFT JOIN transaksi t ON t.jenis_simpanan_id=js.id AND t.tanggal_transaksi>=? AND t.tanggal_transaksi<? AND t.jenis_transaksi IN ('setoran','penarikan') AND COALESCE(t.keterangan,'') NOT LIKE '%DIBATALKAN%' WHERE js.kode_jenis NOT IN ('ANG','BONUS','SHU') GROUP BY js.id,js.nama_jenis ORDER BY js.nama_jenis");
    $qSimpanan->execute([$awalPeriode,date('Y-m-d',strtotime($akhirPeriode.' +1 day'))]);
    $data['simpanan_per_jenis']=array_map(static fn($row)=>['id'=>(int)$row['id'],'nama'=>(string)$row['nama_jenis'],'nominal'=>(float)$row['nominal']],$qSimpanan->fetchAll(PDO::FETCH_ASSOC));
    $ttdBendahara = (string) ($_POST['ttd_bendahara'] ?? '');
    $ttdPengurus = (string) ($_POST['ttd_pengurus'] ?? '');
} else {
    $q = $db->prepare("SELECT c.*,u.nama_lengkap dikunci_oleh_nama FROM closing_laporan_keuangan c LEFT JOIN users u ON u.id=c.dikunci_oleh WHERE c.bulan=?");
    $q->execute([$bulan]);
    $record = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$record) {
        http_response_code(404);
        exit('Draft closing belum tersimpan. Gunakan tombol Pratinjau data saat ini dari formulir.');
    }
    $data = json_decode((string) $record['data_json'], true);
    if (!is_array($data)) $data = [];
    $ttdBendahara = (string) ($record['ttd_bendahara'] ?? '');
    $ttdPengurus = (string) ($record['ttd_pengurus'] ?? '');
}
$data = array_merge(array_fill_keys(array_merge(array_keys($fields), array_keys($ratios)), 0.0), $data);
if ((float)$data['transfer']===0.0 && isset($data['bank_bri'])) $data['transfer']=(float)$data['bank_bri'];
if ((float)$data['bunga_agt']===0.0 && isset($data['bunga'])) $data['bunga_agt']=(float)$data['bunga'];
if (empty($data['simpanan_per_jenis'])) {
    $data['simpanan_per_jenis']=[];
    foreach (['simpanan_pokok'=>'Simpanan Pokok','simpanan_sukarela'=>'Simpanan Sukarela','simpanan_anggota'=>'Simpanan Anggota'] as $oldKey=>$name) {
        if ((float)($data[$oldKey]??0)!==0.0) $data['simpanan_per_jenis'][]=['nama'=>$name,'nominal'=>(float)$data[$oldKey]];
    }
}
$asetKeys = ['kas_minggu_1','kas_minggu_2','kas_minggu_3','kas_minggu_4','kas_minggu_5','transfer','piutang_agt','piutang_agtj','bunga_agt','bunga_agtj','inventaris'];
$liabilitasKeys = ['hutang_usaha','shu_belum_dibagi','cadangan_dana'];
$simpananRows = is_array($data['simpanan_per_jenis'] ?? null) ? $data['simpanan_per_jenis'] : [];
$totalSimpanan = 0.0;
foreach ($simpananRows as $simpananRow) $totalSimpanan += (float)($simpananRow['nominal'] ?? 0);
$totalAset = array_sum(array_map(static fn($k)=>(float)$data[$k], $asetKeys));
$totalLiabilitas = $totalSimpanan + array_sum(array_map(static fn($k)=>(float)$data[$k], $liabilitasKeys));
$biayaOperasional = (float)$data['biaya_gaji']+(float)$data['biaya_administrasi']+(float)$data['biaya_perlengkapan']+(float)$data['biaya_sewa'];
$biayaNonOperasional = (float)$data['biaya_penyusutan'];
$totalBiaya = $biayaOperasional+$biayaNonOperasional;
$labaBersih = (float)$data['pendapatan_jasa']-$totalBiaya;
$selisih = $totalAset-$totalLiabilitas;
$tanggal = date('d/m/Y');
$q = $db->query('SELECT nama,alamat FROM koperasi WHERE id=1');
$koperasi = $q->fetch(PDO::FETCH_ASSOC) ?: ['nama'=>APP_NAME,'alamat'=>''];

$pdf = new TCPDF('P','mm','A4',true,'UTF-8',false);
$pdf->SetCreator(APP_NAME);
$pdf->SetTitle('Closing Bulanan Keuangan '.$bulan);
$pdf->SetMargins(15,14,15);
$pdf->SetAutoPageBreak(true,18);
$pdf->AddPage();
$pdf->SetFillColor(5,72,52);
$pdf->Rect(0,0,210,31,'F');
$pdf->SetTextColor(255,255,255);
$pdf->SetY(7);
$pdf->SetFont('helvetica','B',15);
$pdf->Cell(0,8,$koperasi['nama'],0,1,'C');
$pdf->SetFont('helvetica','',10);
$pdf->Cell(0,6,'CLOSING BULANAN · '.date('F Y',strtotime($bulan.'-01')),0,1,'C');
$pdf->SetTextColor(30,50,43);
$pdf->SetY(36);
$pdf->SetFont('helvetica','',9);
$pdf->Cell(90,6,'Periode: '.$bulan,0,0);
$pdf->Cell(0,6,'Tanggal laporan: '.$tanggal,0,1,'R');
if ($record) {
    $pdf->Cell(0,6,'Status: '.strtoupper($record['status']).(!empty($record['dikunci_oleh_nama'])?' · Dikunci oleh '.$record['dikunci_oleh_nama']:''),0,1);
} else {
    $pdf->Cell(0,6,'Status: PRATINJAU · belum disimpan',0,1);
}

$section = static function (TCPDF $pdf, string $title, array $keys, array $labels, array $data, ?string $totalLabel = null, ?float $total = null): void {
    $pdf->Ln(2);
    $pdf->SetFillColor(232,241,236);
    $pdf->SetFont('helvetica','B',10);
    $pdf->Cell(0,7,$title,0,1,'L',true);
    $pdf->SetFont('helvetica','',9);
    foreach ($keys as $key) {
        $pdf->Cell(132,6,'  '.$labels[$key],0,0,'L');
        $pdf->Cell(48,6,formatRupiah($data[$key] ?? 0),0,1,'R');
    }
    if ($totalLabel !== null) {
        $pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);
        $pdf->SetFont('helvetica','B',9);
        $pdf->Cell(132,7,$totalLabel,0,0,'L',true);
        $pdf->Cell(48,7,formatRupiah($total ?? 0),0,1,'R',true);
        $pdf->SetTextColor(30,50,43);$pdf->SetFont('helvetica','',9);
    }
};
$section($pdf,'ASET / HARTA',$asetKeys,$fields,$data,'TOTAL ASET',$totalAset);
if ($simpananRows) {
    $pdf->Ln(2);$pdf->SetFillColor(232,241,236);$pdf->SetFont('helvetica','B',10);$pdf->Cell(0,7,'SIMPANAN ANGGOTA PER KATEGORI',0,1,'L',true);$pdf->SetFont('helvetica','',9);
    foreach ($simpananRows as $simpananRow) {$pdf->Cell(132,6,'  '.(string)($simpananRow['nama']??'Simpanan'),0,0,'L');$pdf->Cell(48,6,formatRupiah($simpananRow['nominal']??0),0,1,'R');}
}
$section($pdf,'KEWAJIBAN + MODAL',$liabilitasKeys,$fields,$data,'TOTAL KEWAJIBAN + MODAL',$totalLiabilitas);
$pdf->Ln(2);
$pdf->SetFont('helvetica','B',10);
$pdf->SetFillColor(abs($selisih)<=0.01?220:255,abs($selisih)<=0.01?241:232,abs($selisih)<=0.01?228:228);
$pdf->Cell(132,8,'CEK BALANCE · Aset − Kewajiban + Modal',1,0,'L',true);
$pdf->Cell(48,8,formatRupiah($selisih).(abs($selisih)<=0.01?' · BALANCE':' · SELISIH'),1,1,'R',true);
$section($pdf,'PENGELUARAN OPERASIONAL',['biaya_gaji','biaya_administrasi','biaya_perlengkapan','biaya_sewa'],$fields,$data,'TOTAL BIAYA OPERASIONAL',$biayaOperasional);
$section($pdf,'PENGELUARAN NON OPERASIONAL',['biaya_penyusutan'],$fields,$data,'TOTAL BIAYA NON OPERASIONAL',$biayaNonOperasional);
$section($pdf,'RINGKASAN BULAN INI',['pendapatan_jasa'],$fields,$data);
$pdf->SetFont('helvetica','',9);
$pdf->Cell(132,6,'Total biaya operasional + non operasional',1,0);
$pdf->Cell(48,6,formatRupiah($totalBiaya),1,1,'R');
$pdf->SetFont('helvetica','B',10);
$pdf->Cell(132,8,'LABA BERSIH BULAN INI',1,0);
$pdf->Cell(48,8,formatRupiah($labaBersih),1,1,'R');
$pdf->Ln(2);
$pdf->SetFont('helvetica','B',10);
$pdf->Cell(0,7,'Catatan / Rasio',0,1);
$pdf->SetFont('helvetica','',9);
foreach ($ratios as $key=>$label) $pdf->Cell(0,5,$label.': '.number_format((float)$data[$key],2,',','.').'%',0,1);

if ($cutoffKasBulanan) {
    $pdf->Ln(3);
    $pdf->SetFont('helvetica','B',10);
    $pdf->SetFillColor(232,241,236);
    $pdf->Cell(180,7,'REKAP CUT OFF MINGGUAN TELLER Â· STATUS '.strtoupper((string)$cutoffKasBulanan['status']),1,1,'L',true);
    $pdf->SetFont('helvetica','',8);
    $pdf->Cell(180,6,'Teller: '.($cutoffKasBulanan['nama_teller'] ?? 'Teller').' | Kas awal: '.formatRupiah($cutoffKasBulanan['saldo_awal']).' | Kas masuk: '.formatRupiah($cutoffKasBulanan['total_masuk']).' | Transfer: '.formatRupiah($cutoffKasBulanan['transfer_non_tunai']).' | Kas keluar: '.formatRupiah($cutoffKasBulanan['total_keluar']).' | Kas akhir: '.formatRupiah($cutoffKasBulanan['saldo_akhir']),1,1,'L');
    $widths=[36,18,25,25,25,25,26];
    $headers=['Periode','Status','Saldo awal','Masuk','Transfer','Keluar','Saldo akhir'];
    $pdf->SetFont('helvetica','B',7);
    foreach ($headers as $i=>$header) $pdf->Cell($widths[$i],6,$header,1,0,'C',true);
    $pdf->Ln();
    $pdf->SetFont('helvetica','',7);
    foreach ($cutoffKasMingguan as $week) {
        $periodText=substr((string)($week['periode_mulai']??''),5).' s.d. '.substr((string)($week['periode_selesai']??''),5);
        $values=[$periodText,(string)($week['status']??'-'),formatRupiah($week['saldo_awal']??0),formatRupiah($week['total_masuk']??0),formatRupiah($week['transfer_non_tunai']??0),formatRupiah($week['total_keluar']??0),formatRupiah($week['saldo_akhir']??0)];
        foreach ($values as $i=>$value) $pdf->Cell($widths[$i],6,$value,1,0,$i<2?'C':'R');
        $pdf->Ln();
    }
}

$pdf->Ln(8);
if ($pdf->GetY()>240) $pdf->AddPage();
$sigY=$pdf->GetY();
$pdf->SetFont('helvetica','',9);
$pdf->Cell(90,6,'Dibuat Oleh / Bendahara',0,0,'C');
$pdf->Cell(90,6,'Disetujui Oleh / Pengurus Koperasi',0,1,'C');
$signatures=[$ttdBendahara,$ttdPengurus];
foreach ($signatures as $i=>$signature) {
    $signature=preg_replace('/\s+/','',trim($signature));
    if (preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#',$signature,$m)) {
        $binary=base64_decode($m[2],true);
        $format=strtolower($m[1])==='png'?'PNG':'JPG';
        if ($binary!==false&&strlen($binary)>100) $pdf->Image('@'.$binary,$i===0?38:128,$sigY+7,35,15,$format);
    }
}
$pdf->SetY($sigY+25);
$pdf->Cell(90,6,'( __________________________ )',0,0,'C');
$pdf->Cell(90,6,'( __________________________ )',0,1,'C');
$pdf->SetFont('helvetica','I',8);
$pdf->Ln(3);
$pdf->MultiCell(0,5,'Catatan: Seluruh pos diisi dari pembukuan dan dokumen pendukung periode yang dipilih. Angka contoh pada template Word tidak digunakan sebagai nilai otomatis.',0,'L');
$pdf->Output('closing-bulanan-'.$bulan.'.pdf','I');
