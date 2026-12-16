<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emails the mail gate held back on a machine that may not send (#189, G3), kept so `/dev/mail` can show them.
 * Addresses are JSON lists of `{address, name}`; attachments are not stored, only their file names.
 *
 * Additive only: a new table, nothing else touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('captured_mails', function (Blueprint $table): void {
            $table->id();
            $table->string('from_address')->nullable();
            $table->string('from_name')->nullable();
            $table->json('reply_to_addresses');
            $table->json('to_addresses');
            $table->json('cc_addresses');
            $table->json('bcc_addresses');
            $table->text('subject')->nullable();
            $table->longText('html_body')->nullable();
            $table->longText('text_body')->nullable();
            $table->json('attachment_names');
            $table->string('mailer')->nullable();
            $table->string('base_path', 1024);
            $table->string('environment');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('captured_mails');
    }
};
