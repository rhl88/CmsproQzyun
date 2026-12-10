<?php

namespace App\Apps\CmsproQzyun\Services;

use RuntimeException;

/**
 * 云盘接口异常：携带云盘业务码，便于上层区分「登录失效」与普通业务失败。
 */
class QzyunException extends RuntimeException
{
    public function __construct(string $message, protected int $bizCode = 0, protected int $httpStatus = 0)
    {
        parent::__construct($message, $bizCode);
    }

    public function bizCode(): int
    {
        return $this->bizCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function isCredentialInvalid(): bool
    {
        return $this->bizCode === 40020 || $this->httpStatus === 401;
    }
}
