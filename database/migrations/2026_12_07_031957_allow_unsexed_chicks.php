<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * broodcocks.sex may now be 'unknown': a chick registered from a hatch is
 * "Not yet sexed" until someone sets it on Edit (see App\Enums\Sex).
 *
 * PostgreSQL stores a Laravel enum as varchar plus a named CHECK constraint,
 * which Blueprint::change() cannot alter, so the constraint is replaced by
 * name - the same move as remove_customer_role_from_users. SQLite (the test
 * database) needs nothing: it is built fresh on every run, and the create
 * migration takes the column's values from Sex::values(), which already
 * includes 'unknown'.
 *
 * The values are written out here rather than read from Sex, so this
 * migration still means the same thing if the enum changes again.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->allowSexes(['male', 'female', 'unknown']);
    }

    /**
     * Fails while any bird is still unsexed - PostgreSQL will not add a
     * constraint the rows break. Set those birds' sex on Edit first.
     */
    public function down(): void
    {
        $this->allowSexes(['male', 'female']);
    }

    /** @param  list<string>  $sexes */
    private function allowSexes(array $sexes): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $allowed = implode(', ', array_map(fn (string $sex): string => "'{$sex}'", $sexes));

        DB::statement('alter table broodcocks drop constraint if exists broodcocks_sex_check');
        DB::statement("alter table broodcocks add constraint broodcocks_sex_check check (sex in ({$allowed}))");
    }
};
