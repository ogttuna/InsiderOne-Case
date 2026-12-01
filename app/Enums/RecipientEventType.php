<?php

namespace App\Enums;

enum RecipientEventType: string
{
    case CartAdd = 'cart_add';
    case Purchase = 'purchase';
}
