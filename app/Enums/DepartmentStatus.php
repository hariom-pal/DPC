<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\EnumLabel;

enum DepartmentStatus: string
{
    case Unregistered = 'unregistered';
    case Registered = 'registered';
    case Active = 'active';

    public function label(): string
    {
        return EnumLabel::get('department_status.'.$this->value);
    }
}
