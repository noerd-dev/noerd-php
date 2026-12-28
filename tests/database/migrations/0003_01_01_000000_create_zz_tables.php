<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tables of the made-up models: MySQL ends the transaction of a test that creates one itself.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('zz_console_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('zz_dated_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique();
            $table->date('starts_on')->nullable();
            $table->dateTime('opens_at')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_empty_things', fn(Blueprint $table) => $table->id());

        Schema::create('zz_gateway_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->string('email')->nullable();
            $table->string('status')->nullable();
            $table->foreignId('parent_id')->nullable();
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_generated_things', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name');
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('settings')->nullable();
            $table->text('internal_note')->nullable();
            $table->string('api_token')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_guarded_records', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->integer('amount')->default(0);
            $table->timestamps();
        });

        Schema::create('zz_guarded_things', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
        });

        Schema::create('zz_limit_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('sender');
            $table->string('currency')->default('EUR');
            $table->integer('max_guests');
        });

        Schema::create('zz_lint_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('parent_id')->nullable();
            $table->string('title');
        });

        Schema::create('zz_noerd_model_things', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_positions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->decimal('quantity', 10, 2)->default(1);
            $table->string('name')->nullable();
            $table->decimal('price', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->decimal('total_tax', 10, 2)->default(0);
            $table->string('comment')->nullable();
            $table->json('wishes')->nullable();
            $table->date('delivered_on')->nullable();
            $table->boolean('express')->default(false);
            $table->string('unit')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_rf_owners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->string('title')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_rf_partners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name');
            $table->string('city')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_rule_things', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->unsignedBigInteger('other_id')->nullable();
            $table->string('title')->nullable();
            $table->string('kind')->nullable();
            $table->text('body')->nullable();
            $table->json('texts')->nullable();
            $table->json('settings')->nullable();
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_screen_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('zz_parent_id')->nullable();
            $table->string('title');
            $table->string('status')->nullable();
            $table->integer('amount')->default(0);
            $table->integer('sort')->nullable();
            $table->date('due_on')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_sealed_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->string('approved')->default('no');
            $table->timestamps();
        });

        Schema::create('zz_singleton_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('color')->nullable();
            $table->integer('limit')->default(0);
            $table->timestamps();
        });

        Schema::create('zz_table_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->string('api_token')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_table_owners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('name', 80);
            $table->timestamps();
        });

        Schema::create('zz_tenant_column_things', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_tenant_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('zz_tenantless_things', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('zz_titled_gadgets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_titled_things', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->string('number')->nullable();
            $table->string('name')->nullable();
            $table->date('issued_on')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_titled_widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->timestamps();
        });

        Schema::create('zz_token_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('zz_ulid_notes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('tenant_id');
            $table->string('title');
            $table->timestamps();
        });

        Schema::create('zz_unique_shelves', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->string('code')->nullable();
            $table->string('hall')->nullable();
            $table->string('place')->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('zz_unique_shelves')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
            $table->unique(['hall', 'place']);
        });

        Schema::create('zz_table_things', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id');
            $table->char('uuid', 36)->nullable();
            $table->string('title', 120);
            $table->char('code', 2)->nullable();
            $table->text('note')->nullable();
            $table->decimal('amount', 8, 2)->nullable();
            $table->boolean('done')->default(false);
            $table->integer('priority');
            $table->integer('rank')->default(7);
            $table->date('due_on')->nullable();
            $table->string('state')->nullable();
            $table->json('settings')->nullable();
            $table->string('secret')->nullable();
            $table->string('internal')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('zz_table_owners');
            $table->json('custom_attributes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }
};
