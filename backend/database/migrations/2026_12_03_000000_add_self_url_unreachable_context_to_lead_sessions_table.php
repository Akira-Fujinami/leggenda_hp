<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 依頼DY: 自社サイトが読めなかった(SELF_URL_UNREACHABLE)ときに、そのとき入力されたURLと状態コードを残す。
 * 診断(Project/Analysis)は作らないので、あとから「お問い合わせ」が押されたときに、社内へのメールへ載せる材料がここにしか無い。
 * 列を足すだけで、既存の行には触れない(すべて null のまま)。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_sessions', function (Blueprint $table) {
            $table->json('self_url_unreachable_context')->nullable()->after('consultation_requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('lead_sessions', function (Blueprint $table) {
            $table->dropColumn('self_url_unreachable_context');
        });
    }
};
