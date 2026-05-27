<?php

namespace app\common\exception;

/**
 * 无权限访问异常
 * 对应 HTTP 403
 */
class ForbiddenException extends \RuntimeException
{
    public function __construct(string $message = '没有权限执行此操作')
    {
        parent::__construct($message);
    }
}
