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
        if (Schema::hasTable('noerd_languages')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_languages] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_languages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('noerd_tenants')->cascadeOnDelete();
            $table->string('code', 10);
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_languages', __FILE__);
    }
};
