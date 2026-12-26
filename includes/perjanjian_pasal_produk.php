<?php
/** Pasal yang sama dipakai draft dan surat setelah pencairan. */
function perjanjianPasalProduk(array $v): string
{
    $e=static fn($x)=>htmlspecialchars((string)$x,ENT_QUOTES,'UTF-8');
    $rp=static fn($x)=>'Rp'.number_format((float)$x,0,',','.').',-';
    $row=static fn($title,$body)=>'<div class="article"><b>'.$title.'</b></div><div>'.$body.'</div>';
    $jaminan=!empty($v['jaminan']);$pokok=(float)$v['pokok'];$denda=(float)$v['denda'];
    $jenis=$e($v['jenis_barang']??'-');$detail=nl2br($e($v['detail_barang']??''));
    if($jaminan){
        $out=$row('PASAL 1 - JUMLAH HUTANG','PIHAK PERTAMA memberikan pinjaman kepada PIHAK KEDUA sebesar '.$rp($pokok).' ('.$e(terbilangRupiah($pokok)).') yang diterima secara penuh tanpa potongan pada saat penandatanganan.');
        $out.=$row('PASAL 2 - JANGKA WAKTU &amp; JATUH TEMPO','Jatuh tempo: '.$e($v['akhir']).'. Keterlambatan dikenakan denda '.$rp($denda).' per minggu (1-7 hari keterlambatan dihitung satu minggu). Bunga sesuai tenor: '.$e($v['bunga_persen']).'% ('.$rp($v['total_bunga']).'). Total kewajiban: '.$rp($v['total']).'.');
        $tambahan='';
        foreach(['kapasitas_memori'=>'Kapasitas memori','nama_pemilik_stnk'=>'Nama pemilik STNK'] as $key=>$label){$value=trim((string)($v[$key]??''));if($value!==''&&stripos((string)($v['detail_barang']??''),$label.':')===false)$tambahan.='<br><b>'.$label.':</b> '.$e($value);}
        $out.=$row('PASAL 3 - JAMINAN','Sebagai jaminan atas hutang tersebut, PIHAK KEDUA menyerahkan jaminan berupa:<br><b>Jenis:</b> '.$jenis.'<br>'.$detail.$tambahan.'<br>Jaminan tersebut dikembalikan sepenuhnya setelah hutang dan seluruh bunga lunas 100%.');
        $out.=$row('PASAL 4 - WANPRESTASI','Apabila kewajiban belum dilunasi dalam tiga bulan setelah jatuh tempo, PIHAK PERTAMA dapat menjual jaminan untuk pelunasan. Kelebihan hasil penjualan dikembalikan; kekurangan tetap menjadi kewajiban PIHAK KEDUA.');
        return $out.$row('PASAL 5 - PENYELESAIAN SENGKETA','Perselisihan diselesaikan melalui musyawarah terlebih dahulu, kemudian melalui jalur hukum yang berlaku.').'<p>Demikian surat perjanjian ini dibuat dengan sebenarnya tanpa paksaan dari pihak manapun dan dapat dipertanggungjawabkan secara hukum.</p>';
    }
    $out=$row('PASAL 1: JUMLAH PINJAMAN','1. PIHAK PERTAMA setuju memberikan pinjaman kepada PIHAK KEDUA sebesar '.$rp($pokok).' ('.$e(terbilangRupiah($pokok)).').<br>2. PIHAK KEDUA menerima pinjaman tersebut penuh tanpa potongan atau 100%.');
    $out.=$row('PASAL 2: TUJUAN PINJAMAN','Pinjaman digunakan untuk keperluan: '.$e($v['tujuan']??'-'));
    $out.=$row('PASAL 3: BUNGA DAN JANGKA WAKTU','1. Jangka waktu pinjaman: '.$e($v['tenor']).' bulan terhitung sejak '.$e($v['mulai']??'-').' s/d '.$e($v['akhir']).'.<br>2. Suku bunga menggunakan sistem bunga flat.<br>3. Total bunga '.$e($v['bunga_persen']).'% selama tenor: '.$rp($v['total_bunga']).'.<br>4. Total yang harus dibayar: '.$rp($v['total']).'.');
    $out.=$row('PASAL 4: CARA PEMBAYARAN','1. Pembayaran dilakukan secara '.$e($v['frekuensi']).', '.$e($v['jumlah_cicilan']).' kali.<br>2. Besar cicilan: '.$rp($v['angsuran']).' per periode / lihat Tabel Angsuran di Lampiran.<br>3. Pembayaran dilakukan setiap hari: '.$e($v['hari_angsuran']??'-').'.');
    $out.=$row('PASAL 5: DENDA KETERLAMBATAN','Apabila PIHAK KEDUA terlambat membayar, dikenakan denda '.$e($v['persen_denda']??'0').'% atau '.$rp($denda).' per hari.');
    $out.=$row('PASAL 6: JAMINAN','PIHAK KEDUA menyerahkan fotokopi KK dan KTP suami/istri atau anggota keluarga yang diketahui dan disetujui oleh PIHAK KEDUA.');
    $out.=$row('PASAL 7: WANPRESTASI','Apabila dua cicilan berturut-turut belum dibayar, PIHAK PERTAMA dapat menagih sisa hutang.');
    return $out.$row('PASAL 8: PENYELESAIAN SENGKETA','Perselisihan diselesaikan secara musyawarah. Jika tidak tercapai, diselesaikan di Pengadilan Negeri.').'<p>Demikian surat perjanjian hutang piutang ini dibuat dengan sebenar-benarnya dalam keadaan sadar tanpa paksaan dari pihak manapun.</p>';
}
