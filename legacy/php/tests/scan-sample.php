<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit;
if (($argv[1]??'')==='') {
    echo "用法：php tests/scan-sample.php 输出目录\n";
    exit;
}
if (!function_exists('imagejpeg')) {
    fwrite(STDERR,"请启用支持 JPEG 的 PHP GD 扩展。\n");
    exit(1);
}

const SAMPLE_NAVY=0x103742, SAMPLE_PAPER=0xFAF6E9, SAMPLE_ORANGE=0xFF905B, SAMPLE_TEAL=0x306970;

// 放大 GD 内置的等宽字形，避免依赖系统字体或外部素材。
function sampleText(GdImage $card,int $x,int $y,string $label,int $scale,int $ink): void
{
    $w=imagefontwidth(5)*strlen($label);$h=imagefontheight(5);
    $text=imagecreatetruecolor($w,$h);
    imagefill($text,0,0,imagecolorat($card,$x,$y));
    imagestring($text,5,0,0,$label,$ink);
    imagecopyresized($card,$text,$x,$y,0,0,$w*$scale,$h*$scale,$w,$h);
}

function sampleCard(bool $front): GdImage
{
    $card=imagecreatetruecolor(1400,900);
    imagefill($card,0,0,SAMPLE_PAPER);
    imagefilledrectangle($card,0,0,1399,$front?658:188,SAMPLE_NAVY);
    imagefilledrectangle($card,1080,52,1339,136,SAMPLE_ORANGE);
    sampleText($card,1129,72,'SAMPLE',3,SAMPLE_NAVY);
    if ($front) {
        sampleText($card,60,78,'QSL  /  AMATEUR RADIO',2,SAMPLE_PAPER);
        imagefilledrectangle($card,60,180,176,189,SAMPLE_ORANGE);
        sampleText($card,46,255,'TEST3B',14,SAMPLE_PAPER);
        sampleText($card,60,555,'CONFIRMING OUR CONTACTS',2,SAMPLE_ORANGE);
        foreach ([390,270,150] as $diameter) {
            foreach ([130,310] as $start) {
                imagefilledarc($card,1110,381,$diameter,$diameter,$start,$start+100,SAMPLE_ORANGE,IMG_ARC_PIE);
                imagefilledellipse($card,1110,381,$diameter-24,$diameter-24,SAMPLE_NAVY);
            }
        }
        imagesetthickness($card,12);
        imagefilledellipse($card,1110,381,52,52,SAMPLE_PAPER);
        imageline($card,1110,381,1040,585,SAMPLE_PAPER);
        imageline($card,1110,381,1180,585,SAMPLE_PAPER);
        imageline($card,1066,511,1154,511,SAMPLE_PAPER);
        foreach ([[60,'TO RADIO','TEST1A'],[533,'UTC DATE','2024-01-15'],[1120,'QSO COUNT','02']] as [$x,$label,$value]) {
            sampleText($card,$x,717,$label,2,SAMPLE_TEAL);
            sampleText($card,$x,778,$value,4,SAMPLE_NAVY);
        }
    } else {
        sampleText($card,60,57,'TEST3B',5,SAMPLE_PAPER);
        sampleText($card,410,79,'TO RADIO',2,SAMPLE_ORANGE);
        sampleText($card,630,57,'TEST1A',5,SAMPLE_PAPER);
        imagefilledrectangle($card,60,253,1339,337,SAMPLE_TEAL);
        imagefilledrectangle($card,60,479,1339,619,0xE6EFEA);
        $widths=[322,156,192,146,232,232];
        // 卡片由 TEST3B 发出，表中 SENT 对应本方 TEST1A 收到的报告。
        $rows=[
            ['DATE','UTC','MHz','MODE','TEST3B SENT','TEST3B RCVD'],
            ['2024-01-15','03:45','14.074','FT8','+01','-05'],
            ['2024-01-15','05:35','7.025','CW','579','599'],
        ];
        foreach ($rows as $i=>$row) {
            $x=60;$scale=$i===0?2:3;
            foreach ($row as $j=>$value) {
                $offset=intdiv($widths[$j]-imagefontwidth(5)*$scale*strlen($value),2);
                sampleText($card,$x+$offset,[280,385,526][$i],$value,$scale,$i===0?SAMPLE_PAPER:SAMPLE_NAVY);
                $x+=$widths[$j];
            }
        }
        imagefilledrectangle($card,60,620,1339,624,SAMPLE_TEAL);
        imagefilledrectangle($card,205,695,451,773,SAMPLE_ORANGE);
        sampleText($card,60,712,'QSL',3,SAMPLE_NAVY);
        sampleText($card,235,712,'[X] PLS',3,SAMPLE_NAVY);
        sampleText($card,520,712,'[ ] TNX',3,SAMPLE_NAVY);
        sampleText($card,60,823,'SYNTHETIC DATA  /  NOT VALID FOR AWARDS',2,SAMPLE_TEAL);
    }
    return $card;
}

$directory=$argv[1];
if (!is_dir($directory) && !@mkdir($directory,0700,true) && !is_dir($directory)) {
    fwrite(STDERR,"无法创建输出目录。\n");
    exit(1);
}
$files=[];
try {
    foreach (['front','back'] as $face) {
        $path=$directory.DIRECTORY_SEPARATOR."sample-$face.jpg";
        $handle=@fopen($path,'xb');
        if (!$handle) throw new RuntimeException("文件已存在或无法创建，未覆盖 $path");
        $files[$face]=[$path,$handle];
    }
    foreach ($files as $face=>[$path,$handle]) {
        if (!imagejpeg(sampleCard($face==='front'),$handle,95) || !fflush($handle) || ftell($handle)<=0) {
            throw new RuntimeException("无法写入 $path");
        }
    }
} catch (Throwable $error) {
    foreach ($files as [$path,$handle]) {fclose($handle);unlink($path);}
    fwrite(STDERR,$error->getMessage()."\n");
    exit(1);
}
foreach ($files as [$path,$handle]) {fclose($handle);echo $path,"\n";}
