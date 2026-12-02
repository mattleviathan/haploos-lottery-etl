<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per file received from Ericsson. A re-sent file with the
        // same name but different content gets its own row.
        Schema::create('inbound_files', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->boolean('encrypted');
            $table->string('status', 20)->index();
            $table->string('parser')->nullable();
            $table->string('archived_path');
            $table->unsignedInteger('rows_total')->nullable();
            $table->unsignedInteger('rows_loaded')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('file_modified_at');
            $table->dateTime('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['filename', 'sha256']);
        });

        // One row per file generated for Piermont Bank.
        Schema::create('outbound_files', function (Blueprint $table) {
            $table->id();
            $table->string('filename');
            $table->date('business_date')->index();
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('rows_total');
            $table->string('archived_path');
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_files');
        Schema::dropIfExists('inbound_files');
    }
};
