<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\GoogleMapsLinkResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MapsLinkResolverController extends Controller
{
    public function __invoke(Request $request, GoogleMapsLinkResolver $resolver): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2000'],
        ], [
            'url.required' => 'Masukkan tautan Google Maps terlebih dahulu.',
        ]);

        return response()->json($resolver->resolve($validated['url']));
    }
}
