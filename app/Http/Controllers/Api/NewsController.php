<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Banner;
use App\Support\News;
use App\Support\Notices;
use App\Support\Pricing;
use App\Support\Visitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class NewsController extends Controller
{
    /**
     * What the app shows when it opens. Works without an account; memos and
     * notices are only for people who have one.
     */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        $news = News::shared();

        return response()->json([
            'prices' => Pricing::for($user),
            'memos' => $user === null ? [] : $news['memos'],
            'notices' => $user === null ? [] : Notices::for($user, Visitor::from($request)->device),
            'banners' => $news['banners'],
            'release' => $news['release'],
        ]);
    }

    public function banner(Banner $banner): Response
    {
        return response(base64_decode($banner->image), 200, ['Content-Type' => 'image/jpeg']);
    }
}
