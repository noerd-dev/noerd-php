<?php

declare(strict_types=1);

use Illuminate\Console\View\Components\Info;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\PackageMigration;
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('noerd_collection_entries')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_collection_entries] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_collection_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained('noerd_tenants')->cascadeOnDelete();
            $table->foreignId('collection_id')->index()->constrained('noerd_collections')->cascadeOnDelete();
            $table->json('data')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_collection_entries', __FILE__);
    }
};
