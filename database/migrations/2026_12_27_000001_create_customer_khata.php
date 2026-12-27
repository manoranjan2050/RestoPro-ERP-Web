<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Customer khata (udhaar): credit given, money received back, and a private statement link per customer. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_entries', function (Blueprint $t) {
            $t->id();
            // restrict: a customer with khata history can't be deleted (their money is part of the day's sales)
            $t->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $t->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete(); // credit that came from a bill
            $t->string('type', 10);                          // credit (you gave) | payment (you got)
            $t->decimal('amount', 12, 2);
            $t->date('date')->index();
            $t->date('due_date')->nullable();                // credit only
            $t->string('mode', 10)->nullable();              // payment only: cash | upi | card | online
            $t->boolean('in_sales')->default(false);         // payment counted in that day's Cash Collection
            $t->string('note', 255)->nullable();
            $t->string('photo_path')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['customer_id', 'date']);
        });

        Schema::table('customers', function (Blueprint $t) {
            $t->string('share_token', 64)->nullable()->unique();
            $t->string('share_pin')->nullable();             // hashed 4-digit PIN
            $t->boolean('share_enabled')->default(true);
            $t->dateTime('reminded_at')->nullable();
        });

        // Part of a completed bill that was put on the customer's khata. total = paid + credit.
        Schema::table('orders', fn (Blueprint $t) => $t->decimal('credit', 12, 2)->default(0));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('credit'));
        Schema::table('customers', function (Blueprint $t) {
            $t->dropUnique(['share_token']);
            $t->dropColumn(['share_token', 'share_pin', 'share_enabled', 'reminded_at']);
        });
        Schema::dropIfExists('customer_entries');
    }
};
