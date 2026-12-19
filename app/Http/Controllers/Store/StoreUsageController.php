<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\PlatformStore;
use App\Services\Courier\CourierAccountService;
use App\Services\Store\StoreLimitGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreUsageController extends Controller
{
    public function __construct(
        private CourierAccountService $accounts,
        private StoreLimitGate $limits,
    ) {}

    public function orderPreview(Request $request): JsonResponse
    {
        $store = $this->store($request);
        if (! $store) {
            return response()->json(['message' => 'Not a store license'], 404);
        }

        return $this->decision($this->limits->previewOrder($store));
    }

    public function orderCommit(Request $request): JsonResponse
    {
        $store = $this->store($request);
        if (! $store) {
            return response()->json(['message' => 'Not a store license'], 404);
        }

        return $this->decision($this->limits->commitOrder($store));
    }

    public function product(Request $request): JsonResponse
    {
        $op = $this->op($request);

        return $this->counter($request, fn (PlatformStore $store) => $this->limits->commitProduct($store, $op));
    }

    public function staff(Request $request): JsonResponse
    {
        $op = $this->op($request);

        return $this->counter($request, fn (PlatformStore $store) => $this->limits->commitStaff($store, $op));
    }

    private function op(Request $request): string
    {
        $op = (string) $request->input('op', 'add');

        return $op === 'remove' ? 'remove' : 'add';
    }

    /**
     * @param  callable(PlatformStore): array{allowed: bool, code: string, limit: int|null, used: int}  $fn
     */
    private function counter(Request $request, callable $fn): JsonResponse
    {
        $store = $this->store($request);
        if (! $store) {
            return response()->json(['message' => 'Not a store license'], 404);
        }

        return $this->decision($fn($store));
    }

    /**
     * @param  array{allowed: bool, code: string, limit?: int|null, used?: int, grace?: bool}  $result
     */
    private function decision(array $result): JsonResponse
    {
        $status = $result['allowed'] ? 200 : 429;

        return response()->json($result, $status);
    }

    private function store(Request $request): ?PlatformStore
    {
        $token = $this->accounts->resolveAccessToken($request);
        if (! $token) {
            return null;
        }

        return PlatformStore::query()->where('access_token_id', $token->id)->with('plan')->first();
    }
}
