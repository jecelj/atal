<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE yachts MODIFY COLUMN type ENUM('new', 'used', 'charter', 'euronautic') DEFAULT 'new'");
        Schema::table('sync_sites', static function (Blueprint $table): void {
            $table->boolean('sync_euronautic_yachts')->default(false);
        });

        DB::transaction(static function (): void {
            $ids = DB::table('yachts')->where('type', 'charter')
                ->where('custom_fields->source', 'euronautic')->pluck('id');
            DB::table('yachts')->whereIn('id', $ids)->update(['type' => 'euronautic']);
            foreach (['sync_statuses', 'wordpress_sync_outbox'] as $table) {
                DB::table($table)->where('model_type', 'charter_yacht')->whereIn('model_id', $ids)
                    ->update(['model_type' => 'euronautic_charter']);
            }
            DB::table('sync_sites')->whereRaw("TRIM(TRAILING '/' FROM url) = ?", ['https://atal.at'])
                ->update(['sync_charter_yachts' => false, 'sync_euronautic_yachts' => true]);
        });
    }

    public function down(): void
    {
        DB::transaction(static function (): void {
            $ids = DB::table('yachts')->where('type', 'euronautic')->pluck('id');
            foreach (['sync_statuses', 'wordpress_sync_outbox'] as $table) {
                DB::table($table)->where('model_type', 'euronautic_charter')->whereIn('model_id', $ids)
                    ->update(['model_type' => 'charter_yacht']);
            }
            DB::table('yachts')->whereIn('id', $ids)->update(['type' => 'charter']);
            DB::table('sync_sites')->where('sync_euronautic_yachts', true)->update(['sync_charter_yachts' => true]);
        });
        Schema::table('sync_sites', static function (Blueprint $table): void {
            $table->dropColumn('sync_euronautic_yachts');
        });
        DB::statement("ALTER TABLE yachts MODIFY COLUMN type ENUM('new', 'used', 'charter') DEFAULT 'new'");
    }
};
