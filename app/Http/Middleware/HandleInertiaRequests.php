<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\FeatureFlags;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user() ? [
                    'id' => $request->user()->id,
                    'name' => $request->user()->name,
                    'email' => $request->user()->email,
                    'avatar' => $request->user()->avatar,
                    'is_admin' => $request->user()->is_admin ?? false,
                ] : null,
            ],
            'flash' => [
                'message' => fn () => $request->session()->get('message') ?? $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'features' => fn (): array => FeatureFlags::forFrontend($request->user()),
            'ziggy' => fn (): ?array => $request->inertia() ? null : [
                ...(new Ziggy)->toArray(),
                'location' => $request->url(),
            ],
        ];
    }
}
