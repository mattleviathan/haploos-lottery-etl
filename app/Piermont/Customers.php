<?php

namespace App\Piermont;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The cardholders reported to Piermont: Ericsson account holders with a
 * cardholder profile, joined to their user record in the lottery database.
 */
class Customers
{
    private ?Collection $holders = null;

    /** @var array<string, object>|null Lottery users keyed by Ericsson account holder id. */
    private ?array $lotteryUsers = null;

    /** @return Collection<string, object> account_holders rows keyed by account holder id. */
    public function holders(): Collection
    {
        return $this->holders ??= DB::table('account_holders')
            ->where('identity_type', 'ID')
            ->orderBy('identity')
            ->get()
            ->filter(fn ($holder) => $this->isPersonProfile($holder->profile))
            ->keyBy('identity');
    }

    public function has(?string $accountHolderId): bool
    {
        return $accountHolderId !== null && $this->holders()->has($accountHolderId);
    }

    /**
     * The lottery app's user for an account holder. The lottery app stores
     * Ericsson's id as "ID:<account holder id>/ID".
     */
    public function lotteryUser(string $accountHolderId): ?object
    {
        if ($this->lotteryUsers === null) {
            if (! config('database.connections.lottery.database')) {
                throw new RuntimeException('The lottery database connection is not configured (LOTTERY_DB_*).');
            }

            $this->lotteryUsers = [];

            $users = DB::connection('lottery')->table('users')
                ->whereNotNull('ericsson_internal_id')
                ->get(['ericsson_internal_id', 'email', 'phone', 'address1', 'address2', 'city', 'state', 'zip', 'agreements_agreed_at', 'created_at']);

            foreach ($users as $user) {
                if (preg_match('/^ID:(\d+)\/ID$/', $user->ericsson_internal_id, $m)) {
                    $this->lotteryUsers[$m[1]] = $user;
                }
            }
        }

        return $this->lotteryUsers[$accountHolderId] ?? null;
    }

    /**
     * ASSUMED: the wallet opens when the cardholder accepts the agreements
     * in the lottery app (falling back to when their user was created).
     * Neither system records the opening itself.
     */
    public function openedOn(string $accountHolderId): ?string
    {
        $user = $this->lotteryUser($accountHolderId);
        $opened = $user?->agreements_agreed_at ?? $user?->created_at;

        return $opened ? Carbon::parse($opened)->toDateString() : null;
    }

    private function isPersonProfile(string $profile): bool
    {
        foreach (config('piermont.person_profiles') as $pattern) {
            if (fnmatch($pattern, $profile)) {
                return true;
            }
        }

        return false;
    }
}
