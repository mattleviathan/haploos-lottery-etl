<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Layouts follow Ericsson's "System Reports, Ericsson Wallet Platform"
 * interwork description (25/155 19-CSH 109 698/4 Uen PAA4, an excerpt marked
 * preliminary) checked against the files actually received. Datetimes are
 * stored exactly as sent: the document does not state a timezone.
 */
return new class extends Migration
{
    public function up(): void
    {
        // accountholderdata-*.csv.pgp: a daily full snapshot, upserted so the
        // table holds the latest known state of each account holder.
        Schema::create('account_holders', function (Blueprint $table) {
            $table->id();
            $table->string('identity_type', 20);
            // The account holder id (matches accountHolderId / FromID / ToID
            // in the other files) or, for service accounts, a username.
            $table->string('identity', 100);
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('id_document_type', 20)->nullable();
            $table->date('id_document_issued_on')->nullable();
            $table->date('id_document_expires_on')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('country_of_birth', 100)->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('address_line3')->nullable();
            $table->string('address_line4')->nullable();
            $table->string('address_line5')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('profession')->nullable();
            $table->string('status', 30);
            $table->string('profile', 100);
            $table->string('nationality', 100)->nullable();
            $table->string('country_of_residence', 100)->nullable();
            $table->dateTime('source_as_of');
            $table->foreignId('inbound_file_id')->constrained();
            $table->timestamps();

            $table->unique(['identity_type', 'identity']);
        });

        // transaction_<from>_<to>.csv: one row per wallet transaction.
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_id', 40)->unique();
            $table->string('financial_transaction_id', 40)->nullable()->index();
            $table->string('external_transaction_id', 100)->nullable()->index();
            $table->string('version', 10)->nullable();
            $table->dateTime('transacted_at')->index();
            $table->string('initiating_user', 100)->nullable();
            $table->string('real_user', 100)->nullable();

            foreach (['from', 'to'] as $side) {
                $table->string("{$side}_id", 40)->nullable()->index();
                $table->string("{$side}_msisdn", 30)->nullable();
                $table->string("{$side}_username", 100)->nullable();
                $table->string("{$side}_identification_type", 20)->nullable();
                $table->string("{$side}_profile", 100)->nullable();
                $table->string("{$side}_account", 100)->nullable();
                $table->decimal("{$side}_fee", 18, 4)->nullable();
                $table->decimal("{$side}_loyalty_reward", 18, 4)->nullable();
                $table->decimal("{$side}_loyalty_fee", 18, 4)->nullable();
                $table->string("{$side}_bank_domain", 20)->nullable();
            }

            $table->string('transfer_type', 50);
            $table->decimal('amount', 18, 4);
            $table->string('currency', 10);
            $table->string('status', 30);
            $table->string('context')->nullable();
            $table->string('provider_category', 100)->nullable();
            $table->text('transaction_text')->nullable();
            $table->text('comment')->nullable();
            // End of the reporting window of the file this row came from.
            $table->dateTime('source_as_of');
            $table->foreignId('inbound_file_id')->constrained();
            $table->timestamps();
        });

        // settlement-*.csv: one row per bank transfer.
        Schema::create('settlements', function (Blueprint $table) {
            $table->id();
            $table->string('bank_transaction_id', 64)->unique();
            $table->string('financial_transaction_id', 40)->nullable()->index();
            $table->dateTime('window_start');
            $table->dateTime('window_end');
            $table->string('transfer_type', 50)->nullable();
            $table->string('bank_code', 40)->nullable();
            $table->string('bank_account_number', 64)->nullable();
            $table->string('receiver_first_name')->nullable();
            $table->string('receiver_surname')->nullable();
            $table->string('receiver_msisdn', 30)->nullable();
            $table->decimal('amount', 18, 4);
            $table->string('currency', 10);
            $table->dateTime('transaction_started_at')->nullable();
            $table->dateTime('committed_at')->nullable();
            $table->boolean('manually_finished')->nullable();
            $table->string('manual_commit_user_id', 100)->nullable();
            $table->foreignId('inbound_file_id')->constrained();
            $table->timestamps();
        });

        // user-account-balances-*.csv: a daily full snapshot, kept as history
        // (one row per account per report).
        Schema::create('account_balances', function (Blueprint $table) {
            $table->id();
            $table->dateTime('reported_at');
            $table->string('account_id', 40);
            $table->string('account_holder_id', 40)->nullable()->index();
            $table->string('msisdn', 30)->nullable();
            $table->string('profile', 100)->nullable();
            $table->string('account_type', 100)->nullable();
            $table->string('account_status', 30)->nullable();
            $table->decimal('balance', 18, 4);
            $table->string('currency', 10);
            $table->string('bank_domain', 20)->nullable();
            $table->dateTime('last_activity_at')->nullable();
            $table->foreignId('inbound_file_id')->constrained();
            $table->timestamps();

            $table->unique(['reported_at', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_balances');
        Schema::dropIfExists('settlements');
        Schema::dropIfExists('wallet_transactions');
        Schema::dropIfExists('account_holders');
    }
};
