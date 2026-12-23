<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountEntry;
use App\Models\MoneyAccount;
use App\Services\AccountBook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cash drawers, bank accounts and mobile banking wallets, with their balances and statements.
 */
class MoneyAccountController extends Controller
{
    public function __construct(private AccountBook $book) {}

    public function index(): JsonResponse
    {
        $this->requireInventoryManager();

        $accounts = $this->accounts()
            ->with('branch:id,name')
            ->withSum('entries as entries_total', 'amount')
            ->orderByDesc('is_active')
            ->orderByRaw("CASE type WHEN 'cash' THEN 0 WHEN 'bank' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get()
            ->map(fn (MoneyAccount $account): array => [
                ...$account->only(['id', 'name', 'type', 'account_number', 'branch_id', 'opening_balance', 'is_active']),
                'branch' => $account->branch?->only(['id', 'name']),
                'balance' => round($account->opening_balance + (float) $account->entries_total, 2),
            ]);

        return response()->json([
            'accounts' => $accounts,
            'total' => round($accounts->where('is_active', true)->sum('balance'), 2),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $account = MoneyAccount::query()->create([...$this->validated($request), 'company_id' => $this->companyId()]);

        return response()->json($account, 201);
    }

    public function update(Request $request, MoneyAccount $moneyAccount): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureVisible($moneyAccount);

        $moneyAccount->update($this->validated($request, $moneyAccount));

        return response()->json($moneyAccount);
    }

    /**
     * The account's statement: its entries newest first, each with the balance after it.
     */
    public function entries(Request $request, MoneyAccount $moneyAccount): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureVisible($moneyAccount);
        $request->validate(['date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from']]);

        $running = AccountEntry::query()
            ->where('money_account_id', $moneyAccount->id)
            ->select('account_entries.*')
            ->selectRaw('? + SUM(amount) OVER (ORDER BY entry_date, id) AS balance_after', [$moneyAccount->opening_balance]);

        $page = DB::query()->fromSub($running, 'entries')
            ->leftJoin('users', 'users.id', '=', 'entries.created_by')
            ->when($request->filled('date_from'), fn ($query) => $query->where('entry_date', '>=', $request->date('date_from')->toDateString()))
            ->when($request->filled('date_to'), fn ($query) => $query->where('entry_date', '<=', $request->date('date_to')->toDateString()))
            ->orderByDesc('entry_date')
            ->orderByDesc('entries.id')
            ->select(['entries.id', 'entry_date', 'type', 'amount', 'description', 'source_type', 'source_id', 'balance_after', 'users.name as created_by_name'])
            ->paginate($this->perPage($request, 25));

        $page->getCollection()->transform(fn (object $entry): array => [
            ...(array) $entry,
            'entry_date' => substr((string) $entry->entry_date, 0, 10),
            'amount' => (float) $entry->amount,
            'balance_after' => round((float) $entry->balance_after, 2),
        ]);

        return response()->json([
            'account' => [...$moneyAccount->only(['id', 'name', 'type', 'opening_balance']), 'balance' => $moneyAccount->balance()],
            'entries' => $page,
        ]);
    }

    /**
     * Money put in or taken out by hand: the owner adding capital, drawings, a loan, a correction.
     */
    public function adjust(Request $request, MoneyAccount $moneyAccount): JsonResponse
    {
        $this->requireInventoryManager();
        $this->ensureVisible($moneyAccount);

        $data = $request->validate([
            'direction' => ['required', Rule::in(['in', 'out'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:255'],
        ]);

        $account = $this->book->account($this->companyId(), $moneyAccount->id);
        $amount = (float) $data['amount'];
        $this->ensureCovers($account, $data['direction'] === 'out' ? $amount : 0);

        $entry = $this->book->post(
            $account,
            $data['direction'] === 'in' ? 'deposit' : 'withdrawal',
            $data['direction'] === 'in' ? $amount : -$amount,
            $data['date'],
            $data['description'],
        );

        return response()->json($entry, 201);
    }

    /**
     * Move money between two accounts, e.g. banking the day's cash.
     */
    public function transfer(Request $request): JsonResponse
    {
        $this->requireInventoryManager();

        $data = $request->validate([
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer', 'different:from_account_id'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['to_account_id.different' => 'Choose two different accounts.']);

        $from = $this->book->account($this->companyId(), (int) $data['from_account_id'], 'from_account_id');
        $to = $this->book->account($this->companyId(), (int) $data['to_account_id'], 'to_account_id');
        $this->ensureVisible($from);
        $this->ensureVisible($to);
        $amount = (float) $data['amount'];
        $note = filled($data['note'] ?? null) ? " - {$data['note']}" : '';

        DB::transaction(function () use ($from, $to, $amount, $data, $note): void {
            $this->ensureCovers($from, $amount);
            $this->book->post($from, 'transfer', -$amount, $data['date'], "Transfer to {$to->name}{$note}");
            $this->book->post($to, 'transfer', $amount, $data['date'], "Transfer from {$from->name}{$note}");
        });

        return response()->json(['message' => 'Transfer saved.'], 201);
    }

    /**
     * @return Builder<MoneyAccount>
     */
    private function accounts(): Builder
    {
        return MoneyAccount::query()
            ->where('company_id', $this->companyId())
            ->where(fn (Builder $query) => $query->whereNull('branch_id')->orWhereIn('branch_id', $this->context()->accessibleBranchIds));
    }

    private function ensureVisible(MoneyAccount $account): void
    {
        abort_unless($this->accounts()->whereKey($account->id)->exists(), 404);
    }

    /**
     * Cash and wallets cannot go below zero; a bank account may (an overdraft).
     */
    private function ensureCovers(MoneyAccount $account, float $amount): void
    {
        if ($amount > 0 && $account->type !== 'bank' && $account->balance() < $amount) {
            throw ValidationException::withMessages(['amount' => sprintf('%s only has %s.', $account->name, number_format($account->balance(), 2))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?MoneyAccount $account = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('money_accounts')->where('company_id', $this->companyId())->ignore($account?->id)],
            'type' => ['required', Rule::in(MoneyAccount::TYPES)],
            'branch_id' => ['nullable', 'integer'],
            'account_number' => ['nullable', 'string', 'max:64'],
            'opening_balance' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'is_active' => ['boolean'],
        ], ['name.unique' => 'Another account already has this name.']);

        if (isset($data['branch_id'])) {
            $this->context()->writableBranchId((int) $data['branch_id']);
        }

        return [...$data, 'opening_balance' => (float) ($data['opening_balance'] ?? 0)];
    }
}
