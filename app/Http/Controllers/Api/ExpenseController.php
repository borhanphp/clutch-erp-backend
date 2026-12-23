<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\AccountBook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Running costs of the business: each expense is paid from a money account, which goes down by the same amount.
 */
class ExpenseController extends Controller
{
    public function __construct(private AccountBook $book) {}

    public function index(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from']]);

        $query = Expense::query()
            ->where('expenses.company_id', $this->companyId())
            ->whereIn('expenses.branch_id', $this->context()->branchIds)
            ->when($request->filled('category_id'), fn (Builder $q) => $q->where('expenses.expense_category_id', $request->integer('category_id')))
            ->when($request->filled('account_id'), fn (Builder $q) => $q->where('expenses.money_account_id', $request->integer('account_id')))
            ->when($request->filled('date_from'), fn (Builder $q) => $q->where('expenses.spent_on', '>=', $request->date('date_from')->toDateString()))
            ->when($request->filled('date_to'), fn (Builder $q) => $q->where('expenses.spent_on', '<=', $request->date('date_to')->toDateString()))
            ->when($request->filled('search'), function (Builder $q) use ($request): void {
                $term = $this->likeTerm((string) $request->string('search'));
                $q->where(fn (Builder $q) => $q->whereRaw('LOWER(payee) LIKE ?', [$term])->orWhereRaw('LOWER(note) LIKE ?', [$term])->orWhereRaw('LOWER(reference) LIKE ?', [$term]));
            });

        $total = (float) (clone $query)->sum('expenses.amount');
        $byCategory = (clone $query)
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->orderByDesc(DB::raw('SUM(expenses.amount)'))
            ->get(['expense_categories.id', 'expense_categories.name', DB::raw('SUM(expenses.amount) as total')])
            ->map(fn ($row): array => ['id' => $row->id, 'name' => $row->name, 'total' => round((float) $row->total, 2)]);

        $page = $query->with(['category:id,name', 'account:id,name,type', 'branch:id,name', 'creator:id,name'])
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->paginate($this->perPage($request, 20));

        return response()->json(['expenses' => $page, 'total' => round($total, 2), 'by_category' => $byCategory]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $expense = DB::transaction(function () use ($request): Expense {
            $expense = Expense::query()->create([...$this->validated($request), 'company_id' => $this->companyId(), 'created_by' => $this->currentUser()->id]);
            $this->post($expense);

            return $expense;
        });

        return response()->json($expense->load(['category:id,name', 'account:id,name,type', 'branch:id,name']), 201);
    }

    public function update(Request $request, Expense $expense): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($expense);

        DB::transaction(function () use ($request, $expense): void {
            $expense->update($this->validated($request));
            $this->book->remove($expense);
            $this->post($expense);
        });

        return response()->json($expense->load(['category:id,name', 'account:id,name,type', 'branch:id,name']));
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureOwned($expense);

        DB::transaction(function () use ($expense): void {
            $this->book->remove($expense);
            $expense->delete();
        });

        return response()->json(['message' => 'Expense deleted.']);
    }

    /**
     * The company's expense categories, starting it off with common ones the first time.
     */
    public function categories(): JsonResponse
    {
        $this->requireInventoryManager();

        $query = ExpenseCategory::query()->where('company_id', $this->companyId());

        if (! (clone $query)->exists()) {
            foreach (ExpenseCategory::DEFAULTS as $name) {
                ExpenseCategory::query()->create(['company_id' => $this->companyId(), 'name' => $name]);
            }
        }

        return response()->json($query->withCount('expenses')->orderBy('name')->get());
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('expense_categories')->where('company_id', $this->companyId())],
        ], ['name.unique' => 'This category already exists.']);

        return response()->json(ExpenseCategory::query()->create([...$data, 'company_id' => $this->companyId()]), 201);
    }

    public function destroyCategory(ExpenseCategory $expenseCategory): JsonResponse
    {
        $this->requireInventoryManager();
        abort_unless($expenseCategory->company_id === $this->companyId(), 404);
        abort_if($expenseCategory->expenses()->exists(), 422, 'This category has expenses, so it cannot be deleted.');

        $expenseCategory->delete();

        return response()->json(['message' => 'Category deleted.']);
    }

    private function post(Expense $expense): void
    {
        $expense->load('category:id,name');
        $description = $expense->category->name.($expense->payee ? " - {$expense->payee}" : '').($expense->note ? ": {$expense->note}" : '');

        $this->book->post($expense->account, 'expense', -$expense->amount, $expense->spent_on->toDateString(), $description, $expense, $expense->branch_id);
    }

    private function ensureOwned(Expense $expense): void
    {
        abort_unless($expense->company_id === $this->companyId() && in_array($expense->branch_id, $this->context()->accessibleBranchIds, true), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'money_account_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'spent_on' => ['required', 'date', 'before_or_equal:today'],
            'payee' => ['nullable', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['expense_category_id.required' => 'Choose a category.', 'money_account_id.required' => 'Choose the account it was paid from.']);

        $this->book->account($companyId, (int) $data['money_account_id']);

        return [...$data, 'branch_id' => $this->context()->writableBranchId(isset($data['branch_id']) ? (int) $data['branch_id'] : null)];
    }
}
