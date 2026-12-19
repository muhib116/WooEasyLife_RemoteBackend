<?php

namespace App\Http\Middleware;

use App\Services\Store\StoreHmac;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * purpose is "provision" or "sso" (which secret). Caller id must be on the allowlist.
 * A reused signature inside the skew window is rejected so a captured request cannot be replayed.
 */
class VerifyStoreHmac
{
    public function handle(Request $request, Closure $next, string $purpose): Response
    {
        $secretKey = $purpose === 'sso' ? 'store_platform.sso_secret' : 'store_platform.provision_secret';
        $secret = (string) config($secretKey);
        $caller = (string) $request->header('X-Wsh-Caller', '');
        $timestamp = (string) $request->header('X-Wsh-Timestamp', '');
        $signature = (string) $request->header('X-Wsh-Signature', '');
        $allowlist = config('store_platform.allowlist');
        $allowlist = is_array($allowlist) ? $allowlist : [];

        if ($secret === '' || $allowlist === [] || $caller === '' || ! ctype_digit($timestamp) || $signature === '') {
            return response()->json(['message' => 'Unauthorized'], 401);
        }
        if (! in_array($caller, $allowlist, true)) {
            return response()->json(['message' => 'Caller is not allowed'], 403);
        }
        $skew = max(30, (int) config('store_platform.timestamp_skew'));
        if (abs(time() - (int) $timestamp) > $skew) {
            return response()->json(['message' => 'Stale signature'], 401);
        }
        if (! StoreHmac::matches($secret, $caller, $timestamp, $request->getContent(), $signature)) {
            return response()->json(['message' => 'Bad signature'], 401);
        }

        $replay = 'wsh-hmac:'.$purpose.':'.$signature;
        if (! Cache::add($replay, 1, $skew)) {
            return response()->json(['message' => 'Replay'], 409);
        }

        return $next($request);
    }
}
