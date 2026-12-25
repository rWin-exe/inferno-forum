<?php

declare(strict_types=1);

namespace Inferno\Validation;

enum FieldType
{
    case Text;
    case Email;
    case Url;
    case Integer;
    case Boolean;
    case Secret;
    case Choice;
    case IntegerList;
}
