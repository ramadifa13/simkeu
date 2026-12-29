<?php
require_once '../includes/auth.php';
require_once '../config/config.php';
require_once __DIR__ . '/../tcpdf/tcpdf.php';
require_once __DIR__ . '/../includes/statement_pdf_helper.php';

// Only admin can access this page
if (!isAdmin()) {
    $_SESSION['error'] = "Anda tidak memiliki akses ke halaman ini!";
    header("Location: dashboard.php");
    exit();
}

redirectJikaPostMelebihiBatas('pengaturan.php');

if ($_POST && isset($_POST['update_perjanjian'])) {
    try {
        $jabatan = trim($_POST['jabatan_admin'] ?? '');
        $nama_pihak_pertama = trim($_POST['nama_pihak_pertama'] ?? '');
        $nik_pihak_pertama = trim($_POST['nik_pihak_pertama'] ?? '');
        $alamat_pihak_pertama = trim($_POST['alamat_pihak_pertama'] ?? '');
        $telepon_pihak_pertama = trim($_POST['telepon_pihak_pertama'] ?? '');
        $lama = pengaturanPerjanjian($db);
        $versi = 'lengkap';
        $ringkas = (string)$lama['isi_ringkas'];
        $lengkap = trim($_POST['isi_lengkap'] ?? '');
        if ($jabatan === '' || $nama_pihak_pertama === '' || $lengkap === '') throw new Exception('Nama pihak pertama, jabatan, dan template surat wajib diisi');
        $ttd = bacaTtdRequest('ttd_admin', 'Tanda tangan Admin');
        if ($ttd === '') $ttd = (string) ($lama['ttd_admin'] ?? '');
        $ttd = validasiTtdDataUrl($ttd, 'Tanda tangan Admin');
        if ($ttd === '') throw new Exception('Tanda tangan Admin wajib diisi.');
        $stmt = $db->prepare("UPDATE pengaturan_perjanjian SET nama_pihak_pertama=?,nik_pihak_pertama=?,alamat_pihak_pertama=?,telepon_pihak_pertama=?,jabatan_admin=?, template_default=?, isi_ringkas=?, isi_lengkap=?, ttd_admin=?, updated_by=? WHERE id=1");
        $stmt->execute([$nama_pihak_pertama,$nik_pihak_pertama,$alamat_pihak_pertama,$telepon_pihak_pertama,$jabatan, $versi, $ringkas, $lengkap, $ttd, $_SESSION['user_id']]);
        $saved = (string)$db->query('SELECT ttd_admin FROM pengaturan_perjanjian WHERE id=1')->fetchColumn();
        if ($saved === '' || !hash_equals($ttd,$saved)) throw new Exception('TTD belum tersimpan di database. Periksa kapasitas kolom dan log server.');
        $_SESSION['success'] = 'Pengaturan surat perjanjian dan TTD Admin berhasil disimpan. Perubahan berlaku untuk pencairan berikutnya.';
    } catch (Exception $e) { $_SESSION['error'] = 'Gagal menyimpan pengaturan perjanjian: ' . $e->getMessage(); }
    header('Location: pengaturan.php'); exit();
}

// Handle form submission for koperasi settings
if ($_POST && isset($_POST['update_koperasi'])) {
    $nama = $_POST['nama'];
    $alamat = $_POST['alamat'];
    $telepon = $_POST['telepon'];
    $nomor_badan_hukum = trim((string)($_POST['nomor_badan_hukum'] ?? ''));
    $email = $_POST['email'];
    $rekening_bank = $_POST['rekening_bank'];
    
    try {
        // Semua halaman membaca baris profil kanonis ID 1. Pastikan simpan
        // profil selalu memperbarui/menyediakan baris tersebut.
        $update_query = "INSERT INTO koperasi (id, nama, alamat, telepon, nomor_badan_hukum, email, rekening_bank)
                         VALUES (1, :nama, :alamat, :telepon, :nomor_badan_hukum, :email, :rekening_bank)
                         ON DUPLICATE KEY UPDATE
                           nama = VALUES(nama), alamat = VALUES(alamat),
                           telepon = VALUES(telepon), email = VALUES(email),
                           nomor_badan_hukum = VALUES(nomor_badan_hukum), rekening_bank = VALUES(rekening_bank)";
        $stmt = $db->prepare($update_query);
        
        $stmt->bindParam(':nama', $nama);
        $stmt->bindParam(':alamat', $alamat);
        $stmt->bindParam(':telepon', $telepon);
        $stmt->bindParam(':nomor_badan_hukum', $nomor_badan_hukum);
        $stmt->bindParam(':email', $email);
        $stmt->bindParam(':rekening_bank', $rekening_bank);
        $stmt->execute();
        
        $_SESSION['success'] = "Profil koperasi berhasil diperbarui!";
    } catch (Exception $e) {
        $_SESSION['error'] = "Gagal memperbarui profil koperasi: " . $e->getMessage();
    }
    
    // Redirect to refresh page
    header("Location: pengaturan.php");
    exit();
}

// Handle logo upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_qris'])) {
    try {
        layananValidasiToken();
        $qris = validasiFotoUpload('qris_image', 'Gambar QRIS', null, true);
        $dir = pastikanFolderUpload('logo') . DIRECTORY_SEPARATOR;
        $filename = 'qris_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $qris['ext'];
        $target = $dir . $filename;
        if (!kompresDanSimpanGambar($qris['tmp'], $target, $qris['ext'])) throw new Exception('QRIS gagal disimpan.');
        $old = $db->query('SELECT qris_image FROM koperasi WHERE id=1')->fetchColumn();
        $db->prepare('UPDATE koperasi SET qris_image=? WHERE id=1')->execute([$filename]);
        if ($old && basename((string)$old) !== $filename && is_file($dir . basename((string)$old))) @unlink($dir . basename((string)$old));
        $_SESSION['success'] = 'Gambar QRIS untuk pembayaran angsuran berhasil diperbarui.';
    } catch (Throwable $e) { $_SESSION['error'] = 'Gagal menyimpan QRIS: ' . $e->getMessage(); }
    header('Location: pengaturan.php'); exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_logo'])) {
    try {
        $logo = validasiFotoUpload('logo', 'Logo koperasi', 1024 * 1024, true);
        if (!$logo) {
            throw new Exception('Logo koperasi wajib diunggah');
        }

        $upload_dir = pastikanFolderUpload('logo') . DIRECTORY_SEPARATOR;
        $filename = 'logo_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $logo['ext'];
        $upload_path = $upload_dir . $filename;
        $ukuranLogo = filesize($logo['tmp']);
        $simpanUtuh = in_array($logo['ext'], ['png', 'webp'], true)
            && $ukuranLogo !== false
            && $ukuranLogo <= FOTO_HASIL_MAKS_BYTE;
        if ($simpanUtuh) {
            if (!@move_uploaded_file($logo['tmp'], $upload_path) && !@copy($logo['tmp'], $upload_path)) {
                throw new Exception('Gagal menyimpan logo.');
            }
        } elseif (!kompresDanSimpanGambar($logo['tmp'], $upload_path, $logo['ext'])) {
            throw new Exception('Gagal menyimpan logo (hasil akhir maksimal 1 MB).');
        }
        // kompres bisa mengubah ekstensi (mis. PNG → JPG); simpan nama file aktual.
        $filename = basename($upload_path);
        if (!is_file($upload_path)) {
            throw new Exception('File logo tidak tersimpan di server.');
        }

        $exists = (int)$db->query('SELECT COUNT(*) FROM koperasi WHERE id = 1')->fetchColumn();
        if ($exists === 0) {
            $db->prepare(
                'INSERT INTO koperasi (id, nama, alamat, telepon, email, rekening_bank, logo)
                 VALUES (1, :nama, \'\', \'\', \'\', \'\', :logo)'
            )->execute([
                ':nama' => defined('APP_NAME') ? APP_NAME : 'Koperasi',
                ':logo' => $filename,
            ]);
        } else {
            $old_logo_stmt = $db->prepare('SELECT logo FROM koperasi WHERE id = 1');
            $old_logo_stmt->execute();
            $old_logo = $old_logo_stmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($old_logo['logo'])) {
                $oldName = basename((string) $old_logo['logo']);
                $oldPath = $upload_dir . $oldName;
                if (is_file($oldPath) && $oldName !== $filename) {
                    @unlink($oldPath);
                }
            }
            $logo_stmt = $db->prepare('UPDATE koperasi SET logo = :logo WHERE id = 1');
            $logo_stmt->execute([':logo' => $filename]);
        }

        $_SESSION['success'] = 'Logo berhasil diupload!';
    } catch (Exception $e) {
        $_SESSION['error'] = 'Gagal mengunggah logo: ' . $e->getMessage();
    }

    header('Location: pengaturan.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_logo_favicon'])) {
    $uploadPath = null;
    try {
        layananValidasiToken();
        $favicon = validasiFotoUpload('logo_favicon', 'Logo tab browser', null, true);
        if ($favicon['ext'] !== 'png' || filesize($favicon['tmp']) > 1024 * 1024) {
            throw new Exception('Logo tab browser harus PNG maksimal 1 MB.');
        }
        $image = @getimagesize($favicon['tmp']);
        if (!is_array($image) || ($image['mime'] ?? '') !== 'image/png') {
            throw new Exception('File PNG logo tab browser tidak valid.');
        }
        if (!statementPngAllowsTransparency($favicon['tmp'])) {
            throw new Exception('Logo tab browser harus berupa PNG transparan dari file asli.');
        }
        $uploadDir = pastikanFolderUpload('logo') . DIRECTORY_SEPARATOR;
        $filename = 'favicon_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.png';
        $uploadPath = $uploadDir . $filename;
        if (!move_uploaded_file($favicon['tmp'], $uploadPath)) {
            throw new Exception('Logo tab browser gagal disimpan.');
        }
        $profilSebelum = $db->query('SELECT nama,alamat,telepon,email,rekening_bank,logo_favicon FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $db->prepare('INSERT INTO koperasi (id,nama,alamat,telepon,email,rekening_bank,logo_favicon) VALUES (1,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE logo_favicon=VALUES(logo_favicon)')
            ->execute([$profilSebelum['nama'] ?? APP_NAME, $profilSebelum['alamat'] ?? '', $profilSebelum['telepon'] ?? '', $profilSebelum['email'] ?? '', $profilSebelum['rekening_bank'] ?? '', $filename]);
        $old = basename((string)($profilSebelum['logo_favicon'] ?? ''));
        if ($old !== '' && str_starts_with($old, 'favicon_') && $old !== $filename && is_file($uploadDir . $old)) {
            @unlink($uploadDir . $old);
        }
        $_SESSION['success'] = 'Logo tab browser berhasil diperbarui.';
    } catch (Throwable $e) {
        if ($uploadPath !== null && is_file($uploadPath)) @unlink($uploadPath);
        $_SESSION['error'] = 'Gagal mengunggah logo tab browser: ' . $e->getMessage();
    }
    header('Location: pengaturan.php'); exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_logo_pdf'])) {
    try {
        layananValidasiToken();
        $logo = validasiFotoUpload('logo_pdf', 'Logo khusus PDF', null, true);
        $upload_dir = pastikanFolderUpload('logo') . DIRECTORY_SEPARATOR;
        $filename = 'logo_pdf_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $logo['ext'];
        $upload_path = $upload_dir . $filename;
        if (!simpanLogoPdfTransparan($logo['tmp'], $upload_path, $logo['ext'])) {
            throw new Exception('Logo khusus PDF gagal disimpan.');
        }
        $filename = basename($upload_path);
        if (!is_file($upload_path)) throw new Exception('File logo PDF tidak tersimpan di server.');

        $profilSebelum = $db->query('SELECT nama,alamat,telepon,email,rekening_bank,logo_pdf FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        $db->prepare('INSERT INTO koperasi (id, nama, alamat, telepon, email, rekening_bank, logo_pdf) VALUES (1, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE logo_pdf=VALUES(logo_pdf)')
            ->execute([$profilSebelum['nama'] ?? APP_NAME, $profilSebelum['alamat'] ?? '', $profilSebelum['telepon'] ?? '', $profilSebelum['email'] ?? '', $profilSebelum['rekening_bank'] ?? '', $filename]);
        $old = (string)($profilSebelum['logo_pdf'] ?? '');
        if ($old !== '' && basename($old) !== $filename && is_file($upload_dir . basename($old))) @unlink($upload_dir . basename($old));
        $_SESSION['success'] = 'Logo khusus PDF berhasil diperbarui.';
    } catch (Throwable $e) {
        $_SESSION['error'] = 'Gagal mengunggah logo khusus PDF: ' . $e->getMessage();
    }
    header('Location: pengaturan.php');
    exit();
}

// Handle password change
if ($_POST && isset($_POST['change_password'])) {
    $current_password = $_POST['current_password'];
    $new_password = $_POST['new_password'];
    $confirm_password = $_POST['confirm_password'];
    $user_id = $_SESSION['user_id'];
    
    // Validasi input
    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $_SESSION['error'] = "Semua field password harus diisi!";
    } elseif ($new_password !== $confirm_password) {
        $_SESSION['error'] = "Konfirmasi password baru tidak cocok!";
    } elseif (strlen($new_password) < 6) {
        $_SESSION['error'] = "Password baru minimal 6 karakter!";
    } else {
        try {
            // Verifikasi password lama
            $query = "SELECT password FROM users WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindParam(':id', $user_id);
            $stmt->execute();
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user && password_verify($current_password, $user['password'])) {
                // Update password baru
                $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
                $update_query = "UPDATE users SET password = :password WHERE id = :id";
                $update_stmt = $db->prepare($update_query);
                $update_stmt->bindParam(':password', $hashed_password);
                $update_stmt->bindParam(':id', $user_id);
                $update_stmt->execute();
                
                $_SESSION['success'] = "Password berhasil diubah!";
            } else {
                $_SESSION['error'] = "Password saat ini salah!";
            }
        } catch (Exception $e) {
            $_SESSION['error'] = "Gagal mengubah password: " . $e->getMessage();
        }
    }
    
    header("Location: pengaturan.php");
    exit();
}

// Get koperasi data
$koperasi_query = "SELECT * FROM koperasi WHERE id = 1";
$koperasi_stmt = $db->prepare($koperasi_query);
$koperasi_stmt->execute();
$koperasi = $koperasi_stmt->fetch(PDO::FETCH_ASSOC);
$pengaturan_perjanjian = pengaturanPerjanjian($db);

// If no data exists, create default
if (!$koperasi) {
    $koperasi = [
        'nama' => APP_NAME,
        'alamat' => '',
        'telepon' => '',
        'nomor_badan_hukum' => '',
        'email' => '',
        'rekening_bank' => '',
        'logo' => null,
        'logo_pdf' => null,
        'logo_favicon' => null
    ];
}

// Get system statistics
$stats_query = "SELECT 
    (SELECT COUNT(*) FROM anggota WHERE status = 'aktif') as total_anggota,
    (SELECT COUNT(*) FROM users WHERE status = 'aktif' AND role != 'anggota') as total_users,
    (SELECT COUNT(*) FROM pinjaman WHERE status = 'aktif') as total_pinjaman_aktif,
    (SELECT COALESCE(SUM(saldo), 0) FROM simpanan s 
     JOIN jenis_simpanan j ON s.jenis_simpanan_id = j.id 
     WHERE j.kode_jenis NOT IN ('ANG','BONUS','SHU')) as total_simpanan,
    (SELECT COALESCE(SUM(sisa_pokok), 0) FROM pinjaman WHERE status = 'aktif') as total_pinjaman_berjalan";
$stats_stmt = $db->prepare($stats_query);
$stats_stmt->execute();
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

// Get current admin info
$admin_query = "SELECT username, nama_lengkap FROM users WHERE id = :id";
$admin_stmt = $db->prepare($admin_query);
$admin_stmt->bindParam(':id', $_SESSION['user_id']);
$admin_stmt->execute();
$admin = $admin_stmt->fetch(PDO::FETCH_ASSOC);

$logoPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . basename((string)($koperasi['logo'] ?? ''));
$logoAda = !empty($koperasi['logo']) && is_file($logoPath);
$logoPdfPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . basename((string)($koperasi['logo_pdf'] ?? ''));
$logoPdfAda = !empty($koperasi['logo_pdf']) && is_file($logoPdfPath);
$logoFaviconPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . basename((string)($koperasi['logo_favicon'] ?? ''));
$logoFaviconAda = !empty($koperasi['logo_favicon']) && is_file($logoFaviconPath);
$logoPdfTransparan = $logoPdfAda && statementPngHasAlpha($logoPdfPath);
$logoAplikasiTransparan = $logoAda && statementPngHasAlpha($logoPath);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profil Koperasi - <?php echo htmlspecialchars(APP_NAME); ?></title>
    <?php $uiAssetPrefix = '../'; include __DIR__ . '/../includes/layout/assets.php'; ?>
    <link rel="stylesheet" href="../assets/css/tanda-tangan.css?v=20261029-2">
</head>
<body>
    <?php include __DIR__ . '/../includes/layout/shell_start.php'; ?>
            <div class="ui-tx-page">
                <header class="ui-dash-header">
                    <div class="ui-dash-header-icon ui-tx-icon-set" aria-hidden="true"><i class="ti ti-building-bank"></i></div>
                    <div class="ui-dash-header-copy">
                        <p class="ui-dash-eyebrow mb-0">Pengaturan</p>
                        <h1 class="ui-dash-title">Profil Koperasi</h1>
                        <p class="ui-dash-meta mb-0">Identitas, logo, surat perjanjian, dan akun admin</p>
                    </div>
                    <div class="ui-dash-header-actions">
                        <span class="badge bg-primary"><i class="ti ti-user-shield me-1" aria-hidden="true"></i><?php echo htmlspecialchars($admin['nama_lengkap']); ?></span>
                    </div>
                </header>

                <?php ui_flash(); ?>

                <div class="ui-set-kpi">
                <?php ui_stat_grid([
                    ['label' => 'Anggota aktif', 'value' => number_format((int)$stats['total_anggota']), 'tone' => 'primary', 'icon' => 'ti ti-users', 'hint' => 'Status aktif'],
                    ['label' => 'Staff login', 'value' => number_format((int)$stats['total_users']), 'tone' => 'info', 'icon' => 'ti ti-user-star', 'hint' => 'Admin & teller'],
                    ['label' => 'Total simpanan', 'value' => formatRupiah($stats['total_simpanan']), 'tone' => 'success', 'icon' => 'ti ti-pig-money', 'hint' => 'Tanpa ANG/BONUS/SHU'],
                    ['label' => 'Piutang aktif', 'value' => formatRupiah($stats['total_pinjaman_berjalan']), 'tone' => 'warning', 'icon' => 'ti ti-report-money', 'hint' => number_format((int)$stats['total_pinjaman_aktif']) . ' pinjaman'],
                ]); ?>
                </div>

                <div class="ui-set-grid">
                    <div class="ui-set-main">
                        <div class="card ui-set-card mb-3">
                            <div class="card-header ui-dash-sec"><span class="ui-dash-sec-title"><i class="ti ti-qrcode" aria-hidden="true"></i>QRIS pembayaran angsuran</span></div>
                            <div class="card-body"><p class="text-muted">Unggah QRIS resmi koperasi yang akan ditampilkan kepada anggota pada saat memilih pembayaran QRIS.</p><?php if(!empty($koperasi['qris_image'])):?><img src="../uploads/logo/<?php echo rawurlencode(basename((string)$koperasi['qris_image'])); ?>" alt="QRIS koperasi" style="max-width:260px;max-height:260px" class="img-thumbnail mb-3 d-block"><?php endif; ?><form method="post" enctype="multipart/form-data"><?php echo layananToken(); ?><input type="hidden" name="upload_qris" value="1"><div class="input-group"><input type="file" name="qris_image" accept="image/jpeg,image/png,image/webp" class="form-control" required><button class="btn btn-outline-primary">Simpan QRIS</button></div></form></div>
                        </div>

                        <div class="card ui-set-card mb-3">
                            <div class="card-header ui-dash-sec">
                                <span class="ui-dash-sec-title"><i class="ti ti-building" aria-hidden="true"></i>Profil koperasi</span>
                                <span class="ui-dash-sec-note">Ditampilkan di surat &amp; kwitansi</span>
                            </div>
                            <div class="card-body">
                                <form method="POST" class="ui-set-form"><?php echo layananToken(); ?>
                                    <div class="ui-set-fields">
                                        <div class="ui-set-field">
                                            <label class="form-label" for="kop_nama">Nama koperasi <span class="text-danger">*</span></label>
                                            <input type="text" id="kop_nama" name="nama" class="form-control" value="<?php echo htmlspecialchars($koperasi['nama']); ?>" required>
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label" for="kop_telp">Telepon</label>
                                            <input type="text" id="kop_telp" name="telepon" class="form-control" value="<?php echo htmlspecialchars($koperasi['telepon']); ?>">
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label" for="kop_legal">No. Badan Hukum / Izin Usaha</label>
                                            <input type="text" id="kop_legal" name="nomor_badan_hukum" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($koperasi['nomor_badan_hukum'] ?? ''); ?>">
                                        </div>
                                        <div class="ui-set-field ui-set-field-full">
                                            <label class="form-label" for="kop_alamat">Alamat</label>
                                            <textarea id="kop_alamat" name="alamat" class="form-control" rows="3"><?php echo htmlspecialchars($koperasi['alamat']); ?></textarea>
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label" for="kop_email">Email</label>
                                            <input type="email" id="kop_email" name="email" class="form-control" value="<?php echo htmlspecialchars($koperasi['email']); ?>">
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label" for="kop_rek">Rekening bank</label>
                                            <input type="text" id="kop_rek" name="rekening_bank" class="form-control" value="<?php echo htmlspecialchars($koperasi['rekening_bank']); ?>">
                                        </div>
                                    </div>
                                    <div class="ui-set-actions">
                                        <button type="submit" name="update_koperasi" class="btn btn-primary">
                                            <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Simpan profil
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card ui-set-card mb-3">
                            <div class="card-header ui-dash-sec">
                                <span class="ui-dash-sec-title"><i class="ti ti-file-pencil" aria-hidden="true"></i>Surat perjanjian &amp; TTD admin</span>
                                <span class="ui-dash-sec-note">Berlaku untuk surat baru</span>
                            </div>
                            <div class="card-body">
                                <div class="alert alert-info ui-set-info mb-3" role="status" data-ui-toast-skip>
                                    Surat yang sudah ditandatangani tetap memakai data saat transaksi.
                                </div>
                                <form method="POST" enctype="multipart/form-data" id="formPerjanjian" class="ui-set-form"><?php echo layananToken(); ?>
                                    <div class="ui-set-fields">
                                        <div class="ui-set-field">
                                            <label class="form-label">Nama pihak pertama *</label>
                                            <input class="form-control" name="nama_pihak_pertama" required value="<?php echo htmlspecialchars($pengaturan_perjanjian['nama_pihak_pertama'] ?: $koperasi['nama']); ?>">
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label">NIK pihak pertama</label>
                                            <input class="form-control" name="nik_pihak_pertama" value="<?php echo htmlspecialchars($pengaturan_perjanjian['nik_pihak_pertama'] ?? ''); ?>">
                                        </div>
                                        <div class="ui-set-field ui-set-field-wide">
                                            <label class="form-label">Alamat pihak pertama</label>
                                            <input class="form-control" name="alamat_pihak_pertama" value="<?php echo htmlspecialchars($pengaturan_perjanjian['alamat_pihak_pertama'] ?? ''); ?>">
                                            <div class="form-text">Boleh dikosongkan</div>
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label">No. HP pihak pertama</label>
                                            <input class="form-control" name="telepon_pihak_pertama" value="<?php echo htmlspecialchars($pengaturan_perjanjian['telepon_pihak_pertama'] ?? ''); ?>">
                                            <div class="form-text">Boleh dikosongkan</div>
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label">Jabatan penandatangan</label>
                                            <input class="form-control" name="jabatan_admin" required value="<?php echo htmlspecialchars($pengaturan_perjanjian['jabatan_admin']); ?>">
                                        </div>
                                        <div class="ui-set-field">
                                            <label class="form-label">Versi surat</label>
                                            <input class="form-control" value="Lengkap" readonly>
                                            <input type="hidden" name="template_default" value="lengkap">
                                        </div>
                                        <div class="ui-set-field ui-set-field-full">
                                            <label class="form-label">Isi surat perjanjian lengkap</label>
                                            <textarea class="form-control" rows="12" name="isi_lengkap" required><?php echo htmlspecialchars($pengaturan_perjanjian['isi_lengkap']); ?></textarea>
                                        </div>
                                    </div>
                                    <div class="signature-field mt-2">
                                        <div class="signature-field-head">
                                            <div>
                                                <label class="signature-field-title mb-0">TTD Admin</label>
                                                <small class="signature-field-help">Gambar langsung dengan mouse / layar sentuh</small>
                                            </div>
                                            <span class="signature-status" id="ttdAdminStatus"><i class="ti ti-signature"></i> Belum diisi</span>
                                        </div>
                                        <div class="signature-canvas-wrap">
                                            <canvas id="ttdAdminCanvas" class="signature" data-target="ttd_admin" width="700" height="220"></canvas>
                                        </div>
                                        <input type="hidden" name="ttd_admin" id="ttd_admin" value="<?php echo htmlspecialchars((string)($pengaturan_perjanjian['ttd_admin'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="signature-field-foot">
                                            <span class="signature-field-note">Tanda tangan tersimpan bersama pengaturan surat.</span>
                                            <button type="button" class="signature-clear clear-sign btn btn-outline-danger btn-sm" id="hapusTtdAdmin"><i class="ti ti-eraser me-1"></i>Hapus / gambar ulang</button>
                                        </div>
                                    </div>
                                    <div class="ui-set-actions mt-3">
                                        <button type="submit" name="update_perjanjian" class="btn btn-primary">
                                            <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Simpan perjanjian
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <aside class="ui-set-side">
                        <div class="card ui-set-card mb-3">
                            <div class="card-header ui-dash-sec">
                                <span class="ui-dash-sec-title"><i class="ti ti-photo" aria-hidden="true"></i>Logo</span>
                            </div>
                            <div class="card-body">
                                <div class="ui-set-logo-preview">
                                    <?php if ($logoAda): ?>
                                    <img src="<?= htmlspecialchars(urlLogoKoperasi($koperasi['logo'], '../') ?: ('../uploads/logo/' . basename((string)$koperasi['logo']))) ?>" alt="Logo koperasi">
                                    <small>Logo saat ini</small>
                                    <?php else: ?>
                                    <div class="ui-set-logo-empty"><i class="ti ti-photo" aria-hidden="true"></i><span>Belum ada logo</span></div>
                                    <?php endif; ?>
                                </div>
                                <form method="POST" enctype="multipart/form-data" action="pengaturan.php" class="mt-3"><?php echo layananToken(); ?>
                                    <input type="hidden" name="upload_logo" value="1">
                                    <label class="form-label" for="kop_logo">Upload logo baru</label>
                                    <input type="file" id="kop_logo" name="logo" class="form-control" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" required>
                                    <div class="form-text mb-3">PNG/WebP sampai 1 MB disimpan utuh. Logo yang lebih besar dikecilkan otomatis.</div>
                                    <button type="submit" class="btn btn-primary w-100">
                                        <i class="ti ti-upload me-1" aria-hidden="true"></i>Upload logo
                                    </button>
                                </form>
                                <hr>
                                <div class="ui-set-logo-preview">
                                    <?php if ($logoFaviconAda): ?>
                                    <img src="<?= htmlspecialchars(urlLogoKoperasi($koperasi['logo_favicon'], '../'), ENT_QUOTES, 'UTF-8') ?>" alt="Logo tab browser" style="width:64px;height:64px;object-fit:contain">
                                    <small>Logo tab browser saat ini</small>
                                    <?php else: ?>
                                    <div class="ui-set-logo-empty"><i class="ti ti-browser" aria-hidden="true"></i><span>Belum ada logo tab browser</span></div>
                                    <?php endif; ?>
                                </div>
                                <form method="POST" enctype="multipart/form-data" action="pengaturan.php" class="mt-3"><?php echo layananToken(); ?>
                                    <input type="hidden" name="upload_logo_favicon" value="1">
                                    <label class="form-label" for="kop_logo_favicon">Logo untuk tab browser</label>
                                    <input type="file" id="kop_logo_favicon" name="logo_favicon" class="form-control" accept="image/png,.png" required>
                                    <div class="form-text mb-3">Gunakan PNG transparan persegi dari file asli, idealnya 128 × 128 piksel, maksimal 1 MB. File disimpan utuh tanpa konversi; logo ini terpisah dari logo aplikasi dan laporan PDF.</div>
                                    <button type="submit" class="btn btn-outline-primary w-100"><i class="ti ti-upload me-1" aria-hidden="true"></i>Simpan logo tab browser</button>
                                </form>
                                <hr>
                                <div class="ui-set-logo-preview">
                                    <?php if ($logoPdfAda): ?>
                                    <img src="../uploads/logo/<?php echo rawurlencode(basename((string)$koperasi['logo_pdf'])); ?>?v=<?php echo (int)@filemtime($logoPdfPath); ?>" alt="Logo khusus PDF">
                                    <small>Logo khusus PDF saat ini<?php echo $logoPdfTransparan ? ' · PNG transparan' : ' · latar tidak transparan'; ?></small>
                                    <?php else: ?>
                                    <div class="ui-set-logo-empty"><i class="ti ti-file-type-pdf" aria-hidden="true"></i><span>Belum ada logo khusus PDF</span></div>
                                    <?php endif; ?>
                                </div>
                                <?php if (!$logoPdfTransparan && $logoAplikasiTransparan): ?><div class="form-text mb-2">PDF memakai logo aplikasi PNG transparan karena logo khusus PDF saat ini memiliki latar.</div><?php elseif ($logoPdfAda && !$logoPdfTransparan): ?><div class="form-text mb-2 text-warning">Logo PDF aktif belum transparan. Unggah PNG transparan melalui kolom di bawah.</div><?php endif; ?>
                                <form method="POST" enctype="multipart/form-data" action="pengaturan.php" class="mt-3"><?php echo layananToken(); ?>
                                    <input type="hidden" name="upload_logo_pdf" value="1">
                                    <label class="form-label" for="kop_logo_pdf">Logo untuk laporan PDF</label>
                                    <input type="file" id="kop_logo_pdf" name="logo_pdf" class="form-control" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" required>
                                    <div class="form-text mb-3">Gunakan PNG transparan dari file asli. PNG akan tetap disimpan sebagai PNG meskipun perlu dikecilkan; unggah ulang jika logo lama tersimpan sebagai JPG.</div>
                                    <button type="submit" class="btn btn-outline-primary w-100"><i class="ti ti-upload me-1" aria-hidden="true"></i>Simpan logo PDF</button>
                                </form>
                            </div>
                        </div>

                        <div class="card ui-set-card">
                            <div class="card-header ui-dash-sec">
                                <span class="ui-dash-sec-title"><i class="ti ti-key" aria-hidden="true"></i>Ubah password</span>
                            </div>
                            <div class="card-body">
                                <form method="POST"><?php echo layananToken(); ?>
                                    <div class="mb-3">
                                        <label class="form-label" for="pw_cur">Password saat ini</label>
                                        <input type="password" id="pw_cur" name="current_password" class="form-control" required>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label" for="pw_new">Password baru</label>
                                        <input type="password" id="pw_new" name="new_password" class="form-control" placeholder="Minimal 6 karakter" required>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label" for="pw_conf">Konfirmasi password</label>
                                        <input type="password" id="pw_conf" name="confirm_password" class="form-control" required>
                                    </div>
                                    <button type="submit" name="change_password" class="btn btn-warning w-100">
                                        <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Ubah password
                                    </button>
                                </form>
                            </div>
                        </div>
                    </aside>
                </div>
            </div>
    <?php include __DIR__ . '/../includes/layout/shell_end.php'; ?>
    <script>
    (function(){
      var c=document.getElementById('ttdAdminCanvas'); if(!c)return;
      document.getElementById('formPerjanjian').addEventListener('submit',function(e){
        var field=document.getElementById('ttd_admin');
        if(window.SimkeuSignaturePad && SimkeuSignaturePad.isDirty(c)){
          field.value=SimkeuSignaturePad.toJpegDataURL(c);
        }
        if(!field.value){e.preventDefault();alert('TTD Admin wajib dibuat dan disimpan.');}
      });
    })();
    </script>
</body>
</html>

