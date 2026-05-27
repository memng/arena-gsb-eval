<?php

namespace app\common\exception;

/**
 * 资源不存在异常
 * 对应 HTTP 404
 */
class NotFoundException extends \RuntimeException
{
    public function __construct(string $message = '资源不存在')
    {
        parent::__construct($message);
    }
}
