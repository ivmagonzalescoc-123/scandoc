<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\MemoResource;
use App\Models\Memo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class MemoController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return MemoResource::collection(Memo::with('creator')->latest('id')->paginate(30));
    }

    public function store(Request $request): JsonResponse
    {
        $memo = new Memo($request->validate([
            'title' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:2000'],
        ]));
        $memo->creator()->associate($request->user());
        $memo->save();

        return (new MemoResource($memo))->response()->setStatusCode(201);
    }

    public function destroy(Memo $memo): Response
    {
        $memo->delete();

        return response()->noContent();
    }
}
