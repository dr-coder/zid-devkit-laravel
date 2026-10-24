<?php

namespace ZidDevKit\Laravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void on(string $event, \Closure|string|array $listener)
 * @method static \ZidDevKit\Laravel\ZidClient client(int $storeId, ?string $language = null)
 * @method static \ZidDevKit\Laravel\Models\ZidStore|null embeddedStore(\Illuminate\Http\Request $request)
 */
class Zid extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \ZidDevKit\Laravel\Zid::class;
    }
}
