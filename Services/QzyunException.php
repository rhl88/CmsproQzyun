<?php

namespace App\Apps\CmsproQzyun\Services;

use RuntimeException;

/**
 * 云盘接口异常：携带云盘业务码，便于上层区分「登录失效」与普通业务失败。
 */
class QzyunException extends RuntimeException
{
    /**
     * @param  array<int|string, mixed>  $details  云盘返回的结构化 data（如锁定冲突的 token 列表）
     */
    public function __construct(
        string $message,
        protected int $bizCode = 0,
        protected int $httpStatus = 0,
        protected array $details = []
    ) {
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

    /**
     * @return array<int|string, mixed>
     */
    public function details(): array
    {
        return $this->details;
    }

    public function isCredentialInvalid(): bool
    {
        return $this->bizCode === 40020 || $this->httpStatus === 401;
    }
}
