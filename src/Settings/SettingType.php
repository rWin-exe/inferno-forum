<?php

declare(strict_types=1);

namespace Inferno\Settings;

enum SettingType
{
    case Boolean;
    case Integer;
    case String;
    case Text;
    /** Several of the setting's choices, one on each line. */
    case Choices;
}
