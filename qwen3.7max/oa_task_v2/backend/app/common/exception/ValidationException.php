<?php

namespace app\common\exception;

/**
 * 参数验证异常
 * 对应 HTTP 400
 */
class ValidationException extends \InvalidArgumentException
{
    public function __construct(string $message = '参数验证失败')
    {
        parent::__construct($message);
    }
}
