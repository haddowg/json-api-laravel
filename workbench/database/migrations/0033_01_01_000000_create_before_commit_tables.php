<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The schema behind the before-commit conformance suite: ledgers, their entries, notes, and
 * the loose rows a persister writes without a transaction.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('bc_ledgers', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('bc_entries', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('kind');
            $table->unsignedInteger('bc_ledger_id')->nullable();
        });

        Schema::create('bc_notes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body');
        });

        Schema::create('bc_loose', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bc_loose');
        Schema::dropIfExists('bc_notes');
        Schema::dropIfExists('bc_entries');
        Schema::dropIfExists('bc_ledgers');
    }
};
