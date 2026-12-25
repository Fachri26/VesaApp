<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\Conflicts\ConflictAlreadyResolvedException;
use App\Http\Controllers\Controller;
use App\Models\ConflictCase;
use App\Services\Conflicts\ConflictCaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class ConflictController extends Controller
{
    public function __construct(
        private readonly ConflictCaseService $conflicts,
    ) {}

    public function resolve(Request $request, ConflictCase $conflictCase): RedirectResponse
    {
        Gate::authorize('resolve', $conflictCase);

        $validated = $request->validate([
            'option' => ['required', 'string', 'max:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $this->conflicts->resolve(
                (int) $conflictCase->id,
                $validated['option'],
                $request->user(),
                $validated['note'] ?? null,
            );
        } catch (ConflictAlreadyResolvedException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withErrors(['option' => $exception->getMessage()])
                ->withInput();
        }

        return back()->with('status', 'Kasus bentrok diselesaikan.');
    }
}
