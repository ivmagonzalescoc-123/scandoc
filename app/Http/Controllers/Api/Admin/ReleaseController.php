<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReleaseResource;
use App\Models\Release;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ReleaseController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return ReleaseResource::collection(Release::latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        $release = new Release($request->validate([
            'version' => ['required', 'string', 'max:20', 'regex:/^\d+\.\d+\.\d+$/'],
            'link' => ['required', 'string', 'url:https', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'version.regex' => 'Enter a version like 0.3.0.',
            'link.url' => 'Enter a full link that starts with https://.',
        ]));
        $release->creator()->associate($request->user());
        $release->save();

        return (new ReleaseResource($release))->response()->setStatusCode(201);
    }

    /**
     * Stops asking people to update to it. The one before it counts again.
     */
    public function destroy(Release $release): Response
    {
        $release->delete();

        return response()->noContent();
    }
}
