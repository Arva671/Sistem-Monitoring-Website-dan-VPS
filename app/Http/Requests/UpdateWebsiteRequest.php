<?php

namespace App\Http\Requests;

use App\Models\Website;

class UpdateWebsiteRequest extends StoreWebsiteRequest
{
    /**
     * Allow keeping the encrypted stored dummy password when editing without re-entering it.
     *
     * @return array<int, string>
     */
    protected function dummyPasswordRules(): array
    {
        $routeWebsite = $this->route('website') ?? $this->route('id');
        $existing = $routeWebsite instanceof Website
            ? $routeWebsite
            : ($routeWebsite ? Website::query()->find($routeWebsite) : null);

        $needsPassword = $this->input('check_category') === 'live_and_system'
            && (! $existing || empty($existing->dummy_password));

        return [
            $needsPassword ? 'required' : 'nullable',
            'string',
            'max:255',
        ];
    }
}
