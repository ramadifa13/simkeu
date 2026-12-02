<?php
// Fixture demo cutoff harian. Jalankan dari terminal: php SEED_CUTOFF_HARIAN_DEMO.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Jalankan fixture ini melalui CLI.\n");
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/functions.php';
require_once __DIR__ . '/../../includes/cutoff_harian_helper.php';

$tanggal = date('Y-m-d');
$marker = 'TEST-CUTOFF-' . date('Ymd');
$codePrefix = 'CT' . date('ymd');
if ((int)$db->query("SELECT COUNT(*) FROM teller_cutoff_harian WHERE tanggal=CURDATE()")->fetchColumn() > 0) {
    exit("Cut Off hari ini sudah ada. Fixture tidak ditambahkan.\n");
}
$dupe = $db->prepare('SELECT COUNT(*) FROM transaksi WHERE kode_transaksi LIKE ?');
$dupe->execute([$codePrefix . '-%']);
if ((int)$dupe->fetchColumn() > 0) exit("Fixture hari ini sudah pernah dibuat. Bersihkan dulu dengan CLEANUP_CUTOFF_HARIAN_DEMO.php.\n");

$tellerId = (int)$db->query("SELECT id FROM users WHERE role='teller' ORDER BY id LIMIT 1")->fetchColumn();
$memberId = (int)$db->query("SELECT id FROM anggota ORDER BY id LIMIT 1")->fetchColumn();
$installmentKindId = (int)$db->query("SELECT id FROM jenis_simpanan WHERE kode_jenis='ANG' ORDER BY id LIMIT 1")->fetchColumn();
$savingsKindId = (int)$db->query("SELECT id FROM jenis_simpanan WHERE kode_jenis='SUKARELA' ORDER BY id LIMIT 1")->fetchColumn();
$link = $db->query("SELECT p.id pinjaman_id,a.id angsuran_id FROM pinjaman p JOIN angsuran a ON a.pinjaman_id=p.id WHERE p.status='aktif' ORDER BY p.id,a.angsuran_ke LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$tellerId || !$memberId || !$installmentKindId || !$savingsKindId || !$link) {
    exit("Data dasar untuk fixture tidak lengkap (Teller, anggota, jenis ANG/SUKARELA, atau pinjaman aktif).\n");
}

$db->beginTransaction();
try {
    $balance = (float)$db->query('SELECT COALESCE(saldo_sesudah,0) FROM kas ORDER BY id DESC LIMIT 1 FOR UPDATE')->fetchColumn();
    $add = static function (string $suffix, int $kindId, string $transactionType, string $cashType, float $amount, string $description, string $time) use ($db, $tanggal, $codePrefix, $memberId, $tellerId, &$balance): int {
        $code = $codePrefix . '-' . $suffix;
        $transaction = $db->prepare('INSERT INTO transaksi (kode_transaksi,anggota_id,jenis_simpanan_id,jenis_transaksi,jumlah,saldo_sebelum,saldo_sesudah,keterangan,user_id,tanggal_transaksi) VALUES (?,?,?,?,?,0,?,?,?,?)');
        $transaction->execute([$code,$memberId,$kindId,$transactionType,$amount,$amount,$description,$tellerId,$tanggal . ' ' . $time]);
        $transactionId = (int)$db->lastInsertId();
        $before = $balance;
        $balance += $cashType === 'masuk' ? $amount : -$amount;
        $cash = $db->prepare('INSERT INTO kas (transaksi_id,jenis,jumlah,saldo_sebelum,saldo_sesudah,keterangan,tanggal) VALUES (?,?,?,?,?,?,?)');
        $cash->execute([$transactionId,$cashType,$amount,$before,$balance,$description,$tanggal . ' ' . $time]);
        return $transactionId;
    };

    // 12 pembayaran angsuran = Rp 4.250.000; Rp 250.000 berupa transfer.
    $paymentAmounts = array_merge(array_fill(0, 10, 350000), [500000, 250000]);
    $transferTransactionId = 0;
    foreach ($paymentAmounts as $index => $amount) {
        $suffix = 'ANG-' . str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT);
        $method = $index === 11 ? 'transfer' : 'tunai';
        $description = 'Pembayaran angsuran ke-' . ($index + 1) . ' - ' . $marker;
        $id = $add($suffix, $installmentKindId, 'setoran', 'masuk', (float)$amount, $description, sprintf('%02d:%02d:00', 8 + intdiv($index, 4), ($index % 4) * 10));
        if ($method === 'transfer') $transferTransactionId = $id;
    }
    // 5 simpanan sukarela = Rp 1.000.000.
    for ($i = 1; $i <= 5; $i++) {
        $add('SIMP-' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), $savingsKindId, 'setoran', 'masuk', 200000, 'Setoran simpanan Sukarela - ' . $marker, sprintf('11:%02d:00', $i * 5));
    }
    // 3 denda masuk = Rp 45.000.
    for ($i = 1; $i <= 3; $i++) {
        $add('DENDA-' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), $installmentKindId, 'setoran', 'masuk', 15000, 'Pembayaran denda angsuran ke-' . $i . ' - ' . $marker, sprintf('13:%02d:00', $i * 5));
    }
    // 2 pencairan = Rp 4.000.000; 1 penarikan = Rp 250.000.
    for ($i = 1; $i <= 2; $i++) {
        $add('CAIR-' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), $installmentKindId, 'setoran', 'keluar', 2000000, 'Pencairan Pinjaman Baru - ' . $marker, sprintf('14:%02d:00', $i * 5));
    }
    $add('TARIK-01', $savingsKindId, 'penarikan', 'keluar', 250000, 'Penarikan simpanan - ' . $marker, '14:30:00');

    $service = $db->prepare("INSERT INTO layanan_pembayaran (angsuran_id,pinjaman_id,user_id,jenis,jumlah,metode,bukti,transaksi_id) VALUES (?,?,?,'angsuran',?,'transfer','',?)");
    $service->execute([(int)$link['angsuran_id'],(int)$link['pinjaman_id'],$tellerId,250000,$transferTransactionId]);
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Fixture gagal: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

$summary = cutoffHarianRingkasan($db, $tanggal);
echo "Fixture cutoff harian dibuat untuk $tanggal.\n";
echo "Angsuran: 12 transaksi / Rp 4.250.000 (termasuk transfer Rp 250.000)\n";
echo "Simpanan: 5 transaksi / Rp 1.000.000\n";
echo "Pencairan: 2 transaksi / Rp 4.000.000\n";
echo "Penarikan: 1 transaksi / Rp 250.000\n";
echo "Denda: 3 transaksi / Rp 45.000\n";
echo "Kas bersih hari ini setelah transfer non-tunai: " . formatRupiah((float)$summary['saldo_kas_bersih']) . "\n";
echo "Dengan saldo awal Rp 2.500.000, hitung fisik Rp 3.295.000: 15x Rp100rb, 25x Rp50rb, 20x Rp20rb, 10x Rp10rb, uang kecil Rp45rb.\n";
echo "Setelah mencoba, bersihkan dengan php database/fixtures/CLEANUP_CUTOFF_HARIAN_DEMO.php\n";
