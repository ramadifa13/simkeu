<?php
/**
 * CSS bersama (Tabler UI, ikon, DataTables, tema SIMKEU) � semua aset lokal.
 * Aman dipanggil berkali-kali (tanpa dobel link). $uiAssetPrefix: '../' (admin/teller/anggota) atau '' (root).
 */
$uiAssetPrefix = $uiAssetPrefix ?? '../';
if (!empty($GLOBALS['simkeu_ui_css_core'])) {
    return;
}
$GLOBALS['simkeu_ui_css_core'] = true;
$uiRoot = dirname(__DIR__, 2);
$uiV = static function (string $rel) use ($uiRoot): string {
    $f = $uiRoot . '/' . $rel;
    return is_file($f) ? (string)filemtime($f) : '1';
};
$uiP = htmlspecialchars($uiAssetPrefix, ENT_QUOTES, 'UTF-8');
$uiFaviconUrl = '';
$uiFaviconMime = '';
try {
    if (isset($db) && $db instanceof PDO) {
        require_once __DIR__ . '/../brand.php';
        $uiBrand = $db->query('SELECT logo_pdf, logo FROM koperasi WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        // Tab browser mengikuti logo PDF di profil, dengan fallback ke logo aplikasi.
        $uiFaviconName = trim((string)($uiBrand['logo_pdf'] ?? '')) ?: (string)($uiBrand['logo'] ?? '');
        $uiFaviconPath = pathLogoKoperasi($uiFaviconName);
        if ($uiFaviconPath !== '') {
            $uiFaviconUrl = urlLogoKoperasi($uiFaviconName, $uiAssetPrefix);
            $uiFaviconImage = @getimagesize($uiFaviconPath);
            $uiFaviconMime = is_array($uiFaviconImage) ? (string)($uiFaviconImage['mime'] ?? '') : '';
        }
    }
} catch (Throwable $e) {
    // Logo bersifat opsional; kegagalan mengambilnya tidak boleh menghambat halaman.
}
if ($uiFaviconUrl !== ''): ?>
<link rel="icon" href="<?= htmlspecialchars($uiFaviconUrl, ENT_QUOTES, 'UTF-8') ?>"<?= $uiFaviconMime !== '' ? ' type="' . htmlspecialchars($uiFaviconMime, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
<link rel="apple-touch-icon" href="<?= htmlspecialchars($uiFaviconUrl, ENT_QUOTES, 'UTF-8') ?>">
<?php endif; foreach ([
    'assets/vendor/tabler/tabler.min.css',
    'assets/vendor/icons/tabler-icons.min.css',
    'assets/vendor/datatables/dataTables.bootstrap5.min.css',
    'assets/vendor/datatables/responsive.bootstrap5.min.css',
    'assets/css/simkeu-components.css',
    'assets/css/simkeu-theme.css',
    'assets/css/upload-foto.css',
    'assets/css/tanda-tangan.css',
] as $rel): ?>
<link rel="stylesheet" href="<?= $uiP . $rel ?>?v=<?= $uiV($rel) ?>">
<?php endforeach; ?>
