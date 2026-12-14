<?php

namespace App\Enums;

use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/**
 * The sidebar's groups, in the order they are shown. The group has the icon, so the pages in it have none.
 */
enum NavigationGroup implements HasIcon, HasLabel
{
    /** What the family could do, plans to do and has done. */
    case ThingsToDo;

    /** What steers the scout: ad hoc searches, the pages it watches and what it knows about the family. */
    case Scout;

    /** What the AI runs cost, and connecting Claude. */
    case Ai;

    public function getLabel(): string
    {
        return match ($this) {
            self::ThingsToDo => __('Things to do'),
            self::Scout => __('Scout'),
            self::Ai => __('AI'),
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::ThingsToDo => Heroicon::OutlinedSun,
            self::Scout => Heroicon::OutlinedMagnifyingGlass,
            self::Ai => Heroicon::OutlinedSparkles,
        };
    }
}
