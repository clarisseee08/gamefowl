<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BroodcockClass;
use App\Enums\BroodcockStatus;
use App\Enums\Sex;
use App\Models\Broodcock;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Broodcock>
 */
class BroodcockFactory extends Factory
{
    protected $model = Broodcock::class;

    /** Bloodlines the seeded farm actually breeds - kept realistic for the demo. */
    public const BLOODLINES = ['Sweater', 'Kelso', 'Hatch', 'Roundhead', 'Grey'];

    public const BREEDS = ['American Game', 'Asil', 'Shamo', 'Peruvian'];

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $hatched = fake()->dateTimeBetween('-4 years', '-8 months');

        return [
            // unique() matters: band_number carries a UNIQUE constraint, and
            // bothify() alone will eventually repeat inside a single run. That
            // surfaced as an intermittent UniqueConstraintViolationException in
            // an unrelated pagination test - a flake with a real cause.
            'band_number' => strtoupper(fake()->unique()->bothify('??-####')),
            // Declared even though most birds are not for sale: a
            // factory-built model only carries the keys the factory sets,
            // and shouldBeStrict() throws on reading one it does not have.
            'for_sale' => false,
            // Same reason, and the same default the column carries: a bird is
            // this farm's own unless something says otherwise. Use the
            // ->external() state to build one that is not.
            'is_external' => false,
            'name' => fake()->firstName(),
            'breed' => fake()->randomElement(self::BREEDS),
            'bloodline' => fake()->randomElement(self::BLOODLINES),
            'class' => fake()->randomElement(BroodcockClass::cases()),
            // known(), not cases(): an unsexed bird is a just-registered
            // chick, and a test that wants one asks for it by name.
            'sex' => fake()->randomElement(Sex::known()),
            'date_hatched' => $hatched,
            'date_acquired' => fake()->dateTimeBetween($hatched, 'now'),
            'weight' => fake()->randomFloat(2, 1.8, 3.2),
            'color' => fake()->randomElement(['Red', 'Black', 'White', 'Grey', 'Brown', 'Spangled']),
            'comb_type' => fake()->randomElement(['Straight', 'Pea', 'Rose']),
            'leg_color' => fake()->randomElement(['Yellow', 'White', 'Green', 'Black']),
            'distinguishing_marks' => fake()->optional(0.4)->sentence(4),
            'status' => BroodcockStatus::Active,
            'sire_id' => null,
            'dam_id' => null,
            'notes' => fake()->optional(0.3)->sentence(),
        ];
    }

    public function male(): static
    {
        return $this->state(fn () => ['sex' => Sex::Male]);
    }

    public function female(): static
    {
        return $this->state(fn () => ['sex' => Sex::Female]);
    }

    public function status(BroodcockStatus $status): static
    {
        return $this->state(fn () => ['status' => $status]);
    }

    public function deceased(): static
    {
        return $this->state(fn () => ['status' => BroodcockStatus::Deceased]);
    }

    public function bloodline(string $bloodline): static
    {
        return $this->state(fn () => ['bloodline' => $bloodline]);
    }

    /** A bird that has not been banded yet - band_number is legitimately null. */
    public function unbanded(): static
    {
        return $this->state(fn () => ['band_number' => null]);
    }

    /**
     * A bird belonging to somebody else.
     *
     * Created in real life by the breeding form when a mating names a borrowed
     * or visiting parent: she has to be a real row or sire_id/dam_id cannot
     * point at her and the pedigree loses the whole branch above her. She is a
     * node in the family tree, not livestock in this farm's care, so she must
     * not appear in inventory counts, the customer catalogue, or the dashboard.
     *
     * No test used to build one of these, which is exactly why every one of
     * those screens counted her for months without a single failure.
     */
    public function external(): static
    {
        return $this->state(fn () => ['is_external' => true]);
    }

    /** Explicit parentage, for building pedigree fixtures. */
    public function bredFrom(Broodcock $sire, Broodcock $dam): static
    {
        return $this->state(fn () => [
            'sire_id' => $sire->id,
            'dam_id' => $dam->id,
            'bloodline' => $sire->bloodline,
        ]);
    }
}
