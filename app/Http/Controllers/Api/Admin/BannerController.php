<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BannerController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return BannerResource::collection(Banner::latest('id')->paginate(30, Banner::DETAILS));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            // The app shrinks pictures before sending them.
            'picture' => ['required', 'image', 'mimes:jpg', 'max:600', 'dimensions:max_width=1600,max_height=1600'],
            'link' => ['nullable', 'string', 'url:https', 'max:500'],
            'days' => ['nullable', 'integer', 'between:1,365'],
        ], ['link.url' => 'Enter a full link that starts with https://.']);
        $picture = $request->file('picture');
        [$width, $height] = getimagesize($picture->getPathname());

        $banner = new Banner([
            'image' => base64_encode($picture->getContent()),
            'width' => $width,
            'height' => $height,
            'link' => $data['link'] ?? null,
            'ends_at' => isset($data['days']) ? now()->addDays((int) $data['days']) : null,
        ]);
        $banner->creator()->associate($request->user());
        $banner->save();

        return (new BannerResource($banner))->response()->setStatusCode(201);
    }

    public function destroy(Banner $banner): Response
    {
        $banner->delete();

        return response()->noContent();
    }
}
