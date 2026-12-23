<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\Branch;
use App\Models\MoneyAccount;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Keeps the ledger of the money accounts: every taka that comes in or goes out is one entry,
 * so each account's balance is always its opening balance plus its entries.
 *
 * Money taken at the till or on a repair goes to an account picked from how it was paid
 * (cash to the branch's cash drawer, card and transfers to the bank, bKash/Nagad to mobile
 * banking). A company that has not set its accounts up yet gets them created on first use.
 */
class AccountBook
{
    /** Payment method => the kind of account that money lands in. */
    private const METHOD_ACCOUNT_TYPES = [
        'cash' => 'cash',
        'other' => 'cash',
        'card' => 'bank',
        'bank_transfer' => 'bank',
        'cheque' => 'bank',
        'mobile_banking' => 'mobile_banking',
    ];

    /**
     * Post a customer payment into its account, choosing the account from the method when none was picked.
     */
    public function recordPayment(Payment $payment, ?string $description = null): AccountEntry
    {
        $account = $payment->money_account_id !== null
            ? $this->account($payment->company_id, $payment->money_account_id)
            : $this->defaultAccount($payment->company_id, $payment->branch_id, $payment->method);

        if ($payment->money_account_id !== $account->id) {
            $payment->forceFill(['money_account_id' => $account->id])->save();
        }

        return $this->post($account, 'customer_payment', $payment->amount, $payment->paid_at->toDateString(), $description ?? 'Payment received', $payment, $payment->branch_id);
    }

    /**
     * Add one entry: a positive amount is money in, a negative one money out.
     */
    public function post(MoneyAccount $account, string $type, float $amount, string $date, string $description, ?Model $source = null, ?int $branchId = null): AccountEntry
    {
        return AccountEntry::query()->create([
            'company_id' => $account->company_id,
            'money_account_id' => $account->id,
            'branch_id' => $branchId ?? $account->branch_id,
            'entry_date' => $date,
            'type' => $type,
            'amount' => round($amount, 2),
            'source_type' => $source?->getMorphClass(),
            'source_id' => $source?->getKey(),
            'description' => mb_substr($description, 0, 255),
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Take back the entries a record made, e.g. when an expense is changed or deleted.
     */
    public function remove(Model $source): void
    {
        AccountEntry::query()->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())->delete();
    }

    /**
     * An active account of the company, or a validation error naming the field.
     */
    public function account(int $companyId, int $accountId, string $field = 'money_account_id'): MoneyAccount
    {
        $account = MoneyAccount::query()->where('company_id', $companyId)->whereKey($accountId)->first();

        if ($account === null || ! $account->is_active) {
            throw ValidationException::withMessages([$field => 'Choose an active account.']);
        }

        return $account;
    }

    /**
     * Where money paid this way at this branch goes: the branch's own cash drawer for cash,
     * otherwise the company's first account of the right kind, created if there is none yet.
     */
    public function defaultAccount(int $companyId, int $branchId, string $method): MoneyAccount
    {
        $type = self::METHOD_ACCOUNT_TYPES[$method] ?? 'cash';

        $accounts = MoneyAccount::query()->where('company_id', $companyId)->where('type', $type)->where('is_active', true)->orderBy('id');

        $account = $type === 'cash'
            ? ((clone $accounts)->where('branch_id', $branchId)->first() ?? (clone $accounts)->whereNull('branch_id')->first())
            : $accounts->first();

        return $account ?? $this->createDefault($companyId, $branchId, $type);
    }

    private function createDefault(int $companyId, int $branchId, string $type): MoneyAccount
    {
        $name = match ($type) {
            'cash' => 'Cash - '.(Branch::query()->whereKey($branchId)->value('name') ?? 'Branch'),
            'bank' => 'Bank',
            default => 'Mobile banking',
        };

        return MoneyAccount::query()->firstOrCreate(
            ['company_id' => $companyId, 'name' => $name],
            ['branch_id' => $type === 'cash' ? $branchId : null, 'type' => $type],
        );
    }
}
