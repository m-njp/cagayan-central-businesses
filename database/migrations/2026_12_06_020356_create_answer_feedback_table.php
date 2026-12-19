<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Ask Kita's Helpful / Not Helpful log (plan 26-12-06-ask-kita). Read by Admins only; no network address is stored (P16).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('answer_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('question', 300);
            $table->text('answer');
            $table->enum('status', ['answered', 'not_found']);
            $table->boolean('helpful');
            $table->string('note', 300)->nullable();
            // The anonymous browser hash wishes use (D21), so one browser's repeated votes can be told apart.
            $table->string('visitor_hash', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['helpful', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('answer_feedback');
    }
};
