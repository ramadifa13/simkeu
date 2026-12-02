<?php
// Hapus fixture demo cutoff yang dibuat oleh SEED_CUTOFF_HARIAN_DEMO.php.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Jalankan cleanup ini melalui CLI.\n");
}

require_once __DIR__ . '/../../config/config.php';

$fixtureDate = (string)($argv[1] ?? date('Ymd'));
if (!preg_match('/^\d{8}$/D', $fixtureDate)) exit("Format tanggal: YYYYMMDD.\n");
$marker = 'TEST-CUTOFF-' . $fixtureDate;
$codePrefix = 'CT' . substr($fixtureDate, 2);
$dateSql = substr($fixtureDate,0,4) . '-' . substr($fixtureDate,4,2) . '-' . substr($fixtureDate,6,2);
$q = $db->prepare('SELECT id,ringkasan_json FROM teller_cutoff_harian WHERE tanggal=? LIMIT 1');
$q->execute([$dateSql]);
$cutoff = $q->fetch(PDO::FETCH_ASSOC);
if ($cutoff) {
    $snapshot = json_decode((string)$cutoff['ringkasan_json'], true) ?: [];
    if (empty($snapshot['test_fixture'])) {
        exit("Cut Off hari ini bukan hasil fixture demo. Tidak ada data yang dihapus.\n");
    }
}

$q = $db->prepare('SELECT id FROM kas WHERE keterangan LIKE ? ORDER BY id');
$q->execute(['%' . $marker . '%']);
$cashIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
$q = $db->prepare('SELECT id FROM transaksi WHERE kode_transaksi LIKE ? ORDER BY id');
$q->execute([$codePrefix . '-%']);
$transactionIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
if (!$transactionIds) exit("Fixture untuk hari ini tidak ditemukan.\n");

$firstCashId = $cashIds ? min($cashIds) : 0;
$q = $db->prepare('SELECT id,saldo_sesudah FROM kas WHERE id<? ORDER BY id DESC LIMIT 1');
$q->execute([$firstCashId]);
$anchor = $q->fetch(PDO::FETCH_ASSOC) ?: ['id'=>0,'saldo_sesudah'=>0];
$balance = (float)$anchor['saldo_sesudah'];

$db->beginTransaction();
try {
    if ($cutoff) $db->prepare('DELETE FROM teller_cutoff_harian WHERE id=?')->execute([(int)$cutoff['id']]);
    $db->prepare('DELETE FROM layanan_pembayaran WHERE transaksi_id IN (SELECT id FROM transaksi WHERE kode_transaksi LIKE ?)')->execute([$codePrefix . '-%']);
    $db->prepare('DELETE FROM kas WHERE keterangan LIKE ?')->execute(['%' . $marker . '%']);
    $db->prepare('DELETE FROM transaksi WHERE kode_transaksi LIKE ?')->execute([$codePrefix . '-%']);

    // Rapikan kembali saldo buku kas setelah seluruh baris demo dikeluarkan.
    $q = $db->prepare('SELECT id,jenis,jumlah FROM kas WHERE id>? ORDER BY id');
    $q->execute([(int)$anchor['id']]);
    $update = $db->prepare('UPDATE kas SET saldo_sebelum=?,saldo_sesudah=? WHERE id=?');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $before = $balance;
        $balance += $row['jenis'] === 'masuk' ? (float)$row['jumlah'] : -(float)$row['jumlah'];
        $update->execute([$before,$balance,(int)$row['id']]);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, 'Cleanup gagal: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
echo "Fixture cutoff harian dan cutoff demo sudah dibersihkan; saldo buku kas setelahnya dihitung ulang.\n";
