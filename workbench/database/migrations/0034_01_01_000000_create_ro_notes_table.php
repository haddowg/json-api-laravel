<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The schema behind the read-only relationship conformance suite: notes with a partner and a
 * parent.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('ro_notes', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->string('author')->default('system');
            $table->unsignedInteger('partner_id')->nullable();
            $table->unsignedInteger('parent_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ro_notes');
    }
};
