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
        if (Schema::hasTable('noerd_collections')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_collections] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('noerd_tenants')->cascadeOnDelete();
            $table->string('collection_key');
            $table->string('name')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'collection_key']);
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_collections', __FILE__);
    }
};
