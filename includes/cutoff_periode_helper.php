<?php
require_once __DIR__.'/cutoff_harian_helper.php';

function cutoffPeriodeSchemaAda(PDO $db): bool
{
    $q=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('teller_cutoff_mingguan','teller_closing_bulanan')");
    return (int)$q->fetchColumn()===2;
}

function cutoffPeriodeMinggu(string $tanggalSabtu): array
{
    $end=DateTimeImmutable::createFromFormat('!Y-m-d',$tanggalSabtu);
    if(!$end||$end->format('Y-m-d')!==$tanggalSabtu)throw new InvalidArgumentException('Tanggal akhir periode tidak valid.');
    foreach(cutoffPeriodeDaftarMinggu($end->format('Y-m')) as $period){
        if($period['selesai']===$tanggalSabtu)return $period;
    }
    throw new InvalidArgumentException('Tanggal akhir periode mingguan harus hari Sabtu atau hari terakhir bulan.');
}

function cutoffPeriodeDaftarMinggu(string $bulan): array
{
    $first=DateTimeImmutable::createFromFormat('!Y-m-d',$bulan.'-01');
    if(!$first||$first->format('Y-m')!==$bulan)throw new InvalidArgumentException('Bulan tidak valid.');
    $last=$first->modify('last day of this month');$periods=[];$cursor=$first;
    while($cursor<=$last){
        $daysToSaturday=(6-(int)$cursor->format('N')+7)%7;
        $end=$cursor->modify('+'.$daysToSaturday.' days');
        if($end>$last)$end=$last;
        $periods[]=['mulai'=>$cursor->format('Y-m-d'),'selesai'=>$end->format('Y-m-d')];
        $cursor=$end->modify('+1 day');
    }
    return $periods;
}

function cutoffPeriodeMulaiOperasional(PDO $db,array $period,bool $wajib=false): string
{
    if(!cutoffHarianSaldoAwalSchemaAda($db)){
        if($wajib)throw new RuntimeException('Skema saldo awal kas belum tersedia. Jalankan MIGRASI_UNIVERSAL.sql.');
        return $period['mulai'];
    }
    $q=$db->prepare('SELECT tanggal_efektif FROM kas_saldo_awal WHERE tanggal_efektif<=? ORDER BY tanggal_efektif DESC,id DESC LIMIT 1');
    $q->execute([$period['selesai']]);$effective=$q->fetchColumn();
    if($effective===false){
        if($wajib)throw new RuntimeException('Saldo awal kas belum ditetapkan untuk pekan ini.');
        return $period['mulai'];
    }
    return max($period['mulai'],(string)$effective);
}

function cutoffPeriodeTanggalAkhirDalamBulan(string $bulan): array
{
    return array_column(cutoffPeriodeDaftarMinggu($bulan),'selesai');
}

function cutoffPeriodeSabtuDalamBulan(string $bulan): array
{
    // Alias lama dipertahankan agar pemanggil lama tetap kompatibel; daftar ini
    // juga menyertakan tanggal akhir bulan bila jatuh sebelum hari Sabtu.
    return cutoffPeriodeTanggalAkhirDalamBulan($bulan);
}

function cutoffPeriodeAmbilMingguan(PDO $db,string $sabtu): array
{
    $period=cutoffPeriodeMinggu($sabtu);
    $q=$db->prepare('SELECT * FROM teller_cutoff_mingguan WHERE periode_mulai=? AND periode_selesai=? LIMIT 1');
    $q->execute([$period['mulai'],$period['selesai']]);return $q->fetch(PDO::FETCH_ASSOC)?:[];
}

function cutoffPeriodeKirimMingguan(PDO $db,string $sabtu,int $tellerId,string $catatan=''): void
{
    $period=cutoffPeriodeMinggu($sabtu);
    if($period['selesai']>date('Y-m-d'))throw new RuntimeException('Cut Off mingguan hanya dapat dikirim setelah tanggal akhir periode selesai.');
    $mulaiOperasional=cutoffPeriodeMulaiOperasional($db,$period,true);
    $q=$db->prepare("SELECT tanggal,status,saldo_awal,total_masuk,transfer_non_tunai,total_keluar,saldo_fisik,ringkasan_json FROM teller_cutoff_harian WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal,id");
    $q->execute([$mulaiOperasional,$period['selesai']]);$daily=$q->fetchAll(PDO::FETCH_ASSOC);
    if(!$daily)throw new RuntimeException('Belum ada Cut Off Harian pada periode ini.');
    $surplusUnion=cutoffHarianSurplusSchemaAda($db)
        ? " UNION SELECT s.tanggal FROM kas_setoran_surplus s WHERE s.tanggal BETWEEN ? AND ? AND s.status='tercatat'"
        : '';
    $missing=$db->prepare("SELECT aktivitas.tanggal,c.status FROM (
        SELECT DISTINCT DATE(k.tanggal) AS tanggal FROM kas k LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id
        WHERE DATE(k.tanggal) BETWEEN ? AND ? AND sa.id IS NULL AND k.jumlah>0 AND COALESCE(k.keterangan,'') NOT LIKE '%DIBATALKAN%'
        UNION
        SELECT DISTINCT p.tanggal_pencairan AS tanggal FROM pinjaman p
        WHERE p.tanggal_pencairan BETWEEN ? AND ? AND p.status IN ('aktif','lunas','macet','reschedule')".$surplusUnion."
    ) aktivitas LEFT JOIN teller_cutoff_harian c ON c.tanggal=aktivitas.tanggal
    WHERE c.id IS NULL OR c.status<>'diterima' ORDER BY aktivitas.tanggal");
    $missingParams=[$mulaiOperasional,$period['selesai'],$mulaiOperasional,$period['selesai']];
    if($surplusUnion!=='')array_push($missingParams,$mulaiOperasional,$period['selesai']);
    $missing->execute($missingParams);$missingDays=$missing->fetchAll(PDO::FETCH_ASSOC);
    if($missingDays){
        $details=[];
        foreach($missingDays as $day){
            $status=$day['status']===null?'belum dibuat':($day['status']==='ditolak'?'ditolak, perlu dikirim ulang':'belum disetujui');
            $details[]=cutoffHarianNamaTanggal((string)$day['tanggal']).' ('.$status.')';
        }
        throw new RuntimeException('Cut Off Mingguan belum bisa dikirim. Aktivitas pada tanggal berikut belum tercakup Cut Off Harian yang disetujui: '.implode('; ',$details).'.');
    }
    $closingDaily=null;$in=0.0;$transfer=0.0;$out=0.0;
    foreach($daily as $row){if($row['status']!=='diterima')throw new RuntimeException('Cut Off Harian '.cutoffHarianNamaTanggal((string)$row['tanggal']).' berstatus '.strtoupper((string)$row['status']).'. Minta Admin menyetujui Cut Off tersebut terlebih dahulu.');$in+=(float)$row['total_masuk'];$transfer+=(float)$row['transfer_non_tunai'];$out+=(float)$row['total_keluar'];if($row['tanggal']===$period['selesai'])$closingDaily=$row;}
    if(!$closingDaily)throw new RuntimeException('Cut Off Harian pada tanggal akhir periode ('.cutoffHarianNamaTanggal($period['selesai']).') wajib ada dan disetujui Admin.');
    $existing=cutoffPeriodeAmbilMingguan($db,$sabtu);
    if($existing&&$existing['status']!=='ditolak')throw new RuntimeException('Rekap mingguan ini sudah dikirim atau disetujui dan tidak dapat diubah.');
    $json=json_encode(['cutoff_harian'=>$daily],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($existing){$q=$db->prepare("UPDATE teller_cutoff_mingguan SET teller_id=?,status='terkirim',jumlah_harian=?,saldo_awal=?,total_masuk=?,transfer_non_tunai=?,total_keluar=?,saldo_akhir=?,ringkasan_json=?,catatan=?,diterima_oleh=NULL,diterima_at=NULL,dikirim_at=NOW() WHERE id=? AND status='ditolak'");$q->execute([$tellerId,count($daily),(float)$daily[0]['saldo_awal'],$in,$transfer,$out,(float)$closingDaily['saldo_fisik'],$json,$catatan,(int)$existing['id']]);}
    else{$q=$db->prepare("INSERT INTO teller_cutoff_mingguan (periode_mulai,periode_selesai,teller_id,status,jumlah_harian,saldo_awal,total_masuk,transfer_non_tunai,total_keluar,saldo_akhir,ringkasan_json,catatan) VALUES (?,?,?,'terkirim',?,?,?,?,?,?,?,?)");$q->execute([$period['mulai'],$period['selesai'],$tellerId,count($daily),(float)$daily[0]['saldo_awal'],$in,$transfer,$out,(float)$closingDaily['saldo_fisik'],$json,$catatan]);}
}

function cutoffPeriodeKirimBulanan(PDO $db,string $bulan,int $tellerId,string $catatan=''): void
{
    $periods=cutoffPeriodeDaftarMinggu($bulan);$monthEnd=date('Y-m-t',strtotime($bulan.'-01'));if($monthEnd>date('Y-m-d'))throw new RuntimeException('Closing bulanan hanya dapat dikirim setelah bulan berakhir.');
    $effectiveStart=cutoffPeriodeMulaiOperasional($db,['mulai'=>$bulan.'-01','selesai'=>$monthEnd],false);
    $weeks=[];$in=0.0;$transfer=0.0;$out=0.0;
    $q=$db->prepare("SELECT * FROM teller_cutoff_mingguan WHERE periode_mulai=? AND periode_selesai=? AND status='diterima' LIMIT 1");
    foreach($periods as $period){
        if($period['selesai']<$effectiveStart)continue;
        $q->execute([$period['mulai'],$period['selesai']]);$week=$q->fetch(PDO::FETCH_ASSOC);
        if(!$week)throw new RuntimeException('Cut Off Mingguan '.cutoffHarianNamaTanggal($period['mulai']).' s.d. '.cutoffHarianNamaTanggal($period['selesai']).' belum disetujui Admin.');
        $weeks[]=$week;$in+=(float)$week['total_masuk'];$transfer+=(float)$week['transfer_non_tunai'];$out+=(float)$week['total_keluar'];
    }
    if(!$weeks)throw new RuntimeException('Belum ada Cut Off Mingguan pada bulan ini sejak saldo awal kas ditetapkan.');
    $q=$db->prepare('SELECT * FROM teller_closing_bulanan WHERE bulan=? LIMIT 1');$q->execute([$bulan]);$existing=$q->fetch(PDO::FETCH_ASSOC)?:[];
    if($existing&&$existing['status']!=='ditolak')throw new RuntimeException('Closing kas bulan ini sudah dikirim atau disetujui dan tidak dapat diubah.');
    $json=json_encode(['cutoff_mingguan'=>$weeks],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($existing){$q=$db->prepare("UPDATE teller_closing_bulanan SET teller_id=?,status='terkirim',jumlah_mingguan=?,saldo_awal=?,total_masuk=?,transfer_non_tunai=?,total_keluar=?,saldo_akhir=?,ringkasan_json=?,catatan=?,diterima_oleh=NULL,diterima_at=NULL,dikirim_at=NOW() WHERE id=? AND status='ditolak'");$q->execute([$tellerId,count($weeks),(float)$weeks[0]['saldo_awal'],$in,$transfer,$out,(float)$weeks[count($weeks)-1]['saldo_akhir'],$json,$catatan,(int)$existing['id']]);}
    else{$q=$db->prepare("INSERT INTO teller_closing_bulanan (bulan,teller_id,status,jumlah_mingguan,saldo_awal,total_masuk,transfer_non_tunai,total_keluar,saldo_akhir,ringkasan_json,catatan) VALUES (?,?,'terkirim',?,?,?,?,?,?,?,?)");$q->execute([$bulan,$tellerId,count($weeks),(float)$weeks[0]['saldo_awal'],$in,$transfer,$out,(float)$weeks[count($weeks)-1]['saldo_akhir'],$json,$catatan]);}
}
