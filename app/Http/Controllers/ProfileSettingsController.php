<?php

namespace App\Http\Controllers;

use App\Models\ProfileSetting;
use Illuminate\Http\Request;

final class ProfileSettingsController
{
    public function edit(Request $request)
    {
        return view('profiles', ['email' => $request->attributes->get('operator')->email, 'config' => ProfileSetting::findOrFail(1)]);
    }

    public function save(Request $request)
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $fields = $request->validate(['page_limit' => 'required|integer|min:1|max:100',
            'daily_budget' => 'required|integer|min:1|max:10000', 'web' => 'required|boolean', 'api' => 'required|boolean', 'telegram' => 'required|boolean',
        ]);
        ProfileSetting::findOrFail(1)->fill($fields)->saveOrFail();

        return response()->json(['ok' => true]);
    }
}
