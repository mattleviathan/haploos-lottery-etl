<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What Piermont has already been sent, so each day's files carry
        // only new and changed records. One row per record per file type.
        Schema::create('outbound_records', function (Blueprint $table) {
            $table->id();
            $table->string('file_type', 20);
            $table->string('external_id', 100);
            // Hash of the record as last sent, ignoring event_type and timestamp.
            $table->char('content_hash', 64);
            $table->foreignId('outbound_file_id')->constrained();
            $table->timestamps();

            $table->unique(['file_type', 'external_id']);
        });

        Schema::table('outbound_files', function (Blueprint $table) {
            $table->string('file_type', 20)->nullable()->after('filename');
        });
    }

    public function down(): void
    {
        Schema::table('outbound_files', function (Blueprint $table) {
            $table->dropColumn('file_type');
        });

        Schema::dropIfExists('outbound_records');
    }
};
