<?php

declare(strict_types=1);

namespace App\Livewire\Broodcocks;

use App\Actions\Broodcocks\ResolveExternalParent;
use App\Actions\Photos\StorePhoto;
use App\Enums\BroodcockClass;
use App\Enums\BroodcockStatus;
use App\Enums\Sex;
use App\Http\Requests\StoreBroodcockPhotoRequest;
use App\Http\Requests\StoreBroodcockRequest;
use App\Livewire\Concerns\ChoosesFromPresets;
use App\Models\Broodcock;
use App\Models\BroodcockPhoto;
use App\Support\RecordCache;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

final class Form extends Component
{
    use ChoosesFromPresets;
    use WithFileUploads;

    /**
     * Photos chosen while filling in the form.
     *
     * A photo row needs a broodcock_id, so on CREATE the bird genuinely cannot
     * exist yet when the file is picked. Rather than making the keeper save,
     * navigate to the bird, open a tab and upload again, the files are held
     * here and attached immediately after the insert - inside the same
     * transaction-adjacent flow, using the SAME StorePhoto action the dedicated
     * uploader uses, so there is one code path for storing a photo.
     *
     * @var array<int, TemporaryUploadedFile>
     */
    public array $photos = [];

    /** Whether the bird is offered to customers. Defaults to not for sale. */
    public bool $for_sale = false;

    public ?Broodcock $broodcock = null;

    // Form state. Kept as individual public properties rather than an array so
    // wire:model binding and validation error keys line up with the rule names.
    public ?string $band_number = null;

    public string $name = '';

    public ?string $bloodline = null;

    public string $class = '';

    public string $sex = '';

    public ?string $date_hatched = null;

    public ?string $date_acquired = null;

    public ?string $weight = null;

    public ?string $color = null;

    public ?string $comb_type = null;

    public ?string $leg_color = null;

    /**
     * What the Weight, Colour, Comb type and Leg colour dropdowns show: a
     * listed value, "Others", or nothing (ChoosesFromPresets).
     */
    public string $weight_choice = '';

    public string $color_choice = '';

    public string $comb_type_choice = '';

    public string $leg_color_choice = '';

    public ?string $distinguishing_marks = null;

    public string $status = '';

    public ?string $sire_id = null;

    public ?string $dam_id = null;

    /**
     * The value the parent dropdowns use for "not one of ours".
     *
     * A sentinel rather than a real id, because the dropdown has to express
     * three different things in one control: no parent recorded (''), a bird
     * on the farm (its id), and a bird the farm does not own (this).
     */
    public const OFF_LIST = 'external';

    /*
     * What the dropdown is showing, which is NOT the same as which bird was
     * chosen - it also has to hold the sentinel above. sire_id stays the
     * foreign key and nothing downstream needs to know this property exists.
     */
    public ?string $sire_choice = null;

    public ?string $dam_choice = null;

    /*
     * A parent that is not on the list.
     *
     * The dropdowns can only ever offer birds already on record, which left no
     * way to enter a bird the farm does not own - bought in already mated,
     * borrowed for a season, or simply never registered. The keeper's only
     * options were to leave the pedigree blank or to invent a farm bird.
     *
     * Ticking the box swaps the dropdown for a name field. The name becomes a
     * REAL broodcock row flagged is_external, exactly as the breeding form
     * already does, because sire_id and dam_id are foreign keys: a free-text
     * name would leave the id NULL and cut the family tree off above that bird.
     */
    public bool $sire_is_external = false;

    public ?string $sire_external_name = null;

    public ?string $sire_external_bloodline = null;

    public bool $dam_is_external = false;

    public ?string $dam_external_name = null;

    public ?string $dam_external_bloodline = null;

    public ?string $notes = null;

    /** Rendered inside the gamefowl list's side sheet rather than as a page of its own. */
    public bool $inDialog = false;

    public function mount(?Broodcock $broodcock = null): void
    {
        if ($broodcock?->exists) {
            $this->authorize('update', $broodcock);
            $this->broodcock = $broodcock;

            $this->fill([
                'for_sale' => (bool) $broodcock->for_sale,
                'band_number' => $broodcock->band_number,
                'name' => $broodcock->name,
                'bloodline' => $broodcock->bloodline,
                'class' => $broodcock->class->value,
                'sex' => $broodcock->sex->value,
                'date_hatched' => $broodcock->date_hatched?->toDateString(),
                'date_acquired' => $broodcock->date_acquired?->toDateString(),
                'weight' => $broodcock->weight,
                'color' => $broodcock->color,
                'comb_type' => $broodcock->comb_type,
                'leg_color' => $broodcock->leg_color,
                'distinguishing_marks' => $broodcock->distinguishing_marks,
                'status' => $broodcock->status->value,
                'sire_id' => $broodcock->sire_id ? (string) $broodcock->sire_id : null,
                'dam_id' => $broodcock->dam_id ? (string) $broodcock->dam_id : null,
                // The dropdown simply shows whichever bird is on record. By the
                // time a hand-entered parent has been saved it is a broodcock
                // row like any other, and parentOptions() includes the selected
                // id explicitly - so editing never needs the sentinel.
                'sire_choice' => $broodcock->sire_id ? (string) $broodcock->sire_id : null,
                'dam_choice' => $broodcock->dam_id ? (string) $broodcock->dam_id : null,
                'notes' => $broodcock->notes,
            ]);

            $this->weight_choice = $this->presetChoiceFor($this->weight, $this->weightOptions, numeric: true);
            $this->color_choice = $this->presetChoiceFor($this->color, $this->colorOptions);
            $this->comb_type_choice = $this->presetChoiceFor($this->comb_type, $this->combTypeOptions);
            $this->leg_color_choice = $this->presetChoiceFor($this->leg_color, $this->legColorOptions);

            return;
        }

        $this->authorize('create', Broodcock::class);
        $this->class = BroodcockClass::Ordinary->value;
        $this->sex = Sex::Male->value;
        $this->status = BroodcockStatus::Active->value;
    }

    /**
     * The dropdowns bind without a server round trip (picking "Others" shows
     * its box in the browser at once), so their choice reaches the columns
     * here, just before validation.
     */
    private function applyPresetChoices(): void
    {
        $this->weight = $this->presetValueFor($this->weight_choice, $this->weight, $this->weightOptions);
        $this->color = $this->presetValueFor($this->color_choice, $this->color, $this->colorOptions);
        $this->comb_type = $this->presetValueFor($this->comb_type_choice, $this->comb_type, $this->combTypeOptions);
        $this->leg_color = $this->presetValueFor($this->leg_color_choice, $this->leg_color, $this->legColorOptions);
    }

    public function updatedWeightChoice(string $choice): void
    {
        $this->weight = $this->presetValueFor($choice, $this->weight, $this->weightOptions);
    }

    public function updatedColorChoice(string $choice): void
    {
        $this->color = $this->presetValueFor($choice, $this->color, $this->colorOptions);
    }

    public function updatedCombTypeChoice(string $choice): void
    {
        $this->comb_type = $this->presetValueFor($choice, $this->comb_type, $this->combTypeOptions);
    }

    public function updatedLegColorChoice(string $choice): void
    {
        $this->leg_color = $this->presetValueFor($choice, $this->leg_color, $this->legColorOptions);
    }

    /** @return list<string> */
    #[Computed]
    public function weightOptions(): array
    {
        return config('gfms.bird_presets.weights', []);
    }

    /** @return list<string> */
    #[Computed]
    public function colorOptions(): array
    {
        return config('gfms.bird_presets.colors', []);
    }

    /** @return list<string> */
    #[Computed]
    public function combTypeOptions(): array
    {
        return config('gfms.bird_presets.comb_types', []);
    }

    /** @return list<string> */
    #[Computed]
    public function legColorOptions(): array
    {
        return config('gfms.bird_presets.leg_colors', []);
    }

    public function updatedSireChoice(?string $value): void
    {
        $this->applyParentChoice('sire', $value);
    }

    public function updatedDamChoice(?string $value): void
    {
        $this->applyParentChoice('dam', $value);
    }

    /**
     * Translate the dropdown back into the two things the save path reads.
     *
     * The dropdown is one control expressing three states; sire_id and
     * sire_is_external are what everything downstream - validation, the
     * pedigree loop check, ResolveExternalParent - actually consults. Nothing
     * below this method knows the dropdown changed shape.
     *
     * CLEARING THE TYPED NAME IS THE POINT, not tidiness. Choose the off-list
     * option, type "Visiting Cock", then change your mind and pick a farm bird:
     * without this the name sits in a property the save path is no longer
     * reading, until some later edit sets the flag again and quietly registers
     * a bird nobody asked for.
     */
    private function applyParentChoice(string $role, ?string $value): void
    {
        $isOffList = $value === self::OFF_LIST;

        $this->{$role.'_is_external'} = $isOffList;
        $this->{$role.'_id'} = ($isOffList || $value === null || $value === '') ? null : $value;

        if (! $isOffList) {
            $this->{$role.'_external_name'} = null;
            $this->{$role.'_external_bloodline'} = null;
        }
    }

    public function isEditing(): bool
    {
        return $this->broodcock?->exists ?? false;
    }

    /**
     * Drops one picked file before anything is saved, so a wrong photo does
     * not mean starting the whole selection again.
     */
    public function removePhoto(int $index): void
    {
        unset($this->photos[$index]);

        $this->photos = array_values($this->photos);
        // Per-file errors are keyed by position (photos.0, photos.1), which
        // the removal has just shifted, so every photo error goes. Guarded:
        // an EMPTY list would make resetErrorBag() clear the whole form.
        $photoErrors = array_values(array_filter(
            array_keys($this->getErrorBag()->messages()),
            fn (string $key): bool => $key === 'photos' || str_starts_with($key, 'photos.'),
        ));

        if ($photoErrors !== []) {
            $this->resetErrorBag($photoErrors);
        }
    }

    /** @return array<string, mixed> */
    protected function rules(): array
    {
        // The photo rules live here rather than in StoreBroodcockRequest: that
        // request describes the BIRD, and a file picked in the browser is not
        // part of the record's shape.
        //
        // They are DELEGATED, not restated. These were literals - max:10 and
        // max:4096 - which meant this form ignored GFMS_PHOTO_MAX_PER_BIRD and
        // GFMS_PHOTO_MAX_KB entirely, and, lacking the `mimes` rule the
        // uploader applies, accepted SVG and GIF that the uploader on the very
        // next screen rejects. One upload path, one set of rules.
        return StoreBroodcockRequest::rulesFor(
            $this->broodcock,
            $this->sire_is_external,
            $this->dam_is_external,
        ) + [
            'for_sale' => ['boolean'],
            'photos' => StoreBroodcockPhotoRequest::optionalPhotoBagRules(),
            'photos.*' => StoreBroodcockPhotoRequest::singlePhotoRules(),
        ];
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        return StoreBroodcockRequest::attributeNames();
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        // Photo messages come from the same place as the photo rules, so the
        // limit quoted to the keeper is always the limit actually enforced.
        return StoreBroodcockRequest::messageOverrides()
            + StoreBroodcockPhotoRequest::messagesFor();
    }

    /** Validate a single field as soon as the user leaves it. */
    public function updated(string $property): void
    {
        $this->validateOnly($property);
    }

    public function save(): void
    {
        $this->applyPresetChoices();

        $data = $this->validate();

        // `photos` is validated with the rest of the form but is NOT a column
        // on the bird, so it has to come out before the write - passing it
        // through hits a MassAssignmentException on create.
        unset($data['photos']);

        // Normalise empty strings from <select> and <input> to real nulls, so
        // "no sire selected" is stored as NULL rather than 0 or ''.
        foreach (['band_number', 'bloodline', 'date_hatched', 'date_acquired', 'weight',
            'color', 'comb_type', 'leg_color', 'distinguishing_marks', 'sire_id', 'dam_id',
            'notes'] as $nullable) {
            if (($data[$nullable] ?? null) === '') {
                $data[$nullable] = null;
            }
        }

        // Two tables now, when a parent was typed in by hand: the outside bird
        // is created inside the SAME transaction as the record that points at
        // it, so a failed save never leaves an orphan bird behind.
        $saved = DB::transaction(function () use ($data): Broodcock {
            $data = $this->resolveHandEnteredParents($data);

            if ($this->isEditing()) {
                $this->broodcock->update($data);

                return $this->broodcock;
            }

            return Broodcock::create($data);
        });

        $this->attachPhotos($saved);

        session()->flash('success', $this->isEditing()
            ? "Changes to {$saved->name} have been saved."
            : "{$saved->name} has been added to the farm records.");

        $this->redirectRoute('broodcocks.show', $saved, navigate: true);
    }

    /**
     * Turns a hand-typed parent name into a real broodcock row and swaps its id
     * into the data being written.
     *
     * Also strips the six form-only keys. They are validated with the rest of
     * the form but none of them is a column on `broodcocks`, and passing one
     * through hits a MassAssignmentException.
     *
     * THE LOOP CHECK RUNS AGAIN HERE, and it is not redundant. The validation
     * rule could not check it: when the box is ticked there is no id yet, only
     * a name. Usually the resolved bird is brand new and harmless - but
     * firstOrCreate matches on name and sex, so it can return an EXISTING
     * outside bird, and nothing stops a keeper having since given that bird
     * parents of its own. Without this, the one path that skips the rule is
     * also the one path that can reach an established bird.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveHandEnteredParents(array $data): array
    {
        $resolver = app(ResolveExternalParent::class);

        foreach ([
            ['sire', Sex::Male, $this->sire_is_external, $this->sire_external_name, $this->sire_external_bloodline],
            ['dam', Sex::Female, $this->dam_is_external, $this->dam_external_name, $this->dam_external_bloodline],
        ] as [$role, $sex, $isExternal, $name, $bloodline]) {
            if ($isExternal && filled($name)) {
                $parent = $resolver->handle($sex, (string) $name, $bloodline);

                if ($this->isEditing()
                    && StoreBroodcockRequest::isSelfOrDescendedFrom($parent->id, (int) $this->broodcock->id)) {
                    throw ValidationException::withMessages([
                        "{$role}_external_name" => "That bird is descended from this one, so it cannot also be its {$role}.",
                    ]);
                }

                $data["{$role}_id"] = $parent->id;
            }
        }

        unset(
            $data['sire_is_external'], $data['dam_is_external'],
            $data['sire_external_name'], $data['dam_external_name'],
            $data['sire_external_bloodline'], $data['dam_external_bloodline'],
        );

        return $data;
    }

    /**
     * Candidate sires: male birds that are still breeding-eligible, plus the
     * currently-selected sire even if it has since been retired - otherwise
     * editing an old record would silently drop its pedigree.
     *
     * @return Collection<int, Broodcock>
     */
    #[Computed]
    public function sireOptions(): Collection
    {
        return $this->parentOptions(Sex::Male, $this->sire_id);
    }

    /** @return Collection<int, Broodcock> */
    #[Computed]
    public function damOptions(): Collection
    {
        return $this->parentOptions(Sex::Female, $this->dam_id);
    }

    /** @return Collection<int, Broodcock> */
    private function parentOptions(Sex $sex, ?string $currentlySelected): Collection
    {
        return RecordCache::remember('pickers:parents:'.$sex->value.':not-'.($this->broodcock?->id ?? 'new').':keep-'.($currentlySelected ?: 'none'), function () use ($sex, $currentlySelected) {
            return Broodcock::query()
                ->where('sex', $sex->value)
                ->when($this->broodcock?->exists, fn ($q) => $q->whereKeyNot($this->broodcock->id))
                ->where(function ($q) use ($currentlySelected): void {
                    $q->breedingEligible();

                    if ($currentlySelected !== null && $currentlySelected !== '') {
                        $q->orWhere('id', $currentlySelected);
                    }
                })
                ->orderBy('name')
                ->get(['id', 'name', 'band_number', 'bloodline']);
        });
    }

    /** @return array<int, BroodcockClass> */
    public function classOptions(): array
    {
        return BroodcockClass::cases();
    }

    /** @return array<int, Sex> */
    public function sexOptions(): array
    {
        return StoreBroodcockRequest::allowedSexes($this->broodcock);
    }

    /** @return array<int, BroodcockStatus> */
    public function statusOptions(): array
    {
        return BroodcockStatus::cases();
    }

    public function render(): View
    {
        return view('livewire.broodcocks.form')
            ->title($this->isEditing() ? 'Edit Bird' : 'Register a Bird');
    }

    /**
     * Attaches any photos picked on the form to the saved bird.
     *
     * Deliberately NOT inside the transaction above: the files go to object
     * storage, which cannot be rolled back. Committing the bird first means a
     * storage failure costs a photo rather than the whole record.
     */
    private function attachPhotos(Broodcock $bird): void
    {
        if ($this->photos === []) {
            return;
        }

        if (! auth()->user()?->can('create', BroodcockPhoto::class)) {
            return;
        }

        $storePhoto = app(StorePhoto::class);

        foreach ($this->photos as $photo) {
            $storePhoto->handle($bird, $photo, auth()->user());
        }

        $this->photos = [];
    }
}
