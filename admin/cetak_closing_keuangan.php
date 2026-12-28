<?php
require_once __DIR__ . '/../config/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
require_once __DIR__ . '/../includes/cutoff_harian_helper.php';
require_once __DIR__ . '/../includes/closing_metrics_helper.php';
require_once __DIR__ . '/../includes/perjanjian_helper.php';
require_once __DIR__ . '/../includes/statement_pdf_helper.php';
if (!isLoggedIn() || !isAdmin()) {
    http_response_code(403);
    exit('Akses ditolak.');
}

$bulan = (string) ($_POST['bulan'] ?? $_GET['bulan'] ?? '');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $bulan)) {
    http_response_code(400);
    exit('Periode tidak valid.');
}
$closingMetrics = closingHitungMetrikBulanan($db, $bulan);
$aturanSurat = pengaturanPerjanjian($db);
$namaPengurusDefault = trim((string)($aturanSurat['nama_pihak_pertama'] ?? ''));
$namaBendahara = '';
$namaPengurus = $namaPengurusDefault;
$contoh = $_SERVER['REQUEST_METHOD'] === 'GET' && (string)($_GET['contoh'] ?? '') === '1';
$cutoffKasBulanan = null;
$cutoffKasMingguan = [];
$cekTabelCutoff = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_closing_bulanan'");
if (!$contoh && (int)$cekTabelCutoff->fetchColumn() > 0) {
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
$cutoffKasHarian = [];
foreach ($cutoffKasMingguan as $week) {
    $weekSnapshot = json_decode((string)($week['ringkasan_json'] ?? ''), true) ?: [];
    foreach (($weekSnapshot['cutoff_harian'] ?? []) as $dailyRow) {
        if (!empty($dailyRow['tanggal'])) $cutoffKasHarian[(string)$dailyRow['tanggal']] = $dailyRow;
    }
}
if (!$contoh && !$cutoffKasHarian) {
    $cekHarian = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_cutoff_harian'");
    if ((int)$cekHarian->fetchColumn() > 0) {
        $qDaily = $db->prepare('SELECT * FROM teller_cutoff_harian WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal');
        $qDaily->execute([$bulan.'-01', date('Y-m-t', strtotime($bulan.'-01'))]);
        foreach ($qDaily->fetchAll(PDO::FETCH_ASSOC) as $dailyRow) $cutoffKasHarian[(string)$dailyRow['tanggal']] = $dailyRow;
    }
}
ksort($cutoffKasHarian);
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
if ($contoh) {
    // Data ilustrasi untuk memeriksa tata letak PDF; tidak disimpan ke database.
    $data = [
        'kas_minggu_1'=>1000000,'kas_minggu_2'=>1200000,'kas_minggu_3'=>1400000,'kas_minggu_4'=>1500000,'kas_minggu_5'=>1550000,
        'transfer'=>8000000,'piutang_agt'=>40000000,'piutang_agtj'=>20000000,'bunga_agt'=>2000000,'bunga_agtj'=>1000000,'inventaris'=>3500000,
        'hutang_usaha'=>2000000,'shu_belum_dibagi'=>1150000,'cadangan_dana'=>68000000,
        'biaya_gaji'=>1500000,'biaya_administrasi'=>250000,'biaya_perlengkapan'=>100000,'biaya_sewa'=>500000,'biaya_penyusutan'=>150000,
        'pendapatan_jasa'=>4000000,
        'rasio_piutang_lancar'=>92,'rasio_menunggak'=>8,'rasio_denda'=>2,'rasio_simpanan'=>15,'rasio_bunga'=>12,
        'simpanan_per_jenis'=>[
            ['nama'=>'Simpanan Pokok','nominal'=>2500000],
            ['nama'=>'Simpanan Wajib','nominal'=>3750000],
            ['nama'=>'Simpanan Sukarela','nominal'=>3750000],
        ],
    ];
    $ttdBendahara = '';
    $ttdPengurus = '';
    $cutoffKasBulanan = null;
    $cutoffKasMingguan = [];
    $cutoffKasHarian = [];
} elseif ($preview) {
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
    $data['nama_bendahara'] = trim((string)($_POST['nama_bendahara'] ?? ''));
    $data['nama_pengurus'] = $namaPengurusDefault;
    if ($data['nama_bendahara'] === '') {
        http_response_code(400);
        exit('Nama Bendahara wajib diisi untuk pratinjau PDF.');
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
        // Periode lama tetap bisa dicetak sebagai pratinjau tanpa membuat draft/closing baru.
        $data = array_fill_keys(array_merge(array_keys($fields), array_keys($ratios)), 0.0);
        $awalBulan = $bulan . '-01';
        $akhirBulan = date('Y-m-t', strtotime($awalBulan));
        if ($cutoffKasBulanan && in_array((string)$cutoffKasBulanan['status'], ['terkirim','diterima'], true)) {
            foreach ($cutoffKasMingguan as $index => $week) {
                $key = 'kas_minggu_' . ((int)$index + 1);
                if (array_key_exists($key, $data)) $data[$key] = (float)($week['saldo_akhir'] ?? 0);
            }
            $data['transfer'] = (float)($cutoffKasBulanan['transfer_non_tunai'] ?? 0);
        }
        $data['piutang_agt']=$closingMetrics['pokok']['agt'];
        $data['piutang_agtj']=$closingMetrics['pokok']['agtj'];
        $data['bunga_agt']=$closingMetrics['bunga_sisa']['agt'];
        $data['bunga_agtj']=$closingMetrics['bunga_sisa']['agtj'];
        $data['pendapatan_jasa']=$closingMetrics['bunga_masuk'];
        $qSimpanan=$db->prepare("SELECT js.id,js.nama_jenis,COALESCE(SUM(CASE WHEN t.jenis_transaksi='setoran' THEN t.jumlah WHEN t.jenis_transaksi='penarikan' THEN -t.jumlah ELSE 0 END),0) nominal FROM jenis_simpanan js LEFT JOIN transaksi t ON t.jenis_simpanan_id=js.id AND t.tanggal_transaksi>=? AND t.tanggal_transaksi<? AND t.jenis_transaksi IN ('setoran','penarikan') AND COALESCE(t.keterangan,'') NOT LIKE '%DIBATALKAN%' WHERE js.kode_jenis NOT IN ('ANG','BONUS','SHU') GROUP BY js.id,js.nama_jenis ORDER BY js.nama_jenis");
        $qSimpanan->execute([$awalBulan,date('Y-m-d',strtotime($akhirBulan.' +1 day'))]);
        $data['simpanan_per_jenis']=array_map(static fn($row)=>['id'=>(int)$row['id'],'nama'=>(string)$row['nama_jenis'],'nominal'=>(float)$row['nominal']],$qSimpanan->fetchAll(PDO::FETCH_ASSOC));
        $qShu=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='shu_hak_pinjaman'");
        if((int)$qShu->fetchColumn()>0)$data['shu_belum_dibagi']=(float)$db->query("SELECT COALESCE(SUM(h.jumlah),0) FROM shu_hak_pinjaman h JOIN pinjaman p ON p.id=h.pinjaman_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id WHERE h.status_bayar='belum' AND h.kategori_snapshot='anggota' AND h.jenis='pelunasan' AND p.status='lunas' AND jp.memerlukan_jaminan=0")->fetchColumn();
        $ttdBendahara='';
        $ttdPengurus='';
    } else {
        $data = json_decode((string) $record['data_json'], true);
        if (!is_array($data)) $data = [];
        $ttdBendahara = (string) ($record['ttd_bendahara'] ?? '');
        $ttdPengurus = (string) ($record['ttd_pengurus'] ?? '');
    }
}
$data = array_merge(array_fill_keys(array_merge(array_keys($fields), array_keys($ratios)), 0.0), $data);
if (!$record || ($record['status'] ?? '') !== 'terkunci') {
    $data['piutang_agt']=$closingMetrics['pokok']['agt'];
    $data['piutang_agtj']=$closingMetrics['pokok']['agtj'];
    $data['bunga_agt']=$closingMetrics['bunga_sisa']['agt'];
    $data['bunga_agtj']=$closingMetrics['bunga_sisa']['agtj'];
    $data['pendapatan_jasa']=$closingMetrics['bunga_masuk'];
}
if ((float)$data['transfer']===0.0 && isset($data['bank_bri'])) $data['transfer']=(float)$data['bank_bri'];
if ((float)$data['bunga_agt']===0.0 && isset($data['bunga'])) $data['bunga_agt']=(float)$data['bunga'];
if (empty($data['simpanan_per_jenis'])) {
    $data['simpanan_per_jenis']=[];
    foreach (['simpanan_pokok'=>'Simpanan Pokok','simpanan_sukarela'=>'Simpanan Sukarela','simpanan_anggota'=>'Simpanan Anggota'] as $oldKey=>$name) {
        if ((float)($data[$oldKey]??0)!==0.0) $data['simpanan_per_jenis'][]=['nama'=>$name,'nominal'=>(float)$data[$oldKey]];
    }
}
$metricsForReport = ($record && ($record['status'] ?? '') === 'terkunci' && is_array($data['catatan_transparan'] ?? null))
    ? array_replace($closingMetrics, $data['catatan_transparan'])
    : $closingMetrics;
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
$q = $db->query('SELECT nama,alamat,telepon,nomor_badan_hukum,logo,logo_pdf FROM koperasi WHERE id=1');
$koperasi = $q->fetch(PDO::FETCH_ASSOC) ?: ['nama'=>APP_NAME,'alamat'=>'','telepon'=>'','nomor_badan_hukum'=>''];

if (!class_exists('ClosingWatermarkPDF')) {
    class ClosingWatermarkPDF extends TCPDF {
        public string $watermarkPath='';
        public function Header(): void {
            if ($this->watermarkPath==='' || !is_file($this->watermarkPath)) return;
            $this->setAlpha(0.10);
            [$logoW,$logoH]=statementLogoDimensions($this->watermarkPath,24,14);
            $pageW=$this->getPageWidth();$pageH=$this->getPageHeight();
            for($row=-1;$row<(int)ceil($pageH/25)+1;$row++)for($col=-1;$col<(int)ceil($pageW/31)+1;$col++){
                $x=7+($col*31)+(($row%2)?15:0);$y=10+($row*25);
                $this->StartTransform();$this->Rotate(35,$x+($logoW/2),$y+($logoH/2));
                $this->Image($this->watermarkPath,$x,$y,$logoW,$logoH,'','','',false,300);$this->StopTransform();
            }
            $this->setPageMark();$this->setAlpha(1);
        }
    }
}
$pdf = new ClosingWatermarkPDF('P','mm','A4',true,'UTF-8',false);
$pdf->watermarkPath = statementLogoPath($koperasi);
$pdf->SetCreator(APP_NAME);
$pdf->SetTitle('Closing Bulanan Keuangan '.$bulan);
$pdf->SetMargins(8,10,8);
$pdf->SetAutoPageBreak(true,16);
$pdf->AddPage();
$contentW=194;
$coopName=trim((string)($koperasi['nama']??''))?:APP_NAME;
$coopAddress=trim((string)($koperasi['alamat']??''));
$coopLegal=trim((string)($koperasi['nomor_badan_hukum']??''));
$coopPhone=trim((string)($koperasi['telepon']??''));
$pdf->SetFillColor(5,72,52);
$pdf->Rect(0,0,210,37,'F');
$logoHeader = statementLogoPath($koperasi);
if ($logoHeader !== '' && is_file($logoHeader)) $pdf->Image($logoHeader, 10, 4, 24, 24, '', '', '', false, 300);
$pdf->SetTextColor(255,255,255);
$pdf->SetXY(39,4);
$pdf->SetFont('helvetica','B',15);
$pdf->Cell(160,8,$coopName,0,1,'L');
$pdf->SetX(39);$pdf->SetTextColor(255,220,70);$pdf->SetFont('helvetica','',8);
$pdf->Cell(160,5,$coopAddress,0,1,'L');
$pdf->SetX(39);$pdf->SetTextColor(255,255,255);$pdf->SetFont('helvetica','',8);
$legalLine=trim(($coopLegal!==''?'No. Badan Hukum / Izin Usaha: '.$coopLegal:'').($coopLegal!==''&&$coopPhone!==''?'  |  ':'').($coopPhone!==''?'Telp. '.$coopPhone:''));
$pdf->Cell(160,5,$legalLine,0,1,'L');
$pdf->SetX(39);$pdf->SetFont('helvetica','B',12);
$pdf->Cell(160,8,'LAPORAN CLOSING',0,1,'L');
$pdf->SetTextColor(30,40,35);
$pdf->SetY(39);
$pdf->SetFillColor(255,244,184);
$pdf->SetFont('helvetica','B',9);
$balanceText=abs($selisih)<=0.01?'BALANCE':'SELISIH '.formatRupiah(abs($selisih));
$pdf->Cell($contentW,8,'Periode '.$bulan.'  |  Total Aset '.formatRupiah($totalAset).'  |  Kewajiban + Modal '.formatRupiah($totalLiabilitas).'  |  '.$balanceText,0,1,'L',true);
$pdf->SetFont('helvetica','',8);
$pdf->Cell($contentW,6,'Status: '.($contoh?'CONTOH / PRATINJAU':($record?strtoupper((string)$record['status']):'PRATINJAU')).'  |  Tanggal cetak: '.$tanggal,0,1);

$sectionTitle=static function(TCPDF $pdf,string $title,float $width):void{
    $pdf->Ln(3);$pdf->SetTextColor(20,30,25);$pdf->SetFont('helvetica','B',10);
    $pdf->Cell($width,6,$title,0,1,'L');
};
$rowsTable=static function(TCPDF $pdf,array $rows,float $width,bool $showTotal=false,?string $totalLabel=null,?float $total=null):void{
    $left=$width-42;
    $pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);$pdf->SetFont('helvetica','B',8);
    $pdf->Cell($left,7,'POS LAPORAN',0,0,'L',true);$pdf->Cell(42,7,'NOMINAL',0,1,'R',true);
    $pdf->SetTextColor(25,35,30);$pdf->SetFont('helvetica','',8);
    foreach($rows as $row){
        $pdf->Cell($left,6,'  '.(string)$row[0],0,0,'L');$pdf->Cell(42,6,formatRupiah($row[1]),0,1,'R');
    }
    if($showTotal){
        $pdf->SetFillColor(255,244,184);$pdf->SetTextColor(20,30,25);$pdf->SetFont('helvetica','B',8);
        $pdf->Cell($left,7,(string)$totalLabel,0,0,'L',true);$pdf->Cell(42,7,formatRupiah($total??0),0,1,'R',true);
    }
};
$asetRows=[];foreach($asetKeys as $key)$asetRows[]=[$fields[$key],(float)$data[$key]];
$sectionTitle($pdf,'A. ASET / HARTA',$contentW);$rowsTable($pdf,$asetRows,$contentW,true,'TOTAL ASET',$totalAset);
$liabilitasRows=[];foreach($simpananRows as $row)$liabilitasRows[]=[(string)($row['nama']??'Simpanan'),(float)($row['nominal']??0)];
foreach($liabilitasKeys as $key)$liabilitasRows[]=[$fields[$key],(float)$data[$key]];
$sectionTitle($pdf,'B. KEWAJIBAN + MODAL',$contentW);$rowsTable($pdf,$liabilitasRows,$contentW,true,'TOTAL KEWAJIBAN + MODAL',$totalLiabilitas);
$pdf->Ln(2);$pdf->SetFillColor(255,244,184);$pdf->SetTextColor(20,30,25);$pdf->SetFont('helvetica','B',9);
$pdf->Cell(152,8,'CEK BALANCE : ASET = KEWAJIBAN + MODAL - BALANCE',0,0,'L',true);
$pdf->Cell(42,8,formatRupiah(abs($selisih)).(abs($selisih)<=0.01?' - BALANCE':' - SELISIH'),0,1,'R',true);
$opKeys=['biaya_gaji','biaya_administrasi','biaya_perlengkapan','biaya_sewa'];$opRows=[];foreach($opKeys as $key)$opRows[]=[$fields[$key],(float)$data[$key]];
$sectionTitle($pdf,'C. PENGELUARAN OPERASIONAL',$contentW);$rowsTable($pdf,$opRows,$contentW,true,'TOTAL BIAYA OPERASIONAL',$biayaOperasional);
$sectionTitle($pdf,'PENGELUARAN NON OPERASIONAL',$contentW);$rowsTable($pdf,[[$fields['biaya_penyusutan'],(float)$data['biaya_penyusutan']]],$contentW,true,'TOTAL BIAYA NON OPERASIONAL',$biayaNonOperasional);
$sectionTitle($pdf,'CATATAN / RINCIAN TRANSAKSI BULAN '.$bulan,$contentW);
$notes=[
    ['Piutang lancar',formatRupiah($metricsForReport['pokok']['lancar']).' · '.$metricsForReport['pokok']['pinjaman_lancar'].' pinjaman tanpa angsuran lewat jatuh tempo, '.number_format($metricsForReport['pokok']['persen_lancar'],2,',','.').'% sisa pokok'],
    ['Menunggak',formatRupiah($metricsForReport['pokok']['menunggak']).' · '.$metricsForReport['pokok']['pinjaman_menunggak'].' pinjaman memiliki angsuran lewat jatuh tempo, '.number_format($metricsForReport['pokok']['persen_menunggak'],2,',','.').'% sisa pokok'],
    ['Denda diterima bulan ini',formatRupiah($metricsForReport['denda_masuk']).' · '.$metricsForReport['transaksi_denda'].' transaksi dari '.$metricsForReport['nasabah_denda'].' nasabah'],
    ['Simpanan bulan ini','Setoran '.formatRupiah($metricsForReport['simpanan_setoran']).' - penarikan '.formatRupiah($metricsForReport['simpanan_penarikan']).' = neto '.formatRupiah($metricsForReport['simpanan_neto']).' · '.$metricsForReport['anggota_simpanan'].' anggota / '.$metricsForReport['transaksi_simpanan'].' transaksi'],
    ['Bunga diterima bulan ini',formatRupiah($metricsForReport['bunga_masuk']).' · '.$metricsForReport['transaksi_bunga'].' pembayaran dari '.$metricsForReport['nasabah_bunga'].' nasabah'],
];
$pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);$pdf->SetFont('helvetica','B',8);
$pdf->Cell(58,7,'KETERANGAN',0,0,'L',true);$pdf->Cell(136,7,'DASAR / HASIL PERIODE',0,1,'L',true);
$pdf->SetTextColor(25,35,30);$pdf->SetFont('helvetica','',7.5);
foreach($notes as $note){$pdf->Cell(58,7,$note[0],0,0,'L');$pdf->MultiCell(136,7,$note[1],0,'L',false,1);}
$sectionTitle($pdf,'D. RINGKASAN BULAN INI',$contentW);
$rowsTable($pdf,[[$fields['pendapatan_jasa'],(float)$data['pendapatan_jasa']],['Biaya operasional + non operasional',$totalBiaya],['Laba Bersih Bulan Ini',$labaBersih]],$contentW);

if($cutoffKasBulanan){
    $sectionTitle($pdf,'REKAP CUT OFF MINGGUAN TELLER - STATUS '.strtoupper((string)$cutoffKasBulanan['status']),$contentW);
    $weeklyWidths=[38,21,18,27,27,27,36];$weeklyHeaders=['Periode','Status','Hari','Masuk','Transfer','Keluar','Saldo akhir'];
    $pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);$pdf->SetFont('helvetica','B',7);
    foreach($weeklyHeaders as $i=>$label)$pdf->Cell($weeklyWidths[$i],7,$label,0,0,'C',true);$pdf->Ln();
    $pdf->SetTextColor(25,35,30);$pdf->SetFont('helvetica','',7);
    foreach($cutoffKasMingguan as $week){
        $values=[substr((string)($week['periode_mulai']??''),5).' - '.substr((string)($week['periode_selesai']??''),5),(string)($week['status']??'-'),(string)($week['jumlah_harian']??0),formatRupiah($week['total_masuk']??0),formatRupiah($week['transfer_non_tunai']??0),formatRupiah($week['total_keluar']??0),formatRupiah($week['saldo_akhir']??0)];
        foreach($values as $i=>$value)$pdf->Cell($weeklyWidths[$i],6,$value,0,0,$i<3?'C':'R');$pdf->Ln();
    }
}
if($cutoffKasHarian){
    if($pdf->GetY()>238)$pdf->AddPage();$sectionTitle($pdf,'LAMPIRAN - RINCIAN CUT OFF HARIAN',$contentW);
    $dailyWidths=[38,22,27,27,23,28,29];$dailyHeaders=['Hari / tanggal','Status','Saldo awal','Masuk','Transfer','Keluar','Kas fisik'];
    $pdf->SetFillColor(5,72,52);$pdf->SetTextColor(255,255,255);$pdf->SetFont('helvetica','B',7);
    foreach($dailyHeaders as $i=>$label)$pdf->Cell($dailyWidths[$i],7,$label,0,0,'C',true);$pdf->Ln();
    $pdf->SetTextColor(25,35,30);$pdf->SetFont('helvetica','',7);
    foreach($cutoffKasHarian as $day){
        $values=[cutoffHarianNamaTanggal((string)$day['tanggal']),(string)($day['status']??'-'),formatRupiah($day['saldo_awal']??0),formatRupiah($day['total_masuk']??0),formatRupiah($day['transfer_non_tunai']??0),formatRupiah($day['total_keluar']??0),formatRupiah($day['saldo_fisik']??0)];
        foreach($values as $i=>$value)$pdf->Cell($dailyWidths[$i],6,$value,0,0,$i<2?'C':'R');$pdf->Ln();
    }
}
$savedClosingData = is_array($data ?? null) ? $data : (json_decode((string)($record['data_json'] ?? ''), true) ?: []);
$namaBendahara = trim((string)($namaBendahara ?: ($savedClosingData['nama_bendahara'] ?? '')));
$namaPengurus = trim((string)($namaPengurus ?: ($savedClosingData['nama_pengurus'] ?? $namaPengurusDefault)));
$pdf->Ln(7);if($pdf->GetY()>244)$pdf->AddPage();$sigY=$pdf->GetY();$pdf->SetFont('helvetica','',9);
$pdf->Cell(97,6,'Dibuat Oleh - Bendahara',0,0,'C');$pdf->Cell(97,6,'Disetujui Oleh - Pengurus Koperasi',0,1,'C');
$signatures=[$ttdBendahara,$ttdPengurus];
foreach($signatures as $i=>$signature){$signature=preg_replace('/\s+/','',trim($signature));if(preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#',$signature,$m)){$binary=base64_decode($m[2],true);$format=strtolower($m[1])==='png'?'PNG':'JPG';if($binary!==false&&strlen($binary)>100)$pdf->Image('@'.$binary,$i===0?38:135,$sigY+7,35,15,$format);}}
$pdf->SetY($sigY+25);$pdf->Cell(97,6,'( '.($namaBendahara!==''?$namaBendahara:'__________________________').' )',0,0,'C');$pdf->Cell(97,6,'( '.($namaPengurus!==''?$namaPengurus:'__________________________').' )',0,1,'C');$pdf->Output('closing-bulanan-'.$bulan.'.pdf','I');
