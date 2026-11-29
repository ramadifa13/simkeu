<?php
if (!getenv('DB_NAME') || stripos(getenv('DB_NAME'), 'test') === false) exit("Database test wajib.\n");
require __DIR__.'/../config/config.php';
require __DIR__.'/../config/functions.php';
function isAdmin(){return ($_SESSION['role']??'')==='admin';}
$admin=(int)$db->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$_SESSION=['role'=>'admin','user_id'=>$admin];
$db->beginTransaction();
try {
    $p=$db->query("SELECT p.* FROM pinjaman p WHERE p.status='aktif' AND p.reschedule_parent_id IS NULL AND EXISTS(SELECT 1 FROM angsuran a WHERE a.pinjaman_id=p.id AND a.jumlah_terbayar=0 AND a.status<>'lunas') LIMIT 1")->fetch();
    if(!$p)throw new RuntimeException('Fixture pinjaman diperlukan.');
    $amount=1000.0;
    $first=terapkanPembayaranAngsuran($db,(int)$p['id'],$amount,$admin,'cash','petugas',null,'audit-first-'.bin2hex(random_bytes(8)));
    $expected=$first['alokasi'];
    batalkanPembayaranFIFO($db,$first['pembayaran_id'],$admin,'Pembatalan pengujian FIFO');
    $again=terapkanPembayaranAngsuran($db,(int)$p['id'],$amount,$admin,'cash','petugas',null,'audit-second-'.bin2hex(random_bytes(8)));
    if($again['alokasi']!==$expected)throw new RuntimeException('Pembayaran ulang setelah pembatalan mengubah alokasi.');
    batalkanPembayaranFIFO($db,$again['pembayaran_id'],$admin,'Pulihkan transaksi pengujian');
    $allocation=alokasiPembayaranFIFO($db,(int)$p['id'],(float)$expected[0]['jumlah_angsuran']-(float)$expected[0]['jumlah_terbayar_sebelum']);
    foreach($allocation as $a)if($a['bunga']<0 || $a['pokok']<0 || abs($a['pokok']+$a['bunga']-$a['jumlah'])>0.005)throw new RuntimeException('Komponen alokasi tidak seimbang.');
    $q=$db->prepare('SELECT sisa_pokok FROM pinjaman WHERE id=?');$q->execute([$p['id']]);
    if(abs((float)$q->fetchColumn()-(float)$p['sisa_pokok'])>0.005)throw new RuntimeException('Pokok tidak pulih.');
    $db->rollBack();echo "FIFO bayar, batal, bayar ulang dan pemulihan pokok lulus.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,$e->getMessage()."\n");exit(1);}
