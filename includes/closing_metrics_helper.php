<?php

/** Metrik closing bulanan dihitung pada tanggal akhir periode. */
function closingHitungMetrikBulanan(PDO $db, string $bulan): array
{
    $awal = $bulan . '-01';
    $akhir = date('Y-m-t', strtotime($awal));
    $awalBerikut = date('Y-m-d', strtotime($akhir . ' +1 day'));

    $qPinjaman = $db->prepare("SELECT jp.memerlukan_jaminan,p.jumlah_pinjaman,
        COALESCE((SELECT SUM(pa.pokok) FROM angsuran pa
            WHERE pa.pinjaman_id=p.id AND pa.status='lunas' AND pa.tanggal_bayar IS NOT NULL AND pa.tanggal_bayar<=?),0) AS pokok_terbayar,
        EXISTS(SELECT 1 FROM angsuran ax WHERE ax.pinjaman_id=p.id AND ax.tanggal_jatuh_tempo<=?
            AND (ax.tanggal_bayar IS NULL OR ax.tanggal_bayar>?)) AS ada_tunggakan
        FROM pinjaman p JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
        WHERE p.tanggal_pencairan<? AND p.status IN ('aktif','macet','reschedule','lunas')
          AND NOT EXISTS(SELECT 1 FROM audit_rescheduling ar WHERE ar.pinjaman_asal_id=p.id AND ar.dibuat_pada<?)");
    $qPinjaman->execute([$akhir, $akhir, $akhir, $awalBerikut, $awalBerikut]);
    $pokok = ['agt'=>0.0,'agtj'=>0.0,'lancar'=>0.0,'menunggak'=>0.0,'total'=>0.0,'pinjaman'=>0,'pinjaman_menunggak'=>0,'pinjaman_lancar'=>0];
    foreach ($qPinjaman->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $jaminan = !empty($row['memerlukan_jaminan']);
        $key = $jaminan ? 'agtj' : 'agt';
        $total = max(0,(float)$row['jumlah_pinjaman']-(float)$row['pokok_terbayar']);
        if($total<=0.009)continue;
        $tunggak = !empty($row['ada_tunggakan'])?$total:0.0;
        $pokok[$key] += $total;
        $pokok['menunggak'] += $tunggak;
        $pokok['lancar'] += max(0, $total - $tunggak);
        $pokok['total'] += $total;
        $pokok['pinjaman']++;
        if($tunggak>0)$pokok['pinjaman_menunggak']++;
    }
    $pokok['pinjaman_lancar']=max(0,$pokok['pinjaman']-$pokok['pinjaman_menunggak']);

    $qBungaSisa = $db->prepare("SELECT jp.memerlukan_jaminan,COALESCE(SUM(a.bunga),0) AS nominal
        FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id JOIN jenis_pinjaman jp ON jp.id=p.jenis_pinjaman_id
        WHERE p.tanggal_pencairan<? AND a.tanggal_jatuh_tempo<=?
          AND (a.tanggal_bayar IS NULL OR a.tanggal_bayar>?)
          AND NOT EXISTS(SELECT 1 FROM audit_rescheduling ar WHERE ar.pinjaman_asal_id=p.id AND ar.dibuat_pada<?)
        GROUP BY jp.memerlukan_jaminan");
    $qBungaSisa->execute([$awalBerikut,$akhir,$akhir,$awalBerikut]);
    $bungaSisa=['agt'=>0.0,'agtj'=>0.0];
    foreach($qBungaSisa->fetchAll(PDO::FETCH_ASSOC) as $row){$bungaSisa[!empty($row['memerlukan_jaminan'])?'agtj':'agt']=(float)$row['nominal'];}

    $qBungaMasuk=$db->prepare("SELECT COALESCE(SUM(a.bunga),0) nominal,COUNT(*) jumlah,COUNT(DISTINCT p.anggota_id) jumlah_nasabah
        FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id WHERE a.status='lunas' AND a.tanggal_bayar>=? AND a.tanggal_bayar<?");
    $qBungaMasuk->execute([$awal,$awalBerikut]);
    $bungaMasuk=$qBungaMasuk->fetch(PDO::FETCH_ASSOC)?:['nominal'=>0,'jumlah'=>0];

    $qDenda=$db->prepare("SELECT COALESCE(SUM(x.nominal),0) nominal,COUNT(*) jumlah,COUNT(DISTINCT x.anggota_id) jumlah_nasabah FROM (
        SELECT b.jumlah nominal,p.anggota_id FROM layanan_bayar_denda b JOIN pinjaman p ON p.id=b.pinjaman_id
        WHERE b.created_at>=? AND b.created_at<?
        UNION ALL
        SELECT GREATEST(a.denda-COALESCE((SELECT SUM(bx.jumlah) FROM layanan_bayar_denda bx WHERE bx.angsuran_id=a.id),0),0) nominal,p.anggota_id
        FROM angsuran a JOIN pinjaman p ON p.id=a.pinjaman_id
        WHERE a.status='lunas' AND a.tanggal_bayar>=? AND a.tanggal_bayar<? AND a.denda>0
          AND a.denda>COALESCE((SELECT SUM(byx.jumlah) FROM layanan_bayar_denda byx WHERE byx.angsuran_id=a.id),0)
    ) x");
    $qDenda->execute([$awal,$awalBerikut,$awal,$awalBerikut]);
    $denda=$qDenda->fetch(PDO::FETCH_ASSOC)?:['nominal'=>0,'jumlah'=>0];

    $qSimpanan=$db->prepare("SELECT
        COALESCE(SUM(CASE WHEN t.jenis_transaksi='setoran' THEN t.jumlah ELSE 0 END),0) AS setoran,
        COALESCE(SUM(CASE WHEN t.jenis_transaksi='penarikan' THEN t.jumlah ELSE 0 END),0) AS penarikan,
        COUNT(DISTINCT t.anggota_id) AS jumlah_anggota,
        COUNT(t.id) AS jumlah_transaksi
        FROM transaksi t JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
        WHERE t.tanggal_transaksi>=? AND t.tanggal_transaksi<?
          AND t.jenis_transaksi IN ('setoran','penarikan') AND js.kode_jenis NOT IN ('ANG','BONUS','SHU')
          AND COALESCE(t.keterangan,'') NOT LIKE '%DIBATALKAN%'");
    $qSimpanan->execute([$awal,$awalBerikut]);
    $savings=$qSimpanan->fetch(PDO::FETCH_ASSOC)?:['setoran'=>0,'penarikan'=>0,'jumlah_anggota'=>0,'jumlah_transaksi'=>0];

    $pokok['persen_lancar']=$pokok['total']>0?100*$pokok['lancar']/$pokok['total']:0;
    $pokok['persen_menunggak']=$pokok['total']>0?100*$pokok['menunggak']/$pokok['total']:0;
    return [
        'pokok'=>$pokok,'bunga_sisa'=>$bungaSisa,
        'bunga_masuk'=>(float)$bungaMasuk['nominal'],'transaksi_bunga'=>(int)$bungaMasuk['jumlah'],'nasabah_bunga'=>(int)($bungaMasuk['jumlah_nasabah']??0),
        'denda_masuk'=>(float)$denda['nominal'],'transaksi_denda'=>(int)$denda['jumlah'],'nasabah_denda'=>(int)($denda['jumlah_nasabah']??0),
        'simpanan_setoran'=>(float)$savings['setoran'],'simpanan_penarikan'=>(float)$savings['penarikan'],
        'simpanan_neto'=>(float)$savings['setoran']-(float)$savings['penarikan'],
        'anggota_simpanan'=>(int)$savings['jumlah_anggota'],'transaksi_simpanan'=>(int)$savings['jumlah_transaksi'],
    ];
}
