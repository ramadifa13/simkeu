<?php

function statementLogoDimensions(string $path, float $boxWidth, float $boxHeight): array
{
    $size = @getimagesize($path);
    if (!$size || empty($size[0]) || empty($size[1])) return [$boxWidth, $boxHeight];
    $scale = min($boxWidth / $size[0], $boxHeight / $size[1]);
    return [$size[0] * $scale, $size[1] * $scale];
}

function statementLogoForTcpdf(string $path): string
{
    if ($path === '' || !is_file($path)) return '';
    $info = @getimagesize($path);
    if (strtolower((string)($info['mime'] ?? '')) !== 'image/png' || !function_exists('gzuncompress')) return $path;
    $temp = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'simkeu_statement_logo_' . sha1($path . filemtime($path)) . '.png';
    $alphaTemp = $temp . '.alpha.png';
    if (is_file($temp) && filesize($temp) > 0 && (!statementPngHasAlpha($path) || is_file($alphaTemp))) return $temp;
    $raw = @file_get_contents($path);
    if ($raw === false || substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") return $path;
    $offset = 8; $width = $height = $bitDepth = $colorType = 0; $compressed = '';
    while ($offset + 12 <= strlen($raw)) {
        $length = unpack('N', substr($raw, $offset, 4))[1];
        $type = substr($raw, $offset + 4, 4);
        $chunk = substr($raw, $offset + 8, $length);
        if ($type === 'IHDR' && strlen($chunk) >= 13) {
            $header = unpack('Nwidth/Nheight/Cbit/Ccolor/Ccompression/Cfilter/Cinterlace', substr($chunk, 0, 13));
            $width = (int)$header['width']; $height = (int)$header['height'];
            $bitDepth = (int)$header['bit']; $colorType = (int)$header['color'];
            if ($header['interlace'] !== 0) return $path;
        } elseif ($type === 'IDAT') $compressed .= $chunk;
        elseif ($type === 'IEND') break;
        $offset += 12 + $length;
    }
    $channels = [0=>1,2=>3,4=>2,6=>4][$colorType] ?? 0;
    if ($width < 1 || $height < 1 || $channels < 1 || $bitDepth !== 8 || $colorType === 3) return $path;
    $decoded = @gzuncompress($compressed);
    if ($decoded === false) return $path;
    $stride = $width * $channels;
    if (strlen($decoded) < ($stride + 1) * $height) return $path;
    $previous = array_fill(0, $stride, 0); $rgb = ''; $alphaBytes = '';
    for ($y=0,$pos=0;$y<$height;$y++) {
        $filter=ord($decoded[$pos++]); $scan=substr($decoded,$pos,$stride); $pos+=$stride; $row=array_fill(0,$stride,0);
        for ($i=0;$i<$stride;$i++) {
            $left=$i >= $channels ? $row[$i-$channels] : 0; $above=$previous[$i]; $upperLeft=$i >= $channels ? $previous[$i-$channels] : 0; $value=ord($scan[$i]);
            if ($filter===1) $value+=$left;
            elseif ($filter===2) $value+=$above;
            elseif ($filter===3) $value+=intdiv($left+$above,2);
            elseif ($filter===4) { $p=$left+$above-$upperLeft; $pa=abs($p-$left); $pb=abs($p-$above); $pc=abs($p-$upperLeft); $value+=($pa<=$pb&&$pa<=$pc)?$left:(($pb<=$pc)?$above:$upperLeft); }
            elseif ($filter!==0) return $path;
            $row[$i]=$value&0xff;
        }
        if ($colorType===2) {
            for ($x=0;$x<$width;$x++) { $i=$x*3; $rgb.=chr($row[$i]).chr($row[$i+1]).chr($row[$i+2]); }
        } else {
            for ($x=0;$x<$width;$x++) {
                $i=$x*$channels;
                if ($colorType===4) { $alphaBytes.=chr($row[$i+1]); $sr=$sg=$sb=$row[$i]; }
                else { $alphaBytes.=chr($row[$i+3]); $sr=$row[$i]; $sg=$row[$i+1]; $sb=$row[$i+2]; }
                $rgb.=chr($sr).chr($sg).chr($sb);
            }
        }
        $previous=$row;
    }
    $scanlines=''; $rgbStride=$width*3;
    for ($y=0;$y<$height;$y++) $scanlines.="\0".substr($rgb,$y*$rgbStride,$rgbStride);
    $chunkFn=static function($name,$data){return pack('N',strlen($data)).$name.$data.pack('N',crc32($name.$data));};
    $png="\x89PNG\r\n\x1a\n".$chunkFn('IHDR',pack('NNCCCCC',$width,$height,8,2,0,0,0)).$chunkFn('IDAT',gzcompress($scanlines,6)).$chunkFn('IEND','');
    if (@file_put_contents($temp,$png)===false) return $path;
    if ($alphaBytes !== '') {
        $alphaLines='';
        for ($y=0;$y<$height;$y++) $alphaLines.="\0".substr($alphaBytes,$y*$width,$width);
        $alphaPng="\x89PNG\r\n\x1a\n".$chunkFn('IHDR',pack('NNCCCCC',$width,$height,8,0,0,0,0)).$chunkFn('IDAT',gzcompress($alphaLines,6)).$chunkFn('IEND','');
        if (@file_put_contents($alphaTemp,$alphaPng)===false) return $path;
    }
    return $temp;
}

function statementDrawLogo(TCPDF $pdf, string $path, float $x, float $y, float $width, float $height): void
{
    if ($path === '' || !is_file($path)) return;
    $alphaPath = $path . '.alpha.png';
    if (is_file($alphaPath)) {
        $mask = $pdf->Image($alphaPath,$x,$y,$width,$height,'PNG','','',false,300,'',true,false);
        $pdf->Image($path,$x,$y,$width,$height,'PNG','','',false,300,'',false,$mask);
    } else {
        $pdf->Image($path,$x,$y,$width,$height,'','','',false,300);
    }
}

function statementLogoPath(array $koperasi): string
{
    $folder = dirname(__DIR__) . '/uploads/logo/';
    $pdfName = basename((string)($koperasi['logo_pdf'] ?? ''));
    $appName = basename((string)($koperasi['logo'] ?? ''));
    $pdfPath = $pdfName !== '' ? $folder . $pdfName : '';
    $appPath = $appName !== '' ? $folder . $appName : '';
    // Logo PDF JPG lama sering mempunyai bidang hitam/putih. Jika logo aplikasi
    // adalah PNG berkanal alpha, pakai PNG tersebut untuk laporan PDF.
    if ($pdfPath !== '' && is_file($pdfPath) && statementPngHasAlpha($pdfPath)) return statementLogoForTcpdf($pdfPath);
    if ($appPath !== '' && is_file($appPath) && statementPngHasAlpha($appPath)) return statementLogoForTcpdf($appPath);
    if ($pdfPath !== '' && is_file($pdfPath)) return statementLogoForTcpdf($pdfPath);
    return $appPath !== '' && is_file($appPath) ? statementLogoForTcpdf($appPath) : '';
}

function statementPngHasAlpha(string $path): bool
{
    $header = @file_get_contents($path, false, null, 0, 26);
    return $header !== false && strlen($header) >= 26
        && substr($header, 0, 8) === "\x89PNG\r\n\x1a\n"
        && in_array(ord($header[25]), [4, 6], true);
}

/** PNG yang menyimpan kanal alpha atau chunk tRNS; file asal tetap dipakai tanpa konversi. */
function statementPngAllowsTransparency(string $path): bool
{
    $png = @file_get_contents($path);
    if ($png === false || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") return false;
    $length = strlen($png);
    $offset = 8;
    $colorType = null;
    while ($offset + 12 <= $length) {
        $chunkLength = unpack('N', substr($png, $offset, 4))[1];
        if ($chunkLength > $length - $offset - 12) return false;
        $type = substr($png, $offset + 4, 4);
        if ($type === 'IHDR' && $chunkLength >= 10) $colorType = ord($png[$offset + 17]);
        if ($type === 'tRNS') return true;
        if ($type === 'IDAT') break;
        $offset += 12 + $chunkLength;
    }
    return in_array($colorType, [4, 6], true);
}

class SimkeuStatementPDF extends TCPDF
{
    public string $watermarkPath = '';
    public string $statementStart = '';
    public string $statementEnd = '';
    public string $createdAt = '';
    public string $organizationName = '';
    public string $documentTitle = 'LAPORAN TRANSAKSI';
    public string $documentSubtitle = 'STATEMENT OF FINANCIAL TRANSACTION';
    public bool $compactBrand = false;

    public function Header(): void
    {
        if ($this->compactBrand) {
            $this->SetFillColor(8,66,41);
            $this->Rect(0,0,$this->getPageWidth(),43,'F');
        }
        if ($this->watermarkPath !== '' && is_file($this->watermarkPath)) {
            $this->setAlpha(0.10);
            [$logoW,$logoH]=statementLogoDimensions($this->watermarkPath,24,14);
            $pageW=$this->getPageWidth(); $pageH=$this->getPageHeight();
            for($row=-1;$row<(int)ceil($pageH/25)+1;$row++) for($col=-1;$col<(int)ceil($pageW/31)+1;$col++) {
                $x=7+($col*31)+(($row%2)?15:0); $y=10+($row*25);
                $this->StartTransform(); $this->Rotate(35,$x+($logoW/2),$y+($logoH/2));
                statementDrawLogo($this,$this->watermarkPath,$x,$y,$logoW,$logoH); $this->StopTransform();
            }
            $this->setPageMark(); $this->setAlpha(1);
            [$brandW,$brandH]=statementLogoDimensions($this->watermarkPath,$this->compactBrand ? 18 : 88,$this->compactBrand ? 18 : 26);
            statementDrawLogo($this,$this->watermarkPath,10,10+(($this->compactBrand ? 18 : 26)-$brandH)/2,$brandW,$brandH);
        }
        $pageW=$this->getPageWidth();
        if ($this->compactBrand) {
            $this->SetTextColor(255,255,255); $this->SetXY(32,11); $this->SetFont('helvetica','B',13);
            $this->Cell($pageW-42,8,$this->organizationName,0,1,'L');
            $this->SetXY(32,20); $this->SetFont('helvetica','B',11);
            $this->Cell($pageW-42,6,$this->documentTitle,0,1,'L');
            $this->SetXY(32,27); $this->SetFont('helvetica','I',8);
            $this->Cell($pageW-42,5,$this->documentSubtitle,0,1,'L');
            $this->SetDrawColor(8,66,41); $this->SetLineWidth(.9); $this->Line(10,43,$pageW-10,43);
            return;
        }
        $this->SetTextColor(0,0,0); $this->SetXY(105,11); $this->SetFont('helvetica','B',15);
        $this->Cell($pageW-115,8,$this->documentTitle,0,1,'R');
        $this->SetXY(105,20); $this->SetFont('helvetica','I',9);
        $this->Cell($pageW-115,5,$this->documentSubtitle,0,1,'R');
        $this->SetXY(105,27); $this->SetFont('helvetica','',9);
        $this->Cell($pageW-115,5,$this->organizationName,0,1,'R');
        $this->SetDrawColor(8,66,41); $this->SetLineWidth(.9); $this->Line(10,43,$pageW-10,43);
    }

    public function Footer(): void
    {
        $formatDate=static function($date){
            $months=['January'=>'Januari','February'=>'Februari','March'=>'Maret','April'=>'April','May'=>'Mei','June'=>'Juni','July'=>'Juli','August'=>'Agustus','September'=>'September','October'=>'Oktober','November'=>'November','December'=>'Desember'];
            $time=strtotime($date ?: 'now');
            return date('d',$time).'_'.($months[date('F',$time)]??date('F',$time)).date('_Y',$time);
        };
        $pageW=$this->getPageWidth(); $this->SetTextColor(130,130,130); $this->SetFont('helvetica','I',7);
        $this->SetXY(10,-17); $this->Cell(100,4,'StatementMPS '.$formatDate($this->statementStart),0,0,'L');
        $this->SetXY($pageW-100,-17); $this->Cell(90,4,'Created By MPS',0,0,'R');
        $this->SetXY(10,-13); $this->Cell(100,4,$formatDate($this->statementEnd),0,0,'L');
        $this->SetXY($pageW-100,-13); $this->Cell(90,4,$this->createdAt.' Time',0,0,'R');
    }
}
