<?php
require_once __DIR__.'/cutoff_harian_helper.php';

function jurnalHarianSchemaAda(PDO $db): bool
{
    $q=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('teller_jurnal_harian','teller_jurnal_harian_detail','teller_jurnal_harian_audit')");
    return (int)$q->fetchColumn()===3;
}

function jurnalHarianSumber(PDO $db,string $tanggal): array
{
    $saldoAwal=cutoffHarianSaldoAwal($db,$tanggal);
    if($saldoAwal===null) throw new RuntimeException('Saldo awal belum tersedia atau Cut Off sebelumnya belum disetujui.');
    $events=[[
        'source_key'=>'opening:'.$tanggal,'waktu'=>'00:00:00','keterangan'=>'Saldo Awal Kas Pagi',
        'debit_akun'=>'Kas Tunai','kredit_akun'=>cutoffHarianTanggalSaldoAwal($db,$tanggal)===$tanggal?'Modal Awal':'Saldo Awal Periode',
        'jumlah'=>$saldoAwal,'metode'=>'-','is_koreksi'=>0,
    ]];

    $q=$db->prepare("SELECT k.id,k.transaksi_id,k.jenis,k.jumlah,k.keterangan,k.tanggal,t.jenis_transaksi,js.kode_jenis,
            CASE WHEN EXISTS (
                SELECT 1 FROM layanan_pembayaran lp LEFT JOIN pembayaran_angsuran pa ON pa.id=lp.pembayaran_angsuran_id
                WHERE COALESCE(lp.transaksi_id,pa.transaksi_id)=k.transaksi_id AND lp.metode='transfer' AND lp.dibatalkan_at IS NULL
            ) OR EXISTS (
                SELECT 1 FROM layanan_bayar_denda bd WHERE bd.transaksi_id=k.transaksi_id AND bd.metode='transfer'
            ) THEN 1 ELSE 0 END AS transfer
        FROM kas k LEFT JOIN transaksi t ON t.id=k.transaksi_id
        LEFT JOIN jenis_simpanan js ON js.id=t.jenis_simpanan_id
        LEFT JOIN kas_saldo_awal sa ON sa.kas_id=k.id
        WHERE DATE(k.tanggal)=? AND k.jumlah>0 AND sa.id IS NULL
          AND COALESCE(k.keterangan,'') NOT LIKE '%DIBATALKAN%'
        ORDER BY k.tanggal,k.id");
    $q->execute([$tanggal]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $description=trim((string)($row['keterangan']??'Transaksi kas'));
        if(stripos($description,'Pencairan Pinjaman')!==false) continue;
        $amount=(float)$row['jumlah'];
        $transfer=(int)$row['transfer']===1;
        $cashAccount=$transfer?'Bank (Transfer)':'Kas Tunai';
        $code=(string)($row['kode_jenis']??'');
        $type=(string)($row['jenis_transaksi']??'');
        $direction=(string)$row['jenis'];
        if($direction==='masuk'){
            if(stripos($description,'Setoran modal tambahan')!==false) $counter='Modal Tambahan';
            elseif(stripos($description,'Pembayaran denda')!==false) $counter='Pendapatan Denda + Admin';
            elseif(stripos($description,'Pembayaran angsuran')!==false || $code==='ANG') $counter='Piutang Angsuran';
            elseif($type==='setoran'&&!in_array($code,['ANG','BONUS','SHU'],true)) $counter='Simpanan Anggota';
            else $counter='Penerimaan Kas Lain';
            $debitAccount=$cashAccount;$creditAccount=$counter;
        }else{
            if($type==='penarikan'&&!in_array($code,['BONUS','SHU'],true)) $counter='Simpanan Anggota';
            else $counter='Pengeluaran Kas Lain';
            $debitAccount=$counter;$creditAccount=$cashAccount;
        }
        $events[]=[
            'source_key'=>'kas:'.(int)$row['id'],'waktu'=>date('H:i:s',strtotime((string)$row['tanggal'])),
            'keterangan'=>$description,'debit_akun'=>$debitAccount,'kredit_akun'=>$creditAccount,
            'jumlah'=>$amount,'metode'=>$transfer?'Transfer':'Tunai','is_koreksi'=>0,
        ];
    }

    if (cutoffHarianSurplusSchemaAda($db)) {
        $q=$db->prepare("SELECT id,nominal,rekening_tujuan,referensi,tanggal FROM kas_setoran_surplus WHERE tanggal=? AND status='tercatat' ORDER BY id");
        $q->execute([$tanggal]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $description='Setoran surplus laci ke rekening kantor - '.trim((string)$row['rekening_tujuan']);
            if(trim((string)$row['referensi'])!=='') $description.=' ('.trim((string)$row['referensi']).')';
            $events[]=[
                'source_key'=>'surplus:setoran:'.(int)$row['id'],'waktu'=>date('H:i:s',strtotime((string)$row['tanggal'])),
                'keterangan'=>$description,'debit_akun'=>'Bank (Transfer)','kredit_akun'=>'Kas Tunai',
                'jumlah'=>(float)$row['nominal'],'metode'=>'Transfer','is_koreksi'=>0,
            ];
        }
    }

    $q=$db->prepare("SELECT p.id,p.kode_pinjaman,p.jumlah_pinjaman,p.tanggal_pencairan,a.nama_lengkap
        FROM pinjaman p JOIN anggota a ON a.id=p.anggota_id
        WHERE p.tanggal_pencairan=? AND p.status IN ('aktif','lunas','macet','reschedule')
        ORDER BY p.id");
    $q->execute([$tanggal]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $events[]=[
            'source_key'=>'pinjaman:'.(int)$row['id'],'waktu'=>'12:00:00',
            'keterangan'=>'Pencairan Pinjaman '.$row['kode_pinjaman'].' - '.$row['nama_lengkap'],
            'debit_akun'=>'Piutang Pinjaman','kredit_akun'=>'Kas Tunai','jumlah'=>(float)$row['jumlah_pinjaman'],
            'metode'=>'Tunai','is_koreksi'=>0,
        ];
    }
    usort($events,static fn($a,$b)=>strcmp((string)$a['waktu'],(string)$b['waktu'])?:strcmp((string)$a['source_key'],(string)$b['source_key']));
    $signature=hash('sha256',json_encode($events,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    return ['events'=>$events,'signature'=>$signature,'saldo_awal'=>$saldoAwal,'ringkasan'=>cutoffHarianRingkasan($db,$tanggal)];
}

function jurnalHarianBarisDariSumber(array $events,int $version): array
{
    $rows=[];$seq=0;
    foreach($events as $event){
        $seq++;$no='JRN-'.str_pad((string)$seq,3,'0',STR_PAD_LEFT);$base=[
            'versi'=>$version,'no_jurnal'=>$no,'waktu'=>$event['waktu'],'keterangan'=>$event['keterangan'],
            'metode'=>$event['metode'],'sumber_key'=>$event['source_key'],'is_koreksi'=>(int)$event['is_koreksi'],
        ];
        $rows[]=$base+['urutan'=>count($rows)+1,'akun'=>$event['debit_akun'],'debit'=>(float)$event['jumlah'],'kredit'=>0.0];
        $rows[]=$base+['urutan'=>count($rows)+1,'akun'=>$event['kredit_akun'],'debit'=>0.0,'kredit'=>(float)$event['jumlah']];
    }
    return $rows;
}

function jurnalHarianHitung(PDO $db,int $jurnalId,int $version): array
{
    $q=$db->prepare("SELECT COALESCE(SUM(debit),0) debit,COALESCE(SUM(kredit),0) kredit,
        COALESCE(SUM(CASE WHEN akun='Kas Tunai' THEN debit ELSE 0 END),0) kas_debit,
        COALESCE(SUM(CASE WHEN akun='Kas Tunai' THEN kredit ELSE 0 END),0) kas_kredit
        FROM teller_jurnal_harian_detail WHERE jurnal_id=? AND versi=?");
    $q->execute([$jurnalId,$version]);return $q->fetch(PDO::FETCH_ASSOC)?:['debit'=>0,'kredit'=>0,'kas_debit'=>0,'kas_kredit'=>0];
}

function jurnalHarianAmbil(PDO $db,string $tanggal): ?array
{
    $q=$db->prepare('SELECT j.*,u.nama_lengkap AS nama_teller FROM teller_jurnal_harian j LEFT JOIN users u ON u.id=j.teller_id WHERE j.tanggal=? LIMIT 1');
    $q->execute([$tanggal]);$header=$q->fetch(PDO::FETCH_ASSOC);if(!$header)return null;
    $detail=$db->prepare('SELECT * FROM teller_jurnal_harian_detail WHERE jurnal_id=? AND versi=? ORDER BY urutan,id');
    $detail->execute([(int)$header['id'],(int)$header['versi']]);$header['details']=$detail->fetchAll(PDO::FETCH_ASSOC);
    $header['summary']=json_decode((string)$header['ringkasan_json'],true)?:[];
    return $header;
}

function jurnalHarianBuat(PDO $db,string $tanggal,int $userId,string $shift,string $lpm): int
{
    $db->beginTransaction();
    try{
        $db->query('SELECT id FROM koperasi WHERE id=1 FOR UPDATE')->fetchColumn();
        $cut=$db->prepare('SELECT status FROM teller_cutoff_harian WHERE tanggal=? FOR UPDATE');$cut->execute([$tanggal]);$cutStatus=$cut->fetchColumn();
        if($cutStatus!==false&&$cutStatus!=='ditolak')throw new RuntimeException('Cut Off sudah dikirim permanen dan jurnal terkunci.');
        $q=$db->prepare('SELECT * FROM teller_jurnal_harian WHERE tanggal=? FOR UPDATE');$q->execute([$tanggal]);$header=$q->fetch(PDO::FETCH_ASSOC);
        if($header&&$header['status']!=='draft')throw new RuntimeException('Jurnal terkunci; minta Admin membuka revisi bila ada kesalahan.');
        $source=jurnalHarianSumber($db,$tanggal);
        $version=$header?(int)$header['versi']+1:1;
        $rows=jurnalHarianBarisDariSumber($source['events'],$version);
        if(!$header){
            $insert=$db->prepare("INSERT INTO teller_jurnal_harian(tanggal,teller_id,status,versi,shift,lpm,total_debit,total_kredit,saldo_awal,source_signature,ringkasan_json,diperbarui_at) VALUES(?,?,'draft',?,?,?,?,?,?,?,?,NOW())");
            $insert->execute([$tanggal,$userId,$version,$shift,$lpm,0,0,$source['saldo_awal'],$source['signature'],json_encode($source['ringkasan']+['saldo_awal'=>$source['saldo_awal']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
            $jurnalId=(int)$db->lastInsertId();
        }else{
            $jurnalId=(int)$header['id'];
            $db->prepare('UPDATE teller_jurnal_harian SET teller_id=?,versi=?,shift=?,lpm=?,saldo_awal=?,source_signature=?,ringkasan_json=?,diperbarui_at=NOW() WHERE id=?')
                ->execute([$userId,$version,$shift,$lpm,$source['saldo_awal'],$source['signature'],json_encode($source['ringkasan']+['saldo_awal'=>$source['saldo_awal']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$jurnalId]);
        }
        $save=$db->prepare('INSERT INTO teller_jurnal_harian_detail(jurnal_id,versi,urutan,no_jurnal,waktu,keterangan,akun,debit,kredit,metode,sumber_key,is_koreksi,diperbarui_oleh) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $debit=0.0;$credit=0.0;
        foreach($rows as $row){$save->execute([$jurnalId,$version,$row['urutan'],$row['no_jurnal'],$row['waktu'],$row['keterangan'],$row['akun'],$row['debit'],$row['kredit'],$row['metode'],$row['sumber_key'],$row['is_koreksi'],$userId]);$debit+=(float)$row['debit'];$credit+=(float)$row['kredit'];}
        $db->prepare('UPDATE teller_jurnal_harian SET total_debit=?,total_kredit=? WHERE id=?')->execute([$debit,$credit,$jurnalId]);
        $audit=$db->prepare('INSERT INTO teller_jurnal_harian_audit(jurnal_id,versi,aksi,sebelum_json,sesudah_json,catatan,user_id) VALUES(?,? ,\'generate\',?,?,?,?)');
        $audit->execute([$jurnalId,$version,$header?json_encode(['versi_sebelumnya'=>(int)$header['versi']]):null,json_encode(['jumlah_baris'=>count($rows),'source_signature'=>$source['signature']]),$header?'Jurnal diperbarui dari transaksi terbaru':'Jurnal harian dibuat dari transaksi hari ini',$userId]);
        $db->commit();return $jurnalId;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function jurnalHarianUpdateBaris(PDO $db,int $jurnalId,int $version,int $detailId,array $payload,int $userId,string $reason): void
{
    $db->beginTransaction();
    try{
        $q=$db->prepare("SELECT versi,status FROM teller_jurnal_harian WHERE id=? FOR UPDATE");$q->execute([$jurnalId]);$header=$q->fetch(PDO::FETCH_ASSOC);
        if(!$header||$header['status']!=='draft'||(int)$header['versi']!==$version)throw new RuntimeException('Jurnal sudah terkunci atau versinya berubah. Muat ulang halaman.');
        $q=$db->prepare('SELECT * FROM teller_jurnal_harian_detail WHERE id=? AND jurnal_id=? AND versi=? FOR UPDATE');$q->execute([$detailId,$jurnalId,$version]);$before=$q->fetch(PDO::FETCH_ASSOC);
        if(!$before)throw new RuntimeException('Baris jurnal tidak ditemukan.');
        $description=trim((string)($payload['keterangan']??''));$account=trim((string)($payload['akun']??''));$method=trim((string)($payload['metode']??'-'));
        $debit=(float)($payload['debit']??0);$credit=(float)($payload['kredit']??0);
        if($description===''||mb_strlen($description)>500||$account===''||mb_strlen($account)>120||mb_strlen($method)>50)throw new RuntimeException('Keterangan, akun, atau metode tidak valid.');
        if($debit<0||$credit<0||$debit>999999999999||$credit>999999999999||($debit>0&&$credit>0))throw new RuntimeException('Isi nominal pada salah satu kolom debit atau kredit.');
        if(mb_strlen($reason)<5||mb_strlen($reason)>500)throw new RuntimeException('Alasan koreksi wajib 5–500 karakter.');
        $after=['keterangan'=>$description,'akun'=>$account,'debit'=>$debit,'kredit'=>$credit,'metode'=>$method];
        $update=$db->prepare('UPDATE teller_jurnal_harian_detail SET keterangan=?,akun=?,debit=?,kredit=?,metode=?,diperbarui_oleh=?,diperbarui_at=NOW() WHERE id=? AND jurnal_id=? AND versi=?');
        $update->execute([$description,$account,$debit,$credit,$method,$userId,$detailId,$jurnalId,$version]);
        $audit=$db->prepare('INSERT INTO teller_jurnal_harian_audit(jurnal_id,detail_id,versi,aksi,sebelum_json,sesudah_json,catatan,user_id) VALUES(?,?,? ,\'edit\',?,?,?,?)');
        $audit->execute([$jurnalId,$detailId,$version,json_encode($before,JSON_UNESCAPED_UNICODE),json_encode($after,JSON_UNESCAPED_UNICODE),$reason,$userId]);
        $totals=jurnalHarianHitung($db,$jurnalId,$version);
        $db->prepare('UPDATE teller_jurnal_harian SET total_debit=?,total_kredit=?,diperbarui_at=NOW() WHERE id=?')->execute([$totals['debit'],$totals['kredit'],$jurnalId]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function jurnalHarianTambahKoreksi(PDO $db,int $jurnalId,int $version,int $userId,array $data): void
{
    $db->beginTransaction();
    try{
        $q=$db->prepare("SELECT status,versi FROM teller_jurnal_harian WHERE id=? FOR UPDATE");$q->execute([$jurnalId]);$header=$q->fetch(PDO::FETCH_ASSOC);
        if(!$header||$header['status']!=='draft'||(int)$header['versi']!==$version)throw new RuntimeException('Jurnal sudah terkunci atau versinya berubah.');
        $debitAccount=trim((string)($data['akun_debit']??''));$creditAccount=trim((string)($data['akun_kredit']??''));
        $description=trim((string)($data['keterangan']??''));$reason=trim((string)($data['alasan']??''));$amount=(float)($data['jumlah']??0);
        if($debitAccount===''||$creditAccount===''||$description===''||$amount<=0||$amount>999999999999||mb_strlen($description)>500||mb_strlen($debitAccount)>120||mb_strlen($creditAccount)>120)throw new RuntimeException('Lengkapi akun debit, akun kredit, keterangan, dan nominal koreksi yang valid.');
        if(mb_strlen($reason)<5||mb_strlen($reason)>500)throw new RuntimeException('Alasan koreksi wajib 5–500 karakter.');
        $next=(int)$db->query('SELECT COALESCE(MAX(urutan),0)+1 FROM teller_jurnal_harian_detail WHERE jurnal_id='.(int)$jurnalId.' AND versi='.(int)$version)->fetchColumn();
        $number='KOR-'.str_pad((string)(int)$db->query("SELECT COUNT(DISTINCT no_jurnal) FROM teller_jurnal_harian_detail WHERE jurnal_id=".(int)$jurnalId." AND versi=".(int)$version." AND is_koreksi=1")->fetchColumn()+1,3,'0',STR_PAD_LEFT);
        $key='koreksi:'.$jurnalId.':'.$version.':'.$next;
        $insert=$db->prepare('INSERT INTO teller_jurnal_harian_detail(jurnal_id,versi,urutan,no_jurnal,waktu,keterangan,akun,debit,kredit,metode,sumber_key,is_koreksi,diperbarui_oleh) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insert->execute([$jurnalId,$version,$next,$number,date('H:i:s'),$description,$debitAccount,$amount,0,'Koreksi',$key,1,$userId]);$debitId=(int)$db->lastInsertId();
        $insert->execute([$jurnalId,$version,$next+1,$number,date('H:i:s'),$description,$creditAccount,0,$amount,'Koreksi',$key,1,$userId]);$creditId=(int)$db->lastInsertId();
        $audit=$db->prepare("INSERT INTO teller_jurnal_harian_audit(jurnal_id,detail_id,versi,aksi,sebelum_json,sesudah_json,catatan,user_id) VALUES(?,?,?,'koreksi',NULL,?,?,?)");
        $after=json_encode(['no_jurnal'=>$number,'keterangan'=>$description,'akun_debit'=>$debitAccount,'akun_kredit'=>$creditAccount,'jumlah'=>$amount],JSON_UNESCAPED_UNICODE);
        $audit->execute([$jurnalId,$debitId,$version,$after,$reason,$userId]);$audit->execute([$jurnalId,$creditId,$version,$after,$reason,$userId]);
        $totals=jurnalHarianHitung($db,$jurnalId,$version);
        $db->prepare('UPDATE teller_jurnal_harian SET total_debit=?,total_kredit=?,diperbarui_at=NOW() WHERE id=?')->execute([$totals['debit'],$totals['kredit'],$jurnalId]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function jurnalHarianVerifikasi(PDO $db,array $journal,float $saldoSeharusnya): array
{
    $source=jurnalHarianSumber($db,(string)$journal['tanggal']);
    $totals=jurnalHarianHitung($db,(int)$journal['id'],(int)$journal['versi']);
    $errors=[];
    if((string)$journal['source_signature']!==$source['signature'])$errors[]='Transaksi sumber berubah sejak jurnal dibuat. Perbarui jurnal terlebih dahulu.';
    if(abs((float)$totals['debit']-(float)$totals['kredit'])>0.009)$errors[]='Total debit dan kredit jurnal belum balance.';
    if(abs(((float)$totals['kas_debit']-(float)$totals['kas_kredit'])-$saldoSeharusnya)>0.009)$errors[]='Jurnal akun Kas Tunai belum sama dengan saldo kas seharusnya.';
    return ['valid'=>!$errors,'errors'=>$errors,'totals'=>$totals];
}
