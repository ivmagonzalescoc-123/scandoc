<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\AccountMonitor;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProfileController extends Controller
{
    /**
     * The app asks for this whenever it opens.
     */
    public function show(Request $request, AccountMonitor $monitor): UserResource
    {
        $monitor->checkIn($request, $request->user());

        return new UserResource($request->user());
    }

    public function update(Request $request): UserResource
    {
        $request->user()->fillName($request->validate(User::nameRules(), User::NAME_MESSAGES))->save();

        return new UserResource($request->user());
    }

    /**
     * Adds, changes or removes the mobile number.
     */
    public function updatePhone(Request $request): UserResource
    {
        $request->merge(['phone' => Phone::international($request->input('phone'))]);
        $data = $request->validate(['phone' => Phone::rules($request->user())], Phone::MESSAGES);
        $request->user()->forceFill(['phone' => $data['phone']])->save();

        return new UserResource($request->user());
    }

    public function acceptTerms(Request $request): UserResource
    {
        $data = $request->validate([
            'terms_version' => ['required', Rule::in([config('membership.terms_version')])],
        ], ['terms_version.in' => 'The Terms have changed. Update ScanDoc to read the new ones.']);
        $request->user()->acceptTerms($data['terms_version'])->save();

        return new UserResource($request->user());
    }
}
