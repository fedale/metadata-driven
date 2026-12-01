<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * The choices of a preference's select or radios at a level, labelled in the user's language: the
 * first one inherits ("" as its value) and says what that gives ("Workspace's · Dark"), then AUTO
 * (except at the system's level, where inheriting is automatic), then the values.
 */
interface PreferenceChoicesInterface
{
    /**
     * @return array<string, string> label => value, for a ChoiceType
     */
    public function choices(Preference $preference, PreferenceLevel $level): array;

    /** A value's name in the user's language: "Dark", "Italiano", "Automatic". */
    public function label(Preference $preference, string $value): string;
}
