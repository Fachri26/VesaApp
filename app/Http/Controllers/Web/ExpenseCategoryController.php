<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExpenseCategoryRequest;
use App\Http\Requests\UpdateExpenseCategoryRequest;
use App\Models\ExpenseCategory;
use App\Services\Expenses\ExpenseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ExpenseCategoryController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
    ) {}

    public function index(): Response
    {
        Gate::authorize('viewAny', ExpenseCategory::class);

        return Inertia::render('Expenses/Categories', [
            'categories' => $this->expenses->listCategories()
                ->map(fn (ExpenseCategory $category): array => [
                    'id' => (int) $category->id,
                    'name' => $category->name,
                    'is_active' => (bool) $category->is_active,
                    'usage_count' => (int) $category->expenses_count,
                    'created_at' => $category->created_at?->toIso8601String(),
                ])
                ->all(),
        ]);
    }

    public function store(StoreExpenseCategoryRequest $request): RedirectResponse
    {
        $this->expenses->createCategory($request->validated(), $request->user());

        return redirect()
            ->route('expenses.categories.index')
            ->with('status', 'Kategori berhasil ditambahkan.');
    }

    public function update(UpdateExpenseCategoryRequest $request, ExpenseCategory $category): RedirectResponse
    {
        $this->expenses->updateCategory($category, $request->validated(), $request->user());

        return redirect()
            ->route('expenses.categories.index')
            ->with('status', 'Kategori berhasil diperbarui.');
    }
}
