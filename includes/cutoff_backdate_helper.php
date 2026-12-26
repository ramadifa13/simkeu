<?php
function cutoffBackdateSchemaAda(PDO $db): bool
{
    $q=$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='teller_cutoff_backdate'");
    return (int)$q->fetchColumn()===1;
}

function cutoffBackdateAktif(PDO $db,string $tanggal): bool
{
    if (!cutoffBackdateSchemaAda($db)) return false;
    $q=$db->prepare("SELECT COUNT(*) FROM teller_cutoff_backdate WHERE tanggal=? AND status='aktif'");
    $q->execute([$tanggal]); return (int)$q->fetchColumn()>0;
}

function cutoffBackdateDiizinkan(PDO $db,string $tanggal): bool
{
    return $tanggal===date('Y-m-d') || cutoffBackdateAktif($db,$tanggal);
}
