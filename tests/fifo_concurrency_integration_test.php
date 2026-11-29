<?php
if (!getenv('DB_NAME') || stripos(getenv('DB_NAME'), 'test') === false) {fwrite(STDERR,"Database test wajib.\n");exit(1);}
require __DIR__.'/../config/config.php';
require __DIR__.'/../config/functions.php';
function isAdmin(){return true;}
$admin=(int)$db->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$_SESSION=['role'=>'admin','user_id'=>$admin];
if(($argv[1]??'')==='worker') {
    $db->beginTransaction();
    try {
        $q=$db->prepare("SELECT * FROM pembayaran_angsuran WHERE id=? AND status='menunggu' FOR UPDATE");$q->execute([(int)$argv[2]]);$b=$q->fetch();
        if(!$b){$db->rollBack();echo 'ALREADY';exit;}
        terapkanPembayaranAngsuran($db,(int)$b['pinjaman_id'],(float)$b['jumlah'],$admin,'transfer','anggota',(int)$b['id']);
        $db->commit();echo 'ACCEPTED';exit;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,$e->getMessage());exit(1);}
}
$p=$db->query("SELECT p.id,p.anggota_id FROM pinjaman p WHERE p.status='aktif' AND EXISTS(SELECT 1 FROM angsuran a WHERE a.pinjaman_id=p.id AND a.status<>'lunas' AND a.jumlah_angsuran-a.jumlah_terbayar>=1000) LIMIT 1")->fetch();
if(!$p)throw new RuntimeException('Fixture pinjaman diperlukan.');
$db->prepare("INSERT INTO pembayaran_angsuran(kode_pembayaran,anggota_id,pinjaman_id,jumlah,metode,status,jenis,user_id) VALUES(?,?,?,1000,'transfer','menunggu','anggota',?)")->execute(['AUDIT-CONCURRENT-'.bin2hex(random_bytes(5)),$p['anggota_id'],$p['id'],$admin]);
$id=(int)$db->lastInsertId();$workers=[];
try{
    for($i=0;$i<2;$i++){$pipes=[];$process=proc_open([PHP_BINARY,__FILE__,'worker',(string)$id],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$workers[]=[$process,$pipes];}
    $accepted=0;$already=0;
    foreach($workers as [$process,$pipes]){$out=trim(stream_get_contents($pipes[1]),"\xEF\xBB\xBF \r\n\t");$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($process)!==0)throw new RuntimeException($err);$accepted+=($out==='ACCEPTED');$already+=($out==='ALREADY');}
    if($accepted!==1||$already!==1)throw new RuntimeException('Verifikasi paralel tidak idempoten.');
    $q=$db->prepare('SELECT SUM(jumlah) FROM pembayaran_angsuran_alokasi WHERE pembayaran_id=?');$q->execute([$id]);
    if(abs((float)$q->fetchColumn()-1000)>0.005)throw new RuntimeException('Alokasi transfer ganda.');
    echo "Dua proses verifikasi paralel: satu diterima, satu ditolak; alokasi tepat Rp1000.\n";
}finally{
    $q=$db->prepare('SELECT status FROM pembayaran_angsuran WHERE id=?');$q->execute([$id]);
    if($q->fetchColumn()==='diterima'){$db->beginTransaction();batalkanPembayaranFIFO($db,$id,$admin,'Pemulihan pengujian konkurensi');$db->commit();}
}
