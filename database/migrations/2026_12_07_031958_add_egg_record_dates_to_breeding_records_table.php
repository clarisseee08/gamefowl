<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When the fertile eggs were counted, and when the eggs hatched.
 *
 * The research adviser's instruction after the first defence: a count with no
 * date says how many but never when. Nullable, because a mating is usually
 * recorded before the eggs have been checked, and the records already on file
 * have no dates to give. The form asks for each date once its count is above
 * zero (StoreBreedingRecordRequest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('breeding_records', function (Blueprint $table): void {
            $table->date('fertile_recorded_on')->nullable()->after('eggs_fertile');
            $table->date('hatched_recorded_on')->nullable()->after('eggs_hatched');
        });

        // The same order the form enforces, guaranteed even if a future code
        // path forgets to validate: nothing before the mating, and no hatch
        // before the fertility check. SQLite cannot ADD CONSTRAINT.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('alter table breeding_records add constraint breeding_fertile_recorded_after_mating check (fertile_recorded_on is null or fertile_recorded_on >= mating_date)');
            DB::statement('alter table breeding_records add constraint breeding_hatched_recorded_after_mating check (hatched_recorded_on is null or hatched_recorded_on >= mating_date)');
            DB::statement('alter table breeding_records add constraint breeding_hatched_recorded_after_fertile check (hatched_recorded_on is null or fertile_recorded_on is null or hatched_recorded_on >= fertile_recorded_on)');
        }
    }

    public function down(): void
    {
        // Dropping the columns takes their constraints with them.
        Schema::table('breeding_records', function (Blueprint $table): void {
            $table->dropColumn(['fertile_recorded_on', 'hatched_recorded_on']);
        });
    }
};
