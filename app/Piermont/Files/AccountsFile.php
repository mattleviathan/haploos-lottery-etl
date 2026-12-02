<?php

namespace App\Piermont\Files;

use App\Piermont\Customers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cardholders' wallet accounts, from the most recent Ericsson balance report
 * each account appears in.
 */
class AccountsFile extends EventFile
{
    public function __construct(private Customers $customers) {}

    public function type(): string
    {
        return 'accounts';
    }

    public function eventTypes(): array
    {
        return ['bank_account_created', 'bank_account_updated'];
    }

    public function columns(): array
    {
        return [
            'event_type', 'event_status', 'event_lifecycle_id', 'external_event_id', 'timestamp',
            'external_account_id', 'external_entity_id', 'account_number', 'entities.0.external_entity_id',
            'entities.0.account_holder_type', 'entities.0.entity_token', 'opening_date', 'status',
            'status_detail', 'status_fraud', 'account_balance', 'account_class', 'account_name',
            'routing_number', 'maturity_date', 'closing_date', 'cif_number', 'card_network', 'country_code',
            'currency', 'product_code', 'product_name', 'credit_limit', 'device.external_device_id',
            'device.ip_address_v4', 'device.ip_address_v6',
        ];
    }

    public function records(): array
    {
        $firstSeen = DB::table('account_balances')
            ->selectRaw('account_id, min(reported_at) as first_reported_at, max(reported_at) as last_reported_at')
            ->groupBy('account_id')
            ->get()
            ->keyBy('account_id');

        $latest = DB::table('account_balances as b')
            ->joinSub(
                DB::table('account_balances')->selectRaw('account_id, max(reported_at) as reported_at')->groupBy('account_id'),
                'latest',
                fn ($join) => $join->on('latest.account_id', '=', 'b.account_id')->on('latest.reported_at', '=', 'b.reported_at'),
            )
            ->orderBy('b.account_id')
            ->get('b.*');

        $records = [];

        foreach ($latest as $account) {
            if (! $this->customers->has($account->account_holder_id)) {
                continue;
            }

            $opened = $this->customers->openedOn($account->account_holder_id);

            if (! $opened) {
                // Best available: the first balance report the account was in.
                $opened = Carbon::parse($firstSeen[$account->account_id]->first_reported_at)->toDateString();
                $this->warn('Accounts with no lottery user, using the first balance report as opening date');
            }

            $status = strtoupper((string) $account->account_status);

            $records[$account->account_id] = [
                'timestamp' => $this->ericssonTime($account->reported_at),
                'external_account_id' => $account->account_id,
                'external_entity_id' => $account->account_holder_id,
                'account_number' => $account->account_id,
                'entities.0.external_entity_id' => $account->account_holder_id,
                'entities.0.account_holder_type' => config('piermont.account.account_holder_type'),
                'opening_date' => $opened,
                'status' => config("piermont.account_statuses.{$status}"),
                'status_detail' => $account->account_status,
                'account_balance' => $this->cents($account->balance),
                'account_class' => config('piermont.account.account_class'),
                'account_name' => $account->account_type,
                'country_code' => config('piermont.account.country_code'),
                'currency' => $account->currency,
                'product_name' => $account->profile,
            ];
        }

        return $records;
    }
}
