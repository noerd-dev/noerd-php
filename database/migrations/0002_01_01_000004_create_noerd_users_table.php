<?php

declare(strict_types=1);

use Illuminate\Console\View\Components\Info;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Noerd\Helpers\PackageMigration;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * An account carries an e-mail address, a username or both; a username may look like an address, hence the length.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('noerd_users')) {
            (new Info(new ConsoleOutput()))->render('The table [noerd_users] exists already and is left as it is.');

            return;
        }

        Schema::create('noerd_users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable()->unique();
            $table->string('username')->nullable()->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->boolean('super_admin')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        PackageMigration::dropTable('noerd_users', __FILE__);
    }
};
