<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_entities', function (Blueprint $table) {
            $table->id();

            $table->string('no_ticket');
            $table->string('entity_type');
            $table->string('entity_role')->nullable();
            $table->text('entity_value');

            $table->timestamps();

            $table->foreign('no_ticket')
                ->references('no_ticket')
                ->on('tickets')
                ->cascadeOnDelete();

            $table->index(['entity_type', 'entity_role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_entities');
    }
};