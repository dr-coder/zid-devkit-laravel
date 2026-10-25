<?php

namespace ZidDevKit\Laravel;

use ZidDevKit\Laravel\Models\ZidStore;
use Generator;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Store-scoped Zid Merchant API client. Construct it ONLY from a ZidStore ($store->zid()),
 * so a request can never go out with another merchant's tokens.
 *
 *   $store->zid()->get('/managers/store/orders', ['page' => 1, 'per_page' => 50]);
 *   $store->zid()->get('/products/', ['page_size' => 50]);           // product family: Store-Id + Role added automatically
 *   foreach ($store->zid()->paginate('/products/') as $product) { ... }
 *
 * Always check the live docs page for the endpoint before using it: https://docs.zid.sa/llms.txt
 */
class ZidClient
{
    private const PRODUCT_FAMILY = ['/products', '/attributes', '/locations'];

    private ?string $language = null;

    public function __construct(private readonly ZidStore $store) {}

    public function lang(string $language): self
    {
        $clone = clone $this;
        $clone->language = $language; // 'ar' | 'en' | 'all-languages' (products)

        return $clone;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, query: $query);
    }

    public function post(string $path, array $data = [], bool $asForm = false): array
    {
        return $this->send('POST', $path, $data, $asForm ? 'form' : 'json');
    }

    /** Multipart (e.g. categories/add, customers, product images). Files: ['image' => fopen($path, 'r')]. */
    public function postMultipart(string $path, array $fields): array
    {
        return $this->send('POST', $path, $fields, 'multipart');
    }

    public function put(string $path, array $data = []): array
    {
        return $this->send('PUT', $path, $data);
    }

    public function patch(string $path, array $data = []): array
    {
        return $this->send('PATCH', $path, $data);
    }

    public function delete(string $path, array $query = []): array
    {
        return $this->send('DELETE', $path, query: $query);
    }

    /**
     * Iterate every item of a list endpoint, following whichever pagination style it uses.
     * - DRF family (/products/, /locations/, /attributes/): page + page_size → results/next
     * - Manager endpoints: page + per_page → stops when a page is short. Pass $itemsKey (e.g. 'orders', 'customers', 'coupons').
     */
    public function paginate(string $path, array $query = [], ?string $itemsKey = null, int $perPage = 50): Generator
    {
        $page = 1;
        $isDrf = $this->isProductFamily($path);
        do {
            $q = $query + ['page' => $page] + ($isDrf ? ['page_size' => $perPage] : ['per_page' => $perPage]);
            $data = $this->get($path, $q);
            $items = $isDrf ? ($data['results'] ?? []) : data_get($data, $itemsKey ?? 'data', []);
            foreach ($items as $item) {
                yield $item;
            }
            $more = $isDrf ? ! empty($data['next']) : count($items) >= $perPage;
            $page++;
        } while ($more && $items);
    }

    private function send(string $method, string $path, array $data = [], string $format = 'json', array $query = [], bool $retried = false): array
    {
        if (! $this->store->isActive()) {
            // uninstalled → wait for a reinstall; reauthorize → refresh token rejected, merchant must reactivate the app
            throw new ZidApiException("Store {$this->store->store_id} is not active ({$this->store->status})");
        }

        $path = '/'.ltrim($path, '/');
        $url = rtrim(config('zid.api_url'), '/').$path.($query ? '?'.http_build_query($query) : '');
        $this->throttle();

        $request = $this->request($path);
        $request = match ($format) {
            'form' => $request->asForm(),
            'multipart' => $request->asMultipart(),
            default => $request->asJson(),
        };

        /** @var Response $response */
        $response = in_array($method, ['GET', 'DELETE'], true) && ! $data
            ? $request->send($method, $url)
            : $request->send($method, $url, match ($format) {
                'form' => ['form_params' => $data],
                'multipart' => ['multipart' => $this->toMultipart($data)],
                default => ['json' => $data],
            });

        $again = fn () => $this->send($method, $path, $data, $format, $query, true);

        if ($response->status() === 429) {
            // pause every call for this store (queue workers included), not only the one being retried
            $pause = min(60, (int) ($response->header('Retry-After') ?: 5));
            Cache::put("zid:api:{$this->store->store_id}:paused_until", time() + $pause, $pause + 5);
            app(Zid::class)->recordError('rate_limit', $this->store->store_id, 429, "{$method} {$path}", "429, retry after {$pause}s");
        }
        if ($response->status() === 429 && ! $retried) {
            $wait = (int) ($response->header('Retry-After') ?: 5);
            if ($wait <= 30) {
                sleep($wait);

                return $again();
            }
        }

        if ($response->status() === 401 && ! $retried) {
            $code = data_get($response->json(), 'message.code');
            $text = strtolower((string) data_get($response->json(), 'message.description', $response->body()));
            // A 401 caused by a missing scope won't be fixed by refreshing; neither will a missing header.
            $isScopeProblem = str_contains($text, 'scope');
            if (! $isScopeProblem && $code !== 'ERROR_SESSION_MISSING' && app(ZidOAuth::class)->refresh($this->store)) {
                $this->store->refresh();

                return $again();
            }
        }

        if ($response->failed()) {
            $e = ZidApiException::fromResponse($response, $method, $path);
            app(Zid::class)->recordError('api', $this->store->store_id, $response->status(), "{$method} {$path}", $e->getMessage(), $e);
            if ($e->isSessionInvalid() && $retried) {
                // Still invalid after a successful refresh → the merchant uninstalled the app.
                $this->store->forceFill(['status' => 'uninstalled', 'uninstalled_at' => now()])->save();
            }
            throw $e;
        }

        return $response->json() ?? [];
    }

    private function toMultipart(array $fields): array
    {
        $parts = [];
        foreach ($fields as $name => $value) {
            foreach ((array) (is_array($value) ? $value : [$value]) as $k => $v) {
                $parts[] = ['name' => is_array($value) ? "{$name}[{$k}]" : $name, 'contents' => is_bool($v) ? (int) $v : $v];
            }
        }

        return $parts;
    }

    private function request(string $path): PendingRequest
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->store->authorization_token,   // token response "authorization"
            'X-Manager-Token' => $this->store->manager_token,                 // token response "access_token"
            'Accept-Language' => $this->language ?? $this->store->language ?? config('zid.default_language', 'ar'),
            // Required by the product/attribute/location family, customer wallets and several newer
            // endpoints (tags, highlights, category images, payment options…); harmless elsewhere.
            'Store-Id' => (string) $this->store->store_id,
        ];

        if ($this->isProductFamily($path)) {
            $headers['Role'] = 'Manager';
        }

        return Http::withHeaders($headers)
            ->acceptJson()
            ->timeout(30)
            ->retry(3, fn (int $attempt) => 300 * (2 ** $attempt) + random_int(0, 250), function ($e) {
                // retry network errors and 5xx only; 4xx are handled above
                return $e instanceof \Illuminate\Http\Client\ConnectionException
                    || ($e instanceof \Illuminate\Http\Client\RequestException && $e->response->serverError());
            }, throw: false);
    }

    private function isProductFamily(string $path): bool
    {
        $path = '/'.ltrim($path, '/');
        foreach (self::PRODUCT_FAMILY as $prefix) {
            if (Str::startsWith($path, $prefix.'/') || $path === $prefix) {
                return true;
            }
        }

        return false;
    }

    /** 60 req/min per app per store — block briefly rather than eat a 429. */
    private function throttle(): void
    {
        $key = "zid:api:{$this->store->store_id}";
        $limit = (int) config('zid.rate_limit_per_minute', 55);
        $until = (int) Cache::get("{$key}:paused_until", 0);
        if ($until > time()) {
            sleep(min(60, $until - time()));
        }
        while (RateLimiter::tooManyAttempts($key, $limit)) {
            sleep(max(1, min(5, RateLimiter::availableIn($key))));
        }
        RateLimiter::hit($key, 60);
    }
}
