<?php

declare(strict_types=1);

namespace Tests\Feature\Breeding;

use App\Livewire\Breeding\Form;
use App\Livewire\Breeding\Show;
use App\Models\BreedingRecord;
use App\Models\Broodcock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The day the fertile eggs were counted and the day the eggs hatched.
 *
 * The research adviser's instruction after the first defence: a count with no
 * date says how many, never when. Each date is asked for once its count is
 * above zero, and it can only fall between the mating and today, with the
 * hatch never before the fertility check.
 */
final class EggRecordDatesTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::factory()->staff()->create();
    }

    /** A filled-in Record a mating form, short of the two dates. */
    private function mating(int $fertile = 8, int $hatched = 6): Testable
    {
        $sire = Broodcock::factory()->male()->create(['date_hatched' => today()->subYears(2), 'date_acquired' => today()->subYears(2)]);
        $dam = Broodcock::factory()->female()->create(['date_hatched' => today()->subYears(2), 'date_acquired' => today()->subYears(2)]);

        return Livewire::actingAs($this->staff())
            ->test(Form::class)
            ->set('sire_choice', (string) $sire->id)
            ->set('dam_choice', (string) $dam->id)
            ->set('mating_date', today()->subDays(30)->toDateString())
            ->set('eggs_set', 10)
            ->set('eggs_fertile', $fertile)
            ->set('eggs_hatched', $hatched);
    }

    public function test_a_mating_saves_the_dates_the_fertile_and_hatched_eggs_were_recorded(): void
    {
        $this->mating()
            ->set('fertile_recorded_on', today()->subDays(23)->toDateString())
            ->set('hatched_recorded_on', today()->subDays(9)->toDateString())
            ->call('save')
            ->assertHasNoErrors();

        $record = BreedingRecord::query()->latest('id')->firstOrFail();

        $this->assertSame(today()->subDays(23)->toDateString(), $record->fertile_recorded_on->toDateString());
        $this->assertSame(today()->subDays(9)->toDateString(), $record->hatched_recorded_on->toDateString());
    }

    public function test_entering_a_count_fills_in_today_as_the_date_it_was_recorded(): void
    {
        $this->mating()
            ->assertSet('fertile_recorded_on', today()->toDateString())
            ->assertSet('hatched_recorded_on', today()->toDateString());
    }

    public function test_a_date_is_required_once_its_count_is_above_zero(): void
    {
        $this->mating()
            ->set('fertile_recorded_on', null)
            ->set('hatched_recorded_on', null)
            ->call('save')
            ->assertHasErrors(['fertile_recorded_on' => 'required_unless', 'hatched_recorded_on' => 'required_unless'])
            ->assertSee('Enter the date the fertile eggs were recorded.')
            ->assertSee('Enter the date the hatched eggs were recorded.');
    }

    public function test_no_date_is_needed_while_nothing_has_been_counted(): void
    {
        $this->mating(fertile: 0, hatched: 0)
            ->assertSet('fertile_recorded_on', null)
            ->assertSet('hatched_recorded_on', null)
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_a_date_cannot_be_before_the_mating(): void
    {
        $this->mating()
            ->set('fertile_recorded_on', today()->subDays(31)->toDateString())
            ->call('save')
            ->assertHasErrors(['fertile_recorded_on' => 'after_or_equal'])
            ->assertSee('The fertile eggs cannot be recorded before the mating date.');
    }

    public function test_a_date_cannot_be_in_the_future(): void
    {
        $this->mating()
            ->set('hatched_recorded_on', today()->addDay()->toDateString())
            ->call('save')
            ->assertHasErrors(['hatched_recorded_on' => 'before_or_equal'])
            ->assertSee('The date the hatched eggs were recorded cannot be in the future.');
    }

    public function test_the_eggs_cannot_hatch_before_the_fertile_eggs_were_recorded(): void
    {
        $this->mating()
            ->set('fertile_recorded_on', today()->subDays(10)->toDateString())
            ->set('hatched_recorded_on', today()->subDays(20)->toDateString())
            ->call('save')
            ->assertHasErrors(['hatched_recorded_on' => 'after_or_equal']);
    }

    public function test_editing_a_mating_loads_its_dates(): void
    {
        $record = BreedingRecord::factory()->create([
            'mating_date' => '2026-03-01', 'eggs_set' => 10, 'eggs_fertile' => 8, 'eggs_hatched' => 6, 'offspring_count' => 0,
            'fertile_recorded_on' => '2026-03-14',
            'hatched_recorded_on' => '2026-03-28',
        ]);

        Livewire::actingAs($this->staff())
            ->test(Form::class, ['record' => $record])
            ->assertSet('fertile_recorded_on', '2026-03-14')
            ->assertSet('hatched_recorded_on', '2026-03-28');
    }

    public function test_the_mating_page_shows_when_each_count_was_recorded(): void
    {
        $record = BreedingRecord::factory()->create([
            'mating_date' => '2026-03-01', 'eggs_set' => 10, 'eggs_fertile' => 8, 'eggs_hatched' => 6, 'offspring_count' => 0,
            'fertile_recorded_on' => '2026-03-14',
            'hatched_recorded_on' => '2026-03-28',
        ]);

        Livewire::actingAs($this->staff())
            ->test(Show::class, ['record' => $record])
            ->assertSee('recorded 14 Mar 2026')
            ->assertSee('recorded 28 Mar 2026');
    }

    public function test_register_chicks_takes_its_hatch_date_from_the_recorded_hatch(): void
    {
        $record = BreedingRecord::factory()->withUnregisteredOffspring(2)->create([
            'mating_date' => '2026-03-01',
            'hatched_recorded_on' => '2026-03-28',
        ]);

        Livewire::actingAs($this->staff())
            ->test(Show::class, ['record' => $record])
            ->call('startGenerating')
            ->assertSet('generateDateHatched', '2026-03-28');
    }
}
