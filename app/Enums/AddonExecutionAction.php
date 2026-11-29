<?php

namespace App\Enums;

enum AddonExecutionAction: string
{
    case Apply = 'apply';
    case Remove = 'remove';
}
