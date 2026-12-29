<?php
declare(strict_types=1);

// 只保留解码后的卡面，避免把照片中的定位信息、设备信息和文件尾部数据送给模型。
function scanEncodeImage(string $path): string
{
    $info=@getimagesize($path);
    if (!$info || !in_array($info[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true)
        || min($info[0],$info[1])<1 || max($info[0],$info[1])>10000 || $info[0]*$info[1]>16000000) {
        throw new DomainException('请上传有效的 JPG、PNG 或 WebP 图片，不超过 1600 万像素，长边不超过 10000 像素。');
    }
    $limit=ini_parse_quantity(ini_get('memory_limit'));
    if ($limit>0 && memory_get_usage(true)+$info[0]*$info[1]*5+32*1024*1024>$limit) {
        throw new DomainException('图片解码所需内存较大，请缩小照片或分批上传。');
    }
    $image=@imagecreatefromstring(file_get_contents($path));
    if (!$image) throw new DomainException('图片无法解码，请检查文件或转为 JPG 后重试。');
    $scale=min(1,2560/max($info[0],$info[1]));
    $w=max(1,(int)round($info[0]*$scale));$h=max(1,(int)round($info[1]*$scale));
    $canvas=imagecreatetruecolor($w,$h);
    imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255));
    imagecopyresampled($canvas,$image,0,0,0,0,$w,$h,$info[0],$info[1]);
    unset($image);
    if ($info[2]===IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $orientation=(int)(@exif_read_data($path,'IFD0')['Orientation']??1);
        if (in_array($orientation,[2,4,5,7],true)) imageflip($canvas,IMG_FLIP_HORIZONTAL);
        $angle=match($orientation) {3,4=>180,5,8=>90,6,7=>-90,default=>0};
        if ($angle) $canvas=imagerotate($canvas,$angle,0);
    }
    ob_start();
    try {imagejpeg($canvas,null,93);$bytes=ob_get_contents();}
    finally {ob_end_clean();}
    if (!$bytes || strlen($bytes)>6*1024*1024) throw new DomainException('图片转换失败或体积过大，请缩小后重试。');
    return $bytes;
}

function scanUpload(PDO $db,int $actor,array $d): string
{
    $id=requestKey($d);
    if (one($db,'SELECT 1 FROM scan_batches WHERE id=? AND actor_id=?',[$id,$actor])) return $id;
    if (!stationChoices($db)) throw new DomainException('请先添加在管台站。');
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) throw new DomainException('请启用支持 JPEG 的 PHP GD 扩展。');
    $faces=match(field($d,'layout',10,true)) {
        'single'=>1,'paired'=>2,default=>throw new DomainException('请选择单面或正反面。')
    };
    $files=$_FILES['photos']??[];
    $errors=$files['error']??null;
    if (!is_array($errors) || !array_is_list($errors) || !$errors || count($errors)>8*$faces || count($errors)%$faces
        || (!empty($d['photo_count']) && number($d['photo_count'])!==count($errors))) {
        throw new DomainException('每批最多 8 张卡。请检查上传数量，正反面须按顺序成对选择。');
    }
    limitAttempts($db,'scan-upload-'.$actor,20,600);
    $images=[];$total=0;
    foreach ($errors as $i=>$error) {
        $size=$files['size'][$i]??0;
        if ($error!==UPLOAD_ERR_OK || $size<=0 || $size>6*1024*1024 || ($total+=$size)>24*1024*1024) {
            throw new DomainException('第 '.($i+1).' 幅未上传成功。每幅最多 6 MB，合计最多 24 MB，请同时检查 PHP 上传限制。');
        }
        $path=$files['tmp_name'][$i];
        if (!is_uploaded_file($path)) throw new DomainException('未收到完整图片。');
        $images[]=scanEncodeImage($path);
    }
    $items=[];
    foreach (array_chunk(array_keys($images),$faces) as $photos) $items[]=['photos'=>$photos,'rows'=>[],'error'=>''];
    $draft=['items'=>$items,'card_date'=>date('Y-m-d')];
    atomic($db,function () use ($db,$id,$actor,$draft,$images) {
        if (one($db,'SELECT 1 FROM scan_batches WHERE id=? AND actor_id=?',[$id,$actor])) return;
        if ((int)query($db,"SELECT count(*) FROM scan_batches WHERE actor_id=? AND result=''",[$actor])->fetchColumn()>=5) {
            throw new DomainException('已有 5 批待处理卡片，请先完成或丢弃旧批次。');
        }
        query($db,'INSERT INTO scan_batches(id,actor_id,expires,draft) VALUES(?,?,?,?)',
            [$id,$actor,time()+3600,json_encode($draft,JSON_THROW_ON_ERROR)]);
        $stmt=$db->prepare('INSERT INTO scan_images(batch,photo,bytes) VALUES(?,?,?)');
        foreach ($images as $i=>$bytes) {
            $stmt->bindValue(1,$id);$stmt->bindValue(2,$i,PDO::PARAM_INT);$stmt->bindValue(3,$bytes,PDO::PARAM_LOB);
            $stmt->execute();
        }
    });
    return $id;
}

function scanImage(PDO $db,array $u,array $get): never
{
    $id=field($get,'batch',32,true);
    $photo=field($get,'photo',2,true);
    $image=one($db,'SELECT i.bytes FROM scan_images i JOIN scan_batches b ON b.id=i.batch
        WHERE b.id=? AND b.actor_id=? AND b.expires>? AND i.photo=?',[$id,$u['id'],time(),$photo]);
    if (!$image) {http_response_code(404);exit;}
    header('Content-Type: image/jpeg');
    header('Cross-Origin-Resource-Policy: same-origin');
    if ($_SERVER['REQUEST_METHOD']!=='HEAD') echo $image['bytes'];
    exit;
}
