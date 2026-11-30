<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A certificate design: the Canva export, the font for the name and where the name goes.
        Schema::create('certificate_templates', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('audience', 20); // delegates | ambassadors
            $table->string('image_path')->nullable();
            $table->string('font_path')->nullable();
            $table->string('font_name')->nullable();
            // Where the name sits, as fractions of the image: centre x, baseline y, height and widest it may get.
            $table->decimal('name_x', 6, 4)->default(0.5);
            $table->decimal('name_y', 6, 4)->default(0.49);
            $table->decimal('name_size', 6, 4)->default(0.075);
            $table->decimal('name_max_width', 6, 4)->default(0.55);
            $table->string('name_color', 7)->default('#ffffff');
            $table->string('email_subject')->nullable();
            $table->text('email_body')->nullable();
            $table->timestamps();
        });

        // One certificate for one person. Name, email and phone are copies staff can correct here
        // without touching the registration itself.
        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delegate_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('campus_ambassador_id')->nullable()->constrained()->nullOnDelete();
            $table->string('original_name');
            $table->string('name');
            $table->string('email');
            $table->string('phone')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('last_emailed_at')->nullable();
            $table->foreignId('last_emailed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('email_count')->default(0);
            $table->timestamp('downloaded_at')->nullable();
            $table->timestamps();

            $table->unique(['certificate_template_id', 'delegate_id']);
            $table->unique(['certificate_template_id', 'campus_ambassador_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('certificate_templates');
    }
};
