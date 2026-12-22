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
        if (Schema::hasTable('noerd_logins')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_logins] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_logins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('noerd_users')->cascadeOnDelete();
            $table->foreignId('impersonated_by_id')->nullable()->index()->constrained('noerd_users')->nullOnDelete();
            $table->boolean('remember')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_logins', __FILE__);
    }
};
