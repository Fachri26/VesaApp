<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Services\Business\AssetStore;
use App\Services\Business\BusinessProfileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class BusinessAssetController extends Controller
{
    /**
     * @var list<string>
     */
    private const ASSETS = ['logo', 'stamp', 'signature'];

    public function __construct(
        private readonly BusinessProfileService $profiles,
        private readonly AssetStore $assets,
    ) {}

    public function show(Request $request, string $asset): SymfonyResponse
    {
        Gate::authorize('view', BusinessProfile::class);

        if (! in_array($asset, self::ASSETS, true)) {
            abort(404);
        }

        $profile = $this->profiles->profile();
        $path = $profile->getAttribute(AssetStore::pathField($asset));

        if (! is_string($path) || $path === '' || ! $this->assets->disk()->exists($path)) {
            abort(404);
        }

        $contents = $this->assets->disk()->get($path);

        if ($contents === null) {
            abort(404);
        }

        return response($contents, 200, [
            'Content-Type' => $this->assets->mimeFor($path),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'inline',
        ]);
    }
}
