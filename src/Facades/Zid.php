<?php

namespace ZidDevKit\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void on(string $event, \Closure|string|array $listener)
 * @method static \ZidDevKit\Laravel\ZidClient client(int $storeId, ?string $language = null)
 * @method static \ZidDevKit\Laravel\Models\ZidStore|null embeddedStore(\Illuminate\Http\Request $request)
 * @method static void onError(\Closure $hook)
 * @method static void recordError(string $kind, ?int $storeId = null, ?int $status = null, ?string $endpoint = null, ?string $message = null, ?\Throwable $e = null)
 * @method static array health()
 * @method static array|null exportStore(int $storeId)
 * @method static array rotateWebhookCredentials(?array $storeIds = null, ?float $graceHours = null)
 */
class Zid extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \ZidDevKit\Laravel\Zid::class;
    }
}
