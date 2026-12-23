<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('stripe_id')->unique();
            $table->unsignedInteger('balance')->default(0);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->string('stripe_invoice')->unique();
            $table->string('stripe_payment_intent')->unique();
            $table->string('status')->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('order_id')->constrained();
            $table->unsignedInteger('amount');
            $table->timestamps();
        });

        Schema::create('processed_events', function (Blueprint $table): void {
            $table->id();
            $table->string('stripe_id')->index();
            $table->timestamps();
        });

        Schema::create('webhook_calls', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('url', 512);
            $table->json('headers')->nullable();
            $table->json('payload')->nullable();
            $table->text('exception')->nullable();
            $table->timestamps();
        });
    }
};
