<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Services\Store\StoreSsoException;
use App\Services\Store\StoreSsoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreSsoController extends Controller
{
    public function consume(Request $request, StoreSsoService $sso): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:200'],
            'blog_id' => ['required', 'integer', 'min:1'],
            'slug' => ['required', 'string', 'max:30'],
        ]);

        try {
            $result = $sso->consume($data['token'], (int) $data['blog_id'], strtolower($data['slug']));
        } catch (StoreSsoException $e) {
            return response()->json(['message' => 'Sign-in refused', 'reason' => $e->reason], $e->status);
        }

        return response()->json($result);
    }
}
