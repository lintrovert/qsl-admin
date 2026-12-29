<?php
declare(strict_types=1);

function scanPage(PDO $db,array $user,array $d): void
{
    $actor=(int)$user['id'];
    $id=field($_GET,'batch',32);
    $batch=$id!==''?scanBatch($db,$actor,$id):[];
    $confirm=$batch && !empty($_GET['confirm']) && !empty($batch['draft']['review']);
    echo '<script src="'.deskAsset('scan.js').'" defer></script>';
    if (!$batch) {
        $settings=$user['role']==='admin'?linkTo('scan-settings','AI 模型设置'):'';
        titleBlock('AI 智能识卡','批量登记收到的 QSL 卡片。上传后先核对图片，再决定是否发送给模型。',$settings.linkTo('cards','返回台账'));
        scanUploadPage($db,$actor);
        return;
    }
    if ($batch['result']!=='') {
        $ids=json_decode($batch['result'],true,16,JSON_THROW_ON_ERROR);
        titleBlock('已登记 '.count($ids).' 张收卡','本批图片与校对草稿已删除。可在卡片详情更正通联资料。',
            linkTo('print','打印本批卡签',['type'=>'scan','id'=>$id],'button').linkTo('scan','继续识卡').linkTo('cards','收发卡台账'));
        panel('入账结果');
        foreach ($ids as $cardId) {
            $card=cardInfo($db,$cardId);
            echo '<article class="station-card"><strong>'.h($card['station_call'].' · '.$card['peer_call']).'</strong><p class="mono">'.h($card['code']).'</p><div class="actions">'
                .linkTo('card','卡片详情',['id'=>$cardId]).linkTo('print','打印卡签',['type'=>'card','id'=>$cardId]).'</div></article>';
        }
        echo '</section>';
        return;
    }
    $draft=$batch['draft'];
    $keys=['batch'=>$id,'version'=>$batch['version']];
    $params=['batch'=>$id];
    $subtitle=count($draft['items']).' 张卡片 · 草稿保留至 '.date('m-d H:i',$batch['expires']).'，确认后删除本批全部图片。';
    titleBlock($confirm?'确认收卡明细':'识别与校对',$subtitle,$confirm?linkTo('scan','返回校对',$params):linkTo('scan','批次列表'));
    if ($confirm) {
        scanConfirmation($draft,$keys);
        return;
    }
    $edits=$draft['edits']??[];
    if (!$d && isset($_GET['saved'],$draft['edits'])) notice('草稿已保存，尚未入账。保存不会延长本批保留时间。','success');
    if (($d['action']??'')==='scan-review' && ($d['complete']??'')==='1' && ($d['batch']??'')===$id && ($d['version']??'')===(string)$batch['version']) {
        try {
            $edits=scanEdits($draft['items'],$d['rows']??[]);
            $draft['card_date']=field($d,'card_date',10);
            echo '<p class="notice warn" data-unsaved>校对内容尚未保存，请修正后重试或保存草稿。</p>';
        } catch (DomainException) {}
    }
    if (($d['action']??'')!=='scan-review') scanReadPanel($db,$draft,$keys);
    scanEditor($db,$draft,$edits,$keys);
    echo formStart('scan-discard','scan',$params,$keys,'scan-discard').btn('丢弃本批图片与草稿','danger small').'</form>';
}

function scanService(PDO $db,?string &$target=null): string
{
    try {
        $config=scanModelConfig($db);
        $target=scanModelTarget($config);
        $host=parse_url($config['endpoint'],PHP_URL_HOST);
        if (isset($config['label'])) return $config['label'].' / '.$config['model_name'].'（'.$config['model'].' · '.$host.'）';
        $label=$config['bailian']?'阿里云百炼 · 北京 / ':'';
        if ($config['local'] && $config['model']==='local-sample-only') $label='本机演示，仅接受配套的双面样卡 / ';
        return $label.$config['model'].'（'.$host.'）';
    } catch (DomainException $e) {
        notice($e->getMessage().' 可以对照图片手动填写，无需发送给模型。');
        return '';
    }
}

function scanUploadPage(PDO $db,int $actor): void
{
    $pending=query($db,"SELECT id,expires,draft FROM scan_batches WHERE actor_id=? AND result='' ORDER BY expires DESC",[$actor])->fetchAll();
    if ($pending) {
        panel('我的待处理批次','只有上传者可查看，图片和草稿自上传起保留 1 小时。');
        foreach ($pending as $batch) {
            $draft=json_decode($batch['draft'],true,32,JSON_THROW_ON_ERROR);
            echo '<div class="scan-line"><span>'.date('H:i',$batch['expires']-3600).' 上传 · '.count($draft['items']).' 张卡片</span>'
                .linkTo('scan','继续校对',['batch'=>$batch['id']],'button secondary small').'</div>';
        }
        echo '</section>';
    }
    echo '<div class="split"><div>';
    panel('上传收卡','每批最多 8 张卡片。图片可用 JPG、PNG 或 WebP，每幅最多 6 MB、1600 万像素，合计最多 24 MB。');
    if (!stationChoices($db)) {
        emptyNote('请先添加在管台站。');
        echo linkTo('stations','管理托管台站');
    } elseif (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
        notice('请先启用支持 JPEG 的 PHP GD 扩展。','warn');
    } else {
        echo formStart('scan-upload','scan',[],formKey(),'stack scan-upload',true)
            .choices('layout','图片排列',['single'=>'单面 · 每幅图是一张卡','paired'=>'正反面 · 每两幅图是一张卡'])
            .'<label>选择卡片图片<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>'
            .'<small>双面请按第 1 张正面、反面，第 2 张正面、反面的顺序选择。先遮挡不需要识别的姓名、地址等资料。</small></label>'
            .hidden('photo_count','').'<ol class="scan-files" hidden></ol><div class="actions">'.btn('上传并预览').linkTo('new-card','直接登记',[],'button plain').'</div></form>';
    }
    echo '</section>';
    $finished=query($db,"SELECT id,result,expires FROM scan_batches WHERE actor_id=? AND result<>'' ORDER BY expires DESC LIMIT 5",[$actor])->fetchAll();
    if ($finished) {
        panel('最近入账','保留最近一小时的批次入口。之后可从台账查看记录和打印卡签。');
        foreach ($finished as $batch) {
            $count=count(json_decode($batch['result'],true,16,JSON_THROW_ON_ERROR));
            echo '<div class="scan-line"><span>'.date('H:i',$batch['expires']-3600).' 入账 · '.$count.' 张卡片</span>'
                .linkTo('scan','详情与打印',['batch'=>$batch['id']],'button secondary small').'</div>';
        }
        echo '</section>';
    }
    echo '</div><aside>';
    panel('识卡服务');
    $service=scanService($db);
    if ($service!=='') echo '<p>'.h($service).'</p>';
    echo '<ol class="scan-steps"><li>核对卡片正反面，选择是否调用模型。</li><li>对照卡面修正字段，逐条勾选通联。</li><li>检查重复提示，确认后生成收卡记录和卡签。</li></ol>'
        .'<p><small>每张实体卡只计 1 张。同卡可录入最多 8 条通联，回卡意愿仅供参考。</small></p></section></aside></div>';
}

function scanReadPanel(PDO $db,array $draft,array $keys): void
{
    $pending=array_filter($draft['items'],static fn($i)=>scanPending($draft,$i),ARRAY_FILTER_USE_KEY);
    if (!$pending) return;
    panel('待识别 '.count($pending).' 张','请先核对下方图片的分组。建议先完成识别再校对，整批识别遇到错误时会暂停。');
    $service=scanService($db,$target);
    if ($service!=='') {
        echo formStart('scan-read','scan',['batch'=>$keys['batch']],$keys+['target'=>$target],'stack scan-read')
            .'<label><input name="consent" type="checkbox" value="1" required>允许将所选卡面发送至 '.h($service).'，可能产生费用</label>'
            .'<div class="actions"><button type="button" data-read-all hidden>识别全部待处理卡片</button>';
        foreach ($pending as $i=>$item) echo '<button class="secondary small" name="item" value="'.$i.'">'.($item['error']?'重试':'识别').'第 '.($i+1).' 张</button>';
        echo '</div><p role="status" class="muted" data-progress></p></form>';
    }
    echo '</section>';
}

function scanPictures(string $id,int $i,array $photos): void
{
    echo '<div class="scan-images">';
    foreach ($photos as $side=>$photo) {
        $src=h(url('scan-image',['batch'=>$id,'photo'=>$photo]));
        $label='第 '.($i+1).' 张'.(count($photos)===1?'卡片':($side?'反面':'正面'));
        echo '<a href="'.$src.'" target="_blank" rel="noopener"><img alt="'.$label.'" src="'.$src.'"><span>'.$label.' · 放大查看</span></a>';
    }
    echo '</div>';
}

function scanEditor(PDO $db,array $draft,array $edits,array $keys): void
{
    $stations=[''=>'请选择在管台站']+stationChoices($db);
    $flat=[];$recognized=[];
    foreach ($draft['items'] as $i=>$item) {
        foreach ($edits[$i]??$item['rows'] as $j=>$row) {
            if (isset($edits[$i])) $flat[$i.'-'.$j]=$row;
            else $recognized[$i.'-'.$j]=$row;
        }
    }
    $checked=scanReviewRows($db,$recognized,true)+scanReviewRows($db,$flat);
    echo formStart('scan-review','scan',['batch'=>$keys['batch']],$keys,'stack scan-editor');
    panel('校对通联','只登记勾选的通联。本方为收卡台，日期和时间按 UTC 填写，波段和频率至少填一项。');
    echo '<div class="fields">'.input('card_date','整批登记日期',$draft['card_date'],'required type="date" max="'.date('Y-m-d').'"')
        .'<p class="muted">同一张卡的通联应属于同一对台站。无法确定的时间、报告和回卡意愿可以留空。</p></div></section>';
    foreach ($draft['items'] as $i=>$item) {
        panel('卡片 '.($i+1),'','scan-card-'.$i);
        if ($item['error']) notice($item['error'],'warn');
        echo '<div class="scan-compare">';
        scanPictures($keys['batch'],$i,$item['photos']);
        echo '<div class="stack scan-rows">';
        $rows=($edits[$i]??$item['rows'])?:[[]];
        foreach ($rows as $j=>$row) {
            $r=$checked[$i.'-'.$j]??[];
            $model=$item['rows'][$j]??[];
            $prefix="rows[$i][$j]";
            echo '<fieldset class="stack"><legend>通联 '.($j+1).'</legend>';
            echo '<label class="scan-pick"><input type="checkbox" name="'.$prefix.'[selected]" value="1"'.(!empty($r['selected'])?' checked':'').'>将此通联入账</label>';
            if ($model) echo '<p class="muted">卡面识别 · 本方 '.h($model['station_call']?:'未辨明').' / 对方 '.h($model['peer_call']?:'未辨明').'</p>';
            if ($model || !empty($r['selected'])) {
                foreach (['errors'=>'error','warnings'=>'warn','duplicates'=>'warn'] as $key=>$style) {
                    if (!empty($r[$key])) notice(implode(' ',$r[$key]),$style);
                }
            }
            echo '<div class="fields">'.choices($prefix.'[station_id]','托管台站',$stations,$r['station_id']??'')
                .input($prefix.'[peer_call]','对方呼号',$r['peer_call']??'','maxlength="32" autocapitalize="characters"')
                .scanQsoFields($prefix,$r,false).'</div></fieldset>';
        }
        echo '<button type="button" class="secondary small" data-add-row hidden>补录同卡通联</button></div></div></section>';
    }
    echo '<div class="panel scan-line scan-bar"><strong data-total>请勾选需要入账的通联</strong>'
        .'<div class="actions"><button class="secondary" name="save_only" value="1" formnovalidate>保存草稿</button>'
        .btn('检查并预览入账明细').'</div></div>'.hidden('complete','1').'</form>';
}

function scanConfirmation(array $draft,array $keys): void
{
    $groups=$draft['review'];
    $count=array_sum(array_map('count',$groups));
    panel('将登记 '.count($groups).' 张收卡 · '.$count.' 条通联','登记日期 '.$draft['card_date'].'。未勾选的通联和图片会在本次确认后一起清除。');
    foreach ($groups as $i=>$rows) {
        echo '<article class="scan-summary"><h3>卡片 '.($i+1).' · '.h($rows[0]['station_call'].' 收到 '.$rows[0]['peer_call'].' 的卡片').'</h3>'
            .'<div class="table-wrap"><table><thead><tr><th>通联时间（UTC）</th><th>频率（MHz）</th><th>波段</th><th>模式</th><th>本方发出 / 收到</th><th>回卡</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>'.h(trim($row['qso_date'].' '.$row['qso_time'])).'</td><td>'.h($row['frequency']?:'—').'</td><td>'.h($row['band']?:'—').'</td><td>'.h($row['mode']).'</td>'
                .'<td>'.h(($row['rst_sent']?:'—').' / '.($row['rst_received']?:'—')).'</td><td>'.h($row['reply']?:'—').'</td></tr>';
            $tips=array_merge($row['warnings'],$row['duplicates']);
            if ($tips) echo '<tr><td colspan="6"><strong>'.h(implode(' ',$tips)).'</strong></td></tr>';
        }
        echo '</tbody></table></div></article>';
    }
    echo formStart('scan-confirm','scan',['batch'=>$keys['batch'],'confirm'=>1],$keys);
    if (scanDuplicates($groups)) echo '<label class="notice warn"><input type="checkbox" name="allow_duplicate" value="1" required>已逐条核实疑似重复记录，仍要登记这些卡片</label>';
    echo '<label><input type="checkbox" name="checked" value="1" required>已对照卡面核实以上台站、呼号和通联，确认登记为已收卡</label>'
        .'<div class="actions">'.btn('确认入账 '.count($groups).' 张').linkTo('scan','返回校对',['batch'=>$keys['batch']]).'</div></form></section>';
}
