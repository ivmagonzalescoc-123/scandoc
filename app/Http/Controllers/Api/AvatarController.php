<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AvatarController extends Controller
{
    public function show(Request $request): Response
    {
        $avatar = $request->user()->avatar()->firstOrFail();

        return response($avatar->image, 200, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache',
        ]);
    }

    public function store(Request $request): UserResource
    {
        $request->validate([
            // A MySQL BLOB holds 64 KB; the app sends about 20 KB.
            'photo' => ['required', 'image', 'mimes:jpg', 'max:60', 'dimensions:max_width=1024,max_height=1024'],
        ]);

        DB::transaction(function () use ($request): void {
            $request->user()->avatar()->updateOrCreate([], ['image' => $request->file('photo')->getContent()]);
            $request->user()->forceFill(['avatar_version' => Str::random(16)])->save();
        });

        return new UserResource($request->user());
    }

    public function destroy(Request $request): UserResource
    {
        DB::transaction(function () use ($request): void {
            $request->user()->avatar()->delete();
            $request->user()->forceFill(['avatar_version' => null])->save();
        });

        return new UserResource($request->user());
    }
}
