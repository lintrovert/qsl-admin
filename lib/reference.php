<?php
declare(strict_types=1);

function callsign(mixed $raw): string
{
    $call=is_string($raw)?strtoupper(trim($raw)):'';
    if (!preg_match('~^(?=.{2,32}$)(?=.*[A-Z])(?=.*[0-9])[A-Z0-9]+(?:/[A-Z0-9]+)*$~D',$call)) {
        throw new DomainException('请填写完整呼号，可包含数字、字母及斜线。');
    }
    return $call;
}

function referenceHomeCall(string $call): string
{
    $parts=array_values(array_filter(explode('/',$call),static fn($part)=>preg_match('/^(?=.*[0-9])[A-Z0-9]{2,}[A-Z]$/D',$part)));
    return count($parts)===1?$parts[0]:$call;
}

