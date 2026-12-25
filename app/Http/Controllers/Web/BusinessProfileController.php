<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateBusinessProfileRequest;
use App\Models\BusinessProfile;
use App\Services\Business\BusinessProfileService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class BusinessProfileController extends Controller
{
    /**
     * @var list<string>
     */
    private const ASSETS = ['logo', 'stamp', 'signature'];

    public function __construct(
        private readonly BusinessProfileService $profiles,
    ) {}

    public function edit(): RedirectResponse
    {
        Gate::authorize('view', BusinessProfile::class);

        return redirect()->to(route('settings.index').'#profil');
    }

    public function update(UpdateBusinessProfileRequest $request): RedirectResponse
    {
        Gate::authorize('update', BusinessProfile::class);

        $validated = $request->validated();
        $this->profiles->update($validated, (string) $request->user()->email);

        return redirect()
            ->to(route('settings.index').'#profil')
            ->with('status', 'Profil usaha disimpan.');
    }

    public function updateAsset(Request $request, string $asset): RedirectResponse
    {
        Gate::authorize('updateAsset', BusinessProfile::class);

        if (! in_array($asset, self::ASSETS, true)) {
            abort(404);
        }

        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages([
                $asset => 'Pilih berkas gambar terlebih dahulu.',
            ]);
        }

        $this->profiles->updateAsset($asset, $file, (string) $request->user()->email);

        return redirect()
            ->to(route('settings.index').'#profil')
            ->with('status', "Aset {$asset} diperbarui.");
    }

    public function deleteAsset(Request $request, string $asset): RedirectResponse
    {
        Gate::authorize('deleteAsset', BusinessProfile::class);

        if (! in_array($asset, self::ASSETS, true)) {
            abort(404);
        }

        $this->profiles->deleteAsset($asset, (string) $request->user()->email);

        return redirect()
            ->to(route('settings.index').'#profil')
            ->with('status', "Aset {$asset} dihapus.");
    }
}
