<?php
declare(strict_types=1);

function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
function url(string $view, array $args=[]): string { return 'index.php?'.http_build_query(['view'=>$view]+$args,'','&',PHP_QUERY_RFC3986); }
function go(string $view, array $args=[]): never { header('Location: '.url($view,$args),true,303); exit; }
function linkTo(string $view, string $label, array $args=[], string $class='button secondary',string $anchor=''): string
{
    $href=url($view,$args).($anchor!==''?'#'.rawurlencode($anchor):'');
    return '<a class="'.h($class).'" href="'.h($href).'">'.h($label).'</a>';
}
function hidden(string $name, mixed $value): string { return '<input type="hidden" name="'.h($name).'" value="'.h($value).'">'; }
function formStart(string $action, string $view, array $params=[], array $values=[], string $class='stack',bool $multipart=false): string
{
    $html='<form method="post" action="'.h(url($view,$params)).'" class="'.h($class).'"'.($multipart?' enctype="multipart/form-data"':'').'>'.hidden('action',$action).hidden('csrf',$_SESSION['csrf']);
    foreach ($values as $k=>$v) $html.=hidden($k,$v);
    return $html;
}
function input(string $key,string $label,mixed $value='',string $attrs=''): string
{
    return '<label>'.h($label).'<input name="'.h($key).'" value="'.h($value).'" '.$attrs.'></label>';
}
function area(string $key,string $label,mixed $value='',string $attrs=''): string
{
    return '<label class="span-all">'.h($label).'<textarea name="'.h($key).'" '.$attrs.'>'.h($value).'</textarea></label>';
}
function choices(string $key,string $label,array $options,string $value='',string $attrs=''): string
{
    $html='<label>'.h($label).'<select name="'.h($key).'" aria-label="'.h($label).'" '.$attrs.'>';
    foreach ($options as $v=>$text) $html.='<option value="'.h($v).'"'.((string)$v===$value?' selected':'').'>'.h($text).'</option>';
    return $html.'</select></label>';
}
function btn(string $label,string $class=''): string { return '<button type="submit" class="'.h($class).'">'.h($label).'</button>'; }
function titleBlock(string $title,string $subtitle='',string $actions=''): void
{
    echo '<div class="page-title"><div><h1>'.h($title).'</h1>'.($subtitle!==''?'<p>'.h($subtitle).'</p>':'').'</div><div class="actions">'.$actions.'</div></div>';
}
function panel(string $title,string $sub='',string $id=''): void
{
    $target=$id!==''?' id="'.h($id).'" tabindex="-1"':'';
    echo '<section class="panel"'.$target.'><div class="panel-head"><h2>'.h($title).'</h2>'.($sub!==''?'<p>'.h($sub).'</p>':'').'</div>';
}
function emptyNote(string $message): void { echo '<div class="empty">'.h($message).'</div>'; }
function notice(string $message,string $class=''): void { echo '<div class="notice '.h($class).'" role="status">'.h($message).'</div>'; }
function badge(string $label,string $style=''): string { return '<span class="badge '.h($style).'">'.h($label).'</span>'; }
function deskStat(string $label,int $value,string $description=''): void
{
    echo '<div class="stat"><span>'.h($label).'</span><strong>'.number_format($value).'</strong>'.($description!==''?'<small>'.h($description).'</small>':'').'</div>';
}
function pageOffset(int $total,int $size=25): array
{
    $pages=max(1,(int)ceil($total/$size));
    $n=min($pages,max(1,(int)($_GET['page']??1)));
    return [$n,($n-1)*$size,$pages];
}
function pageLinks(string $view,int $total,array $params=[],int $size=25,string $anchor=''): void
{
    [$n,,$pages]=pageOffset($total,$size);
    if ($pages<2) return;
    echo '<nav class="pagination" aria-label="翻页">';
    if ($n>1) echo linkTo($view,'上一页',$params+['page'=>$n-1],'button small secondary',$anchor);
    echo '<span>第 '.$n.' / '.$pages.' 页</span>';
    if ($n<$pages) echo linkTo($view,'下一页',$params+['page'=>$n+1],'button small secondary',$anchor);
    echo '</nav>';
}
