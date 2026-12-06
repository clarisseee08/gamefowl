<?php

declare(strict_types=1);

namespace Tests\Feature\Breeding;

use App\Actions\Breeding\GenerateOffspring;
use App\Enums\Sex;
use App\Livewire\Breeding\Form as BreedingForm;
use App\Livewire\Breeding\Show as BreedingShow;
use App\Livewire\Broodcocks\Form as BroodcockForm;
use App\Livewire\Broodcocks\Show as BroodcockShow;
use App\Models\BreedingRecord;
use App\Models\Broodcock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A chick's sex is not asked for when it is registered - only on Edit.
 *
 * The research adviser's instruction after the first defence. A chick cannot
 * be sexed reliably at hatch, so Register chicks used to make the keeper guess
 * one sex for the whole batch, and every chick in a mixed hatch then carried a
 * sex nobody had checked. A registered chick is now "Not yet sexed" until
 * someone opens the bird and sets it.
 */
final class ChickSexOnEditTest extends TestCase
{
    use RefreshDatabase;

    private function staff(): User
    {
        return User::factory()->staff()->create();
    }

    public function test_register_chicks_does_not_ask_for_the_sex(): void
    {
        $record = BreedingRecord::factory()->withUnregisteredOffspring(2)->create();

        Livewire::actingAs($this->staff())
            ->test(BreedingShow::class, ['record' => $record])
            ->call('startGenerating')
            ->assertSee('Register Chicks From This Hatch')
            ->assertDontSeeHtml('id="generateSex"');
    }

    public function test_registered_chicks_are_recorded_as_not_yet_sexed(): void
    {
        $record = BreedingRecord::factory()->withUnregisteredOffspring(2)->create();

        Livewire::actingAs($this->staff())
            ->test(BreedingShow::class, ['record' => $record])
            ->call('startGenerating')
            ->set('generateCount', 2)
            ->call('generate')
            ->assertHasNoErrors();

        $chicks = Broodcock::query()->where('sire_id', $record->sire_id)->where('dam_id', $record->dam_id)->get();

        $this->assertCount(2, $chicks);
        $this->assertTrue($chicks->every(fn (Broodcock $chick): bool => $chick->sex === Sex::Unknown), 'A registered chick was given a sex nobody chose.');
    }

    public function test_the_action_leaves_the_sex_unknown_when_none_is_given(): void
    {
        $record = BreedingRecord::factory()->withUnregisteredOffspring(1)->create();

        $chick = app(GenerateOffspring::class)->handle($record, 1)->first();

        $this->assertSame(Sex::Unknown, $chick->sex);
    }

    public function test_editing_a_chick_shows_the_sex_and_saves_it(): void
    {
        $chick = Broodcock::factory()->create(['sex' => Sex::Unknown, 'name' => 'Chick 1 (Mar 2026)']);

        Livewire::actingAs($this->staff())
            ->test(BroodcockForm::class, ['broodcock' => $chick])
            ->assertSet('sex', Sex::Unknown->value)
            ->assertSeeHtml('id="sex"')
            ->assertSee('Not yet sexed')
            ->set('sex', Sex::Female->value)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(Sex::Female, $chick->fresh()->sex);
    }

    public function test_a_chick_can_be_edited_and_kept_unsexed(): void
    {
        $chick = Broodcock::factory()->create(['sex' => Sex::Unknown, 'name' => 'Chick 1 (Mar 2026)']);

        Livewire::actingAs($this->staff())
            ->test(BroodcockForm::class, ['broodcock' => $chick])
            ->set('name', 'Bagwis Jr.')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(Sex::Unknown, $chick->fresh()->sex);
        $this->assertSame('Bagwis Jr.', $chick->fresh()->name);
    }

    public function test_a_new_bird_must_be_given_a_sex(): void
    {
        Livewire::actingAs($this->staff())
            ->test(BroodcockForm::class)
            ->assertDontSee('Not yet sexed')
            ->set('name', 'Haring Agila')
            ->set('sex', Sex::Unknown->value)
            ->call('save')
            ->assertHasErrors(['sex']);
    }

    public function test_a_sexed_bird_cannot_be_set_back_to_unknown(): void
    {
        $cock = Broodcock::factory()->male()->create();

        Livewire::actingAs($this->staff())
            ->test(BroodcockForm::class, ['broodcock' => $cock])
            ->assertDontSee('Not yet sexed')
            ->set('sex', Sex::Unknown->value)
            ->call('save')
            ->assertHasErrors(['sex']);

        $this->assertSame(Sex::Male, $cock->fresh()->sex);
    }

    public function test_an_unsexed_chick_is_not_offered_as_a_sire_or_a_dam(): void
    {
        $chick = Broodcock::factory()->create(['sex' => Sex::Unknown, 'name' => 'Unsexed Chick']);

        $form = Livewire::actingAs($this->staff())->test(BreedingForm::class);

        $this->assertFalse($form->instance()->sires->contains('id', $chick->id));
        $this->assertFalse($form->instance()->dams->contains('id', $chick->id));
    }

    public function test_an_unsexed_chick_says_so_on_its_page_and_has_no_performance_tab(): void
    {
        $chick = Broodcock::factory()->create(['sex' => Sex::Unknown]);

        $page = Livewire::actingAs($this->staff())->test(BroodcockShow::class, ['broodcock' => $chick]);

        $page->assertSee('Not yet sexed');
        $this->assertFalse($page->instance()->hasPerformance(), 'A chick of unknown sex does not fight.');
    }
}
