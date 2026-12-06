<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Sex of a bird.
 *
 * The thesis class diagram modelled only males ("broodcock"), but breeding
 * requires a hen. Rather than add a separate `hens` table, every bird is a
 * Broodcock carrying this enum - which keeps pedigree queries on a single
 * table and lets both sire_id and dam_id resolve to the same model.
 *
 * UNKNOWN IS FOR CHICKS. A chick cannot be sexed reliably at hatch, so
 * Register chicks no longer asks (the research adviser's instruction after
 * the first defence): a registered chick is "Not yet sexed" until someone
 * opens it on Edit and sets it. Every other way in - adding a bird, an
 * outside parent - knows the sex, and only known() is offered there. An
 * unsexed bird is never a sire or a dam: the parent pickers ask for male or
 * female by value.
 */
enum Sex: string
{
    case Male = 'male';
    case Female = 'female';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Male => 'Male',
            self::Female => 'Female',
            self::Unknown => 'Not yet sexed',
        };
    }

    /** Farm vocabulary, used in pedigree and breeding screens. */
    public function farmTerm(): string
    {
        return match ($this) {
            self::Male => 'Broodcock',
            self::Female => 'Broodhen',
            self::Unknown => 'Not yet sexed',
        };
    }

    /** The parent role this sex fills in a breeding pair. */
    public function parentTerm(): string
    {
        return match ($this) {
            self::Male => 'Sire',
            self::Female => 'Dam',
            self::Unknown => 'Parent',
        };
    }

    /**
     * The two sexes a keeper can actually choose: what a new bird is given,
     * and what a chick can be set to on Edit.
     *
     * @return list<self>
     */
    public static function known(): array
    {
        return [self::Male, self::Female];
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
