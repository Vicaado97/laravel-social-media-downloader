<?php

namespace App\Http\Controllers;

use App\Models\ProfileSetting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ProfileSettingsController
{
    public function edit(Request $request)
    {
        return view('profiles', ['email' => $request->attributes->get('operator')->email, 'config' => ProfileSetting::findOrFail(1)]);
    }

    public function save(Request $request)
    {
        abort_unless($request->isJson() && $request->expectsJson(), 415);
        $key = $request->json('provider_key');
        $request->json()->remove('provider_key');
        $fields = $request->validate(['page_limit' => 'required|integer|min:1|max:100',
            'daily_budget' => 'required|integer|min:1|max:10000', 'web' => 'required|boolean', 'api' => 'required|boolean', 'telegram' => 'required|boolean',
            'remove' => 'sometimes|boolean']);
        $config = ProfileSetting::findOrFail(1);
        if ($request->boolean('remove')) {
            $config->provider_key = null;
            $fields['web'] = $fields['api'] = $fields['telegram'] = false;
        } elseif ($key !== null && $key !== '') {
            if (! is_string($key) || ! preg_match('/^[!-~]{8,256}$/D', $key)) {
                throw ValidationException::withMessages(['provider_key' => ['Enter a valid provider key.']]);
            }
            $config->provider_key = $key;
        }
        if (($fields['web'] || $fields['telegram'] || $fields['api']) && ! $config->provider_key) {
            throw ValidationException::withMessages(['provider_key' => ['Add a Scrape Creators key before enabling profile downloads.']]);
        }
        unset($fields['remove']);
        $config->fill($fields)->saveOrFail();

        return response()->json(['ok' => true]);
    }
}
