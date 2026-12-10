<?php

namespace App\Apps\CmsproQzyun\Controllers;

use App\Apps\CmsproQzyun\Services\QzyunException;
use App\Http\Controllers\Controller as BaseController;
use App\Http\Responses\ApiResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * 应用控制器基类：统一把云盘异常转成可读 JSON，避免把底层堆栈暴露给前端。
 */
abstract class Controller extends BaseController
{
    protected function respond(callable $action, string $message = '操作成功')
    {
        try {
            return ApiResponse::success($action(), $message);
        } catch (ValidationException $e) {
            throw $e;
        } catch (QzyunException $e) {
            return ApiResponse::error($e->bizCode() ?: 41000, $e->getMessage(), $e->details() ?: null);
        } catch (\Throwable $e) {
            Log::error('全栈云盘操作失败', [
                'app' => 'cmspro.qzyun',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ApiResponse::error(50001, '操作失败：'.$e->getMessage());
        }
    }

    /**
     * 云盘时间统一转成本地 Y-m-d H:i:s，避免 ISO 8601 直出。
     */
    protected function timeText(?string $value): ?string
    {
        if (! filled($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)
                ->setTimezone(config('app.timezone', 'Asia/Shanghai'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
