<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('montenegro_fiscal_exchanges', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->index();
            $table->unsignedBigInteger('montenegro_fiscal_log_id')->unique();
            $table->unsignedInteger('invoice_id')->nullable()->index();
            $table->unsignedInteger('credit_id')->nullable()->index();
            $table->string('kind', 20)->default('create');
            $table->string('tcr_code', 10)->nullable()->index();
            $table->string('iic', 32)->index();
            $table->string('jikr', 36)->index();
            $table->string('request_uuid', 36)->nullable()->index();
            $table->string('response_uuid', 36)->nullable();
            $table->string('send_date_time', 35)->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->string('request_sha256', 64);
            $table->string('response_sha256', 64);
            $table->timestamps();

            $table->index(['company_id', 'sent_at']);
        });

        // Laravel's schema builder has no LONGBLOB type. The proof bodies must
        // be stored as binary data, so add the columns with the native type on
        // MySQL. The fallback binary type is used only by non-MySQL test setups.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE `montenegro_fiscal_exchanges` '
                . 'ADD `request_body` LONGBLOB NOT NULL, '
                . 'ADD `response_body` LONGBLOB NOT NULL'
            );
        } else {
            Schema::table('montenegro_fiscal_exchanges', function (Blueprint $table) {
                $table->binary('request_body');
                $table->binary('response_body');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('montenegro_fiscal_exchanges');
    }
};
