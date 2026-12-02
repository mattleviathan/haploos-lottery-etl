<?php

namespace App\Piermont\Files;

use App\Piermont\Customers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Wallet movements, one record per cardholder side.
 *
 * An Ericsson transaction moves money from one account to another. Alloy
 * wants each record from one customer's point of view, so a transaction
 * becomes a negative record for a cardholder it leaves and a positive one
 * for a cardholder it reaches. The record id is the Ericsson TransactionID,
 * with "-from"/"-to" appended only when both sides are cardholders. A fee
 * charged to a cardholder is a further record with "-fee" appended.
 *
 * Movements between two of our own service accounts involve no cardholder
 * and are not sent.
 */
class TransactionsFile extends EventFile
{
    public function __construct(private Customers $customers) {}

    public function type(): string
    {
        return 'transactions';
    }

    public function eventTypes(): array
    {
        return ['transaction', 'transaction'];
    }

    public function columns(): array
    {
        return [
            'event_type', 'event_status', 'event_lifecycle_id', 'external_event_id', 'timestamp',
            'external_transaction_id', 'amount', 'currency', 'external_entity_id', 'external_account_id',
            'process_method', 'category', 'description', 'type_code', 'type_description', 'is_approved',
            'is_reversal', 'is_triggered_by_user', 'interaction_point', 'return_code', 'return_code_reason',
            'status', 'status_detail', 'response_code', 'iso_message', 'entry_mode', 'transaction_settled_at',
            'counterparty.external_counterparty_id', 'counterparty.name_first', 'counterparty.name_last',
            'counterparty.routing_number', 'counterparty.account_number', 'counterparty.type',
            'counterparty.account_name', 'counterparty.address_line_1', 'counterparty.address_line_2',
            'counterparty.address_city', 'counterparty.address_state', 'counterparty.address_postal_code',
            'counterparty.address_country_code', 'counterparty.country_code', 'counterparty.card_network',
            'counterparty.merchant_category_code', 'counterparty.name_on_card', 'counterparty.avs',
            'counterparty.description', 'counterparty.currency',
        ];
    }

    public function records(): array
    {
        $records = [];

        foreach (DB::table('wallet_transactions')->orderBy('transacted_at')->orderBy('id')->cursor() as $t) {
            $sides = array_filter([
                'from' => $this->customers->has($t->from_id),
                'to' => $this->customers->has($t->to_id),
            ]);

            if (! $sides) {
                $this->warn('Transactions between service accounts only (not sent)');

                continue;
            }

            foreach (array_keys($sides) as $side) {
                $id = $t->transaction_id.(count($sides) === 2 ? "-{$side}" : '');
                $cents = $this->cents($t->amount) * ($side === 'from' ? -1 : 1);
                $map = config("piermont.transfer_types.{$t->transfer_type}") ?? config('piermont.transfer_types.default');

                if ($cents !== 0) {
                    [$method, $category] = $cents > 0 ? $map['in'] : $map['out'];

                    $records[$id] = $this->record($t, $side, $id, $cents, [
                        'process_method' => $method,
                        'category' => $category,
                        'description' => $t->comment ?? $t->transaction_text ?? Str::headline(strtolower($t->transfer_type)),
                        'type_code' => $t->transfer_type,
                        'type_description' => Str::headline(strtolower($t->transfer_type)),
                        'is_reversal' => empty($map['reversal']) ? 0 : 1,
                    ]);
                } else {
                    $this->warn('Transactions with a zero amount (not sent; Alloy requires non-zero)');
                }

                $fee = $this->cents($t->{"{$side}_fee"} ?? '0');

                if ($fee !== 0) {
                    $records["{$id}-fee"] = $this->record($t, $side, "{$id}-fee", -$fee, [
                        'process_method' => config('piermont.fee.process_method'),
                        'category' => config('piermont.fee.category'),
                        'description' => "Fee for transaction {$t->transaction_id}",
                        'type_code' => "{$t->transfer_type}_FEE",
                        'type_description' => Str::headline(strtolower($t->transfer_type)).' Fee',
                        'is_reversal' => 0,
                    ]);
                }
            }
        }

        return $records;
    }

    private function record(object $t, string $side, string $id, int $cents, array $classification): array
    {
        $counterparty = config('piermont.counterparty');
        $status = config("piermont.transaction_statuses.{$t->status}");

        if (! $status) {
            $this->warn('Transactions with a status that has no Alloy equivalent (sent with a blank status)');
        }

        return [
            'timestamp' => $this->ericssonTime($t->transacted_at),
            'external_transaction_id' => $id,
            'amount' => $cents,
            'currency' => $t->currency,
            'external_entity_id' => $t->{"{$side}_id"},
            'external_account_id' => $this->accountId($t->{"{$side}_account"}),
            ...$classification,
            'status' => $status,
            'status_detail' => $t->status,
            'counterparty.external_counterparty_id' => $counterparty['external_counterparty_id'],
            'counterparty.type' => $counterparty['type'],
            'counterparty.account_name' => $counterparty['account_name'],
            'counterparty.address_country_code' => $counterparty['country_code'],
            'counterparty.country_code' => $counterparty['country_code'],
        ];
    }

    /** Ericsson names accounts as "FRI:<account id>/MM"; Alloy gets the bare id used in the accounts file. */
    private function accountId(?string $account): ?string
    {
        return preg_match('/^FRI:(\d+)\//', (string) $account, $m) ? $m[1] : $account;
    }
}
