<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('invoice')->unique();
            $table->json('payload')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('inbox', function (Blueprint $table): void {
            $table->string('event_id')->primary();
            $table->timestamp('done_at')->nullable();
        });
    }
};
