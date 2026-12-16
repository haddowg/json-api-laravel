<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The schema behind the member-move rule conformance suite: shelves, and books holding five
 * foreign keys to a shelf.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('mr_shelves', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('mr_books', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('shelf_id')->nullable();
            $table->unsignedInteger('borrower_id')->nullable();
            $table->unsignedInteger('featured_on_id')->nullable();
            $table->unsignedInteger('stock_shelf_id')->nullable();
            $table->unsignedInteger('pick_of_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mr_books');
        Schema::dropIfExists('mr_shelves');
    }
};
