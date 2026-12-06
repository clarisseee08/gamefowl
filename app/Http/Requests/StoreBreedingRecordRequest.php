<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\Sex;
use App\Models\BreedingRecord;
use App\Models\Broodcock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Fluent;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBreedingRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', BreedingRecord::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::rulesFor(
            null,
            $this->boolean('sire_is_external'),
            $this->boolean('dam_is_external'),
        );
    }

    /**
     * Shared rules, used by both this Form Request and the Livewire component
     * so the two cannot drift apart.
     *
     * A parent is entered one of two ways, and which one decides the rules:
     * chosen from the farm's own birds (an id that must exist), or typed as an
     * outside bird the farm does not own (a name, which is turned into a real
     * broodcock row before the record is written). Exactly one of the pair is
     * required on each side.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(
        ?BreedingRecord $record = null,
        bool $sireIsExternal = false,
        bool $damIsExternal = false,
    ): array {
        return [
            'sire_is_external' => ['boolean'],
            'dam_is_external' => ['boolean'],

            'sire_id' => $sireIsExternal
                ? ['nullable']
                : [
                    'required', 'integer',
                    Rule::exists('broodcocks', 'id')->where('sex', Sex::Male->value)->whereNull('deleted_at'),
                ],

            'sire_external_name' => $sireIsExternal
                ? ['required', 'string', 'max:120']
                : ['nullable', 'string', 'max:120'],

            'sire_external_bloodline' => ['nullable', 'string', 'max:120'],

            'dam_id' => $damIsExternal
                ? ['nullable']
                : [
                    'required', 'integer', 'different:sire_id',
                    Rule::exists('broodcocks', 'id')->where('sex', Sex::Female->value)->whereNull('deleted_at'),
                ],

            'dam_external_name' => $damIsExternal
                ? ['required', 'string', 'max:120']
                : ['nullable', 'string', 'max:120'],

            'dam_external_bloodline' => ['nullable', 'string', 'max:120'],

            'mating_date' => ['required', 'date', 'before_or_equal:today'],

            // The egg funnel. These mirror the DB CHECK constraints exactly -
            // validation gives a readable message, the constraint guarantees
            // the rule even if a future code path forgets to validate.
            'eggs_set' => ['required', 'integer', 'min:0', 'max:1000'],
            'eggs_fertile' => ['required', 'integer', 'min:0', 'lte:eggs_set'],
            'eggs_hatched' => [
                'required', 'integer', 'min:0', 'lte:eggs_fertile',
                // Chicks already registered are birds on record; the hatch
                // they came from cannot shrink below them. The count itself
                // is not an input - only GenerateOffspring moves it.
                function (string $attribute, mixed $value, \Closure $fail) use ($record): void {
                    $registered = (int) ($record?->offspring_count ?? 0);

                    if ($registered > 0 && (int) $value < $registered) {
                        $fail("{$registered} chicks from this hatch are already registered as birds, so eggs hatched cannot be lower than {$registered}.");
                    }
                },
            ],

            // When each count was recorded. Asked for once the count is above
            // zero - a mating is often entered before the eggs are checked -
            // and only between the mating and today, with the hatch never
            // before the fertility check. Mirrors the CHECK constraints in
            // add_egg_record_dates_to_breeding_records_table.
            'fertile_recorded_on' => [
                'nullable', 'required_unless:eggs_fertile,0', 'date',
                'after_or_equal:mating_date', 'before_or_equal:today',
            ],
            'hatched_recorded_on' => [
                'nullable', 'required_unless:eggs_hatched,0', 'date',
                'after_or_equal:mating_date', 'before_or_equal:today',
                // Only once the fertility date is there: compared against an
                // empty field, after_or_equal always fails, and the missing
                // fertility date already has its own message.
                Rule::when(
                    fn (Fluent $input): bool => filled($input->get('fertile_recorded_on')),
                    ['after_or_equal:fertile_recorded_on'],
                ),
            ],

            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * Cross-field checks that need the loaded models rather than raw input.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                self::validateMatingDateAgainstParents($validator, $this->validated());
            },
        ];
    }

    /**
     * A mating cannot predate either parent's hatch date. Shared so the
     * Livewire component can run the same check.
     *
     * An outside parent has no hatch date on file, so there is nothing to check
     * and the loop simply skips it.
     *
     * @param  array<string, mixed>  $data
     */
    public static function validateMatingDateAgainstParents(Validator $validator, array $data): void
    {
        $matingDate = $data['mating_date'] ?? null;

        if ($matingDate === null) {
            return;
        }

        foreach (['sire_id' => 'sire', 'dam_id' => 'dam'] as $field => $label) {
            $parentId = $data[$field] ?? null;

            if ($parentId === null) {
                continue;
            }

            $parent = Broodcock::query()->find($parentId);

            if ($parent?->date_hatched !== null && $parent->date_hatched->gt($matingDate)) {
                $validator->errors()->add(
                    'mating_date',
                    "The mating date cannot be before the {$label} was hatched ({$parent->date_hatched->format('j M Y')})."
                );
            }
        }
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return self::attributeNames();
    }

    /** @return array<string, string> */
    public static function attributeNames(): array
    {
        return [
            'sire_id' => 'sire (father)',
            'dam_id' => 'dam (mother)',
            'sire_external_name' => 'sire name',
            'dam_external_name' => 'dam name',
            'sire_external_bloodline' => 'sire bloodline',
            'dam_external_bloodline' => 'dam bloodline',
            'mating_date' => 'mating date',
            'eggs_set' => 'eggs set',
            'eggs_fertile' => 'fertile eggs',
            'eggs_hatched' => 'eggs hatched',
            'fertile_recorded_on' => 'date the fertile eggs were recorded',
            'hatched_recorded_on' => 'date the hatched eggs were recorded',
            'notes' => 'notes',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::messageOverrides();
    }

    /** @return array<string, string> */
    public static function messageOverrides(): array
    {
        return [
            'sire_id.required' => 'Please choose the sire (father).',
            'sire_id.exists' => 'The sire must be a male bird on record.',
            'dam_id.required' => 'Please choose the dam (mother).',
            'dam_id.exists' => 'The dam must be a female bird on record.',
            'dam_id.different' => 'The sire and dam must be two different birds.',
            'sire_external_name.required' => 'Please enter the name of the outside sire.',
            'dam_external_name.required' => 'Please enter the name of the outside dam.',
            'eggs_fertile.lte' => 'Fertile eggs cannot be more than the number of eggs set.',
            'eggs_hatched.lte' => 'Eggs hatched cannot be more than the number of fertile eggs.',
            'mating_date.before_or_equal' => 'The mating date cannot be in the future.',
            'fertile_recorded_on.required_unless' => 'Enter the date the fertile eggs were recorded.',
            'fertile_recorded_on.after_or_equal' => 'The fertile eggs cannot be recorded before the mating date.',
            'fertile_recorded_on.before_or_equal' => 'The date the fertile eggs were recorded cannot be in the future.',
            'hatched_recorded_on.required_unless' => 'Enter the date the hatched eggs were recorded.',
            'hatched_recorded_on.after_or_equal' => 'The hatched eggs cannot be recorded before the mating date or before the fertile eggs.',
            'hatched_recorded_on.before_or_equal' => 'The date the hatched eggs were recorded cannot be in the future.',
        ];
    }
}
